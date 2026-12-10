/**
 * user_dashboard_sql.js — SQL/API port of the LIVE member dashboard
 * (scripts/user_dashboard.js). This is the member's financial home page: what
 * they owe (seed money, monthly contributions, service fee, arrears + live
 * penalties) and what they have borrowed.
 *
 * PATTERN (copied from scripts/select_group_sql.js):
 *   1. import ONLY from ./api.js — no firebaseConfig, no onAuthStateChanged.
 *   2. await requireSession() first; it redirects to login on 401 and never
 *      resolves, so nothing below runs against a dead session.
 *   3. apiGet for data, catching ApiError and branching on err.status.
 *   4. Logout calls logout() from api.js, not Firebase signOut.
 *
 * MONEY: the API returns money as canonical 2dp strings (integer minor units on
 * the server). This file NEVER does float arithmetic on money — sums are done in
 * integer minor units (toMinor / fromMinor) and every amount reaches the DOM via
 * textContent. The server is the source of truth; nothing here re-rounds it.
 *
 * SECURITY: every server string (group names, notification titles/messages,
 * money) is placed with createElement + textContent. There is no innerHTML
 * carrying server data anywhere in this file.
 *
 * SCOPE: this is a READ/DISPLAY port. The write flows in the Firebase original
 * (loan-booking form, proof-of-payment upload) require POST endpoints / file
 * storage that are out of this brief's scope, so those buttons surface a toast
 * rather than silently doing nothing. See the report for the named gaps.
 */

import { requireSession, apiGet, apiPost, logout, ApiError, redirectToLogin, listMyGroups, apiUrl } from "./api.js";
import { attachCardInfo, infoContent } from "./card_info.js";
import { renderQuickAmounts, formatDateTime, isoSortKey } from "./ui.js?v=20261231";
import { formatCurrency } from "./utils_financial.js";
import { owedMonths, cycleMonths, isCycleMonth, isOutOfCycleMonth } from "./obligation_months.js";
import { enhanceTable } from "./bn_table_grid.js?v=20261229";
import { setBreakdown, stampsFor } from "./breakdown_data.js?v=20261228";

// Admin-equivalent roles: decide the admin toggle and the admin-switch button.
const ADMIN_ROLES = ["admin", "senior_admin", "treasurer"];

// Payment-type labels, matching the Firebase original's display strings.
const PAYMENT_TYPE_LABELS = {
  seed_money: "Seed Money",
  monthly_contribution: "Monthly Contribution",
  service_fee: "Service Fee",
};

// One idle hour, matching the original session timeout.
const SESSION_IDLE_MS = 60 * 60 * 1000;

// Module state.
let currentUser = null;
let userGroups = [];
let currentGroup = null;
let isAdmin = false;
let sessionTimer = null;

// Payment Calendar state: the month currently in view, and the last-built
// event map (date-key -> array of event descriptors) so prev/next re-render
// without re-fetching.

export async function init() {
  wireStaticHandlers();
  loadUserDashboardEntry();
}

if (!window.__bnSpa) {
  document.addEventListener("DOMContentLoaded", () => { init(); });
}

/**
 * Re-resolve a group to land on when no valid selectedGroupId is available,
 * mirroring login_sql.js's last-used-else-first logic. Writes the resolution
 * to both storages. Returns true if the caller should continue rendering the
 * CURRENT page in place (a member-role group was resolved), false if it has
 * already navigated away (zero groups, or an admin-role group).
 */
async function resolveGroupOrRedirect() {
  let groups = [];
  try {
    groups = await listMyGroups();
  } catch (error) {
    groups = [];
  }

  if (!groups.length) {
    window.location.href = "admin_registration.html";
    return false;
  }

  const lastGroupId =
    localStorage.getItem("selectedGroupId") ||
    sessionStorage.getItem("selectedGroupId");
  const target = groups.find((g) => g.groupId === lastGroupId) || groups[0];
  const role = ADMIN_ROLES.includes(target.myRole) ? "admin" : "user";

  localStorage.setItem("selectedGroupId", target.groupId);
  localStorage.setItem("userRole", role);
  sessionStorage.setItem("selectedGroupId", target.groupId);
  sessionStorage.setItem("userRole", role);

  if (role === "admin") {
    window.location.href = "admin_dashboard.html";
    return false;
  }

  return true;
}

/**
 * Entry point. Gates on the session, resolves the selected group, then loads it.
 * Renamed from `init` to `loadUserDashboardEntry` so the module can export a
 * top-level `init()` for the SPA router without a duplicate declaration.
 */
async function loadUserDashboardEntry() {
  showSpinner(true);
  currentUser = await requireSession();
  renderIdentity(currentUser);
  resetSessionTimer();

  let groupId = getSelectedGroupId();
  if (!groupId) {
    // No group chosen — resolve one the same way login does instead of
    // bouncing through the retired select_group.html.
    const shouldContinue = await resolveGroupOrRedirect();
    if (!shouldContinue) {
      showSpinner(false);
      return;
    }
    groupId = getSelectedGroupId();
  }

  try {
    const data = await apiGet("groups.mine");
    userGroups = Array.isArray(data && data.groups) ? data.groups : [];
  } catch (error) {
    handleSessionError(error);
    userGroups = [];
  }

  currentGroup = userGroups.find((g) => g.groupId === groupId) || null;

  if (!currentGroup) {
    // The stored group is not one this member belongs to (any more). Re-pick.
    const shouldContinue = await resolveGroupOrRedirect();
    if (!shouldContinue) {
      showSpinner(false);
      return;
    }
    groupId = getSelectedGroupId();
    currentGroup = userGroups.find((g) => g.groupId === groupId) || null;
    if (!currentGroup) {
      // Resolved group still isn't in the cached list (e.g. permissions
      // changed mid-session) — reload so the dashboard re-fetches cleanly.
      window.location.reload();
      return;
    }
  }

  renderGroupsList();
  updateCurrentGroupDisplay();
  applyRole();

  try {
    await loadDashboard(groupId);
  } finally {
    showSpinner(false);
  }
  openPendingDeepLink();
}

/** Deep-link target read from ?open= by wireStaticHandlers(); opened once the group is known. */
let pendingDeepLink = null;

/** Opens the ?open= modal once, now that currentGroup is set. */
function openPendingDeepLink() {
  const target = pendingDeepLink;
  pendingDeepLink = null;
  if (!target || !currentGroup) return;
  if (target === "loan-request") openLoanModal();
  else if (target === "upload-payment") openPaymentModal();
}

/**
 * Toggle the full-page loading overlay, mirroring admin_dashboard_sql.js.
 * @param {boolean} show
 */
function showSpinner(show) {
  const spinner = document.getElementById("spinner");
  if (!spinner) return;
  // Only the first load covers the page. Once the cards hold data (flag set in
  // loadDashboard), a refresh (group switch, after a payment) leaves them visible.
  if (show && document.getElementById("statGrid")?.dataset.loaded === "1") return;
  if (show) spinner.classList.remove("hidden");
  else spinner.classList.add("hidden");
}

/* ------------------------------------------------------------------ *
 * Identity + role
 * ------------------------------------------------------------------ */

/**
 * Header identity from the session user.
 * @param {Object} user {uid, email, fullName}
 */
function renderIdentity(user) {
  const email = typeof user.email === "string" ? user.email : "";
  const displayName =
    (typeof user.fullName === "string" && user.fullName.trim()) ||
    (email ? email.split("@")[0] : "Member");

  setText("userName", displayName);
  setText("userInitials", getInitials(displayName));

  const avatar = document.getElementById("userAvatar");
  if (avatar && !avatar.querySelector("img")) avatar.textContent =
    getInitials(displayName);
}

/**
 * First-two-letters initials from a display name.
 * @param {string} name
 * @return {string}
 */
function getInitials(name) {
  if (!name) return "U";
  const parts = name.trim().split(/\s+/);
  if (parts.length >= 2) return (parts[0][0] + parts[1][0]).toUpperCase();
  return name.substring(0, 2).toUpperCase();
}

/**
 * Show admin-only affordances when the caller is admin-equivalent in this group.
 * Client role is UX ONLY — the server re-checks every call.
 */
function applyRole() {
  const role =
    currentGroup && typeof currentGroup.myRole === "string"
      ? currentGroup.myRole
      : "member";
  isAdmin = ADMIN_ROLES.includes(role);

  const viewToggle = document.getElementById("viewToggle");
  if (viewToggle) viewToggle.classList.toggle("hidden", !isAdmin);

  const mobileSwitchToAdmin = document.getElementById("mobileSwitchToAdmin");
  const mobileNav = document.querySelector(".mobile-nav");
  if (mobileSwitchToAdmin) mobileSwitchToAdmin.classList.toggle("hidden", !isAdmin);
  if (mobileNav) mobileNav.classList.toggle("has-admin", isAdmin);
}

/* ------------------------------------------------------------------ *
 * Group list + current-group display
 * ------------------------------------------------------------------ */

/**
 * Render the member's groups in the sidebar list.
 */
function renderGroupsList() {
  const list = document.getElementById("groupSelectionList");
  if (!list) return;
  list.replaceChildren();

  if (!userGroups.length) {
    list.appendChild(
      buildEmptyState(
        "\u{1F4C1}",
        "You're not a member of any groups yet. Contact your group admin to be added.",
      ),
    );
    return;
  }

  for (const group of userGroups) {
    list.appendChild(buildGroupCard(group));
  }
}

/**
 * One sidebar group card.
 * @param {Object} group
 * @return {HTMLElement}
 */
function buildGroupCard(group) {
  const selected = currentGroup && currentGroup.groupId === group.groupId;
  const role = typeof group.myRole === "string" ? group.myRole : "member";

  const card = document.createElement("div");
  card.className = "group-card" + (selected ? " selected" : "");
  if (!selected) {
    card.addEventListener("click", () => selectUserGroup(group.groupId));
  }

  const header = document.createElement("div");
  header.className = "group-card-header";

  const name = document.createElement("h4");
  name.className = "group-name";
  name.textContent = group.groupName || "Unnamed Group";

  const badge = document.createElement("span");
  badge.className =
    "badge badge-" + (ADMIN_ROLES.includes(role) ? "accent" : "secondary");
  badge.textContent = role;

  header.appendChild(name);
  header.appendChild(badge);
  card.appendChild(header);

  const stats = document.createElement("div");
  stats.className = "group-card-stats";
  const stat = document.createElement("div");
  stat.className = "group-stat";
  const statValue = document.createElement("span");
  statValue.className = "group-stat-value";
  statValue.textContent = String(
    (group.statistics && group.statistics.totalMembers) || 0,
  );
  const statLabel = document.createElement("span");
  statLabel.className = "group-stat-label";
  statLabel.textContent = "Members";
  stat.appendChild(statValue);
  stat.appendChild(statLabel);
  stats.appendChild(stat);
  card.appendChild(stats);

  if (selected) {
    const active = document.createElement("div");
    active.className = "group-card-active-badge";
    active.textContent = "Active";
    card.appendChild(active);
  }

  return card;
}

/**
 * Update the current-group chip in the top nav.
 */
function updateCurrentGroupDisplay() {
  const display = document.getElementById("currentGroupDisplay");
  const name = document.getElementById("currentGroupName");
  const icon = document.getElementById("currentGroupIcon");
  if (!display || !name) return;

  if (currentGroup && currentGroup.groupName) {
    display.style.display = "flex";
    name.textContent = currentGroup.groupName;
    if (icon) icon.textContent = currentGroup.groupName.charAt(0).toUpperCase();
  } else {
    display.style.display = "none";
  }
}

/**
 * Switch the selected group and reload. selectedGroupId is navigation state
 * (not identity) — the session cookie is the only identity.
 * @param {string} groupId
 */
async function selectUserGroup(groupId) {
  if (getSelectedGroupId() === groupId) return;
  saveSelectedGroupId(groupId);
  currentGroup = userGroups.find((g) => g.groupId === groupId) || null;
  if (!currentGroup) return;

  renderGroupsList();
  updateCurrentGroupDisplay();
  applyRole();
  // A different group: the cards and Pay rows on screen belong to the OLD group,
  // so cover them like a first load (review 2026-12-10: a Pay click during the
  // switch opened the form for the new group with the old group's item).
  const statGrid = document.getElementById("statGrid");
  if (statGrid) delete statGrid.dataset.loaded;
  showSpinner(true);
  try {
    await loadDashboard(groupId);
  } finally {
    showSpinner(false);
  }
}
window.selectUserGroup = selectUserGroup;

/**
 * Dismiss the "Due" badge on the next-payment stat tile. The badge is
 * re-shown on the next data refresh by renderNextMonthlyPayment() if the
 * obligation is still overdue, so this only hides the current instance.
 * @param {Event} event
 */
window.dismissNextPaymentBadge = function dismissNextPaymentBadge(event) {
  event.stopPropagation(); // badge sits on top of the parent stat tile's own click-through
  event.target.style.display = "none";
};

/**
 * Dismiss the "Due" badge on the active-loans stat tile. The badge is
 * re-shown on the next data refresh by renderActiveLoans() if it decides
 * to show it again, so this only hides the current instance.
 * @param {Event} event
 */
window.dismissActiveLoansBadge = function dismissActiveLoansBadge(event) {
  event.stopPropagation(); // badge sits on top of the parent stat tile's own click-through
  event.target.style.display = "none";
};

/* ------------------------------------------------------------------ *
 * Dashboard load — obligations, payments, loans, notifications
 * ------------------------------------------------------------------ */

/**
 * Load and render every data section for one group.
 * @param {string} groupId
 */
async function loadDashboard(groupId) {
  // Reset per-load so switching groups can surface a fresh warning too.
  fetchFailureWarned = false;

  const [obligations, payments, loans, members, transparency, groupMoney, pool, statement] = await Promise.all([
    safeGet("payments.obligations", { groupId }),
    safeGet("payments.list", { groupId }),
    safeGet("loans.list", { groupId }),
    safeGet("members.list", { groupId }),
    // Group-wide lending position — every member sees the same figures.
    safeGet("loans.transparency", { groupId }),
    // SIMPLIFY_PLAN C12: money in the group now (same server figure as the admin Cash left).
    safeGet("payments.groupMoney", { groupId }),
    // STORY_PLAN S1: the group pool and my estimated share. Quiet: a 403 here is the admin's "hide the pool"
    // switch (or a share-out that cannot be worked out), not a load failure, so the card just stays hidden.
    quietGet("cycle.pool", { groupId }),
    quietGet("statement.get", { groupId }),
  ]);

  const obligationRows = obligations || emptyObligations();
  /* THIS IS THE "MY" DASHBOARD — every row below is the signed-in member's.
     payments.list and loans.list scope themselves to the caller for a plain
     MEMBER, but return the WHOLE GROUP for an admin. An admin opening their own
     dashboard therefore saw the group's four loans reported as their own
     ("Loans 4" on a card whose owner has exactly one), and every member's
     obligations mixed into their payment list.
     Filtering here is presentation only — the server-side scoping is what
     actually stops a member seeing anyone else's data. */
  const myUid = currentUser && currentUser.uid;
  const mine = (rows) => (myUid ? rows.filter((r) => String(r.uid) === String(myUid)) : rows);

  const paymentRows = mine(payments && Array.isArray(payments.payments)
    ? payments.payments
    : []);
  const paymentsSummary = (payments && payments.summary) || {};
  const loanRows = (loans && Array.isArray(loans.loans) ? loans.loans : [])
    .filter((l) => !myUid || String(l.borrowerId) === String(myUid));
  const loansSummary = (loans && loans.summary) || {};
  const obligationsSummary = (obligations && obligations.summary) || {};
  const memberRows = members && Array.isArray(members.members)
    ? members.members
    : [];

  renderGroupLending(transparency, groupMoney);
  renderFinancialOverview(obligationRows, paymentRows, loanRows, paymentsSummary);
  renderGroupMembers(memberRows);
  renderActiveLoans(loanRows, loansSummary);
  renderMyLoansBreakdown(statement);
  renderPoolCard(pool, statement);
  renderBorrowingPower(groupId);
  renderWhatIOwe(obligationRows, obligationsSummary);

  // Kept so the arrears / all-payments modals can render without re-fetching.
  // The summaries travel with the rows: every modal footer below is a SERVER
  // total, so it must come from the same response that produced the rows it sits
  // under. Caching the rows without their summary is what forced the old
  // client-side re-summation.
  window.__dashboardData = {
    groupId,
    obligations: obligationRows,
    payments: paymentRows,
    loans: loanRows,
    obligationsSummary,
    paymentsSummary,
    loansSummary,
    // A COUNT, for the Group Members info panel. Cached here so the panel does
    // not have to read it back out of the DOM it just wrote.
    memberCount: memberRows.length,
  };

  // Re-scope Contributed/Pending to the month-filter's current selection
  // (defaults to the current month) now that payments are cached.
  applyDashboardMonthFilter();

  // The cards are drawn: drop the first-load overlay now rather than after the
  // notifications call, and never cover these cards again on a refresh.
  const statGrid = document.getElementById("statGrid");
  if (statGrid) statGrid.dataset.loaded = "1";
  showSpinner(false);

  await loadNotifications(groupId);
}

/**
 * GET that swallows a load error (returning null) but still bounces on a 401.
 * @param {string} action
 * @param {Object} params
 * @return {Promise<*>}
 */
async function safeGet(action, params) {
  try {
    return await apiGet(action, params);
  } catch (error) {
    handleSessionError(error);
    console.error(`Failed to load ${action}:`, error);
    warnFetchFailure();
    return null;
  }
}

/**
 * GET that returns null on ANY error without the "could not load" warning (still bounces on a 401). For optional
 * cards whose server refusal is a normal answer (STORY_PLAN S1 pool card).
 * @param {string} action
 * @param {Object} params
 * @return {Promise<*>}
 */
async function quietGet(action, params) {
  try {
    return await apiGet(action, params);
  } catch (error) {
    handleSessionError(error);
    return null;
  }
}

// Fires once per page load — a real fetch failure must never look identical
// to a genuinely empty/zero account (see FIX 2).
let fetchFailureWarned = false;

/** Last loans.eligibility payload, for the Borrowing Power drill-down. */
let lastEligibility = null;
/** Whether the last loans.eligibility call failed (badge says so, never guesses). */
let eligibilityCheckFailed = false;

/**
 * The My standing badge and its "Why" line, from loans.eligibility — the same
 * answer the Borrowing power card shows and request_loan enforces. Called by
 * renderMyStanding() (which may run first) and again when the answer arrives.
 */
function renderStandingEligibility() {
  const badge = document.getElementById("myStandingBadge");
  const body = document.getElementById("myStandingBody");
  const old = document.getElementById("myStandingWhy");
  if (old) old.remove();

  const data = lastEligibility;
  if (!data) {
    if (badge) {
      badge.textContent = eligibilityCheckFailed ? "Not checked" : "Checking...";
      badge.className = "badge";
    }
    return;
  }

  const eligible = data.eligible === true;
  if (badge) {
    badge.textContent = eligible ? "Can borrow" : "Cannot borrow";
    badge.className = "badge " + (eligible ? "badge-success" : "badge-danger");
  }

  // Say WHY, in the gate's own words. "Cannot borrow" with no reason leaves a
  // member no way to know what to fix.
  const reasons = Array.isArray(data.reasons) ? data.reasons : [];
  if (!eligible && reasons.length && body) {
    const why = document.createElement("p");
    why.id = "myStandingWhy";
    why.style.cssText =
      "margin: 0 0 var(--bn-space-3); color: var(--bn-gray); font-size: var(--bn-text-sm);";
    why.textContent = `Why: ${reasons.join(" · ")}`;
    body.prepend(why);
  }
}

/** Which hero card's drill-down is currently open, or null. */
let openDrilldown = null;

/**
 * Show a single, page-load-scoped toast the first time any dashboard
 * section fails to load. Subsequent failures in the same load are silent
 * (already covered by the one toast) but still console.error individually.
 */
function warnFetchFailure() {
  if (fetchFailureWarned) return;
  fetchFailureWarned = true;
  showToast(
    "Some information couldn't be loaded — try refreshing the page.",
    "danger",
  );
}

/**
 * A figure card is a link only while rows stand behind the figure; with none it is a plain card.
 * @param {string} id card element id
 * @param {?string} href destination, or null for a plain card
 */
function setStatLink(id, href) {
  const el = document.getElementById(id);
  if (!el) return;
  el.classList.toggle("bn-stat-link", !!href);
  el.classList.toggle("bn-stat", !href);
  if (href) el.setAttribute("href", href);
  else el.removeAttribute("href");
}

/**
 * Financial overview cards: total contributed (verified), pending, arrears
 * (arrears + live penalties), and the active-loans count.
 * @param {Object} ob obligations payload
 * @param {Array<Object>} payments payment rows
 * @param {Array<Object>} loans loan rows
 * @param {Object} paymentsSummary payments.list summary (member-scoped)
 */
