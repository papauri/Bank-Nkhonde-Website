/**
 * interest_penalties_sql.js — SQL port of interest_penalties.js (admin
 * read-only overview: interest earned and penalties charged across the
 * group's loans/contributions, plus a rate-editing modal). Not wired into
 * any page until the cutover — see BUILD_PLAN.md.
 *
 * HARD RULE: no client-side money math. Every interest/penalty figure comes
 * straight from the API (loans.list's totalInterest/penaltiesCharged,
 * payments.obligations' live-computed penalty.amountAccrued). This file only
 * SUMS already-server-computed numbers for the summary tile — it never
 * derives a new interest or penalty figure.
 *
 * ENDPOINT CONTRACT (verified by reading api/handlers/rules.php,
 * api/handlers/payments.php, api/handlers/loans.php directly):
 *   groups.mine        -> via listMyGroups(); filtered to
 *                        admin/senior_admin/treasurer (this is an admin page).
 *   rules.get           -> GET, {groupId} -> the group_rules row directly:
 *                        loanInterestRateMonth1/2/3, loanPenaltyDailyAmount,
 *                        loanPenaltyGracePeriodDays,
 *                        contributionPenaltyDailyAmount,
 *                        contributionPenaltyGracePeriodDays. There is no
 *                        percentage-rate column for penalties any more (the
 *                        model moved to a flat daily amount) — the
 *                        "Late Penalty" tile below shows the loan penalty's
 *                        daily amount, not a rate, and the edit modal follows
 *                        the same shape.
 *   rules.update         -> POST, SENIOR ADMIN ONLY. Whitelists a SPECIFIC
 *                        subset of columns (see rules.php update_rules) —
 *                        only the interest/penalty fields below are sent.
 *                        seedMoneyAmount / monthlyContributionAmount are
 *                        also whitelisted but belong to the payment-settings
 *                        modal on manage_payments_sql.js, not here — this
 *                        page's "Edit Rates" scope is interest & penalties.
 *   members.list        -> GET, {groupId} -> {members:[...]}.
 *   payments.obligations -> GET, {groupId, uid} -> per-member obligations
 *                        with a live-computed `penalty` object on seedMoney
 *                        and each month of monthlyContributions. Called once
 *                        per member with Promise.all (N+1 acceptable here,
 *                        never sequential awaits).
 *   loans.list           -> GET, {groupId} -> {loans:[...]}. Filtered here to
 *                        issued loans (approved/disbursed/completed/defaulted)
 *                        with totalInterest > 0; payments.accountingSummary ->
 *                        interestEarned for "Interest received (all time)".
 *
 * DEFERRED (toast + reported, never invented): CSV/PDF export of either list
 * (no export endpoint); a percentage-based penalty "rate" — the API only
 * exposes a flat daily amount now, so the original rate inputs for
 * loanPenalty.rate / monthlyPenalty.rate have no server field to write to.
 */

import {apiGet, apiPost, requireSession, listMyGroups, ApiError, redirectToLogin} from "./api.js";
import { formatCurrency } from "./utils_financial.js";
import { owedMonths } from "./obligation_months.js";
import { attachCardInfo, infoContent } from "./card_info.js";
import { attachColumnHelp } from "./column_help.js";

const RATES_ADMIN_ROLES = ["admin", "senior_admin", "treasurer"];

let currentUser = null;
let currentGroupId = null;
let currentUserRole = null;
let groupRules = null;
let members = [];

const groupSelector = () => document.getElementById("groupSelector");
const editRatesBtn = () => document.getElementById("editRatesBtn");
const pendingPenaltiesList = () => document.getElementById("pendingPenaltiesWrap");
const collectedInterestList = () => document.getElementById("collectedInterestWrap");
const spinner = () => document.getElementById("spinner");
const editModal = () => document.getElementById("editModal");
const modalForm = () => document.getElementById("modalForm");
const modalTitle = () => document.getElementById("modalTitle");

