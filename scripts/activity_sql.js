/**
 * activity_sql.js: the Activity page (SIMPLIFY_PLAN C13, owner 2026-12-08 "just add the activity screen,
 * really important"). One compact table, filters in one row, newest first, 10/25/50/All.
 *
 * The server (activity.list) decides what each person may see: an admin sees the whole group; a member sees
 * everything on their own account plus group-wide events, never another member's payments. This page only
 * shows what the server returns; the member filter is offered to admins only (the server refuses a member
 * asking for someone else). Amounts are server strings passed to formatCurrency, never added up here.
 * No innerHTML with server data: createElement + textContent only.
 */
import { apiGet, requireSession, listMyGroups, ApiError, redirectToLogin } from "./api.js";
import { hideIfSingleGroup, formatDateTime, isoSortKey, statusPill, emptyState } from "./ui.js?v=20261217";
import { formatCurrency } from "./utils_financial.js";
import { attachColumnHelp } from "./column_help.js";
import { enhanceTable } from "./bn_table_grid.js?v=20261228";

const STATUS = {
  counted: ["Counted", "success"],
  done: ["Done", "success"],
  waiting: ["Waiting for approval", "warning"],
  refused: ["Refused", "danger"],
  reversed: ["Reversed", "danger"],
};

const HELP = {
  When: "When it happened: the approval or refusal time when there is one, otherwise when it was sent or recorded.",
  What: "What happened: a payment, loan, repayment, member joining or leaving, rules change, share-out or group expense.",
  For: "Whose account it is about. Empty for group-wide events such as a rules change.",
  By: "Who did it: the admin who approved or refused it, or the member who sent it.",
  Amount: "The amount on that line, from the group's records. Empty when no money moved.",
  Status: "Counted / Done: in the books. Waiting: sent, not yet approved. Refused or Reversed: not counted.",
};

let groupId = "";
let page = 1;
let perPage = "10";
let total = 0;
let isAdmin = false;
let membersLoadedFor = "";
let requestSeq = 0;

const $ = (id) => document.getElementById(id);

let started = false;

export async function init() {
  // Not in spa-router.js PAGE_CONFIG, and the router sets window.__bnSpa before this module runs, so the page
  // starts itself on DOMContentLoaded (same as group_sheet_sql.js). Idempotent, so it can never run twice.
  if (started) return;
  started = true;
  attachColumnHelp($("activityTable"), HELP);
  // Expand / sort / copy on the lines shown. The page pages them on the server, so the grid does not page.
  enhanceTable($("activityTable"), { label: "Activity", key: "activity", pager: false });
  for (const id of ["activityMember", "activityType", "activityFrom", "activityTo"]) {
    $(id)?.addEventListener("change", () => { page = 1; load(); });
  }
  $("activityPerPage")?.addEventListener("change", (e) => { perPage = e.target.value; page = 1; load(); });
  $("activityPrev")?.addEventListener("click", () => { if (page > 1) { page--; load(); } });
  $("activityNext")?.addEventListener("click", () => { if (page < pageCount()) { page++; load(); } });
  $("activityClear")?.addEventListener("click", () => {
    for (const id of ["activityMember", "activityType", "activityFrom", "activityTo"]) { if ($(id)) $(id).value = ""; }
    page = 1;
    load();
  });
  $("groupSelector")?.addEventListener("change", (e) => {
    groupId = e.target.value;
    if (groupId) sessionStorage.setItem("selectedGroupId", groupId);
    if ($("activityMember")) $("activityMember").value = "";
    page = 1;
    load();
  });

  try {
    await requireSession();
    const groups = await listMyGroups();
    const sel = $("groupSelector");
    sel.replaceChildren();
    for (const g of groups) {
      const o = document.createElement("option");
      o.value = g.groupId;
      o.textContent = g.groupName || "Group";
      sel.appendChild(o);
    }
    const stored = sessionStorage.getItem("selectedGroupId");
    const chosen = groups.find((g) => g.groupId === stored) || groups[0];
    if (!chosen) {
      showEmpty("You are not in a group yet.");
      return;
    }
    groupId = chosen.groupId;
    sel.value = groupId;
    sessionStorage.setItem("selectedGroupId", groupId);
    hideIfSingleGroup(sel, $("activityGroupWrap"));
    await load();
  } catch (error) {
    handleError(error);
  }
}
if (document.readyState === "loading") {
  document.addEventListener("DOMContentLoaded", () => { init(); });
} else {
  init();
}

function pageCount() {
  if (perPage === "all") return 1;
  return Math.max(1, Math.ceil(total / Number(perPage)));
}

