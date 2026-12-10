/**
 * manage_payments_sql.js — SQL port of manage_payments.js (the LIVE admin
 * contribution-payments page, Firebase, ~4700 lines). Ported to the PHP +
 * MySQL API. Zero Firebase imports. Not wired into any page until the
 * cutover — see BUILD_PLAN.md.
 *
 * HARD RULE: no client-side money math. The server (api/handlers/payments.php)
 * owns every obligation total, penalty accrual and settled-amount figure. This
 * file displays numbers the API already returns (payment.totalAmount,
 * payment.amountPaid, payment.arrears, payment.penalty.amountAccrued) and, for
 * the admin dashboard tiles, SUMS those already-server-computed numbers — it
 * never derives a new financial figure (no interest, no penalty, no "amount
 * due" calculation happens here).
 *
 * ENDPOINT CONTRACT (verified by reading api/handlers/payments.php directly):
 *   payments.list        -> GET, {groupId[, year]}. An admin/senior_admin/
 *                            treasurer sees the WHOLE group's rows, each with a
 *                            live-computed `penalty` object. A plain member
 *                            would only see their own (irrelevant here — this
 *                            is the admin page).
 *   payments.record       -> POST. Files a PENDING claim. Accepts `targetUid`
 *                            so an admin/treasurer can record cash a member
 *                            handed over in person — THIS is how "record a
 *                            payment on a member's behalf" actually works;
 *                            there is no separate admin-only endpoint.
 *   payments.approve      -> POST, {paymentId}. No notes/proof params exist on
 *                            this endpoint — see the deferred list below for
 *                            what the original approve modal offered that this
 *                            endpoint cannot accept. Returns `penaltySettled`:
 *                            the penalty banked from the claim's penalty portion.
 *   payments.reject       -> POST, {paymentId, rejectionReason}.
 *   rules.get             -> group_rules row (read only here: rates and late
 *                            fees are edited in Rules > Group settings, C8).
 *   reminders.send        -> POST, {groupId, recipient:'all'|'specific', uid?,
 *                            subject, message} — identical contract to the one
 *                            already wired in manage_loans_sql.js.
 *   files.upload          -> multipart proof upload. Replies with the standard
 *                            {ok, data:{url, fileName, fileSize}} envelope —
 *                            fetch() is used directly here (multipart), so the
 *                            envelope must be unwrapped BY HAND. Reading a flat
 *                            body.url made every proof upload on this page fail.
 *
 * GAP CLOSED (cycle 23): payments.obligations now accepts an optional `uid`, so
 * an admin CAN ask "what does member X currently owe, with their live penalty".
 * The server enforces the privilege (only admin/treasurer may request another
 * member; a plain member passing someone else's uid gets a 403) and that the uid
 * is a real member of the group (404 otherwise). The record-payment modal uses
 * it to show the member's real outstanding figure and pre-fill the amount — the
 * figure is computed SERVER-side, penalties included; the client never derives it.
 *
 * DELIBERATELY DROPPED (client-side money math in the original, forbidden
 * here, and not backed by any endpoint): calculateInterest(),
 * updateInterestDisplay(), updatePaymentAmountFromBase(), and the entire
 * "Apply Penalty" bulk-calculation flow (openApplyPenaltyModal's
 * overdueContributionsList + totalPenalties + penaltyRate arithmetic).
 * Penalties are computed live, on read, by the server for every row already —
 * there is nothing to "apply".
 *
 * RESTORED, SERVER-SIDE: the applyInterestCheckbox / interestDetails UI is live
 * again — but it derives nothing. It DISPLAYS the server's own
 * payment.penalty.amountOutstanding and, when ticked, sends `penaltyAmount` to
 * payments.record so the penalty is collected with the contribution and written
 * to penalty_settlements at approval. See updatePenaltyBreakdown(). The original
 * was dropped because it did the arithmetic in the browser; this one asks the
 * server. The dropped thing was the maths, not the capability.
 */

import {
  apiGet,
  apiPost,
  requireSession,
  listMyGroups,
  ApiError,
  apiUrl,
  redirectToLogin,
  downloadExport,
} from "./api.js";
import { formatCurrency, formatCurrencyFromMinor } from "./utils_financial.js";
import { isOutOfCycleMonth } from "./obligation_months.js";
import { attachColumnHelp } from "./column_help.js";
import { setTabCount, markTabSelected, setParam } from "./bn_list_ui.js";
import { emptyState, skeletonRows, renderQuickAmounts, actionBarRight, hideIfSingleGroup, formatDateTime, isoSortKey } from "./ui.js?v=20261231";
import { attachAmountInput, plainAmountText } from "./amount_input.js?v=20261213";
import { enhanceTable, revealRow } from "./bn_table_grid.js?v=20261229";
import { setBreakdown, stampsFor } from "./breakdown_data.js?v=20261228";
import { openWaiveFeeModal } from "./waive_fee_modal.js?v=20261211";
import { openReverseEntryModal } from "./reverse_entry_modal.js?v=20261214";

// ── Global state ────────────────────────────────────────────────────────────
let currentUser = null;
let selectedGroupId = null;
let adminGroups = [];
let members = [];
let allPayments = [];
let groupRules = null;
let currentTab = "pending";

// Activates the given payment tab (by data-tab value): updates the active
// button state, sets currentTab, and re-renders. Shared by the .payment-tab
// click listeners and the clickable stat tiles.
function activateTab(tabName) {
  const tabs = document.querySelectorAll(".payment-tab");
  tabs.forEach((t) => t.classList.remove("active"));
  const target = Array.from(tabs).find((t) => t.dataset.tab === tabName);
  if (target) target.classList.add("active");
  markTabSelected(Array.from(tabs), target || null);
  currentTab = tabName || "pending";
  renderCurrentTab();
}

const PAYMENT_ADMIN_ROLES = ["admin", "senior_admin", "treasurer"];
// C2b: who may reverse a counted entry (the server re-checks; this only hides the button).
const REVERSE_ROLES = ["senior_admin", "treasurer"];
const SETTLED_STATUSES = ["approved", "completed"];

// ── DOM elements (IDs kept identical to the Firebase original) ─────────────
const groupSelector = () => document.getElementById("groupSelector");
const pendingPaymentsList = () => document.getElementById("pendingPaymentsList");
const spinner = () => document.getElementById("spinner");

// ── Init ─────────────────────────────────────────────────────────────────────
/**
 * DATES_PLAN D2: "Month" and "Paid on" headings before "Actions". The page HTML is shared with a restyle, so they
 * are added here (once) before the grid reads the head. Before Actions so the page's nth-child(6) Details width
 * rule still hits Details.
 * @param {?HTMLTableElement} table
 */
function addPaymentDateHeads(table) {
  const row = table && table.tHead && table.tHead.rows[0];
  const actions = row && row.cells[row.cells.length - 1];
  if (!actions || row.querySelector("th[data-d2]")) return;
  for (const label of ["Month", "Paid on"]) {
    const th = document.createElement("th");
    th.dataset.d2 = "date";
    th.textContent = label;
    actions.before(th);
  }
}

export async function init() {
  setupEventListeners();
  // Spreadsheet view of the payments list. This page has no pager of its own, so the grid pages it (10/25/50/All).
  const paymentsTable = pendingPaymentsList()?.closest("table");
  addPaymentDateHeads(paymentsTable);
  if (paymentsTable) enhanceTable(paymentsTable, { label: "Payments" });
  // "Money by type" (C15): a "?" on each column; every head sorts and the All row (a totals row) always stays last.
  const byTypeTable = document.getElementById("moneyByTypeTable");
  if (byTypeTable) {
    attachColumnHelp(byTypeTable, BY_TYPE_HELP);
    enhanceTable(byTypeTable, { label: "Money by type", key: "money-by-type", pager: false });
  }
  const followupsTable = document.getElementById("followupsTable");
  if (followupsTable) {
    attachColumnHelp(followupsTable, FOLLOWUP_HELP);
    enhanceTable(followupsTable, { label: "Who to follow up on", key: "follow-up" });
  }
  try {
    currentUser = await requireSession(); // redirects to login on 401
  } catch (error) {
    handleApiError(error, "Could not verify your session.");
    return;
  }
  await loadAdminGroups();
  // Deep-link support: the admin dashboard's due-payment "Pay" buttons land
  // here with ?groupId=...&memberId=...&tab=record&paymentType=...&month=...
  // so the record modal opens pre-selected for the exact obligation.
  await applyUrlDeepLink();
}
if (!window.__bnSpa) {
  document.addEventListener("DOMContentLoaded", () => { init(); });
}

/**
 * Deep-link support: the admin dashboard's due-payment "Pay" buttons land here
 * with ?groupId=...&memberId=...&tab=record&paymentType=...&month=... so the
 * record modal opens pre-selected for the exact obligation. Runs after
 * loadAdminGroups() so the group selector and member list are populated.
 */
async function applyUrlDeepLink() {
  const params = new URLSearchParams(window.location.search);
  const groupId = params.get("groupId");
  const memberId = params.get("memberId");
  const tab = params.get("tab");
  const paymentType = params.get("paymentType");
  const month = params.get("month");

  /* NEITHER groupId NOR memberId IS REQUIRED ANY MORE.
     This used to bail out unless BOTH were present, so every link naming only a
     tab was discarded and landed on the default "Pending Approval" — the owner's
     report of being "sent to general pages". Two shapes exist in the app and
     both were broken:
       `?groupId=…&tab=arrears`  from the dashboard stat cards and info panels
       `?tab=arrears`            from the dashboard Quick Action cards, which
                                 name no group at all (admin_dashboard.html)
     A tab-only link means "this tab, whichever group I'm already on", so the
     group switch below is skipped rather than treated as a failure. */
  if (groupId) {
    // The group must be one the caller admins — never trust the URL blindly.
    const group = adminGroups.find((g) => (g.groupId || g.id) === groupId);
    if (!group) return;

    // Switch the group selector to the deep-linked group, and load THAT group's
    // data when it is not the one already on screen (the selector alone did not
    // reload, so a link for an admin's second group showed the first group's rows).
    const switching = selectedGroupId !== groupId;
    selectedGroupId = groupId;
    sessionStorage.setItem("selectedGroupId", groupId);
    const selector = groupSelector();
    if (selector) selector.value = groupId;
    if (switching) await loadGroupData();
  }

  /* `tab` was READ HERE AND NEVER USED — the variable was assigned and then
     dropped, so `?tab=arrears` did nothing even when a member WAS supplied.
     Applied before the member branch so a tab-only link still works. */
  if (tab && document.querySelector(`.payment-tab[data-tab="${CSS.escape(tab)}"]`)) {
    activateTab(tab);
  }

  // ?paymentId=... (from the Sheet view's pending list): scroll to that row and
  // mark it, so the admin lands on the exact payment to approve or reject.
  const paymentId = params.get("paymentId");
  if (paymentId) focusPaymentRow(paymentId);

  if (!memberId) return;

  // The member must be a real member of this group.
  const member = members.find((m) => m.uid === memberId);
  if (!member) return;

  // Open the record modal pre-selected for this member.
  openRecordPaymentModal(memberId);

  // Pre-select the payment type and month if provided.
  if (paymentType) {
    const typeSelect = document.getElementById("paymentType");
    if (typeSelect && Array.from(typeSelect.options).some((o) => o.value === paymentType)) {
      typeSelect.value = paymentType;
      const monthGroup = document.getElementById("monthSelectGroup");
      if (monthGroup) {
        monthGroup.style.display = paymentType === "monthly_contribution" ? "block" : "none";
      }
      // Obligations aren't loaded yet at this point (openRecordPaymentModal's
      // fetch is still in flight) — fail closed here; refreshRecordModal below
      // re-evaluates for real once the data (and the month, set next) land.
      updateAdvancedPaymentVisibility();
    }
  }

  if (month) {
    const monthSelect = document.getElementById("paymentMonth");
    if (monthSelect && Array.from(monthSelect.options).some((o) => o.value === month && !o.disabled)) {
      monthSelect.value = month;
    }
  }

  // Re-derive the owed panel + penalty for the pre-selected obligation. Also
  // re-evaluates the advanced-payment control now that obligations + month
  // are both settled.
  refreshRecordModal({reloadMonths: false});
}