export async function init() {
  // "?" on the three rate figures: what each is and where it comes from.
  [
    ["rateCardLoan", "Loan interest rate", "The monthly interest rate the group charges on loans, for month 1, month 2 and month 3 onward. From the group's rules; change it with Edit rates."],
    ["rateCardPenalty", "Late payment penalty", "What a late contribution is charged, from the group's rules. Applies after the grace period."],
    ["rateCardGrace", "Grace period", "Days after a due date before a late-payment penalty starts, from the group's rules."],
  ].forEach(([id, title, description]) => {
    const card = document.getElementById(id);
    if (card) attachCardInfo(card, { label: `About ${title}`, content: infoContent({ title, description }) });
  });

  document.getElementById("closeModal")?.addEventListener("click", closeEditRatesModal);
  document.getElementById("cancelModalBtn")?.addEventListener("click", closeEditRatesModal);
  editModal()?.addEventListener("click", (e) => {
    if (e.target === editModal()) closeEditRatesModal();
  });

  editRatesBtn()?.addEventListener("click", () => {
    if (!currentGroupId) {
      showToast("Please select a group first", "error");
      return;
    }
    openEditRatesModal();
  });

  document.getElementById("saveModalBtn")?.addEventListener("click", saveRateChanges);

  groupSelector()?.addEventListener("change", async (e) => {
    currentGroupId = e.target.value;
    if (currentGroupId) {
      sessionStorage.setItem("selectedGroupId", currentGroupId);
      await loadGroupData();
    }
  });

  try {
    currentUser = await requireSession(); // redirects to login on 401
  } catch (error) {
    handleApiError(error, "Could not verify your session.");
    return;
  }

  await loadAdminGroups();
}
if (!window.__bnSpa) {
  document.addEventListener("DOMContentLoaded", () => { init(); });
}

async function loadAdminGroups() {
  showSpinner(true);
  try {
    const groups = await listMyGroups();
    const adminGroups = groups.filter((g) => RATES_ADMIN_ROLES.includes(g.myRole));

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

    const urlParams = new URLSearchParams(window.location.search);
    const stored = urlParams.get("groupId")
      || sessionStorage.getItem("selectedGroupId")
      || localStorage.getItem("selectedGroupId");
    const match = adminGroups.find((g) => (g.groupId || g.id) === stored);
    const chosen = match || adminGroups[0];
    currentGroupId = chosen.groupId || chosen.id;
    currentUserRole = chosen.myRole;
    if (selector) selector.value = currentGroupId;
    sessionStorage.setItem("selectedGroupId", currentGroupId);

    await loadGroupData();
  } catch (error) {
    handleApiError(error, "Failed to load groups");
  } finally {
    showSpinner(false);
  }
}

async function loadGroupData() {
  if (!currentGroupId) return;
  showSpinner(true);
  try {
    await loadRules();
    await loadMembers();
    await Promise.all([loadPendingPenalties(), loadCollectedInterest()]);
  } catch (error) {
    handleApiError(error, "Failed to load group data");
  } finally {
    showSpinner(false);
  }
}

async function loadRules() {
  try {
    groupRules = await apiGet("rules.get", {groupId: currentGroupId});
  } catch (error) {
    groupRules = null;
    handleApiError(error, "Failed to load group rules");
    return;
  }
  renderRateSummary();
}

function renderRateSummary() {
  const loanInterestEl = document.getElementById("loanInterestRate");
  if (loanInterestEl) {
    const m1 = numberOf(groupRules?.loanInterestRateMonth1);
    const m2 = numberOf(groupRules?.loanInterestRateMonth2);
    const m3 = numberOf(groupRules?.loanInterestRateMonth3);
    loanInterestEl.textContent = m1 > 0 || m2 > 0 || m3 > 0
      ? `${m1}% (M1), ${m2}% (M2), ${m3}% (M3+)`
      : "0%";
  }

  // The API models penalties as a flat daily amount, not a percentage rate —
  // this tile shows the loan penalty's daily amount accordingly.
  const latePenaltyEl = document.getElementById("latePenaltyRate");
  if (latePenaltyEl) {
    latePenaltyEl.textContent = `${formatCurrency(groupRules?.loanPenaltyDailyAmount)}/day`;
  }

  const gracePeriodEl = document.getElementById("gracePeriod");
  if (gracePeriodEl) {
    gracePeriodEl.textContent = `${numberOf(groupRules?.loanPenaltyGracePeriodDays)} days`;
  }
}

