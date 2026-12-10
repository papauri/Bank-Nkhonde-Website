/**
 * financial_reports_sql.js — SQL port of financial_reports.js (the
 * treasurer's report: money in, money out, outstanding balances, and
 * per-member standing — mirrors the group's real monthly report). Not wired
 * into any page until the cutover — see BUILD_PLAN.md.
 *
 * HARD RULE: no client-side money math beyond simple summation of
 * already-server-computed figures. Every arrears/interest/repayment/balance
 * figure comes straight from the API. This file only SUMS server-returned
 * decimal strings for report totals — it never derives a new financial
 * figure (no interest, no penalty, no "amount due" calculation happens here).
 *
 * ENDPOINT CONTRACT (verified by reading api/handlers/payments.php,
 * api/handlers/loans.php directly):
 *   groups.mine          -> via listMyGroups(); filtered to
 *                           admin/senior_admin/treasurer (this is the
 *                           treasurer's report).
 *   members.list          -> GET, {groupId} -> {members:[{uid, fullName, ...}]}.
 *   payments.list         -> GET, {groupId[, year]} -> {payments:[...]}. Only
 *                           approved/completed rows are counted as real money
 *                           IN — a pending claim is never counted as income.
 *   payments.obligations  -> GET, {groupId, uid} -> per-member live arrears
 *                           (incl. penalty) — used ONLY to show "who has not
 *                           paid" per member, exactly as
 *                           contributions_overview_sql.js does. Never
 *                           recomputed, read verbatim.
 *   loans.list            -> GET, {groupId} -> {loans:[...]}
 *                           (principalAmount, totalInterest, amountRepaid,
 *                           remainingBalance, status). Money OUT = principal
 *                           disbursed; outstanding balances = remainingBalance,
 *                           both server-computed, summed here only.
 *
 * EXPORT: #exportBtn triggers a server-generated CSV via the
 * exports.report GET endpoint (downloadExport() in api.js — anchor-click
 * browser download, no client-side CSV composition, no innerHTML).
 *
 * DEFERRED (toast + reported, never invented):
 *   - PDF export (the original built a print window from client-composed
 *     HTML strings using innerHTML with server-sourced names/amounts — that
 *     pattern is exactly the XSS risk this port must not carry over; the
 *     CSV export above is the only export endpoint that exists today).
 *   - Emailing a report to members (no reports.email / mail-merge endpoint).
 *   - Scheduled/automated monthly reports (no scheduling endpoint).
 *   - Quarterly/Annual tab granularity — the original had no distinct data
 *     source for these even under Firebase; wiring them would need a
 *     payments.list date-range parameter beyond the existing `year` filter.
 */

import {apiGet, requireSession, listMyGroups, ApiError, redirectToLogin, downloadExport} from "./api.js";
import { formatCurrency } from "./utils_financial.js";
import { owedMonths } from "./obligation_months.js";
import { mountAccountingDownload } from "./accounting_download.js";
import { enhanceTable } from "./bn_table_grid.js?v=20261229";
import { hideIfSingleGroup, formatDateTime, isoSortKey } from "./ui.js?v=20261231";
import { stampsFor } from "./breakdown_data.js?v=20261228";

const REPORT_ADMIN_ROLES = ["admin", "senior_admin", "treasurer"];
const SETTLED_STATUSES = ["approved", "completed"];
/**
 * Loan statuses where the money HAS LEFT THE BOX.
 *
 * The DB enum is: pending | approved | rejected | disbursed | completed | defaulted.
 * There is no 'active' status — and `loans.approve` sets 'approved' (nothing in the
 * API ever sets 'disbursed'), so omitting 'approved' here would report the group's
 * total loaned-out as ZERO. 'defaulted' counts too: the cash still went out, and a
 * report that hides defaults understates what the group is owed.
 */
const DISBURSED_LOAN_STATUSES = ["approved", "disbursed", "completed", "defaulted"];