function setupEventListeners() {
  groupSelector()?.addEventListener("change", async (e) => {
    selectedGroupId = e.target.value;
    if (selectedGroupId) {
      sessionStorage.setItem("selectedGroupId", selectedGroupId);
      await loadGroupData();
    }
  });

  // NOTE: manage_payments.html has no "#refreshBtn" (or any refresh control)
  // — confirmed absent, not fabricated. This listener is a documented no-op
  // via optional chaining until a real refresh control is added to the page.
  document.getElementById("refreshBtn")?.addEventListener("click", async () => {
    if (selectedGroupId) await loadGroupData();
  });

  // Action bar: ONE primary action (Record payment) and a More menu for the rest. Built here, once,
  // from the same handlers the old header buttons used.
  const bar = document.querySelector(".bn-actionbar");
  if (bar) {
    bar.querySelector(".bn-actionbar-right")?.remove();
    bar.appendChild(actionBarRight({
      primary: {label: "Record payment", onClick: () => openRecordPaymentModal()},
      more: [
        {label: "Payment details", onClick: () => openAllPaymentDetailsModal()},
        {label: "Edit rates in Rules > Group settings", onClick: () => openRulesGroupSettings()},
        {label: "Export to Excel", onClick: () => {
          if (!selectedGroupId) {
            showToast("Select a group first", "info");
            return;
          }
          downloadExport("exports.payments", {groupId: selectedGroupId});
        }},
      ],
    }));
  }
  document.getElementById("addPaymentInTabBtn")?.addEventListener("click", () => openRecordPaymentModal());

  setupModalCloseHandlers("recordPaymentModal", "closeRecordPaymentModal", "cancelRecordPayment");
  setupModalCloseHandlers("sendRemindersModal", "closeSendRemindersModal", "cancelSendReminders");
  setupModalCloseHandlers("allPaymentDetailsModal", "closeAllPaymentDetailsModal", "closeAllPaymentDetailsModal");

  document.getElementById("recordPaymentForm")?.addEventListener("submit", handleRecordPayment);
  document.getElementById("sendRemindersForm")?.addEventListener("submit", handleSendReminders);

  document.querySelectorAll(".payment-tab").forEach((tab) => {
    tab.addEventListener("click", () => {
      activateTab(tab.dataset.tab || "pending");
      setParam("tab", tab.dataset.tab || "pending");
    });
  });

  document.getElementById("filterByMember")?.addEventListener("change", renderCurrentTab);
  document.getElementById("filterByPaymentType")?.addEventListener("change", renderCurrentTab);
  document.getElementById("filterByMonth")?.addEventListener("change", renderCurrentTab);
  document.getElementById("acctPeriodFilter")?.addEventListener("change", loadByType);
  document.getElementById("acctRemindAll")?.addEventListener("click", () => openSendRemindersModal());
  document.getElementById("clearFiltersBtn")?.addEventListener("click", () => {
    const memberFilter = document.getElementById("filterByMember");
    const typeFilter = document.getElementById("filterByPaymentType");
    const monthFilter = document.getElementById("filterByMonth");
    if (memberFilter) memberFilter.value = "all";
    if (typeFilter) typeFilter.value = "all";
    if (monthFilter) monthFilter.value = "all";
    renderCurrentTab();
  });

  // Record-payment form: show/hide the month select for monthly contributions
  // and the "advanced payment" checkbox (monthly only, matches
  // record_payment's isAdvancedPayment contract).
  document.getElementById("paymentType")?.addEventListener("change", (e) => {
    const monthGroup = document.getElementById("monthSelectGroup");
    const isMonthly = e.target.value === "monthly_contribution";
    if (monthGroup) monthGroup.style.display = isMonthly ? "block" : "none";

    // Obligations for the current member are still cached from before this
    // type change, so this re-evaluates immediately (no flash of stale
    // state); refreshRecordModal below re-confirms once its fetch resolves.
    updateAdvancedPaymentVisibility();

    refreshRecordModal();
  });

  // The owed info depends on WHO is paying and WHICH month, not just the type.
  // A new member invalidates the cached obligations, so the month list is rebuilt
  // from THAT member's position — otherwise it would still show the last
  // member's paid/unpaid months.
  document.getElementById("memberSelect")?.addEventListener("change", () => {
    recordModalObligations = null;
    // Cache just went stale — fail closed (hidden, unchecked) until
    // refreshRecordModal's fetch below lands the new member's real position.
    updateAdvancedPaymentVisibility();
    refreshRecordModal();
  });
  // The month list itself does not change when the month changes — only the
  // owed panel and the penalty do. Rebuilding it here would fight the select.
  document.getElementById("paymentMonth")?.addEventListener("change", () => {
    // Obligations are already cached for this member; the newly selected
    // month's due date can be re-checked immediately.
    updateAdvancedPaymentVisibility();
    refreshRecordModal({reloadMonths: false});
  });

  // "Apply Interest/Penalty" — see updatePenaltyBreakdown() for what it means.
  document.getElementById("applyInterestCheckbox")?.addEventListener("change", updatePenaltyBreakdown);
  // The breakdown's base figure is whatever the admin has typed so far.
  const paymentAmountInput = document.getElementById("paymentAmount");
  if (paymentAmountInput) attachAmountInput(paymentAmountInput);   // thousands commas as you type
  paymentAmountInput?.addEventListener("input", updatePenaltyBreakdown);

  document.getElementById("recordPaymentPOP")?.addEventListener("change", (e) => {
    const file = e.target.files?.[0];
    const preview = document.getElementById("recordPaymentPOPPreview");
    const nameEl = document.getElementById("recordPaymentPOPFileName");
    if (file) {
      if (nameEl) nameEl.textContent = file.name;
      if (preview) preview.style.display = "block";
    } else {
      if (nameEl) nameEl.textContent = "";
      if (preview) preview.style.display = "none";
    }
  });

  document.getElementById("reminderRecipient")?.addEventListener("change", (e) => {
    const specificGroup = document.getElementById("specificMemberGroup");
    if (specificGroup) specificGroup.style.display = e.target.value === "specific" ? "block" : "none";
    updateReminderPreview();
  });
  document.getElementById("specificMemberSelect")?.addEventListener("change", updateReminderPreview);

  document.getElementById("reminderMessageTemplate")?.addEventListener("change", (e) => {
    const textarea = document.getElementById("reminderMessage");
    if (!textarea) return;
    const templates = {
      gentle: "Hello,\n\nThis is a friendly reminder about your outstanding payments. Please settle your arrears at your earliest convenience.\n\nThank you for your cooperation.",
      urgent: "IMPORTANT REMINDER\n\nYou have outstanding payments. Please make payment immediately to avoid additional penalties.\n\nContact the group administrator if you need assistance.",
      custom: "",
    };
    textarea.value = templates[e.target.value] || "";
  });

  document.getElementById("paymentDetailsMemberFilter")?.addEventListener("change", renderAllPaymentDetailsTable);
  document.getElementById("paymentDetailsClearFilterBtn")?.addEventListener("click", () => {
    const filter = document.getElementById("paymentDetailsMemberFilter");
    if (filter) filter.value = "all";
    renderAllPaymentDetailsTable();
  });
}

function setupModalCloseHandlers(modalId, closeBtn1, closeBtn2) {
  const closeModal = () => hideModal(modalId);
  document.getElementById(closeBtn1)?.addEventListener("click", (e) => {
    e.preventDefault();
    closeModal();
  });
  document.getElementById(closeBtn2)?.addEventListener("click", (e) => {
    e.preventDefault();
    closeModal();
  });
  document.getElementById(modalId)?.addEventListener("click", (e) => {
    if (e.target.id === modalId) closeModal();
  });
}

// ── Load the caller's admin groups ──────────────────────────────────────────
async function loadAdminGroups() {
  showSpinner(true);
  try {
    const groups = await listMyGroups();
    adminGroups = groups.filter((g) => PAYMENT_ADMIN_ROLES.includes(g.myRole));

    const selector = groupSelector();
    if (selector) {
      selector.textContent = "";
      const placeholder = document.createElement("option");
      placeholder.value = "";
      placeholder.textContent = "Select a group...";
      selector.appendChild(placeholder);

      adminGroups.forEach((group) => {
        const option = document.createElement("option");
        option.value = group.groupId || group.id;
        option.textContent = group.groupName || group.name || "Unnamed group";
        selector.appendChild(option);
      });
    }

    if (adminGroups.length === 0) {
      showToast("You are not an admin of any groups", "warning");
      return;
    }

    const sessionGroupId = sessionStorage.getItem("selectedGroupId");
    const match = adminGroups.find((g) => (g.groupId || g.id) === sessionGroupId);
    const chosen = match || adminGroups[0];
    selectedGroupId = chosen.groupId || chosen.id;
    sessionStorage.setItem("selectedGroupId", selectedGroupId);
    if (selector) selector.value = selectedGroupId;
    hideIfSingleGroup(selector);

    await loadGroupData();
  } catch (error) {
    handleApiError(error, "Failed to load groups");
  } finally {
    showSpinner(false);
  }
}

// ── Load group data ──────────────────────────────────────────────────────────
async function loadGroupData() {
  if (!selectedGroupId) return;
  // Content-shaped placeholders while the data is in flight, so the table
  // holds its shape instead of collapsing and snapping back.
  const list = pendingPaymentsList();
  if (list) {
    list.textContent = "";
    list.appendChild(skeletonRows(5, 5));
  }
  showSpinner(true);
  try {
    await loadMembers();
    await loadPayments();
    await loadGroupRules();
    // Load compliance BEFORE rendering the accountant summary, so the "All
    // caught up" banner can use the server's complete picture (including seed
    // money) rather than just the payments list (which only has rows for
    // payments that have been recorded).
    await loadCompliance();
    await loadByType();
    renderAccountantSummary();
    renderCurrentTab();
    renderPendingPreview();
  } catch (error) {
    handleApiError(error, "Failed to load group data");
  } finally {
    showSpinner(false);
  }
}

async function loadMembers() {
  try {
    const data = await apiGet("members.list", {groupId: selectedGroupId});
    members = Array.isArray(data && data.members) ? data.members : [];
    populateMemberDropdowns();
  } catch (error) {
    members = [];
    handleApiError(error, "Failed to load members");
  }
}

function populateMemberDropdowns() {
  const dropdownIds = ["memberSelect", "filterByMember", "specificMemberSelect", "paymentDetailsMemberFilter"];
  dropdownIds.forEach((id) => {
    const dropdown = document.getElementById(id);
    if (!dropdown) return;
    dropdown.textContent = "";

    if (id === "filterByMember" || id === "paymentDetailsMemberFilter") {
      const allOption = document.createElement("option");
      allOption.value = "all";
      allOption.textContent = "All members";
      dropdown.appendChild(allOption);
    } else {
      const placeholder = document.createElement("option");
      placeholder.value = "";
      placeholder.textContent = "Choose a member...";
      dropdown.appendChild(placeholder);
    }

    members.forEach((m) => {
      const option = document.createElement("option");
      option.value = m.uid;
      option.textContent = m.fullName || "Unknown";
      dropdown.appendChild(option);
    });
  });
}

// The month ENUM, in calendar order — matches PAYMENT_MONTHS server-side.
const PAYMENT_MONTH_NAMES = [
  "January", "February", "March", "April", "May", "June",
  "July", "August", "September", "October", "November", "December",
];

/**
 * Fill the "Filter by Month" control and reveal its container.
 *
 * The select shipped with only an "All Months" placeholder and no code ever
 * added an option or un-hid #monthFilterContainer, so the filter at
 * applyFilters() could never match anything — a dead control, same defect as the
 * record modal's month select.
 */