async function loadMembers() {
  try {
    const data = await apiGet("members.list", {groupId: currentGroupId});
    members = Array.isArray(data && data.members) ? data.members : [];
  } catch (error) {
    members = [];
    handleApiError(error, "Failed to load members");
  }
}

/**
 * Every member's live obligations, in parallel (never a sequential loop of
 * single awaits). Penalty figures here are computed server-side, on read.
 */
async function loadPendingPenalties() {
  const container = pendingPenaltiesList();
  if (!container) return;

  if (members.length === 0) {
    container.textContent = "";
    container.appendChild(emptyState("", "No members in this group yet"));
    return;
  }

  try {
    const results = await Promise.all(
      members.map((m) =>
        apiGet("payments.obligations", {groupId: currentGroupId, uid: m.uid})
          .catch((error) => {
            console.error(`Failed to load obligations for ${m.uid}`, error);
            return null;
          }),
      ),
    );

    const rows = [];
    members.forEach((member, index) => {
      const obligations = results[index];
      if (!obligations) return;

      const seedArrears = numberOf(obligations.seedMoney?.arrears);
      if (seedArrears > 0) {
        rows.push({
          memberName: member.fullName || "Unknown",
          type: "Seed Money",
          amount: seedArrears,
          penaltyAccrued: numberOf(penaltyOwed(obligations.seedMoney?.penalty)),
          dueDate: obligations.seedMoney?.dueDate || null,
        });
      }

      // Owed months only — a month outside the cycle (or not begun) owes nothing.
      const months = owedMonths(obligations);
      if (months.length) {
        months.forEach((month) => {
          const arrears = numberOf(month.arrears);
          if (arrears > 0) {
            rows.push({
              memberName: member.fullName || "Unknown",
              type: `Monthly Contribution (${month.month})`,
              amount: arrears,
              penaltyAccrued: numberOf(penaltyOwed(month.penalty)),
              dueDate: month.dueDate || null,
            });
          }
        });
      }

      const feeArrears = numberOf(obligations.serviceFee?.arrears);
      if (feeArrears > 0) {
        rows.push({
          memberName: member.fullName || "Unknown",
          type: "Service Fee",
          amount: feeArrears,
          penaltyAccrued: numberOf(penaltyOwed(obligations.serviceFee?.penalty)),
          dueDate: obligations.serviceFee?.dueDate || null,
        });
      }
    });

    renderPendingPenalties(rows);
  } catch (error) {
    container.textContent = "";
    container.appendChild(emptyState("", "Error loading penalties"));
    handleApiError(error, "Failed to load penalties data");
  }
}

function renderPendingPenalties(rows) {
  const container = pendingPenaltiesList();
  if (!container) return;
  container.textContent = "";

  if (rows.length === 0) {
    container.appendChild(emptyState("", "No outstanding arrears"));
    return;
  }

  const table = el("table", "table table-responsive");
  const thead = el("thead");
  const headRow = el("tr");
  // createPenaltyRow() below right-aligns the Amount cell (cell-right); this
  // header did not, so the figures never lined up under their label.
  ["Member", "Type", "Amount", "Due Date", "Details", "Status"].forEach((label) => {
    const th = el("th");
    if (label === "Amount") th.className = "cell-right";
    th.textContent = label;
    headRow.appendChild(th);
  });
  thead.appendChild(headRow);
  table.appendChild(thead);

  const tbody = el("tbody");
  rows.forEach((row) => tbody.appendChild(createPenaltyRow(row)));
  table.appendChild(tbody);

  container.appendChild(table);
  attachColumnHelp(table, {
    "Amount": "What this member still owes on that item, from the server's own balance. Penalties accrue on top and show under Details.",
    "Due Date": "The date the payment was due, from the group's rules.",
    "Details": "The live penalty accrued on a late item, when there is one.",
    "Status": "Penalty accruing: late and past the grace period. Outstanding: owed, not yet at penalty.",
  });
}

