/**
 * group_sheet_sql.js - admin "Sheet view" (SHEETS_PLAN task 10).
 *
 * Two tabs over one group:
 *   Contributions  GET sheet.contributions?groupId&year -> grid (scripts/sheet_grid.js)
 *                  POST sheet.saveContributions {groupId, mode validate|save, idempotencyKey,
 *                  paymentMethod, notes?, changes[{uid, paymentType, year, month, amount}]}
 *   Members        GET sheet.members?groupId -> grid of contact fields
 *                  POST sheet.saveMembers {groupId, mode, idempotencyKey, changes[{uid, field, value}]}
 *
 * Rules this file keeps (SHEETS_PLAN D2, D3, D7, D12):
 *   - NO money maths. Every figure and total shown comes from the server as a string; amounts typed
 *     or pasted are only checked and normalised by parseAmountText and sent as strings.
 *   - A cell means "money received now", ADDED to what is there. A saved row for another member
 *     counts at once; the admin's own row waits for another admin (C2). Each result row says which,
 *     from the server's approvalStatus.
 *   - "Review changes" runs mode=validate (the server rolls it back) and shows exactly what a save
 *     would do. The idempotency key is made when Review opens and reused by every Confirm retry, so
 *     a retry after a lost response never records twice (the server answers replayed:true).
 *   - Success is `saved === true` in the body, never the HTTP status (a refusal is a 200).
 *   - DOM is built with createElement/textContent only.
 *   - The server gates every call (require_role); the "Admins only" notice is UX.
 *
 * Bootstrap: this page is NOT in spa-router.js PAGE_CONFIG, and the router sets window.__bnSpa
 * before this module runs, so the usual guarded `if (!window.__bnSpa)` bootstrap would never start
 * it. init() therefore runs on DOMContentLoaded unconditionally and is idempotent (`started`), so
 * adding the page to PAGE_CONFIG later cannot run it twice.
 */

import {apiGet, apiPost, requireSession, listMyGroups, ApiError, redirectToLogin} from "./api.js";
import {createSheetGrid, parseAmountText} from "./sheet_grid.js?v=20261234";
import {hideIfSingleGroup} from "./ui.js?v=20261231";
import {stampWords} from "./breakdown_data.js?v=20261228";

const ADMIN_ROLES = ["admin", "senior_admin", "treasurer"];
const MEMBER_FIELDS = [
  {key: "phone", label: "Phone", type: "phone", help: "The member's phone number in this group: 9 to 15 digits, may start with +."},
  {key: "whatsappNumber", label: "WhatsApp", type: "phone", help: "The member's WhatsApp number in this group: 9 to 15 digits, may start with +."},
  {key: "nextOfKinName", label: "Next of kin", help: "Name of the person to contact for this member. Stored on the person, so it shows in all their groups."},
  {key: "nextOfKinPhone", label: "Next of kin phone", type: "phone", help: "Phone number of the next of kin: 9 to 15 digits, may start with +. Stored on the person."},
  {key: "nextOfKinRelationship", label: "Relationship", help: "How the next of kin is related to the member, e.g. Spouse (up to 100 characters). Stored on the person."},
];
const SHORT_LOCK_TEXT = {
  member_not_active: "Inactive",
  not_configured: "No amount set",
  out_of_cycle: "Not owed",
};

let started = false;
let groups = [];
let groupId = "";
let year = new Date().getFullYear();
let activeTab = "contrib";

/** Per-tab state: the grid, the open review, and the in-flight flag. */
const C = {grid: null, colSig: "", data: null, review: null, saving: false, names: new Map()};
const M = {grid: null, data: null, loadedFor: "", review: null, saving: false, names: new Map()};

const $ = (id) => document.getElementById(id);

// ---------------------------------------------------------------------------------------------
// Small helpers (no money maths: strings only)
// ---------------------------------------------------------------------------------------------

/** "1234567.50" -> "1,234,567.50" by string grouping; never converts to a number. */
function fmtMoney(s) {
  const str = s == null ? "" : String(s);
  const m = /^(-?)(\d+)(\.\d+)?$/.exec(str);
  if (!m) return str;
  return m[1] + m[2].replace(/\B(?=(\d{3})+(?!\d))/g, ",") + (m[3] || "");
}

function el(tag, cls, text) {
  const n = document.createElement(tag);
  if (cls) n.className = cls;
  if (text != null) n.textContent = String(text);
  return n;
}