function populateMonthFilter() {
  const select = document.getElementById("filterByMonth");
  const container = document.getElementById("monthFilterContainer");
  if (!select) return;

  const previous = select.value;
  select.textContent = "";

  const all = document.createElement("option");
  all.value = "all";
  all.textContent = "All months";
  select.appendChild(all);

  // Only months the group actually has contribution rows for — offering a
  // filter that can only ever return nothing is worse than not offering it.
  const present = new Set(
    allPayments
      .filter((p) => p.month)
      .map((p) => String(p.month))
  );
  PAYMENT_MONTH_NAMES.filter((m) => present.has(m)).forEach((m) => {
    const option = document.createElement("option");
    option.value = m;
    option.textContent = m;
    select.appendChild(option);
  });

  select.value = Array.from(select.options).some((o) => o.value === previous)
    ? previous
    : "all";

  if (container) container.style.display = present.size ? "" : "none";
}

async function loadPayments() {
  try {
    const data = await apiGet("payments.list", {groupId: selectedGroupId});
    allPayments = Array.isArray(data && data.payments) ? data.payments : [];
  } catch (error) {
    allPayments = [];
    handleApiError(error, "Failed to load payments");
  }
  // Depends on the rows just loaded — the filter only offers months that exist.
  populateMonthFilter();
}

async function loadGroupRules() {
  try {
    const data = await apiGet("rules.get", {groupId: selectedGroupId});
    groupRules = (data && (data.rules || data.groupRules)) || data || {};
  } catch (error) {
    groupRules = null;
    handleApiError(error, "Failed to load group rules");
  }
}

// ── Money by type (SIMPLIFY_PLAN C15, owner 2026-12-08) ──────────────────────
// ONE table from ONE server read (payments.byType): seed money, monthly
// contributions, service fee, late fees and All types, for the period picked.
// Every figure is the server's own string; the browser adds nothing up.

/** The existing tab each "Money by type" row opens. */
const BY_TYPE_TAB = {
  seed_money: "seed",
  monthly_contribution: "monthly",
  service_fee: "servicefee",
  late_fees: "arrears",
};

/** The "?" on each column: what it counts, from where, for which period. */
const BY_TYPE_HELP = {
  "Expected": "What the group's rules have asked active members for so far. This month: this month's "
    + "contribution plus any seed money or service fee due this month. This year and Whole cycle: everything "
    + "the cycle has asked for up to today (the cycle is counted within this calendar year, so the two match). "
    + "Months closed at a share-out are not counted. Late fees: the fees charged, paid plus still owed.",
  "Paid": "Approved payments toward what is expected in this row, from the payment records. Payments waiting "
    + "for approval are not counted. Late fees: contribution late fees paid.",
  "Still to pay": "What members still owe of it today, late or not yet due, for the period picked. Hover or "
    + "tap the figure to see how much of it is already past its due date. Late fees: what is still unpaid today.",
};

/** The "?" on each follow-up column: what it counts, from where, for which period. */
const FOLLOWUP_HELP = {
  "Member": "Members who still owe money to the group today. BEHIND means some of it is past its due date.",
  "What's missing": "What each member has not paid yet, with its month, from the group's rules and the approved payments. Seed money first. Detail splits it into overdue and not yet due.",
  "Owed": "Everything this member still owes today for the cycle so far, late or not yet due. Hover or tap the figure for the overdue and not-yet-due parts.",
  "Overdue since": "The oldest due date this member has missed and not paid, from the group's rules. A dash means nothing is past its due date yet.",
  "Days late": "Days since that oldest missed due date, counted by the server today. A dash means nothing is late yet.",
  "Late fees": "Late fees this member has not paid yet, this year, from the group's late-fee rule. The same figure the member sees on their own payments page. A dash means none.",
  "Last paid": "The date of this member's most recent approved payment in this group (seed money, contribution or service fee). Loan repayments, late-fee payments and payments waiting for approval are not counted. A dash means none yet.",
};

/** A server money string that is exactly zero ("0", "0.00"): shown as a dash. Display only, nothing is computed. */
const isZeroMoney = (v) => v == null || v === "" || /^-?0+(\.0+)?$/.test(String(v).trim());
const moneyOrDash = (v) => (isZeroMoney(v) ? "—" : formatCurrency(v));

/** Latest payments.byType response for the selected group and period, or null. */
let byTypeData = null;
/** Bumped on every load; only the newest reply may draw the table. */
let byTypeRequestSeq = 0;

/** Load the "Money by type" figures for the picked period. */
async function loadByType() {
  if (!selectedGroupId) return;
  const seq = ++byTypeRequestSeq;
  const groupAtCall = selectedGroupId;
  const period = document.getElementById("acctPeriodFilter")?.value || "month";
  let data = null;
  try {
    data = await apiGet("payments.byType", {groupId: groupAtCall, period});
  } catch (error) {
    data = null;
  }
  // A quicker, later pick (another period or group) already asked again: this older reply is dropped.
  if (seq !== byTypeRequestSeq) return;
  if (groupAtCall !== selectedGroupId) return; // the admin picked another group meanwhile
  byTypeData = data;
  renderByType();
}

/** Open the existing list tab for a type and scroll to it. */
function openTypeTab(type) {
  const tab = BY_TYPE_TAB[type];
  if (!tab) return;
  const button = document.querySelector(`.payment-tab[data-tab="${tab}"]`);
  if (button) button.style.display = ""; // the Service fee tab ships hidden
  activateTab(tab);
  setParam("tab", tab);
  document.getElementById("paymentsListSection")?.scrollIntoView({behavior: "smooth", block: "start"});
}

/**
 * The heading and the one line under the "at a glance" table (owner 2026-12-10), read from the server reply (period,
 * year, month, cycleSince, asOf, and the All row's receivedInPeriod). The heading names the period; the line says
 * what was received in it, for any month, as the server's own figure (nothing added or taken away here).
 * @param {HTMLElement} body the table body (the line goes right after the table box)
 */
function renderByTypeWhen(body) {
  const d = byTypeData;
  const title = document.getElementById("acctByTypeTitle");
  if (title) {
    title.textContent = !d ? "At a glance"
      : d.period === "month" ? `${d.month} ${d.year} at a glance`
        : d.period === "year" ? `${d.year} so far at a glance`
          : "Whole cycle at a glance";
  }
  const box = body.closest(".money-by-type") || body.closest("table");
  if (!box || !box.parentElement) return;
  let line = box.parentElement.querySelector(":scope > .bn-stat-sub[data-as-of]");
  if (!line) {
    line = document.createElement("p");
    line.className = "bn-stat-sub";
    line.dataset.asOf = "";
    box.after(line);
  }
  const all = Array.isArray(d?.rows) ? d.rows.find((r) => r.type === "all") : null;
  if (!d || !d.asOf || !all) {
    line.textContent = "";
    return;
  }
  const today = formatDateTime(String(d.asOf).slice(0, 10));
  const when = d.period === "month" ? `${d.month} ${d.year}`
    : d.period === "year" ? `${d.year} so far (1 Jan – ${today})`
      : (d.cycleSince ? `this cycle (${formatDateTime(d.cycleSince)}, the last share-out – ${today})` : `all time to ${today}`);
  const scope = d.period === "month" ? "" : ` Expected and Still to pay count ${d.year} so far.`;
  line.textContent = `Money received in ${when}, for any month: ${formatCurrency(all.receivedInPeriod ?? "0.00")}.${scope} As of ${formatDateTime(d.asOf)}.`;
}

/** Render the "at a glance" rows; the bold All row stays last (the grid never sorts it). */
function renderByType() {
  const body = document.getElementById("moneyByTypeBody");
  if (!body) return;
  body.textContent = "";
  renderByTypeWhen(body);
  const rows = Array.isArray(byTypeData?.rows) ? byTypeData.rows : [];
  if (!rows.length) {
    const tr = document.createElement("tr");
    const td = document.createElement("td");
    td.colSpan = 4;
    td.style.cssText = "text-align: center; color: var(--bn-gray);";
    td.textContent = "The money figures could not be loaded. Reload the page to try again.";
    tr.appendChild(td);
    body.appendChild(tr);
    return;
  }
  // Same server fields as before: Due so far -> Expected, Paid, Still owed -> Still to pay. A zero shows as a dash.
  const cols = [
    ["Expected", "dueSoFar"],
    ["Paid", "paid"],
    ["Still to pay", "stillOwed"],
  ];
  for (const r of rows) {
    const tr = document.createElement("tr");
    tr.dataset.type = String(r.type);
    const nameTd = document.createElement("td");
    nameTd.setAttribute("data-label", "Type");
    if (r.type === "all") {
      tr.className = "is-total";
      tr.setAttribute("data-bntg-skip", ""); // totals row: the grid leaves it last
      nameTd.textContent = r.label || "All types";
    } else {
      const link = document.createElement("a");
      link.href = "#paymentsListSection";
      link.textContent = r.label;
      link.addEventListener("click", (e) => {
        e.preventDefault();
        e.stopPropagation();
        openTypeTab(r.type);
      });
      nameTd.appendChild(link);
      tr.classList.add("is-clickable");
      tr.addEventListener("click", () => openTypeTab(r.type));
    }
    tr.appendChild(nameTd);
    for (const [label, key] of cols) {
      const td = document.createElement("td");
      td.className = "cell-right";
      td.setAttribute("data-label", label);
      td.textContent = moneyOrDash(r[key]);
      // STORY_PLAN S1: an All types total shows the type figures behind it (each the server's own row).
      if (r.type === "all") {
        setBreakdown(td, rows.filter((x) => x.type !== "all")
          .map((x) => ({ label: x.label, value: moneyOrDash(x[key]) }))
          .concat(key === "stillOwed" && !isZeroMoney(r.overdue)
            ? [{ label: "Past its due date (overdue)", value: formatCurrency(r.overdue) }] : []));
      } else if (key === "stillOwed" && !isZeroMoney(r.overdue)) {
        // The overdue part lives here, in the hover slip, not in a column of its own (the server's own figure).
        setBreakdown(td, [{ label: "Past its due date (overdue)", value: formatCurrency(r.overdue) }]);
      }
      tr.appendChild(td);
    }
    body.appendChild(tr);
  }
}

/** Latest payments.compliance response for the selected group, or null. */
let complianceData = null;

/**
 * Latest payments.groupArrears response, or null.
 *
 * The Accounting Summary needs it: compliance answers "what is still owed",
 * but it carries NO penalty figure at all, so the summary could state a group's
 * receivable while silently omitting MWK 258,200.00 of accrued penalties. An
 * accounting summary that leaves out a quarter of a million kwacha of charges
 * is not a summary.
 */
let groupArrearsData = null;

/**
 * Load the group's rule-based position for the current month — what the rules
 * say SHOULD come in, what actually has, and exactly who is short. Every figure
 * is computed server-side; this only renders.
 */
async function loadCompliance() {
  if (!selectedGroupId) return;
  const [comp, arrears] = await Promise.all([
    apiGet("payments.compliance", {groupId: selectedGroupId}).catch(() => null),
    apiGet("payments.groupArrears", {groupId: selectedGroupId}).catch(() => null),
  ]);
  // A group with no rules configured yet legitimately has nothing to compare
  // against — that's not an error worth interrupting the page for.
  complianceData = comp;
  groupArrearsData = arrears && arrears.totalArrears != null ? arrears : null;
  // The Arrears headline waits on groupArrears, so refresh it once that lands.
  // The Accounting Summary quotes both of these, so it has to re-render once
  // they land — otherwise it shows its first-paint figures forever.
  renderAccountantSummary();
}

/**
 * Plain-language explanation of HOW a live penalty was arrived at, so the
 * figure is never an unexplained number. Handles both configured modes:
 * 'fixed' (a flat amount per day) and 'percentage' (a rate per day or month).
 * Falls back to the day-count alone when the server sends no type — older
 * responses, and the all-zero "nothing owed" shape.
 * @param {Object} penalty the payment.penalty object from the server
 * @return {string}
 */
function describePenaltyBasis(penalty) {
  const periods = Number(penalty.periodsCharged ?? penalty.daysCharged ?? 0);
  if (penalty.penaltyType === "percentage" && penalty.rate) {
    const unit = penalty.ratePeriod === "month" ? "month" : "day";
    return `${penalty.rate}% of arrears x ${periods} ${unit}${periods === 1 ? "" : "s"}`;
  }
  if (penalty.penaltyType === "fixed" || penalty.dailyAmount) {
    return `${periods} day${periods === 1 ? "" : "s"} at ${formatCurrency(penalty.dailyAmount)}/day`;
  }
  return `${periods} day${periods === 1 ? "" : "s"} late`;
}