/**
 * Renders one outstanding-arrears row as a <tr> for the
 * .table.table-responsive component (pure-CSS desktop table / mobile card
 * collapse, same pattern as manage_loans_sql.js's createLoanRow). Carries
 * every field penaltyItem() used to show: member, arrears type, amount, due
 * date, status badge, and the conditional live-penalty note folded into a
 * "Details" cell that stays empty (data-label="") when no penalty accrued.
 */
function createPenaltyRow(row) {
  const tr = el("tr");

  const memberCell = el("td");
  memberCell.dataset.label = "Member";
  memberCell.textContent = row.memberName;
  tr.appendChild(memberCell);

  const typeCell = el("td");
  typeCell.dataset.label = "Type";
  typeCell.textContent = row.type;
  tr.appendChild(typeCell);

  const amountCell = el("td", "cell-right");
  amountCell.dataset.label = "Amount";
  amountCell.textContent = formatCurrency(row.amount);
  tr.appendChild(amountCell);

  const dueDateCell = el("td");
  dueDateCell.dataset.label = "Due Date";
  dueDateCell.textContent = formatDate(row.dueDate);
  tr.appendChild(dueDateCell);

  const detailsCell = el("td");
  if (row.penaltyAccrued > 0) {
    const penaltyLine = el("div");
    penaltyLine.style.cssText = "font-size: var(--bn-text-sm); color: var(--bn-danger);";
    penaltyLine.textContent = `Live penalty: ${formatCurrency(row.penaltyAccrued)}`;
    detailsCell.appendChild(penaltyLine);
  }
  detailsCell.dataset.label = detailsCell.childNodes.length ? "Details" : "";
  tr.appendChild(detailsCell);

  const statusCell = el("td");
  statusCell.dataset.label = "Status";
  const badge = el("span", `badge badge-${row.penaltyAccrued > 0 ? "danger" : "warning"}`);
  badge.textContent = row.penaltyAccrued > 0 ? "Penalty accruing" : "Outstanding";
  statusCell.appendChild(badge);
  tr.appendChild(statusCell);

  return tr;
}

/**
 * Interest on issued loans (loans.list) + the interest actually RECEIVED
 * (payments.accountingSummary.interestEarned). C1c: the headline was the
 * browser's sum of each loan's scheduled interest — interest CHARGED — for
 * disbursed/completed loans only, labelled "collected". It dropped every loan
 * still being repaid (status `approved`) and counted interest not yet paid.
 */
async function loadCollectedInterest() {
  const container = collectedInterestList();
  if (!container) return;

  try {
    const [data, accounting] = await Promise.all([
      apiGet("loans.list", {groupId: currentGroupId}),
      // A failed summary shows "—", never a browser sum.
      apiGet("payments.accountingSummary", {groupId: currentGroupId}).catch(() => null),
    ]);
    const loans = Array.isArray(data && data.loans) ? data.loans : [];

    // Every ISSUED loan that carries interest — the same status set as
    // loans.list's summary.totalInterest ("Interest charged on loans").
    const interestLoans = loans.filter(
      (loan) => ["approved", "disbursed", "completed", "defaulted"].includes(loan.status)
        && numberOf(loan.totalInterest) > 0,
    );

    renderCollectedInterest(interestLoans, accounting);
  } catch (error) {
    container.textContent = "";
    container.appendChild(emptyState("", "Error loading interest data"));
    handleApiError(error, "Failed to load loan interest data");
  }
}