/** A small "?" button; click shows its text under it. */
function helpMark(text) {
  const wrap = el("span", "gs-helpwrap");
  const b = el("button", "gs-help", "?");
  b.type = "button";
  b.title = text;
  b.setAttribute("aria-label", "Help: " + text);
  b.setAttribute("aria-expanded", "false");
  const tip = el("span", "gs-tip hidden", text);
  b.addEventListener("click", () => {
    const open = tip.classList.toggle("hidden") === false;
    b.setAttribute("aria-expanded", open ? "true" : "false");
  });
  wrap.append(b, tip);
  return wrap;
}

/** The label of the button that starts a save on that tab. */
function reviewBtnLabel(st) {
  return st === C ? "Save payments" : "Review changes";
}

function say(node, msg, bad) {
  if (!node) return;
  node.textContent = msg || "";
  node.classList.toggle("gs-bad", !!bad);
}

function newKey() {
  if (window.crypto && typeof window.crypto.randomUUID === "function") return window.crypto.randomUUID();
  throw new Error("This browser cannot make a save key (crypto.randomUUID). Use an up-to-date browser over HTTPS.");
}

function showAdminsOnly() {
  $("gsAdminsOnly")?.classList.remove("hidden");
  $("gsMain")?.classList.add("hidden");
  say($("gsPageStatus"), "");
}

/** Shared handling for a failed load. Returns true when it fully handled the error. */
function handleLoadError(error, statusNode, fallback) {
  if (error instanceof ApiError) {
    if (error.status === 401) { redirectToLogin(); return true; }
    if (error.status === 403) { showAdminsOnly(); return true; }
    say(statusNode, error.message || fallback, true);
    return true;
  }
  console.error(fallback, error);
  say(statusNode, fallback, true);
  return true;
}

function periodLabel(paymentType, month, y) {
  if (paymentType === "seed_money") return "Seed money";
  if (paymentType === "service_fee") return "Service fee " + y;
  return (month || "") + " " + y;
}

function hasUnsaved() {
  return (C.grid && C.grid.getChanges().length > 0) || (M.grid && M.grid.getChanges().length > 0)
    || !!(C.review && !C.review.done) || !!(M.review && !M.review.done);
}

// ---------------------------------------------------------------------------------------------
// Boot
// ---------------------------------------------------------------------------------------------

export async function init() {
  if (started) return;
  started = true;
  wire();

  try {
    await requireSession(); // redirects to login on 401
  } catch (error) {
    handleLoadError(error, $("gsPageStatus"), "Could not verify your session.");
    return;
  }

  try {
    const mine = await listMyGroups();
    groups = mine.filter((g) => ADMIN_ROLES.includes(g.myRole));
  } catch (error) {
    handleLoadError(error, $("gsPageStatus"), "Could not load your groups.");
    return;
  }
  if (groups.length === 0) { showAdminsOnly(); return; }

  const sel = $("groupSelector");
  sel.replaceChildren();
  groups.forEach((g) => {
    const o = el("option", null, g.groupName || g.name || "Unnamed group");
    o.value = g.groupId || g.id;
    sel.appendChild(o);
  });
  const stored = sessionStorage.getItem("selectedGroupId") || localStorage.getItem("selectedGroupId");
  const match = groups.find((g) => (g.groupId || g.id) === stored);
  groupId = (match || groups[0]).groupId || (match || groups[0]).id;
  sel.value = groupId;
  hideIfSingleGroup(sel, $("gsGroupField"));
  sessionStorage.setItem("selectedGroupId", groupId);

  const ysel = $("gsYear");
  ysel.replaceChildren();
  const thisYear = new Date().getFullYear();
  for (let y = thisYear + 2; y >= thisYear - 8; y--) {
    const o = el("option", null, String(y));
    o.value = String(y);
    ysel.appendChild(o);
  }
  year = thisYear;
  ysel.value = String(year);

  $("gsMain").classList.remove("hidden");
  say($("gsPageStatus"), "");
  await loadContributions();
}

if (document.readyState === "loading") {
  document.addEventListener("DOMContentLoaded", () => { init(); });
} else {
  init();
}