let currentUser = null;
let currentGroupId = null;
let currentGroupName = "";
let members = [];
let payments = [];
let loans = [];
/** loans.list's server-computed `summary` block (ALL-loan-rows scope). */
let loansSummary = null;
/** uid -> obligations response (payments.obligations), live snapshot. */
let obligationsByUid = new Map();
/** payments.accountingSummary response — the group's money-accurate position. */
let accountingSummary = null;

const groupSelector = () => document.getElementById("groupSelector");
const detailedReportEl = () => document.getElementById("detailedReport");
const accountingSummaryBodyEl = () => document.getElementById("accountingSummaryBody");
const exportBtn = () => document.getElementById("exportBtn");
const spinner = () => document.getElementById("spinner");
const statementMemberSelectEl = () => document.getElementById("statementMemberSelect");
const statementExportBtnEl = () => document.getElementById("statementExportBtn");
const statementContributionsEl = () => document.getElementById("statementContributions");
const statementLoanAccountEl = () => document.getElementById("statementLoanAccount");
const statementPenaltiesEl = () => document.getElementById("statementPenalties");

/**
 * Router-compatible entry point. Body is identical to the former
 * DOMContentLoaded handler; the SPA router (scripts/spa-router.js) calls this
 * directly after every content swap, and the guarded bootstrap below covers
 * a normal hard page load.
 * @return {Promise<void>}
 */
export async function init() {
  setupEventListeners();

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
    currentGroupName = e.target.selectedOptions?.[0]?.textContent || "";
    if (currentGroupId) {
      sessionStorage.setItem("selectedGroupId", currentGroupId);
      await loadReportData();
    } else {
      const acctBody = document.getElementById("accountingDownloadBody");
      if (acctBody && acctBody.__acctPanel) acctBody.__acctPanel.update({groupId: ""});
    }
  });

  // #downloadBtn does not exist in pages/financial_reports.html — the real
  // control is #exportBtn, wired here to the server-generated CSV
  // (exports.report) via downloadExport() — no client-side CSV composition.
  exportBtn()?.addEventListener("click", () => {
    if (!currentGroupId) {
      showToast("Select a group first", "info");
      return;
    }
    downloadExport("exports.report", {groupId: currentGroupId});
  });

  // Admin per-member Account Statement: uses the members array already loaded
  // by loadMembers() for this group — populateStatementMemberSelect() fills
  // #statementMemberSelect from that same `members` module var.
  statementMemberSelectEl()?.addEventListener("change", (e) => {
    loadMemberStatement(e.target.value);
  });

  statementExportBtnEl()?.addEventListener("click", () => {
    if (!currentGroupId) {
      showToast("Select a group first", "info");
      return;
    }
    const uid = statementMemberSelectEl()?.value;
    if (!uid) {
      showToast("Select a member first", "info");
      return;
    }
    downloadExport("exports.statement", {groupId: currentGroupId, uid});
  });

  // Monthly/Quarterly/Annual tabs: no distinct data source exists yet (see
  // DEFERRED note) — every tab reloads the same monthly report rather than
  // silently doing nothing.
  document.querySelectorAll(".tab").forEach((tab) => {
    tab.addEventListener("click", async () => {
      document.querySelectorAll(".tab").forEach((t) => t.classList.remove("active"));
      tab.classList.add("active");
      if (tab.textContent?.trim() !== "Monthly") {
        showToast("Quarterly/Annual breakdowns are not available yet — showing the monthly report.", "info");
      }
      if (currentGroupId) {
        await loadReportData();
        document.getElementById("detailedReport")?.scrollIntoView({ behavior: "smooth", block: "start" });
      }
    });
  });
}