function renderFinancialOverview(ob, payments, loans, paymentsSummary) {
  // Total VERIFIED contributions (seed + months + service fee) and total
  // arrears (arrears + accrued live penalties), read directly from the
  // server-computed summary — matches this card's scope exactly, so the old
  // client-side seed/months/serviceFee accumulation loops are redundant.
  const summary = (ob && ob.summary) || {};
  setText("totalContributed", formatCurrency(summary.contributed));
  // Contributed opens my statement, contributions only (user_analytics.html honours ?view=).
  setStatLink("totalContributedStat", toMinor(summary.contributed) > 0
    ? "user_analytics.html?view=contributions#statement" : null);

  // Populate "i" popover with the type breakdown so the member can see HOW
  // their contributions split across seed money, monthly dues and service fees.
  // The server returns the split as its own `contributionBreakdown` object —
  // NOT as summary.seedMoneyContributed/monthlyContributed/serviceFeeContributed,
  // which are names it has never sent. Reading those undefined keys is what left
  // this popover empty, and an empty popover makes the "i" button a silent no-op.
  const contributedPopover = document.getElementById("totalContributedPopover");
  if (contributedPopover) {
    const breakdown = (ob && ob.contributionBreakdown) || {};
    const parts = [
      ["Seed money", breakdown.seedMoney],
      ["Monthly contributions", breakdown.monthly],
      ["Service fees", breakdown.serviceFee],
    ].filter(([, amount]) => amount !== undefined && toMinor(amount) > 0);

    // Only replace the card's shipped explanation once there is a real breakdown
    // to show in its place — never blank it and leave nothing behind.
    if (parts.length) {
      contributedPopover.replaceChildren();

      const title = document.createElement("p");
      title.className = "hero-stat-popover-title";
      title.textContent = "How your contributions break down";
      contributedPopover.appendChild(title);

      for (const [label, amount] of parts) {
        const row = document.createElement("div");
        row.className = "hero-stat-popover-row";
        const l = document.createElement("span");
        l.textContent = label;
        const v = document.createElement("span");
        v.textContent = formatCurrency(amount);
        row.append(l, v);
        contributedPopover.appendChild(row);
      }

      // The derivation, closed: the parts above are the server's own split of
      // this same server total, so the member can see the headline figure add up.
      const totalRow = document.createElement("div");
      totalRow.className = "hero-stat-popover-row";
      const tl = document.createElement("span");
      tl.textContent = "Total contributed";
      const tv = document.createElement("span");
      tv.textContent = formatCurrency(summary.contributed);
      totalRow.append(tl, tv);
      contributedPopover.appendChild(totalRow);
    }
  }

  // Plain‑language breakdown under the tile: what "Contributed" actually means.
  const contributedDetails = document.getElementById("totalContributedStat");
  if (contributedDetails) {
    const detail = contributedDetails.querySelector(".hero-stat-details");
    if (detail) {
      const cMinor = toMinor(summary.contributed);
      detail.textContent = cMinor > 0
        ? `${formatCurrency(fromMinor(cMinor))} collected so far — all your approved payments`
        : "No approved payments yet — upload proof to get started";
    }
  }

  // Pending = un-adjudicated claims (approvalStatus 'pending'), read directly
  // from the payments.list server summary — matches the ledger's own scope.
  setText("pendingPayments", formatCurrency(paymentsSummary.pending));
  renderPendingPopover(payments);

  // Plain‑language breakdown under the tile: what "Pending" means.
  const pendingDetailEl = document.getElementById("pendingPaymentsStat");
  if (pendingDetailEl) {
    const detail = pendingDetailEl.querySelector(".hero-stat-details");
    if (detail) {
      const pMinor = toMinor(paymentsSummary.pending);
      detail.textContent = pMinor > 0
        ? `Waiting for admin to verify ${formatCurrency(fromMinor(pMinor))}`
        : "Nothing waiting — every payment is verified";
    }
  }

  // Overdue = the server's past-due figure only (summary.overdue: arrears whose
  // due date has passed; money not yet due is NOT in it). It used to show
  // totalOwed, so seed money due next month read "Overdue" in red.
  setText("totalArrears", formatCurrency(summary.overdue || "0.00"));
  setBreakdown(document.getElementById("totalArrears"), overdueBreakdownParts(ob, summary));
  // Red figure only when something is past due (CSS: #totalArrearsStat.is-owed).
  document.getElementById("totalArrearsStat")?.classList.toggle("is-owed", toMinor(summary.overdue) > 0);
  // Opens the What I owe list whenever it has rows (it lists not-yet-due items too).
  setStatLink("totalArrearsStat", toMinor(summary.totalOwed) > 0 ? "#whatIOweCard" : null);
  renderArrearsPopover(summary);

  const arrearsDetailEl = document.getElementById("totalArrearsStat");
  const arrearsDetail = arrearsDetailEl && arrearsDetailEl.querySelector(".hero-stat-details");
  if (arrearsDetail) arrearsDetail.textContent = overdueSubLine(summary);

  // Active-loans count (approved / disbursed).
  const active = loans.filter((l) => isActiveLoan(l.status)).length;
  const activeEl = document.getElementById("activeLoans");
  if (activeEl) {
    activeEl.replaceChildren();
    const count = document.createElement("span");
    count.textContent = String(active);
    activeEl.appendChild(count);
  }

}

/**
 * "Pending" hero-stat popover: the individual un-adjudicated payment rows
 * behind the pending total (already fetched, no new API call), capped so the
 * popover stays a quick glance rather than a full list.
 * @param {Array<Object>} payments payment rows
 */
function renderPendingPopover(payments) {
  const popover = document.getElementById("pendingPaymentsPopover");
  if (!popover) return;
  popover.replaceChildren();

  const pending = payments
    .filter((row) => String(row.approvalStatus) === "pending")
    .map((row) => ({
      type: PAYMENT_TYPE_LABELS[row.paymentType] || String(row.paymentType),
      amountStr: String(row.amountPaid),
      date: parseServerDate(row.submittedAt || row.createdAt),
    }))
    .sort((a, b) => (b.date || 0) - (a.date || 0));

  const title = document.createElement("p");
  title.className = "hero-stat-popover-title";
  title.textContent = pending.length
    ? `${pending.length} pending payment${pending.length === 1 ? "" : "s"}`
    : "No pending payments";
  popover.appendChild(title);

  const CAP = 5;
  pending.slice(0, CAP).forEach((p) => {
    const row = document.createElement("div");
    row.className = "hero-stat-popover-row";
    const label = document.createElement("span");
    label.textContent = p.date ? `${p.type} (${formatDateTime(p.date)})` : p.type;
    const amount = document.createElement("span");
    amount.textContent = formatCurrency(p.amountStr);
    row.appendChild(label);
    row.appendChild(amount);
    popover.appendChild(row);
  });

  if (pending.length > CAP) {
    const more = document.createElement("p");
    more.className = "hero-stat-popover-more";
    more.textContent = `+${pending.length - CAP} more`;
    popover.appendChild(more);
  }
}

/**
 * Waiting for approval: the payments I sent in for the month shown that no admin has approved
 * yet. The section is hidden when there are none, and the Awaiting approval card then stops
 * being a link. Rows have no detail view, so they are not clickable.
 * @param {Array<Object>} rows payment rows (pending, in the selected period)
 */
function renderPendingList(rows) {
  const card = document.getElementById("pendingPaymentsCard");
  const body = document.getElementById("pendingPaymentsBody");
  setStatLink("pendingPaymentsStat", rows.length ? "#pendingPaymentsCard" : null);
  if (!card || !body) return;
  body.replaceChildren();
  card.hidden = rows.length === 0;
  for (const p of rows) {
    const type = PAYMENT_TYPE_LABELS[p.paymentType] || String(p.paymentType);
    const item = document.createElement("div");
    item.className = "payment-item is-static";
    const info = document.createElement("div");
    info.className = "payment-info";
    const title = document.createElement("h4");
    title.textContent = p.month ? `${type} - ${p.month}` : type;
    const sub = document.createElement("p");
    const when = p.paidAt ? parseServerDate(p.paidAt) : null;
    sub.textContent = when ? `Sent ${formatDateTime(when)}. Not counted until an admin approves it.` : "Not counted until an admin approves it.";
    info.append(title, sub);
    const amt = document.createElement("div");
    amt.className = "payment-amount-value";
    amt.textContent = formatCurrency(p.amountPaid);
    item.append(info, amt);
    body.appendChild(item);
  }
}

/**
 * Re-scope the Contributed and Pending hero-stat tiles to the
 * #dashboardMonthFilter selection, re-aggregating the already-cached
 * window.__dashboardData.payments array client-side — no re-fetch, no
 * server call. Every other tile (Next Payment, Loans, Arrears, Group
 * Members) and the Payment Calendar are untouched.
 *
 * Uses the exact per-row amount extraction/toMinor call the base
 * renderFinancialOverview() pending sum uses (row.amountPaid via toMinor),
 * so this never introduces new float math or a new field name. Contributed
 * here is computed the same way, scoped to approved/completed rows, rather
 * than read from the obligations summary — that's what lets it be re-scoped
 * by month on the client without a server round-trip.
 */
function applyDashboardMonthFilter() {
  const select = document.getElementById("dashboardMonthFilter");
  const data = window.__dashboardData;
  if (!select || !data || !Array.isArray(data.payments)) return;

  const scope = select.value || "all";
  const currentYear = new Date().getFullYear();

  const inScope = (row) =>
    Number(row.year) === currentYear && (scope === "all" || String(row.month) === scope);

  let contributedMinor = 0;
  let pendingMinor = 0;
  for (const row of data.payments) {
    if (!inScope(row)) continue;
    const status = String(row.approvalStatus);
    if (status === "approved" || status === "completed") {
      contributedMinor += toMinor(row.amountPaid);
    } else if (status === "pending") {
      pendingMinor += toMinor(row.amountPaid);
    }
  }

  setText("totalContributed", formatCurrency(fromMinor(contributedMinor)));
  setText("pendingPayments", formatCurrency(fromMinor(pendingMinor)));
  renderPendingList(data.payments.filter((row) => inScope(row) && String(row.approvalStatus) === "pending"));

  const scopeLabel = scope === "all" ? String(currentYear) : scope.slice(0, 3);
  // Current month selected: "Paid this month"; any other period names itself.
  const isThisMonth = scope === LOAN_MONTHS[new Date().getMonth()];
  setText("totalContributedLabel", isThisMonth ? "Paid this month" : `Paid in ${scopeLabel}`);

  /* WHEN DID I LAST PAY — the question this dashboard could not answer.
     A member wants three things: what I owe, when it is due, and when I last
     paid. The first two were here; the third was nowhere on the page, so the
     Contributed tile stated a total with no sense of whether it was recent or
     months stale. Uses the same rows already in scope; the date is the
     server's own paidAt, formatted, never computed. */
  /* DELIBERATELY NOT SCOPED BY THE FILTER.
     "When did I last pay" is a fact about today, not about February. Scoping it
     produced "Last paid May 1" under a February filter — truthful (February's
     contribution WAS settled late, in May) but it reads as a February payment
     happening in May, which is worse than useless.
     A future-dated row is also excluded: a payment that has not happened yet
     cannot be the last one made. */
  const now = Date.now();
  const paidRows = data.payments
    .filter((r) => ["approved", "completed"].includes(String(r.approvalStatus)) && r.paidAt)
    .map((r) => ({ row: r, when: parseServerDate(r.paidAt) }))
    .filter((x) => x.when && x.when.getTime() <= now)
    .sort((a, b) => b.when - a.when);

  const contribDetail = document.querySelector("#totalContributedStat .hero-stat-details");
  if (contribDetail) {
    if (paidRows.length) {
      const top = paidRows[0];
      const days = Math.floor((now - top.when.getTime()) / 86400000);
      const ago = days === 0 ? "today" : days === 1 ? "yesterday" : `${days} days ago`;
      contribDetail.textContent =
        `Last paid ${formatDateTime(top.when)} (${ago}) · ${formatCurrency(top.row.amountPaid)}`;
    } else {
      contribDetail.textContent = "No payments recorded yet";
    }
  }

  /* THE FILTER SCOPES ONE THING; SAY SO.
     Contributed and Awaiting Approval are period figures and re-scope above.
     Arrears, Next Payment, Loans and Borrowing Power are positions as of today
     — narrowing them by month would invent a figure that never existed. The
     filter used to move two tiles silently while the rest sat unchanged and
     unexplained, which reads as the filter being broken. */
  applyScopeNoteToBalances(scope);
  /* "Pending" READ AS "what I still owe". It does not mean that: it is money
     the member has SUBMITTED that an admin has not yet approved. QA Admin paid
     100 of a 10,000 contribution — the 100 was approved, so Pending was 0 while
     9,900 was still owed, and the card looked broken. The 9,900 is ARREARS and
     is shown on its own card. Naming the state plainly is the fix. */
}

/**
 * "Arrears" hero-stat popover: splits the combined total into its two
 * server-computed components (true arrears vs. accrued live penalties) —
 * a breakdown the arrears modal's row table doesn't otherwise surface.
 * @param {Object} summary ob.summary
 */
/**
 * The line under the Overdue card. Every figure is a server string from
 * payments.obligations summary; toMinor() only picks the branch.
 *   nothing owed                -> "All paid up, nothing owed"
 *   nothing overdue, owed later -> "Nothing overdue · MWK X owed in total"
 *   overdue, more owed in total -> "of MWK X owed in total"
 * Late penalties (not inside the overdue figure) are named when any are owed.
 * @param {Object} summary payments.obligations summary
 * @return {string}
 */
function overdueSubLine(summary) {
  const s = summary || {};
  const overdue = toMinor(s.overdue);
  const owed = toMinor(s.totalOwed);
  const pen = toMinor(s.penaltyAccrued) > 0
    ? ` · incl. ${formatCurrency(s.penaltyAccrued)} late penalties`
    : "";
  if (owed <= 0) return "All paid up, nothing owed";
  if (overdue <= 0) return `Nothing overdue · ${formatCurrency(s.totalOwed)} owed in total${pen}`;
  if (owed > overdue) return `of ${formatCurrency(s.totalOwed)} owed in total${pen}`;
  return "All of it is past its due date";
}

/**
 * STORY_PLAN S1: the parts of the Overdue figure. Overdue (summary.overdue) is the server's sum of the arrears of
 * every obligation it flags overdue (seed money, cycle months, service fee); each part is that row's own server
 * string. Late penalties are NOT in the figure: shown as a separate last line so nobody adds them in.
 * @param {Object} ob payments.obligations response
 * @param {Object} summary ob.summary
 * @return {Array<{label: string, value: string}>}
 */
function overdueBreakdownParts(ob, summary) {
  const parts = [];
  if (!ob) return parts;
  if (ob.seedMoney && ob.seedMoney.configured && ob.seedMoney.overdue === true && toMinor(ob.seedMoney.arrears) > 0) {
    parts.push({ label: "Seed money", value: formatCurrency(ob.seedMoney.arrears) });
  }
  for (const m of owedMonths(ob)) {
    if (m.overdue === true && toMinor(m.arrears) > 0) {
      parts.push({ label: `Monthly contribution, ${m.month}`, value: formatCurrency(m.arrears) });
    }
  }
  if (ob.serviceFee && ob.serviceFee.configured && ob.serviceFee.overdue === true && toMinor(ob.serviceFee.arrears) > 0) {
    parts.push({ label: "Service fee", value: formatCurrency(ob.serviceFee.arrears) });
  }
  if (parts.length && summary && toMinor(summary.penaltyAccrued) > 0) {
    parts.push({ label: "Late penalties (on top, not in this figure)", value: formatCurrency(summary.penaltyAccrued) });
  }
  return parts;
}

function renderArrearsPopover(summary) {
  const popover = document.getElementById("totalArrearsPopover");
  if (!popover) return;
  popover.replaceChildren();

  const rows = [
    ["Arrears", summary.arrears],
    ["Penalties", summary.penaltyAccrued],
  ];
  for (const [label, amountStr] of rows) {
    const row = document.createElement("div");
    row.className = "hero-stat-popover-row";
    const l = document.createElement("span");
    l.textContent = label;
    const v = document.createElement("span");
    v.textContent = formatCurrency(amountStr);
    row.appendChild(l);
    row.appendChild(v);
    popover.appendChild(row);
  }
}

/**
 * J13 — "What I Owe": a complete, per-obligation breakdown of everything the
 * member still owes, with a Pay button on every row. Seed money is always
 * listed FIRST (it is the entry obligation that capitalises the group), then
 * monthly contributions, then service fee. Every figure is a server string
 * rendered as-is — nothing is summed client-side.
 *
 * @param {Object} ob payments.obligations response
 * @param {Object} summary ob.summary
 */
function renderWhatIOwe(ob, summary) {
  const card = document.getElementById("whatIOweCard");
  const body = document.getElementById("whatIOweBody");
  const totalEl = document.getElementById("whatIOweTotal");
  if (!card || !body) return;

  const rows = [];

  // Seed money first — the entry obligation.
  if (ob.seedMoney && ob.seedMoney.configured && toMinor(ob.seedMoney.arrears) > 0) {
    rows.push({
      type: "seed_money",
      label: "Seed money (entry obligation)",
      month: null,
      amountStr: String(ob.seedMoney.arrears),
      dueDate: ob.seedMoney.dueDate,
      overdue: ob.seedMoney.overdue,
      penalty: ob.seedMoney.penalty || null,
    });
  }

  // Monthly contributions, in calendar order. Owed months only: a month the
  // cycle never raised (or has not begun) owes nothing, whatever its arrears.
  for (const m of owedMonths(ob)) {
    if (toMinor(m.arrears) <= 0) continue;
    rows.push({
      type: "monthly_contribution",
      label: `Monthly Contribution — ${m.month}`,
      month: m.month,
      amountStr: String(m.arrears),
      dueDate: m.dueDate,
      overdue: m.overdue,
      penalty: m.penalty || null,
    });
  }

  // Service fee.
  if (ob.serviceFee && ob.serviceFee.configured && toMinor(ob.serviceFee.arrears) > 0) {
    rows.push({
      type: "service_fee",
      label: "Service Fee",
      month: null,
      amountStr: String(ob.serviceFee.arrears),
      dueDate: ob.serviceFee.dueDate,
      overdue: ob.serviceFee.overdue,
      penalty: ob.serviceFee.penalty || null,
    });
  }

  // Cycle months not begun yet but falling due within 60 days (pay ahead). They
  // were only in the old "Upcoming payments" section; listed here so nothing
  // payable disappeared with it. Not in the server's totalOwed (not owed yet).
  const today = startOfToday();
  for (const m of cycleMonths(ob)) {
    if (m.counts === true || toMinor(m.arrears) <= 0) continue;
    const daysAway = calendarDaysUntil(m.dueDate);
    if (daysAway === null || daysAway < 0 || daysAway > 60) continue;
    rows.push({
      type: "monthly_contribution",
      label: `Monthly Contribution — ${m.month}`,
      month: m.month,
      amountStr: String(m.arrears),
      dueDate: m.dueDate,
      overdue: false,
      payAhead: true,
      penalty: null,
    });
  }

  body.replaceChildren();

  // Summary total: the server's own totalOwed (arrears + penalties). Pay-ahead
  // rows are not in it, so the chip says "owed now" rather than posing as the
  // sum of every row.
  if (totalEl) {
    totalEl.textContent = `${formatCurrency(summary.totalOwed || "0.00")} owed now`;
    totalEl.hidden = !rows.length || toMinor(summary.totalOwed) <= 0;
  }
  const breakdownBtn = document.getElementById("owedBreakdownBtn");
  if (breakdownBtn) breakdownBtn.hidden = !rows.length;

  if (!rows.length) {
    // The page's main list keeps an empty state with one action.
    const empty = document.createElement("div");
    empty.className = "bn-empty";
    const text = document.createElement("p");
    text.className = "bn-empty-text";
    text.textContent = "You owe nothing right now. Everything due so far is paid.";
    const link = document.createElement("a");
    link.className = "btn btn-secondary";
    link.href = "user_analytics.html?view=contributions#statement";
    link.textContent = "See your payments";
    empty.append(text, link);
    body.appendChild(empty);
    return;
  }

  for (const row of rows) {
    const item = document.createElement("div");
    item.className = "payment-item is-clickable";
    const openPay = () =>
      openPaymentModal({
        paymentType: row.type,
        month: row.month || undefined,
        amount: cleanAmount(row.amountStr),
      });
    // The whole row opens the payment form (mouse); the Pay button is the keyboard route.
    item.addEventListener("click", (e) => {
      if (e.target.closest("button")) return;
      openPay();
    });

    const info = document.createElement("div");
    info.className = "payment-info";

    const title = document.createElement("h4");
    const titleText = document.createElement("span");
    titleText.textContent = row.label;
    title.appendChild(titleText);

    const due = parseServerDate(row.dueDate);
    // Overdue chip: the server's own late flag (the same rule as the Overdue
    // card's figure); a row without the flag falls back to its due date.
    const isLate = typeof row.overdue === "boolean" ? row.overdue : !!(due && due < today);
    if (isLate) {
      const chip = document.createElement("span");
      chip.className = "bn-chip bn-chip-danger";
      chip.textContent = "Overdue";
      title.appendChild(chip);
    }
    info.appendChild(title);

    const dueText = document.createElement("p");
    if (!due) {
      dueText.textContent = "Due now";
    } else {
      const days = calendarDaysUntil(row.dueDate);
      const when = days === null ? "" : isLate ? (days < 0 ? daysText({ overdue: true, days }) : "Overdue")
        : days < 0 ? "Due now" : daysText({ overdue: false, days });
      dueText.textContent = `Due ${formatDate(due)}${when ? ` · ${when}` : ""}${row.payAhead ? " (pay ahead)" : ""}`;
    }
    info.appendChild(dueText);

    if (row.penalty && toMinor(row.penalty.amountOutstanding) > 0) {
      const pen = document.createElement("p");
      pen.style.color = "var(--bn-danger)";
      pen.textContent = `+ ${formatCurrency(row.penalty.amountOutstanding)} late penalty`;
      info.appendChild(pen);
    }

    const amountWrap = document.createElement("div");
    amountWrap.className = "payment-amount";

    const amount = document.createElement("div");
    amount.className = "payment-amount-value";
    amount.textContent = formatCurrency(row.amountStr);
    // STORY_PLAN S1: the amount and the late penalty on top of it (both server strings).
    setBreakdown(amount, [
      { label: row.label, value: formatCurrency(row.amountStr) },
      row.penalty && toMinor(row.penalty.amountOutstanding) > 0
        ? { label: "Late penalty", value: formatCurrency(row.penalty.amountOutstanding) } : null,
    ]);
    amountWrap.appendChild(amount);

    const payBtn = document.createElement("button");
    payBtn.type = "button";
    payBtn.className = "btn btn-primary btn-sm";
    payBtn.textContent = "Pay";
    payBtn.addEventListener("click", openPay);
    amountWrap.appendChild(payBtn);

    item.appendChild(info);
    item.appendChild(amountWrap);
    body.appendChild(item);
  }
}

/**
 * "Group Members" hero stat. members.list returns the group roster (any member
 * may read it); count those still in the group (active or suspended — an
 * 'inactive'/removed member has left and no longer occupies a slot). Updates
 * only the count span, preserving the "Members" badge beside it.
 */