function wire() {
  $("groupSelector")?.addEventListener("change", async (e) => {
    const next = e.target.value;
    if (next === groupId) return;
    if (hasUnsaved()) {
      e.target.value = groupId;
      say($("gsPageStatus"), "Save or undo your changes (and close any open review) before switching group.", true);
      return;
    }
    groupId = next;
    sessionStorage.setItem("selectedGroupId", groupId);
    say($("gsPageStatus"), "");
    M.loadedFor = "";
    if (activeTab === "contrib") await loadContributions(); else await loadMembers();
  });

  $("gsYear")?.addEventListener("change", async (e) => {
    const next = Number.parseInt(e.target.value, 10);
    if (next === year) return;
    if ((C.grid && C.grid.getChanges().length > 0) || (C.review && !C.review.done)) {
      e.target.value = String(year);
      say($("gsContribStatus"), "Save or undo your changes (and close any open review) before switching year.", true);
      return;
    }
    year = next;
    closeReview(C, $("gsReview"));
    await loadContributions();
  });

  document.querySelectorAll(".gs-tab").forEach((t) => {
    t.addEventListener("click", () => selectTab(t.dataset.tab));
    t.addEventListener("keydown", (e) => {
      if (e.key === "ArrowRight" || e.key === "ArrowLeft") {
        e.preventDefault();
        const other = t.dataset.tab === "contrib" ? "members" : "contrib";
        selectTab(other);
        document.querySelector(`.gs-tab[data-tab="${other}"]`)?.focus();
      }
    });
  });

  $("gsReviewBtn")?.addEventListener("click", () => reviewContributions());
  $("gsMembersReviewBtn")?.addEventListener("click", () => reviewMembers());
}

async function selectTab(tab) {
  if (tab !== "contrib" && tab !== "members") return;
  activeTab = tab;
  document.querySelectorAll(".gs-tab").forEach((t) => {
    const on = t.dataset.tab === tab;
    t.setAttribute("aria-selected", on ? "true" : "false");
    t.tabIndex = on ? 0 : -1;
  });
  $("gsPanelContrib").classList.toggle("hidden", tab !== "contrib");
  $("gsPanelMembers").classList.toggle("hidden", tab !== "members");
  $("gsYearField").classList.toggle("hidden", tab !== "contrib");
  if (tab === "members" && M.loadedFor !== groupId) await loadMembers();
  if (tab === "contrib" && (!C.data || C.data.groupId !== groupId)) await loadContributions();
}

// ---------------------------------------------------------------------------------------------
// Contributions tab
// ---------------------------------------------------------------------------------------------

function columnHelp(col) {
  if (col.paymentType === "seed_money") {
    return "Seed money: owed once, ever. Shows approved seed money from every year against the group's seed amount. Type the amount received now; it is added.";
  }
  if (col.paymentType === "service_fee") {
    return "Service fee for the selected year, when the group charges one. Type the amount received now; it is added.";
  }
  return "Monthly contribution for " + col.month + " of the selected year. Months outside the group's cycle are locked; months not started yet are recorded as advance payments.";
}

/** Text + colour class for a saved (unchanged) cell. The words always carry the meaning. */
function statusView(cell, lockLabels) {
  const label = cell.lockReason ? (lockLabels[cell.lockReason] || "") : "";
  if (cell.lockReason === "paid") {
    return {text: "Paid " + fmtMoney(cell.verified), className: "gs-c-paid", title: label};
  }
  if (cell.lockReason === "pending") {
    return {text: "Pending " + fmtMoney(cell.pending), className: "gs-c-pending", title: label + " (awaiting approval in Payments)"};
  }
  if (cell.lockReason && SHORT_LOCK_TEXT[cell.lockReason]) {
    return {text: SHORT_LOCK_TEXT[cell.lockReason], className: "gs-c-off", title: label};
  }
  if (cell.lockReason) return {text: label || "Locked", className: "gs-c-off", title: label};
  // Editable cell.
  if (cell.verified !== "0.00") {
    return {text: "Paid " + fmtMoney(cell.verified) + " of " + fmtMoney(cell.due), className: "gs-c-part",
      title: "Part paid. Owes " + fmtMoney(cell.arrears) + "."};
  }
  if (cell.counts) {
    return {text: "Owes " + fmtMoney(cell.arrears), className: "gs-c-owed", title: "Nothing paid yet. Due " + fmtMoney(cell.due) + "."};
  }
  return {text: "Due " + fmtMoney(cell.due), className: "gs-c-off",
    title: cell.advance ? "Not due yet; money entered now is an advance payment." : "Not owed yet."};
}

