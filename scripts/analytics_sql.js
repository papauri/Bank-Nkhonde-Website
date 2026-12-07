/**
 * analytics_sql.js — SQL port of analytics.js (admin read-only trends page:
 * contributions collected over time, loans issued/repaid, member
 * participation, arrears). Not wired into any page until the cutover — see
 * BUILD_PLAN.md.
 *
 * HARD RULE: no client-side money math beyond simple summation of
 * already-server-computed figures. Every arrears/penalty/interest/payout
 * figure comes straight from the API. This file only SUMS or GROUPS BY MONTH
 * numbers the server already returned — it never derives a new financial
 * figure (no interest, no penalty, no "amount due", no payout).
 *
 * ENDPOINT CONTRACT (verified by reading api/handlers/payments.php,
 * api/handlers/loans.php, api/handlers/cycle.php directly):
 *   groups.mine          -> via listMyGroups(); filtered to
 *                           admin/senior_admin/treasurer (this is an admin page).
 *   members.list          -> GET, {groupId} -> {members:[{uid, fullName, ...}]}.
 *   payments.list         -> GET, {groupId[, year]} -> {payments:[...]}. Rows
 *                           carry paymentType, approvalStatus, amountPaid,
 *                           month, createdAt/paidAt. Only approved/completed
 *                           rows are counted as real collected income — a
 *                           pending claim is never counted.
 *   payments.obligations  -> GET, {groupId, uid[, year]} -> live arrears
 *                           (incl. penalty), used ONLY for the "outstanding
 *                           arrears right now" tile — the same source
 *                           contributions_overview_sql.js uses.
 *   loans.list            -> GET, {groupId} -> {loans:[...]}
 *                           (principalAmount, totalInterest, amountRepaid,
 *                           remainingBalance, status, disbursedAt). Used for
 *                           "loans issued" (disbursed/completed/active) and
 *                           "loans repaid" (amountRepaid) trend totals — plain
 *                           sums of server-returned decimal strings.
 *   cycle.equity          -> GET, {groupId} -> the authoritative per-member
 *                           borrowing/contribution/interest-paid view AND the
 *                           group-level interest pool
 *                           (summary.groupInterestPool = interest actually
 *                           paid this cycle). This is the "member
 *                           participation" table and the interest tile — never
 *                           recomputed client-side, read verbatim.
 *
 * DEFERRED (toast + reported, never invented):
 *   - CSV/PDF export of the charts or tables (no export endpoint exists for
 *     this page's data — would need a dedicated reports.export action).
 *   - A true historical arrears TREND (arrears at each point in the past) —
 *     payments.obligations only answers "as of now" (or a past YEAR's
 *     monthly-contribution obligations); there is no endpoint that returns a
 *     time series of arrears snapshots, so the arrears figure shown here is
 *     the live snapshot only, not a trend line.
 *   - Week/Year tab granularity (the original had Week/Month/Year tabs with
 *     no distinct data source even in Firebase) — the tabs are wired to
 *     reload the same monthly view; a true week-level breakdown would need a
 *     payments.list day-level endpoint that does not exist.
 */

import {apiGet, requireSession, listMyGroups, ApiError, redirectToLogin} from "./api.js";
import { formatCurrency } from "./utils_financial.js";
import { attachCardInfo, infoContent } from "./card_info.js";
import { attachColumnHelp } from "./column_help.js";
import { enhanceTable } from "./bn_table_grid.js?v=20261209";

const ANALYTICS_ADMIN_ROLES = ["admin", "senior_admin", "treasurer"];
const MONTH_NAMES = [
  "January", "February", "March", "April", "May", "June",
  "July", "August", "September", "October", "November", "December",
];
const SETTLED_STATUSES = ["approved", "completed"];
/**
 * Loan statuses where the loan was actually ISSUED (money left the box).
 *
 * The DB enum is: pending | approved | rejected | disbursed | completed | defaulted.
 * There is no 'active' status — and `loans.approve` sets 'approved' (nothing in the
 * API ever sets 'disbursed'), so omitting 'approved' would report zero loans issued.
 * 'defaulted' counts: the money still went out.
 */
const ISSUED_LOAN_STATUSES = ["approved", "disbursed", "completed", "defaulted"];

let currentUser = null;
let currentGroupId = null;
let members = [];
let payments = [];
let loans = [];
/** loans.list's server-computed `summary` block (totalPrincipal/totalOutstanding/
 * totalInterest/activePrincipal, all ALL-loan-rows scope) — used only where a
 * client-side sum's filter scope genuinely matches it. */
let loansSummary = null;
let cycleEquity = null;
/** payments.compliance toDate block (cycle-to-date expected vs collected), or null. */
let complianceToDate = null;
/** Sum of live arrears across all members, current year — no client math beyond +=. */
let liveArrearsTotal = 0;
/** uid -> that member's own OVERDUE arrears, captured in the same pass as the total. */
let liveArrearsByMember = new Map();
/** Sum of what is owed but NOT YET DUE — the distinct figure from arrears above. */
let liveUpcomingTotal = 0;

const groupSelector = () => document.getElementById("groupSelector");
const totalIncomeEl = () => document.getElementById("totalIncome");
const totalExpensesEl = () => document.getElementById("totalExpenses");
const netProfitEl = () => document.getElementById("netProfit");
const loanInterestEl = () => document.getElementById("loanInterest");
const monthlyTrendChart = () => document.getElementById("monthlyTrendChart");
const chartContainer = () => document.getElementById("chartContainer");
const memberPerformanceEl = () => document.getElementById("memberPerformance");
const spinner = () => document.getElementById("spinner");

/**
 * Router-compatible entry point. Body is identical to the former
 * DOMContentLoaded handler; the SPA router (scripts/spa-router.js) calls this
 * directly after every content swap, and the guarded bootstrap below covers
 * a normal hard page load.
 * @return {Promise<void>}
 */
export async function init() {
  setupEventListeners();
  initStaticStatPopovers();
  initHealthHelp();
  attachColumnHelp("#memberPerformanceTable", MEMBER_COLUMN_HELP);
  // Spreadsheet view of the member performance table. This page has no pager of its own, so the grid pages it.
  const performanceTable = document.getElementById("memberPerformanceTable");
  if (performanceTable) enhanceTable(performanceTable, { label: "Member performance" });

  try {
    currentUser = await requireSession(); // redirects to login on 401
  } catch (error) {
    handleApiError(error, "Could not verify your session.");
    return;
  }

  await loadAdminGroups();
}

if (!window.__bnSpa) {
  document.addEventListener("DOMContentLoaded", () => {
    init();
  });
}

function setupEventListeners() {
  groupSelector()?.addEventListener("change", async (e) => {
    currentGroupId = e.target.value;
    if (currentGroupId) {
      sessionStorage.setItem("selectedGroupId", currentGroupId);
      await loadAnalytics();
    }
  });

  // Week/Year tabs: no distinct data source exists (see DEFERRED note in the
  // file header) — every tab reloads the same monthly view rather than
  // silently doing nothing.
  document.querySelectorAll(".tab").forEach((tab) => {
    tab.addEventListener("click", async () => {
      document.querySelectorAll(".tab").forEach((t) => t.classList.remove("active"));
      tab.classList.add("active");
      if (tab.textContent?.trim() !== "Month") {
        showToast("Week/Year breakdowns are not available yet — showing the monthly view.", "info");
      }
      if (currentGroupId) {
        await loadAnalytics();
        document.getElementById("memberPerformanceTable")?.scrollIntoView({ behavior: "smooth", block: "start" });
      }
    });
  });
}