/**
 * GROUP LENDING — the whole group's borrowing position, shown to every member.
 *
 * Deliberately not private: the money being lent is the members' own, every
 * member carries the risk of a default, and rules like guarantor liability and
 * forced loans only work if members can see who owes what. The server
 * (loans.transparency) is what actually decides who may read this; this renders
 * what it returns.
 *
 * Every figure is a server string passed straight to formatCurrency — nothing
 * is summed, netted or re-derived here.
 * @param {Object|null} data loans.transparency response
 * @param {Object|null} groupMoney payments.groupMoney response (SIMPLIFY_PLAN C12): the
 *     money-in-the-group figure, from the same server helper as the admin Cash left
 */
function renderGroupLending(data, groupMoney) {
  renderGroupLendingCard(data, groupMoney);
  syncGroupStory();
}

/**
 * STORY_PLAN S2: "The group" section (money in the group + the pool side by side) shows only while one of the two
 * has something to show. Hiding and showing only, no figure.
 */
function syncGroupStory() {
  const section = document.getElementById("storyGroup");
  if (!section) return;
  const money = document.getElementById("groupMoneyCard");
  const pool = document.getElementById("poolCard");
  section.hidden = !((money && !money.hidden) || (pool && !pool.hidden));
}

function renderGroupLendingCard(data, groupMoney) {
  const card = document.getElementById("groupLendingCard");
  const body = document.getElementById("groupLendingBody");
  // STORY_PLAN S2: the "Money in the group" tile lives in "The group" now, not in the closed Loans card.
  const moneyCard = document.getElementById("groupMoneyCard");
  const moneyBody = document.getElementById("groupMoneyBody");
  if (moneyBody) moneyBody.replaceChildren();
  if (moneyCard) moneyCard.hidden = true;
  document.querySelector('[data-tile="ask"]')?.remove(); // re-added by renderAskTile for this load
  // The ask tile (renderAskTile) only ever lands in THIS load's grid.
  groupLendingGrid = null;
  if (!card || !body) return;

  const summary = (data && data.summary) || null;
  const members = (data && Array.isArray(data.members)) ? data.members : [];
  // Keep this member's own row for the Loans card (see renderActiveLoans).
  const uid = currentUser && currentUser.uid;
  myLendingRow = uid ? members.find((m) => String(m.uid) === String(uid)) || null : null;
  if (!summary) {
    // Endpoint unavailable — leave the card hidden rather than showing an
    // empty shell that implies the group has no lending.
    card.hidden = true;
    return;
  }
  card.hidden = false;

  const monthBadge = document.getElementById("groupLendingMonth");
  if (monthBadge) monthBadge.textContent = summary.month || "";

  body.replaceChildren();

  // --- The pot, and what has been committed this month. -------------------
  // The pot is payments.groupMoney (C12), the same server figure as the admin
  // "Cash left": one figure for every member and admin. It replaces the old
  // loans.transparency "Available to lend" here, which left out paid late fees
  // and payouts and so disagreed with Cash left. No figure when it fails to load.
  const tiles = [];
  let moneyTile = null;
  if (groupMoney && groupMoney.moneyInGroupNow != null) {
    moneyTile = {
      label: "Money in the group",
      value: formatCurrency(groupMoney.moneyInGroupNow),
      note: groupMoney.asOf
        ? `As of ${formatDateTime(groupMoney.asOf)} · Lent out now: ${formatCurrency(groupMoney.lentOutNow)}`
        : `Lent out now: ${formatCurrency(groupMoney.lentOutNow)}`,
      help: "Cash the group holds now: everything paid in, minus loans given out, payouts and group costs. "
        + "Lent out = loan money members still have to pay back.",
    };
  }
  tiles.push(
    {
      label: `Approved in ${summary.month || "this month"}`,
      value: formatCurrency(summary.approvedThisMonth),
      note: summary.approvedThisMonthCount === 1
        ? "1 loan approved"
        : `${summary.approvedThisMonthCount || 0} loans approved`,
    },
    {
      label: "Still owed to the group",
      value: formatCurrency(summary.totalOutstanding),
      note: `As of today · across ${summary.memberCount || 0} member${summary.memberCount === 1 ? "" : "s"}`,
    },
  );

  const grid = document.createElement("div");
  grid.className = "card-grid";
  grid.style.cssText = "display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:var(--bn-space-3); margin-bottom:var(--bn-space-4);";
  for (const t of tiles) grid.appendChild(buildLendingTile(t));
  body.appendChild(grid);
  if (moneyTile && moneyBody && moneyCard) {
    moneyBody.appendChild(buildLendingTile(moneyTile));
    moneyCard.hidden = false;
  }
  groupLendingGrid = grid;

  renderLoanBookings(body, data);

  // --- Who has borrowed what. ---------------------------------------------
  const heading = document.createElement("div");
  heading.style.cssText = "font-size:var(--bn-text-base); font-weight:700; color:var(--bn-dark); margin-bottom:var(--bn-space-2);";
  heading.textContent = "Members' loans";
  body.appendChild(heading);

  if (members.length === 0) {
    const empty = document.createElement("p");
    empty.style.cssText = "color:var(--bn-gray); font-size:var(--bn-text-sm);";
    empty.textContent = "No members to show.";
    body.appendChild(empty);
    return;
  }

  const wrap = document.createElement("div");
  wrap.className = "table-container";
  const table = document.createElement("table");
  table.className = "table table-responsive";

  const thead = document.createElement("thead");
  const hr = document.createElement("tr");
  for (const h of ["Member", "Borrowed", "Still owed", "Last loan on", "Next due", "Status"]) {
    const th = document.createElement("th");
    if (h === "Borrowed" || h === "Still owed") th.className = "cell-right";
    th.textContent = h;
    hr.appendChild(th);
  }
  thead.appendChild(hr);
  table.appendChild(thead);

  const tbody = document.createElement("tbody");
  const myUid = currentUser && currentUser.uid;
  for (const m of members) {
    const tr = document.createElement("tr");

    const nameTd = document.createElement("td");
    nameTd.dataset.label = "Member";
    nameTd.textContent = m.fullName || "Unknown";
    // Mark the reader's own row so they can find themselves at a glance.
    if (myUid && String(m.uid) === String(myUid)) {
      const you = document.createElement("span");
      you.className = "badge badge-info";
      you.style.cssText = "margin-left:6px; font-size:0.65rem;";
      you.textContent = "you";
      nameTd.appendChild(you);
    }
    // STORY_PLAN S1: server flags from figures every member already sees here (borrowed, next due). Never
    // anyone's interest or contribution arrears.
    for (const s of stampsFor({ topBorrower: m.topBorrower === true, late: m.isLate === true },
      { topBorrower: "One of the 3 members who borrowed the most (the Borrowed column)." })) {
      s.style.marginLeft = "6px";
      nameTd.appendChild(s);
    }
    tr.appendChild(nameTd);

    const borrowedTd = document.createElement("td");
    borrowedTd.className = "cell-right";
    borrowedTd.dataset.label = "Borrowed";
    borrowedTd.textContent = formatCurrency(m.totalBorrowed);
    tr.appendChild(borrowedTd);

    const owedTd = document.createElement("td");
    owedTd.className = "cell-right";
    owedTd.dataset.label = "Still owed";
    // All-in owed today (server `totalOwed`), the same figure the server ranks by.
    const owedStr = m.totalOwed != null ? m.totalOwed : m.outstanding;
    owedTd.textContent = formatCurrency(owedStr);
    // All-in figure unknown (set-up fault): the stored balance is shown; say why.
    if (m.totalOwed == null && m.totalOwedError) owedTd.title = m.totalOwedError;
    tr.appendChild(owedTd);

    // DATES_PLAN D1: server dates (Y-m-d), shown as-is; "—" when there is none.
    for (const [label, day] of [["Last loan on", m.lastLoanOn], ["Next due", m.nextDueOn]]) {
      const td = document.createElement("td");
      td.dataset.label = label;
      if (day) td.dataset.sort = isoSortKey(day);
      td.textContent = day ? formatDateTime(day) : "—";
      tr.appendChild(td);
    }

    const statusTd = document.createElement("td");
    statusTd.dataset.label = "Status";
    const badge = document.createElement("span");
    // Driven by the all-in amount owed, not by a stored flag.
    if (toMinor(owedStr) > 0) {
      badge.className = "badge badge-warning";
      badge.textContent = m.activeLoans === 1 ? "1 active loan" : `${m.activeLoans} active loans`;
    } else if (toMinor(m.totalBorrowed) > 0) {
      badge.className = "badge badge-success";
      badge.textContent = "Repaid in full";
    } else {
      badge.className = "badge";
      badge.textContent = "No loans yet";
    }
    statusTd.appendChild(badge);
    tr.appendChild(statusTd);

    tbody.appendChild(tr);
  }
  table.appendChild(tbody);
  wrap.appendChild(table);
  body.appendChild(wrap);
  // Spreadsheet view of the members' loans (rebuilt on every render, so enhanced after each one). No pager of its
  // own here, so the grid pages it.
  enhanceTable(table, { label: "Members' loans", key: "members-loans", pageSize: 10 });
}

/** This load's Group lending tile grid, for the ask tile that arrives with loans.eligibility. */
let groupLendingGrid = null;

/**
 * One Group lending figure tile (.bn-stat), with its "?" when it has help text.
 * @param {{label: string, value: string, note: string, help: (string|undefined)}} t
 * @return {HTMLElement}
 */
function buildLendingTile(t) {
  const tile = document.createElement("div");
  tile.className = "bn-stat";
  const label = document.createElement("div");
  label.className = "bn-stat-label";
  label.textContent = t.label;
  const value = document.createElement("div");
  value.className = "bn-stat-value";
  value.textContent = t.value;
  const note = document.createElement("div");
  note.className = "bn-stat-sub";
  note.textContent = t.note;
  tile.append(label, value, note);
  if (t.help) {
    label.setAttribute("data-info-label", "");
    attachCardInfo(tile, { label: `About ${t.label}`, content: infoContent({ title: t.label, description: t.help }) });
  }
  return tile;
}

/**
 * DATES_PLAN D1: "You can ask for up to" in Group lending, from loans.eligibility canAskUpTo (the server already
 * took the smaller of the group's limit per loan and what the group can lend now). Left out when the server
 * could not work it out. Display only; the admins decide on approval.
 * @param {Object} data loans.eligibility response
 */
function renderAskTile(data) {
  const grid = groupLendingGrid;
  if (!grid || !grid.isConnected) return;
  const old = document.querySelector('[data-tile="ask"]');
  if (old) old.remove();
  if (!data || data.canAskUpTo == null) return;

  const reasons = Array.isArray(data.reasons) ? data.reasons : [];
  let note;
  if (data.eligible === false) {
    note = reasons.length ? reasons[0] : "You cannot ask for a loan right now";
  } else if (data.maxLoanAmount != null) {
    // LIMITS_PLAN S3: an admin may have set this member's own limit.
    note = data.maxLoanAmountSource === "member"
      ? `Your limit per loan: ${formatCurrency(data.maxLoanAmount)}`
      : `Group limit per loan: ${formatCurrency(data.maxLoanAmount)}`;
  } else {
    note = "No limit per loan set";
  }
  const tile = buildLendingTile({
    label: "You can ask for up to",
    value: formatCurrency(data.canAskUpTo),
    note,
    help: `The most you can ask for right now: the smaller of ${data.maxLoanAmountSource === "member" ? "your limit" : "the group's limit"} per loan and the money the `
      + "group can lend today. The admins decide the amount when they approve the loan.",
  });
  tile.dataset.tile = "ask";
  // STORY_PLAN S2: it sits with the rest of "My money" (after Paid this month and My loans).
  const mine = document.getElementById("statGrid");
  (mine || grid).appendChild(tile);
}

/**
 * LOAN BOOKINGS — loans members have booked and the admins have not yet approved, visible to every member (owner
 * 2026-12-09). Server-filtered (loans.transparency `bookings`): name, amount, month, term and when booked; never the
 * purpose. Figures are server strings passed straight to formatCurrency. A chip in the card head shows the count so
 * the bookings are seen even while the card is closed.
 * @param {HTMLElement} body
 * @param {Object} data loans.transparency response
 */
function renderLoanBookings(body, data) {
  const bookings = Array.isArray(data && data.bookings) ? data.bookings : [];
  const summary = (data && data.summary) || {};
  const chip = document.getElementById("groupLendingBookings");
  if (chip) {
    chip.hidden = bookings.length === 0;
    chip.textContent = bookings.length === 1 ? "1 loan booking" : `${bookings.length} loan bookings`;
  }

  const heading = document.createElement("div");
  heading.style.cssText = "font-size:var(--bn-text-base); font-weight:700; color:var(--bn-dark); margin-bottom:var(--bn-space-2);";
  heading.textContent = bookings.length
    ? `Loan bookings (${formatCurrency(summary.bookedTotal)} booked)`
    : "Loan bookings";
  body.appendChild(heading);

  if (bookings.length === 0) {
    const empty = document.createElement("p");
    empty.style.cssText = "color:var(--bn-gray); font-size:var(--bn-text-sm); margin-bottom:var(--bn-space-4);";
    empty.textContent = "No loan bookings waiting.";
    body.appendChild(empty);
    return;
  }

  const wrap = document.createElement("div");
  wrap.className = "table-container";
  wrap.style.marginBottom = "var(--bn-space-4)";
  const table = document.createElement("table");
  table.className = "table table-responsive";
  const thead = document.createElement("thead");
  const hr = document.createElement("tr");
  for (const h of ["Member", "Amount", "Month needed", "Term", "Booked on"]) {
    const th = document.createElement("th");
    if (h === "Amount") th.className = "cell-right";
    th.textContent = h;
    hr.appendChild(th);
  }
  thead.appendChild(hr);
  table.appendChild(thead);

  const tbody = document.createElement("tbody");
  const myUid = currentUser && currentUser.uid;
  for (const b of bookings) {
    const tr = document.createElement("tr");
    const cell = (label, text, cls) => {
      const td = document.createElement("td");
      td.dataset.label = label;
      if (cls) td.className = cls;
      td.textContent = text;
      tr.appendChild(td);
      return td;
    };
    const nameTd = cell("Member", b.fullName || "Unknown");
    if (myUid && String(b.uid) === String(myUid)) {
      const you = document.createElement("span");
      you.className = "badge badge-info";
      you.style.cssText = "margin-left:6px; font-size:0.65rem;";
      you.textContent = "you";
      nameTd.appendChild(you);
    }
    cell("Amount", formatCurrency(b.amount), "cell-right");
    const monthTd = cell("Month needed", b.targetMonthLabel || "Not given");
    if (b.targetMonth) monthTd.dataset.sort = `${b.targetMonth}-01`; // sorts as a date
    if (b.late) {
      const late = document.createElement("span");
      late.className = "badge badge-warning";
      late.style.cssText = "margin-left:6px; font-size:0.65rem;";
      late.textContent = "after deadline";
      late.title = b.deadline ? `Booking deadline was ${formatDateTime(b.deadline)}` : "";
      monthTd.appendChild(late);
    }
    const n = Number(b.repaymentPeriod) || 0;
    cell("Term", n === 1 ? "1 month" : `${n} months`);
    const bookedTd = cell("Booked on", formatDateTime(b.requestedAt));
    bookedTd.dataset.sort = isoSortKey(b.requestedAt);
    tbody.appendChild(tr);
  }
  table.appendChild(tbody);
  wrap.appendChild(table);
  body.appendChild(wrap);
  enhanceTable(table, { label: "Loan bookings", key: "loan-bookings", pageSize: 10 });
}

function renderGroupMembers(members) {
  const el = document.getElementById("totalMembers");
  if (!el) return;
  const countSpan = el.querySelector("span");
  if (!countSpan) return;
  const count = Array.isArray(members)
    ? members.filter((m) => String(m.status) !== "inactive").length
    : 0;
  countSpan.textContent = String(count);
}

/* The signed-in member's own row from loans.transparency — server-computed
   per-member lending totals, used so the Loans card's figures describe the
   same person as its count. Null until the call returns. */
let myLendingRow = null;

/**
 * Upcoming payments list — obligations due within ~60 days, or overdue.
 * @param {Object} ob
 */
function renderUpcomingPayments(ob) {
  const container = document.getElementById("upcomingPayments");
  if (!container) return;

  const items = upcomingObligationItems(ob, 60);
  container.replaceChildren();

  if (!items.length) {
    container.appendChild(buildEmptyState("\u{1F4C5}", "No upcoming payments"));
    return;
  }

  container.appendChild(buildUpcomingTable(items.slice(0, 10)));
}

/**
 * Build a responsive obligations table (real table on desktop, cards on mobile
 * via .table-responsive + data-label). Shared by the dashboard section and the
 * "Upcoming Payments" modal.
 * @param {Array<Object>} items
 * @return {HTMLElement} the .table-container wrapper
 */
function buildUpcomingTable(items) {
  const wrap = document.createElement("div");
  wrap.className = "table-container";

  const table = document.createElement("table");
  table.className = "table table-responsive";

  const thead = document.createElement("thead");
  const htr = document.createElement("tr");
  // createUpcomingTableRow() right-aligns the Amount cell (cell-right); this
  // header did not, so the figures below it never lined up under the label.
  for (const h of ["Payment", "Due Date", "Amount", "Status", "Action"]) {
    const th = document.createElement("th");
    if (h === "Amount") th.className = "cell-right";
    th.textContent = h;
    htr.appendChild(th);
  }
  thead.appendChild(htr);
  table.appendChild(thead);

  const tbody = document.createElement("tbody");
  for (const item of items) {
    tbody.appendChild(createUpcomingTableRow(item));
  }
  table.appendChild(tbody);

  wrap.appendChild(table);
  // The caller puts the wrapper in the page right after this returns; the grid needs the table in the page.
  queueMicrotask(() => { if (table.isConnected) enhanceTable(table, { label: "Upcoming payments", key: "upcoming", pageSize: 10 }); });
  return wrap;
}

/**
 * Build the list of upcoming obligation items within a day window.
 * @param {Object} ob
 * @param {number} windowDays
 * @return {Array<Object>}
 */
function upcomingObligationItems(ob, windowDays) {
  const today = startOfToday();
  const items = [];

  const consider = (label, month, obl) => {
    if (!obl) return;
    if (toMinor(obl.arrears) <= 0) return;
    const due = parseServerDate(obl.dueDate);
    if (!due) return;
    const days = Math.ceil((due - today) / 86400000);
    if (days > windowDays) return;
    items.push({
      type: label,
      month,
      amountStr: pickOwedString(obl),
      due,
      days,
      overdue: days < 0,
    });
  };

  if (ob.seedMoney && ob.seedMoney.configured) {
    consider("Seed Money", "Seed Money", ob.seedMoney);
  }
  for (const m of cycleMonths(ob)) consider("Monthly Contribution", m.month, m);
  if (ob.serviceFee) consider("Service Fee", "Service Fee", ob.serviceFee);

  items.sort((a, b) => a.due - b.due);
  return items;
}

/**
 * The obligations that are genuinely LATE, selected by the server's own rule.
 *
 * Deliberately NOT `upcomingObligationItems(...).filter(due < today)`. That
 * compares due dates in the browser and so counts a month the group's cycle
 * never raised — the server marks those `counts: false`, owes nothing on them
 * and refuses to collect a penalty against them, so listing one as arrears
 * quotes the member a debt the app would then decline to take. Seed money and
 * the service fee have no future-dated grace in the server's summary either:
 * outstanding means overdue. Matching that rule here is what lets the modal
 * footer be a server total instead of a client re-summation.
 *
 * @param {Object} ob payments.obligations response
 * @return {Array<Object>} rows with {type, month, amountStr, due}
 */
function overdueObligationItems(ob) {
  const items = [];

  const consider = (label, month, obl) => {
    if (!obl) return;
    if (toMinor(obl.arrears) <= 0) return;
    // Seed money / service fee: not late before their due date (server flag).
    if (obl.overdue === false) return;
    items.push({
      type: label,
      month,
      amountStr: String(obl.arrears),
      due: parseServerDate(obl.dueDate),
      // The server already computes the penalty and every term behind it
      // (J2 Slice 3). Carried through verbatim so the modal can SHOW the
      // derivation instead of just asserting a number.
      penalty: obl.penalty || null,
    });
  };

  if (ob.seedMoney && ob.seedMoney.configured) {
    consider("Seed Money", "Seed Money", ob.seedMoney);
  }
  for (const m of monthsOf(ob)) {
    if (m.counts === true && m.overdue === true) {
      consider("Monthly Contribution", m.month, m);
    }
  }
  if (ob.serviceFee) consider("Service Fee", "Service Fee", ob.serviceFee);

  items.sort((a, b) => (a.due || 0) - (b.due || 0));
  return items;
}

/**
 * Plain-English derivation of one penalty, built ONLY from the terms the
 * server returned with it (J2 Slice 3).
 *
 * "Transparency over mystery": a member who is charged a penalty is entitled
 * to see the sum behind it, not just the result. Nothing is calculated here —
 * every number in the sentence is a value the penalty engine already
 * reported, so this text can never disagree with the amount beside it.
 *
 * @param {Object} p A payments.obligations `penalty` object.
 * @return {string} "" when there is nothing to explain.
 */
function penaltyDerivationText(p) {
  if (!p) return "";
  const periods = Number(p.periodsCharged || 0);
  if (periods <= 0) return "";
  /* penaltyPeriod is the cadence the engine actually charged on and is set in
     both fixed and percentage mode. ratePeriod is the percentage rate's own
     period and is null in fixed mode — reading it alone would caption a
     fixed/month penalty as "N days late". */
  const unit = (p.penaltyPeriod || p.ratePeriod) === "month" ? "month" : "day";
  const plural = periods === 1 ? unit : `${unit}s`;
  let basis;
  if (p.penaltyType === "percentage") {
    basis = `${p.rate}% per ${unit} × ${periods} ${plural} late`;
  } else {
    basis = `${periods} ${plural} late × ${formatCurrency(p.dailyAmount)} per ${unit}`;
  }
  // Only mention settlement when some of the accrual has actually been
  // paid or waived, so the common case stays a single clean sentence.
  if (toMinor(p.amountSettled) > 0) {
    return `${basis}, less ${formatCurrency(p.amountSettled)} already settled`;
  }
  return basis;
}

/**
 * One upcoming-payment list row, built entirely from nodes.
 * @param {Object} item
 * @return {HTMLElement}
 */
