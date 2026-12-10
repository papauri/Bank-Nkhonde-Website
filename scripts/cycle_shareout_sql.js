/**
 * cycle_shareout_sql.js — end-of-cycle share-out page (SHAREOUT_PLAN D3/C1-C9/D8).
 *
 * One row per sharer: Member | Savings back | Profit share | Gross | Loan cleared | Take home, totals in <tfoot>
 * from the server's own totals. A short summary of the group's money above, the items that block settling (with
 * the next action) before the Settle button, and (senior admin only) the D8 "Set payout" adjustment.
 *
 * HARD RULE: NO CLIENT-SIDE MONEY ARITHMETIC. Every figure is a server decimal string passed to formatCurrency().
 * A negative take-home is detected from the string's leading "-" and shown in red brackets; nothing is added,
 * subtracted or compared as a number. An adjustment amount is sent exactly as typed (trimmed); the server
 * validates it, recomputes every member and the page re-renders the whole table from that answer.
 *
 * ENDPOINTS (api/handlers/cycle.php):
 *   GET  cycle.payouts.list   -> settled:true = the stored record (read-only view); settled:false = not settled
 *   GET  cycle.payout.preview -> {members[], summary{...canSettle, shortfalls, pending*, unsettledEstates...}}
 *   POST cycle.payout.adjust  -> same shape, with {groupId, adjustments:[{uid, amount, reason}]}; 422 = refused
 *   POST cycle.settle         -> {groupId, confirm:true, adjustments}; senior_admin; 409/422/500 refusals
 *
 * Settled rows from cycle.payouts.list carry no savings-back figure and no combined profit figure, so those
 * cells show the server's parts (never a sum) or a dash.
 */

import {apiGet, apiPost, requireSession, listMyGroups, ApiError, redirectToLogin} from "./api.js";
import {formatCurrency} from "./utils_financial.js";
import {attachCardInfo, infoContent} from "./card_info.js";
import {attachColumnHelp} from "./column_help.js";
import {enhanceTable} from "./bn_table_grid.js?v=20261229";
import {attachAmountInput, setAmountValue, plainAmountText} from "./amount_input.js?v=20261213";
import {emptyState, sectionHead, formatDateTime, hideIfSingleGroup} from "./ui.js?v=20261217";

const SHAREOUT_ADMIN_ROLES = ["admin", "senior_admin", "treasurer"];
const AMOUNT_RE = /^\d+(\.\d{1,2})?$/;
const ZERO_RE = /^-?0+(\.0+)?$/;

let currentGroupId = null;
let currentUserRole = null;
let adminGroups = [];
/** The last preview answer the page shows (null in settled mode). */
let preview = null;
/** D8: the adjustments the server ACCEPTED last (the ones the table shows and settle sends). */
let adjustments = [];
/** The member whose payout is being set in the panel. */
let editingUid = null;
let adjustInFlight = false;
/** Request counter: a slower, older answer never overwrites a newer one. */
let requestSeq = 0;

const byId = (id) => document.getElementById(id);

/**
 * Router-compatible entry point.
 * @return {Promise<void>}
 */