async function loadContributions() {
  const status = $("gsContribStatus");
  if (!groupId) return;
  say(status, "Loading contributions...");
  let data;
  try {
    data = await apiGet("sheet.contributions", {groupId, year});
  } catch (error) {
    handleLoadError(error, status, "Could not load the contributions sheet.");
    return;
  }
  C.data = data;
  C.names = new Map((data.rows || []).map((r) => [r.uid, r.fullName]));
  renderFigures(data);
  renderContribGrid(data);
  renderPendingList(data);
  say(status, (data.rows || []).length === 0 ? "This group has no members yet." : "");
}

function renderFigures(data) {
  const box = $("gsFigures");
  box.replaceChildren();
  const g = data.grandTotals || {};
  const items = [
    ["Waiting for approval", g.pending, "Money recorded but not yet approved or rejected in Payments, for " + data.year + ". Server total."],
    ["Still owed", g.arrears, "What members should have paid so far in " + data.year + " (seed money, months of the cycle that have started, and the service fee when charged) minus approved money, per cell, never below zero, all members. Server total."],
  ];
  items.forEach(([label, value, help]) => {
    const card = el("div", "gs-figure");
    const lab = el("div", "gs-figure-label", label);
    lab.appendChild(helpMark(help));
    card.append(lab, el("div", "gs-figure-value", "MWK " + fmtMoney(value == null ? "0.00" : value)));
    box.appendChild(card);
  });
  const foot = $("gsContribFootnote");
  foot.replaceChildren(document.createTextNode("Bottom row: approved money per column (server totals)."));
  foot.appendChild(helpMark("The Total row adds up approved (verified) money in each column for " + data.year + ", computed on the server. Pending claims are not in it."));
}

function renderContribGrid(data) {
  const cols = data.columns || [];
  const lockLabels = data.lockReasons || {};
  const sig = cols.map((c) => c.key).join("|");
  const columns = [{key: "name", label: "Member", type: "text", width: 150,
    help: "Every member of the group. Inactive members are shown but their cells are locked."}]
    .concat(cols.map((c) => ({key: c.key, label: c.label, type: "amount", width: 130, help: columnHelp(c),
      paymentType: c.paymentType, month: c.month})));
  const rows = (data.rows || []).map((r) => {
    const values = {name: r.fullName};
    cols.forEach((c) => { values[c.key] = ""; });
    return {id: r.uid, values, cells: r.cells || {}, status: r.status, fullName: r.fullName,
      total: fmtMoney(r.totals ? r.totals.verified : "0.00"),
      // STORY_PLAN S1: server flags (overdue > 0; top 3 this cycle over the whole group).
      flags: {behind: r.behind === true, topBorrower: r.topBorrower === true, topInterest: r.topInterest === true},
      overdue: r.overdue || "0.00", borrowed: r.borrowedThisCycle || "0.00", interest: r.interestPaidThisCycle || "0.00"};
  });
  const totals = {label: "Total (approved)", values: {}, grand: fmtMoney(data.grandTotals ? data.grandTotals.verified : "0.00")};
  cols.forEach((c) => { totals.values[c.key] = fmtMoney(data.columnTotals && data.columnTotals[c.key] ? data.columnTotals[c.key].verified : "0.00"); });

  if (!C.grid || C.colSig !== sig) {
    if (C.grid) C.grid.destroy();
    C.colSig = sig;
    C.columns = columns;
    C.grid = createSheetGrid($("gsContribGrid"), {
      columns,
      rows,
      totals,
      totalColumnLabel: "Paid in year",
      totalColumnHelp: "Approved money this member has paid for the selected year (seed money counts every year). Server total; pending claims are not in it.",
      isEditable: (row, col) => col.key !== "name" && !!row.cells[col.key] && row.cells[col.key].editable === true,
      cellView: (row, col, value) => {
        if (col.key === "name") {
          const base = row.fullName + (row.status !== "active" ? " (inactive)" : "");
          const words = stampWords(row.flags || {});
          if (!words.length) return {text: base};
          // STORY_PLAN S1: the stamps as words (this grid's cells take text); the title says what they rest on.
          return {text: base + " · " + words.join(" · "), className: "gs-stamped",
            title: "Overdue: " + fmtMoney(row.overdue) + " · Borrowed this cycle: " + fmtMoney(row.borrowed)
              + " · Interest paid this cycle: " + fmtMoney(row.interest)};
        }
        const cell = row.cells[col.key];
        if (!cell) return {text: ""};
        if (value !== "") {
          return {text: "+" + fmtMoney(value) + " new", className: "gs-c-new",
            title: "Not saved yet. Adds " + fmtMoney(value) + " to what is recorded when you save."};
        }
        return statusView(cell, lockLabels);
      },
      onChange: (n) => onGridChange(C, $("gsReviewBtn"), $("gsReview"), n),
    });
  } else {
    C.grid.setRows(rows);
    C.grid.setTotals(totals);
  }
  $("gsReviewBtn").disabled = C.grid.getChanges().length === 0;
}