async function loadAdminGroups() {
  showSpinner(true);
  try {
    const groups = await listMyGroups();
    const adminGroups = groups.filter((g) => REPORT_ADMIN_ROLES.includes(g.myRole));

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
    currentGroupName = chosen.groupName || chosen.name || "";
    if (selector) { selector.value = currentGroupId; hideIfSingleGroup(selector); }
    sessionStorage.setItem("selectedGroupId", currentGroupId);

    await loadReportData();
  } catch (error) {
    handleApiError(error, "Failed to load groups");
  } finally {
    showSpinner(false);
  }
}

/** Give the headline figure links the selected group. */
function patchGroupLinks() {
  if (!currentGroupId) return;
  document.querySelectorAll("a[data-group-link]").forEach((a) => {
    const url = new URL(a.getAttribute("href"), window.location.href);
    url.searchParams.set("groupId", currentGroupId);
    a.setAttribute("href", url.pathname.split("/").pop() + url.search);
  });
}

async function loadReportData() {
  if (!currentGroupId) return;
  patchGroupLinks();
  showSpinner(true);
  try {
    await loadMembers();
    mountAccountingPanel();
    await loadPayments();
    await loadLoans();
    await loadLiveObligations();
    await loadAccountingSummary();

    renderAccountingSummary();
    renderDetailedReport();
    populateStatementMemberSelect();
  } catch (error) {
    handleApiError(error, "Failed to load report data");
  } finally {
    showSpinner(false);
  }
}

/**
 * Mount or re-point the "Accounting download" panel at the selected group and
 * its member list (admin view: member select shown, the server scopes it).
 */
function mountAccountingPanel() {
  const body = document.getElementById("accountingDownloadBody");
  if (!body) return;
  mountAccountingDownload(body, {groupId: currentGroupId || "", isAdmin: true, members});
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

/** Live per-member arrears snapshot — "who has not paid", server-computed. */
async function loadLiveObligations() {
  obligationsByUid = new Map();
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
    members.forEach((m, index) => obligationsByUid.set(m.uid, results[index]));
  } catch (error) {
    console.error("Failed to load live obligations", error);
  }
}

/**
 * The group's money-accurate position — every figure server-computed, no
 * client-side aggregation. Failure here must never block the rest of the
 * report; the summary tiles/section simply show a muted note.
 */
async function loadAccountingSummary() {
  try {
    accountingSummary = await apiGet("payments.accountingSummary", {groupId: currentGroupId});
  } catch (error) {
    accountingSummary = null;
    handleApiError(error, "Failed to load accounting summary");
  }
}

/** Sum of a member's live arrears across seed money, service fee and every month. */
function liveArrearsFor(uid) {
  const obligations = obligationsByUid.get(uid);
  if (!obligations) return 0;
  let total = numberOf(obligations.seedMoney?.arrears) + numberOf(obligations.serviceFee?.arrears);
  // Owed months only — a month outside the cycle (or not begun) owes nothing.
  owedMonths(obligations).forEach((m) => {
    total += numberOf(m.arrears);
  });
  return total;
}