function createUpcomingTableRow(item) {
  const tr = document.createElement("tr");

  const nameTd = document.createElement("td");
  nameTd.setAttribute("data-label", "Payment");
  nameTd.textContent = `${item.type} - ${item.month}`;
  tr.appendChild(nameTd);

  const dueTd = document.createElement("td");
  dueTd.setAttribute("data-label", "Due Date");
  dueTd.textContent = `${formatDate(item.due)} • ${daysText(item)}`;
  tr.appendChild(dueTd);

  const amtTd = document.createElement("td");
  amtTd.setAttribute("data-label", "Amount");
  amtTd.className = "cell-right";
  amtTd.textContent = formatCurrency(item.amountStr);
  tr.appendChild(amtTd);

  const statusTd = document.createElement("td");
  statusTd.setAttribute("data-label", "Status");
  const badge = document.createElement("span");
  if (item.overdue) {
    badge.className = "badge badge-danger";
    badge.textContent = "Overdue";
  } else if (item.days <= 7) {
    badge.className = "badge badge-warning";
    badge.textContent = "Due Soon";
  } else {
    badge.className = "badge badge-info";
    badge.textContent = "Upcoming";
  }
  statusTd.appendChild(badge);
  tr.appendChild(statusTd);

  const actionTd = document.createElement("td");
  actionTd.setAttribute("data-label", "Action");
  const payBtn = document.createElement("button");
  payBtn.type = "button";
  payBtn.className = "btn btn-accent btn-sm";
  payBtn.textContent = "Pay";
  payBtn.addEventListener("click", () =>
    openPaymentModal({
      paymentType: serverPaymentType(item.type),
      month: item.type === "Monthly Contribution" ? item.month : undefined,
      amount: cleanAmount(item.amountStr),
    }),
  );
  actionTd.appendChild(payBtn);
  tr.appendChild(actionTd);

  return tr;
}

/**
 * Map an obligation's display label to the server paymentType enum the
 * payments.record endpoint accepts.
 */
function serverPaymentType(label) {
  if (label === "Seed Money") return "seed_money";
  if (label === "Monthly Contribution") return "monthly_contribution";
  if (label === "Service Fee") return "service_fee";
  return "";
}

/** Strip any formatting so a number input can accept the pre-filled amount. */
function cleanAmount(value) {
  return String(value == null ? "" : value).replace(/[^0-9.]/g, "");
}

/**
 * Active-loans detail: count, amount received, outstanding balance.
 * @param {Array<Object>} loans Rows from loans.list — used for the COUNT and the
 *   due badge only; never for money.
 * @param {Object} summary loans.list `summary` — supplies activePrincipal and
 *   activeOwed (all-in), both already totalled server-side over the same statuses.
 */
function renderActiveLoans(loans, summary = {}) {
  const detailsEl = document.getElementById("activeLoansDetails");
  const statEl = document.getElementById("activeLoansStat");
  const badgeEl = document.getElementById("activeLoansBadge");

  const active = loans.filter((l) => isActiveLoan(l.status));

  // Loans opens my loans page; with no loans at all there is nothing to open.
  setStatLink("activeLoansStat", loans.length > 0 ? "loan_payments.html" : null);

  if (!detailsEl) return;

  if (!active.length) {
    // Always a sub line, so this card's figure sits level with its neighbours.
    const settled = loans.length;
    detailsEl.replaceChildren(makeLine(settled > 0
      ? `${settled} settled loan${settled === 1 ? "" : "s"}`
      : "No loans"));
    detailsEl.style.display = "block";
    if (statEl) statEl.classList.remove("flash");
    if (badgeEl) badgeEl.style.display = "none";
    return;
  }

  /* THESE FIGURES MUST DESCRIBE THE SAME PERSON AS THE COUNT ABOVE.
     summary.activePrincipal/activeBalance come from loans.list, which is
     GROUP-WIDE for an admin — so once the count was correctly scoped to the
     signed-in member it read "1 loan · Received MWK 140,000.00", mixing one
     member's count with the group's money. Both are wrong together or right
     together; they are not allowed to disagree.
     myLendingRow is this member's own row from loans.transparency, computed
     SERVER-SIDE per member — so the figures stay authoritative without the
     browser adding anything up. Falls back to the list summary only when the
     transparency call failed, which for a plain member is already their own. */
  /* Balance is the ALL-IN amount owed today (server `totalOwed`: schedule +
     penalty + rollover interest), never the schedule-only balance. */
  const receivedStr = myLendingRow ? myLendingRow.totalBorrowed : summary.activePrincipal;
  // When the server cannot work out the all-in figure (a set-up fault), it
  // sends totalOwed null + a plain sentence: show the stored balance and say why.
  let balanceStr;
  let owedNote = "";
  if (myLendingRow) {
    if (myLendingRow.totalOwed != null) {
      balanceStr = myLendingRow.totalOwed;
    } else {
      balanceStr = myLendingRow.outstanding;
      owedNote = myLendingRow.totalOwedError || "";
    }
  } else if (summary.activeOwedIncomplete) {
    balanceStr = summary.activeBalance;
    owedNote = (active.find((l) => l.totalOwedError) || {}).totalOwedError || "";
  } else {
    balanceStr = summary.activeOwed || summary.activeBalance;
  }

  detailsEl.replaceChildren();
  if (receivedStr !== undefined && toMinor(receivedStr) > 0) {
    detailsEl.appendChild(makeLine(`Received: ${formatCurrency(receivedStr)}`));
  }
  if (balanceStr !== undefined && toMinor(balanceStr) > 0) {
    detailsEl.appendChild(makeLine(`Balance: ${formatCurrency(balanceStr)}`));
  }
  if (owedNote) {
    detailsEl.appendChild(makeLine(owedNote));
  }
  /* A route to loans already REPAID. The card counts ACTIVE loans only (which
     is what a member asks it), so without this their settled history had no
     entry point from the dashboard at all. Deep-links to the member's own
     loans page with its "repaid" filter pre-selected, where each loan already
     opens a full payments-and-schedule breakdown — rather than cloning that
     whole view into a second modal here. */
  const settledCount = loans.length - active.length;
  if (settledCount > 0) {
    detailsEl.appendChild(makeLine(settledCount + " settled loan" + (settledCount === 1 ? "" : "s")));
  }

  detailsEl.style.display = "block";

  if (badgeEl) {
    const isDue = active.some((loan) => isLoanDue(loan));
    badgeEl.style.display = isDue ? "block" : "none";
  }
}

/**
 * STORY_PLAN S1: the parts behind "My loans" (statement.get loanTotals: this member's own loans, all time). Every
 * value is a server string; Left is the same all-in figure as the Balance line.
 * @param {Object|null} statement statement.get response
 */
function renderMyLoansBreakdown(statement) {
  const el = document.getElementById("activeLoans");
  const t = statement && statement.loanTotals;
  if (!el || !t || toMinor(t.received) <= 0) {
    setBreakdown(el, []);
    return;
  }
  setBreakdown(el, [
    { label: "Received", value: formatCurrency(t.received) },
    { label: "Interest", value: formatCurrency(t.interest) },
    { label: "Late penalties paid", value: formatCurrency(t.penaltiesPaid) },
    t.penaltyOwed != null && toMinor(t.penaltyOwed) > 0
      ? { label: "Late penalties owed now", value: formatCurrency(t.penaltyOwed) } : null,
    { label: "Paid back", value: formatCurrency(t.paid) },
    t.left != null ? { label: "Left to pay", value: formatCurrency(t.left) } : null,
  ]);
}

/**
 * STORY_PLAN S1: the group pool and my share (owner 2026-12-10). Group pool = cycle.pool; my share =
 * statement.get ifCycleEndedToday; both from the share-out's own helper, so they match the share-out page.
 * Before the share-out: an ESTIMATE, as of the server time. Once settled: the FINAL stored figures and the payout
 * date. Hidden when the admin hides the pool from members (statement says hidden), or when nothing can be shown.
 * @param {Object|null} pool cycle.pool response (null: hidden for members, or could not be worked out)
 * @param {Object|null} statement statement.get response
 */
function renderPoolCard(pool, statement) {
  renderPoolCardBody(pool, statement);
  syncGroupStory();
}

function renderPoolCardBody(pool, statement) {
  const card = document.getElementById("poolCard");
  const body = document.getElementById("poolCardBody");
  const stampEl = document.getElementById("poolCardStamp");
  if (!card || !body) return;
  body.replaceChildren();
  const line = statement && statement.ifCycleEndedToday;
  if (!line || line.hidden === true) {
    card.hidden = true;
    return;
  }
  card.hidden = false;
  if (line.available !== true) {
    // Not worked out: only the server's own reason, never a guessed figure.
    if (stampEl) stampEl.hidden = true;
    if (!line.reason) {
      card.hidden = true;
      return;
    }
    const p = document.createElement("p");
    p.className = "bn-stat-sub";
    p.textContent = line.reason;
    body.appendChild(p);
    return;
  }

  const settled = line.settled === true;
  const tiles = [];
  if (pool && pool.pool && pool.settled === settled) {
    tiles.push(settled
      ? {
        label: "Paid out to members",
        value: formatCurrency(pool.pool.totalNetPaid),
        note: "The group's share-out, final",
        help: "What the group handed to members at the share-out (savings back plus their share of interest and "
          + "late fees, less loans cleared from it). From the stored share-out record.",
      }
      : {
        label: "Group pool",
        value: formatCurrency(pool.pool.dividendPool),
        note: "Interest and late fees to share, if the cycle ended today",
        help: "Loan interest paid this cycle plus the late fees the group shares, worked out the same way as the "
          + "share-out page. It changes as loans are repaid.",
      });
  }
  const shortfall = !settled && line.loanShortfall != null && toMinor(line.loanShortfall) > 0;
  tiles.push(settled
    ? {
      label: "You were paid",
      value: formatCurrency(line.takeHome),
      note: line.paidOutOn ? `Paid out on ${formatDateTime(line.paidOutOn)}` : "Paid out",
    }
    : {
      label: "Your share if the cycle ended today",
      value: formatCurrency(line.takeHome),
      note: shortfall
        ? `Your loan is bigger than your share by ${formatCurrency(line.loanShortfall)}`
        : "Your savings back plus your share, less any loan still owed",
    });

  const grid = document.createElement("div");
  grid.className = "card-grid";
  grid.style.cssText = "display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,250px),1fr)); gap:var(--bn-space-3);";
  for (const t of tiles) grid.appendChild(buildLendingTile(t));
  body.appendChild(grid);

  if (stampEl) {
    stampEl.hidden = false;
    stampEl.className = settled ? "badge badge-success bn-stamp" : "badge badge-warning bn-stamp";
    stampEl.textContent = settled ? "Final" : "Estimate";
  }
  const asOf = (pool && pool.asOf) || (statement && statement.generatedAt) || null;
  const note = document.createElement("p");
  note.className = "bn-stat-sub";
  note.textContent = settled
    ? "Final figures: the admin closed the cycle and approved the share-out."
    : `Estimate${asOf ? `, as of ${formatDateTime(asOf)}` : ""}. Not final until the admin closes the cycle and `
      + "approves the share-out.";
  body.appendChild(note);
}

/**
 * J7 — "Borrowing Power": what this member actually qualifies for, shown before
 * they apply rather than discovered when a request is refused.
 *
 * Every figure comes from loans.eligibility, which is the SAME
 * loan_eligibility_check() that request_loan() enforces — so this card can never
 * promise a loan the server then rejects, and never denies one it would allow.
 *
 * @param {string} groupId
 */
async function renderBorrowingPower(groupId) {
  // The Borrowing power card is no longer on the page, but the answer below still drives the Request loan
  // button and form, so the work runs on; the text writes land in detached nodes when the card is absent.
  const valueEl = document.getElementById("borrowingPowerValue") || document.createElement("span");
  const detailsEl = document.getElementById("borrowingPowerDetails") || document.createElement("span");
  const popoverEl = document.getElementById("borrowingPowerPopover");

  // A previous group's answer must never stand in for this one's.
  lastEligibility = null;
  eligibilityCheckFailed = false;
  let data;
  try {
    data = await apiGet("loans.eligibility", { groupId });
  } catch (e) {
    // Never imply eligibility we could not confirm.
    valueEl.textContent = "—";
    detailsEl.textContent = "We could not check your borrowing power just now.";
    if (popoverEl) popoverEl.textContent = "Please refresh to try again.";
    eligibilityCheckFailed = true;
    renderStandingEligibility();
    return;
  }

  const eligible = data.eligible === true;
  const reasons = Array.isArray(data.reasons) ? data.reasons : [];
  // Kept so the Borrowing Power drill-down can explain the answer without
  // asking the server the same question a second time.
  lastEligibility = data;
  renderStandingEligibility();
  renderAskTile(data);
  renderGuarantorFields(data.guarantors);

  /* THE QUICK ACTION FOLLOWS THE SAME ANSWER.
     The server already refuses an over-limit request (409 from
     loan_eligibility_check, the same check that feeds this card), and the modal
     disables its submit — but "Request Loan" still looked available, so a member
     at their limit could open the form, fill it in, and only then be told no.
     Reflecting the answer on the button closes that loop. Presentation only:
     the server remains the gate, and this never ENABLES anything the server
     would refuse. */
  applyLoanRequestAffordance(eligible, reasons);
  // A group with no configured ceiling has NO limit — not a limit of zero.
  const hasCap = data.maxLoanAmount !== null && data.maxLoanAmount !== undefined;

  if (eligible) {
    valueEl.textContent = hasCap ? formatCurrency(data.maxLoanAmount) : "You can ask for a loan";
    detailsEl.textContent = hasCap
      ? "You can request up to this amount"
      : "You can request a loan — this group sets no fixed limit";
  } else {
    valueEl.textContent = "Not eligible";
    // The FIRST reason inline; the popover carries all of them. A member is
    // owed the actual reason, never a generic "you do not qualify".
    detailsEl.textContent = reasons.length
      ? reasons[0]
      : "You cannot request a loan right now";
  }

  if (popoverEl) {
    popoverEl.replaceChildren();

    const title = document.createElement("p");
    title.className = "hero-stat-popover-title";
    title.textContent = eligible
      ? "You qualify for a loan"
      : "Why you cannot borrow right now";
    popoverEl.appendChild(title);

    if (!eligible) {
      for (const reason of reasons) {
        const row = document.createElement("div");
        row.className = "hero-stat-popover-row";
        const span = document.createElement("span");
        span.textContent = reason;
        row.appendChild(span);
        popoverEl.appendChild(row);
      }
    }

    const facts = [
      ["Maximum single loan", hasCap ? formatCurrency(data.maxLoanAmount) : "No fixed limit"],
      ["Active loans", `${data.activeLoanCount ?? 0} of ${data.maxActiveLoans ?? 0} allowed`],
      ["You currently owe", formatCurrency(data.totalRemaining || "0.00")],
      ["You have contributed", formatCurrency(data.contributed || "0.00")],
    ];
    const exposure = data.exposure || {};
    facts.push([
      "Debt vs contributions",
      exposure.debtToContributionPercent === null
        || exposure.debtToContributionPercent === undefined
        ? "Not applicable yet"
        : `${exposure.debtToContributionPercent}%`,
    ]);

    for (const [label, value] of facts) {
      const row = document.createElement("div");
      row.className = "hero-stat-popover-row";
      const l = document.createElement("span");
      l.textContent = label;
      const v = document.createElement("span");
      v.textContent = value;
      row.append(l, v);
      popoverEl.appendChild(row);
    }
  }

  applyLoanRequestGate(eligible, reasons);
}

/**
 * Reflect eligibility on the Request Loan button.
 *
 * UX ONLY — the server's gate is what actually refuses a loan. The button is
 * left CLICKABLE when ineligible so a member can still open the modal and read
 * the full standing panel; disabling it outright would hide the explanation
 * behind a control they cannot press.
 *
 * @param {boolean} eligible
 * @param {Array<string>} reasons
 */
function applyLoanRequestGate(eligible, reasons) {
  const btn = document.getElementById("requestLoanBtn");
  if (!btn) return;

  if (eligible) {
    btn.removeAttribute("title");
    btn.removeAttribute("aria-describedby");
    btn.classList.remove("is-ineligible");
    return;
  }

  btn.classList.add("is-ineligible");
  btn.setAttribute(
    "title",
    reasons.length
      ? `You may not qualify right now: ${reasons.join(" ")}`
      : "You may not qualify for a loan right now.",
  );
}

/**
 * Whether a loan is "due": active status, outstanding balance, and its
 * maturity (approvedAt + repaymentPeriod months, day-clamped) has passed.
 * Same rule as the Overdue tab on manage_loans_sql.js (cycle 65) — kept in
 * sync so "due" means one thing app-wide.
 * @param {Object} loan
 * @return {boolean}
 */
function isLoanDue(loan) {
  if (!isActiveLoan(loan.status)) return false;
  if (toMinor(loan.remainingBalance) <= 0) return false;
  if (!loan.approvedAt) return false;
  const start = new Date(loan.approvedAt);
  if (isNaN(start.getTime())) return false;
  const months = parseInt(loan.repaymentPeriod, 10) || 0;
  const targetMonth = start.getMonth() + months;
  const targetFirst = new Date(start.getFullYear(), targetMonth, 1);
  const daysInTargetMonth = new Date(
    targetFirst.getFullYear(),
    targetFirst.getMonth() + 1,
    0,
  ).getDate();
  const maturity = new Date(targetFirst);
  maturity.setDate(Math.min(start.getDate(), daysInTargetMonth));
  return maturity.getTime() < Date.now();
}

/* ------------------------------------------------------------------ *
 * Notifications
 * ------------------------------------------------------------------ */

/**
 * Load the caller's inbox for this group and render up to 4 unread.
 * @param {string} groupId
 */
async function loadNotifications(groupId) {
  const list = document.getElementById("notificationsList");
  const unreadBadge = document.getElementById("unreadBadge");
  if (!list) return;

  const data = await safeGet("notifications.list", { groupId });
  const notifications =
    data && Array.isArray(data.notifications) ? data.notifications : [];
  const unreadCount =
    data && typeof data.unreadCount === "number"
      ? data.unreadCount
      : notifications.filter((n) => !n.read).length;

  if (unreadBadge) {
    if (unreadCount > 0) {
      unreadBadge.textContent = unreadCount > 99 ? "99+" : String(unreadCount);
      unreadBadge.classList.remove("hidden");
    } else {
      unreadBadge.classList.add("hidden");
    }
  }

  const unread = notifications.filter((n) => !n.read).slice(0, 4);
  list.replaceChildren();

  // An empty box says nothing: the section shows only while something is waiting (the bell covers the rest).
  const notifCard = document.getElementById("notificationsCard");
  if (notifCard) notifCard.hidden = !unread.length;
  if (!unread.length) return;

  for (const notif of unread) list.appendChild(buildNotificationRow(notif));
}

/**
 * One notification row (icon + title/message + relative time).
 * @param {Object} notif
 * @return {HTMLElement}
 */
function buildNotificationRow(notif) {
  const item = document.createElement("div");
  item.className = "notification-item unread";
  item.style.cursor = "pointer";
  item.addEventListener("click", () => {
    window.location.href = "messages.html";
  });

  const icon = document.createElement("div");
  icon.className = "notification-icon";
  icon.textContent = notificationIcon(String(notif.type || ""));
  const notifKind = String(notif.type || "");
  if (/approved/.test(notifKind)) icon.classList.add("is-ok");
  else if (/rejected/.test(notifKind)) icon.classList.add("is-bad");

  const content = document.createElement("div");
  content.className = "notification-content";

  const text = document.createElement("div");
  text.className = "notification-text";
  const message = String(notif.title || notif.message || "Notification").slice(
    0,
    80,
  );
  text.textContent = message;
  text.title = message;

  const time = document.createElement("div");
  time.className = "notification-time";
  time.textContent = timeAgo(parseServerDate(notif.createdAt));

  content.appendChild(text);
  content.appendChild(time);
  item.appendChild(icon);
  item.appendChild(content);
  return item;
}

/**
 * Text of a notification icon: empty, the dot is CSS.
 * @param {string} type
 * @return {string}
 */
function notificationIcon(type) {
  // No emoji: the row shows a plain dot drawn by CSS (.notification-icon:empty::before),
  // green for approved and red for rejected. The type argument is kept for callers.
  void type;
  return "";
}

/* ------------------------------------------------------------------ *
 * Arrears modal + all-payments modal
 * ------------------------------------------------------------------ */

/**
 * Open the arrears modal: TRUE arrears only (past-due, still owed).
 */
