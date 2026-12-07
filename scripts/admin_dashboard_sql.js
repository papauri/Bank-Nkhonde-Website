/**
 * admin_dashboard_sql.js — SQL/API port of the LIVE admin dashboard
 * (scripts/admin_dashboard.js). This is the admin's home: group-wide money
 * (collections, active loans, pending approvals, arrears) and the admin actions
 * gated behind it.
 *
 * PATTERN (copied from scripts/user_dashboard_sql.js / select_group_sql.js):
 *   1. import ONLY from ./api.js — no firebaseConfig, no onAuthStateChanged.
 *   2. await requireSession() first; it redirects to login on 401 and never
 *      resolves, so nothing below runs against a dead session.
 *   3. apiGet/apiPost for data, catching ApiError and branching on err.status.
 *   4. Logout calls logout() from api.js, not Firebase signOut.
 *
 * ROLE / GATING: the admin dashboard is an admin surface. Client role is UX ONLY
 * — the server re-checks every call. If the caller is only a plain member of the
 * selected group (either the client role says so, or an admin endpoint returns
 * 403), we bounce to user_dashboard.html (an admin page a member reached by URL).
 *
 * MONEY: the API returns money as canonical 2dp strings (integer minor units on
 * the server). This file NEVER does float arithmetic on money — every sum is done
 * in integer minor units (toMinor / fromMinor) and every amount reaches the DOM
 * via textContent. The server is the source of truth; nothing here re-rounds it.
 *
 * SECURITY: every server string (member names, loan purposes, group names,
 * amounts) is placed with createElement + textContent. The only innerHTML in this
 * file builds the SVG pie charts, which contain ZERO server-authored strings —
 * only computed numbers and hard-coded labels/colours.
 *
 * SCOPE: this is a READ/DISPLAY port. The four stat cards are derived from two
 * list calls (payments.list + loans.list) in integer minor units — no per-member
 * N+1 fetch. Inline "Approve"/"Reject" affordances navigate to the dedicated
 * management pages (manage_loans.html / manage_payments.html), where the money
 * write flow lives; this port does not re-implement money-moving writes. The
 * Firebase original's live-search and notifications widgets are separate Firebase
 * modules and are not re-wired here (named in the report).
 */

// apiPost added for J13: the dashboard can now ACT (approve/reject a pending
// payment claim), not just display. It was read-only before, which is why every
// stat-modal button was a link to a management page.
import { requireSession, apiGet, apiPost, logout, ApiError, redirectToLogin } from "./api.js";
import { formatCurrency } from "./utils_financial.js";
import { cycleMonths } from "./obligation_months.js";
import { attachCardInfo, infoContent, closeInfoPanel } from "./card_info.js";

// Admin-equivalent roles: who may see the admin dashboard for a group.
const ADMIN_ROLES = ["admin", "senior_admin", "treasurer"];

const MONTHS = [
  "January", "February", "March", "April", "May", "June",
  "July", "August", "September", "October", "November", "December",
];

// Module state.
let currentUser = null;
let adminGroups = [];
let currentGroup = null;
let memberNameById = new Map();
// Cached loaded data for the selected group, so modals render without refetch.
let groupData = { payments: [], loans: [], members: [], summary: null };

/**
 * Router-compatible entry point. Body is identical to the former
 * DOMContentLoaded handler; the SPA router (scripts/spa-router.js) calls this
 * directly after every content swap, and the guarded bootstrap below covers
 * a normal hard page load.
 * @return {Promise<void>}
 */
export async function init() {
  setupEventListeners();
  updateCurrentDate();
  await loadDashboard();
}

if (!window.__bnSpa) {
  document.addEventListener("DOMContentLoaded", () => {
    init();
  });
}

/* ------------------------------------------------------------------ *
 * Entry point + group resolution
 * ------------------------------------------------------------------ */

/**
 * Gate on the session, resolve the admin group list, then load the selected one.
 */
async function loadDashboard() {
  showSpinner(true);
  currentUser = await requireSession();
  renderIdentity(currentUser);

  let groups = [];
  try {
    const data = await apiGet("groups.mine");
    groups = Array.isArray(data && data.groups) ? data.groups : [];
  } catch (error) {
    handleSessionError(error);
    showToast("Error loading dashboard.", "danger");
    showSpinner(false);
    return;
  }

  // Only groups where this caller is admin-equivalent belong on this dashboard.
  adminGroups = groups.filter((g) =>
    ADMIN_ROLES.includes(typeof g.myRole === "string" ? g.myRole : "member"),
  );

  updateMobileNavUserView();

  if (adminGroups.length === 0) {
    hideGroupSelectionOverlay();
    showSpinner(false);
    return;
  }

  // Resolve the selected group from URL / nav-state (selectedGroupId is nav
  // state, not identity — the session cookie is the only identity).
  const urlParams = new URLSearchParams(window.location.search);
  const urlGroupId = urlParams.get("groupId");
  let selectedGroupId =
    urlGroupId || getSelectedGroupId() || null;

  if (selectedGroupId && !adminGroups.find((g) => g.groupId === selectedGroupId)) {
    // Stored group is not one this caller admins — drop it.
    selectedGroupId = null;
  }

  if (!selectedGroupId) {
    // Auto-select the first admin group, matching the original's behaviour.
    selectedGroupId = adminGroups[0].groupId;
  }

  saveSelectedGroupId(selectedGroupId);
  currentGroup = adminGroups.find((g) => g.groupId === selectedGroupId) || null;

  hideGroupSelectionOverlay();
  updateURLWithGroup(selectedGroupId);
  updateTopbarGroupName();

  await loadDashboardAfterGroupSelection();
  showSpinner(false);
}

/**
 * Load and render every section for the currently selected group.
 */
async function loadDashboardAfterGroupSelection() {
  if (!currentGroup || !currentGroup.groupId) return;
  const groupId = currentGroup.groupId;

  const failedSections = [];
  const [payments, loans, members, groupArrears] = await Promise.all([
    safeGet("payments.list", { groupId }, "payments", failedSections),
    safeGet("loans.list", { groupId }, "loans", failedSections),
    safeGet("members.list", { groupId }, "members", failedSections),
    safeGet("payments.groupArrears", { groupId }, "arrears", failedSections),
  ]);

  // A 403 on an admin endpoint means a plain member reached this page by URL.
  if (payments === FORBIDDEN || loans === FORBIDDEN || members === FORBIDDEN) {
    window.location.href = "user_dashboard.html";
    return;
  }

  groupData.payments =
    payments && Array.isArray(payments.payments) ? payments.payments : [];
  groupData.summary =
    payments && payments.summary && typeof payments.summary === "object"
      ? payments.summary
      : null;
  // Group-wide arrears derived from OBLIGATIONS (unpaid seed/monthly/service +
  // penalties across all active members), not just recorded payment rows — so
  // an obligation a member never recorded is still counted. Server-computed.
  groupData.groupArrears =
    groupArrears && groupArrears.totalArrears != null ? groupArrears : null;
  groupData.loans = loans && Array.isArray(loans.loans) ? loans.loans : [];
  // Server-computed loan money (activePrincipal / activeBalance / issuedPrincipal),
  // so the Active Loans info panel quotes a server total instead of re-adding rows.
  groupData.loansSummary =
    loans && loans.summary && typeof loans.summary === "object" ? loans.summary : {};
  groupData.members =
    members && Array.isArray(members.members) ? members.members : [];

  /* Group Health is rendered by applyDashboardMonthFilter() below, which knows
     the selected scope. It used to be called here as well — but that call
     carried no scope, so the card was fetched and drawn twice on every load
     (three API reads wasted) and the first draw showed the whole year for a
     moment even when a month was selected. */

  // A failed section renders as an empty list above (by design, so the rest of
  // the dashboard still works) — but "zero" must never be silently confused
  // with "we couldn't load it". Surface that distinction to the admin.
  if (failedSections.length) {
    showToast(
      failedSections.length === 1
        ? `Couldn't load ${failedSections[0]} — figures shown may be incomplete.`
        : `Couldn't load ${failedSections.join(", ")} — figures shown may be incomplete.`,
      "danger",
    );
  }

  memberNameById = new Map();
  for (const m of groupData.members) {
    memberNameById.set(String(m.uid), m.fullName || "Unknown Member");
  }

  // Patch static "View All" links so they carry the current groupId — the
  // HTML has bare <a href="manage_payments.html"> without the param, so the
  // target page can't restore the group selection.
  patchViewAllLinks(groupId);

  updateCurrentDate();
  renderDashboardStats();
  renderCollectionTrends();
  loadPendingApprovals();
  loadDuePayments();
  // Re-scope the Collections tile to the month-filter's current selection
  // (defaults to the current month — see setupEventListeners) now that
  // groupData.payments is populated. Runs after renderDashboardStats so it
  // overrides that function's server-summary (whole-group) figure.
  applyDashboardMonthFilter();
}

/**
 * Rewrite every "View All" <a> on the admin dashboard so it carries the
 * current groupId. The HTML ships with bare hrefs like
 * "manage_payments.html" — without the param, the target page shows a
 * group selector that has just lost state.
 * @param {string} groupId
 */
function patchViewAllLinks(groupId) {
  if (!groupId) return;
  // All <a> elements whose href points to a page that expects ?groupId.
  document.querySelectorAll("a[href^='manage_payments.html'], a[href^='manage_loans.html'], a[href^='approve_registrations.html']").forEach((a) => {
    const href = a.getAttribute("href") || "";
    // Resolve relative to the current page so "manage_loans.html" becomes
    // "/pages/manage_loans.html", not "/manage_loans.html".
    const url = new URL(href, window.location.href);
    url.searchParams.set("groupId", groupId);
    a.setAttribute("href", url.pathname + url.search);
  });
}

/**
 * A GET that swallows load errors (returns null), bounces on 401, and returns a
 * sentinel on 403 so the caller can redirect a member off an admin page. On any
 * other failure, the caller's rendering still treats null as "empty" — but the
 * failure is also pushed onto `failedSections` (if given) so the caller can
 * surface a visible signal instead of a silent false-empty dashboard.
 * @param {string} action
 * @param {Object} params
 * @param {string} [sectionLabel] human label pushed to failedSections on error
 * @param {Array<string>} [failedSections] accumulator for failed section labels
 * @return {Promise<*>}
 */
const FORBIDDEN = Symbol("forbidden");
async function safeGet(action, params, sectionLabel, failedSections) {
  try {
    return await apiGet(action, params);
  } catch (error) {
    handleSessionError(error);
    if (error instanceof ApiError && error.status === 403) return FORBIDDEN;
    console.error(`Failed to load ${action}:`, error);
    if (sectionLabel && Array.isArray(failedSections)) {
      failedSections.push(sectionLabel);
    }
    return null;
  }
}

/* ------------------------------------------------------------------ *
 * Identity
 * ------------------------------------------------------------------ */

/**
 * Populate the sidebar/topbar identity from the session user.
 * @param {Object} user {uid, email, fullName}
 */
function renderIdentity(user) {
  const email = typeof user.email === "string" ? user.email : "";
  const displayName =
    (typeof user.fullName === "string" && user.fullName.trim()) ||
    (email ? email.split("@")[0] : "Admin");

  setText("sidebarUserName", displayName);
  const initial = displayName.charAt(0).toUpperCase();
  setText("sidebarUserInitials", initial);
  setText("topbarUserInitials", initial);
}

/* ------------------------------------------------------------------ *
 * Stat cards — derived from payments + loans in integer minor units
 * ------------------------------------------------------------------ */

/**
 * Whether a payment row counts as verified (money in the box).
 * @param {Object} row
 * @return {boolean}
 */
function isVerifiedPayment(row) {
  return ["approved", "completed"].includes(String(row.approvalStatus));
}

/**
 * Whether a loan status is active (money out, being repaid).
 * @param {string} status
 * @return {boolean}
 */
function isActiveLoan(status) {
  return status === "approved" || status === "disbursed";
}

/**
 * Compute and render the four stat cards from the loaded lists.
 */
function renderDashboardStats() {
  // Total collections + total arrears are server-computed over the same rows
  // (payments.list's `summary` field) — never re-summed client-side.
  const summary = groupData.summary || {};

  // Active loans count.
  const activeLoansCount = groupData.loans.filter((l) =>
    isActiveLoan(l.status),
  ).length;

  // Pending approvals = pending payments + pending loans.
  const pendingPayments = groupData.payments.filter(
    (p) => String(p.approvalStatus) === "pending",
  ).length;
  const pendingLoans = groupData.loans.filter(
    (l) => String(l.status) === "pending",
  ).length;

  setText(
    "totalCollections",
    formatCurrency(summary.verifiedCollected != null ? summary.verifiedCollected : "0.00"),
  );
  setText("activeLoans", String(activeLoansCount));
  setText("pendingApprovals", String(pendingPayments + pendingLoans));
  // Overdue = the GROUP-WIDE overdue contributions, NO late fees (C1a: the same
  // figure Payments and Sheet view show). Late fees are shown beside it, never
  // added in. No fallback to payments.list's summary: that is a different
  // figure (recorded rows + penalties), so a failed call reads "unavailable".
  const ga0 = groupData.groupArrears;
  setText("totalArrears", ga0 && ga0.arrears != null ? formatCurrency(ga0.arrears) : "Unavailable");
  // The info panels read groupData at OPEN time (see STAT_CARD_INFO), so there
  // is nothing to re-render here when the stats change.
}

/**
 * Re-scope the Collections stat tile ONLY to the #dashboardMonthFilter
 * selection ("all" = whole current year, or a single month), re-aggregating
 * groupData.payments client-side — no new fetch, no server call. Every other
 * stat tile (Active Loans, Pending, Arrears) and the Collection Trends chart
 * are left untouched by this function.
 *
 * Uses the SAME verified-row extraction as renderCollectionTrends
 * (isVerifiedPayment + toMinor(p.amountPaid)) so this never introduces a new
 * definition of "collected" or any float arithmetic.
 */