/**
 * The "Service fee" tab ships hidden. Show it exactly when the group has service-fee payments or a member
 * still owes one, so a group that collects the fee can open that list. (The category cards that used to
 * link to this tab are gone; the tabs are the way in.)
 */
function revealServiceFeeTab() {
  const behindRows = Array.isArray(complianceData?.behind) ? complianceData.behind : [];
  const hasServiceFee =
    allPayments.some((p) => String(p.paymentType) === "service_fee") ||
    behindRows.some((b) => (Array.isArray(b.missing) ? b.missing : []).some((m) => /service/i.test(m)));
  const serviceFeeTab = document.querySelector('.payment-tab[data-tab="servicefee"]');
  if (serviceFeeTab && hasServiceFee) serviceFeeTab.style.display = "";
}

function renderAccountantSummary() {
  const section = document.getElementById("accountantSummary");
  if (!section) return;
  if (!allPayments.length && !members.length) {
    section.style.display = "none";
    return;
  }
  section.style.display = "";

  /* WHO OWES WHAT — the SERVER's own list, not a re-summation here.
     `compliance.behind[]` reconciles BY CONSTRUCTION: sum(owed) ===
     toDate.outstanding, and each row carries its own overdue / notYetDue
     split. */
  const behind = Array.isArray(complianceData?.behind) ? complianceData.behind : [];
  const followups = behind
    .map((b) => ({
      uid: b.uid,
      name: b.name || memberName(b.uid),
      amt: numberOf(b.owed),
      overdue: numberOf(b.overdue),
      notYetDue: numberOf(b.notYetDue),
      isOverdue: !!b.isOverdue,
      missing: Array.isArray(b.missing) ? b.missing : [],
      overdueMissing: Array.isArray(b.overdueMissing) ? b.overdueMissing : [],
      // The server's own oldest past-due item (items[] come oldest first): its due date and days late.
      overdueSince: (Array.isArray(b.items) ? b.items.find((i) => i && i.isOverdue) : null)?.dueDate ?? null,
      daysLate: (Array.isArray(b.items) ? b.items.find((i) => i && i.isOverdue) : null)?.daysLate ?? null,
      // The server's own per-member figures: unpaid late fees (money string) and last approved payment date.
      lateFees: b.lateFees ?? null,
      lateFeesError: b.lateFeesError ?? null,
      lastPaidAt: b.lastPaidAt ?? null,
    }))
    // Most overdue first (days late, as the server counted them), then who owes most; display order only.
    .sort((a, b) => (Number(b.daysLate ?? -1) - Number(a.daysLate ?? -1)) || (b.amt - a.amt));
  const penaltyStr = groupArrearsData ? String(groupArrearsData.penaltyAccrued) : null;

  revealServiceFeeTab();

  // Follow-up list: a table (10 per page, sortable) through the shared grid, filled here.
  const fu = document.getElementById("acctFollowups");
  const fuBody = document.getElementById("followupsBody");
  if (fu && fuBody) {
    fuBody.textContent = "";
    const head = fu.querySelector(".acct-followups-head");
    const box = document.getElementById("followupsBox");
    const line = document.getElementById("acctFollowLine");
    const has = followups.length > 0;
    fu.hidden = !(has || complianceData);
    if (head) head.hidden = !has;
    if (box) box.hidden = !has;
    if (line) {
      // ONE line: how many owe and the late fees on top. The amounts are on the "Still owed" card and in the rows.
      const lateN = followups.filter((f) => f.isOverdue).length;
      line.textContent = !has
        ? "Nobody owes money right now."
        : `${followups.length} member${followups.length === 1 ? "" : "s"} owe money` +
          (lateN ? ` (${lateN} overdue)` : "") +
          (penaltyStr != null && numberOf(penaltyStr) > 0 ? `. Late fees on top: ${formatCurrency(penaltyStr)}.` : ".");
    }
    for (const f of followups) fuBody.appendChild(buildFollowupRow(f));
  }
}

/**
 * One follow-up table row, built ENTIRELY from the server's `compliance.behind[]` entry for that member (never from
 * the payments list: that column carries rows the group is not yet owed). Seed money is the entry obligation and is
 * listed first. Overdue since and Days late are the server's own (the oldest past-due item); Late fees and Last paid
 * are the server's own per-member `lateFees` / `lastPaidAt` (shown, never computed here).
 *
 * @param {{uid:string, name:string, amt:number, overdue:number, notYetDue:number, isOverdue:boolean,
 *          missing:string[], overdueMissing:string[], overdueSince:?string, daysLate:?number,
 *          lateFees:?string, lateFeesError:?string, lastPaidAt:?string}} f
 * @return {HTMLTableRowElement}
 */
function buildFollowupRow(f) {
  // Display only: "September contribution · October contribution" reads "Sep · Oct contribution" in the table cell.
  // Items that are not "<Month> <what>" stay as the server wrote them; Detail below lists every item in full.
  const MONTHS_FULL = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];
  const shortMissing = (items) => {
    const groups = [];
    for (const item of items) {
      const m = /^([A-Za-z]+) (.+)$/.exec(String(item));
      const mi = m ? MONTHS_FULL.indexOf(m[1]) : -1;
      if (mi < 0) { groups.push({ plain: String(item) }); continue; }
      let g = groups.find((x) => x.what === m[2]);
      if (!g) { g = { what: m[2], months: [] }; groups.push(g); }
      g.months.push(m[1].slice(0, 3));
    }
    return groups.map((g) => (g.plain ? g.plain : `${g.months.join(" · ")} ${g.what}`)).join(" · ");
  };

  const tr = document.createElement("tr");
  const cell = (label, cls) => {
    const td = document.createElement("td");
    td.setAttribute("data-label", label);
    if (cls) td.className = cls;
    tr.appendChild(td);
    return td;
  };

  const overdueSet = new Set(f.overdueMissing);
  const missing = [...f.missing].sort((a, b) => (/seed/i.test(a) ? 0 : 1) - (/seed/i.test(b) ? 0 : 1));

  // Member (+ BEHIND stamp: the server says this member has money past its due date)
  const nameTd = cell("Member");
  const name = document.createElement("span");
  name.className = "followup-name";
  name.textContent = f.name;
  nameTd.appendChild(name);
  for (const s of stampsFor({ behind: f.isOverdue }, { behind: "Has money past its due date." })) nameTd.appendChild(s);

  // What's missing: the items with their months, as the cards listed them; Detail opens the split under it.
  const missTd = cell("What's missing", "cell-stack");
  const summary = document.createElement("span");
  summary.textContent = missing.length ? shortMissing(missing) : "Nothing missing";
  missTd.appendChild(summary);

  // Owed (hover: the overdue / not yet due split, the server's own figures)
  const owedTd = cell("Owed", "cell-right");
  owedTd.textContent = formatCurrency(f.amt);
  setBreakdown(owedTd, [
    f.overdue > 0 ? { label: "Overdue", value: formatCurrency(f.overdue) } : null,
    f.notYetDue > 0 ? { label: "Not yet due", value: formatCurrency(f.notYetDue) } : null,
  ]);

  // Overdue since + Days late (blank when nothing is past its due date yet)
  const sinceTd = cell("Overdue since");
  sinceTd.textContent = f.overdueSince ? formatDateTime(f.overdueSince) : "—";
  if (f.overdueSince) sinceTd.dataset.sort = isoSortKey(f.overdueSince);
  const lateTd = cell("Days late", "cell-right");
  lateTd.textContent = f.daysLate != null && f.isOverdue ? String(f.daysLate) : "—";

  // Late fees (unpaid, the server's figure) + Last paid (latest approved payment); a dash when none
  const feesTd = cell("Late fees", "cell-right");
  feesTd.textContent = moneyOrDash(f.lateFees);
  // The server could not work the late fees out (the group's late-fee rule is incomplete): dash, reason on hover.
  if (f.lateFeesError) feesTd.title = f.lateFeesError;
  const paidTd = cell("Last paid");
  paidTd.textContent = f.lastPaidAt ? formatDateTime(f.lastPaidAt) : "—";
  if (f.lastPaidAt) paidTd.dataset.sort = isoSortKey(f.lastPaidAt);

  // Actions: Detail, Remind (as before)
  const actTd = cell("Actions");
  const toggleBtn = document.createElement("button");
  toggleBtn.type = "button";
  toggleBtn.className = "btn btn-ghost btn-sm";
  toggleBtn.textContent = "Detail";
  const payBtn = document.createElement("button");
  payBtn.type = "button";
  payBtn.className = "btn btn-ghost btn-sm";
  payBtn.textContent = "Remind";
  payBtn.addEventListener("click", () => openSendRemindersModal());
  actTd.append(payBtn, toggleBtn);

  // Detail: each missing obligation, split by whether it is actually late (inside the What's missing cell, so the
  // grid still pages and sorts the rows).
  const detail = document.createElement("div");
  detail.className = "acct-followup-detail cell-detail";
  detail.hidden = true;
  toggleBtn.addEventListener("click", () => {
    detail.hidden = !detail.hidden;
    toggleBtn.textContent = detail.hidden ? "Detail" : "Hide detail";
  });
  const addGroup = (heading, items, isLate) => {
    if (!items.length) return;
    const h = document.createElement("div");
    h.className = "followup-detail-head" + (isLate ? " is-late" : "");
    h.textContent = heading;
    detail.appendChild(h);
    for (const label of items) {
      const item = document.createElement("div");
      item.className = "followup-detail-item";
      const isSeed = /seed/i.test(label);
      const l = document.createElement("span");
      l.textContent = isSeed ? `${label} (entry obligation)` : label;
      const r = document.createElement("span");
      r.className = "followup-detail-note";
      r.textContent = isLate ? "past its due date" : "due later this cycle";
      item.append(l, r);
      detail.appendChild(item);
    }
  };
  addGroup("Overdue", missing.filter((m) => overdueSet.has(m)), true);
  addGroup("Not yet due", missing.filter((m) => !overdueSet.has(m)), false);
  const foot = document.createElement("div");
  foot.className = "followup-detail-item followup-detail-total";
  const fl = document.createElement("span");
  fl.textContent = "Still owed by this member";
  const fr = document.createElement("span");
  fr.textContent = formatCurrency(f.amt);
  foot.append(fl, fr);
  detail.appendChild(foot);
  missTd.appendChild(detail);
  return tr;
}

// ── Tab rendering ────────────────────────────────────────────────────────────
function memberName(uid) {
  return members.find((m) => m.uid === uid)?.fullName || "Unknown";
}

function filteredPayments() {
  let filtered;
  switch (currentTab) {
    case "pending":
      filtered = allPayments.filter((p) => p.approvalStatus === "pending");
      break;
    case "seed":
      filtered = allPayments.filter((p) => p.paymentType === "seed_money");
      break;
    case "monthly":
      filtered = allPayments.filter((p) => p.paymentType === "monthly_contribution");
      break;
    case "servicefee":
      filtered = allPayments.filter((p) => p.paymentType === "service_fee");
      break;
    case "arrears":
      filtered = allPayments.filter((p) => numberOf(p.arrears) > 0);
      break;
    case "recent":
      filtered = [...allPayments].sort((a, b) => new Date(b.createdAt || 0) - new Date(a.createdAt || 0));
      break;
    default:
      filtered = allPayments;
  }

  const memberFilter = document.getElementById("filterByMember")?.value;
  if (memberFilter && memberFilter !== "all") {
    filtered = filtered.filter((p) => p.uid === memberFilter);
  }
  const typeFilter = document.getElementById("filterByPaymentType")?.value;
  if (typeFilter && typeFilter !== "all") {
    filtered = filtered.filter((p) => p.paymentType === typeFilter);
  }
  const monthFilter = document.getElementById("filterByMonth")?.value;
  if (monthFilter && monthFilter !== "all") {
    filtered = filtered.filter((p) => p.month === monthFilter);
  }

  return filtered;
}