function renderPendingList(data) {
  const box = $("gsPendingList");
  box.replaceChildren();
  const items = [];
  (data.rows || []).forEach((r) => {
    (data.columns || []).forEach((c) => {
      const cell = r.cells && r.cells[c.key];
      if (cell && cell.pendingPaymentId) items.push({r, c, cell});
    });
  });
  if (items.length === 0) { box.classList.add("hidden"); return; }
  const h = el("h3", null, "Waiting for approval (" + items.length + ")");
  h.appendChild(helpMark("Cells with a claim awaiting approval are locked. Approve or reject each one in Payments; corrections also go through Payments, never through this sheet."));
  const ul = el("ul");
  items.forEach(({r, c, cell}) => {
    const li = el("li");
    li.appendChild(document.createTextNode(r.fullName + " - " + periodLabel(c.paymentType, c.month, data.year)
      + ": pending MWK " + fmtMoney(cell.pending) + ". "));
    const a = el("a", null, "Approve or reject in Payments");
    const q = new URLSearchParams({groupId: data.groupId, tab: "pending", paymentId: String(cell.pendingPaymentId)});
    a.href = "manage_payments.html?" + q.toString();
    a.dataset.paymentId = String(cell.pendingPaymentId);
    li.appendChild(a);
    ul.appendChild(li);
  });
  box.append(h, ul);
  box.classList.remove("hidden");
}

/** The save payload for the current grid edits, or {error}. Amounts are parseAmountText strings. */
function buildContribPayload() {
  const changes = [];
  const colByKey = new Map((C.columns || []).map((c) => [c.key, c]));
  for (const ch of C.grid.getChanges()) {
    const col = colByKey.get(ch.colKey);
    if (!col || col.key === "name") continue;
    const p = parseAmountText(ch.value);
    if (!p.ok) return {error: (C.names.get(ch.rowId) || "A member") + ", " + col.label + ": " + p.error};
    changes.push({uid: ch.rowId, paymentType: col.paymentType, year: C.data.year,
      month: col.paymentType === "monthly_contribution" ? col.month : null, amount: p.value});
  }
  if (changes.length === 0) return {error: "There are no changes to review."};
  const method = $("gsMethod").value;
  if (!method) return {error: "Choose the payment method first.", focus: $("gsMethod")};
  const payload = {groupId, paymentMethod: method, changes};
  const notes = $("gsNote").value.trim();
  if (notes) payload.notes = notes;
  return {payload};
}

function describeContribRow(row, y) {
  const name = C.names.get(row.uid) || "Unknown member";
  const out = {title: name + " - " + periodLabel(row.paymentType, row.month, row.year || y), lines: []};
  if (row.status === "refused") {
    out.lines.push({text: "Refused: " + (row.reason || "not accepted"), bad: true});
  } else if (row.effect) {
    const e = row.effect;
    out.lines.push({text: "Verified " + fmtMoney(e.verified) + " + adding " + fmtMoney(e.adding) + " = "
      + fmtMoney(e.newPendingTotal) + " of due " + fmtMoney(e.due) + "."});
    // C2: the server's approvalStatus for this row. On the sheet a waiting row is always the admin's own.
    const waits = row.approvalStatus === "pending";
    out.lines.push({text: row.status === "saved"
      ? (waits ? "Saved. Waiting for another admin." : "Saved. Counted.")
      : (waits ? "Ready to save. Will wait for another admin." : "Ready to save. Will count at once."),
      good: row.status === "saved"});
  }
  return out;
}

function contribTotalsText(res) {
  const t = res.totals || {};
  return (t.count || 0) + " change(s): " + (t.ok || 0) + " accepted, " + (t.refused || 0) + " refused. Adding MWK "
    + fmtMoney(t.adding || "0.00") + " in total (server figure).";
}

