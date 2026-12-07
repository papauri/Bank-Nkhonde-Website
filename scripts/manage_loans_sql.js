/**
 * manage_loans_sql.js — SQL port of manage_loans.js (the LIVE admin
 * loan-management page, Firebase). Ported to the PHP + MySQL API. Zero
 * Firebase imports. Not wired into a page until the cutover — see
 * BUILD_PLAN.md.
 *
 * HARD RULE: no client-side money math. The server (api/lib/money.php via
 * loans.approve / loans.force / repayments.record / repayments.approve) owns
 * ALL interest, penalty, schedule and balance arithmetic. This file only
 * displays numbers the API already returns (loan.totalInterest,
 * loan.totalRepayment, loan.amountRepaid, loan.remainingBalance).
 *
 * Approve/disburse collapse: loans.approve builds the full repayment
 * schedule and prices the loan in one transactional call. There is no
 * separate loans.disburse endpoint, so the original two-step
 * "Approve" -> "Disburse" UI collapses into a single "Approve" action here.
 * The resulting loan status is 'approved' (per the loans table ENUM:
 * pending/approved/rejected/disbursed/completed/defaulted) and is
 * immediately payable — repayments.record/approve accept status IN
 * ('approved','disbursed'). The 'disbursed' status has no endpoint that
 * ever sets it, so the "Disbursed" tab is kept (matching the shared markup)
 * but is structurally always empty on this system.
 *
 * WIRED (cycle 3): loan settings (rules.get/rules.update), forced-loans
 * config + preview (rules.update + cycle.forced.preview), the pending loan
 * PAYMENTS review queue (repayments.pending/.approve/.reject), and bulk
 * reminders (reminders.send). See each section below for endpoint contracts.
 *
 * KNOWN MARKUP/CONTRACT MISMATCHES (page markup is out of scope for this
 * file — flagged for a follow-up brief rather than silently patched):
 *   - #loanSettingsForm has no inputs for contributionPenaltyDailyAmount,
 *     seedMoneyAmount, monthlyContributionAmount or serviceFeeAmount, so
 *     those group_rules fields cannot be viewed/edited from this modal.
 *   - #loanPenaltyRate is labelled "Late Payment Penalty (%)" but is wired to
 *     loanPenaltyDailyAmount (a flat daily amount, not a percentage) because
 *     it is the only penalty field the markup exposes.
 *   - #forcedLoansMethod offers match_highest/match_average/
 *     percentage_of_highest; the server only supports 'fixed_amount' (target
 *     = loanRulesMinCycleLoanAmount) or 'percentage_of_highest'. Both
 *     match_highest and match_average are sent as 'fixed_amount'.
 *   - #reminderRecipient offers all_overdue/all_active/specific; the server
 *     only supports 'all'/'specific'. Both all_* options are sent as 'all'
 *     (the overdue/active distinction is lost server-side).
 */

import {
  apiGet,
  apiPost,
  requireSession,
  listMyGroups,
  ApiError,
  redirectToLogin,
  downloadExport,
  apiUrl,
} from "./api.js";
import { formatCurrency } from "./utils_financial.js";
import { attachCardInfo, infoContent, pageStatInfo } from "./card_info.js";
import { renderQuickAmounts, renderUpcomingInstalments } from "./ui.js?v=20261209";
import { getParam, setParam, bindCardLinks, setTabCount, markTabSelected, makeRowClickable } from "./bn_list_ui.js";
import { enhanceTable } from "./bn_table_grid.js?v=20261209";

// ── Global state ────────────────────────────────────────────────────────────
let currentUser = null;
let selectedGroupId = null;
let adminGroups = [];
let members = [];
let loans = [];
let currentTab = "pending";
let groupRules = null;
let pendingPayments = [];

/**
 * Fully repaid = nothing left to collect. Status alone is NOT enough: a balance
 * can reach zero without approve_repayment() running its completion branch (a
 * direct settlement, a correcting adjustment), leaving a finished loan at status
 * "approved" with a 0.00 balance — which then counted toward Active Loans and
 * was missing from Fully Repaid on both the admin and member views.
 * Kept identical to loan_payments_sql.js so the two sides cannot disagree about
 * which loans are still owing.
 * @param {Object} l
 * @return {boolean}
 */
function isLoanSettled(l) {
  if (l.status === "completed" || l.status === "repaid") return true;
  if (l.status !== "approved" && l.status !== "disbursed") return false;
  // Half a cent of float dust is not a debt; anything real is > 0.01.
  // All-in owed (server `totalOwed`: schedule + penalty + rollover) when the
  // field exists, exactly as loan_payments_sql.js owedOf(); else the balance.
  return numberOf(l.totalOwed != null ? l.totalOwed : l.remainingBalance) <= 0.004;
}

/**
 * Active = disbursed and still owing. Excludes pending/rejected and anything
 * settled.
 * @param {Object} l
 * @return {boolean}
 */
function isLoanActive(l) {
  return (l.status === "approved" || l.status === "disbursed") && !isLoanSettled(l);
}

// ── DOM elements (IDs kept identical to the Firebase original) ─────────────
const groupSelector = () => document.getElementById("groupSelector");
const loansContainer = () => document.getElementById("loansContainer");
const pendingCountEl = () => document.getElementById("pendingCount");
const activeCountEl = () => document.getElementById("activeCount");
const totalDisbursedEl = () => document.getElementById("totalDisbursed");
const totalOutstandingEl = () => document.getElementById("totalOutstanding");
const spinner = () => document.getElementById("spinner");

// ── Init ─────────────────────────────────────────────────────────────────────
/**
 * Router-compatible entry point. Body is identical to the former
 * DOMContentLoaded handler; the SPA router (scripts/spa-router.js) calls this
 * directly after every content swap, and the guarded bootstrap below covers
 * a normal hard page load.
 * @return {Promise<void>}
 */
export async function init() {
  setupEventListeners();
  // Spreadsheet view of both tables. This page has no pager of its own, so the grid pages them. A plain click on a
  // loan row only selects it; a double-click opens the loan (the page's own handler, kept); buttons act at once.
  // The loans table has a detail row under each pending loan, so the grid keeps its order (no sort/filter/paging).
  const pendingPaymentsTable = document.getElementById("pendingLoanPaymentsTable");
  if (pendingPaymentsTable) enhanceTable(pendingPaymentsTable, { label: "Pending loan payments" });
  const loansTable = document.getElementById("loansTable");
  if (loansTable) enhanceTable(loansTable, { label: "Loans" });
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
  const selector = groupSelector();
  if (selector) {
    selector.addEventListener("change", async (e) => {
      selectedGroupId = e.target.value;
      if (selectedGroupId) {
        sessionStorage.setItem("selectedGroupId", selectedGroupId);
        await loadGroupData();
      }
    });
  }

  // pages/manage_loans.html has no refresh control (confirmed — no
  // #refreshBtn or equivalent anywhere in the markup). Left as a safe no-op
  // optional-chained lookup rather than fabricating a target; group data is
  // already reloaded via the group selector's change handler above.
  document.getElementById("refreshBtn")?.addEventListener("click", async () => {
    if (selectedGroupId) await loadGroupData();
  });

  document.getElementById("exportCsvBtn")?.addEventListener("click", () => {
    if (!selectedGroupId) {
      showToast("Select a group first", "info");
      return;
    }
    downloadExport("exports.loans", {groupId: selectedGroupId});
  });

  // The four headline figures drill into the matching tab and scroll to the list.
  bindCardLinks(".bn-stat-link[data-loan-tab]", "loan-tab", (tab) => {
    currentTab = tab;
    renderLoans();
  }, () => document.getElementById("loansListAnchor"));

  // Info panels on the four headline figures.
  attachPageStatInfo("pendingCount", "Pending Requests",
    "Loan requests members have submitted that are waiting for an admin decision. None of this money has moved yet.");
  attachPageStatInfo("activeCount", "Active Loans",
    "Loans that have been approved or disbursed and are being repaid. Members are current on these.");
  attachPageStatInfo("totalDisbursed", "Total Disbursed",
    "Total loan principal paid out to members so far. Counts approved, disbursed and completed loans.");
  attachPageStatInfo("totalOutstanding", "Outstanding Balance",
    "What members still owe on active loans right now. This is today's position.");

  // The tabs are the ONLY status filter now — the duplicate (and broken)
  // #loanFilterDropdown was removed from the page. See the comment beside
  // the tab strip in manage_loans.html.
  document.querySelectorAll(".action-tab").forEach((tab) => {
    tab.addEventListener("click", () => {
      currentTab = tab.dataset.tab;
      setParam("tab", currentTab);
      renderLoans();
    });
  });

  document.getElementById("borrowerFilterDropdown")?.addEventListener("change", () => {
    syncClearFiltersBtn();
    renderLoans();
    document.getElementById("loansContainer")?.scrollIntoView({ behavior: "smooth", block: "start" });
  });

  document.getElementById("clearLoanFiltersBtn")?.addEventListener("click", () => {
    const borrower = document.getElementById("borrowerFilterDropdown");
    if (borrower) borrower.value = "all";
    syncClearFiltersBtn();
    renderLoans();
  });

  // Quick-action shortcut to the relocated Forced Loans panel at the foot of
  // the page: open the disclosure, then scroll it into view.
  document.getElementById("forcedLoansShortcut")?.addEventListener("click", () => {
    const panel = document.getElementById("forcedLoansPanel");
    if (!panel) return;
    panel.open = true;
    panel.scrollIntoView({behavior: "smooth", block: "start"});
  });

  document.getElementById("newLoanBtn")?.addEventListener("click", () => openNewLoanModal());
  document.getElementById("recordPaymentBtn")?.addEventListener("click", () => openRecordPaymentModal());
  document.getElementById("loanSettingsBtn")?.addEventListener("click", openLoanSettingsModal);
  document.getElementById("communicationsBtn")?.addEventListener("click", () => openCommunicationsModal());
  document.getElementById("acctPeriodFilter")?.addEventListener("change", renderAccountantSummary);
  document.getElementById("configForcedLoansBtn")?.addEventListener("click", openForcedLoansConfigModal);

  setupModalCloseHandlers("newLoanModal", "closeNewLoanModal", "cancelNewLoan");
  setupModalCloseHandlers("recordPaymentModal", "closeRecordPaymentModal", "cancelRecordPayment");
  setupModalCloseHandlers("loanSettingsModal", "closeLoanSettingsModal", "cancelLoanSettings");
  setupModalCloseHandlers("communicationsModal", "closeCommunicationsModal", "cancelCommunications");
  setupModalCloseHandlers("forcedLoansConfigModal", "closeForcedLoansConfigModal", "cancelForcedLoansConfig");

  document.getElementById("newLoanForm")?.addEventListener("submit", handleNewLoan);
  document.getElementById("recordPaymentForm")?.addEventListener("submit", handleRecordPayment);
  document.getElementById("loanSettingsForm")?.addEventListener("submit", handleSaveLoanSettings);
  document.getElementById("communicationsForm")?.addEventListener("submit", handleSendReminder);
  document.getElementById("forcedLoansConfigForm")?.addEventListener("submit", handleSaveForcedLoansConfig);

  // The new-loan interest/total preview is informational only — the server
  // prices the loan for real at approval time. No client math here.
  document.getElementById("loanAmount")?.addEventListener("input", updateLoanPreviewNote);
  document.getElementById("loanPeriod")?.addEventListener("change", updateLoanPreviewNote);
  document.getElementById("loanInterestRate")?.addEventListener("input", updateLoanPreviewNote);

  document.getElementById("reminderRecipient")?.addEventListener("change", (e) => {
    const specificGroup = document.getElementById("specificMemberGroup");
    if (specificGroup) specificGroup.style.display = e.target.value === "specific" ? "block" : "none";
  });

  document.getElementById("messageType")?.addEventListener("change", updateMessageTemplate);

  document.getElementById("forcedLoansMethod")?.addEventListener("change", (e) => {
    const group = document.getElementById("percentageThresholdGroup");
    if (group) group.style.display = e.target.value === "percentage_of_highest" ? "block" : "none";
  });

  document.getElementById("forcedLoansToggle")?.addEventListener("change", handleToggleForcedLoans);
  document.getElementById("calculateForcedLoansBtn")?.addEventListener("click", calculateForcedLoans);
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
    adminGroups = groups.filter((g) => ["admin", "senior_admin", "treasurer"].includes(g.myRole));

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

    /* A groupId in the URL wins over the stored one: a deep link from another
       page names the group it means, and honouring the session instead would
       land the caller on a different group's loans. Still validated against
       adminGroups, so a URL can never select a group the caller doesn't admin. */
    const urlGroupId = new URLSearchParams(window.location.search).get("groupId");
    const sessionGroupId = urlGroupId || sessionStorage.getItem("selectedGroupId");
    const match = adminGroups.find((g) => (g.groupId || g.id) === sessionGroupId);
    const chosen = match || adminGroups[0];
    selectedGroupId = chosen.groupId || chosen.id;
    sessionStorage.setItem("selectedGroupId", selectedGroupId);
    if (selector) selector.value = selectedGroupId;

    await loadGroupData();
  } catch (error) {
    handleApiError(error, "Failed to load groups");
  } finally {
    showSpinner(false);
  }
}