function openArrearsModal() {
  const modal = document.getElementById("arrearsModal");
  const container = document.getElementById("arrearsTableContainer");
  const totalEl = document.getElementById("arrearsTotal");
  const countEl = document.getElementById("arrearsCount");
  const nextDueEl = document.getElementById("arrearsNextDue");
  const data = window.__dashboardData;
  if (!modal || !container || !data) return;

  modal.classList.remove("hidden");
  modal.style.display = "flex";

  const rows = overdueObligationItems(data.obligations);

  container.replaceChildren();

  if (!rows.length) {
    const empty = buildEmptyState("✅", "You have no arrears. Great job!");
    container.appendChild(empty);
    if (totalEl) totalEl.textContent = formatCurrency("0.00");
    if (countEl) countEl.textContent = "0";
    if (nextDueEl) nextDueEl.textContent = "-";
    return;
  }

  const table = document.createElement("table");
  table.className = "table";
  const thead = document.createElement("thead");
  // Arrears and Late penalty are money; makeRow now aligns them to match the
  // cells below, which makeCell() right-aligns.
  thead.appendChild(makeRow(["Type", "Due", "Arrears", "Late penalty", "Action"], "th"));
  table.appendChild(thead);

  const tbody = document.createElement("tbody");
  for (const item of rows) {
    const tr = document.createElement("tr");
    tr.appendChild(makeCell(`${item.type} (${item.month})`, "Type"));
    tr.appendChild(makeCell(item.due ? formatDate(item.due) : "-", "Due"));
    tr.appendChild(makeCell(formatCurrency(item.amountStr), "Arrears"));

    /* J2 Slice 3 — the penalty, and the sum behind it. The Arrears tile this
       modal opens from includes penalties in its total, but the modal used to
       show only the arrears column, so the tile and the rows behind it could
       never be made to agree by reading them. */
    const penaltyTd = document.createElement("td");
    penaltyTd.setAttribute("data-label", "Late penalty");
    const penalty = item.penalty;
    if (penalty && toMinor(penalty.amountOutstanding) > 0) {
      const amount = document.createElement("div");
      amount.className = "penalty-amount";
      amount.textContent = formatCurrency(penalty.amountOutstanding);
      penaltyTd.appendChild(amount);
      const why = penaltyDerivationText(penalty);
      if (why) {
        const note = document.createElement("div");
        note.className = "penalty-why";
        note.textContent = why;
        penaltyTd.appendChild(note);
      }
    } else {
      penaltyTd.textContent = "—";
    }
    tr.appendChild(penaltyTd);

    const actionTd = document.createElement("td");
    actionTd.setAttribute("data-label", "Action");
    const payBtn = document.createElement("button");
    payBtn.type = "button";
    payBtn.className = "btn btn-accent btn-sm";
    payBtn.textContent = "Pay";
    payBtn.addEventListener("click", () => {
      hideArrearsModal();
      openPaymentModal({
        paymentType: serverPaymentType(item.type),
        month: item.type === "Monthly Contribution" ? item.month : undefined,
        amount: cleanAmount(item.amountStr),
      });
    });
    actionTd.appendChild(payBtn);
    tr.appendChild(actionTd);

    tbody.appendChild(tr);
  }
  table.appendChild(tbody);
  container.appendChild(table);
  enhanceTable(table, { label: "What I owe", key: "arrears", pageSize: 10 });

  /* J2 Slice 3 — make the modal reconcile with the tile that opened it.
     The Arrears tile shows `totalOwed` (arrears + penalties); this modal's
     header total shows overdue arrears only. Shown side by side those two
     look like a discrepancy, so the three server figures are spelled out
     here. All three are server strings rendered as-is: arrears and penalties
     are the parts, total owed is the server's own sum of them — this code
     does not add anything up. */
  const obSummary = data.obligationsSummary;
  if (obSummary) {
    const recon = document.createElement("div");
    recon.className = "arrears-reconcile";
    /* "Arrears" is split into its two SERVER-PROVIDED parts on purpose.
       It previously rendered `summary.arrears` (ALL outstanding) on a line
       labelled "Arrears", directly under a table listing only the OVERDUE
       rows and a header also labelled "TOTAL ARREARS". Live proof: rows and
       header said 40,000.00 while this line said 50,000.00 — the same word
       carrying two values 10,000.00 apart, with the difference (money owed
       but not yet due) never shown. Splitting it makes the block add up to
       the rows above it AND to Total owed:
         overdue + notYetDue + penalties === totalOwed
       Every figure is still a server string; nothing is summed here. */
    const parts = [
      ["Overdue now", obSummary.overdue],
      ["Not yet due", obSummary.notYetDue],
      ["Late penalties", obSummary.penaltyAccrued],
      ["Total owed", obSummary.totalOwed],
    ];
    for (const [label, value] of parts) {
      if (value == null) continue;
      // Hide a zero "Not yet due" — an all-overdue member should not be shown
      // an empty category, but a non-zero one must never be silently dropped.
      if (label === "Not yet due" && Number(value) === 0) continue;
      const row = document.createElement("div");
      row.className = "arrears-reconcile-row";
      const l = document.createElement("span");
      l.textContent = label;
      const v = document.createElement("span");
      v.textContent = formatCurrency(value);
      row.appendChild(l);
      row.appendChild(v);
      recon.appendChild(row);
    }
    if (recon.childElementCount) container.appendChild(recon);
  }

  // A2: the footer is the server's own overdue total. Because the rows above are
  // selected by the SAME server flags that produced it, footer and rows always
  // reconcile — nothing is re-added here.
  if (totalEl) {
    totalEl.textContent = formatCurrency(
      (data.obligationsSummary && data.obligationsSummary.overdue) || "0.00",
    );
  }
  if (countEl) countEl.textContent = String(rows.length);
  if (nextDueEl) nextDueEl.textContent = "Overdue";
}

/**
 * Hide the arrears modal.
 */
function hideArrearsModal() {
  const modal = document.getElementById("arrearsModal");
  if (!modal) return;
  modal.classList.add("hidden");
  modal.style.display = "none";
}

/**
 * Open the all-payments modal: every VERIFIED (approved/completed) payment.
 */
function showAllPaymentsModal() {
  const modal = document.getElementById("allPaymentsModal");
  const tbody = document.getElementById("allPaymentsTableBody");
  const totalEl = document.getElementById("allPaymentsTotal");
  const data = window.__dashboardData;
  if (!modal || !tbody || !data) return;
  // Same grid as the other lists (sort any head, resize, paging); the rows below are already newest first.
  const paymentsTable = tbody.closest("table");
  if (paymentsTable) enhanceTable(paymentsTable, { label: "My payments", key: "my-payments", pageSize: 10 });

  /* EVERY OBLIGATION, NOT JUST THE SETTLED ONES.
     This listed approved payments only, so a member could see what had cleared
     but never what was awaiting approval or what was still to come — and the
     due date was nowhere at all. Seed money, monthly contributions and the
     service fee now appear whatever their state, each with the date it was DUE
     and the date it was PAID, newest activity first.
     Rows with nothing paid and nothing owed are still skipped: an obligation
     that never existed is noise, not history. */
  // data.payments is already scoped to the signed-in member by loadDashboard().
  const settled = data.payments
    .filter((row) => toMinor(row.amountPaid) > 0 || toMinor(row.arrears) > 0)
    .map((row) => {
      const status = String(row.approvalStatus);
      const paidDate = parseServerDate(row.paidAt || row.approvedAt);
      const dueDate = parseServerDate(row.dueDate);
      const cleared = ["approved", "completed"].includes(status);
      return {
        type: PAYMENT_TYPE_LABELS[row.paymentType] || String(row.paymentType),
        month: row.month || null,
        // What the member actually parted with, or what they still owe.
        amountStr: cleared || status === "pending" ? String(row.amountPaid) : String(row.arrears),
        paidDate,
        paidRaw: row.paidAt || row.approvedAt,
        dueDate,
        status,
        cleared,
        // Sort by whatever date the row has, so the list reads chronologically
        // whether an item is history or still ahead.
        sortDate: paidDate || dueDate,
      };
    })
    .sort((a, b) => (b.sortDate || 0) - (a.sortDate || 0));

  tbody.replaceChildren();

  if (!settled.length) {
    const tr = document.createElement("tr");
    const td = document.createElement("td");
    td.colSpan = 5;
    td.style.textAlign = "center";
    td.textContent = "No payments or obligations yet";
    tr.appendChild(td);
    tbody.appendChild(tr);
  } else {
    const today = new Date();
    for (const p of settled) {
      const tr = document.createElement("tr");
      tr.appendChild(makeCell(p.month ? `${p.type} — ${p.month}` : p.type, "Type"));
      tr.appendChild(makeCell(p.dueDate ? formatDate(p.dueDate) : "—", "Due"));
      tr.appendChild(makeCell(p.paidDate ? formatDateTime(p.paidRaw) : "—", "Paid", isoSortKey(p.paidRaw)));
      tr.appendChild(makeCell(formatCurrency(p.amountStr), "Amount"));

      // Plain words, not jargon: a member should not have to decode
      // "unpaid vs pending" to know where they stand.
      let label = "Paid";
      let cls = "badge badge-success";
      if (!p.cleared) {
        if (p.status === "pending") { label = "Waiting for approval"; cls = "badge badge-warning"; }
        /* REJECTED IS ITS OWN OUTCOME. Without this branch a rejected payment
           fell through to "Due" while still showing the date it was submitted —
           telling a member their money is merely outstanding when in fact their
           payment was turned down and they need to do something about it. */
        else if (p.status === "rejected") { label = "Rejected"; cls = "badge badge-danger"; }
        else if (p.dueDate && p.dueDate < today) { label = "Overdue"; cls = "badge badge-danger"; }
        else { label = "Due"; cls = "badge badge-warning"; }
      }
      const statusCell = document.createElement("td");
      statusCell.dataset.label = "Status";
      const badge = document.createElement("span");
      badge.className = cls;
      badge.textContent = label;
      statusCell.appendChild(badge);
      tr.appendChild(statusCell);

      tbody.appendChild(tr);
    }
    // A2: verifiedCollected is payments.list's own total over the SAME
    // approved/completed rows this table lists, from the same response — so the
    // footer matches the rows by construction rather than by re-adding them.
    if (totalEl) {
      totalEl.textContent = formatCurrency(
        (data.paymentsSummary && data.paymentsSummary.verifiedCollected) || "0.00",
      );
    }
  }

  modal.classList.remove("hidden");
}
window.showAllPaymentsModal = showAllPaymentsModal;

/**
 * Open the upcoming-payments modal (grouped by month), full obligations window.
 */
function openUpcomingPaymentsModal() {
  const modal = document.getElementById("upcomingPaymentsModal");
  const list = document.getElementById("upcomingPaymentsModalList");
  const data = window.__dashboardData;
  if (!modal || !list || !data) return;

  const items = upcomingObligationItems(data.obligations, 3650);
  list.replaceChildren();

  if (!items.length) {
    list.appendChild(
      buildEmptyState("\u{1F4C5}", "No upcoming payments for the next year"),
    );
  } else {
    list.appendChild(buildUpcomingTable(items));
  }

  if (window.openModal) {
    window.openModal("upcomingPaymentsModal");
  } else {
    modal.classList.remove("hidden");
    modal.classList.add("active");
  }
}

/* ------------------------------------------------------------------ *
 * Static handlers (logout, mobile menu, modals, session timer)
 * ------------------------------------------------------------------ */

/**
 * Wire the buttons and modals that exist independent of loaded data.
 */
function wireStaticHandlers() {
  // Hero stat-band month/period filter — defaults to the current month and
  // re-scopes only the Contributed/Pending tiles from the already-cached
  // payments array (see applyDashboardMonthFilter). No re-fetch here.
  const monthFilter = document.getElementById("dashboardMonthFilter");
  if (monthFilter) {
    monthFilter.value = LOAN_MONTHS[new Date().getMonth()];
    monthFilter.addEventListener("change", applyDashboardMonthFilter);
  }

  document.getElementById("logoutBtn")?.addEventListener("click", handleLogout);
  document
    .getElementById("mobileLogoutBtn")
    ?.addEventListener("click", () => {
      closeMobileMenu();
      handleLogout();
    });

  // Mobile menu.
  const menuBtn = document.getElementById("mobileMenuBtn");
  const menuClose = document.getElementById("mobileMenuClose");
  const overlay = document.getElementById("mobileMenuOverlay");
  menuBtn?.addEventListener("click", openMobileMenu);
  menuClose?.addEventListener("click", closeMobileMenu);
  overlay?.addEventListener("click", closeMobileMenu);
  window.closeMobileMenu = closeMobileMenu;

  // Borrowing power opens the loan request, whose standing panel states the reason when the
  // member cannot borrow. (A div, not a button: the "?" helper inside it is a button.)
  const borrowCard = document.getElementById("borrowingPowerStat");
  if (borrowCard) {
    borrowCard.addEventListener("click", (e) => {
      if (e.target.closest(".bn-info-toggle")) return;
      openLoanModal();
    });
    borrowCard.addEventListener("keydown", (e) => {
      if (e.target !== borrowCard || (e.key !== "Enter" && e.key !== " ")) return;
      e.preventDefault();
      openLoanModal();
    });
  }
  document.getElementById("owedBreakdownBtn")?.addEventListener("click", () => openArrearsModalGuarded());

  // Loans in the group: closed until the member opens it (the data is still loaded and rendered inside).
  const lendingToggle = document.getElementById("groupLendingToggle");
  const lendingBody = document.getElementById("groupLendingBody");
  if (lendingToggle && lendingBody) {
    lendingToggle.addEventListener("click", () => {
      const open = lendingBody.hidden;
      lendingBody.hidden = !open;
      lendingToggle.setAttribute("aria-expanded", String(open));
      lendingToggle.textContent = open ? "Hide" : "Show";
    });
  }

  // Hero-stat popovers: hover/focus-within (CSS) already covers mouse and
  // keyboard; the click-toggle below is the touch fallback (no :hover there).
  // "Arrears" excludes the amount itself so it keeps opening the full modal.
  // ignoreSelector is no longer needed: the info toggle is its own button and
  // stops propagation, so a card's primary action can never be hijacked by it.
  initHeroStatPopover("pendingPaymentsStat", "pendingPaymentsPopover");
  initHeroStatPopover("totalArrearsStat", "totalArrearsPopover");
  initHeroStatPopover("activeLoansStat", "activeLoansPopover");
  // These two previously had NO toggle at all — their popovers were reachable
  // only by mouse-hover/keyboard-focus, so touch users could never read them.
  // Now they get the same explicit "i" as every other tile.
  initHeroStatPopover("membersStat", "membersPopover");
  initHeroStatPopover("totalContributedStat", "totalContributedPopover");
  initHeroStatPopover("borrowingPowerStat", "borrowingPowerPopover");
  document
    .getElementById("closeArrearsModal")
    ?.addEventListener("click", hideArrearsModal);
  document
    .getElementById("closeArrearsModalFooter")
    ?.addEventListener("click", hideArrearsModal);
  const arrearsModal = document.getElementById("arrearsModal");
  arrearsModal?.addEventListener("click", (e) => {
    if (e.target === arrearsModal) hideArrearsModal();
  });

  // J13 loan repayment modal: close button, overlay click and Escape, matching
  // the behaviour of every other modal on this page.
  document
    .getElementById("closeLoanRepayModal")
    ?.addEventListener("click", closeLoanRepayModal);
  const loanRepayModal = document.getElementById("loanRepayModal");
  loanRepayModal?.addEventListener("click", (e) => {
    if (e.target === loanRepayModal) closeLoanRepayModal();
  });
  document.addEventListener("keydown", (e) => {
    if (e.key !== "Escape") return;
    const m = document.getElementById("loanRepayModal");
    if (m && !m.classList.contains("hidden")) closeLoanRepayModal();
  });

  // All-payments modal overlay click.
  const allPaymentsModal = document.getElementById("allPaymentsModal");
  allPaymentsModal?.addEventListener("click", (e) => {
    if (e.target === allPaymentsModal) allPaymentsModal.classList.add("hidden");
  });

  // Upcoming payments modal.
  document
    .getElementById("upcomingPaymentsBtn")
    ?.addEventListener("click", () => openUpcomingPaymentsModalGuarded());
  document
    .getElementById("closeUpcomingPaymentsModal")
    ?.addEventListener("click", () => {
      const modal = document.getElementById("upcomingPaymentsModal");
      if (window.closeModal) {
        window.closeModal("upcomingPaymentsModal");
      } else if (modal) {
        modal.classList.add("hidden");
        modal.classList.remove("active");
      }
    });

  /* The member-initiated loan-request flow. (The comment that used to sit
     here said no such flow existed anywhere in the app — that was true when
     written and has been false since the flow below was built; the request
     modal, its eligibility panel and its loans.request submit are all wired
     in this file.) */
  document
    .getElementById("requestLoanBtn")
    ?.addEventListener("click", (e) => {
      /* Say WHY instead of opening a form that cannot be submitted. The button
         stays focusable and announceable (see applyLoanRequestAffordance) —
         a member is owed the actual reason, not a dead control. */
      const btn = e.currentTarget;
      if (btn.getAttribute("aria-disabled") === "true") {
        showToast(btn.title || "You cannot request a loan right now.", "warning");
        return;
      }
      openLoanModal();
    });

  /* Deep link: ?open=loan-request opens the request modal straight away.
     This is the entry point for the "Request a Loan" button on
     loan_payments.html — the member's own loans page, which previously had no
     route into borrowing at all. Linking to the one modal that already exists
     keeps a single origination flow rather than cloning it onto a second
     page. The param is cleared from the URL afterwards so a refresh or a
     bookmark does not reopen it. */
  try {
    const params = new URLSearchParams(window.location.search);
    /* Deep-link targets for the drawer quick actions, which live on every
       member page but whose modals live only here. Unknown values are ignored
       rather than guessed at. */
    const openTarget = params.get("open");
    if (openTarget === "loan-request" || openTarget === "upload-payment") {
      params.delete("open");
      const qs = params.toString();
      window.history.replaceState(
        {},
        "",
        window.location.pathname + (qs ? `?${qs}` : "") + window.location.hash,
      );
      // Opened later by openPendingDeepLink(), once currentGroup is set
      // (this runs before loadUserDashboardEntry() has resolved the group).
      pendingDeepLink = openTarget;
    }
  } catch (err) {
    // A malformed query string must never stop the dashboard wiring up.
    console.warn("[dashboard] could not read deep-link params", err);
  }

  // Loan-request modal wiring (loans.request). Members may book a loan per the
  // group rulebook; the request lands PENDING for admin approval.
  document
    .getElementById("closeLoanModal")
    ?.addEventListener("click", closeLoanModal);
  const loanModalEl = document.getElementById("loanModal");
  loanModalEl?.addEventListener("click", (e) => {
    if (e.target === loanModalEl) closeLoanModal();
  });
  document
    .getElementById("loanRequestForm")
    ?.addEventListener("submit", handleLoanSubmit);
  document
    .getElementById("loanAmount")
    ?.addEventListener("input", updateLoanPreview);
  document
    .getElementById("loanAmount")
    ?.addEventListener("input", updateLoanOverPotWarning);
  document
    .getElementById("loanRepaymentPeriod")
    ?.addEventListener("change", updateLoanPreview);
  document
    .getElementById("loanTargetMonth")
    ?.addEventListener("change", updateBookingHint);

  // "Payment Details" opens the all-verified-payments modal (the modal + its
  // renderer existed but nothing opened it).
  document
    .getElementById("viewPaymentDetailsBtn")
    ?.addEventListener("click", () => showAllPaymentsModal());
  // Repayment / proof-of-payment upload IS live — on loan_payments.html.
  document
    .getElementById("uploadPaymentBtn")
    ?.addEventListener("click", () => openPaymentModal());

  // Contribution-payment modal wiring (seed money / monthly contribution /
  // service fee + proof upload → payments.record). The member pays their own
  // obligation; the server defaults targetUid to the caller.
  document
    .getElementById("closePaymentModal")
    ?.addEventListener("click", closePaymentModal);
  const paymentModalEl = document.getElementById("paymentModal");
  paymentModalEl?.addEventListener("click", (e) => {
    if (e.target === paymentModalEl) closePaymentModal();
  });
  // Show the Month selector only for a monthly contribution.
  document.getElementById("paymentType")?.addEventListener("change", (e) => {
    const monthGroup = document.getElementById("paymentMonthGroup");
    if (monthGroup) {
      monthGroup.style.display =
        e.target.value === "monthly_contribution" ? "block" : "none";
    }
    updateAdvancedPaymentVisibility();
    updatePaymentDueInfo();
    refreshContributionQuickAmounts();
  });
  document.getElementById("paymentMonth")?.addEventListener("change", () => {
    updateAdvancedPaymentVisibility();
    updatePaymentDueInfo();
    refreshContributionQuickAmounts();
  });
  document
    .getElementById("paymentUploadForm")
    ?.addEventListener("submit", handlePaymentSubmit);

  // Idle-timeout reset on interaction. These are WINDOW-level listeners, so
  // unlike every other listener in this function (attached to elements that
  // get discarded when the SPA router swaps in a fresh DOM subtree), they
  // are NOT cleaned up by the swap and would accumulate — one full set of 4
  // duplicate listeners per return visit to this page — on every SPA
  // navigation back here, since init() (and therefore wireStaticHandlers())
  // runs again each time. Idle tracking is inherently page-independent, so
  // attach these exactly once ever rather than once per visit.
  if (!window.__bnIdleListenersWired) {
    window.__bnIdleListenersWired = true;
    ["click", "keypress", "mousemove", "scroll"].forEach((evt) =>
      window.addEventListener(evt, resetSessionTimer, { passive: true }),
    );
  }
}

/**
 * Guard the arrears modal so it prompts for a group instead of crashing.
 */
async function openArrearsModalGuarded() {
  if (!getSelectedGroupId()) {
    const shouldContinue = await resolveGroupOrRedirect();
    if (!shouldContinue) return;
    window.location.reload();
    return;
  }
  openArrearsModal();
}

/**
 * Guard the upcoming-payments modal the same way.
 */
async function openUpcomingPaymentsModalGuarded() {
  if (!getSelectedGroupId()) {
    const shouldContinue = await resolveGroupOrRedirect();
    if (!shouldContinue) return;
    window.location.reload();
    return;
  }
  openUpcomingPaymentsModal();
}

/**
 * Open the mobile menu.
 */
function openMobileMenu() {
  const menu = document.getElementById("mobileMenu");
  const btn = document.getElementById("mobileMenuBtn");
  const overlay = document.getElementById("mobileMenuOverlay");
  if (menu && btn && overlay) {
    menu.classList.add("active");
    btn.classList.add("active");
    overlay.classList.add("active");
    document.body.style.overflow = "hidden";
  }
}

/**
 * Close the mobile menu.
 */
function closeMobileMenu() {
  const menu = document.getElementById("mobileMenu");
  const btn = document.getElementById("mobileMenuBtn");
  const overlay = document.getElementById("mobileMenuOverlay");
  if (menu && btn && overlay) {
    menu.classList.remove("active");
    btn.classList.remove("active");
    overlay.classList.remove("active");
    document.body.style.overflow = "";
  }
}

/**
 * Reset the idle-logout timer.
 */
function resetSessionTimer() {
  clearTimeout(sessionTimer);
  sessionTimer = setTimeout(() => {
    showToast("Your session has expired. You will be logged out.", "info");
    handleLogout();
  }, SESSION_IDLE_MS);
}

/**
 * Sign out via the API, then to login. Navigation state is cleared.
 */
async function handleLogout() {
  try {
    await logout();
  } catch (error) {
    console.error("Error signing out:", error);
  }
  sessionStorage.removeItem("selectedGroupId");
  sessionStorage.removeItem("userRole");
  localStorage.removeItem("selectedGroupId");
  localStorage.removeItem("userRole");
  window.location.href = "../login.html";
}

/* ------------------------------------------------------------------ *
 * Shared helpers
 * ------------------------------------------------------------------ */