function applyDashboardMonthFilter() {
  const select = document.getElementById("dashboardMonthFilter");
  const scope = select ? select.value : "all";
  const currentYear = new Date().getFullYear();

  let collectedMinor = 0;
  for (const p of groupData.payments) {
    if (Number(p.year) !== currentYear) continue;
    if (scope !== "all" && String(p.month) !== scope) continue;
    if (!isVerifiedPayment(p)) continue;
    collectedMinor += toMinor(p.amountPaid);
  }

  setText("totalCollections", formatCurrency(fromMinor(collectedMinor)));

  const labelEl = document.getElementById("totalCollectionsLabel");
  if (labelEl) {
    labelEl.textContent =
      scope === "all"
        ? `Collections — ${currentYear}`
        : `Collections — ${scope.slice(0, 3)} ${currentYear}`;
  }

  /* THE FILTER NOW SCOPES THE PAGE, NOT ONE TILE.
     It previously re-scoped `totalCollections` alone, so choosing "August" left
     the trend chart, Group Health and the other three tiles showing the whole
     year — the page said "August" in one place and meant "2026" everywhere
     else, which is worse than not filtering at all.

     FLOWS are re-scoped: collections, the month-by-month chart, and Group
     Health's per-stream figures. BALANCES are not, and must not be — "how much
     is outstanding" is a position as of today, not a thing that happened in
     August, and filtering it would invent a figure that never existed. Those
     tiles are LABELLED instead, so the distinction is visible rather than
     assumed. */
  applyScopeToBalanceCards(scope, currentYear);
  renderGroupHealth(currentGroupId(), scope);
}

/**
 * The group whose dashboard is on screen.
 * @return {string|null}
 */
function currentGroupId() {
  return (currentGroup && currentGroup.groupId) || null;
}

/**
 * Say plainly which figures the month filter does NOT re-scope.
 *
 * Active loans, Pending and Contributions overdue are positions as of today. A
 * month filter cannot narrow them without fabricating a historical balance the
 * group never recorded, so they carry an explicit "as of today" instead.
 * @param {string} scope month name, or "all"
 * @param {number} year
 */
function applyScopeToBalanceCards(scope, year) {
  /* SAID ONCE, BESIDE THE FILTER.
     The first version put "As of today — not filtered by month" on all three
     balance cards, which put the same sentence on screen three times in one
     glance and crowded out the figures it was meant to qualify. One line under
     the control that causes the behaviour is where it belongs. */
  const filter = document.querySelector(".dashboard-month-filter");
  if (!filter) return;
  let note = filter.querySelector(".stat-scope-note");
  if (scope === "all") {
    if (note) note.remove();
    return;
  }
  if (!note) {
    note = document.createElement("p");
    note.className = "stat-scope-note";
    filter.appendChild(note);
  }
  note.textContent = `Showing ${scope} ${year} collections. Active loans, pending approvals `
    + "and contributions overdue are always today's position.";
}

/* ------------------------------------------------------------------ *
 * Collection trends (monthly bars, built with createElement)
 * ------------------------------------------------------------------ */

/**
 * Render the monthly collected-vs-disbursed bars from the loaded payments/loans.
 */
function renderCollectionTrends() {
  const chartContainer =
    document.getElementById("chartContainer") ||
    document.querySelector(".chart-container");
  if (!chartContainer) return;

  // Range filter — client-side only, over already-fetched rows (no new
  // fetch). "all" keeps every row; "6"/"12" keep rows dated within that many
  // months of now, using createdAt (fallback approvedAt for loans).
  const rangeSelect = document.getElementById("collectionTrendsRangeSelect");
  const rangeValue = rangeSelect ? rangeSelect.value : "all";
  let cutoffDate = null;
  if (rangeValue !== "all") {
    const months = parseInt(rangeValue, 10);
    if (Number.isFinite(months)) {
      cutoffDate = new Date();
      cutoffDate.setMonth(cutoffDate.getMonth() - months);
    }
  }
  const withinRange = (row, field1, field2) => {
    if (!cutoffDate) return true;
    const d = parseServerDate(row[field1] || row[field2]);
    return d ? d >= cutoffDate : true;
  };
  const rangedPayments = groupData.payments.filter((p) =>
    withinRange(p, "createdAt", "paidAt"),
  );
  const rangedLoans = groupData.loans.filter((l) =>
    withinRange(l, "createdAt", "approvedAt"),
  );

  // Monthly buckets for the trend bars, in integer minor units. The one-ratio donuts that used
  // to sit under the bars (type split, collections vs arrears, participation, income sources)
  // were removed in UI v2: each was a single number better read as a figure elsewhere on the page.
  const monthlyCollected = {};
  const monthlyDisbursed = {};
  MONTHS.forEach((m) => {
    monthlyCollected[m] = 0;
    monthlyDisbursed[m] = 0;
  });

  for (const p of rangedPayments) {
    if (!isVerifiedPayment(p)) continue;
    if (p.month && monthlyCollected[p.month] !== undefined) {
      monthlyCollected[p.month] += toMinor(p.amountPaid);
    }
  }

  // A loan's principal counts as "disbursed" once money has left the pot,
  // i.e. any status past pending. Bucket it by the month the money moved
  // (disbursedAt), falling back to approvedAt/createdAt when older rows lack it.
  const DISBURSED_STATUSES = new Set([
    "approved",
    "disbursed",
    "completed",
    "defaulted",
  ]);
  for (const l of rangedLoans) {
    if (!DISBURSED_STATUSES.has(String(l.status))) continue;
    const when = parseServerDate(l.disbursedAt || l.approvedAt || l.createdAt);
    if (!when) continue;
    const m = MONTHS[when.getMonth()];
    if (m && monthlyDisbursed[m] !== undefined) {
      monthlyDisbursed[m] += toMinor(l.approvedAmount || l.principalAmount || "0.00");
    }
  }

  // Only chart months that actually have activity, in calendar order.
  const activeMonths = MONTHS.filter(
    (m) => monthlyCollected[m] > 0 || monthlyDisbursed[m] > 0,
  );

  chartContainer.style.display = "block";

  if (activeMonths.length === 0) {
    chartContainer.replaceChildren(
      buildEmptyState("", "No collection data for the current cycle yet"),
    );
    return;
  }

  chartContainer.replaceChildren();

  if (activeMonths.length > 0) {
    const maxMinor = activeMonths.reduce(
      (max, m) => Math.max(max, monthlyCollected[m], monthlyDisbursed[m]),
      0,
    );
    // Height as a percentage of the tallest bar; give any non-zero value a
    // visible sliver so a small-but-real month doesn't read as empty.
    const heightPct = (v) =>
      maxMinor > 0 ? Math.max((v / maxMinor) * 100, v > 0 ? 3 : 0) : 0;

    const chart = document.createElement("div");
    chart.className = "trend-chart";

    const legend = document.createElement("div");
    legend.className = "trend-legend";
    [
      ["collected", "Contributions Collected"],
      ["disbursed", "Loans Disbursed"],
    ].forEach(([cls, text]) => {
      const item = document.createElement("span");
      item.className = "trend-legend-item";
      const dot = document.createElement("span");
      dot.className = `trend-legend-dot ${cls}`;
      const lbl = document.createElement("span");
      lbl.textContent = text;
      item.append(dot, lbl);
      legend.appendChild(item);
    });
    chart.appendChild(legend);

    // Y-axis: 4 gridlines/ticks at even thirds of maxMinor (100/66/33/0%),
    // read top-to-bottom so the top tick shows the tallest bar's value. All
    // values are integer minor-unit fractions of the already-aggregated
    // maxMinor (no new money math) formatted through the existing short
    // formatter, and placed via textContent only.
    const yAxis = document.createElement("div");
    yAxis.className = "trend-yaxis";
    [3, 2, 1, 0].forEach((k) => {
      const tickVal = Math.round((maxMinor * k) / 3);
      const tick = document.createElement("div");
      tick.className = "trend-yaxis-label";
      tick.textContent = formatCurrencyShortFromMinor(tickVal);
      yAxis.appendChild(tick);
    });

    const gridlines = document.createElement("div");
    gridlines.className = "trend-gridlines";
    // Offsets match .trend-yaxis-label's 0/33.333/66.667/100% exactly so each
    // gridline lands pixel-for-pixel on its tick label.
    [0, 33.333, 66.667, 100].forEach((pct) => {
      const line = document.createElement("div");
      line.className = pct === 0 ? "trend-gridline trend-gridline-base" : "trend-gridline";
      line.style.bottom = `${pct}%`;
      gridlines.appendChild(line);
    });

    const barsRow = document.createElement("div");
    barsRow.className = "trend-bars";
    if (activeMonths.length === 1) barsRow.classList.add("trend-bars-single");
    activeMonths.forEach((m) => {
      const col = document.createElement("div");
      col.className = "trend-month";

      const pair = document.createElement("div");
      pair.className = "trend-month-bars";
      [
        ["collected", monthlyCollected[m], "Collected"],
        ["disbursed", monthlyDisbursed[m], "Disbursed"],
      ].forEach(([cls, val, nice]) => {
        const bar = document.createElement("div");
        bar.className = `trend-bar ${cls}`;
        bar.style.height = `${heightPct(val)}%`;
        bar.title = `${nice} (${m}): ${formatCurrencyShortFromMinor(val)}`;
        pair.appendChild(bar);
      });
      col.appendChild(pair);

      const lbl = document.createElement("div");
      lbl.className = "trend-month-label";
      lbl.textContent = m.slice(0, 3);
      col.appendChild(lbl);

      barsRow.appendChild(col);
    });

    const plotBody = document.createElement("div");
    plotBody.className = "trend-plot-body";
    plotBody.append(gridlines, barsRow);

    const scroller = document.createElement("div");
    scroller.className = "trend-bars-scroll";
    scroller.appendChild(plotBody);

    const plot = document.createElement("div");
    plot.className = "trend-plot";
    plot.append(yAxis, scroller);

    chart.appendChild(plot);
    chartContainer.appendChild(chart);
  }

}

/* ------------------------------------------------------------------ *
 * Groups list + group selection overlay
 * ------------------------------------------------------------------ */

/**
 * Switch the selected group and reload the dashboard.
 * @param {string} groupId
 */
async function switchGroup(groupId) {
  if (getSelectedGroupId() === groupId) return;
  const next = adminGroups.find((g) => g.groupId === groupId);
  if (!next) return;

  currentGroup = next;
  saveSelectedGroupId(groupId);
  updateURLWithGroup(groupId);
  updateTopbarGroupName();
  showSpinner(true);
  await loadDashboardAfterGroupSelection();
  showSpinner(false);
  showToast(`Switched to ${next.groupName || "group"}`, "success");
}
window.switchGroup = switchGroup;

/**
 * Show the group-selection overlay (built from nodes).
 */
function showGroupSelectionOverlay() {
  const overlay = document.getElementById("groupSelectionOverlay");
  if (!overlay) return;
  overlay.classList.remove("hidden");
  renderGroupSelectionCards();
}

/**
 * Hide the group-selection overlay.
 */
function hideGroupSelectionOverlay() {
  const overlay = document.getElementById("groupSelectionOverlay");
  if (overlay) overlay.classList.add("hidden");
}

/**
 * Render the overlay's group cards.
 */
function renderGroupSelectionCards() {
  const list = document.getElementById("groupSelectionList");
  if (!list) return;
  list.replaceChildren();

  if (adminGroups.length === 0) {
    list.appendChild(
      buildEmptyState("\u{1F4C1}", "You don't manage any groups yet"),
    );
    return;
  }

  for (const group of adminGroups) {
    list.appendChild(buildGroupSelectionCard(group));
  }
}

/**
 * One card in the group-selection overlay.
 * @param {Object} group
 * @return {HTMLElement}
 */
function buildGroupSelectionCard(group) {
  const stats = group.statistics || {};

  const card = document.createElement("div");
  card.className = "group-selection-card";
  card.addEventListener("click", () => selectGroup(group.groupId));

  const icon = document.createElement("div");
  icon.className = "group-selection-icon";
  icon.textContent = group.groupName
    ? group.groupName.charAt(0).toUpperCase()
    : "G";

  const info = document.createElement("div");
  info.className = "group-selection-info";
  const name = document.createElement("div");
  name.className = "group-selection-name";
  name.textContent = group.groupName || "Unnamed Group";
  const meta = document.createElement("div");
  meta.className = "group-selection-meta";
  const membersSpan = document.createElement("span");
  membersSpan.textContent = `${stats.totalMembers || 0} members`;
  const cycleSpan = document.createElement("span");
  cycleSpan.textContent = `${group.cycleLength || 11} month cycle`;
  meta.appendChild(membersSpan);
  meta.appendChild(cycleSpan);
  info.appendChild(name);
  info.appendChild(meta);

  card.appendChild(icon);
  card.appendChild(info);
  return card;
}

/**
 * Choose a group from the overlay, then load it.
 * @param {string} groupId
 */
async function selectGroup(groupId) {
  const next = adminGroups.find((g) => g.groupId === groupId);
  if (!next) return;
  currentGroup = next;
  saveSelectedGroupId(groupId);
  hideGroupSelectionOverlay();
  updateURLWithGroup(groupId);
  updateTopbarGroupName();
  updateMobileNavUserView();
  showSpinner(true);
  await loadDashboardAfterGroupSelection();
  showSpinner(false);
}
window.selectGroup = selectGroup;

/* ------------------------------------------------------------------ *
 * Pending approvals list
 * ------------------------------------------------------------------ */

/**
 * Needs attention: one link row for each kind of work waiting on an admin (payments to
 * approve, loan requests to decide, members past due). Each row opens the page and tab that
 * holds those rows. The section is hidden when nothing is waiting. Counts are counts of rows
 * already loaded; the overdue total is the server's own figure.
 */