/**
 * Open the loan named in the URL (`?loanId=…`), e.g. from the admin dashboard's
 * Active Loans modal "Manage" button.
 *
 * THIS PAGE PREVIOUSLY READ NO URL PARAMETERS AT ALL, so every deep link into a
 * specific loan silently landed on the general list — the owner's report was
 * "it just sends me to the general manage loans instead of the individual".
 * The link had always carried the id; nothing here consumed it.
 *
 * The id is only ever used to open a loan ALREADY LOADED for the selected group,
 * so a hand-edited URL cannot surface a loan from another group — `loans.list`
 * is the authorization boundary and it is scoped server-side.
 *
 * The parameter is stripped afterwards so a refresh does not re-open the modal.
 */
function applyLoanDeepLink() {
  const params = new URLSearchParams(window.location.search);
  const loanId = params.get("loanId");
  if (!loanId) return;

  const known = Array.isArray(loans) && loans.some((l) => String(l.loanId) === String(loanId));

  params.delete("loanId");
  const rest = params.toString();
  window.history.replaceState({}, "", window.location.pathname + (rest ? "?" + rest : ""));

  if (!known) {
    // Reached only via a stale or hand-edited link. Say so rather than opening
    // an empty detail panel or failing silently.
    showToast("That loan is not in the selected group.", "warning");
    return;
  }

  showLoanDetails(loanId);
}

// ── Load group data ──────────────────────────────────────────────────────────
async function loadGroupData() {
  if (!selectedGroupId) return;
  showSpinner(true);
  try {
    await loadMembers();
    await loadLoans();
    await loadGroupRules();
    await loadPendingRepayments();
    updateStats();
    renderAccountantSummary();
    renderLoans();
    applyLoanDeepLink();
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
    populateBorrowerFilter();
  } catch (error) {
    handleApiError(error, "Failed to load members");
  }
}

function populateBorrowerFilter() {
  const dropdown = document.getElementById("borrowerFilterDropdown");
  if (!dropdown) return;
  dropdown.textContent = "";
  const allOption = document.createElement("option");
  allOption.value = "all";
  allOption.textContent = "All Borrowers";
  dropdown.appendChild(allOption);

  members.forEach((member) => {
    const option = document.createElement("option");
    option.value = member.uid;
    option.textContent = member.fullName || "Unknown";
    dropdown.appendChild(option);
  });

  syncClearFiltersBtn();
}

/**
 * Show the "Clear filter" button only while a borrower filter is actually
 * applied — a permanently visible reset next to an unfiltered list is noise,
 * and its absence is the cue that the list is complete.
 */
function syncClearFiltersBtn() {
  const btn = document.getElementById("clearLoanFiltersBtn");
  if (!btn) return;
  const borrower = document.getElementById("borrowerFilterDropdown")?.value;
  btn.hidden = !borrower || borrower === "all";
}

/**
 * Server-computed loan totals from loans.list (`summary`): issuedPrincipal,
 * activeBalance, totalInterest. Kept so the Accounting Summary can quote the
 * server's own figures instead of re-adding loan rows in the browser.
 */
let loansSummaryData = null;

async function loadLoans() {
  try {
    const data = await apiGet("loans.list", {groupId: selectedGroupId});
    loans = Array.isArray(data && data.loans) ? data.loans : [];
    loansSummaryData = data && data.summary && typeof data.summary === "object"
      ? data.summary
      : null;
  } catch (error) {
    loans = [];
    loansSummaryData = null;
    handleApiError(error, "Failed to load loans");
  }
}

// ── Group rules (loan settings + forced-loans config) ───────────────────────
async function loadGroupRules() {
  if (!selectedGroupId) return;
  try {
    const data = await apiGet("rules.get", {groupId: selectedGroupId});
    groupRules = (data && (data.rules || data.groupRules)) || data || {};
  } catch (error) {
    groupRules = null;
    handleApiError(error, "Failed to load group rules");
  }
  updateForcedLoansSectionUI();
}

// ── Pending loan payments review queue ──────────────────────────────────────
async function loadPendingRepayments() {
  if (!selectedGroupId) return;
  try {
    const data = await apiGet("repayments.pending", {groupId: selectedGroupId});
    pendingPayments = Array.isArray(data && data.payments) ? data.payments : [];
  } catch (error) {
    pendingPayments = [];
    handleApiError(error, "Failed to load pending payments");
  }
  renderPendingPayments();
}

function renderPendingPayments() {
  const listEl = document.getElementById("pendingLoanPaymentsList");
  const badge = document.getElementById("pendingPaymentsCountBadge");
  if (badge) badge.textContent = String(pendingPayments.length);
  // An empty review queue is not worth a card: show it only when payments wait.
  const panel = document.getElementById("pendingLoanPaymentsSection");
  if (panel) panel.hidden = pendingPayments.length === 0;
  if (!listEl) return;
  listEl.textContent = "";

  if (pendingPayments.length === 0) {
    listEl.appendChild(emptyTableRow("No pending payments to review", 7));
    return;
  }

  pendingPayments.forEach((payment) => listEl.appendChild(createPendingPaymentRow(payment)));
}

/**
 * Renders one pending loan-payment as a <tr> for the .table.table-responsive
 * component (same pattern as manage_payments_sql.js's createPaymentRow —
 * pure-CSS desktop table / mobile card collapse). Carries every field
 * createPendingPaymentCard() used to show: borrower, loan #/amount/method/
 * date, and the conditional notes/proof-link folded into one "Details" cell
 * that stays empty (data-label="") when neither applies.
 */