async function loadAdminGroups() {
  showSpinner(true);
  try {
    const groups = await listMyGroups();
    const adminGroups = groups.filter((g) => ANALYTICS_ADMIN_ROLES.includes(g.myRole));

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

    const stored = sessionStorage.getItem("selectedGroupId") || localStorage.getItem("selectedGroupId");
    const match = adminGroups.find((g) => (g.groupId || g.id) === stored);
    const chosen = match || adminGroups[0];
    currentGroupId = chosen.groupId || chosen.id;
    if (selector) selector.value = currentGroupId;
    sessionStorage.setItem("selectedGroupId", currentGroupId);

    await loadAnalytics();
  } catch (error) {
    handleApiError(error, "Failed to load groups");
  } finally {
    showSpinner(false);
  }
}

async function loadAnalytics() {
  if (!currentGroupId) return;
  patchGroupLinks();
  showSpinner(true);
  try {
    await loadMembers();
    await Promise.all([loadPayments(), loadLoans(), loadCycleEquity(), loadLiveArrears(), loadCompliance()]);

    renderMonthlyTrendChart();
    renderMemberParticipation();

    // Group accounting position (H5, admin-gated server-side). Also populates
    // the four headline tiles so they reconcile with the accounting block.
    try {
      const summary = await apiGet("payments.accountingSummary", {groupId: currentGroupId});
      applySummaryTilesFromServer(summary);
      renderAccountingFigures(summary);
      renderGroupHealth(summary);
      renderFollowUpList();
    } catch (e) {
      handleApiError(e, "Failed to load accounting summary");
      renderAccountingFigures(null);
    }
  } catch (error) {
    handleApiError(error, "Failed to load analytics");
  } finally {
    showSpinner(false);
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

async function loadPayments() {
  try {
    const data = await apiGet("payments.list", {groupId: currentGroupId});
    payments = Array.isArray(data && data.payments) ? data.payments : [];
  } catch (error) {
    payments = [];
    handleApiError(error, "Failed to load payments");
  }
}

async function loadLoans() {
  try {
    const data = await apiGet("loans.list", {groupId: currentGroupId});
    loans = Array.isArray(data && data.loans) ? data.loans : [];
    loansSummary = data && data.summary && typeof data.summary === "object" ? data.summary : null;
  } catch (error) {
    loans = [];
    loansSummary = null;
    handleApiError(error, "Failed to load loans");
  }
}

/** Cycle-to-date collection figures (the Collection rate card), server-computed. */
async function loadCompliance() {
  try {
    const data = await apiGet("payments.compliance", {groupId: currentGroupId});
    complianceToDate = data && data.toDate ? data.toDate : null;
  } catch (error) {
    complianceToDate = null;
    console.error("Failed to load collection figures", error);
  }
}

/** Authoritative per-member borrowing/contribution/interest-paid view. */
async function loadCycleEquity() {
  try {
    cycleEquity = await apiGet("cycle.equity", {groupId: currentGroupId});
  } catch (error) {
    cycleEquity = null;
    handleApiError(error, "Failed to load cycle equity data");
  }
}

/**
 * Live arrears snapshot, summed across members — same source as
 * contributions_overview_sql.js.
 *
 * OVERDUE vs UPCOMING, and why the old sum was wrong by a wide margin:
 * payments.obligations returns all 12 months of the year for each member (so
 * the member can see their whole schedule), each carrying `arrears` = the
 * full unpaid amount regardless of whether that month has even started yet.
 * `counts` says whether the cycle has reached that month at all; `overdue`
 * says whether its due date has also passed. Summing `arrears` without
 * checking `counts` treated every future month's full contribution as
 * current arrears — verified on live data: QA Member Four read 80,000.00
 * this way against a true overdue figure of 40,000.00, exactly double,
 * because four months that had not begun were counted in full.
 *
 * Seed money and the service fee are excluded from "upcoming" on purpose:
 * both are once-per-cycle entry obligations with no future due date — the
 * same rule group_live_contribution_penalty_minor() and
 * overdueObligationItems() already apply — so once configured they are
 * either paid or overdue immediately, never "not yet due".
 */
async function loadLiveArrears() {
  liveArrearsTotal = 0;
  liveUpcomingTotal = 0;
  if (members.length === 0) return;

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

    /* KEEP THE PER-MEMBER TOTALS, not just the sum.
       This loop already had every member's obligations in hand and discarded
       the detail, so the follow-up list below had nothing real to rank by and
       fell back on cycle.equity's shortfallVsTarget — a BORROWING-target
       figure, not contribution arrears. Storing them here means the list and
       the arrears total on this same page come from one pass and cannot
       disagree. */
    liveArrearsByMember = new Map();
    results.forEach((obligations, i) => {
      if (!obligations) return;
      let overdueTotal = 0;
      let upcomingTotal = 0;

      // Seed money and the service fee are late only once their due date has
      // passed (server flag `overdue`, payment_one_off_is_late); before that
      // they are owed but upcoming, as the Arrears card counts them.
      for (const one of [obligations.seedMoney, obligations.serviceFee]) {
        if (!one) continue;
        if (one.overdue === false) upcomingTotal += numberOf(one.arrears);
        else overdueTotal += numberOf(one.arrears);
      }

      const months = obligations.monthlyContributions?.months;
      if (Array.isArray(months)) {
        months.forEach((m) => {
          // A month that has not begun is not an obligation yet — its
          // `arrears` is the full contribution amount by construction (0
          // paid), which is not owed, let alone overdue.
          if (!m.counts) return;
          if (m.overdue) {
            overdueTotal += numberOf(m.arrears);
          } else {
            upcomingTotal += numberOf(m.arrears);
          }
        });
      }

      liveArrearsTotal += overdueTotal;
      liveUpcomingTotal += upcomingTotal;
      const uid = members[i] && members[i].uid;
      if (uid) liveArrearsByMember.set(String(uid), overdueTotal);
    });
  } catch (error) {
    console.error("Failed to load live arrears total", error);
  }
}

// ── Summary tiles — read from the server's accountingSummary (H5) so the
// figures reconcile with the #accountingFiguresBlock right below them.
// Populated asynchronously in loadAnalytics; called from renderAccountingFigures
// once the server data arrives. Until then, the HTML shows "MWK 0" defaults.
let accounting = null;

function applySummaryTilesFromServer(summary) {
  accounting = summary;
  if (!summary) return;
  // These four tiles map to the four most meaningful server figures.
  setText(totalIncomeEl(), formatCurrency(summary.totalContributed));
  setText(totalExpensesEl(), formatCurrency(summary.totalDisbursed));
  setText(netProfitEl(), formatCurrency(summary.cashPosition));
  setText(loanInterestEl(), formatCurrency(summary.interestEarned));
}

// ── Monthly trend chart: collected contributions vs loans disbursed ───────
function renderMonthlyTrendChart() {
  const container = monthlyTrendChart();
  if (!container) return;
  container.textContent = "";

  const currentMonth = new Date().getMonth();
  const monthly = MONTH_NAMES.slice(0, currentMonth + 1).map((name) => ({
    month: name,
    collected: 0,
    disbursed: 0,
  }));

  payments
    .filter((p) => p.paymentType === "monthly_contribution" && SETTLED_STATUSES.includes(p.approvalStatus))
    .forEach((p) => {
      const idx = MONTH_NAMES.indexOf(p.month);
      if (idx >= 0 && idx <= currentMonth) monthly[idx].collected += numberOf(p.amountPaid);
    });

  // Not substituted with loans.list's `summary` (a single group-wide total, not
  // a per-month breakdown) — this loop needs disbursed amounts bucketed by month,
  // which no summary field provides.
  loans
    .filter((l) => ISSUED_LOAN_STATUSES.includes(l.status))
    .forEach((l) => {
      // `loans.approve` sets approvedAt and does the disbursement in the same call;
      // it never writes disbursedAt (that column is unused by the API). Keying the
      // chart on disbursedAt alone would leave it permanently empty, so fall back
      // to approvedAt — the moment the money was actually committed.
      const when = l.disbursedAt || l.approvedAt;
      if (!when) return;
      const d = new Date(when);
      if (Number.isNaN(d.getTime())) return;
      const idx = d.getMonth();
      if (idx >= 0 && idx <= currentMonth) monthly[idx].disbursed += numberOf(l.principalAmount ?? l.approvedAmount);
    });

  const totalCollected = monthly.reduce((s, m) => s + m.collected, 0);
  const totalDisbursed = monthly.reduce((s, m) => s + m.disbursed, 0);
  const net = totalCollected - totalDisbursed;

  const card = el("div", "content-section-body");
  const title = el("h3", "fin-title");
  title.textContent = "Monthly contributions collected vs loans disbursed";
  card.appendChild(title);

  if (totalCollected === 0 && totalDisbursed === 0) {
    card.appendChild(emptyState("", "No contributions or disbursements recorded yet"));
    container.appendChild(card);
    return;
  }

  // Compact axis-tick formatter (major-unit numbers).
  const shortMoney = (n) => {
    if (n >= 1000000) return "MWK " + (n / 1000000).toFixed(n >= 10000000 ? 0 : 1) + "M";
    if (n >= 1000) return "MWK " + (n / 1000).toFixed(n >= 10000 ? 0 : 1) + "k";
    return "MWK " + Math.round(n);
  };

  // KPI summary — the hard numbers an accountant reads first.
  const kpis = el("div", "fin-kpis");
  [
    ["Total Collected", formatCurrency(totalCollected), "pos"],
    ["Total disbursed", formatCurrency(totalDisbursed), ""],
    ["Net Flow", formatCurrency(net), net >= 0 ? "pos" : "neg"],
  ].forEach(([label, value, cls]) => {
    const kpi = el("div", "fin-kpi");
    const l = el("span", "fin-kpi-label");
    l.textContent = label;
    const v = el("span", "fin-kpi-value" + (cls ? " " + cls : ""));
    v.textContent = value;
    kpi.append(l, v);
    kpis.appendChild(kpi);
  });
  card.appendChild(kpis);

  // Legend (two series → always shown, so identity is never colour-alone).
  const legend = el("div", "fin-legend");
  [
    ["collected", "Contributions Collected"],
    ["disbursed", "Loans Disbursed"],
  ].forEach(([c, text]) => {
    const item = el("span", "fin-legend-item");
    const dot = el("span", "fin-legend-dot " + c);
    const t = el("span");
    t.textContent = text;
    item.append(dot, t);
    legend.appendChild(item);
  });
  card.appendChild(legend);

  // Plot: a left value axis + horizontal gridlines behind grouped monthly bars.
  const PLOT_H = 220;
  const axisMax = Math.max(1000, ...monthly.map((m) => Math.max(m.collected, m.disbursed)));

  const plot = el("div", "fin-plot");

  const yaxis = el("div", "fin-yaxis");
  for (let i = 0; i <= 3; i++) {
    const tick = el("span");
    tick.textContent = shortMoney(axisMax * (1 - i / 3));
    yaxis.appendChild(tick);
  }
  plot.appendChild(yaxis);

  const scroll = el("div", "fin-scroll");
  const area = el("div", "fin-plot-area");
  for (let i = 0; i <= 3; i++) {
    const line = el("div", "fin-gridline");
    line.style.top = `${(i / 3) * PLOT_H}px`;
    area.appendChild(line);
  }

  const barsRow = el("div", "fin-bars");
  monthly.forEach((m) => {
    const col = el("div", "fin-month");
    const pair = el("div", "fin-month-bars");
    pair.style.height = `${PLOT_H}px`;

    const cBar = el("div", "fin-bar collected");
    cBar.style.height = `${Math.max((m.collected / axisMax) * 100, m.collected > 0 ? 2 : 0)}%`;
    cBar.title = `Collected (${m.month}): ${formatCurrency(m.collected)}`;

    const dBar = el("div", "fin-bar disbursed");
    dBar.style.height = `${Math.max((m.disbursed / axisMax) * 100, m.disbursed > 0 ? 2 : 0)}%`;
    dBar.title = `Disbursed (${m.month}): ${formatCurrency(m.disbursed)}`;

    pair.append(cBar, dBar);
    const lbl = el("div", "fin-month-label");
    lbl.textContent = m.month.slice(0, 3);
    col.append(pair, lbl);
    barsRow.appendChild(col);
  });
  area.appendChild(barsRow);
  scroll.appendChild(area);
  plot.appendChild(scroll);
  card.appendChild(plot);

  container.appendChild(card);
}

// ── Group-level breakdown pie: contributions vs loan interest vs disbursed ─
function renderChartContainer() {
  const container = chartContainer();
  if (!container) return;
  container.textContent = "";

  const collected = payments
    .filter((p) => SETTLED_STATUSES.includes(p.approvalStatus))
    .reduce((sum, p) => sum + numberOf(p.amountPaid), 0);
  // Same scope mismatch as renderSummaryTiles's `disbursed` above — see comment
  // there. Left as a client-side sum, not substituted with `summary`.
  const disbursed = loans
    .filter((l) => ISSUED_LOAN_STATUSES.includes(l.status))
    .reduce((sum, l) => sum + numberOf(l.principalAmount ?? l.approvedAmount), 0);

  if (collected === 0 && disbursed === 0) {
    container.appendChild(emptyState("", "No financial data available yet"));
    return;
  }

  container.appendChild(statCard(
    "Contributions Collected",
    formatCurrency(collected),
    "Settled member contributions received over the selected period."
  ));
  container.appendChild(statCard(
    "Loans Disbursed",
    formatCurrency(disbursed),
    "Total loan principal paid out to members."
  ));
  // Substituted with the server summary: remainingBalance is 0.00 for every
  // loan outside ISSUED_LOAN_STATUSES (pending/rejected never had a balance set,
  // and completed loans are repaid to 0) — so summing it over ALL rows
  // (`summary.totalOutstanding`) is mathematically identical to this filtered
  // client-side sum. Verified against api/handlers/loans.php's remainingBalance
  // writes (default '0.00' on insert, only ever set on approve/repay).
  const outstandingLoans = loansSummary ? numberOf(loansSummary.totalOutstanding) : 0;
  container.appendChild(statCard(
    "Outstanding Loan Balances",
    formatCurrency(outstandingLoans),
    "Loan principal members still owe on active loans."
  ));
}

/**
 * @param {string} label
 * @param {string} value - already-formatted display string (formatCurrency output)
 * @param {string} [infoText] - when passed, attaches a "i" info-toggle popover
 *   (see attachCardPopover) explaining the figure. Optional — existing 2-arg
 *   callers are unaffected.
 */
function statCard(label, value, field, summary, href) {
  // A link when a page lists the rows behind the figure; otherwise a plain card (or, for the
  // flow figures, a button that opens the period panel: see renderAccountingFigures).
  const card = href ? el("a", "bn-stat-link") : el("div", "bn-stat");
  if (href) card.href = href;
  const title = el("span", "bn-stat-label");
  title.textContent = label;
  title.setAttribute("data-info-label", "");
  const valueEl = el("span", "bn-stat-value");
  valueEl.textContent = value;
  card.append(title, valueEl);

  // Standardized info toggle using infoContent() builder — same shape as
  // every other "i" button in the app: what, what it means, derivation.
  if (field && summary) {
    attachCardInfo(card, {
      label: `About ${label}`,
      content: buildAccountingInfoContent(label, field, summary),
    });
  }
  return card;
}

/**
 * Build an infoContent() builder for one accounting-figure card, quoting the
 * live server value so the derivation shows the current number.
 */
function buildAccountingInfoContent(label, field, summary) {
  const display = summary[field] != null ? formatCurrency(summary[field]) : "—";
  const rows = [[label, display]];

  // Add contextual rows for figures that have a known breakdown
  if (field === "totalContributed") {
    rows.push(
      ["Seed money", formatCurrency(summary.seedMoneyContributed ?? "0.00")],
      ["Monthly contributions", formatCurrency(summary.monthlyContributionContributed ?? "0.00")],
      ["Service fees", formatCurrency(summary.serviceFeeContributed ?? "0.00")],
    );
  }
  if (field === "totalDisbursed") {
    rows.push(
      ["Outstanding principal", formatCurrency(summary.outstandingLoanPrincipal ?? "0.00")],
    );
  }
  if (field === "penaltiesCharged") {
    rows.push(
      ["Collected", formatCurrency(summary.penaltiesCollected ?? "0.00")],
      ["Waived", formatCurrency(summary.penaltiesWaived ?? "0.00")],
      ["Outstanding", formatCurrency(summary.penaltiesOutstanding ?? "0.00")],
    );
  }
  if (field === "cashPosition") {
    rows.push(
      ["= Contributed + Repaid + Penalties − Disbursed − Paid out to members", ""],
      ["Contributed", formatCurrency(summary.totalContributed ?? "0.00")],
      ["Repayments", formatCurrency(summary.loanRepaymentsReceived ?? "0.00")],
      ["Disbursed", formatCurrency(summary.totalDisbursed ?? "0.00")],
    );
  }

  return infoContent({
    title: label,
    description: getAccountingFigureDescription(field),
    rows,
  });
}

function getAccountingFigureDescription(field) {
  const map = {
    totalContributed: "All settled contributions — seed money, monthly dues and service fees — that an admin has verified.",
    seedMoneyContributed: "One-off joining contributions paid by members when they enter the group.",
    monthlyContributionContributed: "Recurring monthly dues collected from members.",
    serviceFeeContributed: "Service fees collected from members.",
    totalDisbursed: "Total loan principal paid out to members.",
    outstandingLoanPrincipal: "Loan principal still owed and not yet repaid.",
    interestEarned: "Interest received from approved loan repayments.",
    loanRepaymentsReceived: "Total loan repayments received — principal, interest and penalties combined.",
    penaltiesCharged: "Total penalties levied on late contributions and loans (= collected + waived + outstanding).",
    penaltiesCollected: "Penalty amounts members have actually paid.",
    penaltiesWaived: "Penalty amounts an admin has cancelled (forgiven).",
    penaltiesOutstanding: "Live outstanding penalties — accrued and not yet collected or waived.",
    cashPosition: "Net cash on hand = total contributed + loan repayments + penalty collections − total disbursed − money paid out to members (settled cycle share-outs and estate settlements).",
  };
  return map[field] || "A server-computed figure from the group's accounting summary.";
}

// ── Group accounting position (H5, admin-gated server-side) — pure display of
// ten already-server-computed money STRINGS, no client arithmetic. ───────────
const ACCOUNTING_FIGURES = [
  // Contributions — blended total first, then broken down by source
  ["totalContributed", "Total contributed", "All settled contributions combined — seed money, monthly dues and service fees."],
  ["seedMoneyContributed", "Seed money contributed", "One-off joining contributions paid by members when they enter the group."],
  ["monthlyContributionContributed", "Monthly contributions", "Recurring monthly dues collected from members."],
  ["serviceFeeContributed", "Service fees contributed", "Service fees collected from members."],
  // Loans
  ["totalDisbursed", "Total disbursed", "Total loan principal paid out to members."],
  ["outstandingLoanPrincipal", "Outstanding loan principal", "Loan principal still owed and not yet repaid."],
  // Interest & repayments
  ["interestEarned", "Interest received", "Interest received from approved loan repayments."],
  ["loanRepaymentsReceived", "Loan repayments received", "Total loan repayments received — principal, interest and penalties combined."],
  // Penalties
  ["penaltiesCharged", "Penalties charged", "Total penalties levied on late contributions and loans."],
  ["penaltiesCollected", "Penalties collected", "Penalty amounts members have actually paid."],
  ["penaltiesWaived", "Penalties waived", "Penalty amounts an admin has cancelled."],
  ["penaltiesOutstanding", "Penalties outstanding", "Live outstanding penalties across contributions and loans — accrued and not yet collected or waived."],
  // Position
  ["cashPosition", "Cash position", "Total contributed and repaid minus loans disbursed and money paid out to members (share-outs, estates) — the group's net cash on hand."],
];

/** Where each figure that is not a period drill-down lists its rows. */
const ACCOUNTING_LINKS = {
  seedMoneyContributed: "seed_money_overview.html",
  monthlyContributionContributed: "contributions_overview.html",
  serviceFeeContributed: "manage_payments.html?tab=recent",
  outstandingLoanPrincipal: "manage_loans.html?tab=active",
  penaltiesCharged: "interest_penalties.html",
  penaltiesCollected: "interest_penalties.html",
  penaltiesWaived: "interest_penalties.html",
  penaltiesOutstanding: "interest_penalties.html",
  cashPosition: "financial_reports.html",
};

/** Give the Group health cards the selected group in their links. */
function patchGroupLinks() {
  if (!currentGroupId) return;
  document.querySelectorAll("a[data-group-link]").forEach((a) => {
    const url = new URL(a.getAttribute("href"), window.location.href);
    url.searchParams.set("groupId", currentGroupId);
    a.setAttribute("href", url.pathname.split("/").pop() + url.search);
  });
}

function renderAccountingFigures(summary) {
  const block = document.getElementById("accountingFiguresBlock");
  if (!block) return;
  block.textContent = "";

  if (!summary) {
    block.appendChild(emptyState("", "No accounting data available"));
    return;
  }

  const titleEl = el("h3");
  titleEl.textContent = "Group accounting position";
  block.appendChild(titleEl);

  ACCOUNTING_FIGURES.forEach(([field, label]) => {
    const gid = encodeURIComponent(currentGroupId || "");
    const link = ACCOUNTING_LINKS[field];
    const card = statCard(label, formatCurrency(summary[field]), field, summary,
      !DRILLABLE_FIGURES[field] && link ? `${link}${link.includes("?") ? "&" : "?"}groupId=${gid}` : null);

    // FLOW figures only (J3 D1). A flow is money that MOVED in a period, so
    // "what made this up in March" is a real question with real rows behind it.
    // Balance/derived figures — outstanding principal, penalties outstanding,
    // cash position — are point-in-time; inventing "March's outstanding
    // principal" would be fabricating a number, so those stay display-only.
    if (DRILLABLE_FIGURES[field]) {
      card.classList.remove("bn-stat");
      card.classList.add("bn-stat-link", "is-drillable");
      card.tabIndex = 0;
      card.setAttribute("role", "button");
      card.setAttribute("aria-label", `${label} — see the payments behind this figure`);
      const open = () => openAccountingDrill(field, label);
      card.addEventListener("click", (e) => {
        // The "i" toggle lives inside this card and opens its own panel.
        if (e.target.closest(".bn-info-toggle") || e.target.closest(".bn-info-panel")) return;
        open();
      });
      card.addEventListener("keydown", (e) => {
        if (e.key === "Enter" || e.key === " ") { e.preventDefault(); open(); }
      });
    }

    block.appendChild(card);
  });
}

/**
 * The four figures `payments.accountingSummary` can break down by period, and
 * the columns each one's rows carry. Mirrors the server's own allowlist — a
 * figure absent here is one the server will 422 on.
 */
const DRILLABLE_FIGURES = {
  totalContributed: {
    columns: [["memberName", "Member"], ["type", "Type"], ["month", "Month"], ["amountPaid", "Amount"]],
    money: "amountPaid",
  },
  totalDisbursed: {
    columns: [["borrowerName", "Borrower"], ["status", "Status"], ["approvedAt", "Approved"], ["principalAmount", "Amount"]],
    money: "principalAmount",
  },
  loanRepaymentsReceived: {
    columns: [["borrowerName", "Borrower"], ["approvedAt", "Approved"], ["amount", "Amount"]],
    money: "amount",
  },
  interestEarned: {
    columns: [["borrowerName", "Borrower"], ["approvedAt", "Approved"], ["interestPortion", "Interest"]],
    money: "interestPortion",
  },
};

const DRILL_MONTHS = [
  "January", "February", "March", "April", "May", "June",
  "July", "August", "September", "October", "November", "December",
];

/** Same payment-type vocabulary the payments pages already use. */
const PAYMENT_TYPE_LABELS = {
  seed_money: "Seed money",
  monthly_contribution: "Monthly contribution",
  service_fee: "Service fee",
};

/** Humanise a payment type the label map does not know, rather than printing a raw column value. */
function paymentTypeLabel(type) {
  const key = String(type == null ? "" : type);
  if (PAYMENT_TYPE_LABELS[key]) return PAYMENT_TYPE_LABELS[key];
  if (!key) return "Other";
  return key.replace(/_/g, " ").replace(/^./, (c) => c.toUpperCase());
}

/**
 * Open the period drill-down for one accounting figure.
 *
 * The period total and every row come from the server in one call — the browser
 * never sums the rows it was handed, so the modal's total and the card above it
 * cannot drift apart.
 *
 * @param {string} field one of DRILLABLE_FIGURES
 * @param {string} label the card's own title
 */
function openAccountingDrill(field, label) {
  const overlay = el("div", "modal-overlay active");
  overlay.id = "accountingDrillModal";

  const content = el("div", "modal-content");
  content.style.maxWidth = "620px";

  const header = el("div", "modal-header");
  const title = el("h2", "modal-title");
  title.textContent = label;
  const closeBtn = el("button", "modal-close");
  closeBtn.textContent = "×";
  closeBtn.setAttribute("aria-label", "Close");
  closeBtn.addEventListener("click", () => overlay.remove());
  header.append(title, closeBtn);

  const body = el("div", "modal-body");

  // --- Period picker. Year is required by the server; month is optional. ---
  const controls = el("div", "drill-controls");

  const yearLabel = el("label", "form-label");
  yearLabel.textContent = "Year";
  const yearSelect = document.createElement("select");
  yearSelect.className = "form-input";
  const thisYear = new Date().getFullYear();
  for (let y = thisYear; y >= thisYear - 4; y--) {
    const opt = document.createElement("option");
    opt.value = String(y);
    opt.textContent = String(y);
    yearSelect.appendChild(opt);
  }

  const monthLabel = el("label", "form-label");
  monthLabel.textContent = "Month";
  const monthSelect = document.createElement("select");
  monthSelect.className = "form-input";
  const allOpt = document.createElement("option");
  allOpt.value = "";
  allOpt.textContent = "Whole year";
  monthSelect.appendChild(allOpt);
  for (const m of DRILL_MONTHS) {
    const opt = document.createElement("option");
    opt.value = m;
    opt.textContent = m;
    monthSelect.appendChild(opt);
  }

  const yearWrap = el("div", "form-group");
  yearWrap.append(yearLabel, yearSelect);
  const monthWrap = el("div", "form-group");
  monthWrap.append(monthLabel, monthSelect);
  controls.append(yearWrap, monthWrap);
  body.appendChild(controls);

  const result = el("div");
  body.appendChild(result);

  const load = async () => {
    result.replaceChildren();
    const loading = el("p");
    loading.textContent = "Loading…";
    result.appendChild(loading);

    let data;
    try {
      const params = { groupId: currentGroupId, figure: field, year: yearSelect.value };
      if (monthSelect.value) params.month = monthSelect.value;
      data = await apiGet("payments.accountingSummary", params);
    } catch (error) {
      result.replaceChildren();
      const err = el("p");
      err.textContent = "Could not load the breakdown for this period.";
      result.appendChild(err);
      return;
    }
    renderAccountingDrillResult(result, field, data);
  };

  yearSelect.addEventListener("change", load);
  monthSelect.addEventListener("change", load);

  content.append(header, body);
  overlay.appendChild(content);
  document.body.appendChild(overlay);
  overlay.addEventListener("click", (e) => { if (e.target === overlay) overlay.remove(); });
  document.addEventListener("keydown", function onEsc(e) {
    if (e.key === "Escape") { overlay.remove(); document.removeEventListener("keydown", onEsc); }
  });

  load();
}

/**
 * Render one drill response: the server's period total, then its rows.
 * @param {HTMLElement} host
 * @param {string} field
 * @param {Object} data payments.accountingSummary drill response
 */
function renderAccountingDrillResult(host, field, data) {
  host.replaceChildren();
  const spec = DRILLABLE_FIGURES[field];
  const rows = Array.isArray(data && data.rows) ? data.rows : [];

  // The server's own total for exactly these rows — never a client re-sum.
  const total = el("p", "drill-total");
  const period = data && data.month ? `${data.month} ${data.year}` : `${data && data.year}`;
  total.textContent = `${formatCurrency(data && data.periodTotal)} in ${period}`;
  host.appendChild(total);

  /* D4 — the year's one-time money that belongs to no month (seed money is
   * the joining stake, not a monthly obligation, so its rows carry no month).
   * Without this line a month-by-month reading of the year silently comes up
   * short and looks like missing money. Rendered BEFORE the empty-state
   * return on purpose: a month with no rows of its own still needs the
   * context, otherwise that month reads as "nothing happened all year".
   * Every amount is a server string passed straight to formatCurrency —
   * nothing is added up here. */
  const unmonthed = data && data.unmonthed;
  if (unmonthed && Array.isArray(unmonthed.byType) && unmonthed.byType.length) {
    const note = el("p", "drill-unmonthed");
    const single = unmonthed.byType.length === 1;
    const lead = single
      ? `${paymentTypeLabel(unmonthed.byType[0].type)} (one-time, not tied to a month): `
        + `${formatCurrency(unmonthed.byType[0].amount)}`
      : `One-time payments not tied to a month: ${formatCurrency(unmonthed.total)}`
        + ` — ${unmonthed.byType.map((e) => `${paymentTypeLabel(e.type)} ${formatCurrency(e.amount)}`).join(" · ")}`;
    const tail = unmonthed.includedInPeriodTotal
      ? " · included in the total above"
      : ` · not included in the ${data.month} total above`;
    note.textContent = lead + tail;
    host.appendChild(note);
  }

  if (!rows.length) {
    host.appendChild(emptyState("", "Nothing recorded for this period"));
    return;
  }

  const table = el("table", "table table-responsive");
  const thead = el("thead");
  const headRow = el("tr");
  // The data cell below gets cell-right when key === spec.money (below); this
  // header discarded `key` entirely (`[, heading]`), so the money column's
  // label never matched where its figures actually sat.
  for (const [key, heading] of spec.columns) {
    const th = el("th");
    if (key === spec.money) th.className = "cell-right";
    th.textContent = heading;
    headRow.appendChild(th);
  }
  thead.appendChild(headRow);
  table.appendChild(thead);

  const tbody = el("tbody");
  for (const row of rows) {
    const tr = el("tr");
    for (const [key, heading] of spec.columns) {
      const td = el("td");
      td.dataset.label = heading;
      const raw = row[key];
      if (key === spec.money) {
        td.className = "cell-right";
        td.textContent = formatCurrency(raw);
      } else if (key === "approvedAt") {
        td.textContent = raw ? String(raw).slice(0, 10) : "—";
      } else {
        td.textContent = raw == null || raw === "" ? "—" : String(raw);
      }
      tr.appendChild(td);
    }
    tbody.appendChild(tr);
  }
  table.appendChild(tbody);
  host.appendChild(table);
}

// ── Member participation table — straight from cycle.equity, no re-derivation ──
// Renders one member as a <tr> for the .table.table-responsive component (same
// pure-CSS desktop table / mobile card collapse pattern as
// manage_loans_sql.js's createLoanRow). Carries every field the former
// participationItem() card showed: name, contributed, borrowed, interest
// paid, on-target/needs-forced-loan badge, and the conditional shortfall
// note folded into the Status cell.
function renderMemberParticipation() {
  const container = memberPerformanceEl();
  if (!container) return;
  container.textContent = "";

  renderChartContainer();

  const rows = Array.isArray(cycleEquity?.members) ? cycleEquity.members : [];
  if (rows.length === 0) {
    container.appendChild(emptyTableRow("No member equity data available", 6));
    return;
  }

  rows.forEach((row) => container.appendChild(createParticipationRow(row)));
}

function createParticipationRow(row) {
  const tr = el("tr");

  const memberCell = el("td");
  memberCell.dataset.label = "Member";
  memberCell.textContent = row.fullName || "Unknown";
  tr.appendChild(memberCell);

  const contributedCell = el("td", "cell-right");
  contributedCell.dataset.label = "Contributed";
  contributedCell.textContent = formatCurrency(row.totalContributed);
  contributedCell.style.color = "var(--bn-success)";
  tr.appendChild(contributedCell);

  const borrowedCell = el("td", "cell-right");
  borrowedCell.dataset.label = "Borrowed";
  borrowedCell.textContent = formatCurrency(row.totalBorrowed);
  tr.appendChild(borrowedCell);

  const interestPaidCell = el("td", "cell-right");
  interestPaidCell.dataset.label = "Interest paid";
  interestPaidCell.textContent = formatCurrency(row.totalInterestPaid);
  tr.appendChild(interestPaidCell);

  // Money the member still owes in loan interest — contractually agreed,
  // not yet collected. An accountant reads this as "interest receivable".
  const interestOwed = numberOf(row.interestOwed);
  const interestOwedCell = el("td", "cell-right" + (interestOwed > 0 ? " cell-danger" : ""));
  interestOwedCell.dataset.label = "Interest owed";
  interestOwedCell.textContent = formatCurrency(row.interestOwed);
  tr.appendChild(interestOwedCell);

  const statusCell = el("td");
  statusCell.dataset.label = "Status";
  const badge = el("span", `status-badge ${row.needsForcedLoan ? "danger" : "success"}`);
  badge.textContent = row.needsForcedLoan ? "Needs forced loan" : "On target";
  statusCell.appendChild(badge);
  if (row.needsForcedLoan) {
    const shortfallNote = el("div", "cell-danger");
    shortfallNote.textContent = `Shortfall vs target: ${formatCurrency(row.shortfallVsTarget)}`;
    statusCell.appendChild(shortfallNote);
  }
  tr.appendChild(statusCell);

  return tr;
}

/** Empty-state <tr> spanning all columns, matching manage_loans_sql.js's emptyTableRow. */
function emptyTableRow(text, colspan) {
  const row = el("tr");
  const cell = el("td");
  cell.colSpan = colspan;
  cell.dataset.label = "";
  cell.style.cssText = "text-align: center; padding: var(--bn-space-4); color: var(--bn-gray);";
  cell.textContent = text;
  row.appendChild(cell);
  return row;
}

// ── Group Health KPIs — derived from accountingSummary, no client math
// beyond simple ratios of already-server-computed totals. ──────────
function renderGroupHealth(summary) {
  if (!summary) return;

  const contributed = numberOf(summary.totalContributed);
  const disbursed = numberOf(summary.totalDisbursed);
  const interest = numberOf(summary.interestEarned);
  const penaltiesCharged = numberOf(summary.penaltiesCharged);
  const penaltiesCollected = numberOf(summary.penaltiesCollected);
  const memberCount = members.filter((m) => String(m.status) !== "inactive").length;

  /* Collection rate: the server's payments.compliance toDate.percentCollected —
     verified seed money, service fee and contributions for every cycle month
     begun so far, as a share of what members were due by today. It used to be
     contributed / (contributed + outstanding loan principal), which is not a
     collection rate at all: a loan repayment moved it. null = not loaded. */
  const collectionRate = complianceToDate && complianceToDate.percentCollected != null
    ? Number(complianceToDate.percentCollected)
    : null;

  // Members paying: count members with at least one settled payment
  const payingUids = new Set();
  payments
    .filter((p) => SETTLED_STATUSES.includes(p.approvalStatus))
    .forEach((p) => payingUids.add(p.uid));
  const membersPaying = payingUids.size;

  // AVG contribution per member
  const avgContribution = memberCount > 0 ? contributed / memberCount : 0;

  // Loan utilisation: what % of collected funds have been disbursed
  const loanUtilisation = contributed > 0 ? Math.round((disbursed / contributed) * 100) : 0;

  // Interest yield: interest earned as % of total loan principal
  const interestYield = disbursed > 0 ? Math.round((interest / disbursed) * 100) : 0;

  // Penalty recovery rate
  const penaltyRecovery = penaltiesCharged > 0
    ? Math.round((penaltiesCollected / penaltiesCharged) * 100)
    : 0;

  setText(document.getElementById("healthCollectionRate"), collectionRate === null ? "—" : `${collectionRate}%`);
  setText(document.getElementById("healthMembersPaying"), `${membersPaying}/${memberCount}`);
  setText(document.getElementById("healthAvgContribution"), formatCurrency(avgContribution));
  setText(document.getElementById("healthLoanUtilisation"), `${loanUtilisation}%`);
  setText(document.getElementById("healthInterestYield"), `${interestYield}%`);
  setText(document.getElementById("healthPenaltyRate"), `${penaltyRecovery}%`);

  // Color-code: green for healthy, red for concerning
  const rateEl = document.getElementById("healthCollectionRate");
  if (rateEl) {
    rateEl.className = collectionRate === null ? "health-card-value"
      : collectionRate >= 80 ? "health-card-value pos" : collectionRate >= 50 ? "health-card-value warn" : "health-card-value neg";
  }

  const loanEl = document.getElementById("healthLoanUtilisation");
  if (loanEl) loanEl.className = loanUtilisation <= 100 ? "health-card-value pos" : "health-card-value neg";

  const penaltyEl = document.getElementById("healthPenaltyRate");
  if (penaltyEl) penaltyEl.className = penaltyRecovery >= 70 ? "health-card-value pos" : penaltyRecovery >= 40 ? "health-card-value warn" : "health-card-value neg";
}

// ── Members to Follow Up — ranked by urgency (highest arrears + interest owed) ──
function renderFollowUpList() {
  const container = document.getElementById("followupList");
  const countEl = document.getElementById("followupCount");
  if (!container) return;

  /* THE DISTINCTION, made visible. liveArrearsTotal and liveUpcomingTotal
     (loadLiveArrears(), above) are already correctly SEPARATED — this just
     shows both instead of only ever showing one and folding the other in
     silently. Runs whenever obligations have loaded, independent of whether
     cycle.equity (a different endpoint) has anything to flag below, so the
     two figures are visible even when nobody currently needs following up. */
  const summaryEl = document.getElementById("followupSummary");
  if (summaryEl) {
    const hasData = liveArrearsByMember.size > 0 || liveArrearsTotal > 0 || liveUpcomingTotal > 0;
    summaryEl.hidden = !hasData;
    if (hasData) {
      setText(document.getElementById("followupOverdueTotal"), formatCurrency(liveArrearsTotal));
      setText(document.getElementById("followupUpcomingTotal"), formatCurrency(liveUpcomingTotal));
    }
  }

  if (!cycleEquity?.members?.length) {
    container.textContent = "";
    container.appendChild(emptyState("", "No member data available"));
    if (countEl) countEl.textContent = "0";
    return;
  }

  // Pick members with anything outstanding: arrears from obligations + interest owed on loans
  const flagged = [];
  for (const row of cycleEquity.members) {
    const arrears = liveArrearsForMember(row.uid);
    const interestOwed = numberOf(row.interestOwed || "0");
    const totalOwed = arrears + interestOwed;
    if (totalOwed > 0) {
      flagged.push({
        name: row.fullName || "Unknown",
        uid: row.uid,
        arrears,
        interestOwed,
        totalOwed,
      });
    }
  }

  flagged.sort((a, b) => b.totalOwed - a.totalOwed);

  container.textContent = "";
  if (countEl) countEl.textContent = String(flagged.length);

  if (flagged.length === 0) {
    container.appendChild(emptyState("", "All members are up to date — nothing to follow up"));
    return;
  }

  /* Each row is a BUTTON, not a div — the whole row is the tap target (44px
     min-height, per the project's accessibility baseline), and it deep-links
     straight into recording a payment for that member on manage_payments.html
     (the ?groupId&memberId&tab=record contract that page already reads). A
     follow-up list that only displays who owes money, with no way to act on
     it from the same tap, is a report; this makes it a worklist. */
  const list = el("div", "followup-list");
  flagged.slice(0, 10).forEach((f) => {
    const item = document.createElement("button");
    item.type = "button";
    item.className = "followup-item";

    const avatar = el("span", "followup-avatar");
    avatar.setAttribute("aria-hidden", "true");
    avatar.textContent = (f.name || "?").trim().charAt(0).toUpperCase();

    const info = el("div", "followup-info");
    const name = el("div", "followup-name");
    name.textContent = f.name;
    const detail = el("div", "followup-detail");
    /* SPLIT the total only when there IS a split. With interest at zero this
       printed "MWK 90,000.00 arrears" beside an amount of "MWK 90,000.00" —
       the same figure twice on one row, which is noise, not a breakdown. When
       there is only one component, name what it is instead of restating it. */
    const parts = [];
    if (f.arrears > 0) parts.push(`${formatCurrency(f.arrears)} arrears`);
    if (f.interestOwed > 0) parts.push(`${formatCurrency(f.interestOwed)} interest owed`);
    detail.textContent = parts.length > 1
      ? parts.join(" · ")
      : (f.interestOwed > 0 ? "Interest owed on loans" : "Unpaid contributions");
    info.append(name, detail);

    const amount = el("span", "followup-amount");
    amount.textContent = formatCurrency(f.totalOwed);

    const cue = el("span", "followup-cue");
    cue.setAttribute("aria-hidden", "true");
    cue.textContent = "›";

    item.append(avatar, info, amount, cue);
    item.setAttribute(
      "aria-label",
      `${f.name}, owes ${formatCurrency(f.totalOwed)} — record a payment`,
    );
    item.addEventListener("click", () => {
      if (!currentGroupId) return;
      const params = new URLSearchParams({
        groupId: currentGroupId,
        memberId: f.uid,
        tab: "record",
      });
      window.location.href = `manage_payments.html?${params.toString()}`;
    });

    list.appendChild(item);
  });
  container.appendChild(list);

  if (flagged.length > 10) {
    const more = el("div");
    more.style.cssText = "text-align: center; padding: var(--bn-space-3); color: var(--bn-gray); font-size: var(--bn-text-sm);";
    more.textContent = `+${flagged.length - 10} more members to follow up`;
    container.appendChild(more);
  }
}

/** Sum live arrears for a single member from the pre-loaded liveArrears data. */
function liveArrearsForMember(uid) {
  /* THIS RETURNED THE WRONG NUMBER ENTIRELY.
     It read cycle.equity's `shortfallVsTarget`, which is how far a member is
     behind the per-cycle BORROWING target — nothing to do with unpaid
     contributions. On a group where everyone had borrowed enough, every
     member scored 0 and "Members to Follow Up" showed "all up to date" while
     5 members genuinely owed MWK 129,900.
     It also added `interestOwed`, which the CALLER adds again — so any member
     it did flag was ranked on double-counted interest.
     Now reads the per-member arrears captured in loadLiveArrears(), the same
     obligations pass that produces this page's arrears total. */
  return liveArrearsByMember.get(String(uid)) || 0;
}

// ── Card-info popovers ──────────────────────────────────────────────────────
// Page-local adaptation of admin_dashboard_sql.js's setupStatCardPopovers
// (not imported — that mechanism is hard-scoped to admin_dashboard's
// .stat-card-wrap and is left untouched). Attaches a small "i" toggle +
// popover to a positioned card ancestor (.page-stat or .breakdown-card, both
// given `position: relative` in analytics.html's inline <style>).
/* Titles and wording match what each tile ACTUALLY shows (see
   applySummaryTilesFromServer). The old copy described figures these tiles do
   not carry: "Total Income" claimed to include loan interest (it does not — it
   is contributions only), and "Net Profit" claimed to be income minus loans
   disbursed, which for the live QA group is 365,000.00 while the tile renders
   cashPosition of 486,549.97. A tooltip that disagrees with the number beside
   it is worse than no tooltip. */
const STATIC_TILE_INFO = [
  ["totalIncome", "Total contributed",
    "Settled member contributions (seed money, monthly contributions and service fees) paid into the group. This is members' own capital, not group earnings."],
  ["totalExpenses", "Loans Disbursed",
    "Loan principal paid out to members (approved, disbursed, completed and defaulted loans). This money is lent, not spent — it returns with interest."],
  ["netProfit", "Cash position",
    "Money the group is holding right now: contributions, less loans disbursed, plus loan repayments and penalties collected. Most of it is members' capital and is owed back to them — it is NOT profit."],
  ["loanInterest", "Interest received",
    "Interest paid into the group's interest pool from loan repayments this cycle. This — with any penalties collected — is what the group has actually earned."],
];

/**
 * Attach the "i" info affordance to a card.
 *
 * Delegates to the SHARED card_info module, which renders the panel on
 * <body> rather than inside the card. The previous in-card implementation was
 * clipped by ancestor overflow (the stat row and chart grid scroll) and
 * trapped by the cards' hover transform, which creates a containing block
 * that even position:fixed cannot escape — so the panel was cut off.
 * @param {HTMLElement} cardEl the card to attach to
 * @param {string} infoText plain-text explanation
 * @param {string} ariaLabel accessible name for the toggle
 */
function attachCardPopover(cardEl, infoText, ariaLabel, cardTitle, rowsProvider) {
  if (!cardEl || !infoText) return;
  // Routed through the shared infoContent() so these panels carry the same
  // title-then-explanation structure as every other "i" button in the app,
  // instead of opening as one unlabelled paragraph.
  const title = cardTitle
    || cardEl.querySelector(".breakdown-card-title, .page-stat-label, .stat-label")?.textContent?.trim()
    || "";
  attachCardInfo(cardEl, {
    label: ariaLabel,
    /* Built at OPEN time, not attach time. These toggles are attached once,
       before any group is chosen, so rows captured at attach time would be
       permanently empty — which is why these four panels carried a sentence and
       no derivation at all. */
    content: (host) =>
      infoContent({
        title,
        description: infoText,
        rows: typeof rowsProvider === "function" ? rowsProvider() : undefined,
      })(host),
  });
}

/**
 * One-shot init: attach the "i" popover to each of the 4 static summary
 * tiles. Display/affordance only — no data dependency, safe to run before
 * any group is selected.
 */
// "?" helpers for the Group health cards: what each percentage divides by what (from renderGroupHealth).
const HEALTH_HELP = [
  ["healthCollectionRate", "Collection rate", "Money members have paid (approved only) as a share of what the group's rules asked of them so far this cycle: seed money, the service fee if required, and the monthly contribution for every cycle month that has begun, for every member. Worked out by the server, this year's cycle to date."],
  ["healthMembersPaying", "Members paying", "Members with at least one approved or completed payment, out of all members in the group."],
  ["healthAvgContribution", "Average contribution", "Total contributed divided by the number of members. All time."],
  ["healthLoanUtilisation", "Loan utilisation", "Loans paid out as a percentage of contributions collected. All time."],
  ["healthInterestYield", "Interest yield", "Interest earned as a percentage of loan principal paid out. All time."],
  ["healthPenaltyRate", "Penalty recovery", "Penalties collected as a percentage of penalties charged. All time."],
];
function initHealthHelp() {
  HEALTH_HELP.forEach(([id, title, description]) => {
    const card = document.getElementById(id)?.closest(".health-card");
    if (card) attachCardInfo(card, { label: `About ${title}`, content: infoContent({ title, description }) });
  });
}

const MEMBER_COLUMN_HELP = {
  "Contributed": "What this member has paid into the group in the current cycle, from the cycle equity report.",
  "Borrowed": "Loan principal this member has taken in the current cycle.",
  "Interest paid": "Loan interest this member has already paid.",
  "Interest owed": "Loan interest this member has agreed to pay but not yet paid.",
  "Status": "On target, or needs a forced loan when the member has borrowed less than the group's per-cycle borrowing target.",
};

function initStaticStatPopovers() {
  STATIC_TILE_INFO.forEach(([id, label, infoText]) => {
    const valueEl = document.getElementById(id);
    const wrap = valueEl?.closest(".page-stat");
    if (!wrap) return;
    attachCardPopover(wrap, infoText, `${label} explanation`, label, () =>
      headlineTileRows(id),
    );
  });
}

/**
 * Derivation rows for the four headline tiles, read from the loaded accounting
 * summary at OPEN time.
 *
 * These panels previously showed a sentence and nothing else — no way to see
 * what a figure was made of. Cash Position especially: it is the one tile that
 * is a formula rather than a stored total, and it was the tile that used to be
 * mislabelled "Net Profit", so showing its parts is the whole point.
 *
 * Every value is a field the server already returned. Nothing is added up here.
 * @param {string} id the tile's value-element id
 * @return {Array|undefined}
 */
function headlineTileRows(id) {
  const a = accounting;
  if (!a) return undefined;
  const m = (v) => formatCurrency(v != null ? v : "0.00");

  if (id === "totalIncome") {
    return [
      ["Seed money", m(a.seedMoneyContributed)],
      ["Monthly contributions", m(a.monthlyContributionContributed)],
      ["Service fees", m(a.serviceFeeContributed)],
      ["Total contributed", m(a.totalContributed)],
    ];
  }
  if (id === "totalExpenses") {
    return [
      ["Principal lent out", m(a.totalDisbursed)],
      ["Still owed on loans", m(a.outstandingLoanPrincipal)],
      ["Repayments received", m(a.loanRepaymentsReceived)],
    ];
  }
  if (id === "netProfit") {
    // The formula, spelled out, in the order the server applies it.
    return [
      ["Contributions in", m(a.totalContributed)],
      ["Less loans paid out", `− ${m(a.totalDisbursed)}`],
      ["Plus repayments in", `+ ${m(a.loanRepaymentsReceived)}`],
      ["Plus penalties collected", `+ ${m(a.penaltiesCollected)}`],
      ["Cash position", m(a.cashPosition)],
    ];
  }
  if (id === "loanInterest") {
    return [
      ["Interest earned", m(a.interestEarned)],
      ["Penalties collected", m(a.penaltiesCollected)],
      ["Penalties still outstanding", m(a.penaltiesOutstanding)],
      ["Penalties waived", m(a.penaltiesWaived)],
    ];
  }
  return undefined;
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

function setText(node, value) {
  if (node) node.textContent = value;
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
      showToast("You do not have permission to view this.", "error");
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