/** "Saved 6: 5 counted, 1 waiting for another admin." from each row's server approvalStatus (C2). */
function contribSavedText(res) {
  const rows = res.rows || [];
  const waiting = rows.filter((r) => r.approvalStatus === "pending").length;
  const counted = rows.filter((r) => r.approvalStatus === "approved" || r.approvalStatus === "completed").length;
  const parts = [];
  if (counted > 0 || waiting === 0) parts.push(counted + " counted");
  if (waiting > 0) parts.push(waiting + " waiting for another admin");
  return "Saved " + ((res.totals && res.totals.count) || rows.length) + ": " + parts.join(", ") + ".";
}

function reviewContributions() {
  return openReview(C, {
    action: "sheet.saveContributions",
    reviewEl: $("gsReview"),
    statusEl: $("gsContribStatus"),
    reviewBtn: $("gsReviewBtn"),
    lockEls: [$("gsMethod"), $("gsNote"), $("gsYear")],
    build: buildContribPayload,
    describe: (row) => describeContribRow(row, C.data ? C.data.year : year),
    totalsText: contribTotalsText,
    totalsHelp: "Counts and the amount being added come from the server's check of these exact changes. Nothing is written until you confirm, and then only if every row is accepted.",
    savedText: (res) => res.replayed
      ? "This save had already gone through; nothing was recorded twice."
      : contribSavedText(res),
    reload: async () => { $("gsNote").value = ""; await loadContributions(); },
  });
}

// ---------------------------------------------------------------------------------------------
// Members tab
// ---------------------------------------------------------------------------------------------

async function loadMembers() {
  const status = $("gsMembersStatus");
  if (!groupId) return;
  say(status, "Loading members...");
  let data;
  try {
    data = await apiGet("sheet.members", {groupId});
  } catch (error) {
    handleLoadError(error, status, "Could not load the members sheet.");
    return;
  }
  M.data = data;
  M.loadedFor = groupId;
  M.names = new Map((data.rows || []).map((r) => [r.uid, r.fullName]));
  const rows = (data.rows || []).map((r) => {
    const values = {name: r.fullName};
    MEMBER_FIELDS.forEach((f) => { values[f.key] = r[f.key] == null ? "" : String(r[f.key]); });
    return {id: r.uid, values, fullName: r.fullName};
  });
  if (!M.grid) {
    const columns = [{key: "name", label: "Member", type: "text", width: 150, help: "Every member of the group. Names are changed in Members, not here."}]
      .concat(MEMBER_FIELDS.map((f) => ({key: f.key, label: f.label, type: f.type || "text", width: 150, help: f.help})));
    M.grid = createSheetGrid($("gsMembersGrid"), {
      columns,
      rows,
      isEditable: (row, col) => col.key !== "name",
      cellView: (row, col, value) => (col.key === "name" ? {text: row.fullName}
        : (value === "" ? {text: "", title: "Empty"} : {text: value})),
      onChange: (n) => onGridChange(M, $("gsMembersReviewBtn"), $("gsMembersReview"), n),
    });
  } else {
    M.grid.setRows(rows);
  }
  $("gsMembersReviewBtn").disabled = M.grid.getChanges().length === 0;
  say(status, rows.length === 0 ? "This group has no members yet." : "");
}

function fieldLabel(key) {
  const f = MEMBER_FIELDS.find((x) => x.key === key);
  return f ? f.label : key;
}

function buildMembersPayload() {
  const changes = M.grid.getChanges()
    .filter((ch) => ch.colKey !== "name")
    .map((ch) => ({uid: ch.rowId, field: ch.colKey, value: ch.value === "" ? null : ch.value}));
  if (changes.length === 0) return {error: "There are no changes to review."};
  return {payload: {groupId, changes}};
}

function describeMembersRow(row) {
  const name = M.names.get(row.uid) || "Unknown member";
  const show = (v) => (v == null || v === "" ? "(empty)" : "\"" + v + "\"");
  const out = {title: name + " - " + fieldLabel(row.field), lines: []};
  if (row.status === "refused") {
    out.lines.push({text: "Refused: " + (row.reason || "not accepted"), bad: true});
  } else {
    out.lines.push({text: show(row.before) + " becomes " + show(row.after) + "."});
    out.lines.push({text: row.status === "saved" ? "Saved." : "Ready to save.", good: row.status === "saved"});
  }
  return out;
}