function loadPendingApprovals() {
  const card = document.getElementById("needsAttentionCard");
  const list = document.getElementById("needsAttentionList");
  if (!card || !list) return;
  list.replaceChildren();

  const groupId = currentGroup ? currentGroup.groupId : "";
  const gq = groupId ? `groupId=${encodeURIComponent(groupId)}&` : "";
  const names = (uids) => {
    const seen = [];
    uids.forEach((n) => { if (n && !seen.includes(n)) seen.push(n); });
    return seen.length > 3 ? `${seen.slice(0, 3).join(", ")} and ${seen.length - 3} more` : seen.join(", ");
  };
  const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;

  const pendingPayments = groupData.payments.filter((p) => String(p.approvalStatus) === "pending");
  const pendingLoans = groupData.loans.filter((l) => String(l.status) === "pending");
  const ga = groupData.groupArrears;
  const behind = ga && ga.membersInArrears != null ? Number(ga.membersInArrears) : 0;

  const rows = [];
  if (pendingPayments.length) {
    rows.push({
      count: pendingPayments.length,
      tone: "pending",
      title: `${plural(pendingPayments.length, "payment", "payments")} waiting for approval`,
      sub: names(pendingPayments.map((p) => memberNameById.get(String(p.uid)))),
      href: `manage_payments.html?${gq}tab=pending`,
    });
  }
  if (pendingLoans.length) {
    rows.push({
      count: pendingLoans.length,
      tone: "pending",
      title: `${plural(pendingLoans.length, "loan request", "loan requests")} waiting for a decision`,
      sub: names(pendingLoans.map((l) => l.borrowerName)),
      href: `manage_loans.html?${gq}tab=pending`,
    });
  }
  if (behind > 0) {
    rows.push({
      count: behind,
      tone: "late",
      title: `${plural(behind, "member", "members")} past due`,
      sub: `${formatCurrency(ga.arrears != null ? ga.arrears : "0.00")} overdue`
        + (toMinor(ga.penaltyAccrued) > 0 ? ` · ${formatCurrency(ga.penaltyAccrued)} late fees` : ""),
      href: `manage_payments.html?${gq}tab=arrears`,
    });
  }

  rows.forEach((r) => {
    const a = document.createElement("a");
    a.className = "attn-row";
    a.href = r.href;
    const count = document.createElement("span");
    count.className = `attn-count is-${r.tone}`;
    count.textContent = String(r.count);
    const text = document.createElement("span");
    text.className = "attn-text";
    const title = document.createElement("div");
    title.className = "attn-title";
    title.textContent = r.title;
    text.appendChild(title);
    if (r.sub) {
      const sub = document.createElement("div");
      sub.className = "attn-sub";
      sub.textContent = r.sub;
      text.appendChild(sub);
    }
    a.append(count, text);
    list.appendChild(a);
  });
  card.hidden = rows.length === 0;
}

/* ------------------------------------------------------------------ *
 * Due payments this month
 * ------------------------------------------------------------------ */

/**
 * Render this month's still-owed contributions as cards.
 *
 * Fetches the server-computed per-member arrears breakdown
 * (payments.memberBreakdown?figure=arrears) so every member who owes money is
 * shown — including members who have never uploaded a payment row, which the
 * old payment-row-only scan could never see. The server is the single source
 * of truth for what each member owes.
 */
async function loadDuePayments() {
  const container = document.getElementById("duePaymentsCards");
  if (!container) return;
  container.replaceChildren();

  const groupId = currentGroup ? currentGroup.groupId : "";
  if (!groupId) {
    container.appendChild(buildEmptyState("📅", "Select a group to see due payments"));
    return;
  }

  // Show a loading placeholder while the server call is in flight.
  const loading = buildEmptyState("⏳", "Loading due payments…");
  container.appendChild(loading);

  let breakdown;
  try {
    breakdown = await apiGet("payments.memberBreakdown", { groupId, figure: "arrears" });
  } catch (e) {
    handleSessionError(e);
    container.replaceChildren();
    const err = buildEmptyState("⚠️", "Could not load due payments");
    container.appendChild(err);
    return;
  }

  container.replaceChildren();

  const members = Array.isArray(breakdown && breakdown.members) ? breakdown.members : [];

  // Only members who actually owe something (amount > 0). The card shows the
  // OVERDUE money (C1a: no late fees); late fees sit beside it. Kept in the
  // server's order (most overdue first) — no re-sort here.
  const due = members
    .filter((m) => toMinor(m.amount) > 0)
    .map((m) => ({
      memberId: String(m.uid),
      memberName: m.memberName || "Unknown Member",
      amountStr: String(m.amount),
      overdueStr: m.overdue != null ? String(m.overdue) : String(m.amount),
      lateFeesStr: m.lateFees != null ? String(m.lateFees) : "0.00",
      breakdown: Array.isArray(m.breakdown) ? m.breakdown : [],
    }));

  if (!due.length) {
    const empty = buildEmptyState("", "Nobody owes anything right now");
    container.appendChild(empty);
    return;
  }

  for (const payment of due.slice(0, 6)) {
    const card = buildDuePaymentCard(payment, groupId);
    container.appendChild(card);
    // Attach an "i" info toggle that opens a bn-info-panel popover using the
    // same shared pattern as the four stat cards — title, description, rows,
    // and actions — so the UX is consistent across the entire dashboard.
    attachDuePaymentCardInfo(card, payment, groupId);
  }

  if (due.length > 6) {
    container.appendChild(buildMoreDueCard(due.length - 6, groupId));
  }
}

/**
 * One due-payment card — clean, compact summary. No inline action buttons.
 * Tapping the "i" toggle opens a bn-info-panel with the full breakdown and
 * the two actions (View Details / Record Payment).
 *
 * @param {Object} payment  { memberId, memberName, amountStr, breakdown }
 * @param {string} groupId
 * @return {HTMLElement}
 */
function buildDuePaymentCard(payment, groupId) {
  // The whole row is a link: it opens Payments on the Arrears tab for that member (record a
  // payment is offered there). The "?" inside it only explains and never navigates.
  const card = document.createElement("a");
  card.className = "due-payment-card";
  card.href = `manage_payments.html?groupId=${encodeURIComponent(groupId)}&tab=arrears&memberId=${encodeURIComponent(payment.memberId)}`;

  // Row 1: avatar + name (amount on its own row below so the identity is clear)
  const topRow = document.createElement("div");
  topRow.className = "due-payment-top";

  const avatar = document.createElement("div");
  avatar.className = "due-payment-avatar";
  avatar.textContent = payment.memberName.charAt(0).toUpperCase();

  const name = document.createElement("div");
  name.className = "due-payment-name";
  name.textContent = payment.memberName;

  topRow.appendChild(avatar);
  topRow.appendChild(name);

  // Row 2: amount — prominent, on its own line, full value visible
  const amount = document.createElement("div");
  amount.className = "due-payment-amount";
  amount.textContent = `${formatCurrency(payment.overdueStr != null ? payment.overdueStr : "0.00")} overdue`;

  // Row 3: one compact summary line — "3 obligations · late fees MWK 25,000".
  const meta = document.createElement("div");
  meta.className = "due-payment-meta";
  if (Array.isArray(payment.breakdown) && payment.breakdown.length) {
    const obligationCount = payment.breakdown.filter((b) => !b.penalty).length;
    const parts = [];
    if (obligationCount > 0) {
      parts.push(`${obligationCount} obligation${obligationCount === 1 ? "" : "s"}`);
    }
    if (toMinor(payment.lateFeesStr) > 0) {
      parts.push(`late fees ${formatCurrency(payment.lateFeesStr)}`);
    }
    meta.textContent = parts.length ? parts.join(" · ") : "Due";
  } else {
    meta.textContent = "Due";
  }

  card.appendChild(topRow);
  card.appendChild(amount);
  card.appendChild(meta);
  return card;
}

/**
 * Attach a bn-info-toggle popover to a due-payment card.
 * Uses the shared card_info.js pattern so the popover looks and behaves
 * exactly like the stat-card info panels.
 *
 * @param {HTMLElement} card
 * @param {Object} payment  { memberId, memberName, amountStr, breakdown }
 * @param {string} groupId
 */
function attachDuePaymentCardInfo(card, payment, groupId) {
  // Build the deep-link URL for a specific obligation line.
  const payUrl = (b) => {
    const params = new URLSearchParams({
      groupId,
      memberId: payment.memberId,
      tab: "record",
      paymentType: b.paymentType,
    });
    if (b.month) params.set("month", b.month);
    return `manage_payments.html?${params.toString()}`;
  };

  attachCardInfo(card, {
    label: `About ${payment.memberName}'s payment`,
    content: (host) => {
      // Title
      const title = document.createElement("p");
      title.className = "bn-info-title";
      title.textContent = payment.memberName;
      host.appendChild(title);

      // Description
      const desc = document.createElement("p");
      desc.className = "bn-info-desc";
      desc.textContent = "Tap any row to record a payment for that obligation.";
      host.appendChild(desc);

      // Per-line breakdown — single-line rows, penalty detail in a collapsible dropdown.
      if (Array.isArray(payment.breakdown) && payment.breakdown.length) {
        for (const b of payment.breakdown) {
          const hasPenalty = b.penalty && b.penalty.penaltyType;

          // Main row: label · amount  [▾ toggle if penalty]
          const row = document.createElement("div");
          row.className = "bn-info-row";
          row.style.cssText =
            "cursor:pointer; padding:var(--bn-space-2) 0; border-bottom:1px solid rgba(255,255,255,0.08); transition:background 0.15s;";
          row.title = `Record payment for ${b.label}`;

          const lbl = document.createElement("span");
          lbl.className = "bn-info-row-label";
          lbl.textContent = b.label;

          const right = document.createElement("span");
          right.style.cssText = "display:flex; align-items:center; gap:var(--bn-space-2); flex-shrink:0;";

          const val = document.createElement("span");
          val.className = "bn-info-row-value";
          val.textContent = formatCurrency(b.amount != null ? b.amount : "0.00");
          right.appendChild(val);

          // Toggle for penalty detail
          let toggleBtn = null;
          if (hasPenalty) {
            toggleBtn = document.createElement("button");
            toggleBtn.type = "button";
            toggleBtn.className = "bn-info-row-toggle";
            toggleBtn.textContent = "▾";
            toggleBtn.title = "Show penalty breakdown";
            toggleBtn.addEventListener("click", (e) => {
              e.preventDefault();
              e.stopPropagation();
            });
            right.appendChild(toggleBtn);
          }

          row.append(lbl, right);

          // Clicking the row navigates to pay this exact obligation.
          if (b.paymentType) {
            row.addEventListener("click", (e) => {
              // Don't navigate if the toggle was clicked
              if (e.target.closest(".bn-info-row-toggle")) return;
              e.preventDefault();
              e.stopPropagation();
              closeInfoPanel();
              window.location.href = payUrl(b);
            });
            row.addEventListener("mouseenter", () => {
              row.style.background = "rgba(255,255,255,0.06)";
            });
            row.addEventListener("mouseleave", () => {
              row.style.background = "";
            });
          }

          host.appendChild(row);

          // Collapsible penalty detail
          if (hasPenalty) {
            const pen = b.penalty;
            const detail = document.createElement("div");
            detail.className = "bn-info-row-detail";
            detail.hidden = true;
            detail.style.cssText =
              "display:none; padding:var(--bn-space-2) 0 var(--bn-space-3) var(--bn-space-4); font-size:11px; color:var(--bn-gray-300); line-height:1.6; border-bottom:1px solid rgba(255,255,255,0.08);";

            const lines = [];
            if (pen.penaltyType === "fixed") {
              const periodLabel = pen.penaltyPeriod === "month" ? "month" : "day";
              lines.push(`${formatCurrency(pen.dailyAmount)}/${periodLabel} × ${pen.periodsCharged} ${periodLabel}${pen.periodsCharged === 1 ? "" : "s"} late`);
            } else if (pen.penaltyType === "percentage") {
              const periodLabel = pen.penaltyPeriod === "month" ? "month" : "day";
              lines.push(`${pen.rate}% per ${periodLabel} × ${pen.periodsCharged} ${periodLabel}${pen.periodsCharged === 1 ? "" : "s"}`);
            }
            if (pen.gracePeriodDays > 0) {
              lines.push(`${pen.gracePeriodDays}-day grace period`);
            }
            if (pen.dueDate) {
              lines.push(`Due ${formatDateShort(parseServerDate(pen.dueDate))}`);
            }
            if (pen.amountAccrued && pen.amountAccrued !== "0.00") {
              lines.push(`Accrued: ${formatCurrency(pen.amountAccrued)}`);
            }
            if (pen.amountSettled && pen.amountSettled !== "0.00") {
              lines.push(`Settled: ${formatCurrency(pen.amountSettled)}`);
            }

            detail.textContent = lines.join(" · ");
            host.appendChild(detail);

            // Wire the toggle
            if (toggleBtn) {
              toggleBtn.addEventListener("click", (e) => {
                e.preventDefault();
                e.stopPropagation();
                const open = !detail.hidden;
                detail.hidden = open;
                detail.style.display = open ? "none" : "block";
                toggleBtn.textContent = open ? "▾" : "▴";
              });
            }
          }
        }
      }

      // Overdue, late fees and their total — three server figures, shown apart.
      [
        ["Overdue", payment.overdueStr],
        ["Late fees", payment.lateFeesStr],
        ["Total owed", payment.amountStr],
      ].forEach(([lbl, val], i) => {
        const totalRow = document.createElement("div");
        totalRow.className = "bn-info-row";
        if (i === 0) totalRow.style.cssText = "margin-top:var(--bn-space-2);";
        const totalLbl = document.createElement("span");
        totalLbl.className = "bn-info-row-label";
        totalLbl.textContent = lbl;
        const totalVal = document.createElement("span");
        totalVal.className = "bn-info-row-value";
        totalVal.textContent = formatCurrency(val != null ? val : "0.00");
        totalRow.append(totalLbl, totalVal);
        host.appendChild(totalRow);
      });

      // Bottom action — view full payment history
      const viewBtn = document.createElement("button");
      viewBtn.type = "button";
      viewBtn.className = "bn-info-action";
      viewBtn.textContent = "View Full Payment History";
      viewBtn.style.cssText = "margin-top:var(--bn-space-3);";
      viewBtn.addEventListener("click", (e) => {
        e.preventDefault();
        e.stopPropagation();
        closeInfoPanel();
        window.location.href = `manage_payments.html?groupId=${encodeURIComponent(groupId)}&memberId=${encodeURIComponent(payment.memberId)}&tab=arrears`;
      });
      host.appendChild(viewBtn);
    },
  });
}