// ── Group Accounting: full authoritative breakdown, one row per server
// field — no client-side aggregation, no innerHTML. ───────────────────────
function renderAccountingSummary() {
  const tbody = accountingSummaryBodyEl();
  if (!tbody) return;
  tbody.textContent = "";
  // DATES_PLAN D2: all-time figures; when they are true (server time of payments.accountingSummary).
  const table = tbody.closest("table");
  const box = table && (table.closest(".table-container") || table);
  if (box && box.parentElement) {
    let line = box.parentElement.querySelector(":scope > .bn-stat-sub[data-as-of]");
    if (!line) {
      line = document.createElement("p");
      line.className = "bn-stat-sub";
      line.dataset.asOf = "";
      box.after(line);
    }
    line.textContent = accountingSummary && accountingSummary.asOf
      ? `All time, as of ${formatDateTime(accountingSummary.asOf)}` : "";
  }

  if (!accountingSummary) {
    const row = document.createElement("tr");
    const td = document.createElement("td");
    td.colSpan = 2;
    td.appendChild(emptyState("", "Accounting summary unavailable right now"));
    row.appendChild(td);
    tbody.appendChild(row);
    return;
  }

  const rows = [
    {label: "Total contributed", key: "totalContributed"},
    {label: "Loans given out", key: "totalDisbursed"},
    {label: "Loans still to be paid back", key: "outstandingLoanPrincipal"},
    {label: "Interest received", key: "interestEarned"},
    {label: "Loan repayments received", key: "loanRepaymentsReceived"},
    {label: "Penalties charged", key: "penaltiesCharged", group: true},
    {label: "Penalties collected", key: "penaltiesCollected", group: true},
    {label: "Penalties waived", key: "penaltiesWaived", group: true},
    {label: "Penalties outstanding", key: "penaltiesOutstanding", group: true},
    {label: "Cash the group holds", key: "cashPosition", emphasis: true},
  ];

  rows.forEach((row) => {
    const tr = document.createElement("tr");
    if (row.group) tr.className = "cell-muted";

    const labelTd = document.createElement("td");
    labelTd.dataset.label = "Figure";
    labelTd.textContent = row.label;
    tr.appendChild(labelTd);

    const valueTd = document.createElement("td");
    valueTd.dataset.label = "Amount (MWK)";
    valueTd.className = row.emphasis ? "cell-right cell-nowrap text-emphasis" : "cell-right cell-nowrap";
    valueTd.textContent = formatCurrency(accountingSummary[row.key]);
    tr.appendChild(valueTd);

    tbody.appendChild(tr);
  });
}

// ── Detailed report: per-member contribution standing + loan summary ──────
function renderDetailedReport() {
  const container = detailedReportEl();
  if (!container) return;
  container.textContent = "";

  container.appendChild(reportHeader());
  const contributionsSection = memberContributionsSection();
  const loansSection = loanSummarySection();
  container.appendChild(contributionsSection);
  container.appendChild(loansSection);
  // Spreadsheet view of the two report tables (rebuilt on every render, so enhanced after each one). Neither has a
  // pager of its own, so the grid pages them. The statement ledgers and the key/value accounting table stay as they
  // are: their order is the story (running balances) and they end in total rows.
  const contributionsTable = contributionsSection.querySelector("table");
  if (contributionsTable) enhanceTable(contributionsTable, { label: "Member contributions", key: "report-members" });
  const loansTable = loansSection.querySelector("table");
  if (loansTable) enhanceTable(loansTable, { label: "Loan summary", key: "report-loans" });
}

function reportHeader() {
  const header = el("div", "report-header");
  const title = el("h3");
  title.textContent = currentGroupName ? `${currentGroupName} — Financial Report` : "Financial Report";
  const generated = document.createElement("p");
  generated.className = "cell-muted";
  generated.textContent = `Generated: ${new Date().toLocaleDateString("en-US", {
    weekday: "long", year: "numeric", month: "long", day: "numeric",
  })}`;
  header.append(title, generated);
  return header;
}