function reviewMembers() {
  return openReview(M, {
    action: "sheet.saveMembers",
    reviewEl: $("gsMembersReview"),
    statusEl: $("gsMembersStatus"),
    reviewBtn: $("gsMembersReviewBtn"),
    lockEls: [],
    build: buildMembersPayload,
    describe: describeMembersRow,
    totalsText: (res) => {
      const t = res.totals || {};
      return (t.count || 0) + " change(s): " + (t.ok || 0) + " accepted, " + (t.refused || 0) + " refused (server check).";
    },
    totalsHelp: "Counts come from the server's check of these exact changes. Nothing is written until you confirm, and then only if every row is accepted.",
    savedText: (res) => res.replayed
      ? "This save had already gone through; nothing was changed twice."
      : "Saved " + ((res.totals && res.totals.count) || 0) + " change(s).",
    reload: () => loadMembers(),
  });
}

// ---------------------------------------------------------------------------------------------
// Review -> Confirm (shared by both tabs)
// ---------------------------------------------------------------------------------------------

function onGridChange(st, reviewBtn, reviewEl, n) {
  if (reviewBtn) reviewBtn.disabled = n === 0 || (!!st.review && !st.review.done);
  // An edit after Review makes that review stale: it no longer describes what Confirm would save.
  if (st.review && !st.review.done && !st.saving) {
    st.review.stale = true;
    const msg = reviewEl.querySelector(".gs-review-msg");
    say(msg, "The sheet changed after this review. Close it and press " + reviewBtnLabel(st) + " again.", true);
    const btn = reviewEl.querySelector(".gs-confirm");
    if (btn) btn.disabled = true;
  }
}

function closeReview(st, reviewEl, opts) {
  if (st.saving) return;
  st.review = null;
  if (reviewEl) { reviewEl.replaceChildren(); reviewEl.classList.add("hidden"); }
  if (opts) {
    opts.lockEls.forEach((e) => { if (e) e.disabled = false; });
    opts.reviewBtn.disabled = !st.grid || st.grid.getChanges().length === 0;
  } else {
    [$("gsMethod"), $("gsNote"), $("gsYear")].forEach((e) => { if (e && st === C) e.disabled = false; });
  }
}

async function openReview(st, opts) {
  if (st.saving || !st.grid) return;
  const built = opts.build();
  if (built.error) {
    say(opts.statusEl, built.error, true);
    if (built.focus) built.focus.focus();
    return;
  }
  let key;
  try {
    key = newKey();
  } catch (e) {
    say(opts.statusEl, e.message, true);
    return;
  }
  say(opts.statusEl, "");
  // The key is made ONCE here and reused by every Confirm retry of this review.
  st.review = {key, payload: built.payload, sig: JSON.stringify(built.payload), done: false, stale: false};
  const review = st.review;
  opts.lockEls.forEach((e) => { if (e) e.disabled = true; });
  opts.reviewBtn.disabled = true;

  const box = opts.reviewEl;
  box.replaceChildren(el("h3", null, "Checking these changes..."));
  box.classList.remove("hidden");

  let res;
  try {
    res = await apiPost(opts.action, Object.assign({}, review.payload, {mode: "validate", idempotencyKey: review.key}));
  } catch (error) {
    if (error instanceof ApiError && error.status === 401) { redirectToLogin(); return; }
    if (error instanceof ApiError && error.status === 403) { showAdminsOnly(); return; }
    if (st.review !== review) return;
    renderReview(st, opts, null, "error", error && error.message ? error.message : "The check failed. Try again.");
    return;
  }
  if (st.review !== review) return;
  renderReview(st, opts, res, "validate");
}