function createPendingPaymentRow(payment) {
  const row = el("tr");

  const borrowerCell = el("td");
  borrowerCell.dataset.label = "Borrower";
  borrowerCell.appendChild(borrowerIdentity(payment.userName || "Unknown"));
  row.appendChild(borrowerCell);

  const loanNumCell = el("td");
  loanNumCell.dataset.label = "Loan #";
  loanNumCell.textContent = String(payment.loanNumber || payment.loanId || "—");
  row.appendChild(loanNumCell);

  const amountCell = el("td", "cell-right");
  amountCell.dataset.label = "Amount";
  amountCell.textContent = formatCurrency(payment.amount);
  row.appendChild(amountCell);

  const methodCell = el("td");
  methodCell.dataset.label = "Method";
  methodCell.textContent = payment.paymentMethod || "N/A";
  row.appendChild(methodCell);

  const dateCell = el("td");
  dateCell.dataset.label = "Date";
  dateCell.textContent = formatDate(payment.paidAt || payment.createdAt);
  row.appendChild(dateCell);

  const detailsCell = el("td");
  if (payment.notes) {
    const notes = el("div");
    notes.style.cssText = "font-size: var(--bn-text-sm); color: var(--bn-gray);";
    notes.textContent = `Notes: ${payment.notes}`;
    detailsCell.appendChild(notes);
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
  detailsCell.dataset.label = detailsCell.childNodes.length ? "Details" : "";
  row.appendChild(detailsCell);

  const actionsCell = el("td");
  actionsCell.dataset.label = "Actions";
  const actions = el("div", "loan-actions");
  const approveBtn = el("button", "btn btn-accent btn-sm");
  approveBtn.textContent = "Approve";
  approveBtn.addEventListener("click", () => approvePendingPayment(payment.paymentId));
  const rejectBtn = el("button", "btn btn-danger btn-sm");
  rejectBtn.textContent = "Reject";
  rejectBtn.addEventListener("click", () => rejectPendingPayment(payment));
  actions.append(approveBtn, rejectBtn);
  actionsCell.appendChild(actions);
  row.appendChild(actionsCell);

  return row;
}

async function approvePendingPayment(paymentId) {
  showSpinner(true);
  try {
    await apiPost("repayments.approve", {paymentId});
    showToast("Payment approved", "success");
    await loadPendingRepayments();
    await loadLoans();
    updateStats();
    renderLoans();
  } catch (error) {
    handleApiError(error, "Failed to approve payment");
  } finally {
    showSpinner(false);
  }
}

function rejectPendingPayment(payment) {
  promptForReason({
    title: "Reject Payment",
    label: "Reason for rejection",
    confirmLabel: "Reject Payment",
    onConfirm: async (reason) => {
      showSpinner(true);
      try {
        await apiPost("repayments.reject", {
          loanId: payment.loanId,
          paymentId: payment.paymentId,
          rejectionReason: reason,
        });
        showToast("Payment rejected", "success");
        await loadPendingRepayments();
        await loadLoans();
        updateStats();
        renderLoans();
      } catch (error) {
        handleApiError(error, "Failed to reject payment");
      } finally {
        showSpinner(false);
      }
    },
  });
}

// ── Stats ───────────────────────────────────────────────────────────────────
function updateStats() {
  const pending = loans.filter((l) => l.status === "pending").length;
  const active = loans.filter(isLoanActive).length;

  // NOT substituted with loans.list's `summary` block: totalDisbursed here is
  // scoped to approved+disbursed+completed (excludes pending/rejected, which
  // still carry a nonzero requested principalAmount — unlike totalOutstanding
  // below), which matches neither `totalPrincipal` (ALL rows) nor
  // `activePrincipal` (approved+disbursed only, excludes completed). And
  // totalOutstanding here is scoped to approved+disbursed only, excluding
  // 'defaulted' loans that can still carry a nonzero remainingBalance — so it
  // does not equal `summary.totalOutstanding` (which is summed over ALL rows
  // and does include any outstanding balance left on a defaulted loan).
  let totalDisbursed = 0;
  let totalOutstanding = 0;

  loans.forEach((loan) => {
    const principal = numberOf(loan.approvedAmount ?? loan.principalAmount);
    const remaining = numberOf(loan.remainingBalance);

    if (loan.status === "approved" || loan.status === "disbursed" || loan.status === "completed") {
      totalDisbursed += principal;
    }
    if (loan.status === "approved" || loan.status === "disbursed") {
      totalOutstanding += remaining;
    }
  });

  setText("pendingCount", pending);
  setText("activeCount", active);
  const disbursedEl = totalDisbursedEl();
  if (disbursedEl) disbursedEl.textContent = formatCurrency(totalDisbursed);
  const outstandingEl = totalOutstandingEl();
  if (outstandingEl) outstandingEl.textContent = formatCurrency(totalOutstanding);
}

// ── Accounting summary (status banner + period totals + follow-up list) ──────
// A loan whose principal has been paid out and which is now past its derived
// maturity (approvedAt + repaymentPeriod months) with a balance still owing —
// the same maturity rule the "Overdue" tab uses.
function isLoanOverdue(l) {
  if (l.status !== "approved" && l.status !== "disbursed") return false;
  if (numberOf(l.remainingBalance) <= 0) return false;
  if (!l.approvedAt) return false;
  const start = new Date(l.approvedAt);
  if (Number.isNaN(start.getTime())) return false;
  const months = parseInt(l.repaymentPeriod, 10) || 0;
  const targetFirst = new Date(start.getFullYear(), start.getMonth() + months, 1);
  const daysInTargetMonth = new Date(targetFirst.getFullYear(), targetFirst.getMonth() + 1, 0).getDate();
  const maturity = new Date(targetFirst);
  maturity.setDate(Math.min(start.getDate(), daysInTargetMonth));
  return maturity.getTime() < Date.now();
}

// Whether a loan's disbursement date falls in the selected reporting period.
// Relative periods (month/quarter/year) are scoped to the current calendar
// year; q1–q4 pick a specific quarter of it.
function inAcctPeriod(dateStr, period) {
  if (period === "all") return true;
  const d = new Date(dateStr);
  if (Number.isNaN(d.getTime())) return false;
  const now = new Date();
  if (d.getFullYear() !== now.getFullYear()) return false;
  const m = d.getMonth();
  switch (period) {
    case "month": return m === now.getMonth();
    case "quarter": return Math.floor(m / 3) === Math.floor(now.getMonth() / 3);
    case "year": return true;
    case "q1": return m <= 2;
    case "q2": return m >= 3 && m <= 5;
    case "q3": return m >= 6 && m <= 8;
    case "q4": return m >= 9;
    default: return true;
  }
}

/**
 * One figure tile in the accounting summary. A tile that drills down is a real
 * <button> (keyboard-operable, announced as interactive), and `info` adds the
 * shared "i" explainer.
 * @param {string} label
 * @param {string} value
 * @param {string} cls emphasis class ("pos" | "neg" | "warn" | "")
 * @param {{onClick: (function()|undefined), info: (string|undefined)}=} opts
 */
function acctTotalTile(label, value, cls, opts = {}) {
  const tile = document.createElement(opts.onClick ? "button" : "div");
  tile.className = opts.onClick ? "bn-stat-link" : "bn-stat";
  if (opts.onClick) {
    tile.type = "button";
    tile.addEventListener("click", opts.onClick);
  }

  const l = document.createElement("div");
  l.className = "bn-stat-label";
  l.setAttribute("data-info-label", "");
  l.textContent = label;
  const v = document.createElement("div");
  v.className = "bn-stat-value" + (cls === "pos" ? " is-success" : cls === "neg" ? " is-danger" : cls === "warn" ? " is-warning" : "");
  v.textContent = value;
  tile.append(l, v);

  if (opts.info) {
    // Same fix as manage_payments' tile builder: a bare string was rendered as
    // the panel's entire body, so these opened as one unlabelled paragraph while
    // every other "i" in the app opened titled and itemised. `rows` resolves at
    // OPEN time so it follows the current filter.
    attachCardInfo(tile, {
      label: `About ${label}`,
      content: (host) =>
        infoContent({
          title: label,
          description: opts.info,
          rows: typeof opts.rows === "function" ? opts.rows() : opts.rows,
          action: opts.action,
        })(host),
    });
  }
  return tile;
}

/**
 * Plain-language name for the period selector's value, so each tile can carry
 * its own scope. Two of these tiles are period-scoped and two are today's live
 * position; nothing said which was which.
 * @param {string} period
 * @return {string}
 */
function acctPeriodLabel(period) {
  const map = {
    all: "All time",
    month: "This month",
    quarter: "This quarter",
    year: "This year",
    q1: "Q1 (Jan–Mar)",
    q2: "Q2 (Apr–Jun)",
    q3: "Q3 (Jul–Sep)",
    q4: "Q4 (Oct–Dec)",
  };
  return map[String(period)] || "Selected period";
}

/* ── Info-panel derivations for the loan period tiles ────────────────────────
   PER-LOAN ROWS ONLY. Each figure is that loan's own server field, listed —
   these helpers never total anything, so they cannot drift from the tile above
   them (which does its own summing, pre-existing on this page).
──────────────────────────────────────────────────────────────────────────── */

/** Each loan disbursed inside the selected period, with its own principal. */
function loansDisbursedRows() {
  const period = document.getElementById("acctPeriodFilter")?.value || "all";
  const DISBURSED = new Set(["approved", "disbursed", "completed"]);
  const rows = loans.filter(
    (l) =>
      DISBURSED.has(String(l.status)) &&
      inAcctPeriod(l.disbursedAt || l.approvedAt || l.createdAt, period),
  );
  if (!rows.length) return undefined;
  return rows.map((l) => [
    `${loanBorrowerName(l.borrowerId)}${l.loanNumber ? ` (${l.loanNumber})` : ""}`,
    formatCurrency(l.approvedAmount ?? l.principalAmount ?? "0.00"),
  ]);
}

/** Each currently-active loan, with what is still owed on it. */
function activeLoanRows() {
  const rows = loans.filter((l) => l.status === "approved" || l.status === "disbursed");
  if (!rows.length) return undefined;
  return rows.map((l) => [
    `${loanBorrowerName(l.borrowerId)}${l.loanNumber ? ` (${l.loanNumber})` : ""}`,
    formatCurrency(l.remainingBalance ?? "0.00"),
  ]);
}

function loanBorrowerName(borrowerId) {
  return members.find((m) => m.uid === borrowerId)?.fullName || "Unknown";
}

/**
 * The shared loan-type vocabulary — identical to the member-facing request
 * form's purpose list and to LOAN_TYPES in api/handlers/loans.php, so members,
 * admins and the server all categorise loans the same way.
 */
const LOAN_TYPES = [
  "Business",
  "Education",
  "Medical",
  "Emergency",
  "Agriculture",
  "Home Improvement",
];

/**
 * The type a loan belongs to.
 *
 * Prefers the loans.loanType column (the authority for anything booked since
 * types shipped). Loans created BEFORE that column existed all carry its
 * 'Other' default, so for those we fall back to reading the leading segment of
 * the stored purpose — which is where the type was written — rather than
 * showing every historical loan as "Other".
 * @param {Object} loan
 * @return {string}
 */
function loanTypeOf(loan) {
  const stored = String(loan.loanType || "").trim();
  if (stored && stored.toLowerCase() !== "other") {
    return LOAN_TYPES.find((t) => t.toLowerCase() === stored.toLowerCase()) || "Other";
  }

  let purpose = String(loan.purpose || "").trim();
  if (!purpose) return "Other";
  // Admin-originated loans are stored by the server as
  // "Forced loan: <reason>" (loans.php force_loan), so the type sits AFTER
  // that prefix. Strip it before matching, or every forced loan would fall
  // into "Other".
  purpose = purpose.replace(/^forced loan:\s*/i, "");
  const head = purpose.split("—")[0].trim();
  return LOAN_TYPES.find((t) => t.toLowerCase() === head.toLowerCase()) || "Other";
}

/**
 * A compact "by loan type" strip showing how the group's lending splits across
 * purposes — the lending equivalent of the payment-category cards. Read-only
 * summary of already-loaded loans; adds no fetch and no money maths beyond
 * summing figures the page already displays.
 */
function renderLoanTypeBreakdown() {
  const host = document.getElementById("acctLoanTypes");
  const label = document.getElementById("acctLoanTypesLabel");
  if (!host) return;
  host.textContent = "";

  // Only loans where money actually moved — a pending request isn't lending yet.
  const issued = loans.filter((l) =>
    ["approved", "disbursed", "completed", "defaulted"].includes(String(l.status))
  );

  const byType = new Map();
  issued.forEach((l) => {
    const t = loanTypeOf(l);
    const prev = byType.get(t) || {count: 0, amount: 0};
    prev.count += 1;
    prev.amount += numberOf(l.approvedAmount ?? l.principalAmount);
    byType.set(t, prev);
  });

  const rows = Array.from(byType.entries())
    .map(([type, v]) => ({type, ...v}))
    .sort((a, b) => b.amount - a.amount);

  if (label) label.style.display = rows.length ? "" : "none";
  if (!rows.length) return;

  const total = rows.reduce((s, r) => s + r.amount, 0);

  rows.forEach((r) => {
    const item = document.createElement("div");
    item.className = "loan-type-row";

    const name = document.createElement("span");
    name.className = "loan-type-name";
    name.textContent = r.type;

    const bar = document.createElement("span");
    bar.className = "loan-type-bar";
    const fill = document.createElement("span");
    fill.className = "loan-type-fill";
    fill.style.width = total > 0 ? `${Math.max((r.amount / total) * 100, 2)}%` : "0%";
    bar.appendChild(fill);

    const amt = document.createElement("span");
    amt.className = "loan-type-amt";
    amt.textContent = `${formatCurrency(r.amount)} · ${r.count}`;

    item.append(name, bar, amt);
    host.appendChild(item);
  });
}

/**
 * One card per loan state — the categories a treasurer manages loans by.
 * Each shows the money in that state and how many loans, and jumps to the
 * matching tab. Amounts reuse the same figures the tabs/stats already show;
 * no new money maths.
 */
function renderLoanCategoryBreakdown() {
  const host = document.getElementById("acctCategories");
  const label = document.getElementById("acctCategoriesLabel");
  if (!host) return;
  host.textContent = "";

  const principalOf = (l) => numberOf(l.approvedAmount ?? l.principalAmount);
  const overdue = loans.filter(isLoanOverdue);
  const overdueIds = new Set(overdue.map((l) => l.loanId ?? l.loanNumber));

  const groups = [
    {
      key: "pending", label: "Pending Requests", cls: "pending", tab: "pending",
      rows: loans.filter((l) => l.status === "pending"),
      amount: (rs) => rs.reduce((s, l) => s + principalOf(l), 0),
      note: "requested",
    },
    {
      key: "active", label: "Active — Still Owing", cls: "active", tab: "active",
      rows: loans.filter(isLoanActive),
      amount: (rs) => rs.reduce((s, l) => s + numberOf(l.remainingBalance), 0),
      note: "outstanding",
    },
    {
      key: "overdue", label: "Overdue", cls: "overdue", tab: "overdue",
      rows: overdue,
      amount: (rs) => rs.reduce((s, l) => s + numberOf(l.remainingBalance), 0),
      note: "past due",
    },
    {
      key: "repaid", label: "Fully Repaid", cls: "repaid", tab: "repaid",
      rows: loans.filter(isLoanSettled),
      amount: (rs) => rs.reduce((s, l) => s + principalOf(l), 0),
      note: "repaid",
    },
  ].filter((g) => g.rows.length > 0);

  if (label) label.style.display = groups.length ? "" : "none";
  if (!groups.length) return;

  groups.forEach((g) => {
    const card = document.createElement("button");
    card.type = "button";
    card.className = "acct-category";
    card.setAttribute("aria-label", `${g.label}: ${g.rows.length}. Open ${g.label}.`);

    const head = document.createElement("div");
    head.className = "acct-category-head";
    const dot = document.createElement("span");
    dot.className = `acct-category-dot ${g.cls}`;
    const name = document.createElement("span");
    name.className = "acct-category-name";
    name.textContent = g.label;
    head.append(dot, name);

    const amount = document.createElement("div");
    amount.className = "acct-category-amount";
    amount.textContent = formatCurrency(g.amount(g.rows));

    const meta = document.createElement("div");
    meta.className = "acct-category-meta";
    const count = document.createElement("span");
    count.textContent = `${g.rows.length} loan${g.rows.length === 1 ? "" : "s"} · ${g.note}`;
    meta.appendChild(count);

    // Flag active loans that are also overdue, so "Active" never looks healthy
    // while some of it is actually past due.
    if (g.key === "active") {
      const alsoOverdue = g.rows.filter(
        (l) => overdueIds.has(l.loanId ?? l.loanNumber)
      ).length;
      const flag = document.createElement("span");
      if (alsoOverdue > 0) {
        flag.className = "acct-category-flag";
        flag.textContent = `${alsoOverdue} overdue`;
      } else {
        flag.className = "acct-category-ok";
        flag.textContent = "On track";
      }
      meta.appendChild(flag);
    }

    card.append(head, amount, meta);
    card.addEventListener("click", () => {
      currentTab = g.tab;
      document.querySelectorAll(".action-tab").forEach((t) => {
        t.classList.toggle("active", t.dataset.tab === g.tab);
      });
      renderLoans();
      document.getElementById("loansContainer")
        ?.scrollIntoView({behavior: "smooth", block: "start"});
    });
    host.appendChild(card);
    const infoText = {
      pending: "Loan requests still waiting for an admin decision. The amount is the total requested; the count is loans with status pending.",
      active: "Loans that are still being repaid. The amount is the balance still owed on them.",
      overdue: "Active loans that are past their due date. The amount is the balance still owed on them.",
      repaid: "Loans that have been repaid in full. The amount is the principal that was lent.",
    }[g.key];
    name.setAttribute("data-info-label", "");
    attachCardInfo(card, {
      label: `About ${g.label}`,
      content: infoContent({
        title: g.label,
        description: `${infoText} Counted today across all of this group's loans, whatever the period above.`,
        rows: [
          ["Loans", String(g.rows.length)],
          ["Amount", formatCurrency(g.amount(g.rows))],
        ],
      }),
    });
  });
}

function renderAccountantSummary() {
  const section = document.getElementById("accountantSummary");
  if (!section) return;
  if (!loans.length && !members.length) {
    section.style.display = "none";
    return;
  }
  section.style.display = "";

  const period = document.getElementById("acctPeriodFilter")?.value || "all";

  // Period totals — principal disbursed within the selected period.
  const DISBURSED_STATUSES = new Set(["approved", "disbursed", "completed"]);
  let disbursed = 0;
  let disbursedCount = 0;
  loans.forEach((l) => {
    if (!DISBURSED_STATUSES.has(String(l.status))) return;
    if (!inAcctPeriod(l.disbursedAt || l.approvedAt || l.createdAt, period)) return;
    disbursed += numberOf(l.approvedAmount ?? l.principalAmount);
    disbursedCount += 1;
  });

  // Current standing (not period-scoped): active loans + outstanding balance.
  let outstanding = 0;
  let activeCount = 0;
  loans.forEach((l) => {
    if (l.status === "approved" || l.status === "disbursed") {
      activeCount += 1;
      outstanding += numberOf(l.remainingBalance);
    }
  });

  // Overdue loans → who to follow up on, by borrower, ranked most-owing first.
  const byBorrower = new Map();
  loans.filter(isLoanOverdue).forEach((l) => {
    const amt = numberOf(l.remainingBalance);
    byBorrower.set(l.borrowerId, (byBorrower.get(l.borrowerId) || 0) + amt);
  });
  const followups = Array.from(byBorrower.entries())
    .map(([id, amt]) => ({ id, amt, name: loanBorrowerName(id) }))
    .sort((a, b) => b.amt - a.amt);
  const overdueTotal = followups.reduce((s, f) => s + f.amt, 0);

  // Status banner.
  const banner = document.getElementById("acctStatusBanner");
  if (banner) {
    banner.textContent = "";
    const b = document.createElement("div");
    if (followups.length === 0) {
      b.className = "acct-banner caught-up";
      b.textContent = "All caught up: no overdue loans";
    } else {
      b.className = "acct-banner follow-up";
      b.textContent =
        `${followups.length} borrower${followups.length === 1 ? "" : "s"} to follow up · ` +
        `${formatCurrency(overdueTotal)} overdue`;
    }
    banner.appendChild(b);
  }

  // Period totals tiles.
  const totals = document.getElementById("acctTotals");
  if (totals) {
    totals.textContent = "";
    const periodName = acctPeriodLabel(period);
    const jump = (tab) => () => {
      currentTab = tab;
      setParam("tab", tab);
      renderLoans();
      document.getElementById("loansContainer")
        ?.scrollIntoView({behavior: "smooth", block: "start"});
    };

    totals.append(
      // Each tile names its own scope: the first two follow the period selector,
      // the rest are today's live position, and nothing previously said so.
      acctTotalTile(`Disbursed · ${periodName}`, formatCurrency(disbursed), "pos", {
        onClick: jump("active"),
        info: `Loan principal paid out ${periodName.toLowerCase()} (approved, disbursed or completed `
          + "loans). Pending requests are not counted — no money has moved yet.",
        // Per-loan rows: each borrower's OWN approved amount, listed. The tile
        // total is not re-derived from these.
        rows: () => loansDisbursedRows(),
      }),
      acctTotalTile(`Loans disbursed · ${periodName}`, String(disbursedCount), "", {
        onClick: jump("active"),
        info: `How many loans had money paid out ${periodName.toLowerCase()}.`,
        rows: () => loansDisbursedRows(),
      }),
      /* Interest earned was missing entirely — a loan accounting summary that
         omits what the lending actually EARNED is not a summary. It is the
         server's own total, and it is the group's real income from lending
         (principal coming back is just the group's own money returning). */
      /* CHARGED, not received: loans.list sums each loan's scheduled
         totalInterest, repaid or not. The dashboard's "Interest received" is
         the interest part of approved repayments only; the gap between the
         two is interest still to be repaid. */
      acctTotalTile("Interest charged on loans · all time", formatCurrency(loansSummaryData?.totalInterest ?? "0.00"), "pos", {
        onClick: jump("active"),
        info: "Interest set on every loan this group has issued, all time, whether or not it has been "
          + "repaid yet. Interest members have actually paid is shown on the dashboard as Interest received. "
          + "Principal repaid is not earnings; it is the group's own money coming back.",
        rows: () => {
          const s = loansSummaryData;
          if (!s) return undefined;
          return [
            ["Principal lent out (all time)", formatCurrency(s.issuedPrincipal ?? s.totalPrincipal ?? "0.00")],
            ["Still owed on active loans", formatCurrency(s.activeBalance ?? "0.00")],
            ["Interest charged on loans", formatCurrency(s.totalInterest ?? "0.00")],
          ];
        },
      }),
    );
  }

  renderLoanCategoryBreakdown();
  renderLoanTypeBreakdown();

  // Follow-up list.
  const fu = document.getElementById("acctFollowups");
  if (fu) {
    fu.textContent = "";
    if (followups.length > 0) {
      const head = document.createElement("div");
      head.className = "acct-followups-head";
      const h = document.createElement("span");
      h.textContent = "Who to follow up on (overdue)";
      const remindAll = document.createElement("button");
      remindAll.type = "button";
      remindAll.className = "btn btn-accent btn-sm";
      remindAll.textContent = "Send reminders";
      remindAll.addEventListener("click", () => openCommunicationsModal());
      head.append(h, remindAll);
      fu.appendChild(head);

      const list = document.createElement("div");
      list.className = "acct-followups-list";
      followups.slice(0, 8).forEach((f) => {
        const row = document.createElement("div");
        row.className = "acct-followup-row";
        const name = document.createElement("span");
        name.className = "acct-followup-name";
        name.textContent = f.name;
        const amt = document.createElement("span");
        amt.className = "acct-followup-amt";
        amt.textContent = formatCurrency(f.amt);
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "btn btn-ghost btn-sm";
        btn.textContent = "Remind";
        btn.addEventListener("click", () => openCommunicationsModal(f.id));
        row.append(name, amt, btn);
        list.appendChild(row);
      });
      fu.appendChild(list);

      if (followups.length > 8) {
        const more = document.createElement("div");
        more.className = "acct-followup-more";
        more.textContent = `+${followups.length - 8} more overdue`;
        fu.appendChild(more);
      }
    }
  }
}

// ── Render loans ─────────────────────────────────────────────────────────────
const LOAN_TABS = ["all", "pending", "active", "repaid", "cancelled", "overdue"];
let loanTabParamApplied = false;

/** Tab pills: counts per tab (all loans of the group, before the borrower filter) and the selected look. */
function syncLoanTabs() {
  const counts = {
    all: loans.length,
    pending: loans.filter((l) => l.status === "pending").length,
    active: loans.filter(isLoanActive).length,
    repaid: loans.filter(isLoanSettled).length,
    cancelled: loans.filter((l) => l.status === "rejected").length,
    overdue: loans.filter(isLoanOverdue).length,
  };
  const tabs = Array.from(document.querySelectorAll(".action-tab"));
  tabs.forEach((t) => {
    setTabCount(t, counts[t.dataset.tab] ?? 0);
    t.classList.toggle("active", t.dataset.tab === currentTab);
  });
  markTabSelected(tabs, tabs.find((t) => t.dataset.tab === currentTab) || null);
}

function renderLoans() {
  const container = loansContainer();
  if (!container) return;
  if (!loanTabParamApplied) {
    loanTabParamApplied = true;
    const wanted = getParam("tab");
    if (LOAN_TABS.includes(wanted)) currentTab = wanted;
  }
  syncLoanTabs();

  let filtered = [];
  switch (currentTab) {
    case "pending":
      filtered = loans.filter((l) => l.status === "pending");
      break;
    case "active":
      filtered = loans.filter(isLoanActive);
      break;
    case "repaid":
      filtered = loans.filter(isLoanSettled);
      break;
    case "cancelled":
      filtered = loans.filter((l) => l.status === "rejected");
      break;
    case "overdue":
      // No dueDate/schedule field at the list level, so maturity is derived
      // client-side from approvedAt + repaymentPeriod (months). Balance
      // comparison reuses numberOf() — no money arithmetic is performed here.
      filtered = loans.filter((l) => {
        if (l.status !== "approved" && l.status !== "disbursed") return false;
        if (numberOf(l.remainingBalance) <= 0) return false;
        if (!l.approvedAt) return false;
        const start = new Date(l.approvedAt);
        if (isNaN(start.getTime())) return false;
        const months = parseInt(l.repaymentPeriod, 10) || 0;
        const targetMonth = start.getMonth() + months;
        const targetFirst = new Date(start.getFullYear(), targetMonth, 1);
        const daysInTargetMonth = new Date(targetFirst.getFullYear(), targetFirst.getMonth() + 1, 0).getDate();
        const maturity = new Date(targetFirst);
        maturity.setDate(Math.min(start.getDate(), daysInTargetMonth));
        return maturity.getTime() < Date.now();
      });
      break;
    default:
      filtered = loans;
  }

  const borrowerFilter = document.getElementById("borrowerFilterDropdown")?.value;
  if (borrowerFilter && borrowerFilter !== "all") {
    filtered = filtered.filter((l) => l.borrowerId === borrowerFilter);
  }

  container.textContent = "";

  if (filtered.length === 0) {
    // "all" is a tab value, not an adjective — "No all loans found" is not a
    // sentence.
    const message = currentTab === "all" || !currentTab
      ? "No loans found"
      : `No ${currentTab} loans found`;
    container.appendChild(emptyTableRow(message, 10));
    return;
  }

  filtered.forEach((loan) => container.appendChild(createLoanRow(loan)));
}

/**
 * Renders one loan as a <tr> for the .table.table-responsive component (same
 * pattern as manage_payments_sql.js's createPaymentRow — pure-CSS desktop
 * table / mobile card collapse). Carries every field createLoanCard() used
 * to show: borrower+applied date, status badge, the four money figures, the
 * approved/disbursed-only progress bar, action buttons that vary by status,
 * and the conditional purpose/rejection-reason boxes folded into one
 * optional "Details" cell that stays empty (data-label="") when neither
 * applies.
 */
function createLoanRow(loan) {
  const borrower = members.find((m) => m.uid === loan.borrowerId) || {};
  const borrowerName = borrower.fullName || loan.borrowerName || "Unknown";

  const principal = numberOf(loan.approvedAmount ?? loan.principalAmount);
  const interest = numberOf(loan.totalInterest);
  const repaid = numberOf(loan.amountRepaid);
  const totalDue = numberOf(loan.totalRepayment);
  const remaining = numberOf(loan.remainingBalance);
  /* "100% repaid" MUST mean nothing is owed.
     This read `(repaid / totalDue) * 100` and printed it with toFixed(0), so a
     loan repaid to within a tambala — 58,166.64 of 58,166.66 = 99.99997% —
     rounded up and displayed "100% repaid" while 0.02 was still outstanding.
     A settled-looking loan that is not settled is how a balance goes unchased.
     The bar is now capped just below full whenever any balance remains, so the
     only way to see 100% is for the remaining balance to actually be zero. */
  const rawPercent = totalDue > 0 ? Math.min((repaid / totalDue) * 100, 100) : 0;
  const fullySettled = remaining <= 0;
  const progressPercent = fullySettled ? rawPercent : Math.min(rawPercent, 99);

  const createdDate = formatDate(loan.requestedAt);

  // A cleared balance beats the stored status: never badge a loan as owing when
  // there is nothing left to collect.
  const statusClass = isLoanSettled(loan) ? "success"
    : (loan.status === "approved" || loan.status === "disbursed") ? "info"
      : loan.status === "rejected" ? "danger"
        : "warning";

  const row = el("tr");

  const borrowerCell = el("td");
  borrowerCell.dataset.label = "Borrower";
  borrowerCell.appendChild(borrowerIdentity(borrowerName));
  row.appendChild(borrowerCell);

  const appliedCell = el("td");
  appliedCell.dataset.label = "Applied";
  appliedCell.textContent = createdDate;
  row.appendChild(appliedCell);

  const statusCell = el("td");
  statusCell.dataset.label = "Status";
  const statusBadge = el("span", `badge badge-${statusClass}`);
  // Was printing the raw DB enum ("approved"/"completed"). Same wording as the
  // member view, and settled wins over the stored status.
  const STATUS_WORDS = {
    pending: "Pending", approved: "Active", disbursed: "Active",
    completed: "Fully Repaid", repaid: "Fully Repaid",
    rejected: "Rejected", defaulted: "Defaulted",
  };
  statusBadge.textContent = isLoanSettled(loan)
    ? "Fully Repaid"
    : (STATUS_WORDS[loan.status] || loan.status);
  statusCell.appendChild(statusBadge);
  row.appendChild(statusCell);

  const principalCell = el("td", "cell-right");
  principalCell.dataset.label = "Principal";
  principalCell.textContent = formatCurrency(principal);
  row.appendChild(principalCell);

  const interestCell = el("td", "cell-right");
  interestCell.dataset.label = "Interest";
  interestCell.textContent = formatCurrency(interest);
  row.appendChild(interestCell);

  const repaidCell = el("td", "cell-right loan-cell-repaid");
  repaidCell.dataset.label = "Repaid";
  repaidCell.textContent = formatCurrency(repaid);
  row.appendChild(repaidCell);

  const remainingCell = el("td", "cell-right loan-cell-remaining");
  remainingCell.dataset.label = "Remaining";
  remainingCell.textContent = formatCurrency(remaining);
  row.appendChild(remainingCell);

  const progressCell = el("td");
  if (loan.status === "approved" || loan.status === "disbursed") {
    const progress = el("div", "loan-progress");
    const bar = el("div", "loan-progress-bar");
    const fill = el("div", "loan-progress-fill");
    fill.style.width = `${progressPercent}%`;
    bar.appendChild(fill);
    const textRow = el("div", "loan-progress-text");
    const percentSpan = el("span");
    percentSpan.textContent = `${progressPercent.toFixed(0)}% repaid`;
    textRow.appendChild(percentSpan);
    progress.append(bar, textRow);
    progressCell.appendChild(progress);
    progressCell.dataset.label = "Progress";
  } else {
    progressCell.dataset.label = "";
  }
  row.appendChild(progressCell);

  const detailsCell = el("td");
  if (loan.status === "pending" && loan.purpose) {
    const bookingInfo = el("div", "loan-details-box");
    const label = el("div", "loan-details-box-label");
    label.textContent = "Loan Request Details";
    const purposeLine = el("div", "loan-details-box-line");
    purposeLine.textContent = `Purpose: ${loan.purpose}`;
    const periodLine = el("div", "loan-details-box-line");
    periodLine.textContent = `Repayment Period: ${loan.repaymentPeriod} month(s)`;
    bookingInfo.append(label, purposeLine, periodLine);
    detailsCell.appendChild(bookingInfo);
  }
  if (loan.status === "rejected" && loan.rejectionReason) {
    const rejectInfo = el("div", "loan-rejected-box");
    const label = el("div", "loan-rejected-box-label");
    label.textContent = "Loan Rejected";
    const reasonLine = el("div", "loan-rejected-box-reason");
    reasonLine.textContent = `Reason: ${loan.rejectionReason}`;
    rejectInfo.append(label, reasonLine);
    detailsCell.appendChild(rejectInfo);
  }
  detailsCell.dataset.label = detailsCell.childNodes.length ? "Details" : "";
  row.appendChild(detailsCell);

  const actionsCell = el("td");
  actionsCell.dataset.label = "Actions";
  const actions = el("div", "loan-actions");
  if (loan.status === "pending") {
    const approveBtn = el("button", "btn btn-accent btn-sm");
    approveBtn.textContent = "Approve";
    approveBtn.addEventListener("click", () => reviewThenApproveLoan(loan));
    const rejectBtn = el("button", "btn btn-danger btn-sm");
    rejectBtn.textContent = "Reject";
    rejectBtn.addEventListener("click", () => rejectLoan(loan.loanId));
    const standingBtn = el("button", "btn btn-ghost btn-sm");
    standingBtn.textContent = "Borrower standing";
    actions.append(approveBtn, rejectBtn, standingBtn);
  } else if (isLoanActive(loan)) {
    const paymentBtn = el("button", "btn btn-accent btn-sm");
    paymentBtn.textContent = "Record Payment";
    paymentBtn.addEventListener("click", () => openRecordPaymentModal(loan.loanId));
    const reminderBtn = el("button", "btn btn-secondary btn-sm");
    reminderBtn.textContent = "Send Reminder";
    reminderBtn.addEventListener("click", () => openCommunicationsModal(loan.borrowerId));
    const detailsBtn = el("button", "btn btn-ghost btn-sm");
    detailsBtn.textContent = "View Details";
    detailsBtn.addEventListener("click", () => showLoanDetails(loan.loanId));
    actions.append(paymentBtn, reminderBtn, detailsBtn);
  } else {
    const detailsBtn = el("button", "btn btn-ghost btn-sm");
    detailsBtn.textContent = "View Details";
    detailsBtn.addEventListener("click", () => showLoanDetails(loan.loanId));
    actions.appendChild(detailsBtn);
  }
  actionsCell.appendChild(actions);
  row.appendChild(actionsCell);

  if (loan.status !== "pending") {
    makeRowClickable(row, `Open loan details for ${borrowerName}`, () => showLoanDetails(loan.loanId));
    return row;
  }

  // Pending-only "Borrower standing" panel: a full-width detail row under
  // the loan row, toggled by the standingBtn wired above. Fetched lazily on
  // first click and cached (via panelBody.dataset.loaded) so re-toggling
  // never re-fetches.
  const standingRow = el("tr", "loan-standing-row");
  standingRow.hidden = true;
  const standingCell = el("td");
  standingCell.dataset.label = "";
  standingCell.colSpan = 10;
  const panelBody = el("div", "loan-standing-panel");
  standingCell.appendChild(panelBody);
  standingRow.appendChild(standingCell);

  const standingBtn = actions.querySelector("button.btn-ghost");
  if (standingBtn) {
    standingBtn.addEventListener("click", () => toggleBorrowerStanding(loan, standingRow, panelBody));
  }

  const fragment = document.createDocumentFragment();
  fragment.append(row, standingRow);
  return fragment;
}

/**
 * Shows/hides the borrower-standing panel for a pending loan row. Fetches
 * `loans.eligibility?groupId&uid=borrowerId` (admin override) once and caches
 * the rendered panel; subsequent clicks just toggle visibility. Never throws
 * out of the click handler — network/API errors render an inline message.
 */
async function toggleBorrowerStanding(loan, standingRow, panelBody) {
  if (panelBody.dataset.loaded === "true") {
    standingRow.hidden = !standingRow.hidden;
    return;
  }

  standingRow.hidden = false;
  panelBody.textContent = "";
  const loadingMsg = el("div", "loan-standing-loading");
  loadingMsg.textContent = "Loading…";
  panelBody.appendChild(loadingMsg);

  try {
    const standing = await apiGet("loans.eligibility", {
      groupId: selectedGroupId,
      uid: loan.borrowerId,
    });
    renderBorrowerStanding(panelBody, standing);
    panelBody.dataset.loaded = "true";
  } catch (error) {
    if (error instanceof ApiError && error.status === 401) {
      redirectToLogin();
      return;
    }
    showToast("Couldn't load borrower standing", "error");
    panelBody.textContent = "";
    const failMsg = el("div", "loan-standing-error");
    failMsg.textContent = "Couldn't load standing";
    panelBody.appendChild(failMsg);
  }
}

/**
 * Renders the fetched loans.eligibility payload into panelBody using
 * createElement/textContent only (never innerHTML — the payload includes
 * server-composed reason strings).
 */
function renderBorrowerStanding(panelBody, standing) {
  panelBody.textContent = "";

  const activeLoans = Array.isArray(standing.activeLoans) ? standing.activeLoans : [];
  const activeCountLine = el("div", "loan-standing-line");
  activeCountLine.textContent = `Active loans: ${standing.activeLoanCount ?? activeLoans.length}`;
  panelBody.appendChild(activeCountLine);

  if (activeLoans.length > 0) {
    const list = el("ul", "loan-standing-list");
    activeLoans.forEach((activeLoan) => {
      const item = el("li");
      item.textContent = `${activeLoan.loanNumber} — ${formatCurrency(activeLoan.remainingBalance)} (${activeLoan.status})`;
      list.appendChild(item);
    });
    panelBody.appendChild(list);
  }

  const arrearsLine = el("div", "loan-standing-line");
  arrearsLine.textContent = `Outstanding arrears: ${formatCurrency(standing.arrears)}`;
  panelBody.appendChild(arrearsLine);

  const penaltiesLine = el("div", "loan-standing-line");
  penaltiesLine.textContent = `Penalties: ${formatCurrency(standing.penalties)}`;
  panelBody.appendChild(penaltiesLine);

  if (standing.eligible) {
    const eligibleNote = el("div", "loan-standing-eligible");
    eligibleNote.textContent = "Eligible";
    panelBody.appendChild(eligibleNote);
  } else {
    const warningBox = el("div", "loan-standing-warning");
    const warningTitle = el("div", "loan-standing-warning-title");
    warningTitle.textContent = "Not self-eligible";
    warningBox.appendChild(warningTitle);
    const reasons = Array.isArray(standing.reasons) ? standing.reasons : [];
    const reasonList = el("ul", "loan-standing-reason-list");
    reasons.forEach((reason) => {
      const item = el("li");
      item.textContent = reason;
      reasonList.appendChild(item);
    });
    warningBox.appendChild(reasonList);
    panelBody.appendChild(warningBox);
  }
}

/**
 * Shared empty-state <tr> for both tables on this page — colspan varies per
 * table (10 for the loan table, 7 for the pending-payment-review table).
 */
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

// ── Approve / reject ─────────────────────────────────────────────────────────

/**
 * J6 — never approve a loan blind.
 *
 * Approving used to fire `loans.approve` straight off the button click, so an
 * admin committed the group's cash without seeing what the borrower already
 * owes. This fetches that borrower's position first and puts it in front of the
 * admin, who then confirms or cancels.
 *
 * The snapshot is ADVISORY. It never blocks: the server's own
 * loan_eligibility_check() is the gate, and it runs again inside loans.approve
 * regardless of what this modal shows.
 *
 * @param {Object} loan the loan row (needs loanId + borrowerId)
 */
async function reviewThenApproveLoan(loan) {
  if (!loan || !loan.loanId) return;

  showSpinner(true);
  let snapshot = null;
  try {
    snapshot = await apiGet("loans.eligibility", {
      groupId: selectedGroupId,
      uid: loan.borrowerId,
    });
  } catch (error) {
    // A snapshot we could not load must not silently become "looks fine" — the
    // modal says so explicitly and the admin decides with that caveat visible.
    snapshot = null;
  } finally {
    showSpinner(false);
  }

  openApprovalReviewModal(loan, snapshot);
}

/**
 * The approval review modal: borrower position, warnings, then confirm/cancel.
 * Built with createElement throughout — every value here is server data.
 * @param {Object} loan
 * @param {?Object} snapshot loans.eligibility response, or null if it failed
 */
function openApprovalReviewModal(loan, snapshot) {
  const overlay = el("div", "modal-overlay active");
  overlay.id = "loanApprovalReviewModal";

  const content = el("div", "modal-content");
  content.style.maxWidth = "520px";

  const header = el("div", "modal-header");
  const title = el("h2", "modal-title");
  title.textContent = "Review before approving";
  const closeBtn = el("button", "modal-close");
  closeBtn.textContent = "×";
  closeBtn.setAttribute("aria-label", "Close");
  closeBtn.addEventListener("click", () => overlay.remove());
  header.append(title, closeBtn);

  const body = el("div", "modal-body");

  // --- What is being approved. ---
  body.appendChild(reviewHeading("This loan"));
  body.appendChild(
    reviewLine("Borrower", loan.borrowerName || "Unknown borrower"),
  );
  body.appendChild(
    reviewLine(
      "Amount requested",
      formatCurrency(loan.approvedAmount || loan.principalAmount || "0.00"),
    ),
  );
  if (loan.repaymentPeriod) {
    body.appendChild(
      reviewLine("Repayment period", `${loan.repaymentPeriod} month(s)`),
    );
  }
  if (loan.purpose) body.appendChild(reviewLine("Purpose", loan.purpose));

  if (!snapshot) {
    const note = el("p");
    note.style.cssText =
      "margin: var(--bn-space-4) 0 0; color: var(--bn-danger); font-weight: 600;";
    note.textContent =
      "This borrower's financial position could not be loaded. Approve only if you are sure.";
    body.appendChild(note);
  } else {
    // --- The borrower's existing position. ---
    body.appendChild(reviewHeading("This borrower's position"));
    body.appendChild(
      reviewLine("Already owes", formatCurrency(snapshot.totalRemaining || "0.00")),
    );
    body.appendChild(
      reviewLine("Across active loans", String(snapshot.activeLoanCount ?? 0)),
    );
    body.appendChild(
      reviewLine("Has contributed", formatCurrency(snapshot.contributed || "0.00")),
    );
    body.appendChild(
      reviewLine("Overdue contributions", formatCurrency(snapshot.arrears || "0.00")),
    );
    body.appendChild(
      reviewLine("Outstanding penalties", formatCurrency(snapshot.penalties || "0.00")),
    );

    const exposure = snapshot.exposure || {};
    body.appendChild(
      reviewLine(
        "Debt vs contributions",
        exposure.debtToContributionPercent === null
          || exposure.debtToContributionPercent === undefined
          ? "Not applicable — no contributions yet"
          : `${exposure.debtToContributionPercent}%`,
      ),
    );

    // --- Advisory warnings. ---
    if (exposure.flagged && Array.isArray(exposure.warnings) && exposure.warnings.length) {
      body.appendChild(
        reviewWarningBox(
          "Review before approving",
          exposure.warnings,
          "warning",
        ),
      );
    }

    // --- The group's own rules said no. Louder than the advisory box. ---
    if (snapshot.eligible === false && Array.isArray(snapshot.reasons) && snapshot.reasons.length) {
      body.appendChild(
        reviewWarningBox(
          "This member does not currently qualify under the group's rules",
          snapshot.reasons,
          "danger",
        ),
      );
    }
  }

  const footer = el("div", "modal-footer");
  const cancelBtn = el("button", "btn btn-ghost");
  cancelBtn.textContent = "Cancel";
  cancelBtn.addEventListener("click", () => overlay.remove());
  const confirmBtn = el("button", "btn btn-primary");
  confirmBtn.textContent = "Approve loan";
  confirmBtn.addEventListener("click", () => {
    overlay.remove();
    approveLoan(loan.loanId);
  });
  footer.append(cancelBtn, confirmBtn);

  content.append(header, body, footer);
  overlay.appendChild(content);
  document.body.appendChild(overlay);

  overlay.addEventListener("click", (e) => {
    if (e.target === overlay) overlay.remove();
  });
  document.addEventListener("keydown", function onEsc(e) {
    if (e.key === "Escape") {
      overlay.remove();
      document.removeEventListener("keydown", onEsc);
    }
  });
  cancelBtn.focus();
}

/** A small section heading inside the review modal. */
function reviewHeading(text) {
  const h = el("h3");
  h.style.cssText =
    "margin: var(--bn-space-4) 0 var(--bn-space-2); font-size: var(--bn-text-sm); font-weight: 700;"
    + " color: var(--bn-gray-700);";
  h.textContent = text;
  return h;
}

/** One label/value row inside the review modal. */
function reviewLine(label, value) {
  const row = el("div");
  row.style.cssText =
    "display: flex; justify-content: space-between; gap: var(--bn-space-4);"
    + " padding: var(--bn-space-2) 0; border-bottom: 1px solid var(--bn-gray-100);";
  const l = el("span");
  l.style.color = "var(--bn-gray)";
  l.textContent = label;
  const v = el("span");
  v.style.fontWeight = "600";
  v.textContent = value;
  row.append(l, v);
  return row;
}

/**
 * A callout listing reasons. `tone` picks an existing design-system colour —
 * amber for advisory risk, red for a rule the group has actually set.
 */
function reviewWarningBox(title, reasons, tone) {
  const colour = tone === "danger" ? "var(--bn-danger)" : "var(--bn-warning)";
  const box = el("div");
  box.style.cssText =
    `margin-top: var(--bn-space-4); padding: var(--bn-space-3);`
    + ` border-left: 4px solid ${colour}; background: var(--bn-gray-50);`
    + ` border-radius: var(--bn-radius-sm);`;

  const heading = el("p");
  heading.style.cssText = `margin: 0 0 var(--bn-space-2); font-weight: 700; color: ${colour};`;
  heading.textContent = title;
  box.appendChild(heading);

  const list = el("ul");
  list.style.cssText = "margin: 0; padding-left: var(--bn-space-5);";
  for (const reason of reasons) {
    const li = el("li");
    li.textContent = reason;
    list.appendChild(li);
  }
  box.appendChild(list);
  return box;
}

async function approveLoan(loanId) {
  showSpinner(true);
  try {
    await apiPost("loans.approve", {loanId});
    showToast("Loan approved successfully", "success");
    await loadGroupData();
  } catch (error) {
    handleApiError(error, "Failed to approve loan");
  } finally {
    showSpinner(false);
  }
}

function rejectLoan(loanId) {
  promptForReason({
    title: "Reject Loan",
    label: "Reason for rejection",
    confirmLabel: "Reject Loan",
    onConfirm: async (reason) => {
      showSpinner(true);
      try {
        await apiPost("loans.reject", {loanId, rejectionReason: reason});
        showToast("Loan rejected", "success");
        await loadGroupData();
      } catch (error) {
        handleApiError(error, "Failed to reject loan");
      } finally {
        showSpinner(false);
      }
    },
  });
}

// ── New loan (admin-originated -> loans.force) ──────────────────────────────
/**
 * @param {{memberId:string, amount:number}|null} prefill Optional — used by
 * the forced-loans "Originate" action to pre-select a member/amount.
 */
function openNewLoanModal(prefill = null) {
  if (!selectedGroupId) {
    showToast("Please select a group first", "error");
    return;
  }

  const memberSelect = document.getElementById("loanMember");
  if (memberSelect) {
    memberSelect.textContent = "";
    const placeholder = document.createElement("option");
    placeholder.value = "";
    placeholder.textContent = "Choose a member...";
    memberSelect.appendChild(placeholder);
    members.forEach((m) => {
      const option = document.createElement("option");
      option.value = m.uid;
      option.textContent = m.fullName || "Unknown";
      memberSelect.appendChild(option);
    });
  }

  document.getElementById("newLoanForm")?.reset();
  const disbursementDate = document.getElementById("loanDisbursementDate");
  if (disbursementDate) disbursementDate.value = new Date().toISOString().split("T")[0];

  if (prefill) {
    if (memberSelect) memberSelect.value = prefill.memberId;
    const amountInput = document.getElementById("loanAmount");
    if (amountInput) amountInput.value = prefill.amount;
  }

  updateLoanPreviewNote();

  showModal("newLoanModal");
}

/**
 * The original computed a live interest preview client-side. The server owns
 * that arithmetic now; this just tells the admin the total is finalized on
 * approval rather than guessing at a number here.
 */
function updateLoanPreviewNote() {
  const interestEl = document.getElementById("calculatedInterest");
  const totalEl = document.getElementById("calculatedTotal");
  if (interestEl) interestEl.textContent = "Finalized on approval";
  if (totalEl) totalEl.textContent = "Finalized on approval";
}

async function handleNewLoan(e) {
  e.preventDefault();

  const memberId = document.getElementById("loanMember")?.value;
  const amount = parseFloat(document.getElementById("loanAmount")?.value || 0);
  const period = parseInt(document.getElementById("loanPeriod")?.value || 1, 10);
  const notes = document.getElementById("loanPurpose")?.value.trim() || "";
  const loanType = document.getElementById("loanType")?.value || "Other";
  // loanType is now a real column and is sent as its own field (the server
  // re-validates it against its allowlist). The human-readable purpose still
  // leads with the type, because the server stores it as the
  // "Forced loan: <reason>" line the loan detail view shows — and forcedReason
  // must be non-empty.
  const purpose = notes ? `${loanType} — ${notes}` : loanType;

  if (!memberId || !amount) {
    showToast("Please fill in all required fields", "error");
    return;
  }

  showSpinner(true);
  try {
    await apiPost("loans.force", {
      groupId: selectedGroupId,
      borrowerId: memberId,
      principalAmount: amount,
      repaymentPeriod: period,
      loanType,
      forcedReason: purpose || "Admin-originated loan",
    });
    hideModal("newLoanModal");
    showToast("Loan created successfully", "success");
    await loadGroupData();
  } catch (error) {
    if (error instanceof ApiError && error.status === 403) {
      showToast("An admin cannot create a loan for themselves.", "error");
    } else {
      handleApiError(error, "Failed to create loan");
    }
  } finally {
    showSpinner(false);
  }
}

// ── Record payment ───────────────────────────────────────────────────────────
function openRecordPaymentModal(loanId = null) {
  if (!selectedGroupId) {
    showToast("Please select a group first", "error");
    return;
  }

  const loanSelect = document.getElementById("paymentLoanSelect");
  if (loanSelect) {
    loanSelect.textContent = "";
    const placeholder = document.createElement("option");
    placeholder.value = "";
    placeholder.textContent = "Choose an active loan...";
    loanSelect.appendChild(placeholder);

    const activeLoans = loans.filter((l) => l.status === "approved" || l.status === "disbursed");
    activeLoans.forEach((loan) => {
      const borrowerName = members.find((m) => m.uid === loan.borrowerId)?.fullName || "Unknown";
      // All-in owed today (server `totalOwed`: schedule + penalty + rollover).
      const remaining = numberOf(loan.totalOwed != null ? loan.totalOwed : loan.remainingBalance);
      const option = document.createElement("option");
      option.value = loan.loanId;
      option.textContent = `${borrowerName} - ${formatCurrency(remaining)} remaining`;
      loanSelect.appendChild(option);
    });

    if (loanId) loanSelect.value = loanId;

    // Presets follow whichever loan is selected — the amounts are specific to
    // that loan's schedule and penalty, so they must be refetched on change.
    if (!loanSelect.dataset.quickBound) {
      loanSelect.dataset.quickBound = "1";
      loanSelect.addEventListener("change", () =>
        loadAdminRepaymentQuickAmounts(loanSelect.value));
    }
  }

  const paymentDate = document.getElementById("paymentDate");
  if (paymentDate) paymentDate.value = new Date().toISOString().split("T")[0];
  document.getElementById("recordPaymentForm")?.reset();
  if (paymentDate) paymentDate.value = new Date().toISOString().split("T")[0];
  if (loanSelect && loanId) loanSelect.value = loanId;

  loadAdminRepaymentQuickAmounts(loanSelect ? loanSelect.value : "");

  showModal("recordPaymentModal");
}

/**
 * A titled block inside the loan-details modal.
 * @param {string} title
 * @param {string} [countText]
 * @return {{wrap: HTMLElement, list: HTMLElement}}
 */
function loanLogSection(title, countText) {
  const wrap = el("div");
  wrap.style.cssText = "margin-top: var(--bn-space-5);";

  const heading = el("div");
  heading.style.cssText =
    "font-size: var(--bn-text-sm); font-weight: 700; color: var(--bn-gray-700); margin-bottom: var(--bn-space-2);";
  heading.textContent = countText ? `${title} (${countText})` : title;

  const list = el("div");
  list.style.cssText = "display: flex; flex-direction: column; max-height: 190px; overflow-y: auto;";

  wrap.append(heading, list);
  return { wrap, list };
}

/**
 * One row in a loan log: a date on the left, an amount on the right, with an
 * optional note under the date and an optional tag beside the amount.
 * @return {HTMLElement}
 */
function loanLogRow(dateText, noteText, amountText, tagText, tagColor) {
  const row = el("div");
  row.style.cssText =
    "display: flex; justify-content: space-between; align-items: baseline; gap: var(--bn-space-3); padding: 6px 0; border-bottom: 1px solid var(--bn-gray-lighter); font-size: var(--bn-text-sm);";

  const left = el("div");
  const date = el("div");
  date.style.cssText = "font-weight: 600;";
  date.textContent = dateText;
  left.appendChild(date);
  if (noteText) {
    const note = el("div");
    note.style.cssText = "color: var(--bn-gray); font-size: var(--bn-text-xs);";
    note.textContent = noteText;
    left.appendChild(note);
  }

  const right = el("div");
  right.style.cssText = "text-align: right; white-space: nowrap;";
  const amt = el("div");
  amt.style.cssText = "font-weight: 700;";
  amt.textContent = amountText;
  right.appendChild(amt);
  if (tagText) {
    const tag = el("div");
    tag.style.cssText = `font-size: var(--bn-text-xs); font-weight: 700; color: ${tagColor};`;
    tag.textContent = tagText;
    right.appendChild(tag);
  }

  row.append(left, right);
  return row;
}

/**
 * PAYMENTS ALREADY MADE — the log of what was actually handed over, newest
 * first, each with its date. A pending row is money claimed, not money received,
 * and is tagged as such.
 * @param {HTMLElement} parent
 * @param {Array<Object>|undefined} rows
 */
function appendLoanPaymentLog(parent, rows) {
  const list = Array.isArray(rows) ? rows : [];
  const { wrap, list: listEl } = loanLogSection("Payments made", list.length ? String(list.length) : "");

  if (list.length === 0) {
    const empty = el("div");
    empty.style.cssText = "color: var(--bn-gray); font-size: var(--bn-text-sm); padding: 4px 0;";
    empty.textContent = "No repayment has been received on this loan yet.";
    listEl.appendChild(empty);
  } else {
    for (const row of list) {
      const parts = [];
      if (row.scheduledMonth) parts.push(`Month ${row.scheduledMonth}`);
      if (row.paymentMethod) parts.push(String(row.paymentMethod).replace(/_/g, " "));
      const pending = row.status === "pending";
      listEl.appendChild(
        loanLogRow(
          formatDate(row.paidAt),
          parts.join(" · "),
          formatCurrency(row.amount),
          pending ? "awaiting approval" : "",
          "var(--bn-warning-dark)",
        ),
      );
    }
  }
  parent.appendChild(wrap);
}

/**
 * THE SCHEDULE — every instalment with its due date and whether it is settled,
 * still to come, or already late. Answers "what is still owed and by when"
 * without leaving the panel.
 * @param {HTMLElement} parent
 * @param {Array<Object>|undefined} rows
 */
function appendLoanScheduleLog(parent, rows) {
  const list = Array.isArray(rows) ? rows : [];
  if (list.length === 0) return;

  const { wrap, list: listEl } = loanLogSection("Repayment schedule", String(list.length));

  for (const row of list) {
    const balance = numberOf(row.balance);
    const settled = balance <= 0;
    // "paid" is only honest when nothing is left on the instalment — a row can
    // be marked paid in the data while still carrying a rounding remainder.
    const overdue = !settled && row.dueDate && new Date(String(row.dueDate).replace(" ", "T")) < new Date();

    let tag = "settled";
    let colour = "var(--bn-success-dark)";
    if (!settled && overdue) { tag = "overdue"; colour = "var(--bn-danger)"; }
    else if (!settled) { tag = "due"; colour = "var(--bn-gray)"; }

    const note = settled
      ? (row.paidAt ? `Paid ${formatDate(row.paidAt)}` : "Paid")
      : `${formatCurrency(row.balance)} still owed`;

    listEl.appendChild(
      loanLogRow(
        `Month ${row.month} · due ${formatDate(row.dueDate)}`,
        note,
        formatCurrency(row.totalDue),
        tag,
        colour,
      ),
    );
  }
  parent.appendChild(wrap);
}

/**
 * What this borrower has already paid on this loan, newest first, each with its
 * date. Shown inside the record-payment form so an admin taking cash can see the
 * repayment history instead of recording blind — and can spot a repayment that
 * is already filed and merely awaiting approval, rather than taking the money
 * twice.
 *
 * Server strings only; nothing is totalled in the browser.
 * @param {HTMLElement|null} container
 * @param {Array<Object>|undefined} rows
 */
function renderRepaymentHistory(container, rows) {
  if (!container) return;
  container.replaceChildren();

  if (!Array.isArray(rows) || rows.length === 0) {
    container.hidden = true;
    return;
  }
  container.hidden = false;

  const heading = document.createElement("div");
  heading.style.cssText =
    "font-size: var(--bn-text-sm); font-weight: 700; color: var(--bn-gray-700); margin: var(--bn-space-3) 0 var(--bn-space-2);";
  heading.textContent = `Payment history (${rows.length})`;
  container.appendChild(heading);

  const list = document.createElement("div");
  list.style.cssText = "display: flex; flex-direction: column; gap: 4px; max-height: 150px; overflow-y: auto;";

  for (const row of rows) {
    const item = document.createElement("div");
    item.style.cssText =
      "display: flex; justify-content: space-between; align-items: baseline; gap: var(--bn-space-2); font-size: var(--bn-text-sm); padding: 4px 0; border-bottom: 1px solid var(--bn-gray-lighter);";

    const left = document.createElement("span");
    // The DATE is the point of this list — it leads.
    left.textContent = formatDate(row.paidAt);
    if (row.scheduledMonth) {
      const m = document.createElement("small");
      m.style.cssText = "color: var(--bn-gray); margin-left: 6px;";
      m.textContent = `month ${row.scheduledMonth}`;
      left.appendChild(m);
    }

    const right = document.createElement("span");
    right.style.cssText = "font-weight: 600; white-space: nowrap;";
    right.textContent = formatCurrency(row.amount);

    // A pending repayment is NOT money received — say so plainly.
    if (row.status === "pending") {
      const tag = document.createElement("small");
      tag.style.cssText =
        "margin-left: 6px; font-weight: 700; color: var(--bn-warning-dark); font-size: var(--bn-text-xs);";
      tag.textContent = "awaiting approval";
      right.appendChild(tag);
    }

    item.append(left, right);
    list.appendChild(item);
  }

  container.appendChild(list);
}

/**
 * Preset amounts for the loan an admin is recording against.
 *
 * Same server source as the member's own form (repayments.balance), so an admin
 * taking cash in person is offered exactly the figures the borrower sees.
 * @param {string} loanId
 */
async function loadAdminRepaymentQuickAmounts(loanId) {
  const container = document.getElementById("paymentQuickAmounts");
  const input = document.getElementById("paymentAmount");
  if (!container || !input) return;

  if (!loanId) {
    renderQuickAmounts(container, [], input);
    return;
  }

  try {
    const data = await apiGet("repayments.balance", { loanId });
    renderQuickAmounts(container, data && data.quickAmounts, input, "Another amount");
    renderUpcomingInstalments(document.getElementById("paymentUpcoming"), data && data.upcoming);
    renderRepaymentHistory(document.getElementById("paymentHistory"), data && data.history);
  } catch (error) {
    // No presets rather than a guessed figure.
    renderQuickAmounts(container, [], input);
  }
}

/**
 * Upload a repayment proof and return the server-minted path.
 * Multipart, so it bypasses apiPost (which only sends JSON) — the browser must
 * set the form-data boundary itself.
 * @param {File} file
 * @param {string} groupId
 * @return {Promise<string>}
 */
async function uploadRepaymentProof(file, groupId) {
  const form = new FormData();
  form.append("file", file);
  form.append("groupId", groupId);

  const response = await fetch(apiUrl("files.upload"), {
    method: "POST",
    credentials: "same-origin",
    body: form,
  });

  const raw = await response.text();
  let body = null;
  try {
    body = raw ? JSON.parse(raw) : null;
  } catch (parseError) {
    throw new ApiError("Unexpected server response", response.status, null);
  }
  if (!response.ok) {
    throw new ApiError(
      (body && (body.error || body.message)) || "Could not upload the proof.",
      response.status,
      body,
    );
  }
  // Standard {ok, data:{url,...}} envelope; flat fallback kept for safety.
  const url = (body && body.data && body.data.url) || (body && body.url);
  if (!url) {
    throw new ApiError("Upload did not return a file URL.", response.status, body);
  }
  return url;
}

async function handleRecordPayment(e) {
  e.preventDefault();

  const loanId = document.getElementById("paymentLoanSelect")?.value;
  const amount = parseFloat(document.getElementById("paymentAmount")?.value || 0);
  const method = document.getElementById("paymentMethod")?.value;
  const notes = document.getElementById("paymentNotes")?.value;

  if (!loanId || !amount) {
    showToast("Please fill in all required fields", "error");
    return;
  }
  if (amount <= 0) {
    showToast("Payment amount must be greater than 0", "error");
    return;
  }

  showSpinner(true);
  try {
    // Proof is OPTIONAL here, unlike the member's own form: an admin recording
    // cash handed over in person has nothing to attach. When a file IS chosen it
    // goes through files.upload first, exactly as the member path does — the
    // server only accepts a path it minted itself.
    let proofUrl;
    const proofFile = document.getElementById("paymentProof")?.files?.[0];
    if (proofFile) {
      proofUrl = await uploadRepaymentProof(proofFile, selectedGroupId);
    }

    // Server computes the split (principal/interest/penalty) and files the
    // payment as PENDING; nothing on the ledger moves until it is approved.
    await apiPost("repayments.record", {
      loanId,
      amount,
      paymentMethod: method,
      notes: notes || undefined,
      proofOfPaymentImageUrl: proofUrl,
    });
    hideModal("recordPaymentModal");
    showToast("Payment recorded — awaiting approval", "success");
    await loadGroupData();
  } catch (error) {
    handleApiError(error, "Failed to record payment");
  } finally {
    showSpinner(false);
  }
}

// ── Loan settings ─────────────────────────────────────────────────────────────
// The modal only exposes a subset of the group_rules row (see the file-header
// mismatch note): interest months 1-3, one penalty amount, and min/max loan.
const LOAN_SETTINGS_FIELD_MAP = [
  ["interestMonth1", "loanInterestRateMonth1"],
  ["interestMonth2", "loanInterestRateMonth2"],
  ["interestMonth3", "loanInterestRateMonth3"],
  ["loanPenaltyRate", "loanPenaltyDailyAmount"],
  ["minLoanAmount", "loanRulesMinCycleLoanAmount"],
  ["maxLoanAmount", "loanRulesMaxLoanAmount"],
  ["maxActiveLoans", "loanRulesMaxActiveLoansByMember"],
];

async function openLoanSettingsModal() {
  if (!selectedGroupId) {
    showToast("Please select a group first", "error");
    return;
  }
  showSpinner(true);
  try {
    const data = await apiGet("rules.get", {groupId: selectedGroupId});
    groupRules = (data && (data.rules || data.groupRules)) || data || {};
  } catch (error) {
    handleApiError(error, "Failed to load loan settings");
    showSpinner(false);
    return;
  }
  showSpinner(false);

  LOAN_SETTINGS_FIELD_MAP.forEach(([inputId, ruleField]) => {
    const node = document.getElementById(inputId);
    if (node && groupRules[ruleField] !== undefined && groupRules[ruleField] !== null) {
      node.value = groupRules[ruleField];
    }
  });

  // Hint under the maximum loan field (added once, plain text). A blank or 0
  // value means "no limit"; handleSaveLoanSettings sends a blank so it clears.
  const maxLoanInput = document.getElementById("maxLoanAmount");
  if (maxLoanInput && !document.getElementById("maxLoanAmountHint")) {
    const hint = document.createElement("span");
    hint.id = "maxLoanAmountHint";
    hint.className = "form-hint";
    hint.textContent = "Leave blank or 0 for no limit";
    maxLoanInput.insertAdjacentElement("afterend", hint);
  }

  const arrearsToggle = document.getElementById("requireArrearsClearedBeforeLoan");
  if (arrearsToggle) {
    arrearsToggle.checked = !!Number(groupRules.requireArrearsClearedBeforeLoan);
  }
  const penaltiesToggle = document.getElementById("requirePenaltiesClearedBeforeLoan");
  if (penaltiesToggle) {
    penaltiesToggle.checked = !!Number(groupRules.requirePenaltiesClearedBeforeLoan);
  }

  showModal("loanSettingsModal");
}

async function handleSaveLoanSettings(e) {
  e.preventDefault();
  if (!selectedGroupId) return;

  const payload = {groupId: selectedGroupId};
  let changed = false;

  LOAN_SETTINGS_FIELD_MAP.forEach(([inputId, ruleField]) => {
    const node = document.getElementById(inputId);
    if (!node) return;
    // A blank maximum loan clears the cap: the server stores null/blank as
    // "no limit". Send null only when a cap is currently set.
    if (ruleField === "loanRulesMaxLoanAmount" && node.value.trim() === "") {
      const currentCap = groupRules ? numberOf(groupRules[ruleField]) : 0;
      if (Number.isFinite(currentCap) && currentCap > 0) {
        payload[ruleField] = null;
        changed = true;
      }
      return;
    }
    if (node.value === "") return;
    const value = parseFloat(node.value);
    if (!Number.isFinite(value)) return;
    const original = groupRules ? numberOf(groupRules[ruleField]) : NaN;
    if (!groupRules || value !== original) {
      payload[ruleField] = value;
      changed = true;
    }
  });

  const arrearsToggle = document.getElementById("requireArrearsClearedBeforeLoan");
  if (arrearsToggle) {
    const arrearsValue = arrearsToggle.checked;
    const arrearsOriginal = !!Number(groupRules ? groupRules.requireArrearsClearedBeforeLoan : 0);
    payload.requireArrearsClearedBeforeLoan = arrearsValue;
    if (!groupRules || arrearsValue !== arrearsOriginal) changed = true;
  }
  const penaltiesToggle = document.getElementById("requirePenaltiesClearedBeforeLoan");
  if (penaltiesToggle) {
    const penaltiesValue = penaltiesToggle.checked;
    const penaltiesOriginal = !!Number(groupRules ? groupRules.requirePenaltiesClearedBeforeLoan : 0);
    payload.requirePenaltiesClearedBeforeLoan = penaltiesValue;
    if (!groupRules || penaltiesValue !== penaltiesOriginal) changed = true;
  }

  if (!changed) {
    showToast("No changes to save", "info");
    return;
  }

  showSpinner(true);
  try {
    await apiPost("rules.update", payload);
    showToast("Loan settings saved", "success");
    hideModal("loanSettingsModal");
    await loadGroupRules();
  } catch (error) {
    if (error instanceof ApiError && error.status === 403) {
      showToast("Only a senior admin can change group rules.", "error");
    } else {
      handleApiError(error, "Failed to save loan settings");
    }
  } finally {
    showSpinner(false);
  }
}

// ── Forced loans ─────────────────────────────────────────────────────────────
function updateForcedLoansSectionUI() {
  const enabled = !!(groupRules && Number(groupRules.forcedLoansEnabled) === 1);

  const toggle = document.getElementById("forcedLoansToggle");
  if (toggle) toggle.checked = enabled;
  setText("forcedLoansStatus", enabled ? "Enabled" : "Disabled");

  const configBtn = document.getElementById("configForcedLoansBtn");
  if (configBtn) configBtn.style.display = enabled ? "inline-flex" : "none";
  const calcBtn = document.getElementById("calculateForcedLoansBtn");
  if (calcBtn) calcBtn.style.display = enabled ? "inline-flex" : "none";

  const configDisplay = document.getElementById("forcedLoansConfig");
  if (configDisplay) configDisplay.style.display = enabled ? "block" : "none";

  // The panel is collapsed by default now that it sits at the foot of the
  // page, so the on/off state has to be readable from its closed summary.
  const summaryState = document.getElementById("forcedLoansSummaryState");
  if (summaryState) {
    summaryState.textContent = enabled ? "Enabled" : "Off";
    summaryState.dataset.state = enabled ? "on" : "off";
  }

  const emptyState = document.getElementById("forcedLoansEmptyState");
  const resultsEl = document.getElementById("forcedLoansResults");
  if (!enabled) {
    if (resultsEl) resultsEl.style.display = "none";
    if (emptyState) emptyState.style.display = "block";
  }

  if (groupRules && enabled) {
    const methodLabel = groupRules.forcedLoansMethod === "percentage_of_highest"
      ? `Percentage of Highest (${numberOf(groupRules.forcedLoansPercentageOfHighest)}%)`
      : "Fixed Amount";
    setText("configMethod", methodLabel);
    setText("configMinDeficit", formatCurrency(groupRules.loanRulesMinCycleLoanAmount));
  }
}

async function handleToggleForcedLoans(e) {
  const enabled = e.target.checked;
  if (!selectedGroupId) {
    e.target.checked = !enabled;
    showToast("Please select a group first", "error");
    return;
  }
  showSpinner(true);
  try {
    await apiPost("rules.update", {groupId: selectedGroupId, forcedLoansEnabled: enabled ? 1 : 0});
    showToast(`Forced loans ${enabled ? "enabled" : "disabled"}`, "success");
    await loadGroupRules();
  } catch (error) {
    e.target.checked = !enabled;
    if (error instanceof ApiError && error.status === 403) {
      showToast("Only a senior admin can change group rules.", "error");
    } else {
      handleApiError(error, "Failed to update forced-loans setting");
    }
  } finally {
    showSpinner(false);
  }
}

function openForcedLoansConfigModal() {
  if (!selectedGroupId) {
    showToast("Please select a group first", "error");
    return;
  }

  const methodSelect = document.getElementById("forcedLoansMethod");
  const percentInput = document.getElementById("percentageThreshold");
  const percentGroup = document.getElementById("percentageThresholdGroup");

  if (methodSelect) {
    methodSelect.value = (groupRules && groupRules.forcedLoansMethod === "percentage_of_highest")
      ? "percentage_of_highest"
      : "match_highest";
  }
  if (percentInput && groupRules && groupRules.forcedLoansPercentageOfHighest != null) {
    percentInput.value = numberOf(groupRules.forcedLoansPercentageOfHighest);
  }
  if (percentGroup && methodSelect) {
    percentGroup.style.display = methodSelect.value === "percentage_of_highest" ? "block" : "none";
  }

  showModal("forcedLoansConfigModal");
}

async function handleSaveForcedLoansConfig(e) {
  e.preventDefault();
  if (!selectedGroupId) return;

  const methodValue = document.getElementById("forcedLoansMethod")?.value;
  // Server only supports 'fixed_amount' | 'percentage_of_highest' — see the
  // file-header mismatch note for why match_highest/match_average collapse
  // to 'fixed_amount'.
  const apiMethod = methodValue === "percentage_of_highest" ? "percentage_of_highest" : "fixed_amount";

  const payload = {groupId: selectedGroupId, forcedLoansMethod: apiMethod};

  if (apiMethod === "percentage_of_highest") {
    const pct = parseFloat(document.getElementById("percentageThreshold")?.value || "");
    if (!Number.isFinite(pct) || pct <= 0) {
      showToast("Enter a valid percentage", "error");
      return;
    }
    // Stored as a raw percentage (e.g. 15 == 15%), same scale as the interest
    // rate columns — the server does pct/100 in the target math, so do NOT
    // pre-divide here.
    payload.forcedLoansPercentageOfHighest = pct;
  } else {
    payload.forcedLoansPercentageOfHighest = null;
  }

  showSpinner(true);
  try {
    await apiPost("rules.update", payload);
    hideModal("forcedLoansConfigModal");
    showToast("Forced-loans configuration saved", "success");
    await loadGroupRules();
  } catch (error) {
    if (error instanceof ApiError && error.status === 403) {
      showToast("Only a senior admin can change group rules.", "error");
    } else {
      handleApiError(error, "Failed to save forced-loans configuration");
    }
  } finally {
    showSpinner(false);
  }
}

async function calculateForcedLoans() {
  if (!selectedGroupId) {
    showToast("Please select a group first", "error");
    return;
  }
  showSpinner(true);
  let data;
  try {
    data = await apiGet("cycle.forced.preview", {groupId: selectedGroupId});
  } catch (error) {
    handleApiError(error, "Failed to calculate forced loans");
    showSpinner(false);
    return;
  }
  showSpinner(false);
  renderForcedLoansResults(data || {});
}

function renderForcedLoansResults(data) {
  const resultsEl = document.getElementById("forcedLoansResults");
  const emptyEl = document.getElementById("forcedLoansEmptyState");
  const listEl = document.getElementById("forcedLoansList");
  if (!listEl || !emptyEl || !resultsEl) return;
  listEl.textContent = "";

  if (!data.enabled) {
    resultsEl.style.display = "none";
    emptyEl.textContent = "";
    const wrap = el("div", "empty-state");
    const text = el("p", "empty-state-text");
    text.textContent = "Enable forced loans in Settings first.";
    wrap.append(text);
    emptyEl.appendChild(wrap);
    emptyEl.style.display = "block";
    return;
  }

  const membersList = Array.isArray(data.members) ? data.members : [];
  emptyEl.style.display = membersList.length ? "none" : "block";
  resultsEl.style.display = "block";

  const withShortfall = membersList.filter((m) => numberOf(m.shortfall) > 0);
  setText("totalForcedLoans", withShortfall.length);
  // Server-computed sum of every member's shortfall (cycle.forced.preview's
  // totalShortfall) — same scope as membersList, so no client-side re-sum.
  setText("totalDeficitAmount", formatCurrency(numberOf(data.totalShortfall)));
  setText("membersAffected", membersList.length);
  const targetEl = document.getElementById("highestInterestPaid");
  if (targetEl) targetEl.textContent = formatCurrency(data.target);

  membersList.forEach((member) => listEl.appendChild(createForcedLoanRow(member)));
}

function createForcedLoanRow(member) {
  const row = el("div", "loan-card");
  row.style.cssText = "display: flex; align-items: center; justify-content: space-between; padding: var(--bn-space-3); margin-bottom: var(--bn-space-2);";

  const info = el("div");
  const name = el("div", "loan-borrower-name");
  name.textContent = member.fullName || "Unknown";
  const detail = el("div", "loan-borrower-date");
  detail.textContent = `Borrowed: ${formatCurrency(member.borrowed)} · Shortfall: ${formatCurrency(member.shortfall)}`;
  info.append(name, detail);
  row.appendChild(info);

  const shortfall = numberOf(member.shortfall);
  if (shortfall > 0) {
    const btn = el("button", "btn btn-accent");
    btn.textContent = "Originate";
    btn.addEventListener("click", () => openNewLoanModal({memberId: member.uid, amount: shortfall}));
    row.appendChild(btn);
  }

  return row;
}

// ── Communications ───────────────────────────────────────────────────────────
function openCommunicationsModal(specificMemberId = null) {
  if (!selectedGroupId) {
    showToast("Please select a group first", "error");
    return;
  }

  const specificSelect = document.getElementById("specificMember");
  if (specificSelect) {
    specificSelect.textContent = "";
    const placeholder = document.createElement("option");
    placeholder.value = "";
    placeholder.textContent = "Choose member...";
    specificSelect.appendChild(placeholder);
    members.forEach((m) => {
      const option = document.createElement("option");
      option.value = m.uid;
      option.textContent = m.fullName || "Unknown";
      specificSelect.appendChild(option);
    });
  }

  document.getElementById("communicationsForm")?.reset();

  const recipientSelect = document.getElementById("reminderRecipient");
  const specificGroup = document.getElementById("specificMemberGroup");
  if (specificMemberId) {
    if (recipientSelect) recipientSelect.value = "specific";
    if (specificSelect) specificSelect.value = specificMemberId;
    if (specificGroup) specificGroup.style.display = "block";
  } else if (specificGroup) {
    specificGroup.style.display = "none";
  }

  updateMessageTemplate();
  showModal("communicationsModal");
}

function messageTypeToSubject(type) {
  switch (type) {
    case "overdue_notice":
      return "Overdue Loan Notice";
    case "penalty_warning":
      return "Loan Penalty Warning";
    case "custom":
      return "Message from your group admin";
    default:
      return "Loan Payment Reminder";
  }
}

const MESSAGE_TEMPLATES = {
  payment_reminder: "This is a reminder that you have an upcoming loan payment due. Please make your payment at your earliest convenience.",
  overdue_notice: "Your loan payment is overdue. Please settle the outstanding balance as soon as possible to avoid further penalties.",
  penalty_warning: "Your loan payment is overdue and penalties are accruing daily. Please make payment immediately to limit further charges.",
  custom: "",
};

function updateMessageTemplate() {
  const type = document.getElementById("messageType")?.value;
  const textarea = document.getElementById("reminderMessage");
  if (!textarea || textarea.value.trim()) return; // don't clobber the admin's own text
  textarea.value = MESSAGE_TEMPLATES[type] || "";
}

async function handleSendReminder(e) {
  e.preventDefault();
  if (!selectedGroupId) return;

  const recipientValue = document.getElementById("reminderRecipient")?.value;
  // Server only supports 'all' | 'specific' — see the file-header mismatch
  // note for why all_overdue/all_active both collapse to 'all'.
  const recipient = recipientValue === "specific" ? "specific" : "all";
  const uid = recipient === "specific" ? document.getElementById("specificMember")?.value : undefined;
  const messageType = document.getElementById("messageType")?.value;
  const message = document.getElementById("reminderMessage")?.value?.trim();

  if (recipient === "specific" && !uid) {
    showToast("Please choose a member", "error");
    return;
  }
  if (!message) {
    showToast("Please enter a message", "error");
    return;
  }

  showSpinner(true);
  try {
    const data = await apiPost("reminders.send", {
      groupId: selectedGroupId,
      recipient,
      uid,
      subject: messageTypeToSubject(messageType),
      message,
    });
    hideModal("communicationsModal");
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
      handleApiError(error, "Failed to send reminder");
    }
  } finally {
    showSpinner(false);
  }
}