function memberContributionsSection() {
  const section = el("div");
  const heading = el("h4");
  heading.textContent = "Member Contributions";
  section.appendChild(heading);

  if (members.length === 0) {
    section.appendChild(emptyState("", "No members in this group yet"));
    return section;
  }

  const rows = members.map((member) => {
    const memberPayments = payments.filter(
      (p) => p.uid === member.uid && SETTLED_STATUSES.includes(p.approvalStatus),
    );
    const totalPaid = memberPayments.reduce((sum, p) => sum + numberOf(p.amountPaid), 0);
    const arrears = liveArrearsFor(member.uid);
    // STORY_PLAN S1: server flags. BEHIND = the member's own overdue figure (payments.obligations summary.overdue:
    // money past its due date) above zero; TOP stamps = loans.list borrowerHighlights (this cycle, whole group).
    const ob = obligationsByUid.get(member.uid);
    const hl = (loans.find((l) => l.borrowerId === member.uid && l.borrowerHighlights) || {}).borrowerHighlights || {};
    const flags = {
      behind: !!(ob && ob.summary && numberOf(ob.summary.overdue) > 0),
      topBorrower: hl.topBorrower === true,
      topInterest: hl.topInterest === true,
    };
    // DATES_PLAN D2: the latest date one of these settled payments was paid (server dates, compared as text).
    const lastPaid = memberPayments.map((p) => String(p.paidAt || p.createdAt || "")).filter(Boolean).sort().pop() || null;
    return {
      name: member.fullName || "Unknown",
      totalPaid,
      lastPaid,
      arrears,
      paying: arrears <= 0 && totalPaid > 0,
      flags,
    };
  });

  const table = document.createElement("table");
  table.className = "table table-responsive";

  const thead = document.createElement("thead");
  const headRow = document.createElement("tr");
  // The (MWK) columns are built by moneyCell(), which right-aligns; the headers
  // did not, so each label sat away from its own figures.
  ["Member", "Total Paid (MWK)", "Last paid", "Outstanding (MWK)", "Standing"].forEach((label) => {
    const th = document.createElement("th");
    if (label.includes("(MWK)")) th.className = "cell-right";
    th.textContent = label;
    headRow.appendChild(th);
  });
  thead.appendChild(headRow);
  table.appendChild(thead);

  const tbody = document.createElement("tbody");
  let totalPaidSum = 0;
  let arrearsSum = 0;

  rows.forEach((row) => {
    totalPaidSum += row.totalPaid;
    arrearsSum += row.arrears;

    const tr = document.createElement("tr");

    const nameTd = document.createElement("td");
    nameTd.dataset.label = "Member";
    nameTd.className = "cell-name";
    nameTd.textContent = row.name;
    for (const s of stampsFor(row.flags)) {
      s.style.marginLeft = "6px";
      nameTd.appendChild(s);
    }
    tr.appendChild(nameTd);

    tr.appendChild(moneyCell("Total Paid", row.totalPaid, "cell-success"));
    tr.appendChild(dateCell("Last paid", row.lastPaid));
    tr.appendChild(moneyCell("Outstanding", row.arrears, row.arrears > 0 ? "cell-danger" : "cell-success"));

    const standingTd = document.createElement("td");
    standingTd.dataset.label = "Standing";
    const badge = el("span", `status-badge ${row.paying ? "completed" : "unpaid"}`);
    badge.textContent = row.paying ? "Up to date" : "Behind";
    standingTd.appendChild(badge);
    tr.appendChild(standingTd);

    tbody.appendChild(tr);
  });
  table.appendChild(tbody);

  const tfoot = document.createElement("tfoot");
  const totalRow = document.createElement("tr");
  const totalLabel = document.createElement("td");
  totalLabel.textContent = "TOTAL";
  totalRow.appendChild(totalLabel);
  totalRow.appendChild(moneyCell("Total Paid", totalPaidSum));
  const lastPaidBlank = document.createElement("td");
  lastPaidBlank.dataset.label = "";
  totalRow.appendChild(lastPaidBlank);
  totalRow.appendChild(moneyCell("Outstanding", arrearsSum));
  const blankTd = document.createElement("td");
  blankTd.dataset.label = "";
  totalRow.appendChild(blankTd);
  tfoot.appendChild(totalRow);
  table.appendChild(tfoot);

  section.appendChild(table);
  return section;
}

/**
 * DATES_PLAN D2: a date cell with a sort key; "—" when there is no date.
 * @param {string} label
 * @param {?string} value server date / datetime
 * @return {HTMLTableCellElement}
 */
function dateCell(label, value) {
  const td = document.createElement("td");
  td.dataset.label = label;
  td.className = "cell-nowrap";
  if (value) td.dataset.sort = isoSortKey(value);
  td.textContent = value ? formatDateTime(value) : "—";
  return td;
}