/**
 * The "+N more" due-payments card.
 * @param {number} more
 * @param {string} groupId
 * @return {HTMLElement}
 */
function buildMoreDueCard(more, groupId) {
  const card = document.createElement("a");
  card.className = "due-payment-card due-payment-more";
  card.href = `manage_payments.html?groupId=${encodeURIComponent(groupId)}&tab=arrears`;

  const label = document.createElement("span");
  label.textContent = `${more} more ${more === 1 ? "member" : "members"} owing`;
  card.appendChild(label);
  return card;
}

/* ------------------------------------------------------------------ *
 * Stat detail modals (arrears / loans / pending / collections)
 * ------------------------------------------------------------------ */

/**
 * Open a stat detail modal for a card.
 * @param {string} type "arrears" | "loans" | "pending" | "collections"
 */
function openStatModal(type) {
  if (!currentGroup || !currentGroup.groupId) {
    showToast("Please select a group first", "warning");
    return;
  }
  const overlay = document.getElementById("statModalOverlay");
  const titleEl = document.getElementById("statModalTitleText");
  const iconEl = document.getElementById("statModalIcon");
  const body = document.getElementById("statModalBody");
  if (!overlay || !titleEl || !iconEl || !body) return;

  const config = {
    arrears: { title: "Contributions overdue", icon: "" },
    loans: { title: "Active loans", icon: "" },
    pending: { title: "Pending approvals", icon: "" },
    collections: { title: "Collections overview", icon: "" },
  }[type] || { title: "Details", icon: "" };

  titleEl.textContent = config.title;
  iconEl.textContent = config.icon;

  overlay.classList.add("open");
  document.body.style.overflow = "hidden";

  // Arrears and Collections are per-member MONEY totals. They are fetched from
  // payments.memberBreakdown rather than re-added here, so the rows and the
  // group figure on the card come from one server pass and cannot disagree.
  if (type === "arrears" || type === "collections") {
    renderStatModalLoading(body);
    loadMemberBreakdown(type, body);
    return;
  }

  let items = [];
  if (type === "loans") items = buildActiveLoanItems();
  else if (type === "pending") items = buildPendingItems();

  renderStatModalItems(items, type, body);
}

/**
 * Placeholder while the server breakdown is in flight — an empty modal reads as
 * "nothing to show", which is a different and wrong message.
 * @param {HTMLElement} body
 */
function renderStatModalLoading(body) {
  body.replaceChildren();
  const p = document.createElement("p");
  p.className = "stat-modal-empty-text";
  p.textContent = "Loading…";
  body.appendChild(p);
}

/**
 * Fetch and render the per-member breakdown behind a stat card.
 * @param {string} figure "arrears" | "collections"
 * @param {HTMLElement} body
 */
async function loadMemberBreakdown(figure, body) {
  const groupId = currentGroup && currentGroup.groupId;
  if (!groupId) return;

  let data;
  try {
    data = await apiGet("payments.memberBreakdown", { groupId, figure });
  } catch (e) {
    body.replaceChildren();
    const p = document.createElement("p");
    p.className = "stat-modal-empty-text";
    p.textContent = "Could not load the breakdown. Please try again.";
    body.appendChild(p);
    return;
  }

  const members = Array.isArray(data && data.members) ? data.members : [];
  // Arrears: the figure is OVERDUE money; late fees are a caption beside it (C1a).
  const isArrears = figure === "arrears";
  const items = members.map((m) => ({
    id: m.uid,
    name: m.memberName,
    amountStr: isArrears && m.overdue != null ? m.overdue : m.amount,
    amountCaption: isArrears && toMinor(m.lateFees) > 0
      ? `+ ${formatCurrency(m.lateFees)} late fees` : "",
    breakdown: Array.isArray(m.breakdown)
      ? m.breakdown.map((b) => ({
        type: b.label,
        amountStr: b.amount,
        /* WHERE THE FIGURE CAME FROM. This mapping previously kept the label
           and the amount and threw the rest away, so "Monthly - March 10,000"
           gave an admin no way to tell a week late from six months late, and a
           penalty line asserted a number with nothing behind it. The server
           sends the due date, the lateness and the penalty's own derivation —
           all of it is shown. */
        note: statBreakdownNote(b),
      }))
      : [],
  }));

  renderStatModalItems(items, figure, body);

  // The server's own total for exactly these rows, shown above them so an admin
  // can see the card's figure and the people behind it in one place.
  if (data && data.total !== undefined) {
    const summary = document.createElement("p");
    summary.className = "stat-modal-empty-text";
    summary.style.cssText =
      "text-align:left; font-weight:600; margin:0 0 var(--bn-space-3);";
    const count = members.length;
    const across = ` across ${count} member${count === 1 ? "" : "s"}`;
    summary.textContent = isArrears && data.overdue != null
      ? `${formatCurrency(data.overdue)} overdue · ${formatCurrency(data.lateFees)} late fees${across}`
      : `${formatCurrency(data.total)}${across}`;
    body.insertBefore(summary, body.firstChild);
  }
}
window.openStatModal = openStatModal;

/**
 * Close the stat modal.
 */
function closeStatModal() {
  const overlay = document.getElementById("statModalOverlay");
  if (overlay) {
    overlay.classList.remove("open");
    document.body.style.overflow = "";
  }
}
window.closeStatModal = closeStatModal;

/**
 * Close the stat modal when the overlay backdrop is clicked.
 * @param {Event} event
 */
window.closeStatModalOnOverlay = function closeStatModalOnOverlay(event) {
  if (event.target && event.target.id === "statModalOverlay") closeStatModal();
};

/*
 * buildArrearsItems() and buildCollectionsItems() used to live here. Both added
 * money up in the browser, per member, from the cached payments list — the exact
 * thing A2 forbids, and they were WRONG as well as disallowed: arrears is derived
 * from group_rules, so an obligation with no payment row is invisible to the
 * ledger. Against live QA data they produced 0.00 for a group whose true position
 * was 200,000.00. Both are replaced by payments.memberBreakdown, which returns
 * the rows and their total from one server pass. Do not reintroduce them.
 */

/**
 * Active loans as modal items.
 * @return {Array<Object>}
 */
function buildActiveLoanItems() {
  return groupData.loans
    .filter((l) => isActiveLoan(l.status))
    .map((l) => {
      /* The headline figure is what is STILL OWED, not what was borrowed. This
         modal previously showed the original principal, so a loan repaid down
         to almost nothing still read as its full amount — the one number an
         admin chasing repayment actually needs was the one missing.
         Every value below is a server string passed straight to formatCurrency;
         nothing here is added up in the browser. */
      const outstanding = l.remainingBalance != null
        ? String(l.remainingBalance)
        : String(l.approvedAmount || l.principalAmount || "0.00");

      const facts = [];
      if (l.purpose) facts.push(String(l.purpose));
      if (l.amountRepaid != null) {
        facts.push(`Repaid ${formatCurrency(l.amountRepaid)} of ${formatCurrency(l.totalRepayment || l.approvedAmount || "0.00")}`);
      }
      facts.push(
        l.lastPaymentAt
          ? `Last paid ${formatServerDate(l.lastPaymentAt)}${l.lastPaymentAmount != null ? ` · ${formatCurrency(l.lastPaymentAmount)}` : ""}`
          : "No repayment received yet",
      );
      if (l.penaltiesCharged != null && String(l.penaltiesCharged) !== "0.00") {
        facts.push(`Penalties ${formatCurrency(l.penaltiesCharged)}`);
      }

      return {
        id: l.loanId,
        name: l.borrowerName || "Unknown Borrower",
        amountStr: outstanding,
        amountCaption: "outstanding",
        detail: facts.join(" · "),
      };
    });
}

/**
 * A server datetime string ("2026-07-20 00:00:00") as "20 Jul 2026".
 *
 * Deliberately NOT the existing formatDateShort() further down this file: that
 * one takes a Date object and omits the year. Loan repayments in this data span
 * more than one year, so "20 Jul" alone would be ambiguous about which. Also
 * guards an unparseable value instead of rendering "Invalid Date".
 *
 * @param {string} value
 * @return {string}
 */
function formatServerDate(value) {
  if (!value) return "";
  // Safari refuses "YYYY-MM-DD HH:MM:SS"; the T separator parses everywhere.
  const d = new Date(String(value).replace(" ", "T"));
  if (Number.isNaN(d.getTime())) return "";
  return d.toLocaleDateString("en-GB", { day: "numeric", month: "short", year: "numeric" });
}

/**
 * Pending loans + payments as modal items.
 * @return {Array<Object>}
 */
function buildPendingItems() {
  const items = [];
  for (const l of groupData.loans) {
    if (String(l.status) !== "pending") continue;
    items.push({
      id: l.loanId,
      name: l.borrowerName || "Unknown Borrower",
      amountStr: String(l.principalAmount || "0.00"),
      detail: l.purpose || "",
      kind: "loan",
    });
  }
  for (const p of groupData.payments) {
    if (String(p.approvalStatus) !== "pending") continue;
    items.push({
      id: p.paymentId,
      name: memberNameById.get(String(p.uid)) || "Unknown Member",
      amountStr: String(p.amountPaid || "0.00"),
      detail: paymentTypeLabel(p.paymentType),
      kind: "payment",
    });
  }
  return items;
}

/**
 * Render the stat modal item list (all nodes; no innerHTML with server data).
 * @param {Array<Object>} items
 * @param {string} type
 * @param {HTMLElement} body
 */
function renderStatModalItems(items, type, body) {
  body.replaceChildren();

  if (!items.length) {
    const empty = document.createElement("div");
    empty.className = "stat-modal-empty";
    const icon = document.createElement("div");
    icon.className = "stat-modal-empty-icon";
    icon.setAttribute("aria-hidden", "true");
    const text = document.createElement("p");
    text.className = "stat-modal-empty-text";
    text.textContent = "No items found";
    empty.appendChild(icon);
    empty.appendChild(text);
    body.appendChild(empty);
    return;
  }

  const listWrap = document.createElement("div");
  listWrap.className = "stat-modal-list";
  for (const item of items) {
    listWrap.appendChild(buildStatModalItem(item, type));
  }
  body.appendChild(listWrap);
}

/**
 * One stat-modal row.
 * @param {Object} item
 * @param {string} type
 * @return {HTMLElement}
 */
function buildStatModalItem(item, type) {
  const row = document.createElement("div");
  row.className = "stat-modal-item";

  const avatar = document.createElement("div");
  avatar.className = "stat-modal-item-avatar";
  avatar.textContent = item.name ? item.name.charAt(0).toUpperCase() : "?";

  const info = document.createElement("div");
  info.className = "stat-modal-item-info";
  const name = document.createElement("div");
  name.className = "stat-modal-item-name";
  name.textContent = item.name;
  const detail = document.createElement("div");
  detail.className = "stat-modal-item-detail";
  detail.textContent = item.detail || "";
  if (Array.isArray(item.breakdown) && item.breakdown.length) {
    /* ONE ROW PER OBLIGATION, each with WHERE ITS FIGURE CAME FROM.
       This was a single comma-joined line — "Monthly - March: MWK 10,000.00,
       Monthly - March penalty: MWK 11,800.00" — which stated two numbers and
       explained neither. Each obligation now carries its due date, how late it
       is, and for a penalty the server's own derivation, so an admin can see
       how the total was arrived at instead of being asked to trust it. */
    const list = document.createElement("div");
    list.style.cssText = "margin-top: 4px;";
    item.breakdown.forEach((b) => {
      const line = document.createElement("div");
      line.style.cssText =
        "display:flex; justify-content:space-between; gap:8px; font-size:0.75rem; "
        + "color:var(--bn-gray); padding:2px 0; min-width:0;";

      const left = document.createElement("span");
      left.style.cssText = "min-width:0; overflow-wrap:anywhere;";
      left.textContent = b.type;
      if (b.note) {
        const note = document.createElement("span");
        note.style.cssText = "display:block; font-size:0.7rem; opacity:0.85;";
        note.textContent = b.note;
        left.appendChild(note);
      }

      const val = document.createElement("span");
      val.style.cssText = "font-weight:600; white-space:nowrap; font-feature-settings:'tnum' 1;";
      val.textContent = formatCurrency(b.amountStr != null ? b.amountStr : "0.00");

      line.append(left, val);
      list.appendChild(line);
    });
    detail.appendChild(list);
  }
  info.appendChild(name);
  info.appendChild(detail);

  const amount = document.createElement("div");
  amount.className = "stat-modal-item-amount";
  amount.textContent = formatCurrency(item.amountStr != null ? item.amountStr : "0.00");
  // An unlabelled figure beside a loan is ambiguous — principal or balance?
  if (item.amountCaption) {
    const caption = document.createElement("small");
    caption.style.cssText =
      "display:block; font-weight:600; font-size:0.7rem; color:var(--bn-gray); text-transform:uppercase; letter-spacing:0.04em;";
    caption.textContent = item.amountCaption;
    amount.appendChild(caption);
  }

  const actions = document.createElement("div");
  actions.className = "stat-modal-item-actions";
  appendStatModalActions(actions, item, type);

  row.appendChild(avatar);
  row.appendChild(info);
  row.appendChild(amount);
  row.appendChild(actions);
  return row;
}

/**
 * Attach the modal action buttons for a row; all navigate to a management page.
 * @param {HTMLElement} actions
 * @param {Object} item
 * @param {string} type
 */