// ── Loan details ─────────────────────────────────────────────────────────────
async function showLoanDetails(loanId) {
  showSpinner(true);
  let data;
  try {
    data = await apiGet("loans.get", {loanId});
  } catch (error) {
    handleApiError(error, "Failed to load loan details");
    showSpinner(false);
    return;
  }
  showSpinner(false);

  const loan = data.loan || {};
  const borrower = members.find((m) => m.uid === loan.borrowerId) || {};
  const borrowerName = borrower.fullName || loan.borrowerName || "Unknown";
  const initials = borrowerName.split(" ").map((n) => n[0]).filter(Boolean).join("").toUpperCase().substring(0, 2) || "??";

  const principal = numberOf(loan.approvedAmount ?? loan.principalAmount);
  const interest = numberOf(loan.totalInterest);
  const totalDue = numberOf(loan.totalRepayment);
  const repaid = numberOf(loan.amountRepaid);

  const modal = el("div", "modal-overlay active");
  modal.id = "loanDetailsModal";

  const content = el("div", "modal-content");
  content.style.maxWidth = "520px";

  const modalHeader = el("div", "modal-header");
  const title = el("h2", "modal-title");
  title.textContent = "Loan Details";
  const closeBtn = el("button", "modal-close");
  closeBtn.innerHTML = "&times;"; // static entity only, no user data
  closeBtn.addEventListener("click", () => modal.remove());
  modalHeader.append(title, closeBtn);

  const modalBody = el("div", "modal-body");

  const identityRow = el("div");
  identityRow.style.cssText = "display: flex; align-items: center; gap: var(--bn-space-4); margin-bottom: var(--bn-space-6); padding-bottom: var(--bn-space-4); border-bottom: 1px solid var(--bn-gray-lighter);";
  const avatar = el("div");
  avatar.style.cssText = "width: 56px; height: 56px; border-radius: 50%; background: var(--bn-primary); color: white; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 1.25rem;";
  avatar.textContent = initials;
  const idInfo = el("div");
  const idName = el("div");
  idName.style.cssText = "font-weight: 700; font-size: var(--bn-text-lg);";
  idName.textContent = borrowerName;
  const idPhone = el("div");
  idPhone.style.cssText = "font-size: var(--bn-text-sm); color: var(--bn-gray);";
  idPhone.textContent = borrower.phone || "";
  idInfo.append(idName, idPhone);
  identityRow.append(avatar, idInfo);
  modalBody.appendChild(identityRow);

  const grid = el("div");
  grid.style.cssText = "display: grid; grid-template-columns: 1fr 1fr; gap: var(--bn-space-4);";
  /* OUTSTANDING and LAST PAID were both missing from this panel, which is the
     one an admin opens to answer "where is this loan up to?". It listed what was
     borrowed and what had been repaid but never the balance still owed, and gave
     no sign whether the borrower paid last week or a year ago.
     Both come straight from the server (`remainingBalance`, `lastPaymentAt`,
     `lastPaymentAmount` on loans.get) — nothing is subtracted in the browser. */
  const lastPaidText = loan.lastPaymentAt
    ? `${formatDate(loan.lastPaymentAt)}${loan.lastPaymentAmount != null ? ` · ${formatCurrency(loan.lastPaymentAmount)}` : ""}`
    : "No repayment yet";

  grid.append(
    detailPair("Principal", formatCurrency(principal)),
    detailPair("Interest", formatCurrency(interest)),
    detailPair("Total Repayable", formatCurrency(totalDue)),
    detailPair("Repaid", formatCurrency(repaid)),
    detailPair("Outstanding", formatCurrency(loan.remainingBalance != null ? loan.remainingBalance : "0.00")),
    detailPair("Last Paid", lastPaidText),
    detailPair("Status", loan.status || "N/A"),
    detailPair("Requested", formatDate(loan.requestedAt)),
  );
  modalBody.appendChild(grid);

  /* THE MONEY TRAIL, both directions:
       - what has already been paid, with dates (loan_payments)
       - what is still to come, with due dates (loan_repayment_schedule)
     The panel previously showed neither, so "where is this loan up to?" could
     only be answered by leaving the screen. */
  appendLoanPaymentLog(modalBody, data.history);
  appendLoanScheduleLog(modalBody, data.schedule);

  if (loan.purpose) {
    const purposeWrap = el("div");
    purposeWrap.style.cssText = "margin-top: var(--bn-space-4); padding: var(--bn-space-3); background: var(--bn-gray-100); border-radius: var(--bn-radius-md);";
    const label = el("span");
    label.style.cssText = "color: var(--bn-gray); font-size: var(--bn-text-xs);";
    label.textContent = "Purpose";
    const value = el("div");
    value.style.cssText = "font-size: var(--bn-text-sm);";
    value.textContent = loan.purpose;
    purposeWrap.append(label, value);
    modalBody.appendChild(purposeWrap);
  }

  content.append(modalHeader, modalBody);
  modal.appendChild(content);
  document.body.appendChild(modal);
  modal.addEventListener("click", (e) => {
    if (e.target === modal) modal.remove();
  });
}