function loanSummarySection() {
  const section = el("div");
  const heading = el("h4");
  heading.textContent = "Loan Summary";
  section.appendChild(heading);

  if (loans.length === 0) {
    section.appendChild(emptyState("", "No loans recorded"));
    return section;
  }

  const table = document.createElement("table");
  table.className = "table table-responsive";

  const thead = document.createElement("thead");
  const headRow = document.createElement("tr");
  ["Borrower", "Borrowed on", "Principal (MWK)", "Interest (MWK)", "Repaid (MWK)", "Remaining (MWK)", "Next due", "Status"].forEach((label) => {
    const th = document.createElement("th");
    if (label.includes("(MWK)")) th.className = "cell-right";
    th.textContent = label;
    headRow.appendChild(th);
  });
  thead.appendChild(headRow);
  table.appendChild(thead);

  const tbody = document.createElement("tbody");
  loans.forEach((loan) => {
    const tr = document.createElement("tr");

    const nameTd = document.createElement("td");
    nameTd.dataset.label = "Borrower";
    nameTd.className = "cell-name";
    nameTd.textContent = loan.borrowerName || "Unknown";
    tr.appendChild(nameTd);

    // DATES_PLAN D2: approval date; a request not yet decided shows when it was sent.
    const borrowedTd = dateCell("Borrowed on", loan.approvedAt || (loan.status === "pending" ? loan.requestedAt : null));
    if (!loan.approvedAt && loan.status === "pending" && loan.requestedAt) {
      borrowedTd.textContent = `Sent on ${formatDateTime(loan.requestedAt)}`;
    }
    tr.appendChild(borrowedTd);

    tr.appendChild(moneyCell("Principal", numberOf(loan.principalAmount ?? loan.approvedAmount)));
    tr.appendChild(moneyCell("Interest", numberOf(loan.totalInterest)));
    tr.appendChild(moneyCell("Repaid", numberOf(loan.amountRepaid), "cell-success"));
    tr.appendChild(moneyCell("Remaining", numberOf(loan.remainingBalance), "cell-danger"));
    tr.appendChild(dateCell("Next due", loan.nextDueDate));

    const statusTd = document.createElement("td");
    statusTd.dataset.label = "Status";
    const statusClass = loan.status === "completed" ? "success" : loan.status === "active" || loan.status === "disbursed" ? "info" : "warning";
    const badge = el("span", `badge badge-${statusClass}`);
    badge.textContent = loan.status || "unknown";
    statusTd.appendChild(badge);
    tr.appendChild(statusTd);

    tbody.appendChild(tr);
  });
  table.appendChild(tbody);
  section.appendChild(table);
  return section;
}

// ── Admin per-member Account Statement ─────────────────────────────────────
/**
 * Fills #statementMemberSelect from the module-level `members` array
 * (already loaded by loadMembers() for the current group — see line ~213)
 * and resets the picker + ledger sections whenever the group changes.
 */
function populateStatementMemberSelect() {
  const select = statementMemberSelectEl();
  if (!select) return;
  select.textContent = "";
  const placeholder = document.createElement("option");
  placeholder.value = "";
  placeholder.textContent = "Member…";
  select.appendChild(placeholder);

  members.forEach((member) => {
    const option = document.createElement("option");
    option.value = member.uid;
    option.textContent = member.fullName || "Unknown";
    select.appendChild(option);
  });
  select.value = "";
  clearStatementSections();
}

function clearStatementSections() {
  // The prompt is shown once (in the first section); the other two stay blank until a member is chosen.
  [statementContributionsEl(), statementLoanAccountEl(), statementPenaltiesEl()].forEach((container, i) => {
    if (!container) return;
    container.textContent = "";
    if (i === 0) container.appendChild(emptyState("", "Select a member to view their statement"));
  });
}