function renderCollectedInterest(loans, accounting) {
  const container = collectedInterestList();
  if (!container) return;
  container.textContent = "";

  // The server's own figure: the interest part of every approved repayment.
  const received = accounting && accounting.interestEarned != null ? accounting.interestEarned : null;
  const summary = el("div", "interest-summary");
  const summaryCard = el("div", "summary-card");
  const label = el("div", "summary-label");
  label.textContent = "Interest received (all time)";
  const value = el("div", "summary-value");
  value.textContent = received != null ? formatCurrency(received) : "—";
  summaryCard.append(label, value);
  summary.appendChild(summaryCard);
  container.appendChild(summary);

  if (loans.length === 0) {
    container.appendChild(emptyState("", "No loans with interest yet"));
    return;
  }

  const table = el("table", "table table-responsive");
  const thead = el("thead");
  const headRow = el("tr");
  // createInterestRow() right-aligns the two money columns (cell-right).
  const MONEY_HEADERS = new Set(["Loan amount", "Interest charged"]);
  ["Borrower", "Loan amount", "Interest charged", "Given out", "Status"].forEach((label2) => {
    const th = el("th");
    if (MONEY_HEADERS.has(label2)) th.className = "cell-right";
    th.textContent = label2;
    headRow.appendChild(th);
  });
  thead.appendChild(headRow);
  table.appendChild(thead);

  const tbody = el("tbody");
  loans.forEach((loan) => tbody.appendChild(createInterestRow(loan)));
  table.appendChild(tbody);

  container.appendChild(table);
  attachColumnHelp(table, {
    "Loan amount": "The principal paid out on this loan.",
    "Interest charged": "Interest set on this loan when it was priced, paid yet or not. "
      + "What members have actually paid is the \"Interest received\" figure above.",
    "Given out": "The date the money was paid out (the approval date when no pay-out date is recorded).",
  });
}

/**
 * Renders one disbursed/completed loan's interest as a <tr> for the
 * .table.table-responsive component (pure-CSS desktop table / mobile card
 * collapse, same pattern as manage_loans_sql.js's createLoanRow). Carries
 * every field interestItem() used to show: borrower, loan principal,
 * interest, disbursed date, and status badge.
 */
function createInterestRow(loan) {
  const tr = el("tr");

  const borrowerCell = el("td");
  borrowerCell.dataset.label = "Borrower";
  borrowerCell.textContent = loan.borrowerName || "Unknown";
  tr.appendChild(borrowerCell);

  const loanAmountCell = el("td", "cell-right");
  loanAmountCell.dataset.label = "Loan amount";
  loanAmountCell.textContent = formatCurrency(loan.principalAmount ?? loan.approvedAmount);
  tr.appendChild(loanAmountCell);

  const interestCell = el("td", "cell-right");
  interestCell.dataset.label = "Interest charged";
  interestCell.textContent = formatCurrency(loan.totalInterest);
  tr.appendChild(interestCell);

  const disbursedCell = el("td");
  disbursedCell.dataset.label = "Given out";
  disbursedCell.textContent = formatDate(loan.disbursedAt || loan.approvedAt);
  tr.appendChild(disbursedCell);

  const statusCell = el("td");
  statusCell.dataset.label = "Status";
  const badge = el("span", `badge badge-${loan.status === "completed" ? "success" : "info"}`);
  badge.textContent = loan.status;
  statusCell.appendChild(badge);
  tr.appendChild(statusCell);

  return tr;
}

// ── Edit Rates modal ─────────────────────────────────────────────────────────
/**
 * Only the fields update_rules() actually whitelists for interest/penalties
 * are editable. seedMoneyAmount / monthlyContributionAmount are whitelisted
 * too but belong to manage_payments_sql.js's settings modal, not this page.
 * loanPenalty.rate / monthlyPenalty.rate from the original modal have no
 * server column any more (flat daily amount replaced the rate) — deferred.
 */