function appendStatModalActions(actions, item, type) {
  const groupId = currentGroup ? currentGroup.groupId : "";

  const makeBtn = (label, primary, href) => {
    const btn = document.createElement("button");
    btn.className =
      "stat-modal-action-btn " +
      (primary
        ? "stat-modal-action-btn-primary"
        : "stat-modal-action-btn-secondary");
    const span = document.createElement("span");
    span.textContent = label;
    btn.appendChild(span);
    btn.addEventListener("click", () => (window.location.href = href));
    return btn;
  };

  if (type === "arrears") {
    // J13: collect in place. "View" stays as the secondary route for the full
    // member history, which this compact modal deliberately does not duplicate.
    const pay = document.createElement("button");
    pay.className = "stat-modal-action-btn stat-modal-action-btn-primary";
    const paySpan = document.createElement("span");
    paySpan.textContent = "Record Payment";
    pay.appendChild(paySpan);
    pay.addEventListener("click", () => openRecordPaymentModal(item.id, item.name));
    actions.appendChild(pay);
    actions.appendChild(
      makeBtn(
        "View",
        false,
        `manage_payments.html?groupId=${encodeURIComponent(groupId)}&memberId=${encodeURIComponent(item.id)}&tab=arrears`,
      ),
    );
  } else if (type === "loans") {
    actions.appendChild(
      makeBtn(
        "Manage",
        true,
        `manage_loans.html?groupId=${encodeURIComponent(groupId)}&loanId=${encodeURIComponent(item.id)}`,
      ),
    );
  } else if (type === "pending") {
    if (item.kind === "loan") {
      /* A LOAN stays a navigation, deliberately. Approving one disburses the
         group's cash, and manage_loans.html owns the borrower-context review
         modal added by J6 precisely because "approval was previously a single
         unconfirmed click". Putting a one-click Approve here would re-open that
         hole on a second surface. Money IN can be confirmed in place; money OUT
         gets the review it already has. */
      const btn = makeBtn(
        "Review",
        true,
        `manage_loans.html?groupId=${encodeURIComponent(groupId)}`,
      );
      btn.title = "Loan approval opens the borrower's full position first";
      actions.appendChild(btn);
    } else {
      actions.appendChild(makeApproveBtn(item));
      actions.appendChild(makeRejectBtn(item));
    }
  } else if (type === "collections") {
    actions.appendChild(
      makeBtn(
        "History",
        true,
        `manage_payments.html?groupId=${encodeURIComponent(groupId)}&memberId=${encodeURIComponent(item.id)}&tab=recent`,
      ),
    );
  }
}

/* ── J13: "Group Health at a Glance" ─────────────────────────────────────────
   One card answering "how is this group doing right now". Two extra reads
   (payments.compliance, payments.accountingSummary) which this page did not
   previously make; everything else reuses what is already loaded.

   NOTHING here is computed in the browser — including the collection-rate bar,
   which is drawn from the server's own percentCollected rather than dividing
   collected by expected. The whole point of the card is that its figures agree
   with the pages they link to.
──────────────────────────────────────────────────────────────────────────── */

/**
 * Load and render the Group Health card. Never throws into the caller: this is
 * one card, and a hiccup on it must not blank the rest of the dashboard.
 * @param {string} groupId
 */
async function renderGroupHealth(groupId, scope) {
  const host = document.getElementById("groupHealth");
  const badge = document.getElementById("groupHealthBadge");
  if (!host || !groupId) return;

  // "all" (or absent) = the whole year. A month name narrows every FLOW below
  // to that month, so the card agrees with the filter above it.
  const monthScope = scope && scope !== "all" ? scope : null;

  const [compliance, accounting, collections] = await Promise.all([
    apiGet("payments.compliance", { groupId }).catch(() => null),
    apiGet("payments.accountingSummary", { groupId }).catch(() => null),
    apiGet("payments.collections", { groupId }).catch(() => null),
  ]);

  // Shared with the stat cards above, so "Contributions Owed" can say WHO and
  // SINCE WHEN without asking the server the same question a second time.
  lastCompliance = compliance;
  renderStatCardDetails();

  host.replaceChildren();
  if (!compliance && !accounting) {
    const p = document.createElement("p");
    p.className = "stat-modal-empty-text";
    p.textContent = "Couldn't load group health just now.";
    host.appendChild(p);
    return;
  }

  // ── This month's headline, on the card's badge ────────────────────────────
  // The badge keeps the single monthly-contribution rate, because that is the
  // one number that answers "are this month's contributions in". Everything
  // below it is now split by stream.
  if (compliance && compliance.percentCollected != null) {
    const pct = Number(compliance.percentCollected);
    const banked = Number(compliance.collectedThisMonth || 0) > 0;
    if (badge) {
      badge.style.display = "";
      badge.className =
        "badge " + (pct >= 80 ? "badge-success" : pct >= 50 ? "badge-warning" : "badge-danger");
      // "0% collected" over a month that HAS banked money is false — MWK 100 of
      // a 50,000 target really is 0.2%, and flooring it read as "nothing came
      // in". Say "under 1%" instead, and keep a true 0% for a true zero.
      badge.textContent = pct === 0 && banked
        ? "under 1% collected this month"
        : `${pct}% collected this month`;
    }
  }

  // ── Collections by stream ─────────────────────────────────────────────────
  // When a month is selected the streams are rebuilt from THAT month's row, so
  // "Collected by type" means the same period as the filter. The percentages
  // are recomputed from the server's own per-month figures — see monthStreams().
  const streams = monthScope
    ? monthStreams(collections, monthScope)
    : (collections && Array.isArray(collections.streams) ? collections.streams : []);

  if (streams.length) {
    host.appendChild(healthSectionTitle(
      "Collected by type",
      monthScope ? `${monthScope} only, each against its own target`
        : "Cycle to date, each against its own target"
    ));
    const grid = document.createElement("div");
    grid.className = "health-stream-grid";
    streams.forEach((s) => grid.appendChild(streamTile(s)));
    host.appendChild(grid);
  }

  // ── Month by month, per stream, against target ────────────────────────────
  if (collections && Array.isArray(collections.months) && collections.months.length) {
    const months = monthScope
      ? collections.months.filter((m) => m.month === monthScope)
      : collections.months;
    if (months.length) {
      host.appendChild(healthSectionTitle(
        monthScope ? monthScope : "Month by month",
        "Bar is collected, outline is the target"
      ));
      host.appendChild(collectionsChart(months));
    }
  }

  // ── Figure rows ───────────────────────────────────────────────────────────
  const rows = [];
  if (compliance) {
    const behind = compliance.membersBehind;
    const total = Array.isArray(groupData.members) ? groupData.members.length : null;
    if (behind != null && total != null) {
      rows.push(["Members in good standing", `${Math.max(0, total - Number(behind))} of ${total}`]);
    }
    const toDate = compliance.toDate || {};
    if (toDate.notYetDue != null && Number(toDate.notYetDue) > 0) {
      rows.push(["Owed but not yet due", formatCurrency(toDate.notYetDue)]);
    }
  }
  if (groupData.loansSummary && groupData.loansSummary.activeBalance != null) {
    rows.push(["Loans outstanding", formatCurrency(groupData.loansSummary.activeBalance)]);
  }
  if (accounting) {
    if (accounting.cashPosition != null) {
      rows.push(["Cash position", formatCurrency(accounting.cashPosition)]);
    }
    if (accounting.interestEarned != null) {
      /* RECEIVED, not charged: payments.accountingSummary sums the interest
         part of approved loan repayments only. Manage Loans' "Interest
         charged" is the interest set on every issued loan, paid or not, so
         the two differ by the interest still to be repaid. */
      rows.push(["Interest received", formatCurrency(accounting.interestEarned),
        "Interest members have actually paid on their loans: the interest part of every approved loan repayment, all time. "
        + "Interest still to be repaid is not included (Manage Loans shows the interest charged on all loans)."]);
    }
    if (accounting.penaltiesOutstanding != null) {
      rows.push(["Penalties outstanding", formatCurrency(accounting.penaltiesOutstanding)]);
    }
  }

  if (rows.length) {
    host.appendChild(healthSectionTitle("Position", ""));
  }
  for (const [label, value, help] of rows) {
    const row = document.createElement("div");
    row.className = "health-figure-row";
    const l = document.createElement("span");
    l.className = "health-figure-label";
    l.textContent = label;
    const v = document.createElement("span");
    v.className = "health-figure-value";
    v.textContent = value;
    row.append(l, v);
    host.appendChild(row);
    if (help) {
      l.setAttribute("data-info-label", "");
      attachCardInfo(row, {
        label: `About ${label}`,
        content: infoContent({ title: label, description: help }),
      });
    }
  }

  // Drill-through: the two figures with a dedicated page behind them.
  const links = document.createElement("div");
  links.style.cssText = "display:flex; flex-wrap:wrap; gap:var(--bn-space-2); margin-top:var(--bn-space-4);";
  const mkLink = (text, href) => {
    const a = document.createElement("a");
    a.className = "btn btn-secondary";
    a.style.cssText = "min-height:44px; display:inline-flex; align-items:center; font-size:var(--bn-text-sm);";
    a.textContent = text;
    a.href = href;
    return a;
  };
  const gid = encodeURIComponent(groupId);
  links.appendChild(mkLink("All payments", `manage_payments.html?groupId=${gid}&tab=recent`));
  links.appendChild(mkLink("Full accounting", `analytics.html?groupId=${gid}`));
  host.appendChild(links);
}

/* ── Group Health building blocks ────────────────────────────────────────────
   Every figure below is rendered from a server-formatted string or a
   server-computed percentage. Nothing here divides, sums or compares money —
   the widths are drawn from percentages the API already worked out.

   The streams are a CATEGORICAL encoding (identity: which obligation), in fixed order and
   never cycled: petrol (brand), green, stone. Every stream also carries a text label and a
   legend, so colour is never the only cue (UI v2 palette; gold retired).
──────────────────────────────────────────────────────────────────────────── */

/** Fixed stream order and colour. Never cycled, never reassigned by rank. */
const HEALTH_STREAM_COLORS = {
  seed_money: "#0E5E6F",
  monthly_contribution: "#15803D",
  loan_repayments: "#57534E",
  service_fee: "#A8A29E",
};

/**
 * A titled divider inside the health card.
 * @param {string} title
 * @param {string} note
 * @return {HTMLElement}
 */
function healthSectionTitle(title, note) {
  const wrap = document.createElement("div");
  wrap.className = "health-section-title";
  const h = document.createElement("h3");
  h.textContent = title;
  wrap.appendChild(h);
  if (note) {
    const p = document.createElement("p");
    p.textContent = note;
    wrap.appendChild(p);
  }
  return wrap;
}

/**
 * One collection stream: collected of target, with its own progress bar.
 * @param {Object} s a `streams[]` entry from payments.collections
 * @return {HTMLElement}
 */
function streamTile(s) {
  const pct = Number(s.percentCollected) || 0;
  const color = HEALTH_STREAM_COLORS[s.key] || "var(--bn-gray)";
  /* NOTHING WAS DUE this period. Seed money falls due once, so in any other
     month its target is legitimately zero — and "MWK 0.00 of MWK 0.00 · 0%"
     reads as a failure to collect, while "MWK 31,500.00 of MWK 0.00 · 100%"
     (seed banked in a month it was not due) is simply nonsense. Both are
     stated in words instead. */
  const noTarget = toMinor(s.target) === 0;

  const tile = document.createElement("div");
  tile.className = "health-stream";

  const head = document.createElement("div");
  head.className = "health-stream-head";
  const dot = document.createElement("span");
  dot.className = "health-stream-dot";
  dot.style.background = color;
  const name = document.createElement("span");
  name.className = "health-stream-name";
  name.textContent = s.label;
  const pctEl = document.createElement("span");
  pctEl.className = "health-stream-pct";
  // Same rule as the badge: money that came in is never reported as 0%.
  // A percentage of nothing is meaningless, so it is omitted rather than faked.
  pctEl.textContent = noTarget ? "—" : (pct === 0 && s.hasCollected ? "<1%" : `${pct}%`);
  head.append(dot, name, pctEl);

  const track = document.createElement("div");
  track.className = "health-stream-track";
  const fill = document.createElement("div");
  fill.className = "health-stream-fill";
  // Draw a hairline for a nonzero-but-tiny collection, so "something came in"
  // is visible rather than an empty bar contradicting the figure beside it.
  // No target ⇒ no bar. A full bar against nothing due would read as a
  // completed collection that never existed.
  fill.style.width = noTarget ? "0%" : `${s.hasCollected ? Math.max(2, Math.min(100, pct)) : 0}%`;
  fill.style.background = color;
  track.appendChild(fill);

  const figures = document.createElement("div");
  figures.className = "health-stream-figures";
  const got = document.createElement("strong");
  got.textContent = formatCurrency(s.collected);
  const of = document.createElement("span");
  of.textContent = noTarget
    ? (s.hasCollected ? " collected — none was due this period" : " — nothing due this period")
    : ` of ${formatCurrency(s.target)}`;
  figures.append(got, of);

  tile.append(head, track, figures);

  if (!noTarget && Number(s.outstanding) > 0) {
    const short = document.createElement("div");
    short.className = "health-stream-short";
    short.textContent = `${formatCurrency(s.outstanding)} still to collect`;
    tile.appendChild(short);
  }
  return tile;
}

/**
 * Month-by-month collections, three bars per month, each against its target.
 *
 * The target is drawn as an outlined ghost BEHIND the collected bar, so a
 * shortfall reads as shape rather than needing two numbers compared by eye.
 * @param {Array<Object>} months `months[]` from payments.collections
 * @return {HTMLElement}
 */