async function loadMemberStatement(uid) {
  if (!currentGroupId || !uid) {
    clearStatementSections();
    return;
  }
  showSpinner(true);
  try {
    const data = await apiGet("statement.get", {groupId: currentGroupId, uid});
    renderContributionsLedger(data?.contributions);
    renderLoanAccountLedger(data?.loanAccount);
    renderPenaltiesLedger(data?.penalties);
  } catch (error) {
    clearStatementSections();
    handleApiError(error, "Failed to load member statement");
  } finally {
    showSpinner(false);
  }
}

function buildLedgerTable(headers) {
  const wrapper = el("div", "table-container");
  const table = el("table", "table table-responsive");
  const thead = el("thead");
  const headRow = el("tr");
  headers.forEach((h) => {
    const th = el("th");
    // The header labels ARE the ledgerCell() labels, so one set aligns the
    // header and its column together and they cannot drift apart.
    if (LEDGER_MONEY_LABELS.has(h)) {
      th.className = "cell-right";
    }
    th.textContent = h;
    headRow.appendChild(th);
  });
  thead.appendChild(headRow);
  const tbody = el("tbody");
  table.append(thead, tbody);
  wrapper.appendChild(table);
  return {wrapper, tbody};
}

/**
 * Column labels that carry a FIGURE, so their cells are right-aligned.
 *
 * Every statement ledger on this page was built through ledgerCell(), which
 * applied no alignment at all — so "Amount" and "Running Balance" rendered
 * left-aligned while the same figures elsewhere in the app sit right. A column
 * of money is only comparable by eye when the decimal points line up, which is
 * the whole reason the .cell-right utility exists.
 *
 * Keyed on the label rather than sniffing the text, because the label is
 * already the column's identity here (it doubles as data-label for the mobile
 * card view), and a footer cell like "Charged: MWK 1,000.00" would defeat any
 * text-based test.
 */
const LEDGER_MONEY_LABELS = new Set([
  "Amount", "Running Balance", "Running Outstanding", "Charged", "Waived", "Net",
  "Balance", "Outstanding", "Total", "Total Paid", "Principal", "Interest",
  "Repaid", "Remaining", "Payout",
]);

/**
 * A ledger td with its data-label, right-aligned when it holds a figure.
 * @param {string} label column name; also the mobile card's row label
 * @param {string} text already-formatted content
 * @return {HTMLElement}
 */
function ledgerCell(label, text) {
  const td = el("td");
  td.setAttribute("data-label", label);
  if (LEDGER_MONEY_LABELS.has(label)) {
    td.className = "cell-right cell-nowrap";
  }
  td.textContent = text;
  return td;
}

function renderContributionsLedger(contributions) {
  const container = statementContributionsEl();
  if (!container) return;
  container.textContent = "";

  const lines = Array.isArray(contributions?.lines) ? contributions.lines : [];
  const {wrapper, tbody} = buildLedgerTable(["Date", "Type", "Description", "Amount", "Running Balance"]);

  if (lines.length === 0) {
    const row = el("tr");
    const td = ledgerCell("Status", "No entries");
    td.colSpan = 5;
    row.appendChild(td);
    tbody.appendChild(row);
  } else {
    lines.forEach((line) => {
      const row = el("tr");
      row.appendChild(ledgerCell("Date", formatDateLabel(line.date)));
      row.appendChild(ledgerCell("Type", line.type || ""));
      row.appendChild(ledgerCell("Description", line.description || ""));
      row.appendChild(ledgerCell("Amount", formatCurrency(line.amount)));
      row.appendChild(ledgerCell("Running Balance", formatCurrency(line.runningBalance)));
      tbody.appendChild(row);
    });
    const footerRow = el("tr");
    const labelCell = ledgerCell("Total", "Total");
    labelCell.colSpan = 3;
    footerRow.appendChild(labelCell);
    footerRow.appendChild(ledgerCell("Amount", ""));
    footerRow.appendChild(ledgerCell("Running Balance", formatCurrency(contributions?.total)));
    tbody.appendChild(footerRow);
  }

  container.appendChild(wrapper);
}