/**
 * The empty state for a tab, as a full-width table row. Each tab gets wording
 * and an action that actually fit its situation — an empty "arrears" tab is
 * GOOD news and should say so, while an empty "pending" tab means there is
 * simply nothing awaiting approval. Previously every tab showed the same
 * dead-end "No <tab> payments found".
 * @param {string} tab
 * @return {HTMLElement}
 */
function emptyStateRow(tab) {
  const tr = document.createElement("tr");
  const td = document.createElement("td");
  td.colSpan = 5;
  td.style.padding = "0";

  const record = {
    label: "Record a payment",
    variant: "accent",
    onClick: () => openRecordPaymentModal(),
  };

  const byTab = {
    pending: {
      title: "Nothing awaiting approval",
      description: "Every submitted payment has been reviewed.",
      good: true,
      actions: [record],
    },
    arrears: {
      title: "No one owes anything",
      description: "Every member has paid everything recorded so far.",
      good: true,
      actions: [],
    },
    seed: {
      title: "No seed money recorded yet",
      description: "Seed money is the joining contribution each member pays once.",
      actions: [record],
    },
    monthly: {
      title: "No monthly contributions yet",
      description: "Monthly contributions will appear here as members pay them.",
      actions: [record],
    },
    servicefee: {
      title: "No service fees recorded",
      description: "Service fees appear here once the group starts collecting them.",
      actions: [record],
    },
    recent: {
      title: "No payment activity yet",
      description: "Recorded payments will show here, newest first.",
      actions: [record],
    },
  };

  td.appendChild(emptyState(byTab[tab] || byTab.recent));
  tr.appendChild(td);
  return tr;
}

/** Count pills on the tabs: every row behind each tab, before the member/type/month filters. */
function updateTabCounts() {
  const counts = {
    pending: allPayments.filter((p) => p.approvalStatus === "pending").length,
    seed: allPayments.filter((p) => p.paymentType === "seed_money").length,
    monthly: allPayments.filter((p) => p.paymentType === "monthly_contribution").length,
    servicefee: allPayments.filter((p) => p.paymentType === "service_fee").length,
    arrears: allPayments.filter((p) => numberOf(p.arrears) > 0).length,
    recent: allPayments.length,
  };
  document.querySelectorAll(".payment-tab").forEach((t) => setTabCount(t, counts[t.dataset.tab] ?? 0));
}

function renderCurrentTab() {
  const container = pendingPaymentsList();
  if (!container) return;
  updateTabCounts();

  const filtered = filteredPayments();
  container.textContent = "";

  if (filtered.length === 0) {
    container.appendChild(emptyStateRow(currentTab));
    return;
  }

  filtered.forEach((payment) => container.appendChild(createPaymentRow(payment)));
}

function renderPendingPreview() {
  const list = document.getElementById("pendingPaymentsList");
  if (!list || currentTab !== "pending") return;
  renderCurrentTab();
}

// NOTE (dead-code removal): a renderRecentPreview() used to target a
// "#recentPaymentsList" element that never existed in manage_payments.html
// (only "#pendingPaymentsList" does) — it always
// bailed at `if (!list) return` and was unreachable in practice. The
// "Recent" tab is fully served by the .payment-tab click handler ->
// filteredPayments() (case "recent") -> renderCurrentTab(), which renders
// into the real "#pendingPaymentsList" container. Removed as unreachable
// dead code; nothing else called renderRecentPreview().

const PAYMENT_TYPE_LABELS = {
  seed_money: "Seed money",
  monthly_contribution: "Monthly contribution",
  service_fee: "Service fee",
};

/**
 * Renders one payment as a <tr> for the .table.table-responsive component
 * (pure-CSS desktop table / mobile card collapse — see design-system.css).
 * Carries every field createPaymentCard() used to show: member, type+month,
 * amount paid/of total, arrears, status badge, approve/reject actions, and
 * the conditional extras (live penalty, notes, rejection reason, proof link)
 * which don't map to a fixed column — those are folded into one optional
 * "Details" cell that stays empty (and hides itself, per the existing
 * `td[data-label=""]` / `td:empty` mobile rule) when none apply.
 */
function focusPaymentRow(paymentId) {
  const rows = pendingPaymentsList()?.querySelectorAll("tr[data-payment-id]") || [];
  const row = Array.from(rows).find((r) => r.dataset.paymentId === paymentId);
  if (!row) return;
  revealRow(row); // the grid may have paged it out of view
  row.classList.add("row-focus");
  row.setAttribute("tabindex", "-1");
  row.scrollIntoView({behavior: "smooth", block: "center"});
  row.focus({preventScroll: true});
}

function createPaymentRow(payment, showActions = true) {
  const row = el("tr");
  if (payment.paymentId != null) row.dataset.paymentId = String(payment.paymentId);

  const memberCell = el("td");
  memberCell.dataset.label = "Member";
  memberCell.textContent = memberName(payment.uid);
  row.appendChild(memberCell);

  const typeCell = el("td");
  typeCell.dataset.label = "Type";
  const typeLabel = PAYMENT_TYPE_LABELS[payment.paymentType] || payment.paymentType || "Payment";
  const monthSuffix = payment.month ? ` — ${payment.month}` : "";
  typeCell.textContent = `${typeLabel}${monthSuffix}`;
  row.appendChild(typeCell);

  const amountCell = el("td", "cell-right");
  amountCell.dataset.label = "Amount";
  amountCell.textContent = `${formatCurrency(payment.amountPaid)} of ${formatCurrency(payment.totalAmount)}`;
  if (payment.approvedAt) {
    const countedLine = document.createElement("small");
    countedLine.style.cssText = "display: block; color: var(--bn-gray);";
    countedLine.textContent = `Counted ${formatDateTime(payment.approvedAt)}`;
    amountCell.appendChild(countedLine);
  }
  row.appendChild(amountCell);

  const arrears = numberOf(payment.arrears);
  const arrearsCell = el("td", arrears > 0 ? "cell-right cell-danger" : "cell-right");
  arrearsCell.dataset.label = "Still owed";
  arrearsCell.textContent = formatCurrency(payment.arrears);
  row.appendChild(arrearsCell);

  const statusCell = el("td");
  statusCell.dataset.label = "Status";
  const statusClass = payment.approvalStatus === "completed" || payment.approvalStatus === "approved"
    ? "success"
    : payment.approvalStatus === "rejected"
      ? "danger"
      : "warning";
  const statusBadge = el("span", `badge badge-${statusClass}`);
  statusBadge.textContent = payment.approvalStatus;
  statusCell.appendChild(statusBadge);
  row.appendChild(statusCell);

  const detailsCell = el("td");
  const penalty = payment.penalty;
  if (penalty && numberOf(penaltyOwed(penalty)) > 0) {
    const penaltyNote = el("div");
    penaltyNote.style.cssText = "font-size: var(--bn-text-sm); color: var(--bn-danger);";
    penaltyNote.textContent =
      `Live penalty: ${formatCurrency(penaltyOwed(penalty))} (${describePenaltyBasis(penalty)})`;
    detailsCell.appendChild(penaltyNote);
    // Owner 2026-12-11: any admin may waive this payment's late fee, whole or part, with a reason. Only the
    // server's outstanding figure is offered (never the accrued fallback).
    if (payment.paymentId != null && numberOf(penalty.amountOutstanding) > 0) {
      const waiveBtn = el("button", "btn btn-ghost btn-sm");
      waiveBtn.type = "button";
      waiveBtn.textContent = "Waive fee";
      waiveBtn.addEventListener("click", () => openWaiveFeeModal({
        memberName: memberName(payment.uid),
        what: `Late fee on ${typeLabel}${monthSuffix}`,
        outstanding: String(penalty.amountOutstanding),
        submit: (amount, reason) => apiPost("payments.waivePenalty", {
          paymentId: payment.paymentId, amount, waivedReason: reason,
        }),
        onDone: async () => {
          showToast("Late fee waived", "success");
          recordModalObligations = null;
          await loadGroupData();
        },
      }));
      detailsCell.appendChild(waiveBtn);
    }
  }
  if (payment.notes) {
    const notes = el("div");
    notes.style.cssText = "font-size: var(--bn-text-sm); color: var(--bn-gray);";
    notes.textContent = `Notes: ${payment.notes}`;
    detailsCell.appendChild(notes);
  }
  if (payment.approvalStatus === "rejected" && payment.rejectionReason) {
    const reason = el("div");
    reason.style.cssText = "font-size: var(--bn-text-sm); color: var(--bn-danger);";
    reason.textContent = `Rejected: ${payment.rejectionReason}`;
    detailsCell.appendChild(reason);
  }
  if (payment.proofOfPaymentImageUrl) {
    const link = document.createElement("a");
    link.href = payment.proofOfPaymentImageUrl;
    link.target = "_blank";
    link.rel = "noopener noreferrer";
    link.textContent = "View proof";
    link.style.cssText = "display: inline-block; font-size: var(--bn-text-sm);";
    detailsCell.appendChild(link);
  }
  // Empty when none of the above apply — data-label="" matches the existing
  // "hide empty cells on mobile" rule (design-system.css ~922-925) and an
  // empty <td> is simply blank on desktop.
  detailsCell.dataset.label = detailsCell.childNodes.length ? "Details" : "";
  detailsCell.classList.add("cell-stack");
  row.appendChild(detailsCell);

  // DATES_PLAN D2: the month (or year) the payment is for, and when it was paid (same fields as the export).
  const monthCell = el("td");
  monthCell.dataset.label = "Month";
  monthCell.textContent = payment.month
    ? `${payment.month}${payment.year ? ` ${payment.year}` : ""}`
    : (payment.year ? String(payment.year) : "—");
  row.appendChild(monthCell);
  const paidRaw = payment.paidAt || payment.createdAt;
  const paidOnCell = el("td");
  paidOnCell.dataset.label = "Paid on";
  if (paidRaw) paidOnCell.dataset.sort = isoSortKey(paidRaw);
  paidOnCell.textContent = paidRaw ? formatDateTime(paidRaw) : "—";
  row.appendChild(paidOnCell);

  const actionsCell = el("td");
  actionsCell.dataset.label = "Actions";
  if (showActions && payment.approvalStatus === "pending") {
    const actions = el("div", "loan-actions");
    const approveBtn = el("button", "btn btn-accent btn-sm");
    approveBtn.textContent = "Approve";
    approveBtn.addEventListener("click", () => approvePayment(payment.paymentId));
    const rejectBtn = el("button", "btn btn-danger btn-sm");
    rejectBtn.textContent = "Reject";
    rejectBtn.addEventListener("click", () => rejectPayment(payment));
    actions.append(approveBtn, rejectBtn);
    actionsCell.appendChild(actions);
  } else if (showActions && payment.paymentId != null
    && (payment.approvalStatus === "approved" || payment.approvalStatus === "completed")
    && REVERSE_ROLES.includes(adminGroups.find((g) => (g.groupId || g.id) === selectedGroupId)?.myRole)) {
    // C2b: undo the latest counted entry on this payment (the server picks it and shows it in the modal).
    const reverseBtn = el("button", "btn btn-ghost btn-sm");
    reverseBtn.type = "button";
    reverseBtn.textContent = "Reverse";
    reverseBtn.addEventListener("click", () => openReverseEntryModal({
      kind: "payment",
      memberName: memberName(payment.uid),
      what: `${typeLabel}${monthSuffix}`,
      preview: async () => (await apiPost("payments.reverse", { paymentId: payment.paymentId, preview: true })).reversal,
      submit: (reason) => apiPost("payments.reverse", { paymentId: payment.paymentId, reason }),
      onDone: async () => {
        showToast("Entry reversed", "success");
        recordModalObligations = null;
        await loadGroupData();
      },
    }));
    actionsCell.appendChild(reverseBtn);
  } else {
    actionsCell.dataset.label = "";
  }
  row.appendChild(actionsCell);

  return row;
}