function collectionsChart(months) {
  const streams = [
    ["seed", "Seed", "seed_money"],
    ["monthly", "Monthly", "monthly_contribution"],
    ["loans", "Loans", "loan_repayments"],
  ];

  // Tallest value anywhere sets the scale, so the three streams stay comparable
  // month to month. Reading heights only — no money arithmetic.
  let max = 0;
  months.forEach((m) => {
    streams.forEach(([k]) => {
      max = Math.max(max, Number(m[k].collected) || 0, Number(m[k].target) || 0);
    });
  });

  const wrap = document.createElement("div");
  wrap.className = "health-chart-wrap";

  const legend = document.createElement("div");
  legend.className = "health-chart-legend";
  streams.forEach(([, label, key]) => {
    const item = document.createElement("span");
    item.className = "health-legend-item";
    const dot = document.createElement("span");
    dot.className = "health-legend-dot";
    dot.style.background = HEALTH_STREAM_COLORS[key];
    const txt = document.createElement("span");
    txt.textContent = label;
    item.append(dot, txt);
    legend.appendChild(item);
  });
  const ghost = document.createElement("span");
  ghost.className = "health-legend-item";
  const ghostBox = document.createElement("span");
  ghostBox.className = "health-legend-ghost";
  const ghostTxt = document.createElement("span");
  ghostTxt.textContent = "Target";
  ghost.append(ghostBox, ghostTxt);
  legend.appendChild(ghost);
  wrap.appendChild(legend);

  const scroll = document.createElement("div");
  scroll.className = "health-chart-scroll";
  const plot = document.createElement("div");
  plot.className = "health-chart";

  months.forEach((m) => {
    const col = document.createElement("div");
    col.className = "health-chart-month";

    const bars = document.createElement("div");
    bars.className = "health-chart-bars";
    streams.forEach(([k, label, key]) => {
      const got = Number(m[k].collected) || 0;
      const target = Number(m[k].target) || 0;

      const slot = document.createElement("div");
      slot.className = "health-chart-slot";
      // Full figures on hover AND to assistive tech; the month label plus the
      // legend carry identity without needing colour vision.
      slot.title = `${label} — ${m.month}: ${formatCurrency(m[k].collected)} collected of ${formatCurrency(m[k].target)} target`;
      slot.setAttribute("aria-label", slot.title);

      // No target that month (no loan instalment fell due, seed is not owed
      // again) means NO ghost. A zero-height box still paints its dashed border
      // as a 3px smudge on the baseline, which read as a stray mark under every
      // month rather than as "nothing was due".
      if (target > 0 && max > 0) {
        const ghostBar = document.createElement("div");
        ghostBar.className = "health-chart-ghost";
        ghostBar.style.height = `${(target / max) * 100}%`;
        slot.appendChild(ghostBar);
      }

      const bar = document.createElement("div");
      bar.className = "health-chart-bar";
      bar.style.height = max > 0 ? `${Math.max((got / max) * 100, got > 0 ? 3 : 0)}%` : "0%";
      bar.style.background = HEALTH_STREAM_COLORS[key];

      slot.appendChild(bar);
      bars.appendChild(slot);
    });

    const lbl = document.createElement("div");
    lbl.className = "health-chart-label";
    lbl.textContent = m.label;

    col.append(bars, lbl);
    plot.appendChild(col);
  });

  scroll.appendChild(plot);
  wrap.appendChild(scroll);
  return wrap;
}

/* ── J13: record a payment without leaving the dashboard ─────────────────────
   The admin previously had to navigate to manage_payments.html to bank cash a
   member handed over. This modal does it in place.

   MONEY RULES OBSERVED:
   - What each obligation still owes comes from payments.obligations with the
     admin `uid` override (server-computed, penalties included). The browser
     never works out what is due.
   - The amount field is PRE-FILLED from that server figure but stays editable:
     admins legitimately record partial and advance payments (standing decision,
     section 6 "Admin payment panel").
   - Recording files a PENDING claim; it does not bank money. Approval is still a
     separate, deliberate step — which is now also on this page.
──────────────────────────────────────────────────────────────────────────── */

/** Member the record-payment modal is currently filing against. */
let recordPaymentTarget = null;

/**
 * Open the record-payment modal for one member.
 * @param {string} memberId
 * @param {string} memberName
 * @param {Object} [prefill]  Optional {paymentType, month} to preselect.
 */
async function openRecordPaymentModal(memberId, memberName, prefill) {
  if (!currentGroup || !currentGroup.groupId) {
    showToast("Please select a group first", "warning");
    return;
  }
  const overlay = document.getElementById("recordPaymentOverlay");
  const body = document.getElementById("recordPaymentBody");
  const titleEl = document.getElementById("recordPaymentTitleText");
  if (!overlay || !body) return;

  recordPaymentTarget = { memberId: String(memberId), memberName: String(memberName || "Member") };
  if (titleEl) titleEl.textContent = `Record Payment — ${recordPaymentTarget.memberName}`;
  overlay.classList.add("open");
  document.body.style.overflow = "hidden";
  renderStatModalLoading(body);

  try {
    // The admin uid-override: the server enforces the privilege and that the uid
    // really belongs to this group. A plain member asking for someone else 403s.
    const data = await apiGet("payments.obligations", {
      groupId: currentGroup.groupId,
      uid: recordPaymentTarget.memberId,
    });
    renderRecordPaymentForm(body, data, prefill);
  } catch (error) {
    body.replaceChildren();
    const p = document.createElement("p");
    p.className = "stat-modal-empty-text";
    p.textContent =
      error instanceof ApiError && error.message
        ? error.message
        : "Could not load what this member owes.";
    body.appendChild(p);
  }
}

/**
 * Flatten the server's obligations payload into selectable rows.
 * Only obligations with something still outstanding are offered — there is no
 * sense recording against a settled month.
 * @param {Object} data  payments.obligations response
 * @returns {Array<Object>}
 */
function recordPaymentOptions(data) {
  /* SHAPE (verified against a live response, not assumed): payments.obligations
     returns seedMoney / serviceFee / monthlyContributions at the TOP level, and
     the months live at monthlyContributions.months — there is no `obligations`
     wrapper and no top-level `months`. Reading a wrapper that does not exist is
     why this form first rendered "nothing outstanding" for a member who owed
     MWK 200,000.00. */
  const d = data || {};
  const rows = [];
  const owed = (o) => (o && o.arrears != null ? String(o.arrears) : "0.00");
  const push = (o, type, label, month) => {
    if (!o) return;
    if (toMinor(owed(o)) <= 0) return;
    rows.push({
      type,
      month: month || null,
      label,
      owedStr: owed(o),
      // Seed money carries a timestamp ("2025-10-01 00:00:00"); show the date.
      dueDate: o.dueDate ? String(o.dueDate).slice(0, 10) : null,
      penaltyStr:
        o.penalty && o.penalty.amountOutstanding != null
          ? String(o.penalty.amountOutstanding)
          : "0.00",
    });
  };
  // Seed money first — it is the cycle-entry obligation and is due before
  // monthly contributions run (section 6, "the basics").
  push(d.seedMoney, "seed_money", "Seed Money", null);
  push(d.serviceFee, "service_fee", "Service Fee", null);
  // Cycle months only (owed now, or a later cycle month paid ahead): a month
  // outside the group's cycle was never owed, whatever its arrears field says.
  for (const m of cycleMonths(d)) {
    push(m, "monthly_contribution", `Monthly Contribution — ${m.month}`, m.month);
  }
  return rows;
}

/**
 * Render the record-payment form. Every figure printed here is a server string.
 * @param {HTMLElement} body
 * @param {Object} data
 * @param {Object} [prefill]
 */
function renderRecordPaymentForm(body, data, prefill) {
  body.replaceChildren();
  const options = recordPaymentOptions(data);

  if (!options.length) {
    const p = document.createElement("p");
    p.className = "stat-modal-empty-text";
    p.textContent = `${recordPaymentTarget.memberName} has nothing outstanding — there is nothing to record.`;
    body.appendChild(p);
    return;
  }

  const field = (labelText, control) => {
    const wrap = document.createElement("div");
    wrap.style.cssText = "margin-bottom: var(--bn-space-4);";
    const l = document.createElement("label");
    l.textContent = labelText;
    l.style.cssText =
      "display:block; font-size:var(--bn-text-sm); font-weight:600; margin-bottom:var(--bn-space-2); color:var(--bn-gray-700);";
    if (control.id) l.setAttribute("for", control.id);
    wrap.appendChild(l);
    wrap.appendChild(control);
    return wrap;
  };
  const inputCss =
    "width:100%; padding:var(--bn-space-3); border:1px solid var(--bn-gray-300); " +
    "border-radius:var(--bn-radius-md); font-family:var(--bn-font-sans); font-size:var(--bn-text-base); min-height:44px;";

  // What are we paying?
  const select = document.createElement("select");
  select.id = "recordPaymentObligation";
  select.style.cssText = inputCss;
  options.forEach((o, i) => {
    const opt = document.createElement("option");
    opt.value = String(i);
    // textContent, never innerHTML — month/label are server-sourced strings.
    opt.textContent = `${o.label} — ${formatCurrency(o.owedStr)} outstanding`;
    select.appendChild(opt);
  });
  body.appendChild(field("Which obligation?", select));

  // How much? Pre-filled from the server's outstanding figure for that row.
  const amount = document.createElement("input");
  amount.id = "recordPaymentAmount";
  amount.type = "number";
  amount.min = "0";
  amount.step = "0.01";
  amount.style.cssText = inputCss;
  body.appendChild(field("Amount received", amount));

  // Context line: due date + any live penalty on the selected obligation.
  const context = document.createElement("p");
  context.style.cssText =
    "font-size:var(--bn-text-sm); color:var(--bn-gray); margin:calc(-1 * var(--bn-space-2)) 0 var(--bn-space-4);";
  body.appendChild(context);

  const syncToSelection = () => {
    const o = options[Number(select.value) || 0];
    if (!o) return;
    amount.value = o.owedStr;
    const bits = [];
    if (o.dueDate) bits.push(`Due ${o.dueDate}`);
    if (toMinor(o.penaltyStr) > 0) {
      bits.push(`${formatCurrency(o.penaltyStr)} late penalty outstanding`);
    }
    bits.push("Editable — record a part payment if that is what was handed over");
    context.textContent = bits.join(" · ");
  };
  select.addEventListener("change", syncToSelection);

  // Honour a prefill from the card the admin clicked, so the form opens on the
  // obligation they were actually looking at.
  if (prefill && prefill.paymentType) {
    const idx = options.findIndex(
      (o) =>
        o.type === prefill.paymentType &&
        (!prefill.month || String(o.month) === String(prefill.month)),
    );
    if (idx >= 0) select.value = String(idx);
  }
  syncToSelection();

  const method = document.createElement("select");
  method.id = "recordPaymentMethod";
  method.style.cssText = inputCss;
  [
    ["cash", "Cash"],
    ["bank_transfer", "Bank transfer"],
    ["mobile_money", "Mobile money"],
    ["other", "Other"],
  ].forEach(([v, t]) => {
    const o = document.createElement("option");
    o.value = v;
    o.textContent = t;
    method.appendChild(o);
  });
  body.appendChild(field("How was it paid?", method));

  const notes = document.createElement("input");
  notes.id = "recordPaymentNotes";
  notes.type = "text";
  notes.placeholder = "Optional — e.g. handed over at the meeting";
  notes.style.cssText = inputCss;
  body.appendChild(field("Note (optional)", notes));

  const hint = document.createElement("p");
  hint.style.cssText =
    "font-size:var(--bn-text-sm); color:var(--bn-gray); margin-bottom:var(--bn-space-4);";
  hint.textContent =
    "This files the payment as pending. It is not counted as collected until it is approved.";
  body.appendChild(hint);

  const submit = document.createElement("button");
  submit.className = "stat-modal-action-btn stat-modal-action-btn-primary";
  submit.style.cssText = "width:100%; min-height:44px;";
  const submitLabel = document.createElement("span");
  submitLabel.textContent = "Record payment";
  submit.appendChild(submitLabel);
  submit.addEventListener("click", () => submitRecordPayment(options, select, amount, method, notes, submit));
  body.appendChild(submit);
}

/**
 * File the claim. Sends the admin's typed amount as a string — no client maths.
 */
async function submitRecordPayment(options, select, amount, method, notes, submit) {
  const chosen = options[Number(select.value) || 0];
  if (!chosen || !recordPaymentTarget) return;

  const raw = String(amount.value || "").trim();
  if (!raw || !(Number(raw) > 0)) {
    showToast("Enter the amount that was received", "warning");
    amount.focus();
    return;
  }

  submit.disabled = true;
  submit.querySelector("span").textContent = "Recording…";
  try {
    await apiPost("payments.record", {
      groupId: currentGroup.groupId,
      targetUid: recordPaymentTarget.memberId,
      paymentType: chosen.type,
      month: chosen.type === "monthly_contribution" ? chosen.month : undefined,
      amount: raw,
      paymentMethod: String(method.value || "cash"),
      notes: String(notes.value || "").trim() || undefined,
    });
    showToast(
      `Recorded ${formatCurrency(raw)} for ${recordPaymentTarget.memberName} — approve it below`,
      "success",
    );
    closeRecordPaymentModal();
    await loadDashboardAfterGroupSelection();

    /* SHOW THE APPROVAL STEP IMMEDIATELY.
       Recording files a PENDING claim — deliberately, because recording and
       banking are different acts and an admin recording a payment is not the
       same as confirming the money arrived. But the admin was then told
       "awaiting approval" and left to go and find it, which is how claims sat
       unapproved. The approval is still a separate, deliberate step; it is
       just no longer hidden. Opened AFTER the reload so the new row is in the
       list this panel builds from. */
    openStatModal("pending");
  } catch (error) {
    submit.disabled = false;
    submit.querySelector("span").textContent = "Record payment";
    showToast(
      error instanceof ApiError && error.message
        ? error.message
        : "Could not record that payment",
      "error",
    );
  }
}

/** Close the record-payment modal and release the scroll lock. */
window.closeRecordPaymentModal = function closeRecordPaymentModal() {
  const overlay = document.getElementById("recordPaymentOverlay");
  if (overlay) overlay.classList.remove("open");
  // Only release the page scroll if no other modal is still up.
  const statOpen = document.getElementById("statModalOverlay");
  if (!statOpen || !statOpen.classList.contains("open")) {
    document.body.style.overflow = "";
  }
  recordPaymentTarget = null;
};

window.closeRecordPaymentOnOverlay = function closeRecordPaymentOnOverlay(event) {
  if (event.target && event.target.id === "recordPaymentOverlay") {
    window.closeRecordPaymentModal();
  }
};

/**
 * Build the inline "Approve" button for a pending PAYMENT claim (J13).
 * @param {Object} item
 * @returns {HTMLButtonElement}
 */
function makeApproveBtn(item) {
  const btn = document.createElement("button");
  btn.className = "stat-modal-action-btn stat-modal-action-btn-primary";
  const span = document.createElement("span");
  span.textContent = "Approve";
  btn.appendChild(span);
  btn.addEventListener("click", () => settlePendingPayment(item, "approve", btn));
  return btn;
}