function renderLoanAccountLedger(loanAccount) {
  const container = statementLoanAccountEl();
  if (!container) return;
  container.textContent = "";

  const lines = Array.isArray(loanAccount?.lines) ? loanAccount.lines : [];
  const {wrapper, tbody} = buildLedgerTable(["Date", "Event", "Loan", "Amount", "Running Outstanding"]);

  if (lines.length === 0) {
    const row = el("tr");
    const td = ledgerCell("Status", "No entries");
    td.colSpan = 5;
    row.appendChild(td);
    tbody.appendChild(row);
  } else {
    lines.forEach((line) => {
      const row = el("tr");
      row.appendChild(ledgerCell("Date", formatDateLabel(line.date)));
      row.appendChild(ledgerCell("Event", line.event || ""));
      row.appendChild(ledgerCell("Loan", line.loanNumber || ""));
      row.appendChild(ledgerCell("Amount", formatCurrency(line.amount)));
      row.appendChild(ledgerCell("Running Outstanding", formatCurrency(line.runningOutstanding)));
      tbody.appendChild(row);
    });
    const footerRow = el("tr");
    const labelCell = ledgerCell("Outstanding", "Outstanding");
    labelCell.colSpan = 4;
    footerRow.appendChild(labelCell);
    footerRow.appendChild(ledgerCell("Running Outstanding", formatCurrency(loanAccount?.outstanding)));
    tbody.appendChild(footerRow);
  }

  container.appendChild(wrapper);
}

function renderPenaltiesLedger(penalties) {
  const container = statementPenaltiesEl();
  if (!container) return;
  container.textContent = "";

  const lines = Array.isArray(penalties?.lines) ? penalties.lines : [];
  const {wrapper, tbody} = buildLedgerTable(["Date", "Event", "Amount", "Context"]);

  if (lines.length === 0) {
    const row = el("tr");
    const td = ledgerCell("Status", "No entries");
    td.colSpan = 4;
    row.appendChild(td);
    tbody.appendChild(row);
  } else {
    lines.forEach((line) => {
      const row = el("tr");
      row.appendChild(ledgerCell("Date", formatDateLabel(line.date)));
      row.appendChild(ledgerCell("Event", line.event || ""));
      row.appendChild(ledgerCell("Amount", formatCurrency(line.amount)));
      row.appendChild(ledgerCell("Context", line.context || ""));
      tbody.appendChild(row);
    });
    const footerRow = el("tr");
    footerRow.appendChild(ledgerCell("Charged", `Charged: ${formatCurrency(penalties?.totalCharged)}`));
    footerRow.appendChild(ledgerCell("Waived", `Waived: ${formatCurrency(penalties?.totalWaived)}`));
    footerRow.appendChild(ledgerCell("Net", `Net: ${formatCurrency(penalties?.net)}`));
    const spacer = ledgerCell("", "");
    footerRow.appendChild(spacer);
    tbody.appendChild(footerRow);
  }

  container.appendChild(wrapper);
}

function formatDateLabel(value) {
  if (!value) return "N/A";
  const text = formatDateTime(value);
  return text === "-" ? String(value) : text;
}

function moneyCell(label, amount, cssClass) {
  const td = document.createElement("td");
  td.dataset.label = label;
  td.className = cssClass ? `cell-right cell-nowrap ${cssClass}` : "cell-right cell-nowrap";
  /* ALWAYS two decimals. `toLocaleString()` drops them when a figure happens to
     be whole, so a single column printed "40,000" next to "6,533.34" — the
     decimal points did not line up and right-alignment bought nothing, which is
     the whole point of a money column.
     minimumFractionDigits, not formatCurrency(), because these column headers
     already say "(MWK)" and repeating the unit in every cell would be noise. */
  td.textContent = numberOf(amount).toLocaleString(undefined, {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  });
  return td;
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