/**
 * A 401 anywhere means the session died mid-page — bounce to login.
 * @param {*} error
 */
function handleSessionError(error) {
  if (error instanceof ApiError && error.status === 401) {
    redirectToLogin();
    throw new Promise(() => {});
  }
}

/**
 * Read the navigation-state group id (allowed; not identity).
 * @return {?string}
 */
function getSelectedGroupId() {
  return (
    sessionStorage.getItem("selectedGroupId") ||
    localStorage.getItem("selectedGroupId")
  );
}

/**
 * Persist the navigation-state group id.
 * @param {string} groupId
 */
function saveSelectedGroupId(groupId) {
  if (!groupId) return;
  sessionStorage.setItem("selectedGroupId", groupId);
  localStorage.setItem("selectedGroupId", groupId);
}

/**
 * Set an element's textContent by id, if it exists.
 * @param {string} id
 * @param {string} value
 */
function setText(id, value) {
  const el = document.getElementById(id);
  if (el) el.textContent = value;
}

/**
 * Wire a hero-stat card's popover for tap/keyboard access. Hover and
 * focus-within reveal it via CSS for mouse/keyboard already; this adds the
 * click-toggle path touch devices need (they have no :hover), matching the
 * calendar day-details dual-path pattern elsewhere in this file. A
 * document-level listener (registered once, below) closes any open popover
 * on an outside tap.
 * @param {string} cardId hero-stat card element id
 * @param {string} popoverId popover element id (already referenced by the
 *   card's aria-describedby in the HTML)
 * @param {{ignoreSelector: (string|undefined)}=} opts elements within the
 *   card (e.g. an existing action button/link) that should not toggle the
 *   popover — their own click handler still fires normally.
 */
function initHeroStatPopover(cardId, popoverId, opts = {}) {
  const card = document.getElementById(cardId);
  const source = document.getElementById(popoverId);
  if (!card || !source) return;

  // The in-card .hero-stat-popover div stays as the CONTENT SOURCE — the
  // render functions on this page (renderPendingPopover, renderArrearsPopover,
  // the next-payment builder) already fill it — but it is no longer what the
  // user sees.
  //
  // WHY: nested inside .hero-stat it was clipped by the stat band and confined
  // by the hero's own stacking/transform context, so it opened cut off. The
  // shared card_info module renders on <body>, which nothing can clip.
  source.hidden = true;

  // The explanation the page SHIPS with, captured before any render function can
  // overwrite it. card_info refuses to open an empty panel (deliberately — it
  // will not flash an empty box), so a renderer that blanks this source turns the
  // card's "i" button into a button that visibly does nothing. That is exactly
  // how the Contributed toggle died. This fallback makes that failure impossible
  // for every hero card at once, whatever a future renderer does.
  const shippedText = (source.textContent || "").trim();

  // The card keeps its own primary action (navigate / open modal) — the info
  // toggle is a separate button that stops propagation, so the two never
  // collide. That also makes the old `ignoreSelector` workaround unnecessary.
  const label = card.querySelector(".bn-stat-label")?.textContent?.trim();
  attachCardInfo(card, {
    label: label ? `About ${label}` : "More information",
    // Read lazily on each open, so content written later by a re-render (or a
    // month-filter change) is always the content shown.
    content: (host) => {
      /* PREFER a structured panel built from the server data this dashboard
         already holds. These seven panels used to clone whatever ad-hoc markup
         the hidden .hero-stat-popover happened to contain, which is why the
         member's own dashboard — the screen they actually live on — was the
         only place in the app whose "i" panels had no description, no
         derivation rows and no action. The cloned markup remains the fallback,
         so a card without a spec still says what it always said. */
      const spec = heroStatInfoSpec(cardId, label);
      if (spec) {
        infoContent({
          title: label || spec.title,
          description: spec.description,
          rows: spec.rows,
          action: spec.action,
        })(host);
        if (host.childNodes.length) return;
      }

      if (label) {
        const heading = document.createElement("p");
        heading.className = "bn-info-title";
        heading.textContent = label;
        host.appendChild(heading);
      }

      const before = host.childNodes.length;
      source.childNodes.forEach((n) => host.appendChild(n.cloneNode(true)));
      if (host.childNodes.length > before) return;

      const p = document.createElement("p");
      p.className = "bn-info-desc";
      p.textContent = shippedText || "No details available for this period.";
      host.appendChild(p);
    },
  });
}

/**
 * The structured panel for one hero card, built from `window.__dashboardData`
 * at OPEN time. Returns null when the card has no spec (the caller then falls
 * back to the page's own popover markup).
 *
 * Every money figure is a SERVER string rendered as-is. Counts are counts.
 * Nothing here adds anything up.
 *
 * @param {string} cardId e.g. "totalContributedStat"
 * @param {string} label the card's own label
 * @return {?Object} {description, rows, action}
 */
function heroStatInfoSpec(cardId, label) {
  const d = window.__dashboardData;
  if (!d) return null;
  const ob = d.obligations || {};
  const sum = d.obligationsSummary || {};
  const ls = d.loansSummary || {};
  const months = monthsOf(ob);
  const myUid = currentUser && (currentUser.uid || currentUser.userId);
  const activeLoans = (Array.isArray(d.loans) ? d.loans : []).filter((l) =>
    isActiveLoan(l.status),
  );
  const myLoans = activeLoans.filter(
    (l) => !myUid || String(l.borrowerId) === String(myUid),
  );

  if (cardId === "totalArrearsStat") {
    return {
      description:
        "Money past its due date (the figure on the card), with the late penalties on it and what is not due yet listed below. Total owed is everything you owe now; months you may pay ahead are not in it.",
      rows: [
        ["Overdue now", formatCurrency(sum.overdue || "0.00")],
        ["Not yet due", formatCurrency(sum.notYetDue || "0.00")],
        {
          label: "Late penalties",
          value: formatCurrency(sum.penaltyAccrued || "0.00"),
          detail: () =>
            months
              .filter((m) => m.penalty && toMinor(m.penalty.amountOutstanding) > 0)
              .map((m) => [m.month, formatCurrency(m.penalty.amountOutstanding)]),
          detailLabel: "Show which months carry a penalty",
        },
        ["Total owed", formatCurrency(sum.totalOwed || "0.00")],
      ],
      action: { label: "See what you owe →", onClick: () => openArrearsModalGuarded() },
    };
  }

  if (cardId === "totalContributedStat") {
    const cb = ob.contributionBreakdown || {};
    return {
      description:
        "Everything you have paid in and the group has verified, split by what it was for.",
      rows: [
        ["Seed money", formatCurrency(cb.seedMoney || "0.00")],
        {
          label: "Monthly contributions",
          value: formatCurrency(cb.monthly || "0.00"),
          detail: () =>
            months
              .filter((m) => toMinor(m.amountPaid) > 0)
              .map((m) => [m.month, formatCurrency(m.amountPaid)]),
          detailLabel: "Show what you paid each month",
        },
        ["Service fee", formatCurrency(cb.serviceFee || "0.00")],
        ["Contributed in total", formatCurrency(sum.contributed || "0.00")],
      ],
      action: {
        label: "See every payment →",
        onClick: () => showAllPaymentsModal(),
      },
    };
  }

  if (cardId === "activeLoansStat") {
    return {
      description:
        "Loans you have taken that are not fully repaid. Received is the money handed to you; balance is what is still owed.",
      rows: [
        {
          label: "Active loans",
          value: String(myLoans.length),
          detail: () =>
            myLoans.map((l) => [
              l.loanNumber ? String(l.loanNumber) : "Loan",
              formatCurrency(l.totalOwed ?? l.remainingBalance ?? "0.00"),
            ]),
          detailLabel: "Show each loan and its balance",
        },
        ["Money you received", formatCurrency(ls.activePrincipal || "0.00")],
        ["Still owed", formatCurrency((ls.activeOwedIncomplete ? null : ls.activeOwed)
          || ls.activeBalance || "0.00")],
      ],
      action: myLoans.length
        ? { label: "Make a repayment →", onClick: () => openLoanRepayModal() }
        : undefined,
    };
  }

  if (cardId === "pendingPaymentsStat") {
    const pend = (Array.isArray(d.payments) ? d.payments : []).filter(
      (p) => String(p.approvalStatus) === "pending",
    );
    return {
      description:
        "Payments you have submitted that an admin has not approved yet. They do not count toward your standing until they are approved.",
      rows: [
        {
          label: "Awaiting approval",
          value: String(pend.length),
          detail: () =>
            pend.map((p) => [
              `${PAYMENT_TYPE_LABELS[p.paymentType] || "Payment"}${p.month ? ` · ${p.month}` : ""}`,
              formatCurrency(p.amountPaid ?? "0.00"),
            ]),
          detailLabel: "Show what is waiting",
        },
      ],
    };
  }

  if (cardId === "nextPaymentStat") {
    const next = upcomingObligationItems(ob, 60).find((i) => i.due >= startOfToday());
    if (!next) {
      return {
        description: "You have nothing falling due in the next 60 days.",
        rows: [["Overdue now", formatCurrency(sum.overdue || "0.00")]],
      };
    }
    return {
      description: "The next thing the group's rules ask you to pay, and when it is due.",
      rows: [
        ["What", next.label || "Contribution"],
        ["Amount", formatCurrency(next.amountStr)],
        ["Due", formatDate(next.due)],
        ["Overdue now", formatCurrency(sum.overdue || "0.00")],
      ],
    };
  }

  if (cardId === "membersStat") {
    return {
      description:
        "Everyone currently in this savings group. A member who has left no longer occupies a place.",
      rows: [["Members in the group", String(d.memberCount ?? "—")]],
    };
  }

  // borrowingPowerStat keeps its own renderer's popover: that card already
  // writes a full server-backed explanation (eligibility + reasons) and
  // duplicating it here would give two places to keep in step.
  return null;
}

/**
 * The monthly-contribution obligation rows, or an empty array.
 * @param {Object} ob
 * @return {Array<Object>}
 */
function monthsOf(ob) {
  return ob && ob.monthlyContributions && Array.isArray(ob.monthlyContributions.months)
    ? ob.monthlyContributions.months
    : [];
}

/**
 * The amount to show as owed for an obligation: its arrears if any, else its
 * total. Both are 2dp strings from the server — returned as-is, no arithmetic.
 * @param {Object} obl
 * @return {string}
 */
function pickOwedString(obl) {
  return toMinor(obl.arrears) > 0
    ? String(obl.arrears)
    : String(obl.totalAmount || "0.00");
}

/**
 * Whether a loan status counts as active (money out, being repaid).
 * @param {string} status
 * @return {boolean}
 */
function isActiveLoan(status) {
  return status === "approved" || status === "disbursed";
}

/**
 * A short empty-state node.
 * @param {string} icon
 * @param {string} text
 * @return {HTMLElement}
 */
function buildEmptyState(icon, text) {
  // The first argument used to be an emoji. It is ignored now: the icon element stays empty and
  // the stylesheet draws one plain outline icon (design-system.css, .empty-state-icon).
  const wrap = document.createElement("div");
  wrap.className = "empty-state";

  const iconEl = document.createElement("div");
  iconEl.className = "empty-state-icon";
  iconEl.setAttribute("aria-hidden", "true");

  const textEl = document.createElement("p");
  textEl.className = "empty-state-text";
  textEl.textContent = text;

  wrap.appendChild(iconEl);
  wrap.appendChild(textEl);
  return wrap;
}

/**
 * A single detail line for the active-loans card.
 * @param {string} text
 * @return {HTMLElement}
 */
function makeLine(text) {
  const div = document.createElement("div");
  div.textContent = text;
  return div;
}

/**
 * A table row of cells (th/td) from an array of strings.
 * @param {Array<string>} values
 * @param {string} tag "th" or "td"
 * @return {HTMLElement}
 */
function makeRow(values, tag) {
  const tr = document.createElement("tr");
  for (const value of values) {
    const cell = document.createElement(tag);
    // Same set the cells use, so a header and its column always agree.
    if (MODAL_MONEY_LABELS.has(value)) {
      cell.className = "cell-right cell-nowrap";
    }
    cell.textContent = value;
    tr.appendChild(cell);
  }
  return tr;
}

/**
 * Modal table columns holding a figure. "Due" and "Paid" are excluded
 * deliberately — in these tables they are DATES, not amounts.
 */
const MODAL_MONEY_LABELS = new Set(["Amount", "Arrears", "Late penalty"]);

/**
 * A td with a data-label, built with textContent.
 * @param {string} value
 * @param {string} label
 * @param {string=} sortKey optional data-sort value
 * @return {HTMLElement}
 */
function makeCell(value, label, sortKey) {
  const td = document.createElement("td");
  td.setAttribute("data-label", label);
  if (sortKey) td.dataset.sort = sortKey;
  // Money columns line up on their decimals, same as every other table in the
  // app. This helper applied no alignment, so the arrears and upcoming-payment
  // modals rendered their figures left-aligned against right-aligned headers.
  if (MODAL_MONEY_LABELS.has(label)) {
    td.className = "cell-right cell-nowrap";
  }
  td.textContent = value;
  return td;
}

/**
 * "Overdue" / "Due today" / "Due in N days" text for an upcoming item.
 * @param {Object} item
 * @return {string}
 */
function daysText(item) {
  if (item.overdue) return `${Math.abs(item.days)} ${Math.abs(item.days) === 1 ? "day" : "days"} overdue`;
  if (item.days === 0) return "Due today";
  if (item.days === 1) return "Due tomorrow";
  return `Due in ${item.days} days`;
}

/**
 * Show a toast, matching the original pattern (never alert()).
 * @param {string} message
 * @param {string} type
 */
/* ── Contribution payment: modal → files.upload → payments.record ──────────── */

/**
 * Open the contribution-payment modal, pre-populating the group select with the
 * member's current group. `prefill` (optional, from a per-obligation Pay button)
 * can pre-select {paymentType, month, amount}.
 */
function openPaymentModal(prefill) {
  const modal = document.getElementById("paymentModal");
  const form = document.getElementById("paymentUploadForm");
  if (!modal) return;
  if (form) form.reset();

  const groupSelect = document.getElementById("paymentGroup");
  if (groupSelect && currentGroup && currentGroup.groupId) {
    groupSelect.replaceChildren();
    const opt = document.createElement("option");
    opt.value = currentGroup.groupId;
    opt.textContent = currentGroup.groupName || "Current group";
    groupSelect.appendChild(opt);
    groupSelect.value = currentGroup.groupId;
  }

  const typeSelect = document.getElementById("paymentType");
  const monthGroup = document.getElementById("paymentMonthGroup");
  const monthSelect = document.getElementById("paymentMonth");
  const amountInput = document.getElementById("paymentAmount");
  if (prefill && typeSelect) {
    if (prefill.paymentType) typeSelect.value = prefill.paymentType;
    if (monthGroup) {
      monthGroup.style.display =
        prefill.paymentType === "monthly_contribution" ? "block" : "none";
    }
    if (prefill.month && monthSelect) monthSelect.value = prefill.month;
    if (prefill.amount != null && amountInput) amountInput.value = prefill.amount;
  } else if (monthGroup) {
    monthGroup.style.display = "none";
  }

  updateAdvancedPaymentVisibility();
  updatePaymentDueInfo();
  refreshContributionQuickAmounts();
  renderPayTo(currentGroup && currentGroup.groupId);

  modal.classList.remove("hidden");
  modal.style.display = "flex";
}

/* ── "Pay to": the group's bank details, read-only (SECURITY_PLAN B6) ───────
   From groups.bankDetails (any member). Hidden when none are set or the read
   fails (S7: before the DB tables exist), so the upload itself never breaks.
   Server strings go in through textContent only. */
let payToTicket = 0;

async function renderPayTo(groupId) {
  const form = document.getElementById("paymentUploadForm");
  if (!form || !form.parentNode) return;
  let box = document.getElementById("paymentPayTo");
  if (!box) {
    box = document.createElement("div");
    box.id = "paymentPayTo";
    box.className = "form-group";
    form.parentNode.insertBefore(box, form);
  }
  box.style.display = "none";
  box.replaceChildren();
  if (!groupId) return;

  const ticket = ++payToTicket;
  let resp;
  try {
    resp = await apiGet("groups.bankDetails", { groupId });
  } catch (error) {
    return;
  }
  if (ticket !== payToTicket) return; // the modal was reopened meanwhile
  const d = resp && resp.details;
  if (!d) return;

  const title = document.createElement("div");
  title.className = "form-label";
  title.textContent = "Pay to";
  box.appendChild(title);
  if (d.bankName && d.accountNumber) {
    box.appendChild(payToLine([d.bankName, d.branch, d.accountName].filter(Boolean).join(", "), d.accountNumber));
  }
  if (d.mobileMoneyProvider && d.mobileMoneyNumber) {
    box.appendChild(payToLine([d.mobileMoneyProvider, d.mobileMoneyName].filter(Boolean).join(", "), d.mobileMoneyNumber));
  }
  if (d.notes) {
    const note = document.createElement("small");
    note.style.cssText = "display:block;margin-top:4px;color:var(--bn-ink-muted);font-size:var(--bn-text-xs);";
    note.textContent = d.notes;
    box.appendChild(note);
  }
  box.style.display = "";
}

function payToLine(label, number) {
  const row = document.createElement("div");
  row.style.cssText = "display:flex;align-items:center;flex-wrap:wrap;gap:8px;margin-top:4px;";
  const text = document.createElement("span");
  text.textContent = `${label}: `;
  const num = document.createElement("strong");
  num.textContent = number;
  text.appendChild(num);
  const copy = document.createElement("button");
  copy.type = "button";
  copy.className = "btn btn-secondary btn-sm";
  copy.textContent = "Copy";
  copy.setAttribute("aria-label", `Copy ${number}`);
  copy.addEventListener("click", () => copyPayTo(number, copy));
  row.append(text, copy);
  return row;
}

async function copyPayTo(value, button) {
  let ok = false;
  try {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(value);
      ok = true;
    }
  } catch (error) {
    ok = false;
  }
  if (!ok) {
    // Plain http has no clipboard API: fall back to a hidden textarea.
    const area = document.createElement("textarea");
    area.value = value;
    area.setAttribute("readonly", "");
    area.style.cssText = "position:fixed;top:0;left:0;opacity:0;";
    document.body.appendChild(area);
    area.select();
    try {
      ok = document.execCommand("copy");
    } catch (error) {
      ok = false;
    }
    area.remove();
  }
  button.textContent = ok ? "Copied" : "Copy failed";
  setTimeout(() => { button.textContent = "Copy"; }, 2000);
}

/**
 * Preset amounts for the contribution being recorded.
 *
 * A payment row is ONE type and ONE month, so the honest presets are that
 * obligation's own two server figures: what is still owed on it, and its full
 * amount. There is deliberately no "pay everything overdue" button — that would
 * span several obligations and could not be filed as a single payment, so the
 * server would reject the very figure the button suggested.
 *
 * Both values are read straight from payments.obligations. Nothing is computed.
 */
function refreshContributionQuickAmounts() {
  const container = document.getElementById("paymentQuickAmounts");
  const input = document.getElementById("paymentAmount");
  if (!container || !input) return;

  const data = window.__dashboardData;
  const ob = data && data.obligations;
  const type = document.getElementById("paymentType")?.value || "";
  const month = document.getElementById("paymentMonth")?.value || "";

  let row = null;
  if (ob) {
    if (type === "seed_money") row = ob.seedMoney;
    else if (type === "service_fee") row = ob.serviceFee;
    else if (type === "monthly_contribution") {
      row = monthsOf(ob).find((m) => String(m.month) === month) || null;
    }
  }

  // A month outside the cycle owes nothing: no amount to suggest.
  if (!row || (type === "monthly_contribution" && isOutOfCycleMonth(row))) {
    renderQuickAmounts(container, [], input);
    return;
  }

  const options = [];
  if (row.arrears !== undefined && toMinor(row.arrears) > 0) {
    options.push({
      key: "outstanding",
      label: "Amount still owed",
      description: "What remains unpaid on this obligation.",
      amount: row.arrears,
      dueDate: row.dueDate || null,
    });
  }
  if (row.totalAmount !== undefined && toMinor(row.totalAmount) > 0) {
    options.push({
      key: "full",
      label: "Full amount",
      description: "The whole amount for this obligation, ignoring anything already paid.",
      amount: row.totalAmount,
      dueDate: row.dueDate || null,
    });
  }

  renderQuickAmounts(container, options, input, "Another amount");
  renderSeedMoneyFirstNote(container, ob, type);
}

/**
 * Seed money comes FIRST in a village-banking cycle — it is the joining stake
 * that capitalises the box, and it is due before monthly contributions run and
 * before the group lends anything out. A member paying a monthly contribution
 * while their seed money is still short is paying out of order, and the group's
 * own eligibility rules already treat unpaid seed money as a bar to borrowing.
 *
 * This is a PROMPT, not a block: the server accepts the payment either way, and
 * pretending otherwise here would be the UI inventing a rule the ledger does not
 * enforce. It simply makes the ordering visible at the moment it matters.
 *
 * @param {HTMLElement} container the quick-amounts container to append to
 * @param {Object} ob payments.obligations response
 * @param {string} type the payment type being recorded
 */
function renderSeedMoneyFirstNote(container, ob, type) {
  if (!container || type === "seed_money") return;

  const seed = ob && ob.seedMoney;
  if (!seed || seed.configured === false) return;
  if (seed.arrears === undefined || toMinor(seed.arrears) <= 0) return;

  const note = document.createElement("p");
  note.className = "quick-amount-note";
  note.textContent =
    `Seed money of ${formatCurrency(seed.arrears)} is still outstanding. `
    + "Seed money is normally settled first — it is what capitalises the group.";
  container.appendChild(note);
}

function closePaymentModal() {
  const modal = document.getElementById("paymentModal");
  if (!modal) return;
  modal.classList.add("hidden");
  modal.style.display = "none";
}

/**
 * Advanced payment = paying a monthly contribution for a month whose due date
 * has NOT yet arrived (paying ahead). It is NOT valid for a payment that is
 * already due or overdue, so the "Advanced Payment" checkbox is shown ONLY when
 * the selected month is genuinely in the future; otherwise it is hidden and
 * force-unchecked (a due/overdue payment can never be an advance).
 */