function detailPair(label, value) {
  const wrap = el("div");
  const labelEl = el("span");
  labelEl.style.cssText = "color: var(--bn-gray); font-size: var(--bn-text-sm);";
  labelEl.textContent = label;
  const valueEl = el("div");
  valueEl.style.fontWeight = "700";
  valueEl.textContent = value;
  wrap.append(labelEl, valueEl);
  return wrap;
}

// ── Generic reason-prompt modal (replaces prompt()) ─────────────────────────
/**
 * Builds a small, self-contained modal with a textarea, in place of the
 * disallowed prompt(). Built entirely with createElement/textContent.
 * @param {{title:string, label:string, confirmLabel:string, onConfirm:(reason:string)=>void}} opts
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
  closeBtn.innerHTML = "&times;";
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

// ── Page-stat info toggles ──────────────────────────────────────────────────
/**
 * Attach a standardized "i" info toggle to a `.page-stat` card identified by
 * the id of its value element (e.g. "pendingCount").
 */
function attachPageStatInfo(valueElId, title, description, rows) {
  const valueEl = document.getElementById(valueElId);
  const card = valueEl?.closest(".page-stat, .bn-stat-link");
  if (!card) return;
  pageStatInfo(card, { title, description, rows });
}

// ── Helpers ─────────────────────────────────────────────────────────────────
function el(tag, className) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  return node;
}

/**
 * Small inline avatar+name for the Borrower table cell (.table-borrower /
 * .table-borrower-avatar, styles/manage_loans.html-local). Denser stand-in
 * for the card view's .loan-borrower-avatar, used in both the Loans table
 * and the Pending Payments review table.
 */
function borrowerIdentity(name) {
  const safeName = name || "Unknown";
  const initials = safeName.split(" ").map((n) => n[0]).filter(Boolean).join("").toUpperCase().substring(0, 2) || "?";
  const wrap = el("div", "table-borrower");
  const avatar = el("span", "table-borrower-avatar");
  avatar.textContent = initials;
  avatar.setAttribute("aria-hidden", "true");
  const nameEl = el("span", "table-borrower-name");
  nameEl.textContent = safeName;
  wrap.append(avatar, nameEl);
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