function emptyTableRow(text) {
  const row = el("tr");
  const cell = el("td");
  cell.colSpan = 9;
  cell.dataset.label = "";
  cell.style.cssText = "text-align: center; padding: var(--bn-space-4); color: var(--bn-gray);";
  cell.textContent = text;
  row.appendChild(cell);
  return row;
}

// ── Approve / reject ─────────────────────────────────────────────────────────
async function approvePayment(paymentId) {
  showSpinner(true);
  try {
    const result = await apiPost("payments.approve", {paymentId});
    // A claim recorded with "Apply Interest/Penalty" settles its penalty at
    // approval — say how much was banked rather than leaving the admin to check.
    const settled = toMinorSafe(result?.penaltySettled);
    showToast(
      settled > 0
        ? `Payment approved — ${formatCurrencyFromMinor(settled)} penalty settled`
        : "Payment approved",
      "success"
    );
    recordModalObligations = null;
    await loadGroupData();
  } catch (error) {
    handleApiError(error, "Failed to approve payment");
  } finally {
    showSpinner(false);
  }
}

function rejectPayment(payment) {
  promptForReason({
    title: "Reject payment",
    label: "Reason for rejection",
    confirmLabel: "Reject payment",
    onConfirm: async (reason) => {
      showSpinner(true);
      try {
        await apiPost("payments.reject", {paymentId: payment.paymentId, rejectionReason: reason});
        showToast("Payment rejected", "success");
        await loadGroupData();
      } catch (error) {
        handleApiError(error, "Failed to reject payment");
      } finally {
        showSpinner(false);
      }
    },
  });
}

// ── Record payment ───────────────────────────────────────────────────────────

/**
 * Render the preset amount buttons for one obligation row. Values are read
 * straight off the server row — nothing is computed here.
 * @param {?Object} row an obligation row (seedMoney / a month / serviceFee)
 */
function renderObligationQuickAmounts(row) {
  const container = document.getElementById("paymentQuickAmounts");
  const input = document.getElementById("paymentAmount");
  if (!container || !input) return;

  const options = [];
  if (row && row.arrears !== undefined && Number(row.arrears) > 0) {
    options.push({
      key: "outstanding",
      label: "Amount still owed",
      description: "What remains unpaid on this obligation.",
      amount: row.arrears,
    });
  }
  if (row && row.totalAmount !== undefined && Number(row.totalAmount) > 0) {
    options.push({
      key: "full",
      label: "Full amount",
      description: "The whole amount for this obligation, ignoring anything already paid.",
      amount: row.totalAmount,
    });
  }
  renderQuickAmounts(container, options, input, "Another amount");
}

/**
 * The obligations payload for the member currently selected in the record modal,
 * plus whose uid it belongs to. One fetch per member instead of one per keystroke
 * — the month list, the owed panel and the penalty breakdown all read from it, so
 * they can never show three different versions of the same member's position.
 * @type {{uid: string, data: Object}|null}
 */
let recordModalObligations = null;

/** The obligation row (seed / a month / service fee) the modal is currently on. */
function selectedObligationRow() {
  const ob = recordModalObligations?.data;
  if (!ob) return null;
  const type = document.getElementById("paymentType")?.value;
  if (type === "seed_money") return ob.seedMoney ?? null;
  if (type === "service_fee") return ob.serviceFee ?? null;
  if (type === "monthly_contribution") {
    const month = document.getElementById("paymentMonth")?.value;
    if (!month) return null;
    const months = ob.monthlyContributions?.months;
    return Array.isArray(months)
      ? months.find((m) => String(m.month) === String(month)) ?? null
      : null;
  }
  return null;
}

/** Outstanding penalty on a row, as a bare decimal string ("0.00" when none). */
function rowPenaltyOutstanding(row) {
  return row?.penalty?.amountOutstanding ?? "0.00";
}

/** True when this obligation has nothing left to pay. */
function rowFullyPaid(row) {
  return !!row && toMinorSafe(row.arrears) <= 0 && toMinorSafe(row.totalAmount) > 0;
}

/**
 * Fetch (and cache) the selected member's obligations for the record modal.
 * @param {boolean} force refetch even if the cache is for this same member
 */
async function loadRecordModalObligations(force = false) {
  const uid = document.getElementById("memberSelect")?.value;
  if (!selectedGroupId || !uid) {
    recordModalObligations = null;
    return null;
  }
  if (!force && recordModalObligations && recordModalObligations.uid === uid) {
    return recordModalObligations.data;
  }
  const data = await apiGet("payments.obligations", {groupId: selectedGroupId, uid});
  recordModalObligations = {uid, data};
  return data;
}

/**
 * Fill the month dropdown from the member's real position — the control was
 * never populated at all, so choosing "Monthly Contribution" produced an empty
 * required select and the form could not be submitted.
 *
 * Each month is labelled with its actual state, and a month that is already
 * settled in full is DISABLED: the server refuses the overpayment anyway (409),
 * but letting an admin pick it, type an amount and only then be refused is a
 * trap. Months are never hidden — an admin needs to see that March is paid.
 */
function populateMonthSelect() {
  const select = document.getElementById("paymentMonth");
  if (!select) return;

  const previous = select.value;
  select.textContent = "";

  const placeholder = document.createElement("option");
  placeholder.value = "";
  placeholder.textContent = "Select month...";
  select.appendChild(placeholder);

  const ob = recordModalObligations?.data;
  const months = ob?.monthlyContributions?.months;

  if (!Array.isArray(months) || !months.length) {
    placeholder.textContent = ob
      ? "No monthly contribution is configured for this group"
      : "Select a member first";
    return;
  }

  months.forEach((m) => {
    const option = document.createElement("option");
    option.value = m.month;

    const paid = rowFullyPaid(m);
    const outstanding = formatCurrency(m.arrears ?? "0");
    const penalty = toMinorSafe(rowPenaltyOutstanding(m));

    if (paid) {
      option.textContent = `${m.month} — paid in full`;
      option.disabled = true;
    } else if (m.approvalStatus === "pending") {
      // record_payment refuses a second claim while one is un-adjudicated.
      option.textContent = `${m.month} — awaiting approval`;
      option.disabled = true;
    } else if (isOutOfCycleMonth(m)) {
      // Outside the group's cycle: never owed, so not a month to collect for.
      option.textContent = `${m.month} — not in cycle`;
      option.disabled = true;
    } else if (m.counts === false) {
      // A later cycle month that has not begun: payable in advance, but
      // nothing is owed for it yet.
      option.textContent = `${m.month} — not yet due (advance)`;
    } else {
      option.textContent = `${m.month} — ${outstanding} outstanding`
        + (penalty > 0 ? ` + ${formatCurrency(rowPenaltyOutstanding(m))} penalty` : "");
    }

    select.appendChild(option);
  });

  // Keep the admin's choice across a refresh if it is still selectable;
  // otherwise land on the first month that can actually be paid.
  const stillValid = Array.from(select.options).some(
    (o) => o.value === previous && !o.disabled
  );
  if (previous && stillValid) {
    select.value = previous;
  } else {
    const firstPayable = Array.from(select.options).find((o) => o.value && !o.disabled);
    select.value = firstPayable ? firstPayable.value : "";
  }
}

/**
 * Advanced payment = paying a monthly contribution for a month whose due date
 * has NOT yet arrived (paying ahead). It is NOT valid for a payment that is
 * already due or overdue, so the "Advanced Payment" checkbox is shown ONLY
 * when the selected member+month's obligation has a due date strictly in the
 * future; otherwise it is hidden and force-unchecked (a due/overdue payment
 * can never be an advance). A stale tick made while a future month was
 * selected must not survive a switch to an overdue month, hence the
 * force-uncheck whenever the control becomes ineligible.
 *
 * Mirrors isFutureContributionMonth()/updateAdvancedPaymentVisibility() in
 * user_dashboard_sql.js (the member-side flow) using the same admin-visible
 * obligations row (recordModalObligations) instead of window.__dashboardData
 * — no extra API call.
 *
 * Call this every time the type, month or member selection changes.
 */
function updateAdvancedPaymentVisibility() {
  const group = document.getElementById("advancedPaymentGroup");
  const checkbox = document.getElementById("isAdvancedPayment");
  if (!group) return;

  const type = document.getElementById("paymentType")?.value || "";
  const show = type === "monthly_contribution" && isFutureContributionMonth();
  group.style.display = show ? "block" : "none";
  if (!show && checkbox) checkbox.checked = false;
}

/**
 * True only when the currently selected member+month's monthly-contribution
 * obligation has a due date strictly in the future — the one case where
 * paying it is genuinely an advance. Missing/unparseable data (no member or
 * month selected yet, obligations not loaded, no dueDate on the row) is NOT
 * advance-eligible — fail closed rather than show a control that would be
 * refused server-side as a contradiction.
 */
function isFutureContributionMonth() {
  const row = selectedObligationRow();
  const due = parseServerDate(row?.dueDate);
  return due ? due > startOfToday() : false;
}

/**
 * Parse a server datetime ("Y-m-d H:i:s" or "Y-m-d") into a Date, or null.
 * @param {*} value
 * @return {?Date}
 */
function parseServerDate(value) {
  if (!value) return null;
  const s = String(value).trim().replace(" ", "T");
  const d = new Date(s);
  return isNaN(d.getTime()) ? null : d;
}

/**
 * Today at local midnight.
 * @return {Date}
 */
function startOfToday() {
  const d = new Date();
  d.setHours(0, 0, 0, 0);
  return d;
}

/**
 * The "Apply Interest/Penalty" breakdown.
 *
 * WHAT IT MEANS: this obligation is late, so the group's rules have charged a
 * penalty on top of the contribution. Ticking the box means the cash being
 * recorded also settles that penalty — the payment carries both, and on approval
 * a penalty_settlements row is written so the member stops being charged for
 * days they have now paid for. Leaving it unticked records the contribution only
 * and the penalty keeps accruing.
 *
 * Every figure is the SERVER's (payment.penalty.amountOutstanding); the only
 * arithmetic here is adding two already-computed totals for display.
 */
function updatePenaltyBreakdown() {
  const checkbox = document.getElementById("applyInterestCheckbox");
  const details = document.getElementById("interestDetails");
  const wrapper = checkbox?.closest(".form-group");
  if (!checkbox || !details) return;

  const row = selectedObligationRow();
  const penaltyMinor = toMinorSafe(rowPenaltyOutstanding(row));

  // Nothing late = nothing to apply. Hiding the control beats offering an
  // action that would be refused.
  if (penaltyMinor <= 0) {
    checkbox.checked = false;
    checkbox.disabled = true;
    details.style.display = "none";
    if (wrapper) wrapper.style.display = "none";
    return;
  }

  checkbox.disabled = false;
  if (wrapper) wrapper.style.display = "";

  if (!checkbox.checked) {
    details.style.display = "none";
    return;
  }

  details.style.display = "block";

  const baseMinor = toMinorSafe(plainAmountText(document.getElementById("paymentAmount")?.value));
  const basisEl = details.querySelector("div");
  if (basisEl && row?.penalty) {
    basisEl.textContent =
      `Late-payment penalty charged by this group's rules: ${describePenaltyBasis(row.penalty)}. `
      + "Ticking this box collects it with this payment and records it as settled once approved.";
  }

  const baseEl = document.getElementById("interestBaseAmount");
  const penaltyEl = document.getElementById("interestAmount");
  const totalEl = document.getElementById("interestTotalAmount");
  if (baseEl) baseEl.textContent = formatCurrencyFromMinor(baseMinor);
  if (penaltyEl) penaltyEl.textContent = formatCurrencyFromMinor(penaltyMinor);
  if (totalEl) totalEl.textContent = formatCurrencyFromMinor(baseMinor + penaltyMinor);
}

/**
 * Everything that must re-derive when the member / type / month changes: the
 * month list, the owed panel and the penalty breakdown, all off ONE fetch.
 */
async function refreshRecordModal({reloadMonths = true} = {}) {
  try {
    await loadRecordModalObligations();
  } catch (error) {
    recordModalObligations = null;
    if (error instanceof ApiError && error.status === 401) {
      redirectToLogin();
      return;
    }
  }
  if (reloadMonths) populateMonthSelect();
  updateAdvancedPaymentVisibility();
  await updatePaymentOwedInfo();
  updatePenaltyBreakdown();
}