function updateAdvancedPaymentVisibility() {
  const group = document.getElementById("advancedPaymentGroup");
  const checkbox = document.getElementById("isAdvancedPayment");
  if (!group) return;
  const type = document.getElementById("paymentType")?.value || "";
  const month = document.getElementById("paymentMonth")?.value || "";
  const show = type === "monthly_contribution" && isFutureContributionMonth(month);
  group.style.display = show ? "block" : "none";
  if (!show && checkbox) checkbox.checked = false;
}

/**
 * True only when the given month's monthly-contribution obligation has a due
 * date strictly in the future — the one case where paying it is an advance.
 */
function isFutureContributionMonth(month) {
  if (!month) return false;
  const data = window.__dashboardData;
  const months =
    data && data.obligations && data.obligations.monthlyContributions
      ? data.obligations.monthlyContributions.months || []
      : [];
  const obl = months.find((m) => m.month === month);
  // Paying ahead is for a later CYCLE month, never one the cycle leaves out.
  if (!obl || !isCycleMonth(obl)) return false;
  const due = parseServerDate(obl.dueDate);
  return due ? due > startOfToday() : false;
}

/**
 * Look up the obligation object matching the payment modal's current
 * type/month selection, reusing the same window.__dashboardData.obligations
 * shape read everywhere else in this file (no extra API call).
 * @param {Object} ob obligations payload
 * @param {string} type server paymentType enum (seed_money / monthly_contribution / service_fee)
 * @param {string} month month name, only relevant for monthly_contribution
 * @return {Object|null}
 */
function findObligationForPaymentModal(ob, type, month) {
  if (type === "seed_money") return ob.seedMoney || null;
  if (type === "service_fee") return ob.serviceFee || null;
  if (type === "monthly_contribution") {
    const months = (ob.monthlyContributions && ob.monthlyContributions.months) || [];
    return months.find((m) => m.month === month) || null;
  }
  return null;
}

/** Build one muted hint/status line for the payment-due-info panel. */
function buildDueInfoHint(text) {
  const hint = document.createElement("div");
  hint.className = "payment-due-hint";
  hint.textContent = text;
  return hint;
}

/** Build one labelled amount line for the payment-due-info panel. */
function buildDueInfoRow(text, className) {
  const row = document.createElement("div");
  row.className = className || "payment-due-row";
  row.textContent = text;
  return row;
}

/**
 * Populate #paymentDueInfo with what's due/paid/outstanding for the payment
 * modal's current type + month selection, straight from
 * window.__dashboardData.obligations (no new API call, no client money math
 * beyond the existing arrears+penalty minor-unit sum already used elsewhere in
 * this file). Also offers to prefill an empty #paymentAmount with the known
 * outstanding amount, without ever overwriting a value the user typed.
 */
function updatePaymentDueInfo() {
  const panel = document.getElementById("paymentDueInfo");
  if (!panel) return;
  panel.replaceChildren();

  const data = window.__dashboardData;
  const ob = data && data.obligations;
  if (!ob) return;

  const type = document.getElementById("paymentType")?.value || "";
  if (!type) return;
  const month = document.getElementById("paymentMonth")?.value || "";

  if (type === "monthly_contribution" && !month) {
    panel.appendChild(buildDueInfoHint("Select a month to see what's due"));
    return;
  }

  const obl = findObligationForPaymentModal(ob, type, month);
  const typeLabel =
    type === "seed_money"
      ? "seed money"
      : type === "service_fee"
        ? "service fee"
        : "monthly contribution";

  if (!obl || obl.configured === false) {
    panel.appendChild(buildDueInfoHint(`No ${typeLabel} due`));
    return;
  }

  // Outside the group's cycle: never owed, so no "Outstanding" figure.
  if (type === "monthly_contribution" && isOutOfCycleMonth(obl)) {
    panel.appendChild(buildDueInfoHint(`Not in cycle: ${month} is outside this group's cycle, so nothing is owed for it`));
    return;
  }

  panel.appendChild(buildDueInfoRow(`Amount due: ${formatCurrency(obl.totalAmount)}`));
  panel.appendChild(buildDueInfoRow(`Already paid: ${formatCurrency(obl.amountPaid)}`));
  panel.appendChild(
    buildDueInfoRow(
      `Outstanding: ${formatCurrency(obl.arrears)}`,
      "payment-due-row payment-due-outstanding",
    ),
  );

  const summary = ob.summary || {};
  // Read the server-computed total (arrears + accrued penalties) directly —
  // summary.totalOwed (cycle 123), no client-side money addition.
  panel.appendChild(
    buildDueInfoRow(
      `Total outstanding across all obligations: ${formatCurrency(summary.totalOwed)}`,
      "payment-due-hint",
    ),
  );

  const amountInput = document.getElementById("paymentAmount");
  const outstandingMinor = toMinor(obl.arrears);
  if (amountInput && !amountInput.value && outstandingMinor > 0) {
    amountInput.value = cleanAmount(obl.arrears);
  }
}

/**
 * Submit a contribution payment: upload the proof, then record the payment as a
 * PENDING claim for admin approval. No money math here — the member's entered
 * amount is sent as-is; the server owns everything else.
 */
async function handlePaymentSubmit(event) {
  event.preventDefault();

  const groupId =
    document.getElementById("paymentGroup")?.value ||
    (currentGroup && currentGroup.groupId) ||
    "";
  const paymentType = document.getElementById("paymentType")?.value || "";
  const month = document.getElementById("paymentMonth")?.value || "";
  const amount = document.getElementById("paymentAmount")?.value || "";
  const method = document.getElementById("paymentMethod")?.value || "";
  const notes = document.getElementById("paymentNotes")?.value || "";
  const isAdvance =
    document.getElementById("isAdvancedPayment")?.checked || false;
  const proofFile = document.getElementById("paymentProof")?.files?.[0] || null;

  if (!groupId) return showToast("No group selected.", "danger");
  if (!paymentType) return showToast("Please choose a payment type.", "danger");
  if (paymentType === "monthly_contribution" && !month) {
    return showToast("Please choose the month this contribution is for.", "danger");
  }
  if (!amount || Number(amount) <= 0) {
    return showToast("Please enter a valid amount.", "danger");
  }
  if (!method) return showToast("Please choose a payment method.", "danger");
  if (!proofFile) {
    return showToast("Please attach your proof of payment.", "danger");
  }

  const submitBtn = document.querySelector(
    "#paymentUploadForm button[type=submit]",
  );
  if (submitBtn) submitBtn.disabled = true;

  try {
    const proofUrl = await uploadProof(proofFile, groupId);

    const payload = {
      groupId,
      paymentType,
      amount,
      paymentMethod: method,
      proofOfPaymentImageUrl: proofUrl,
      proofOfPaymentFileName: proofFile.name,
      proofOfPaymentFileSize: proofFile.size,
    };
    if (paymentType === "monthly_contribution") {
      payload.month = month;
      payload.isAdvancedPayment = isAdvance;
    }
    if (notes.trim()) payload.notes = notes.trim();

    await apiPost("payments.record", payload);

    closePaymentModal();
    document.getElementById("paymentUploadForm")?.reset();
    showToast("Payment submitted — awaiting admin approval.", "success");

    if (currentGroup && currentGroup.groupId) {
      await loadDashboard(currentGroup.groupId);
    }
  } catch (error) {
    if (error instanceof ApiError && error.status === 401) {
      redirectToLogin();
      return;
    }
    const msg =
      error instanceof ApiError && error.message
        ? error.message
        : "Failed to submit payment. Please try again.";
    showToast(msg, "danger");
  } finally {
    if (submitBtn) submitBtn.disabled = false;
  }
}

/**
 * POST a proof file to files.upload (multipart) and return the stored URL.
 * Mirrors api.js: same-origin credentials, defensive JSON parse, ApiError out.
 * files.upload responds with the standard {ok, data:{url,...}} envelope, so the
 * url is read from body.data.url (with a flat-shape fallback for safety).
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
      body: form, // no Content-Type — the browser sets the multipart boundary
    });
  } catch (networkError) {
    throw new ApiError(
      "Unable to reach the server. Check your connection.",
      0,
      null,
    );
  }

  const raw = await response.text();
  let body = null;
  try {
    body = raw ? JSON.parse(raw) : null;
  } catch (parseError) {
    throw new ApiError("Unexpected server response", response.status, null);
  }

  if (!response.ok) {
    const message =
      (body && (body.message || body.error)) || "Upload failed.";
    throw new ApiError(message, response.status, body);
  }

  const url = (body && body.data && body.data.url) || (body && body.url);
  if (!url) {
    throw new ApiError(
      "Upload did not return a file URL.",
      response.status,
      body,
    );
  }
  return url;
}

/* ── Loan request: modal → loans.request ──────────────────────────────────── */

const LOAN_MONTHS = [
  "January", "February", "March", "April", "May", "June",
  "July", "August", "September", "October", "November", "December",
];

// Tracks whether the member's own loans.eligibility check passed for the
// group currently open in the loan-request modal. A UX guard only — the
// server re-checks eligibility on submit regardless of this flag.
let loanEligible = true;
let loanPreviewDebounceId = null;

/** Months offered in the loan form (loans.eligibility bookingMonths), kept for the deadline hint. */
let bookingMonths = [];

/**
 * Fill "Month you need the money" with the server's list ({value:"2027-02", label, deadline, late}). The server
 * refuses any month not in this list, so the form never offers one it would refuse. Keeps the member's pick when
 * it is still offered.
 * @param {Array<Object>} months
 */
function fillBookingMonths(months) {
  const select = document.getElementById("loanTargetMonth");
  if (!select || !Array.isArray(months) || months.length === 0) return;
  const keep = select.value;
  bookingMonths = months;
  select.replaceChildren();
  for (const m of months) {
    const o = document.createElement("option");
    o.value = m.value;
    o.textContent = m.label;
    select.appendChild(o);
  }
  if (keep && months.some((m) => m.value === keep)) select.value = keep;
  updateBookingHint();
}

/**
 * The line under the month picker: the booking deadline for the chosen month, and a plain note when it has
 * passed. Shown only; the admins decide on a late booking (owner 2026-12-09).
 */
function updateBookingHint() {
  const hint = document.getElementById("loanTargetMonthHint");
  const select = document.getElementById("loanTargetMonth");
  if (!hint || !select) return;
  const i = bookingMonths.findIndex((x) => x.value === select.value);
  const m = i >= 0 ? bookingMonths[i] : null;
  hint.style.color = "var(--bn-gray)";
  if (!m) {
    hint.textContent = "";
    return;
  }
  // The first month in the list is always this month; a later one is approved from its 1st.
  const from = i > 0 ? `Admins approve it from 1 ${m.label}.` : "";
  if (m.deadline && m.late) {
    hint.textContent = `The booking deadline for ${m.label} was ${formatDateTime(m.deadline)}. You can still book; the admins decide.`;
    hint.style.color = "var(--bn-warning)";
  } else if (m.deadline) {
    hint.textContent = `Book by ${formatDateTime(m.deadline)}. ${from}`.trim();
  } else {
    hint.textContent = from;
  }
}

/**
 * Open the loan-request modal, populating the group select with the member's
 * current group and the month select (filled properly once loans.eligibility
 * answers, see fillBookingMonths).
 */