export async function init() {
  preview = null;
  adjustments = [];
  editingUid = null;
  adjustInFlight = false;
  setupSections();
  setupEventListeners();
  const table = byId("payoutTable");
  if (table) {
    attachColumnHelp(table, COLUMN_HELP);
    // Spreadsheet view + 10/25/50/All pager on wide screens; totals sit in <tfoot>, which the grid never moves.
    enhanceTable(table, {label: "Share-out per member"});
  }

  try {
    await requireSession(); // redirects to login on 401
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

const COLUMN_HELP = {
  "Savings back": "The member's own seed money and monthly contributions paid this cycle, handed back at share-out. "
    + "Service fees are not savings and stay with the group. 0 when the group's rules do not return savings.",
  "Profit share": "The member's share of the interest received this cycle (including interest on loans cleared at "
    + "share-out), plus their share of penalties when the group shares penalties. Shown as interest + penalties.",
  "Gross": "Savings back plus profit share, as worked out by the server. When the chair set this member's payout, "
    + "this is the amount set.",
  "Loan cleared": "What the member still owes on loans today (principal, interest and penalties), taken out of the "
    + "payout so the loan is closed at share-out.",
  "Take home": "Cash handed to the member: gross minus loan cleared. In red brackets when the payout does not cover "
    + "the loan: the member owes the group that amount.",
};

function setupSections() {
  const heads = [
    ["summarySection", {title: "The group's money"}],
    ["blockersSection", {title: "Before you can settle"}],
  ];
  heads.forEach(([id, opts]) => {
    const sec = byId(id);
    if (sec && !sec.querySelector(".bn-section-head")) sec.insertBefore(sectionHead(opts), sec.firstChild);
  });

  const pay = byId("payoutSection");
  if (pay && !pay.querySelector(".bn-section-head")) {
    const clear = document.createElement("button");
    clear.type = "button";
    clear.id = "clearAdjBtn";
    clear.className = "so-linkbtn";
    clear.textContent = "Discard changes";
    clear.hidden = true;
    pay.insertBefore(sectionHead({title: "Payouts", actions: [clear]}), pay.firstChild);
  }
}

function setupEventListeners() {
  byId("groupSelector")?.addEventListener("change", async (e) => {
    currentGroupId = e.target.value;
    const match = adminGroups.find((g) => (g.groupId || g.id) === currentGroupId);
    currentUserRole = match ? match.myRole : null;
    adjustments = [];
    closeAdjustPanel();
    if (currentGroupId) {
      sessionStorage.setItem("selectedGroupId", currentGroupId);
      await loadShareoutData();
    } else {
      showLoadMessage("Select a group", "Choose a group to see its share-out.");
    }
  });

  byId("settleBtn")?.addEventListener("click", () => {
    if (byId("settleBtn")?.disabled) return;
    showConfirmPanel();
  });
  byId("cancelConfirmBtn")?.addEventListener("click", hideConfirmPanel);
  byId("confirmCheckbox")?.addEventListener("change", (e) => {
    const btn = byId("confirmSettleBtn");
    if (btn) btn.disabled = !e.target.checked;
  });
  byId("confirmSettleBtn")?.addEventListener("click", handleConfirmSettle);

  byId("payoutTableBody")?.addEventListener("click", (e) => {
    const btn = e.target.closest("button[data-adjust-uid]");
    if (btn) openAdjustPanel(btn.dataset.adjustUid);
  });
  byId("adjCancel")?.addEventListener("click", closeAdjustPanel);
  byId("adjApply")?.addEventListener("click", applyAdjustment);
  byId("clearAdjBtn")?.addEventListener("click", clearAdjustments);
  attachAmountInput(byId("adjAmount"));   // thousands commas as you type
}

async function loadAdminGroups() {
  showSpinner(true);
  try {
    const groups = await listMyGroups();
    adminGroups = groups.filter((g) => SHAREOUT_ADMIN_ROLES.includes(g.myRole));

    const selector = byId("groupSelector");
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
      showLoadMessage("No groups to settle", "You are not an admin of any group.");
      return;
    }

    const stored = sessionStorage.getItem("selectedGroupId") || localStorage.getItem("selectedGroupId");
    const match = adminGroups.find((g) => (g.groupId || g.id) === stored);
    const chosen = match || adminGroups[0];
    currentGroupId = chosen.groupId || chosen.id;
    currentUserRole = chosen.myRole;
    if (selector) {
      selector.value = currentGroupId;
      hideIfSingleGroup(selector);
    }
    sessionStorage.setItem("selectedGroupId", currentGroupId);

    await loadShareoutData();
  } catch (error) {
    handleApiError(error, "Failed to load groups");
    showLoadMessage("Could not load your groups", "Please try again.");
  } finally {
    showSpinner(false);
  }
}

/** cycle.payouts.list FIRST: a settled cycle shows its stored record; otherwise the live preview. */
async function loadShareoutData() {
  if (!currentGroupId) {
    showLoadMessage("Select a group", "Choose a group to see its share-out.");
    return;
  }
  const seq = ++requestSeq;
  adjustInFlight = false; // any adjust answer still on its way is now stale (requestSeq moved on)
  showSpinner(true);
  try {
    let listData;
    try {
      listData = await apiGet("cycle.payouts.list", {groupId: currentGroupId});
    } catch (error) {
      if (seq !== requestSeq) return;
      handleApiError(error, "Failed to load the share-out record");
      showLoadMessage("Could not load the share-out", "Please try again.");
      return;
    }
    if (seq !== requestSeq) return;

    if (listData && listData.settled === true) {
      preview = null;
      adjustments = [];
      renderSettled(listData);
      return;
    }

    try {
      const data = await apiGet("cycle.payout.preview", {groupId: currentGroupId});
      if (seq !== requestSeq) return;
      adjustments = [];
      renderPreview(data);
    } catch (error) {
      if (seq !== requestSeq) return;
      handleApiError(error, "Failed to load the share-out preview");
      showLoadMessage("Could not work out the share-out", errorText(error, "Please try again."));
    }
  } finally {
    if (seq === requestSeq) showSpinner(false);
  }
}

// ── Rendering ──────────────────────────────────────────────────────────────

function renderPreview(data) {
  preview = data || {};
  const summary = preview.summary || {};
  const rows = Array.isArray(preview.members) ? preview.members : [];
  showContent();

  const state = byId("stateLine");
  if (state) {
    state.textContent = summary.adjusted
      ? "Not settled yet. Figures as of today, with the payouts you set."
      : "Not settled yet. Figures as of today.";
  }

  const canAdjust = currentUserRole === "senior_admin";
  renderRows(rows, "preview", canAdjust, summary);
  renderTotals(summary, "preview", canAdjust);
  renderPreviewSummary(summary);
  renderBlockers(summary);
  renderSettleSection(summary);

  const clear = byId("clearAdjBtn");
  if (clear) clear.hidden = !(canAdjust && adjustments.length > 0);
}

function renderSettled(data) {
  const summary = (data && data.summary) || {};
  const rows = Array.isArray(data && data.payouts) ? data.payouts : [];
  showContent();
  closeAdjustPanel();

  const state = byId("stateLine");
  if (state) {
    const when = data && data.settledAt ? formatDateTime(data.settledAt) : "";
    state.textContent = when
      ? `Settled on ${when}. This is the final record.`
      : "Settled. This is the final record.";
  }

  renderRows(rows, "settled", false, summary);
  renderTotals(summary, "settled", false);
  renderSettledSummary(summary);
  const blockers = byId("blockersSection");
  if (blockers) blockers.hidden = true;
  const settle = byId("settleSection");
  if (settle) settle.hidden = true;
  hideConfirmPanel();
  const clear = byId("clearAdjBtn");
  if (clear) clear.hidden = true;
}

/**
 * One row per sharer. `mode` "preview" rows are cycle.payout.preview members; "settled" rows are
 * cycle.payouts.list payouts (no capitalReturn there: Savings back shows a dash).
 */
function renderRows(rows, mode, canAdjust, summary) {
  const tbody = byId("payoutTableBody");
  if (!tbody) return;
  tbody.textContent = "";
  const head = byId("adjustHeading");
  if (head) head.hidden = !canAdjust;

  if (!rows.length) {
    const tr = document.createElement("tr");
    const td = document.createElement("td");
    td.colSpan = canAdjust ? 7 : 6;
    td.appendChild(emptyState({
      title: "No members to share out",
      description: "Nobody in this group is part of this cycle's share-out.",
    }));
    tr.appendChild(td);
    tbody.appendChild(tr);
    return;
  }

  rows.forEach((m) => {
    const tr = document.createElement("tr");
    tr.dataset.uid = m.uid;

    const name = document.createElement("td");
    name.dataset.label = "Member";
    name.className = "cell-name";
    name.textContent = m.fullName || "Unknown";
    if (mode === "preview") {
      if (m.isResigned) addMark(name, "resigned");
      else if (m.isTerminated) addMark(name, "terminated");
      if (m.adjusted) {
        addMark(name, "set");
        tr.classList.add("so-pinned");
        name.title = `Payout set by the chair: ${m.adjustmentReason || ""}. Worked out: ${formatCurrency(m.payoutComputed)}.`;
      } else if (m.payoutComputed != null) {
        name.title = `Worked out before the chair's changes: ${formatCurrency(m.payoutComputed)}.`;
      }
    }
    tr.appendChild(name);

    tr.appendChild(mode === "preview" ? moneyTd("Savings back", m.capitalReturn) : dashTd("Savings back",
      "The settled record does not keep savings back separately."));
    tr.appendChild(profitTd(m.interestRefund, m.penaltyShare, "Profit share"));
    tr.appendChild(moneyTd("Gross", m.payoutAmount));
    tr.appendChild(m.loanOffset == null || ZERO_RE.test(String(m.loanOffset))
      ? dashTd("Loan cleared", "No loan to clear.")
      : moneyTd("Loan cleared", m.loanOffset));
    tr.appendChild(takeHomeTd(m.netPayout));

    if (canAdjust) {
      const td = document.createElement("td");
      td.dataset.label = (!m.isResigned || (summary && summary.exitPayoutPolicy === "principal_plus_share")) ? "Change" : "";
      td.className = "cell-right";
      const sharer = !m.isResigned || (summary && summary.exitPayoutPolicy === "principal_plus_share");
      if (sharer) {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "btn btn-secondary btn-sm";
        btn.dataset.adjustUid = m.uid;
        btn.textContent = m.adjusted ? "Change payout" : "Set payout";
        btn.setAttribute("aria-label", `Set payout for ${m.fullName || "this member"}`);
        td.appendChild(btn);
      }
      tr.appendChild(td);
    }
    tbody.appendChild(tr);
  });
}

function renderTotals(summary, mode, canAdjust) {
  const tfoot = byId("payoutTableFoot");
  if (!tfoot) return;
  tfoot.textContent = "";
  const tr = document.createElement("tr");
  const label = document.createElement("td");
  label.dataset.label = "Member";
  label.textContent = `Total (${summary.memberCount ?? 0} members)`;
  tr.appendChild(label);
  tr.appendChild(mode === "preview" ? moneyTd("Savings back", summary.capitalReturned)
    : dashTd("Savings back", "The settled record does not keep savings back separately."));
  tr.appendChild(profitTd(summary.groupInterestPool, summary.distributedPenalties, "Profit share"));
  tr.appendChild(moneyTd("Gross", summary.totalPayout));
  tr.appendChild(moneyTd("Loan cleared", summary.totalLoanOffset));
  tr.appendChild(takeHomeTd(summary.totalNetPayout));
  if (canAdjust) {
    const td = document.createElement("td");
    td.dataset.label = "";
    tr.appendChild(td);
  }
  tfoot.appendChild(tr);
}

/** The preview summary: money held, to pay out, kept by the group, left after. One line each. */
function renderPreviewSummary(s) {
  const list = byId("summaryList");
  if (!list) return;
  list.textContent = "";
  const kept = s.keptByGroup || {};
  const estates = s.estatesPaidThisCycle || {};

  addLine(list, "Money the group holds now", s.heldNow,
    "All money paid in and approved, minus loans paid out and money already paid to members who left, as of today.");
  addLine(list, "To pay out (take home)", s.toPayOut,
    "The cash handed to members at share-out: the Take home total in the table below.");
  addLine(list, "Service fees kept", kept.serviceFees,
    "Service fees paid this cycle. They are kept by the group, never shared out.", "sub");
  addLine(list, "Penalties not shared", kept.penaltiesNotShared,
    "Penalties collected this cycle that the group's rules keep rather than share.", "sub", true);
  addLine(list, "Savings not returned", kept.capitalNotReturned,
    "Members' savings the group's rules keep at share-out.", "sub", true);
  addLine(list, "Withheld by the exit rule", kept.withheld,
    "Payout kept back from members who left during the cycle, by the group's exit rule.", "sub", true);
  addLine(list, "Kept from leavers' loans", kept.exitOffsetCharges,
    "Interest and penalties collected when a resigned member's loan was cleared from their payout.", "sub", true);
  addLine(list, "Interest already paid to estates", estates.interestShareAlreadyPaid,
    "The interest share already paid to the estate of a member who died this cycle.", "sub", true);
  addLine(list, "Penalties already paid to estates", estates.penaltyShareAlreadyPaid,
    "The penalty share already paid to the estate of a member who died this cycle.", "sub", true);
  addLine(list, "Left after the share-out", s.leftAfter,
    "Money the group holds now minus the take home total. Negative means the group cannot pay everyone.", "total");

  const alerts = byId("summaryAlerts");
  if (!alerts) return;
  alerts.textContent = "";
  if (s.balances !== true) {
    alerts.appendChild(alertBox("These figures do not balance, so this cycle cannot be settled. Nothing has been "
      + "written. Please report it to support."));
  }
  if (s.cashSufficient === false) {
    alerts.appendChild(alertBox(`The group holds ${formatCurrency(s.heldNow)} but the take home total is `
      + `${formatCurrency(s.toPayOut)}. Collect the missing money before settling.`));
  }
}

function renderSettledSummary(s) {
  const list = byId("summaryList");
  if (!list) return;
  list.textContent = "";
  addLine(list, "Handed over (take home)", s.totalNetPayout,
    "The cash handed to members when the cycle was settled.");
  addLine(list, "Loans cleared from payouts", s.totalLoanOffset,
    "Loan balances taken out of members' payouts at settle.");
  addLine(list, "Withheld, kept by the group", s.totalWithheld,
    "Payout kept back from members who left or were terminated.", "", true);
  const alerts = byId("summaryAlerts");
  if (!alerts) return;
  alerts.textContent = "";
  if (s.balances === false) {
    alerts.appendChild(alertBox("The stored figures do not balance. Please report it to support."));
  }
}

/** Items that stop settling, each with the next action. Shown before the Settle button. */
function renderBlockers(s) {
  const section = byId("blockersSection");
  const list = byId("blockerList");
  if (!section || !list) return;
  list.textContent = "";
  const gid = encodeURIComponent(currentGroupId || "");

  (Array.isArray(s.shortfalls) ? s.shortfalls : []).forEach((f) => {
    addBlocker(list, `${f.fullName || "A member"} owes ${formatCurrency(f.owes)} on loans; the payout is `
      + `${formatCurrency(f.payout)}, short by ${formatCurrency(f.shortBy)}. The member or a guarantor must pay `
      + "this first.", "Open Loans", `manage_loans.html?groupId=${gid}`);
  });
  const pp = Number(s.pendingPayments) || 0;
  if (pp > 0) {
    addBlocker(list, `${pp} ${pp === 1 ? "payment is" : "payments are"} waiting for approval.`,
      "Open Payments", `manage_payments.html?groupId=${gid}&tab=pending`);
  }
  const pr = Number(s.pendingLoanRepayments) || 0;
  if (pr > 0) {
    addBlocker(list, `${pr} loan ${pr === 1 ? "repayment is" : "repayments are"} waiting for approval.`,
      "Open Loans", `manage_loans.html?groupId=${gid}`);
  }
  const estates = Array.isArray(s.unsettledEstates) ? s.unsettledEstates : [];
  if (estates.length) {
    const names = estates.map((e) => (e && e.fullName) || "a member").join(", ");
    addBlocker(list, `Settle the estate of ${names} first.`, "Open Members", `manage_members.html?groupId=${gid}`);
  }
  if (s.cashSufficient === false) {
    addBlocker(list, "The group does not hold enough money to pay every take home amount.");
  }
  if (s.balances !== true) {
    addBlocker(list, "The figures do not balance. Report it to support.");
  }
  section.hidden = list.children.length === 0;
}

function renderSettleSection(summary) {
  const section = byId("settleSection");
  if (!section) return;
  hideConfirmPanel();
  if (currentUserRole !== "senior_admin") {
    section.hidden = true;
    return;
  }
  section.hidden = false;
  setSettleError("");
  updateSettleButton(summary);
}

function updateSettleButton(summary) {
  const btn = byId("settleBtn");
  const hint = byId("settleHint");
  const can = !!summary && summary.canSettle === true && !adjustInFlight;
  if (btn) btn.disabled = !can;
  if (hint) {
    hint.textContent = summary && summary.canSettle === true
      ? "Final. It cannot be undone in the app."
      : "Clear the items above first.";
  }
}

// ── D8 adjustments (senior admin; the server re-checks) ───────────────────

function openAdjustPanel(uid) {
  const m = (preview && Array.isArray(preview.members) ? preview.members : []).find((r) => r.uid === uid);
  if (!m) return;
  editingUid = uid;
  const panel = byId("adjustPanel");
  const title = byId("adjustTitle");
  if (title) title.textContent = `Set payout for ${m.fullName || "this member"}`;
  const existing = adjustments.find((a) => a.uid === uid);
  const amount = byId("adjAmount");
  if (amount) setAmountValue(amount, existing ? existing.amount : String(m.payoutAmount ?? ""));
  const reason = byId("adjReason");
  if (reason) reason.value = existing ? existing.reason : "";
  setAdjError("");
  if (panel) {
    panel.hidden = false;
    panel.scrollIntoView({block: "nearest"});
  }
  amount?.focus();
}

function closeAdjustPanel() {
  editingUid = null;
  const panel = byId("adjustPanel");
  if (panel) panel.hidden = true;
  setAdjError("");
}

async function applyAdjustment() {
  if (!editingUid || adjustInFlight) return;
  const amount = plainAmountText(byId("adjAmount")?.value || "");   // commas are display only
  const reason = (byId("adjReason")?.value || "").trim();
  // UX checks only; the server applies the same rules (and more) and answers 422.
  if (!AMOUNT_RE.test(amount)) {
    setAdjError("Enter an amount like 15000 or 15000.50 (no minus sign, at most 2 decimals).");
    return;
  }
  if (!reason) {
    setAdjError("Give a reason for this change.");
    return;
  }
  const next = adjustments.filter((a) => a.uid !== editingUid).concat([{uid: editingUid, amount, reason}]);
  const ok = await sendAdjustments(next);
  if (ok) closeAdjustPanel();
}

/** "Discard changes": drops every payout you set (they are only a preview until you settle) and shows the plain figures again. */
async function clearAdjustments() {
  if (adjustInFlight) return;
  const n = adjustments.length;
  if (n > 0 && !window.confirm(`Discard ${n} unsaved ${n === 1 ? "change" : "changes"}?`)) return;
  closeAdjustPanel();
  await sendAdjustments([]);
}

/**
 * POST the WHOLE list; only a 200 replaces the list and the table. A refusal keeps the last accepted figures.
 * @return {Promise<boolean>}
 */
async function sendAdjustments(next) {
  const seq = ++requestSeq;
  adjustInFlight = true;
  updateSettleButton(preview && preview.summary);
  const apply = byId("adjApply");
  if (apply) apply.disabled = true;
  try {
    const data = next.length
      ? await apiPost("cycle.payout.adjust", {groupId: currentGroupId, adjustments: next})
      : await apiGet("cycle.payout.preview", {groupId: currentGroupId});
    if (seq !== requestSeq) return false;
    adjustments = next;
    adjustInFlight = false;
    renderPreview(data);
    return true;
  } catch (error) {
    if (seq !== requestSeq) return false;
    if (error instanceof ApiError && error.status === 401) {
      redirectToLogin();
      return false;
    }
    const msg = error instanceof ApiError && error.status === 403
      ? "Only the group's senior admin can change payouts."
      : errorText(error, "The change could not be checked. Please try again.");
    if (editingUid) setAdjError(msg);
    else showToast(msg, "error");
    return false;
  } finally {
    if (seq === requestSeq) {
      adjustInFlight = false;
      updateSettleButton(preview && preview.summary);
    }
    if (apply) apply.disabled = false;
  }
}

function setAdjError(text) {
  const e = byId("adjError");
  if (!e) return;
  e.textContent = text;
  e.hidden = !text;
}

// ── Settle ─────────────────────────────────────────────────────────────────

function showConfirmPanel() {
  const s = (preview && preview.summary) || {};
  const text = byId("confirmSummaryText");
  if (text) {
    const extra = adjustments.length
      ? ` It includes ${adjustments.length} ${adjustments.length === 1 ? "payout" : "payouts"} you set.`
      : "";
    text.textContent = `Settle the cycle for ${s.memberCount ?? 0} members: ${formatCurrency(s.toPayOut)} `
      + `is handed over in cash and ${formatCurrency(s.totalLoanOffset)} of loans is cleared.${extra} `
      + "This cannot be undone in the app.";
  }
  const cb = byId("confirmCheckbox");
  if (cb) cb.checked = false;
  const confirmBtn = byId("confirmSettleBtn");
  if (confirmBtn) confirmBtn.disabled = true;
  const panel = byId("confirmPanel");
  if (panel) panel.hidden = false;
  byId("settleBtn")?.setAttribute("aria-expanded", "true");
}

function hideConfirmPanel() {
  const panel = byId("confirmPanel");
  if (panel) panel.hidden = true;
  const cb = byId("confirmCheckbox");
  if (cb) cb.checked = false;
  const confirmBtn = byId("confirmSettleBtn");
  if (confirmBtn) confirmBtn.disabled = true;
  byId("settleBtn")?.setAttribute("aria-expanded", "false");
}

/** confirm is the boolean literal true; the same accepted adjustments are sent. Double-clicks are ignored. */
async function handleConfirmSettle() {
  const btn = byId("confirmSettleBtn");
  if (!btn || btn.disabled || adjustInFlight) return;
  if (!byId("confirmCheckbox")?.checked) return;
  btn.disabled = true;
  setSettleError("");
  try {
    await apiPost("cycle.settle", {groupId: currentGroupId, confirm: true, adjustments});
    showToast("Cycle settled. This is now the final record.", "success");
    hideConfirmPanel();
    adjustments = [];
    await loadShareoutData();
  } catch (error) {
    if (error instanceof ApiError && error.status === 401) {
      redirectToLogin();
      return;
    }
    hideConfirmPanel();
    if (error instanceof ApiError && error.status === 409 && /already been settled/.test(error.message || "")) {
      showToast("This cycle was already settled.", "info");
      await loadShareoutData();
      return;
    }
    const msg = error instanceof ApiError && error.status === 403
      ? "Only the group's senior admin can settle a cycle."
      : errorText(error, "The cycle could not be settled. Please try again.");
    setSettleError(`Not settled: ${msg}`);
  }
}

function setSettleError(text) {
  const e = byId("settleError");
  if (!e) return;
  e.textContent = text;
  e.hidden = !text;
}

// ── Cells and lines ──────────────────────────────────────────────────────

function moneyTd(label, value) {
  const td = document.createElement("td");
  td.dataset.label = label;
  td.className = "cell-right cell-nowrap";
  td.textContent = formatCurrency(value);
  return td;
}

function dashTd(label, title) {
  const td = document.createElement("td");
  td.dataset.label = label;
  td.className = "cell-right cell-nowrap cell-muted";
  td.textContent = "—";
  if (title) td.title = title;
  return td;
}

/** Interest and penalty share as the server sent them; never summed here. */
function profitTd(interest, penalty, label) {
  const td = document.createElement("td");
  td.dataset.label = label;
  td.className = "cell-right cell-nowrap";
  const hasPenalty = penalty != null && !ZERO_RE.test(String(penalty));
  td.textContent = hasPenalty
    ? `${formatCurrency(interest)} + ${formatCurrency(penalty)}`
    : formatCurrency(interest);
  td.title = `Interest share ${formatCurrency(interest)}; penalty share ${formatCurrency(penalty)}`;
  return td;
}

/** Take home; a negative server string ("-1500.00") is shown as red "(MWK 1,500.00)" + "owes the group". */
function takeHomeTd(value) {
  const td = document.createElement("td");
  td.dataset.label = "Take home";
  td.className = "cell-right cell-nowrap";
  const s = value == null ? "" : String(value).trim();
  if (s.startsWith("-") && !ZERO_RE.test(s)) {
    td.classList.add("cell-danger");
    td.textContent = `(${formatCurrency(s.slice(1))})`;
    const note = document.createElement("span");
    note.className = "so-owes";
    note.textContent = "owes the group";
    td.appendChild(note);
  } else {
    td.classList.add("cell-success");
    td.textContent = formatCurrency(s);
  }
  return td;
}

function addMark(td, text) {
  const span = document.createElement("span");
  span.className = "so-mark";
  span.textContent = `(${text})`;
  td.appendChild(span);
}

/**
 * One summary line with its "?" helper. `kind` "sub" indents, "total" bolds. `hideZero` drops a line whose
 * server string is zero (compact: only what applies to this group).
 */
function addLine(list, label, value, help, kind, hideZero) {
  if (value == null) return;
  const s = String(value).trim();
  if (hideZero && ZERO_RE.test(s)) return;
  const li = document.createElement("li");
  if (kind) li.className = `so-${kind}`;
  const l = document.createElement("span");
  l.className = "so-label";
  const t = document.createElement("span");
  t.setAttribute("data-info-label", "");
  t.textContent = label;
  l.appendChild(t);
  const v = document.createElement("span");
  v.className = "so-value";
  if (s.startsWith("-") && !ZERO_RE.test(s)) {
    v.classList.add("so-neg");
    v.textContent = `(${formatCurrency(s.slice(1))})`;
  } else {
    v.textContent = formatCurrency(s);
  }
  li.append(l, v);
  list.appendChild(li);
  attachCardInfo(l, {label: `About ${label}`, content: infoContent({title: label, description: help})});
}

function addBlocker(list, text, linkLabel, href) {
  const li = document.createElement("li");
  li.appendChild(document.createTextNode(text));
  if (linkLabel && href) {
    const a = document.createElement("a");
    a.href = href;
    a.textContent = linkLabel;
    li.appendChild(a);
  }
  list.appendChild(li);
}

function alertBox(text) {
  const div = document.createElement("div");
  div.className = "alert alert-danger so-alert";
  div.setAttribute("role", "alert");
  div.textContent = text;
  return div;
}

// ── Load-path messages and small helpers ─────────────────────────────────

function showContent() {
  const msg = byId("shareoutMessage");
  if (msg) msg.textContent = "";
  const content = byId("shareoutContent");
  if (content) content.hidden = false;
}

function showLoadMessage(title, description) {
  const msg = byId("shareoutMessage");
  if (msg) {
    msg.textContent = "";
    msg.appendChild(emptyState({title, description}));
  }
  const content = byId("shareoutContent");
  if (content) content.hidden = true;
}

/** The server's own sentence for a refusal (they are plain words); a fallback for anything else. */
function errorText(error, fallback) {
  if (error instanceof ApiError && error.message && error.status !== 500) return error.message;
  if (error instanceof ApiError && error.status === 500 && /does not balance/.test(error.message || "")) {
    return error.message;
  }
  return fallback;
}

function showSpinner(show) {
  const node = byId("spinner");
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
    showToast(errorText(error, fallback), "error");
    return;
  }
  console.error(fallback, error);
  showToast(fallback, "error");
}

function showToast(message, type = "info") {
  const container = byId("toastContainer");
  if (!container) {
    console.log(`[${type}] ${message}`);
    return;
  }
  const toast = document.createElement("div");
  toast.className = `toast toast-${type}`;
  const span = document.createElement("span");
  span.textContent = message;
  const close = document.createElement("button");
  close.className = "toast-close";
  close.textContent = "×";
  close.addEventListener("click", () => toast.remove());
  toast.append(span, close);
  container.appendChild(toast);
  setTimeout(() => toast.classList.add("show"), 10);
  setTimeout(() => {
    toast.classList.remove("show");
    setTimeout(() => toast.remove(), 300);
  }, 5000);
}