/** Draws the review / result panel. mode: validate | save | error. */
function renderReview(st, opts, res, mode, errorText) {
  const box = opts.reviewEl;
  const review = st.review;
  box.replaceChildren();
  let heading = "Review: nothing is saved yet";
  if (mode === "save") heading = res && res.saved === true ? "Saved" : "Not saved";
  if (mode === "error") heading = "Could not check these changes";
  box.appendChild(el("h3", null, heading));

  const msg = el("p", "gs-status gs-review-msg");
  msg.setAttribute("role", "status");

  if (res) {
    const tot = el("p", "gs-review-totals", opts.totalsText(res));
    tot.appendChild(helpMark(opts.totalsHelp));
    box.appendChild(tot);
    const ol = el("ol", "gs-review-list");
    (res.rows || []).forEach((row) => {
      const d = opts.describe(row);
      const li = el("li");
      li.dataset.status = row.status || "";
      li.appendChild(el("div", "gs-row-title", d.title));
      d.lines.forEach((ln) => li.appendChild(el("div", ln.bad ? "gs-bad" : (ln.good ? "gs-good" : null), ln.text)));
      ol.appendChild(li);
    });
    box.appendChild(ol);
  }
  box.appendChild(msg);

  const actions = el("div", "gs-review-actions");
  const refused = res && res.totals ? (res.totals.refused || 0) : 0;
  const done = mode === "save" && res && res.saved === true;
  if (!done) {
    const confirmBtn = el("button", "gs-btn gs-confirm", "Confirm save");
    confirmBtn.type = "button";
    confirmBtn.disabled = mode === "error" || refused > 0 || !review || review.stale;
    confirmBtn.addEventListener("click", () => confirmSave(st, opts, confirmBtn, msg));
    actions.appendChild(confirmBtn);
  }
  const closeBtn = el("button", "gs-btn gs-btn-plain gs-review-close", done ? "Close" : "Cancel");
  closeBtn.type = "button";
  closeBtn.addEventListener("click", () => closeReview(st, box, opts));
  actions.appendChild(closeBtn);
  box.appendChild(actions);

  if (mode === "error") say(msg, errorText, true);
  else if (refused > 0) say(msg, "Some rows are refused, so nothing can be saved. Undo or fix them, then review again.", true);
  else if (review && review.stale) say(msg, "The sheet changed after this review. Close it and press " + reviewBtnLabel(st) + " again.", true);
  box.classList.remove("hidden");
  return msg;
}

async function confirmSave(st, opts, btn, msg) {
  const review = st.review;
  if (!review || review.done || st.saving) return;
  // Synchronous guard before any await: a double click cannot send twice.
  st.saving = true;
  btn.disabled = true;
  const closeBtn = opts.reviewEl.querySelector(".gs-review-close");
  if (closeBtn) closeBtn.disabled = true;

  const current = opts.build();
  if (review.stale || !current.payload || JSON.stringify(current.payload) !== review.sig) {
    st.saving = false;
    review.stale = true;
    if (closeBtn) closeBtn.disabled = false;
    say(msg, "The sheet changed after this review. Close it and press " + reviewBtnLabel(st) + " again.", true);
    return;
  }

  say(msg, "Saving...");
  let res;
  try {
    res = await apiPost(opts.action, Object.assign({}, review.payload, {mode: "save", idempotencyKey: review.key}));
  } catch (error) {
    st.saving = false;
    if (closeBtn) closeBtn.disabled = false;
    if (error instanceof ApiError && error.status === 401) { redirectToLogin(); return; }
    if (error instanceof ApiError && error.status === 403) { showAdminsOnly(); return; }
    if (error instanceof ApiError && error.status === 409) {
      say(msg, (error.message || "This save key was already used.") + " Cancel and press " + reviewBtnLabel(st) + " to start again.", true);
      return;
    }
    if (error instanceof ApiError && error.status > 0 && error.status < 500) {
      say(msg, error.message || "The save was refused.", true);
      btn.disabled = false;
      return;
    }
    // Lost response or server error: the save may or may not have gone through. Retrying is safe
    // because the same key is sent again; the server answers with the stored result.
    say(msg, "The save did not finish. Press Confirm save again: it is safe, nothing is recorded twice.", true);
    btn.disabled = false;
    return;
  }

  if (res && res.saved === true) {
    review.done = true;
    st.saving = false;
    const resultMsg = renderReview(st, opts, res, "save");
    say(resultMsg, opts.savedText(res));
    resultMsg.classList.add("gs-good");
    opts.lockEls.forEach((e) => { if (e) e.disabled = false; });
    await opts.reload();
    say(resultMsg, opts.savedText(res) + " The sheet has been reloaded.");
    return;
  }

  // saved:false - nothing written; show every row's reason.
  st.saving = false;
  const failMsg = renderReview(st, opts, res, "save");
  if (!(res && res.totals && res.totals.refused > 0)) say(failMsg, "Nothing was saved.", true);
}