async function openLoanModal() {
  const modal = document.getElementById("loanModal");
  const form = document.getElementById("loanRequestForm");
  if (!modal) return;
  if (form) form.reset();

  const groupSelect = document.getElementById("loanGroup");
  if (groupSelect && currentGroup && currentGroup.groupId) {
    groupSelect.replaceChildren();
    const opt = document.createElement("option");
    opt.value = currentGroup.groupId;
    opt.textContent = currentGroup.groupName || "Current group";
    groupSelect.appendChild(opt);
    groupSelect.value = currentGroup.groupId;
  }

  // Until loans.eligibility answers, only this month is offered (the server
  // always accepts it); fillBookingMonths() then puts in the server's list.
  const now = new Date();
  const thisMonth = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, "0")}`;
  fillBookingMonths([{ value: thisMonth, label: `${LOAN_MONTHS[now.getMonth()]} ${now.getFullYear()}`, deadline: null, late: false }]);

  resetLoanCalculationSummary();

  modal.classList.remove("hidden");
  modal.style.display = "flex";

  // Fresh figure on every open; never blocks the modal (no await on purpose).
  loadLoanGroupMoney();
  await loadLoanStanding();
}

/** payments.groupMoney availableToLend (server string) for the open loan modal, or null. */
let loanGroupAvailable = null;
/** Ignores an older groupMoney reply that lands after a newer one. */
let loanGroupMoneySeq = 0;

/**
 * SIMPLIFY_PLAN C12: "The group can lend up to MWK X right now" above the
 * amount, from payments.groupMoney (the same server figure as the admin Cash
 * left). Display only: the server's own loan rules decide on submit.
 */
async function loadLoanGroupMoney() {
  const line = document.getElementById("loanGroupMoneyLine");
  const groupId =
    document.getElementById("loanGroup")?.value ||
    (currentGroup && currentGroup.groupId) ||
    "";
  const seq = ++loanGroupMoneySeq;
  loanGroupAvailable = null;
  if (line) {
    line.hidden = true;
    line.textContent = "";
  }
  updateLoanOverPotWarning();
  if (!groupId) return;

  const data = await safeGet("payments.groupMoney", { groupId });
  if (seq !== loanGroupMoneySeq) return;
  if (!data || data.availableToLend == null) return;
  loanGroupAvailable = String(data.availableToLend);
  if (line) {
    line.textContent = `The group can lend up to ${formatCurrency(loanGroupAvailable)} right now`;
    line.hidden = false;
  }
  updateLoanOverPotWarning();
}

/**
 * Plain warning under the amount when it is above what the group holds now.
 * A comparison of two decimal strings in minor units, never a money sum; it
 * never blocks submit.
 */
function updateLoanOverPotWarning() {
  const warn = document.getElementById("loanAmountOverPot");
  if (!warn) return;
  const typed = String(document.getElementById("loanAmount")?.value || "").trim();
  warn.hidden = !(
    loanGroupAvailable !== null &&
    /^\d+(\.\d+)?$/.test(typed) &&
    toMinor(typed) > toMinor(loanGroupAvailable)
  );
}

/** Reset the calc-summary spans to their zero state (server-priced only). */
function resetLoanCalculationSummary() {
  const principalEl = document.getElementById("loanPrincipalDisplay");
  const interestEl = document.getElementById("loanInterestDisplay");
  const totalEl = document.getElementById("loanTotalDisplay");
  if (principalEl) principalEl.textContent = "MWK 0";
  if (interestEl) interestEl.textContent = "MWK 0";
  if (totalEl) totalEl.textContent = "MWK 0";
}

/**
 * Fetch the member's own loans.eligibility standing for the group open in the
 * modal and render it. Never throws out of the caller — a fetch hiccup should
 * not block the modal, since the server still enforces eligibility on submit.
 */
async function loadLoanStanding() {
  const panel = document.getElementById("loanStandingPanel");
  if (!panel) return;

  const groupId = currentGroup && currentGroup.groupId;
  loanEligible = true;
  setLoanSubmitDisabled(false);

  if (!groupId) {
    panel.replaceChildren();
    return;
  }

  panel.replaceChildren();
  const checking = document.createElement("p");
  checking.style.fontSize = "12px";
  checking.style.color = "var(--bn-gray)";
  checking.textContent = "Checking your standing…";
  panel.appendChild(checking);
  renderLoanLimitLine(null); // hidden until this open's answer arrives

  try {
    const elig = await apiGet("loans.eligibility", { groupId });
    renderLoanStanding(elig);
    renderLoanLimitLine(elig);
    if (elig && Array.isArray(elig.bookingMonths)) fillBookingMonths(elig.bookingMonths);
  } catch (error) {
    if (error instanceof ApiError && error.status === 401) {
      redirectToLogin();
      return;
    }
    panel.replaceChildren();
    renderLoanLimitLine(null); // never a stale limit from an earlier open
    const note = document.createElement("p");
    note.style.fontSize = "12px";
    note.style.color = "var(--bn-gray)";
    note.textContent = "Couldn't load standing.";
    panel.appendChild(note);
  }
}

/**
 * LIMITS_PLAN: "Your limit: MWK X per loan, N loans at once" above the amount, from loans.eligibility
 * (maxLoanAmount null = no limit per loan). The server applies the same limits on submit.
 * @param {Object} elig loans.eligibility response
 */
function renderLoanLimitLine(elig) {
  const line = document.getElementById("loanLimitLine");
  if (!line) return;
  if (!elig || elig.maxActiveLoans == null) {
    line.hidden = true;
    return;
  }
  const perLoan = elig.maxLoanAmount != null ? `${formatCurrency(elig.maxLoanAmount)} per loan` : "no limit per loan";
  const count = Number(elig.maxActiveLoans);
  line.textContent = `Your limit: ${perLoan}, ${count} ${count === 1 ? "loan" : "loans"} at once`;
  line.hidden = false;
}

/**
 * Reflect loan eligibility on the "Request Loan" quick action.
 *
 * UX ONLY. request_loan() re-checks eligibility server-side on every submit;
 * this never grants access, it only stops offering a form that cannot succeed.
 * @param {boolean} eligible
 * @param {Array<string>} reasons
 */
function applyLoanRequestAffordance(eligible, reasons) {
  const btn = document.getElementById("requestLoanBtn");
  if (!btn) return;

  const why = Array.isArray(reasons) && reasons.length
    ? reasons.join(" ")
    : "You cannot request a loan right now.";

  btn.classList.toggle("is-unavailable", !eligible);
  btn.setAttribute("aria-disabled", eligible ? "false" : "true");
  // title, not the disabled attribute: a disabled button is not focusable and
  // announces nothing, so a member using a keyboard or screen reader would get
  // no explanation at all. The click handler explains instead.
  btn.title = eligible ? "" : why;
}

/** Enable/disable the loan-request submit button. */
function setLoanSubmitDisabled(disabled) {
  const submitBtn = document.querySelector(
    "#loanRequestForm button[type=submit]",
  );
  if (submitBtn) submitBtn.disabled = disabled;
}

/**
 * Render the member's loan standing (active loans, arrears, penalties) into
 * #loanStandingPanel, and disable submit with reasons listed when ineligible.
 * Built with createElement/textContent only — no innerHTML in this file.
 */
function renderLoanStanding(elig) {
  const panel = document.getElementById("loanStandingPanel");
  if (!panel) return;
  panel.replaceChildren();

  const wrap = document.createElement("div");
  wrap.style.background = "var(--bn-gray-100)";
  wrap.style.padding = "var(--bn-space-4)";
  wrap.style.borderRadius = "var(--bn-radius-lg)";
  wrap.style.marginBottom = "var(--bn-space-4)";

  const heading = document.createElement("p");
  heading.style.fontWeight = "600";
  heading.style.marginBottom = "var(--bn-space-2)";
  heading.textContent = "Your standing";
  wrap.appendChild(heading);

  const activeLoanCount = Number(elig?.activeLoanCount || 0);
  const activeRow = document.createElement("div");
  activeRow.style.display = "flex";
  activeRow.style.justifyContent = "space-between";
  const activeLabel = document.createElement("span");
  activeLabel.style.color = "var(--bn-gray)";
  activeLabel.textContent = "Active loans:";
  const activeValue = document.createElement("span");
  activeValue.style.fontWeight = "600";
  activeValue.textContent = String(activeLoanCount);
  activeRow.appendChild(activeLabel);
  activeRow.appendChild(activeValue);
  wrap.appendChild(activeRow);

  if (activeLoanCount > 0 && Array.isArray(elig.activeLoans)) {
    const list = document.createElement("ul");
    list.style.margin = "var(--bn-space-2) 0";
    list.style.paddingLeft = "18px";
    list.style.fontSize = "12px";
    for (const loan of elig.activeLoans) {
      const li = document.createElement("li");
      // All-in owed today (server `totalOwed`); the stored balance plus the
      // server's reason only when it could not be worked out.
      const owed = loan.totalOwed != null ? loan.totalOwed : loan.remainingBalance;
      li.textContent =
        `${loan.loanNumber} — balance ${formatCurrency(owed)} ` +
        `(${loan.status})` +
        (loan.totalOwed == null && loan.totalOwedError ? ` ${loan.totalOwedError}` : "");
      list.appendChild(li);
    }
    wrap.appendChild(list);
  }

  const arrearsRow = document.createElement("div");
  arrearsRow.style.display = "flex";
  arrearsRow.style.justifyContent = "space-between";
  const arrearsLabel = document.createElement("span");
  arrearsLabel.style.color = "var(--bn-gray)";
  arrearsLabel.textContent = "Outstanding arrears:";
  const arrearsValue = document.createElement("span");
  arrearsValue.style.fontWeight = "600";
  arrearsValue.textContent = elig?.arrears != null ? formatCurrency(elig.arrears) : "MWK 0";
  arrearsRow.appendChild(arrearsLabel);
  arrearsRow.appendChild(arrearsValue);
  wrap.appendChild(arrearsRow);

  const penaltiesRow = document.createElement("div");
  penaltiesRow.style.display = "flex";
  penaltiesRow.style.justifyContent = "space-between";
  const penaltiesLabel = document.createElement("span");
  penaltiesLabel.style.color = "var(--bn-gray)";
  penaltiesLabel.textContent = "Penalties:";
  const penaltiesValue = document.createElement("span");
  penaltiesValue.style.fontWeight = "600";
  penaltiesValue.textContent = elig?.penalties != null ? formatCurrency(elig.penalties) : "MWK 0";
  penaltiesRow.appendChild(penaltiesLabel);
  penaltiesRow.appendChild(penaltiesValue);
  wrap.appendChild(penaltiesRow);

  panel.appendChild(wrap);

  if (!elig?.eligible) {
    const warning = document.createElement("div");
    warning.style.background = "var(--bn-danger)";
    warning.style.opacity = "0.9";
    warning.style.color = "#fff";
    warning.style.padding = "var(--bn-space-3)";
    warning.style.borderRadius = "var(--bn-radius-lg)";
    warning.style.marginBottom = "var(--bn-space-4)";
    warning.style.fontSize = "13px";

    const reasons = Array.isArray(elig?.reasons) ? elig.reasons : [];
    if (reasons.length === 0) {
      warning.textContent = "You are not eligible for a new loan right now.";
    } else {
      const list = document.createElement("ul");
      list.style.margin = "0";
      list.style.paddingLeft = "18px";
      for (const reason of reasons) {
        const li = document.createElement("li");
        li.textContent = reason;
        list.appendChild(li);
      }
      warning.appendChild(list);
    }
    panel.appendChild(warning);

    loanEligible = false;
    setLoanSubmitDisabled(true);
  } else {
    loanEligible = true;
    setLoanSubmitDisabled(false);
  }
}

/**
 * Debounced server-priced loan preview. No client-side interest math — the
 * principal/period the member is typing are sent to loans.eligibility, which
 * returns a formatted schedule preview; the calc-summary spans just display
 * the server's strings.
 */
function updateLoanPreview() {
  if (loanPreviewDebounceId) clearTimeout(loanPreviewDebounceId);
  loanPreviewDebounceId = setTimeout(fetchLoanPreview, 400);
}

async function fetchLoanPreview() {
  const groupId =
    document.getElementById("loanGroup")?.value ||
    (currentGroup && currentGroup.groupId) ||
    "";
  const principalAmount = document.getElementById("loanAmount")?.value || "";
  const repaymentPeriod =
    document.getElementById("loanRepaymentPeriod")?.value || "";

  if (!groupId || !principalAmount || Number(principalAmount) <= 0 ||
      !repaymentPeriod) {
    resetLoanCalculationSummary();
    return;
  }

  try {
    const elig = await apiGet("loans.eligibility", {
      groupId,
      principal: principalAmount,
      repaymentPeriod,
    });
    const preview = elig?.preview;
    const principalEl = document.getElementById("loanPrincipalDisplay");
    const interestEl = document.getElementById("loanInterestDisplay");
    const totalEl = document.getElementById("loanTotalDisplay");

    if (preview) {
      if (principalEl) {
        principalEl.textContent =
          preview.principal ?? formatCurrency(Number(principalAmount));
      }
      if (interestEl) {
        interestEl.textContent =
          preview.totalInterest != null ? formatCurrency(preview.totalInterest) : "MWK 0";
      }
      if (totalEl) {
        totalEl.textContent =
          preview.totalRepayment != null ? formatCurrency(preview.totalRepayment) : "MWK 0";
      }
    } else {
      resetLoanCalculationSummary();
    }
  } catch (error) {
    if (error instanceof ApiError && error.status === 401) {
      redirectToLogin();
      return;
    }
    resetLoanCalculationSummary();
  }
}

function closeLoanModal() {
  const modal = document.getElementById("loanModal");
  if (!modal) return;
  modal.classList.add("hidden");
  modal.style.display = "none";
}

/**
 * Submit a loan request. No money math here — the member's requested principal +
 * period go to the server, which prices, schedules and (on approval) disburses.
 */
async function handleLoanSubmit(event) {
  event.preventDefault();

  if (loanEligible === false) {
    return showToast(
      "You are not currently eligible for a new loan.",
      "danger",
    );
  }

  const groupId =
    document.getElementById("loanGroup")?.value ||
    (currentGroup && currentGroup.groupId) ||
    "";
  const principalAmount = document.getElementById("loanAmount")?.value || "";
  const repaymentPeriod =
    document.getElementById("loanRepaymentPeriod")?.value || "";
  const purposeSel = document.getElementById("loanPurpose")?.value || "";
  const description = document.getElementById("loanDescription")?.value || "";

  if (!groupId) return showToast("No group selected.", "danger");
  if (!principalAmount || Number(principalAmount) <= 0) {
    return showToast("Please enter a valid loan amount.", "danger");
  }
  if (!repaymentPeriod) {
    return showToast("Please choose a repayment period.", "danger");
  }
  if (!purposeSel) return showToast("Please choose a loan purpose.", "danger");

  const purpose = description.trim()
    ? `${purposeSel} - ${description.trim()}`
    : purposeSel;

  const submitBtn = document.querySelector(
    "#loanRequestForm button[type=submit]",
  );
  if (submitBtn) submitBtn.disabled = true;

  try {
    const gv = (id) => (document.getElementById(id)?.value || "").trim();

    await apiPost("loans.request", {
      groupId,
      principalAmount,
      repaymentPeriod: Number(repaymentPeriod),
      purpose,
      // The month the member needs the money ("2027-02"); the server checks it against its own list.
      targetMonth: document.getElementById("loanTargetMonth")?.value || "",
      // Sent always; the server ignores empty ones and enforces the group's own
      // policy. Client-side "is this required" is UX only — see
      // renderGuarantorFields().
      guarantorName: gv("loanGuarantorName"),
      guarantorPhone: gv("loanGuarantorPhone"),
      guarantorRelationship: gv("loanGuarantorRelationship"),
      guarantor2Name: gv("loanGuarantor2Name"),
      guarantor2Phone: gv("loanGuarantor2Phone"),
      guarantor2Relationship: gv("loanGuarantor2Relationship"),
      // The chosen purpose IS the loan's type — sent as its own field so the
      // server can store it on loans.loanType and lending can be reported by
      // type. The server re-validates it against its own allowlist.
      loanType: purpose,
    });

    closeLoanModal();
    document.getElementById("loanRequestForm")?.reset();
    showToast("Loan booking sent. The group can see it under Loans in the group; the admins approve it when the month starts.", "success");

    if (currentGroup && currentGroup.groupId) {
      await loadDashboard(currentGroup.groupId);
    }
  } catch (error) {
    if (error instanceof ApiError && error.status === 401) {
      redirectToLogin();
      return;
    }
    const msg =
      error instanceof ApiError && error.message
        ? error.message
        : "Failed to submit loan request. Please try again.";
    showToast(msg, "danger");
  } finally {
    if (submitBtn) submitBtn.disabled = false;
  }
}

function showToast(message, type = "info") {
  const container = document.getElementById("toastContainer");
  if (!container) return;

  const toast = document.createElement("div");
  toast.className = `toast toast-${type}`;

  const span = document.createElement("span");
  span.className = "toast-content toast-message";
  span.textContent = message;
  const close = document.createElement("button");
  close.className = "toast-close";
  close.textContent = "×";
  close.setAttribute("aria-label", "Dismiss notification");
  close.addEventListener("click", () => toast.remove());

  toast.appendChild(span);
  toast.appendChild(close);
  container.appendChild(toast);

  setTimeout(() => toast.classList.add("show"), 10);
  setTimeout(() => {
    toast.classList.remove("show");
    setTimeout(() => toast.remove(), 300);
  }, 4000);
}

/* ---- money (integer minor units — never float) ---- */

/**
 * Parse a 2dp money string into integer minor units. No float arithmetic.
 * @param {*} value e.g. "1234.56"
 * @return {number} minor units (e.g. 123456)
 */
function toMinor(value) {
  const s = String(value == null ? "0" : value).trim();
  if (s === "") return 0;
  const neg = s.startsWith("-");
  const body = neg ? s.slice(1) : s;
  const [intPart, fracRaw = ""] = body.split(".");
  const frac = (fracRaw + "00").slice(0, 2);
  const cents =
    (parseInt(intPart || "0", 10) || 0) * 100 + (parseInt(frac || "0", 10) || 0);
  return neg ? -cents : cents;
}

/**
 * Render integer minor units back to a canonical 2dp string.
 * @param {number} cents
 * @return {string}
 */
function fromMinor(cents) {
  const neg = cents < 0;
  const abs = Math.abs(cents);
  const whole = Math.floor(abs / 100);
  const frac = String(abs % 100).padStart(2, "0");
  return `${neg ? "-" : ""}${whole}.${frac}`;
}

/* ---- dates ---- */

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
 * Whole calendar days from today to a server date ("Y-m-d", optional time):
 * 0 = today, negative = past. Counted on the date itself, so a "Y-m-d" read as
 * UTC midnight cannot add a day in a time zone ahead of UTC. Null if unreadable.
 * @param {*} value
 * @return {?number}
 */
function calendarDaysUntil(value) {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value || "").trim());
  if (!m) return null;
  const day = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
  return Math.round((day - startOfToday()) / 86400000);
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
 * "15 Jul 2026" style date.
 * @param {Date} date
 * @return {string}
 */
function formatDate(date) {
  // One app date format ("5 Nov 2026"), the same as the rest of the app.
  return `${date.getDate()} ${["Jan","Feb","Mar","Apr","May","Jun","Jul","Aug","Sep","Oct","Nov","Dec"][date.getMonth()]} ${date.getFullYear()}`;
}

/**
 * Relative "time ago" for a notification timestamp.
 * @param {?Date} date
 * @return {string}
 */
function timeAgo(date) {
  if (!date) return "";
  const diffMs = Date.now() - date.getTime();
  const mins = Math.floor(diffMs / 60000);
  const hours = Math.floor(diffMs / 3600000);
  const days = Math.floor(diffMs / 86400000);
  if (mins < 1) return "Just now";
  if (mins < 60) return `${mins}m ago`;
  if (hours < 24) return `${hours}h ago`;
  if (days < 7) return `${days}d ago`;
  return formatDate(date);
}

/**
 * An empty obligations shape, so a failed load renders zeros not a crash.
 * @return {Object}
 */
function emptyObligations() {
  return {
    year: new Date().getFullYear(),
    seedMoney: null,
    monthlyContributions: { months: [] },
    serviceFee: null,
  };
}

/* ── J13: repay a loan from the dashboard ────────────────────────────────────
   The Loans hero card used to navigate to loan_payments.html. It now opens this
   modal, so a member can pay without leaving the dashboard.

   MONEY RULES OBSERVED:
   - Preset amounts and upcoming instalments come from repayments.balance, which
     computes them against the SAME schedule and penalty that repayments.record
     allocates against. A preset can therefore never be rejected by the endpoint
     it was built for, and NOTHING is calculated here. (That is also why "next
     instalment" already includes any outstanding penalty — section 6: a preset
     omitting it would not actually clear the instalment.)
   - Proof of payment is REQUIRED, matching every other member-initiated payment
     path in this app. The server does not enforce it, the app's policy does, and
     a shortcut that quietly dropped it would be a weaker route to the same
     endpoint.
   - Only the member's OWN loans are listed. repayments.record 403s on paying
     someone else's loan, and an ADMIN viewing this page gets the whole group's
     rows from loans.list — so this filter is what stops an admin being offered a
     member's loan as though it were their own.
──────────────────────────────────────────────────────────────────────────── */

/** Loans currently offered in the repayment modal, in render order. */
let loanRepayChoices = [];

/** Open the loan repayment modal. */
function openLoanRepayModal() {
  const modal = document.getElementById("loanRepayModal");
  const body = document.getElementById("loanRepayBody");
  if (!modal || !body) return;

  const data = window.__dashboardData || {};
  const myUid = currentUser && (currentUser.uid || currentUser.userId);
  const active = (Array.isArray(data.loans) ? data.loans : []).filter(
    (l) => isActiveLoan(l.status) && (!myUid || String(l.borrowerId) === String(myUid)),
  );
  loanRepayChoices = active;

  modal.classList.remove("hidden");
  body.replaceChildren();

  if (!active.length) {
    const p = document.createElement("p");
    p.className = "empty-state-text";
    p.textContent = "You have no active loans to repay.";
    body.appendChild(p);
    return;
  }

  const inputCss =
    "width:100%; padding:var(--bn-space-3); border:1px solid var(--bn-gray-300); " +
    "border-radius:var(--bn-radius-md); font-family:var(--bn-font-sans); " +
    "font-size:var(--bn-text-base); min-height:44px;";
  const labelCss =
    "display:block; font-size:var(--bn-text-sm); font-weight:600; " +
    "margin-bottom:var(--bn-space-2); color:var(--bn-gray-700);";

  const field = (labelText, control) => {
    const wrap = document.createElement("div");
    wrap.style.cssText = "margin-bottom: var(--bn-space-4);";
    const l = document.createElement("label");
    l.textContent = labelText;
    l.style.cssText = labelCss;
    if (control.id) l.setAttribute("for", control.id);
    wrap.append(l, control);
    return wrap;
  };

  const select = document.createElement("select");
  select.id = "loanRepaySelect";
  select.style.cssText = inputCss;
  active.forEach((l, i) => {
    const opt = document.createElement("option");
    opt.value = String(i);
    // All-in owed today (server `totalOwed`); stored balance only if absent.
    const bal = l.totalOwed != null ? l.totalOwed
      : (l.remainingBalance != null ? l.remainingBalance : l.totalRepayment);
    opt.textContent = `Loan ${l.loanNumber || i + 1} — ${formatCurrency(bal || "0.00")} outstanding`;
    select.appendChild(opt);
  });
  body.appendChild(field("Which loan?", select));

  const presets = document.createElement("div");
  presets.id = "loanRepayPresets";
  presets.style.cssText =
    "display:flex; flex-wrap:wrap; gap:var(--bn-space-2); margin-bottom:var(--bn-space-4);";
  body.appendChild(presets);

  const amount = document.createElement("input");
  amount.id = "loanRepayAmount";
  amount.type = "number";
  amount.min = "0";
  amount.step = "0.01";
  amount.style.cssText = inputCss;
  body.appendChild(field("Amount you are paying", amount));

  const upcoming = document.createElement("div");
  upcoming.id = "loanRepayUpcoming";
  upcoming.style.cssText =
    "font-size:var(--bn-text-sm); color:var(--bn-gray); margin-bottom:var(--bn-space-4);";
  body.appendChild(upcoming);

  const method = document.createElement("select");
  method.id = "loanRepayMethod";
  method.style.cssText = inputCss;
  [
    ["cash", "Cash"],
    ["bank_transfer", "Bank transfer"],
    ["mobile_money", "Mobile money"],
  ].forEach(([v, t]) => {
    const o = document.createElement("option");
    o.value = v;
    o.textContent = t;
    method.appendChild(o);
  });
  body.appendChild(field("How did you pay?", method));

  const proof = document.createElement("input");
  proof.id = "loanRepayProof";
  proof.type = "file";
  proof.accept = "image/*,application/pdf";
  proof.style.cssText = inputCss;
  body.appendChild(field("Proof of payment (required)", proof));

  const notes = document.createElement("input");
  notes.id = "loanRepayNotes";
  notes.type = "text";
  notes.placeholder = "Optional reference or note";
  notes.style.cssText = inputCss;
  body.appendChild(field("Note (optional)", notes));

  const hint = document.createElement("p");
  hint.style.cssText =
    "font-size:var(--bn-text-sm); color:var(--bn-gray); margin-bottom:var(--bn-space-4);";
  hint.textContent =
    "Your payment is submitted for approval. The group splits it across penalty, interest and principal.";
  body.appendChild(hint);

  const submit = document.createElement("button");
  submit.id = "loanRepaySubmit";
  submit.className = "btn btn-primary";
  submit.style.cssText = "width:100%; min-height:44px;";
  submit.textContent = "Submit repayment";
  submit.addEventListener("click", submitLoanRepayment);
  body.appendChild(submit);

  select.addEventListener("change", () => loadLoanRepayPresets());
  loadLoanRepayPresets();
}

/**
 * Pull the server's preset amounts and upcoming instalments for the selected
 * loan. A failure leaves the amount field usable — it never guesses a figure.
 */
async function loadLoanRepayPresets() {
  const select = document.getElementById("loanRepaySelect");
  const presets = document.getElementById("loanRepayPresets");
  const amount = document.getElementById("loanRepayAmount");
  const upcoming = document.getElementById("loanRepayUpcoming");
  if (!select || !presets || !amount) return;

  const loan = loanRepayChoices[Number(select.value) || 0];
  if (!loan) return;
  presets.replaceChildren();
  if (upcoming) upcoming.textContent = "";
  amount.value = "";

  let data = null;
  try {
    data = await apiGet("repayments.balance", { loanId: loan.loanId });
  } catch (error) {
    if (error instanceof ApiError && error.status === 401) {
      redirectToLogin();
      return;
    }
    return;
  }

  for (const q of Array.isArray(data.quickAmounts) ? data.quickAmounts : []) {
    const btn = document.createElement("button");
    btn.type = "button";
    btn.className = "btn btn-secondary";
    btn.style.cssText = "min-height:44px; font-size:var(--bn-text-sm);";
    btn.textContent = `${q.label} — ${formatCurrency(q.amount)}`;
    if (q.description) btn.title = q.description;
    btn.addEventListener("click", () => {
      amount.value = String(q.amount);
    });
    presets.appendChild(btn);
    // Default to the first preset (the next instalment) so the common case is
    // one tap — still editable for a part payment.
    if (!amount.value) amount.value = String(q.amount);
  }

  const next = (Array.isArray(data.upcoming) ? data.upcoming : [])[0];
  if (next && upcoming) {
    const due = String(next.dueDate || "").slice(0, 10);
    upcoming.textContent = next.overdue
      ? `Next instalment ${formatCurrency(next.amount)} was due ${due} — overdue`
      : `Next instalment ${formatCurrency(next.amount)} due ${due}`;
  }
}

/** File the repayment. The server computes the split; nothing is derived here. */
async function submitLoanRepayment() {
  const select = document.getElementById("loanRepaySelect");
  const amountEl = document.getElementById("loanRepayAmount");
  const methodEl = document.getElementById("loanRepayMethod");
  const proofEl = document.getElementById("loanRepayProof");
  const notesEl = document.getElementById("loanRepayNotes");
  const submit = document.getElementById("loanRepaySubmit");
  if (!select || !amountEl || !submit) return;

  const loan = loanRepayChoices[Number(select.value) || 0];
  const raw = String(amountEl.value || "").trim();
  const proofFile = proofEl && proofEl.files ? proofEl.files[0] : null;

  if (!loan) return;
  if (!raw || !(Number(raw) > 0)) {
    showToast("Enter the amount you are paying.", "error");
    amountEl.focus();
    return;
  }
  if (!proofFile) {
    showToast("Attach a proof of payment (photo or PDF of the receipt).", "error");
    return;
  }

  submit.disabled = true;
  submit.textContent = "Submitting…";
  try {
    const groupId = getSelectedGroupId();
    const proofUrl = await uploadProof(proofFile, groupId);
    await apiPost("repayments.record", {
      loanId: loan.loanId,
      amount: raw,
      paymentMethod: String(methodEl.value || "cash"),
      notes: String((notesEl && notesEl.value) || "").trim() || undefined,
      proofOfPaymentImageUrl: proofUrl,
    });
    closeLoanRepayModal();
    showToast("Repayment submitted — awaiting admin approval.", "success");
    await loadDashboard(groupId);
  } catch (error) {
    submit.disabled = false;
    submit.textContent = "Submit repayment";
    if (error instanceof ApiError && error.status === 401) {
      redirectToLogin();
      return;
    }
    showToast(
      error instanceof ApiError && error.message
        ? error.message
        : "Could not submit that repayment.",
      "error",
    );
  }
}

/** Close the loan repayment modal. */
function closeLoanRepayModal() {
  document.getElementById("loanRepayModal")?.classList.add("hidden");
  loanRepayChoices = [];
}

/**
 * Show the guarantor fields only when this group actually uses them, and only
 * as many as it allows.
 *
 * Most groups do not require a guarantor (the owner's rule: "not all groups
 * need a guarantor"), and an unexplained empty field invites a member to think
 * something is missing. The policy comes from loans.eligibility, which reads
 * the SAME loan_guarantor_policy() the server's refusal uses — so the form can
 * never ask for something the server would reject, or omit something it demands.
 *
 * This is presentation only. The server re-checks every request.
 *
 * @param {{required:boolean, min:number, max:number}|undefined} policy
 */
function renderGuarantorFields(policy) {
  const section = document.getElementById("loanGuarantorSection");
  const heading = document.getElementById("loanGuarantorHeading");
  const hint = document.getElementById("loanGuarantorHint");
  const second = document.getElementById("loanGuarantor2Fields");
  if (!section) return;

  // Shown only when this group REQUIRES a guarantor. No policy (older server,
  // or the read failed) hides it too: guessing would either ask for something
  // unnecessary or imply something optional is mandatory.
  if (!policy || policy.required !== true) {
    section.hidden = true;
    return;
  }

  section.hidden = false;
  const min = Number(policy.min) || 0;
  const max = Number(policy.max) || 1;

  if (heading) {
    heading.textContent = min > 1 ? `Guarantors (${min} required)` : "Guarantor (required)";
  }
  if (hint) {
    hint.textContent = max > min
      ? `This group requires ${min}. You may add up to ${max}.`
      : `This group requires ${min} guarantor${min === 1 ? "" : "s"} on every loan.`;
  }

  // The second set appears only when the group allows two.
  if (second) second.hidden = max < 2;

  const nameField = document.getElementById("loanGuarantorName");
  if (nameField) nameField.required = min >= 1;
  const name2 = document.getElementById("loanGuarantor2Name");
  if (name2) name2.required = min >= 2;
}

/**
 * Mark which hero tiles the month filter does NOT re-scope.
 *
 * Contributed and Awaiting Approval are period figures and move with the
 * filter. Arrears, Next Payment, Loans and Borrowing Power are positions as of
 * today: narrowing "what I owe" to January would invent a historical balance
 * the group never recorded. The filter previously moved two tiles in silence
 * while the rest sat unchanged and unexplained, which reads as a broken filter
 * rather than a deliberate distinction.
 *
 * @param {string} scope month name, or "all"
 */
function applyScopeNoteToBalances(scope) {
  /* SAID ONCE, BESIDE THE FILTER — not repeated on every tile.
     The first version put this sentence on all four balance cards, which put
     the same words on screen four times in one glance: that is noise, and it
     buried the figures it was meant to qualify. One line under the control
     that causes the behaviour is where it belongs. */
  // AFTER the filter pill, not inside it — .hero-month-filter is an
  // inline-flex pill, so a paragraph appended into it would land between the
  // label and the select and break the control.
  const pill = document.getElementById("dashboardMonthFilter")?.closest(".dash-filter");
  if (!pill || !pill.parentElement) return;

  let el = pill.parentElement.querySelector(":scope > .dash-scope-note");
  if (scope === "all") {
    if (el) el.remove();
    return;
  }
  if (!el) {
    el = document.createElement("p");
    el.className = "dash-scope-note";
    pill.insertAdjacentElement("afterend", el);
  }
  el.textContent = `Showing ${scope} contributions. What you owe and your loans `
    + "are always today's position.";
}