function openRecordPaymentModal(preSelectMemberId = null) {
  if (!selectedGroupId) {
    showToast("Please select a group first", "error");
    return;
  }

  document.getElementById("recordPaymentForm")?.reset();
  recordModalObligations = null;

  const memberSelect = document.getElementById("memberSelect");
  if (memberSelect && preSelectMemberId) memberSelect.value = preSelectMemberId;

  const monthGroup = document.getElementById("monthSelectGroup");
  if (monthGroup) {
    monthGroup.style.display =
      document.getElementById("paymentType")?.value === "monthly_contribution" ? "block" : "none";
  }

  const paymentDate = document.getElementById("paymentDate");
  if (paymentDate) paymentDate.value = new Date().toISOString().split("T")[0];

  updatePenaltyBreakdown();
  refreshRecordModal();

  showModal("recordPaymentModal");
}

/**
 * Read-only "what does this member owe" panel for the admin record-payment
 * modal. Renders into #paymentOwedInfo — never touches #paymentAmount. The
 * admin still types the amount themselves (partial/advance payments are
 * legitimate); this is context only, never an auto-fill.
 *
 * payments.obligations accepts an admin-supplied `uid` (the server enforces
 * that only an admin/treasurer may ask for someone else, and that the uid is
 * a real member of the group), so every figure here is computed SERVER-side,
 * penalties included — the client never derives a financial figure.
 */
async function updatePaymentOwedInfo() {
  const container = document.getElementById("paymentOwedInfo");
  if (!container) return;

  container.textContent = "";

  const targetUid = document.getElementById("memberSelect")?.value;
  const paymentType = document.getElementById("paymentType")?.value;
  const month = document.getElementById("paymentMonth")?.value;

  if (!selectedGroupId || !targetUid) {
    const hint = el("small", "text-muted");
    hint.textContent = "Select a member to see what they owe.";
    container.appendChild(hint);
    return;
  }

  const loading = el("small", "text-muted");
  loading.textContent = "Checking what this member owes…";
  container.appendChild(loading);

  let obligations;
  try {
    // Shared with the month list and the penalty breakdown — one fetch per
    // member, so the three cannot disagree about the same position.
    obligations = await loadRecordModalObligations();
  } catch (error) {
    container.textContent = "";
    if (error instanceof ApiError && error.status === 401) {
      redirectToLogin();
      return;
    }
    const note = el("small", "text-muted");
    note.textContent = "Could not load this member's outstanding balance.";
    container.appendChild(note);
    return;
  }

  container.textContent = "";

  if (!obligations || typeof obligations !== "object") {
    const note = el("small", "text-muted");
    note.textContent = "Could not load this member's outstanding balance.";
    container.appendChild(note);
    return;
  }

  // Resolve the obligation row for the selected payment type (+ month).
  let row = null;
  let notConfiguredLabel = "";
  if (paymentType === "seed_money") {
    row = obligations.seedMoney ?? null;
    notConfiguredLabel = "seed money";
  } else if (paymentType === "service_fee") {
    row = obligations.serviceFee ?? null;
    notConfiguredLabel = "service fee";
  } else if (paymentType === "monthly_contribution") {
    notConfiguredLabel = "monthly contribution";
    if (!month) {
      const note = el("small", "text-muted");
      note.textContent = "Select a month to see what this member owes.";
      container.appendChild(note);
      appendTotalsLine(container, obligations);
      return;
    }
    const months = obligations.monthlyContributions?.months;
    row = Array.isArray(months)
      ? months.find((m) => String(m.month) === String(month)) ?? null
      : null;
  }

  const monthlyNotConfigured =
    paymentType === "monthly_contribution" &&
    obligations.monthlyContributions?.configured === false;

  if (!row || row.configured === false || monthlyNotConfigured) {
    const note = el("p", "text-muted");
    note.textContent = `No ${notConfiguredLabel} due.`;
    container.appendChild(note);
    appendTotalsLine(container, obligations);
    return;
  }

  // Outside the group's cycle: never owed, so no "Outstanding" figure.
  if (paymentType === "monthly_contribution" && isOutOfCycleMonth(row)) {
    const note = el("p", "text-muted");
    note.textContent = `Not in cycle: ${month} is outside this group's cycle, so nothing is owed for it.`;
    container.appendChild(note);
    appendTotalsLine(container, obligations);
    return;
  }

  // Preset amounts for exactly this obligation, from the SAME server row the
  // lines below display. One payment record is one type and one month, so the
  // only honest presets are this row's two figures — see the member-side note in
  // user_dashboard_sql.js for why there is no "pay everything" button.
  renderObligationQuickAmounts(row);

  const dueLine = el("p");
  dueLine.textContent = `Amount due: ${formatCurrency(row.totalAmount ?? "0")}`;
  const paidLine = el("p");
  paidLine.textContent = `Already paid: ${formatCurrency(row.amountPaid ?? "0")}`;
  const outstandingLine = el("p", "text-emphasis");
  outstandingLine.textContent = `Outstanding: ${formatCurrency(row.arrears ?? "0")}`;

  container.append(dueLine, paidLine, outstandingLine);

  // Say plainly when there is nothing left to collect, instead of letting the
  // admin fill the form and be refused by the server.
  if (rowFullyPaid(row)) {
    const done = el("p", "text-emphasis");
    done.textContent = "This obligation is already paid in full — no further payment is due.";
    container.appendChild(done);
  }

  // The late-payment penalty on THIS obligation, server-computed.
  const penaltyMinor = toMinorSafe(rowPenaltyOutstanding(row));
  if (penaltyMinor > 0) {
    const penaltyLine = el("p");
    penaltyLine.textContent =
      `Penalty outstanding: ${formatCurrencyFromMinor(penaltyMinor)} (${describePenaltyBasis(row.penalty)})`;
    container.appendChild(penaltyLine);
  }

  appendTotalsLine(container, obligations);
}

/**
 * Appends the muted "total outstanding (arrears + penalties)" line, summing
 * the two already server-computed summary totals in minor units (no
 * per-item money is re-derived here — only two already-summed totals added).
 */
function appendTotalsLine(container, obligations) {
  const arrearsMinor = toMinorSafe(obligations.summary?.arrears);
  const penaltyMinor = toMinorSafe(obligations.summary?.penaltyAccrued);
  const totalLine = el("small", "text-muted");
  totalLine.textContent =
    `Total outstanding (arrears + penalties): ${formatCurrencyFromMinor(arrearsMinor + penaltyMinor)}`;
  container.appendChild(totalLine);
}

// Bare decimal string -> integer minor units (cents), matching the server's
// money_to_minor convention. Used only to sum two already-server-computed
// totals — never to derive a new financial figure.
function toMinorSafe(value) {
  const n = parseFloat(value);
  return Number.isFinite(n) ? Math.round(n * 100) : 0;
}

function clearPOPUpload() {
  const input = document.getElementById("recordPaymentPOP");
  const preview = document.getElementById("recordPaymentPOPPreview");
  const nameEl = document.getElementById("recordPaymentPOPFileName");
  if (input) input.value = "";
  if (preview) preview.style.display = "none";
  if (nameEl) nameEl.textContent = "";
}
window.clearPOPUpload = clearPOPUpload;

async function handleRecordPayment(e) {
  e.preventDefault();
  if (!selectedGroupId) return;

  const targetUid = document.getElementById("memberSelect")?.value;
  const paymentType = document.getElementById("paymentType")?.value;
  const month = document.getElementById("paymentMonth")?.value;
  // Commas are display only (amount_input.js): the amount sent is built from the plain text, as before.
  const amountRaw = plainAmountText(document.getElementById("paymentAmount")?.value);
  const method = document.getElementById("paymentMethod")?.value;
  const notes = document.getElementById("paymentNotes")?.value?.trim();
  const isAdvanced = document.getElementById("isAdvancedPayment")?.checked;
  const proofFile = document.getElementById("recordPaymentPOP")?.files?.[0];

  if (!targetUid || !paymentType) {
    showToast("Please choose a member and a payment type", "error");
    return;
  }
  const amount = parseFloat(amountRaw || "");
  if (!Number.isFinite(amount) || amount <= 0) {
    showToast("Enter a valid payment amount", "error");
    return;
  }
  if (paymentType === "monthly_contribution" && !month) {
    showToast("Please choose a month for a monthly contribution", "error");
    return;
  }

  // Refuse locally what the server would refuse anyway (409/422), so the admin
  // gets a plain sentence instead of an error toast after filling the form.
  const row = selectedObligationRow();
  if (rowFullyPaid(row)) {
    showToast("That obligation is already paid in full — nothing further is due.", "error");
    return;
  }
  const outstandingMinor = toMinorSafe(row?.arrears);
  if (row && outstandingMinor > 0 && toMinorSafe(amountRaw) > outstandingMinor) {
    showToast(
      `That is more than is outstanding (${formatCurrencyFromMinor(outstandingMinor)}). `
      + "Overpayments are not held as credit.",
      "error"
    );
    return;
  }

  // The penalty portion. The checkbox collects the FULL outstanding penalty on
  // this obligation; the server re-derives and validates the figure, so this is
  // a request, never an authority.
  const collectPenalty = !!document.getElementById("applyInterestCheckbox")?.checked;
  const penaltyOutstanding = rowPenaltyOutstanding(row);
  const penaltyAmount = collectPenalty && toMinorSafe(penaltyOutstanding) > 0
    ? penaltyOutstanding
    : undefined;

  showSpinner(true);
  try {
    let proof = null;
    if (proofFile) {
      proof = await uploadProof(proofFile, selectedGroupId);
    }

    const res = await recordWithRepeatCheck("payments.record", {
      groupId: selectedGroupId,
      targetUid,
      paymentType,
      month: paymentType === "monthly_contribution" ? month : undefined,
      amount,
      penaltyAmount,
      paymentMethod: method,
      notes: notes || undefined,
      proofOfPaymentImageUrl: proof?.url,
      proofOfPaymentFileName: proof?.fileName ?? undefined,
      proofOfPaymentFileSize: proof?.fileSize ?? undefined,
      isAdvancedPayment: paymentType === "monthly_contribution" ? !!isAdvanced : undefined,
    });

    if (res === null) return; // the admin chose not to record the same payment again

    /* C2: the server's answer decides the wording. A payment for another
       member counts at once; the admin's own waits for a different admin
       (the only case that is still pending here). */
    const waits = res && res.awaitingApproval === true;
    hideModal("recordPaymentModal");
    showToast(
      (penaltyAmount
        ? `Payment recorded with ${formatCurrency(penaltyAmount)} penalty. `
        : "Payment recorded. ")
        + (waits ? "Waiting for another admin to approve it." : "Counted."),
      "success"
    );
    // The member's position has moved, so the cached obligations are stale.
    recordModalObligations = null;
    await loadGroupData();

    if (waits) {
      activateTab("pending");
      document.getElementById("pendingPaymentsList")
        ?.scrollIntoView({ behavior: "smooth", block: "start" });
    }
  } catch (error) {
    handleApiError(error, "Failed to record payment");
  } finally {
    showSpinner(false);
  }
}

/**
 * POST the file to files.upload (multipart) and return {url, fileName, fileSize}.
 * Same contract as loan_payments_sql.js's uploadProof().
 */
async function uploadProof(file, groupId) {
  const form = new FormData();
  form.append("file", file);
  form.append("groupId", groupId);

  let response;
  try {
    response = await fetch(apiUrl("files.upload"), {
      method: "POST",
      credentials: "same-origin",
      body: form,
    });
  } catch (networkError) {
    throw new ApiError("Unable to reach the server. Check your connection.", 0, null);
  }

  const raw = await response.text();
  let body = null;
  try {
    body = raw ? JSON.parse(raw) : null;
  } catch (parseError) {
    throw new ApiError("Unexpected server response", response.status, null);
  }

  if (!response.ok) {
    const message = (body && (body.message || body.error)) || "Upload failed.";
    throw new ApiError(message, response.status, body);
  }
  // files.upload replies with the standard {ok, data:{url, fileName, fileSize}}
  // envelope — the url is at body.data.url. Reading a flat body.url made EVERY
  // proof upload on this page fail with "Upload did not return a file URL."
  // even though the file had uploaded fine. Flat fallback kept for safety.
  const payload = (body && body.data) || body || {};
  if (!payload.url) {
    throw new ApiError("Upload did not return a file URL.", response.status, body);
  }
  return {
    url: payload.url,
    fileName: payload.fileName || null,
    fileSize: payload.fileSize ?? null,
  };
}