/** Load one page of activity for the current filters. Only the newest request may draw. */
async function load() {
  if (!groupId) return;
  const seq = ++requestSeq;
  const params = { groupId, page: String(page), perPage };
  const uid = $("activityMember")?.value || "";
  const type = $("activityType")?.value || "";
  const from = $("activityFrom")?.value || "";
  const to = $("activityTo")?.value || "";
  if (uid) params.uid = uid;
  if (type) params.type = type;
  if (from) params.from = from;
  if (to) params.to = to;
  setBusy(true);
  try {
    const data = await apiGet("activity.list", params);
    if (seq !== requestSeq) return;
    isAdmin = !!data.isAdmin;
    total = Number(data.total) || 0;
    $("activityScopeNote").textContent = isAdmin
      ? "Everything that happened in the group, newest first."
      : "Everything on your own account, plus group news such as rules changes and members joining. Other members' payments are private.";
    if (isAdmin) await loadMembers();
    render(Array.isArray(data.rows) ? data.rows : []);
  } catch (error) {
    if (seq !== requestSeq) return;
    handleError(error);
  } finally {
    if (seq === requestSeq) setBusy(false);
  }
}

/** Admins only: the member filter, filled once per group from members.list. */
async function loadMembers() {
  const wrap = $("activityMemberWrap");
  const sel = $("activityMember");
  if (!wrap || !sel || membersLoadedFor === groupId) return;
  membersLoadedFor = groupId;
  try {
    const data = await apiGet("members.list", { groupId });
    const members = Array.isArray(data && data.members) ? data.members : [];
    const keep = sel.value;
    sel.replaceChildren();
    const all = document.createElement("option");
    all.value = "";
    all.textContent = "Everyone";
    sel.appendChild(all);
    members
      .slice()
      .sort((a, b) => String(a.fullName || "").localeCompare(String(b.fullName || "")))
      .forEach((m) => {
        const o = document.createElement("option");
        o.value = m.uid;
        o.textContent = m.fullName || m.email || "Member";
        sel.appendChild(o);
      });
    sel.value = keep;
    wrap.hidden = false;
  } catch (error) {
    wrap.hidden = true; // the filter is a convenience; the list still works without it
  }
}

function render(rows) {
  const body = $("activityBody");
  const empty = $("activityEmpty");
  body.replaceChildren();
  if (rows.length === 0) {
    const filtered = ["activityMember", "activityType", "activityFrom", "activityTo"].some((id) => $(id)?.value);
    showEmpty(filtered ? "Nothing matches these filters." : "Nothing has happened in this group yet.");
  } else {
    empty.hidden = true;
    $("activityTable").hidden = false;
  }
  for (const r of rows) {
    const tr = document.createElement("tr");
    const cell = (label, text, cls) => {
      const td = document.createElement("td");
      td.dataset.label = label;
      if (cls) td.className = cls;
      if (text instanceof Node) td.appendChild(text); else td.textContent = text;
      tr.appendChild(td);
      return td;
    };
    const when = cell("When", formatDateTime(r.at), "cell-when");
    when.dataset.sort = isoSortKey(r.at);
    cell("What", r.what || "");
    cell("For", r.forName || "Group");
    cell("By", r.byName || "-");
    cell("Amount", r.amount != null ? formatCurrency(r.amount) : "-", "cell-right");
    const [label, tone] = STATUS[r.status] || [r.status || "", ""];
    cell("Status", statusPill(label, tone));
    body.appendChild(tr);
  }
  renderPager(rows.length);
}

function renderPager(shown) {
  const pages = pageCount();
  if (page > pages) page = pages;
  const start = total === 0 ? 0 : perPage === "all" ? 1 : (page - 1) * Number(perPage) + 1;
  const end = total === 0 ? 0 : start + shown - 1;
  $("activityCount").textContent = total === 0
    ? ""
    : `${start}-${end} of ${total} line${total === 1 ? "" : "s"}${pages > 1 ? ` · page ${page} of ${pages}` : ""}`;
  $("activityPrev").disabled = page <= 1;
  $("activityNext").disabled = page >= pages;
  $("activityPrev").hidden = pages <= 1;
  $("activityNext").hidden = pages <= 1;
}

function showEmpty(text) {
  const empty = $("activityEmpty");
  $("activityTable").hidden = true;
  empty.replaceChildren(emptyState({ title: text }));
  empty.hidden = false;
  total = 0;
  renderPager(0);
}

function setBusy(on) {
  $("activityTable")?.setAttribute("aria-busy", on ? "true" : "false");
}

function handleError(error) {
  if (error instanceof ApiError && error.status === 401) {
    redirectToLogin();
    return;
  }
  showEmpty(error && error.message ? `Could not load activity: ${error.message}` : "Could not load activity.");
}