/**
 * Build the inline "Reject" button for a pending PAYMENT claim (J13).
 * @param {Object} item
 * @returns {HTMLButtonElement}
 */
function makeRejectBtn(item) {
  const btn = document.createElement("button");
  btn.className = "stat-modal-action-btn stat-modal-action-btn-secondary";
  const span = document.createElement("span");
  span.textContent = "Reject";
  btn.appendChild(span);
  btn.addEventListener("click", () => settlePendingPayment(item, "reject", btn));
  return btn;
}

/**
 * Approve or reject a pending payment claim from the dashboard, then refresh
 * so the stat cards and the modal cannot disagree with the server.
 *
 * The server re-checks the caller's group role on both endpoints; this is a
 * convenience surface, never the gate. No money is computed here — approving
 * banks the amount the member already claimed, and the server settles any
 * penalty portion itself (payments.approve returns `penaltySettled`).
 *
 * @param {Object} item      Row from buildPendingItems() ({id, name, amountStr}).
 * @param {string} action    'approve' | 'reject'
 * @param {HTMLButtonElement} btn
 */
async function settlePendingPayment(item, action, btn) {
  const paymentId = item && item.id ? String(item.id) : "";
  if (!paymentId) return;

  let rejectionReason = "";
  if (action === "reject") {
    // Both reject endpoints 422 on an empty reason, so ask before spending a
    // request — and the member is told why their claim was turned down.
    const answer = window.prompt(
      `Why is ${item.name}'s payment of ${formatCurrency(item.amountStr || "0.00")} being rejected?`,
      "",
    );
    if (answer === null) return; // cancelled — do nothing
    rejectionReason = String(answer).trim();
    if (!rejectionReason) {
      showToast("A reason is required to reject a payment", "warning");
      return;
    }
  }

  // Freeze BOTH buttons in the row: a double-tap on Approve must not file twice.
  const row = btn.closest(".stat-modal-item-actions") || btn.parentElement;
  const siblings = row ? [...row.querySelectorAll("button")] : [btn];
  siblings.forEach((b) => { b.disabled = true; });
  btn.querySelector("span").textContent = action === "approve" ? "Approving…" : "Rejecting…";

  try {
    if (action === "approve") {
      await apiPost("payments.approve", { paymentId });
      showToast(`Approved ${item.name}'s payment`, "success");
    } else {
      await apiPost("payments.reject", { paymentId, rejectionReason });
      showToast(`Rejected ${item.name}'s payment`, "success");
    }
    // Re-read from the server rather than mutating local state, so the Pending
    // tile, the Collections tile and this list all move together.
    await loadDashboardAfterGroupSelection();
    openStatModal("pending");
  } catch (error) {
    siblings.forEach((b) => { b.disabled = false; });
    btn.querySelector("span").textContent = action === "approve" ? "Approve" : "Reject";
    const msg =
      error instanceof ApiError && error.message
        ? error.message
        : "Could not complete that — please try again";
    showToast(msg, "error");
  }
}

/**
 * Navigate straight to the management page for a stat type (card click).
 * @param {string} type
 */
window.navigateToStatPage = function navigateToStatPage(type) {
  if (!currentGroup || !currentGroup.groupId) {
    showToast("Please select a group first", "warning");
    return;
  }
  const groupId = currentGroup.groupId;
  const pageMap = {
    arrears: `manage_payments.html?groupId=${encodeURIComponent(groupId)}&tab=arrears`,
    collections: `manage_payments.html?groupId=${encodeURIComponent(groupId)}&tab=recent`,
    pending: `manage_payments.html?groupId=${encodeURIComponent(groupId)}&tab=pending`,
    loans: `manage_loans.html?groupId=${encodeURIComponent(groupId)}&tab=active`,
  };
  const url = pageMap[type];
  if (url) window.location.href = url;
  else openStatModal(type);
};

/* ------------------------------------------------------------------ *
 * Event wiring, nav, logout
 * ------------------------------------------------------------------ */

/**
 * Wire the static buttons/menus that exist independent of loaded data.
 */
function setupEventListeners() {
  document
    .getElementById("logoutBtnSidebar")
    ?.addEventListener("click", handleLogout);
  document.getElementById("logoutBtn")?.addEventListener("click", handleLogout);

  // The "Switch to User View" affordances are plain <a href="user_dashboard.html">
  // links injected by nav_sql.js (no id assigned there) — target them by the
  // href they're built with rather than an id that doesn't exist in the DOM.
  document
    .querySelector('a.sidebar-nav-item[href="user_dashboard.html"]')
    ?.addEventListener("click", () => {
      window.location.href = "user_dashboard.html";
    });
  document
    .querySelector('a.mobile-nav-item[href="user_dashboard.html"]')
    ?.addEventListener("click", (e) => {
      e.preventDefault();
      window.location.href = "user_dashboard.html";
    });

  const sidebarUser = document.getElementById("sidebarUser");
  if (sidebarUser) {
    sidebarUser.addEventListener("click", (e) => {
      if (e.target.closest("a") || e.target.closest("button")) return;
      e.stopPropagation();
    });
  }
  const statOverlay = document.getElementById("statModalOverlay");
  statOverlay?.addEventListener("click", (e) => {
    if (e.target === statOverlay) closeStatModal();
  });
  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape") closeStatModal();
  });

  document
    .getElementById("collectionTrendsRangeSelect")
    ?.addEventListener("change", () => renderCollectionTrends());

  // Month/period filter — defaults to the current month; re-scopes ONLY the
  // Collections stat tile (client-side re-aggregation of the cached payments
  // list, see applyDashboardMonthFilter).
  const monthFilter = document.getElementById("dashboardMonthFilter");
  if (monthFilter) {
    monthFilter.value = MONTHS[new Date().getMonth()];
    monthFilter.addEventListener("change", applyDashboardMonthFilter);
  }

  setupStatCardPopovers();
  setupCardTitleHelpers();
}

/**
 * A "?" after the title of each section card, saying what the card counts, from where and for
 * which period. The text is fixed (no figures), so it is built once at start-up.
 */
function setupCardTitleHelpers() {
  const specs = [
    {
      cardId: "duePaymentsCard",
      title: "Members who owe",
      description:
        "Members with an overdue balance of any age (overdue contributions plus penalties), largest amount first, top 6 shown. Figures come from the group's obligations as of today, not from one month.",
    },
    {
      cardId: "groupHealthCard",
      title: "Group health",
      description:
        "Collections by type against what was due, month by month, and the group's main positions. Collections follow the month picked at the top of the page; balances such as loans outstanding are as of today.",
    },
    {
      cardId: "collectionTrendsCard",
      title: "Collection trends",
      description:
        "Verified contributions collected and loans paid out, month by month, for the range picked in the card header. Only payments an admin has verified are counted.",
    },
    {
      cardId: "needsAttentionCard",
      title: "Needs attention",
      description:
        "Work waiting on an admin, all periods: payments members have uploaded, loan requests, and members with an overdue balance. Each row opens the page that holds those rows.",
    },
  ];
  for (const s of specs) {
    const card = document.getElementById(s.cardId);
    if (!card) continue;
    attachCardInfo(card, {
      label: `About ${s.title}`,
      content: infoContent({ title: s.title, description: s.description }),
    });
  }
}

/**
 * Wire the "?" on the four figure cards (each card is a link to the rows behind it). The panel
 * is built when it opens, so it always reflects the latest data and the month filter.
 */
function setupStatCardPopovers() {
  [
    ["statCollections", "collections", "Collections"],
    ["statLoans", "loans", "Active loans"],
    ["statPending", "pending", "Pending"],
    ["statArrears", "arrears", "Contributions overdue"],
  ].forEach(([cardId, key, label]) => {
    const card = document.getElementById(cardId);
    if (!card) return;
    // The card is a link; the "?" is a separate button inside the label that explains the
    // figure and never follows the link (card_info.js stops the click).
    attachCardInfo(card, {
      label: `About ${label}`,
      // Built at OPEN time so the panel always reflects the latest loaded data (and the month
      // filter) without re-attaching.
      content: (host) => {
        const spec = STAT_CARD_INFO[key];
        if (!spec) {
          return infoContent({
            title: label,
            description: "No details are available for this card.",
          })(host);
        }
        return infoContent({
          title: spec.title,
          description: spec.description,
          rows: spec.rows(),
          action: {
            label: spec.actionLabel,
            onClick: () => openStatModal(spec.modal),
          },
        })(host);
      },
    });
  });
}

/**
 * The four admin stat cards, described ONE way.
 *
 * Every panel answers the same three questions in the same order — what the
 * figure is, what it means, and where the number came from — and then offers a
 * route into the underlying detail. Previously each card hand-built its own
 * body: some listed per-member rows, some a sentence, none offered a way
 * through to the breakdown, and two of them re-summed money in the browser.
 *
 * MONEY HERE IS READ, NEVER ADDED. Each row quotes a figure the server already
 * totalled (`payments.list` summary, `payments.groupArrears`, `loans.list`
 * summary). Counts are counts, not money, so counting rows is fine.
 */
const STAT_CARD_INFO = {
  collections: {
    title: "Collections",
    description:
      "Money members have paid in that an admin has verified. The card shows the month picked at the top of the page; the Verified collections row below covers all periods. A payment a member has uploaded but nobody has approved yet is not counted here; it sits under Pending.",
    modal: "collections",
    actionLabel: "See who has paid →",
    rows: () => {
      const s = groupData.summary || {};
      return [
        {
          label: "Verified collections, all periods",
          value: formatCurrency(s.verifiedCollected ?? "0.00"),
          // Per-member figures come from the SERVER (payments.memberBreakdown),
          // never from re-adding payment rows in the browser.
          detail: () => memberBreakdownDetail("collections"),
          detailLabel: "Show who the money came from",
        },
        {
          label: "Awaiting approval",
          value: formatCurrency(s.pending ?? "0.00"),
          detail: () => pendingPaymentsDetail(),
          detailLabel: "Show what is awaiting approval",
        },
        {
          label: "Members who have paid",
          value: String(countMembersWithVerifiedPayment()),
          detail: () => memberBreakdownDetail("collections"),
          detailLabel: "Show which members have paid",
        },
      ];
    },
  },
  loans: {
    title: "Active loans",
    description:
      "Loans that have been approved or disbursed and are not yet fully repaid. Received is the money handed over; balance is what is still owed on it.",
    modal: "loans",
    actionLabel: "See each active loan →",
    rows: () => {
      const s = groupData.loansSummary || {};
      // Per-loan rows: each figure is that loan's OWN server field, listed —
      // not a total re-derived here.
      const perLoan = (field) => () =>
        groupData.loans
          .filter((l) => isActiveLoan(l.status))
          .map((l) => [
            l.borrowerName || "Unknown borrower",
            formatCurrency(l[field] ?? "0.00"),
          ]);
      return [
        {
          label: "Active loans",
          value: String(groupData.loans.filter((l) => isActiveLoan(l.status)).length),
          detail: () =>
            groupData.loans
              .filter((l) => isActiveLoan(l.status))
              .map((l) => [
                `${l.borrowerName || "Unknown borrower"}${l.loanNumber ? ` (${l.loanNumber})` : ""}`,
                formatCurrency(l.remainingBalance ?? "0.00"),
              ]),
          detailLabel: "Show each active loan",
        },
        {
          label: "Money handed out",
          value: formatCurrency(s.activePrincipal ?? "0.00"),
          detail: perLoan("approvedAmount"),
          detailLabel: "Show what each borrower received",
        },
        {
          label: "Still owed",
          value: formatCurrency(s.activeBalance ?? "0.00"),
          detail: perLoan("remainingBalance"),
          detailLabel: "Show what each borrower still owes",
        },
      ];
    },
  },
  pending: {
    title: "Pending approvals",
    description:
      "Things waiting on an admin decision: payments members say they have made, and loans they have requested. Nothing here has affected the group's money yet.",
    modal: "pending",
    actionLabel: "Review what is waiting →",
    rows: () => {
      const s = groupData.summary || {};
      const payments = groupData.payments.filter(
        (p) => String(p.approvalStatus) === "pending",
      ).length;
      const loans = groupData.loans.filter((l) => String(l.status) === "pending").length;
      return [
        {
          label: "Payments to verify",
          value: String(payments),
          detail: () => pendingPaymentsDetail(),
          detailLabel: "Show the payments awaiting a decision",
        },
        {
          label: "Value awaiting approval",
          value: formatCurrency(s.pending ?? "0.00"),
          detail: () => pendingPaymentsDetail(),
          detailLabel: "Show what makes up the pending value",
        },
        {
          label: "Loan requests to decide",
          value: String(loans),
          detail: () =>
            groupData.loans
              .filter((l) => String(l.status) === "pending")
              .map((l) => [
                l.borrowerName || "Unknown borrower",
                formatCurrency(l.principalAmount ?? "0.00"),
              ]),
          detailLabel: "Show the loan requests waiting",
        },
      ];
    },
  },
  arrears: {
    title: "Contributions overdue",
    description:
      "Contributions, seed money and service fees past their due date and not yet paid, as of today. Late fees are NOT in this figure; they are shown on their own line below. Amounts that are not yet due are not included. This also counts obligations nobody has recorded a payment against, not just late payment rows. Payments and Sheet view show the same overdue figure.",
    modal: "arrears",
    actionLabel: "See who owes what →",
    rows: () => {
      const ga = groupData.groupArrears;
      if (!ga) {
        return [["Breakdown", "Unavailable right now"]];
      }
      return [
        {
          label: "Overdue",
          value: formatCurrency(ga.arrears ?? "0.00"),
          detail: () => memberBreakdownDetail("arrears"),
          detailLabel: "Show what each member has overdue",
        },
        ["Late fees", formatCurrency(ga.penaltyAccrued ?? "0.00")],
        ["Overdue + late fees", formatCurrency(ga.totalArrears ?? "0.00")],
        // membersInArrears, NOT memberCount — the latter is every active member
        // the server considered, so labelling it "behind" told an admin the whole
        // group was in arrears. This matches the row count in the breakdown modal.
        {
          label: "Members behind",
          value: `${ga.membersInArrears ?? 0} of ${ga.memberCount ?? 0}`,
          detail: () => memberBreakdownDetail("arrears"),
          detailLabel: "Show which members are behind",
        },
      ];
    },
  },
};