// ── Rates and late fees ──────────────────────────────────────────────────────
// Edited in ONE place, Rules > Group settings (owner decision 2026-12-07). This page only links there,
// naming the group it is showing so Rules opens on the same one.
function openRulesGroupSettings() {
  const group = selectedGroupId ? `&groupId=${encodeURIComponent(selectedGroupId)}` : "";
  window.location.href = `manage_rules.html?tab=governance${group}`;
}

// ── Send reminders ───────────────────────────────────────────────────────────
function openSendRemindersModal() {
  if (!selectedGroupId) {
    showToast("Please select a group first", "error");
    return;
  }
  document.getElementById("sendRemindersForm")?.reset();
  const specificGroup = document.getElementById("specificMemberGroup");
  if (specificGroup) specificGroup.style.display = "none";
  updateReminderPreview();
  showModal("sendRemindersModal");
}

function updateReminderPreview() {
  const preview = document.getElementById("reminderPreview");
  const countEl = document.getElementById("reminderPreviewCount");
  const membersEl = document.getElementById("reminderPreviewMembers");
  if (!preview) return;

  const recipient = document.getElementById("reminderRecipient")?.value;
  if (recipient === "specific") {
    const uid = document.getElementById("specificMemberSelect")?.value;
    const name = uid ? memberName(uid) : "";
    if (countEl) countEl.textContent = uid ? "1" : "0";
    if (membersEl) membersEl.textContent = name;
  } else {
    if (countEl) countEl.textContent = String(members.length);
    if (membersEl) membersEl.textContent = members.map((m) => m.fullName || "Unknown").join(", ");
  }
}

async function handleSendReminders(e) {
  e.preventDefault();
  if (!selectedGroupId) return;

  const recipient = document.getElementById("reminderRecipient")?.value === "specific" ? "specific" : "all";
  const uid = recipient === "specific" ? document.getElementById("specificMemberSelect")?.value : undefined;
  const message = document.getElementById("reminderMessage")?.value?.trim();
  const paymentTypeContext = document.getElementById("reminderPaymentType")?.value;

  if (recipient === "specific" && !uid) {
    showToast("Please choose a member", "error");
    return;
  }
  if (!message) {
    showToast("Please enter a message", "error");
    return;
  }

  const subject = paymentTypeContext && paymentTypeContext !== "all"
    ? `Payment Reminder — ${PAYMENT_TYPE_LABELS[paymentTypeContext] || paymentTypeContext}`
    : "Payment Reminder";

  showSpinner(true);
  try {
    const data = await apiPost("reminders.send", {
      groupId: selectedGroupId,
      recipient,
      uid,
      subject,
      message,
    });
    hideModal("sendRemindersModal");
    const notified = numberOf(data && data.notified);
    const emailed = numberOf(data && data.emailed);
    const emailFailed = numberOf(data && data.emailFailed);
    let toastMsg = `Notified ${notified} member(s), emailed ${emailed}.`;
    if (emailFailed) toastMsg += ` ${emailFailed} email(s) failed to send.`;
    showToast(toastMsg, "success");
  } catch (error) {
    if (error instanceof ApiError && error.status === 403) {
      showToast("You do not have permission to send reminders.", "error");
    } else {
      handleApiError(error, "Failed to send reminders");
    }
  } finally {
    showSpinner(false);
  }
}

// ── All Payment Details (built from already-loaded payments.list rows) ─────
function openAllPaymentDetailsModal() {
  if (!selectedGroupId) {
    showToast("Please select a group first", "error");
    return;
  }
  renderAllPaymentDetailsTable();
  showModal("allPaymentDetailsModal");
}

function renderAllPaymentDetailsTable() {
  const container = document.getElementById("allPaymentDetailsTableContainer");
  if (!container) return;
  container.textContent = "";

  const memberFilter = document.getElementById("paymentDetailsMemberFilter")?.value;
  const rows = memberFilter && memberFilter !== "all"
    ? allPayments.filter((p) => p.uid === memberFilter)
    : allPayments;

  if (rows.length === 0) {
    container.appendChild(emptyState({ title: "No payments found" }));
    return;
  }

  const table = document.createElement("table");
  table.className = "data-table";

  const thead = document.createElement("thead");
  const headRow = document.createElement("tr");
  const COL_LABELS = ["Member", "Type", "Month", "Total due", "Paid", "Still owed", "Status", "Date"];
  // This table had NO right-alignment anywhere — not just a header/data
  // mismatch like the other tables fixed alongside this one, but three money
  // columns (Total Due, Paid, Arrears) sitting flush left with everything
  // else, so the figures never lined up on their decimal points at all.
  const MONEY_COLS = new Set(["Total due", "Paid", "Still owed"]);
  COL_LABELS.forEach((label) => {
    const th = document.createElement("th");
    if (MONEY_COLS.has(label)) th.className = "cell-right";
    th.textContent = label;
    headRow.appendChild(th);
  });
  thead.appendChild(headRow);
  table.appendChild(thead);

  const tbody = document.createElement("tbody");
  rows.forEach((p) => {
    const tr = document.createElement("tr");
    const cells = [
      memberName(p.uid),
      PAYMENT_TYPE_LABELS[p.paymentType] || p.paymentType || "",
      p.month || "—",
      formatCurrency(p.totalAmount),
      formatCurrency(p.amountPaid),
      formatCurrency(p.arrears),
      p.approvalStatus || "",
      formatDateTime(p.paidAt || p.createdAt),
    ];
    cells.forEach((value, i) => {
      const td = document.createElement("td");
      const label = COL_LABELS[i] || "";
      // Every column (not just the money ones) stays single-line: with the
      // modal now wide enough and the table auto-laid-out (design-system.css),
      // columns size to their content instead of being squeezed into equal
      // fixed-width slots — nowrap here just guarantees a long member name or
      // "Monthly Contribution" never wraps into a second line.
      td.className = MONEY_COLS.has(label) ? "cell-right cell-nowrap" : "cell-nowrap";
      td.textContent = value;
      td.dataset.label = label;
      if (label === "Date") td.dataset.sort = isoSortKey(p.paidAt || p.createdAt);
      tr.appendChild(td);
    });
    tbody.appendChild(tr);
  });
  table.appendChild(tbody);
  container.appendChild(table);
  // Same grid as the other lists (sort any head, resize, 10/25/50/All); a history list, so newest first.
  enhanceTable(table, { label: "All payments", key: "all-payments", defaultSort: { label: "Date", dir: -1 } });
}

// ── Generic reason-prompt modal (replaces prompt()) ─────────────────────────
/**
 * Copied from manage_loans_sql.js's promptForReason — built entirely with
 * createElement/textContent, no innerHTML with any variable content.
 */
function promptForReason(opts) {
  const overlay = el("div", "modal-overlay active");
  overlay.id = "reasonPromptModal";

  const content = el("div", "modal-content");
  content.style.maxWidth = "440px";

  const header = el("div", "modal-header");
  const title = el("h2", "modal-title");
  title.textContent = opts.title;
  const closeBtn = el("button", "modal-close");
  closeBtn.innerHTML = "&times;"; // static entity only, no user data
  closeBtn.addEventListener("click", () => overlay.remove());
  header.append(title, closeBtn);

  const body = el("div", "modal-body");
  const label = el("label", "form-label");
  label.textContent = opts.label;
  const textarea = document.createElement("textarea");
  textarea.className = "form-textarea";
  textarea.rows = 4;
  textarea.style.width = "100%";
  body.append(label, textarea);

  const footer = el("div", "modal-footer");
  const cancelBtn = el("button", "btn btn-ghost");
  cancelBtn.textContent = "Cancel";
  cancelBtn.addEventListener("click", () => overlay.remove());
  const confirmBtn = el("button", "btn btn-danger");
  confirmBtn.textContent = opts.confirmLabel;
  confirmBtn.addEventListener("click", () => {
    const reason = textarea.value.trim();
    if (!reason) {
      showToast("A reason is required", "error");
      return;
    }
    overlay.remove();
    opts.onConfirm(reason);
  });
  footer.append(cancelBtn, confirmBtn);

  content.append(header, body, footer);
  overlay.appendChild(content);
  document.body.appendChild(overlay);
  overlay.addEventListener("click", (e) => {
    if (e.target === overlay) overlay.remove();
  });
  textarea.focus();
}

// ── Helpers ─────────────────────────────────────────────────────────────────
function el(tag, className) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  return node;
}

function numberOf(value) {
  const n = parseFloat(value);
  return Number.isFinite(n) ? n : 0;
}

function setText(id, value) {
  const node = document.getElementById(id);
  if (node) node.textContent = String(value);
}

function showModal(id) {
  const modal = document.getElementById(id);
  if (!modal) return;
  modal.classList.add("active");
  modal.classList.remove("hidden");
  modal.style.display = "flex";
}

function hideModal(id) {
  const modal = document.getElementById(id);
  if (!modal) return;
  modal.classList.remove("active");
  modal.classList.add("hidden");
  modal.style.display = "none";
}

function showSpinner(show) {
  const node = spinner();
  if (node) node.classList.toggle("hidden", !show);
}

/** Centralised ApiError handling: 401 -> login (already handled by requireSession). */
/**
 * POST a record call. On the server's "recorded less than 2 minutes ago" 409,
 * ask once and resend the SAME body with confirmRepeat: true (no second proof
 * upload). Returns null when the admin says no. Every other error is thrown unchanged.
 */
async function recordWithRepeatCheck(action, body) {
  try {
    return await apiPost(action, body);
  } catch (error) {
    if (error instanceof ApiError && error.status === 409 && /less than 2 minutes ago/.test(error.message || "")) {
      const question = String(error.message).replace(/\s*Confirm to record it again\.?\s*$/, "") + " Record it again?";
      if (!window.confirm(question)) return null;
      return apiPost(action, Object.assign({}, body, {confirmRepeat: true}));
    }
    throw error;
  }
}

function handleApiError(error, fallback) {
  if (error instanceof ApiError) {
    if (error.status === 401) {
      redirectToLogin();
      return;
    }
    if (error.status === 403) {
      // The server's own sentence, e.g. "Another admin must approve your own payment."
      showToast(error.message || "You do not have permission to do that.", "error");
      return;
    }
    showToast(error.message || fallback, "error");
    return;
  }
  console.error(fallback, error);
  showToast(fallback, "error");
}

function showToast(message, type = "info") {
  const container = document.getElementById("toastContainer");
  if (!container) {
    console.log(`[${type}] ${message}`);
    return;
  }
  const toast = el("div", `toast toast-${type}`);
  const span = document.createElement("span");
  span.textContent = message;
  const close = el("button", "toast-close");
  close.innerHTML = "&times;"; // static entity only, no user data
  close.addEventListener("click", () => toast.remove());
  toast.append(span, close);
  container.appendChild(toast);

  setTimeout(() => toast.classList.add("show"), 10);
  setTimeout(() => {
    toast.classList.remove("show");
    setTimeout(() => toast.remove(), 300);
  }, 5000);
}

/**
 * The penalty a member still OWES — net of anything already paid or waived.
 *
 * Use this anywhere the figure means "owed". amountAccrued is the GROSS charge
 * and ignores waivers, so showing it as owed would keep billing a member for a
 * penalty an admin already wrote off.
 * @param {Object} penalty payment.penalty from the server
 * @return {string} money string
 */
function penaltyOwed(penalty) {
  if (!penalty) return "0.00";
  return penalty.amountOutstanding != null
    ? penalty.amountOutstanding
    : penalty.amountAccrued;
}