function openEditRatesModal() {
  if (!groupRules) {
    showToast("Rate data is not loaded yet — try again in a moment.", "error");
    return;
  }
  if (currentUserRole !== "senior_admin") {
    showToast("Only a senior admin can edit interest & penalty rates.", "warning");
    // Still show the form read-only-ish so an admin can see current values;
    // the server is the real gate and will reject a save with 403.
  }

  if (modalTitle()) modalTitle().textContent = "Edit Interest Rates & Penalties";

  const form = modalForm();
  if (!form) return;
  form.textContent = "";

  form.append(
    formSection("Loan Interest Rates", [
      selectField(
        "editLoanInterestMethod",
        "Interest Calculation Method",
        groupRules.loanInterestCalculationMethod,
        [
          ["reduced_balance", "Reducing balance (interest on what is still owed)"],
          ["flat_rate", "Flat rate (interest on the original amount, every month)"],
        ],
        "Flat rate charges the Month 1 rate on the full loan amount for every month "
        + "of the term, so it costs more than reducing balance at the same rate. "
        + "Existing loans keep the terms they were approved on.",
      ),
      numberField("editLoanInterestM1", "Month 1 Rate (%)", groupRules.loanInterestRateMonth1, {step: "0.1", min: "0"}),
      numberField("editLoanInterestM2", "Month 2 Rate (%)", groupRules.loanInterestRateMonth2, {step: "0.1", min: "0"}),
      numberField("editLoanInterestM3", "Month 3+ Rate (%)", groupRules.loanInterestRateMonth3, {step: "0.1", min: "0"}),
    ]),
    formSection("Loan Penalty", [
      numberField("editLoanPenaltyDailyAmount", "Daily Penalty (MWK)", groupRules.loanPenaltyDailyAmount, {step: "0.01", min: "0"}),
      numberField("editLoanGracePeriod", "Grace Period (days)", groupRules.loanPenaltyGracePeriodDays, {min: "0"}),
    ]),
    formSection("Contribution Penalty", [
      numberField("editContributionPenaltyDailyAmount", "Daily Penalty (MWK)", groupRules.contributionPenaltyDailyAmount, {step: "0.01", min: "0"}),
      numberField("editContributionGracePeriod", "Grace Period (days)", groupRules.contributionPenaltyGracePeriodDays, {min: "0"}),
    ]),
  );

  showModal("editModal");
}

function formSection(title, fields) {
  const section = el("div", "form-section");
  const heading = el("h4", "form-section-title");
  heading.textContent = title;
  section.appendChild(heading);
  const row = el("div", "form-row");
  fields.forEach((f) => row.appendChild(f));
  section.appendChild(row);
  return section;
}

/**
 * A labelled <select>, with optional plain-English help beneath it. Used for the
 * interest calculation method, which changes what every future loan costs — an
 * admin should not have to guess what the two options mean.
 * @param {string} id
 * @param {string} label
 * @param {*} value current value
 * @param {Array<Array<string>>} options [value, label] pairs
 * @param {string} [help] explanatory text shown under the control
 * @return {HTMLElement}
 */
function selectField(id, label, value, options, help) {
  const group = el("div", "form-group");
  const labelEl = el("label", "form-label");
  labelEl.textContent = label;

  const select = document.createElement("select");
  select.className = "form-input";
  select.id = id;
  for (const [optValue, optLabel] of options) {
    const opt = document.createElement("option");
    opt.value = optValue;
    opt.textContent = optLabel;
    select.appendChild(opt);
  }
  // Falls back to the conservative existing behaviour when the group has no
  // value stored — never silently reprice a group's loans.
  select.value = value === "flat_rate" ? "flat_rate" : "reduced_balance";

  group.append(labelEl, select);

  if (help) {
    const hint = el("small", "form-hint");
    hint.style.cssText = "color: var(--bn-gray); display: block; margin-top: 0.25rem;";
    hint.textContent = help;
    group.appendChild(hint);
  }
  return group;
}