/**
 * Per-member second level for an info-panel row: "who is behind this figure".
 *
 * Reads payments.memberBreakdown — the SAME admin-gated endpoint the Arrears
 * and Collections modals use, which returns the rows AND their total from one
 * server pass. The alternative (grouping payment rows by member in the browser
 * and adding them up) is exactly the client-side money math that produced the
 * wrong arrears figure on this page, so it is not done here.
 *
 * Cached per figure for the life of the page load: expanding the same row twice
 * must not cost two requests.
 *
 * @param {string} figure 'arrears' | 'collections'
 * @return {Promise<Array<Array<string>>>} [memberName, amount] pairs
 */
const memberBreakdownDetailCache = new Map();
async function memberBreakdownDetail(figure) {
  if (!currentGroup || !currentGroup.groupId) return [];
  const key = `${currentGroup.groupId}:${figure}`;
  if (memberBreakdownDetailCache.has(key)) {
    return memberBreakdownDetailCache.get(key);
  }
  const promise = (async () => {
    const data = await apiGet("payments.memberBreakdown", {
      groupId: currentGroup.groupId,
      figure,
    });
    // The payload key is `members` (alongside figure/total/memberCount) — NOT
    // `rows`. Verified against a live response.
    const rows = Array.isArray(data && data.members) ? data.members : [];
    // Arrears: overdue first, late fees beside it (C1a) — both server strings.
    return rows.map((r) => [
      r.memberName || "Unknown member",
      figure === "arrears" && r.overdue != null
        ? formatCurrency(r.overdue)
          + (toMinor(r.lateFees) > 0 ? ` + ${formatCurrency(r.lateFees)} late fees` : "")
        : formatCurrency(r.amount != null ? r.amount : "0.00"),
    ]);
  })();
  memberBreakdownDetailCache.set(key, promise);
  // A failed lookup must not be cached as a permanent empty list.
  promise.catch(() => memberBreakdownDetailCache.delete(key));
  return promise;
}

/**
 * Second level for the pending rows: which member, what type, how much.
 * Each amount is that payment row's own server field — nothing is totalled.
 * @return {Array<Array<string>>}
 */
function pendingPaymentsDetail() {
  return groupData.payments
    .filter((p) => String(p.approvalStatus) === "pending")
    .map((p) => [
      `${memberNameById.get(String(p.uid)) || "Unknown member"} · ${paymentTypeLabel(p.paymentType)}`,
      formatCurrency(p.amountPaid ?? "0.00"),
    ]);
}

/** How many distinct members have at least one verified payment. A COUNT, not money. */
function countMembersWithVerifiedPayment() {
  const seen = new Set();
  for (const p of groupData.payments) {
    if (isVerifiedPayment(p)) seen.add(String(p.uid));
  }
  return seen.size;
}

/*
 * renderCollectionsPopover / renderActiveLoansPopover / renderPendingPopover /
 * renderArrearsPopover / appendPopoverLines used to live here. Each hand-built its
 * own popover body, so the four cards read differently, none offered a route to the
 * detail behind the number, and two of them re-summed money per member in the
 * browser (A2). They are replaced by STAT_CARD_INFO above, which describes all four
 * cards one way and quotes server totals. Do not reintroduce them.
 */

/**
 * Show/hide the "Switch to User View" affordance based on admin membership.
 */
function updateMobileNavUserView() {
  const el = document.querySelector('a.mobile-nav-item[href="user_dashboard.html"]');
  if (el) el.style.display = adminGroups.length > 0 ? "flex" : "none";
}

/**
 * Update the URL's groupId query param without a navigation.
 * @param {string} groupId
 */
function updateURLWithGroup(groupId) {
  if (!groupId) return;
  const url = new URL(window.location.href);
  url.searchParams.set("groupId", groupId);
  window.history.replaceState({}, "", url);
}

/**
 * Update the topbar title with the current group's name (built from nodes).
 */
function updateTopbarGroupName() {
  const topbarTitle = document.querySelector(".topbar-title");
  if (!topbarTitle || !currentGroup) return;
  topbarTitle.replaceChildren();

  const name = document.createElement("span");
  name.className = "topbar-title-main";
  name.textContent = document.body.dataset.navPageTitle || "Dashboard";

  const sub = document.createElement("span");
  sub.className = "topbar-title-sub";
  const today = new Date().toLocaleDateString("en-US", {
    weekday: "long",
    year: "numeric",
    month: "long",
    day: "numeric",
  });
  sub.textContent = `${currentGroup.groupName || "Group"} \u00B7 ${today}`;

  topbarTitle.appendChild(name);
  topbarTitle.appendChild(sub);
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
 * Human label for a payment type.
 * @param {string} type
 * @return {string}
 */
function paymentTypeLabel(type) {
  return (
    {
      seed_money: "Seed Money",
      monthly_contribution: "Monthly Contribution",
      service_fee: "Service Fee",
    }[String(type)] || String(type)
  );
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
 * Escape a hard-coded literal before it enters innerHTML (defence in depth; these
 * are never server data, but the escaping keeps the pie-chart builder honest).
 * @param {string} s
 * @return {string}
 */
function escapeStatic(s) {
  return String(s)
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;");
}

/**
 * Show a toast, matching the shared pattern (never alert()).
 * @param {string} message
 * @param {string} type
 */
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

/**
 * Toggle the full-page spinner.
 * @param {boolean} show
 */
function showSpinner(show) {
  const spinner = document.getElementById("spinner");
  if (!spinner) return;
  if (show) {
    // Populate the group name in the loader for a branded loading experience
    const nameEl = document.getElementById("spinnerGroupName");
    if (nameEl && currentGroup && currentGroup.groupName) {
      nameEl.textContent = currentGroup.groupName;
    }
    spinner.classList.remove("hidden");
  } else {
    spinner.classList.add("hidden");
  }
}

/**
 * Update the current-date display.
 */
function updateCurrentDate() {
  const el = document.getElementById("currentDate");
  if (!el) return;
  el.textContent = new Date().toLocaleDateString("en-US", {
    weekday: "long",
    year: "numeric",
    month: "long",
    day: "numeric",
  });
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

/**
 * Shortened currency ("MWK 1.2M" / "MWK 12.3K") from a 2dp money string.
 * @param {*} value 2dp string.
 * @return {string}
 */
function formatCurrencyShort(value) {
  return formatCurrencyShortFromMinor(toMinor(value));
}

/**
 * Shortened currency from integer minor units.
 * @param {number} cents
 * @return {string}
 */
function formatCurrencyShortFromMinor(cents) {
  const neg = cents < 0;
  const whole = Math.abs(cents) / 100;
  let out;
  if (whole >= 1000000) out = `${(whole / 1000000).toFixed(1)}M`;
  else if (whole >= 1000) out = `${(whole / 1000).toFixed(1)}K`;
  else out = Math.round(whole).toLocaleString("en-US");
  return `MWK ${neg ? "-" : ""}${out}`;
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
 * "Jul 15" style short date.
 * @param {Date} date
 * @return {string}
 */
function formatDateShort(date) {
  return date.toLocaleDateString("en-US", { month: "short", day: "numeric" });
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

/**
 * Rebuild the per-stream tiles for ONE month, from the server's own per-month
 * figures.
 *
 * The percentage is the only thing derived here, and it is derived exactly the
 * way payment_stream_row() derives it server-side, including the "never report
 * 0% when money actually came in" floor — otherwise choosing a month would
 * re-introduce the very bug the owner reported.
 *
 * No money is summed or divided: `collected` and `target` are the server's own
 * strings for that month, and `outstanding` is their difference in minor units.
 *
 * @param {Object} collections payments.collections payload
 * @param {string} monthName e.g. "August"
 * @return {Array<Object>} stream rows in the same shape streamTile() expects
 */
function monthStreams(collections, monthName) {
  if (!collections || !Array.isArray(collections.months)) return [];
  const row = collections.months.find((m) => m.month === monthName);
  if (!row) return [];

  return [
    ["seed_money", "Seed Money", row.seed],
    ["monthly_contribution", "Monthly Contributions", row.monthly],
    ["loan_repayments", "Loan Repayments", row.loans],
  ].map(([key, label, cell]) => {
    const collectedMinor = toMinor(cell.collected);
    const targetMinor = toMinor(cell.target);

    let pct;
    if (targetMinor > 0) {
      pct = Math.min(100, Math.floor((collectedMinor * 100) / targetMinor));
      // Same floor as the server: money that came in is never reported as 0%.
      if (pct === 0 && collectedMinor > 0) pct = 1;
    } else {
      pct = collectedMinor > 0 ? 100 : 0;
    }

    return {
      key,
      label,
      collected: cell.collected,
      target: cell.target,
      outstanding: fromMinor(Math.max(0, targetMinor - collectedMinor)),
      percentCollected: pct,
      hasCollected: collectedMinor > 0,
    };
  });
}

/**
 * The one-line derivation under an arrears row: when it fell due, how late it
 * is, and for a penalty, the sum the server actually used.
 *
 * Every part comes from the server. `daysLate` is computed server-side in
 * group_member_breakdown(); the penalty terms come from the penalty engine's
 * own output. Nothing here recomputes money or dates.
 *
 * @param {Object} b one breakdown entry from payments.memberBreakdown
 * @return {string} "" when there is nothing truthful to add
 */
function statBreakdownNote(b) {
  const bits = [];

  const due = b.dueDate ? formatServerDate(b.dueDate) : "";
  if (due) bits.push("due " + due);

  if (typeof b.daysLate === "number" && b.daysLate > 0) {
    bits.push(b.daysLate + (b.daysLate === 1 ? " day late" : " days late"));
  }

  // A penalty must never assert a figure without the sum behind it.
  const pen = b.penalty;
  if (pen) {
    const rate = pen.dailyAmount || pen.monthlyAmount || pen.amountPerPeriod;
    const periods = pen.periodsCharged != null ? pen.periodsCharged : pen.daysLate;
    if (rate && periods != null) {
      bits.push(`${periods} × ${formatCurrency(rate)}`);
    } else if (pen.penaltyType) {
      bits.push(String(pen.penaltyType) + " penalty");
    }
  }

  return bits.join(" · ");
}

/** Last payments.compliance payload, shared with the stat cards. */
let lastCompliance = null;

/**
 * Put the ONE fact that matters under each stat card.
 *
 * The four cards each showed a bare figure. "MWK 304,700.00" tells an admin how
 * much is owed but not by how many people or since when, and "1" tells them a
 * loan is out but not how much of it. The answers were already on the page —
 * further down, in Group Health — but a figure that needs you to scroll to
 * interpret it is a figure you cannot act on at a glance.
 *
 * Every value here is a server string or a count of server rows; the only
 * arithmetic is choosing which sentence to write.
 */
function renderStatCardDetails() {
  const setDetail = (valueId, text) => {
    const el = document.getElementById(`${valueId}Sub`);
    if (el) el.textContent = text || "";
  };

  /* ── Collections: when money last actually came in ────────────────────────
     The admin equivalent of the member's "last paid". A collections total with
     no sense of recency cannot tell an admin whether the group is still
     collecting or has gone quiet. Future-dated rows are excluded — money that
     has not arrived cannot be the last received. */
  const now = Date.now();
  const received = (Array.isArray(groupData.payments) ? groupData.payments : [])
    .filter((p) => isVerifiedPayment(p) && p.paidAt)
    .map((p) => parseServerDate(p.paidAt))
    .filter((d) => d && d.getTime() <= now)
    .sort((a, b) => b - a);
  if (received.length) {
    const days = Math.floor((now - received[0].getTime()) / 86400000);
    const ago = days === 0 ? "today" : days === 1 ? "yesterday" : `${days} days ago`;
    setDetail("totalCollections", `Last received ${formatServerDate(received[0].toISOString())} (${ago})`);
  } else {
    setDetail("totalCollections", "No payments received yet");
  }

  // ── Contributions Owed: who, and since when ───────────────────────────────
  // Members with OVERDUE money only (isOverdue) — the same count as the card's
  // figure, the attention row and Payments; owing-but-not-yet-due is not late.
  const behind = (Array.isArray(lastCompliance && lastCompliance.behind)
    ? lastCompliance.behind : []).filter((b) => b.isOverdue);
  const lateFeesStr = groupData.groupArrears ? groupData.groupArrears.penaltyAccrued : null;
  if (behind.length) {
    const oldest = behind
      .map((b) => b.oldestDueDate)
      .filter(Boolean)
      .sort()[0];
    const when = oldest ? formatServerDate(oldest) : "";
    setDetail("totalArrears",
      `${behind.length} ${behind.length === 1 ? "member" : "members"}`
      + (when ? ` · oldest due ${when}` : "")
      + (toMinor(lateFeesStr) > 0 ? ` · late fees ${formatCurrency(lateFeesStr)}` : ""));
  } else if (lastCompliance) {
    setDetail("totalArrears", "Everyone is up to date");
  }

  // ── Active Loans: the money still out, not just the count ─────────────────
  const ls = groupData.loansSummary || {};
  if (ls.activeBalance != null) {
    setDetail("activeLoans", `${formatCurrency(ls.activeBalance)} still to collect`);
  }

  // ── Pending: how long the oldest claim has been waiting ───────────────────
  const pending = (Array.isArray(groupData.payments) ? groupData.payments : [])
    .filter((p) => String(p.approvalStatus) === "pending");
  if (!pending.length) {
    setDetail("pendingApprovals", "Nothing waiting for review");
  } else {
    const dates = pending.map((p) => parseServerDate(p.paidAt)).filter(Boolean);
    if (dates.length) {
      const oldest = new Date(Math.min(...dates.map((d) => d.getTime())));
      const days = Math.floor((Date.now() - oldest.getTime()) / 86400000);
      setDetail("pendingApprovals", days > 0
        ? `Oldest waiting ${days} ${days === 1 ? "day" : "days"}`
        : "Submitted today");
    } else {
      setDetail("pendingApprovals", `${pending.length} awaiting review`);
    }
  }
}