function numberField(id, label, value, attrs = {}) {
  const group = el("div", "form-group");
  const labelEl = el("label", "form-label");
  labelEl.textContent = label;
  const input = document.createElement("input");
  input.type = "number";
  input.className = "form-input";
  input.id = id;
  input.value = value !== undefined && value !== null ? String(value) : "0";
  Object.entries(attrs).forEach(([k, v]) => input.setAttribute(k, v));
  group.append(labelEl, input);
  return group;
}

function closeEditRatesModal() {
  hideModal("editModal");
}

const RATE_FIELD_MAP = [
  ["editLoanInterestM1", "loanInterestRateMonth1"],
  ["editLoanInterestM2", "loanInterestRateMonth2"],
  ["editLoanInterestM3", "loanInterestRateMonth3"],
  ["editLoanPenaltyDailyAmount", "loanPenaltyDailyAmount"],
  ["editLoanGracePeriod", "loanPenaltyGracePeriodDays"],
  ["editContributionPenaltyDailyAmount", "contributionPenaltyDailyAmount"],
  ["editContributionGracePeriod", "contributionPenaltyGracePeriodDays"],
];

async function saveRateChanges() {
  if (!currentGroupId) {
    showToast("No group selected", "error");
    return;
  }

  const payload = {groupId: currentGroupId};

  // Sent separately from RATE_FIELD_MAP: that loop parseFloat()s every value,
  // which would turn this ENUM string into NaN and drop it.
  const methodNode = document.getElementById("editLoanInterestMethod");
  if (methodNode && methodNode.value) {
    payload.loanInterestCalculationMethod = methodNode.value;
  }

  RATE_FIELD_MAP.forEach(([inputId, ruleField]) => {
    const node = document.getElementById(inputId);
    if (!node || node.value === "") return;
    const value = parseFloat(node.value);
    if (Number.isFinite(value)) payload[ruleField] = value;
  });

  showSpinner(true);
  try {
    await apiPost("rules.update", payload);
    showToast("Rates updated successfully", "success");
    closeEditRatesModal();
    await loadGroupData();
  } catch (error) {
    if (error instanceof ApiError && error.status === 403) {
      showToast("Only a senior admin can change group rules.", "error");
    } else {
      handleApiError(error, "Failed to save rate changes");
    }
  } finally {
    showSpinner(false);
  }
}

// ── Helpers ─────────────────────────────────────────────────────────────────
function el(tag, className) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  return node;
}

function emptyState(icon, text) {
  const wrap = el("div", "empty-state");
  const p = el("p", "empty-state-text");
  p.textContent = text;
  wrap.append(p);
  return wrap;
}

function numberOf(value) {
  const n = parseFloat(value);
  return Number.isFinite(n) ? n : 0;
}

function formatDate(value) {
  if (!value) return "N/A";
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? "N/A" : d.toLocaleDateString();
}

function showModal(id) {
  const modal = document.getElementById(id);
  if (!modal) return;
  modal.classList.remove("hidden");
  modal.classList.add("active");
  document.body.style.overflow = "hidden";
}

function hideModal(id) {
  const modal = document.getElementById(id);
  if (!modal) return;
  modal.classList.add("hidden");
  modal.classList.remove("active");
  document.body.style.overflow = "";
}

function showSpinner(show) {
  const node = spinner();
  if (node) node.classList.toggle("hidden", !show);
}

function handleApiError(error, fallback) {
  if (error instanceof ApiError) {
    if (error.status === 401) {
      redirectToLogin();
      return;
    }
    if (error.status === 403) {
      showToast("You do not have permission to do that.", "error");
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
 * The penalty still OWED — net of anything paid or waived. amountAccrued is
 * the GROSS charge and ignores waivers, so using it where the figure means
 * "owed" would keep billing a member for a penalty already written off.
 * @param {Object} penalty
 * @return {string}
 */
function penaltyOwed(penalty) {
  if (!penalty) return "0.00";
  return penalty.amountOutstanding != null ? penalty.amountOutstanding : penalty.amountAccrued;
}
