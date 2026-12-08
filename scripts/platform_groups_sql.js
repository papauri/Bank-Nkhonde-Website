/**
 * platform_groups_sql.js — the platform owner's list of every group
 * (LAUNCH_PLAN P3-9).
 *
 * API (api/handlers/platform.php, every call re-checks users.isPlatformAdmin
 * on the server; a non-platform-admin gets HTTP 403 and its plain message is
 * shown here as-is):
 *   - platform.groups          GET   -> {groups: [...], today}
 *   - platform.setSubscription POST  {groupId, extendDays | paidUntil |
 *                                     subscriptionStatus}
 *   - platform.licence         GET   -> licence status (only `status` is shown)
 *
 * No subscription maths here: the state, days left and dates all come from the
 * server. The page only lists, filters, paginates and sends the owner's choice.
 *
 * There is no session/profile field that says "this user is a platform admin",
 * so the sidebar has no link to this page; it is opened by its URL.
 *
 * No data-bearing innerHTML: every value goes through createElement +
 * textContent.
 */

import {apiGet, apiPost, requireSession, ApiError} from "./api.js";
import {enhanceTable} from "./bn_table_grid.js?v=20261218";

// Column headings and what each "?" says (what it counts, from where, for
// which period).
const COLUMNS = [
  {
    key: "group",
    label: "Group",
    help: "The group's name. One row per group on this platform, newest first. Source: the group's record.",
  },
  {
    key: "chair",
    label: "Chair",
    help: "The person who created the group, with their email. Source: the account that set the group up.",
  },
  {
    key: "members",
    label: "Members",
    help: "Active members in the group right now. Source: the group's member list; people who left or were removed are not counted.",
  },
  {
    key: "state",
    label: "State",
    help: "Worked out by the server for today from the trial end date, the paid-until date and any suspension. Lapsed and suspended groups are read-only: members can still view and export.",
  },
  {
    key: "trial",
    label: "Trial ends",
    help: "Last day of the group's free trial, from the group's record. Shows Not set when the group has no trial date.",
  },
  {
    key: "paid",
    label: "Paid until",
    help: "Last day the group is paid up to. Set by you with Extend 30 days or Set paid until. Shows Not set when nothing has been paid.",
  },
  {
    key: "created",
    label: "Created",
    help: "The date the group was created. Source: the group's record.",
  },
  {
    key: "actions",
    label: "Actions",
    help: "Changes to the group's subscription. Each one asks you to confirm and takes effect straight away.",
  },
];

const STATE_LABELS = {
  trial: "Trial",
  active: "Active",
  lapsed: "Lapsed",
  suspended: "Suspended",
  exempt: "Exempt",
  unmanaged: "No subscription set",
};

const STATE_BADGES = {
  trial: "badge-info",
  active: "badge-success",
  lapsed: "badge-danger",
  suspended: "badge-danger",
  exempt: "badge-neutral",
  unmanaged: "badge-neutral",
};

const LICENCE_LABELS = {
  unconfigured: "Not set up (licensing is off)",
  active: "Active",
  grace: "In grace period",
};

let allGroups = [];
let activeFilter = "all";
let page = 1;
let pageSize = 10; // 0 means All

const $ = (id) => document.getElementById(id);

function el(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined && text !== null) node.textContent = text;
  return node;
}

/** "2027-01-02" or "2027-01-02 10:00:00" -> "2 Jan 2027" (display only). */
function fmtDate(value) {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value || ""));
  if (!m) return "Not set";
  const d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
  return d.toLocaleDateString("en-GB", {day: "numeric", month: "short", year: "numeric"});
}

function showNotice(text, kind) {
  const box = $("pageNotice");
  if (!box) return;
  box.textContent = text;
  box.classList.remove("hidden", "is-error", "is-ok");
  if (kind === "error") box.classList.add("is-error");
  if (kind === "ok") box.classList.add("is-ok");
}

function clearNotice() {
  $("pageNotice")?.classList.add("hidden");
}

// ── "?" helper popup ───────────────────────────────────────────────────────
let helpOwner = null;

function closeHelp() {
  helpOwner = null;
  $("helpPop")?.classList.add("hidden");
}

function toggleHelp(button, text) {
  const pop = $("helpPop");
  if (!pop) return;
  if (helpOwner === button) {
    closeHelp();
    return;
  }
  helpOwner = button;
  pop.textContent = text;
  pop.classList.remove("hidden");
  const rect = button.getBoundingClientRect();
  const width = pop.offsetWidth;
  const height = pop.offsetHeight;
  let left = Math.min(Math.max(16, rect.left), window.innerWidth - width - 16);
  if (left < 16) left = 16;
  let top = rect.bottom + 6;
  if (top + height > window.innerHeight - 8) top = Math.max(8, rect.top - height - 6);
  pop.style.left = `${left}px`;
  pop.style.top = `${top}px`;
}

function helpButton(column) {
  const b = el("button", "pg-help", "?");
  b.type = "button";
  b.setAttribute("aria-label", `What does ${column.label} show?`);
  b.addEventListener("click", (event) => {
    event.stopPropagation();
    toggleHelp(b, column.help);
  });
  return b;
}

// ── Table ──────────────────────────────────────────────────────────────────
function buildHead() {
  const row = $("headRow");
  row.replaceChildren();
  COLUMNS.forEach((column) => {
    const th = el("th");
    th.scope = "col";
    const inner = el("span", "pg-th-inner");
    inner.appendChild(el("span", null, column.label));
    inner.appendChild(helpButton(column));
    th.appendChild(inner);
    row.appendChild(th);
  });
}

function filteredGroups() {
  if (activeFilter === "all") return allGroups;
  return allGroups.filter((g) => g.state === activeFilter);
}

function updateTabCounts() {
  document.querySelectorAll("#stateTabs .filter-tab").forEach((tab) => {
    const key = tab.dataset.filter;
    const base = tab.dataset.label || tab.textContent;
    tab.dataset.label = base;
    const count = key === "all" ? allGroups.length : allGroups.filter((g) => g.state === key).length;
    tab.textContent = `${base} (${count})`;
  });
}

function cell(column, valueNode, extraClass) {
  const td = el("td", extraClass || null);
  const label = el("span", "pg-cell-label");
  label.appendChild(el("span", null, column.label));
  label.appendChild(helpButton(column));
  td.appendChild(label);
  const wrap = el("span", "pg-cell-value");
  wrap.appendChild(valueNode);
  td.appendChild(wrap);
  return td;
}

function textNode(text) {
  return el("span", null, text);
}

function stateNode(group) {
  const wrap = el("span");
  const label = STATE_LABELS[group.state] || String(group.state || "Unknown");
  wrap.appendChild(el("span", `badge ${STATE_BADGES[group.state] || "badge-neutral"}`, label));
  if ((group.state === "trial" || group.state === "active") && Number.isFinite(Number(group.daysLeft))) {
    const n = Number(group.daysLeft);
    wrap.appendChild(el("span", "pg-sub", `${n} ${n === 1 ? "day" : "days"} left`));
  }
  return wrap;
}

function openAction(group, kind) {
  const name = group.groupName || "this group";
  if (kind === "extend") {
    openModal({
      title: "Extend 30 days",
      text: `Add 30 days to the paid period of ${name}. It counts from today, or from the current paid-until date if that is later.`,
      confirmLabel: "Extend 30 days",
      send: () => ({extendDays: 30}),
      done: `${name}: paid period extended by 30 days.`,
      group,
    });
  } else if (kind === "paid") {
    openModal({
      title: "Set paid until",
      text: `Choose the last day ${name} is paid up to. To end a period, choose a date in the past.`,
      withDate: true,
      confirmLabel: "Save date",
      send: (date) => {
        if (!date) throw new Error("Choose a date first.");
        return {paidUntil: date};
      },
      done: `${name}: paid-until date saved.`,
      group,
    });
  } else if (kind === "suspend") {
    openModal({
      title: "Suspend group",
      text: `${name} becomes read-only straight away. Members can still view and export. You can restore it at any time.`,
      confirmLabel: "Suspend",
      send: () => ({subscriptionStatus: "suspended"}),
      done: `${name}: suspended.`,
      group,
    });
  } else if (kind === "restore") {
    openModal({
      title: "Restore group",
      text: `${name} goes back to being worked out from its trial and paid-until dates.`,
      confirmLabel: "Restore",
      send: () => ({subscriptionStatus: "auto"}),
      done: `${name}: restored.`,
      group,
    });
  } else if (kind === "exempt") {
    openModal({
      title: "Exempt group",
      text: `${name} will never be locked for non-payment until you restore it.`,
      confirmLabel: "Exempt",
      send: () => ({subscriptionStatus: "exempt"}),
      done: `${name}: exempt.`,
      group,
    });
  }
}

function actionsNode(group) {
  const wrap = el("span", "pg-actions");
  const add = (label, kind, danger) => {
    const b = el("button", `pg-btn${danger ? " is-danger" : ""}`, label);
    b.type = "button";
    b.addEventListener("click", () => openAction(group, kind));
    wrap.appendChild(b);
  };
  add("Extend 30 days", "extend");
  add("Set paid until...", "paid");
  if (group.subscriptionStatus === "suspended" || group.subscriptionStatus === "exempt") {
    add("Restore", "restore");
  }
  if (group.subscriptionStatus !== "suspended") add("Suspend", "suspend", true);
  if (group.subscriptionStatus !== "exempt") add("Exempt", "exempt");
  return wrap;
}

function groupRow(group) {
  const tr = el("tr");

  const nameWrap = el("span");
  nameWrap.appendChild(el("span", "pg-group-name", group.groupName || "Unnamed group"));
  tr.appendChild(cell(COLUMNS[0], nameWrap));

  const chairWrap = el("span");
  chairWrap.appendChild(el("span", null, group.chairName || "Unknown"));
  if (group.chairEmail) chairWrap.appendChild(el("span", "pg-sub", group.chairEmail));
  tr.appendChild(cell(COLUMNS[1], chairWrap));

  tr.appendChild(cell(COLUMNS[2], textNode(String(group.memberCount ?? 0))));
  tr.appendChild(cell(COLUMNS[3], stateNode(group)));
  tr.appendChild(cell(COLUMNS[4], textNode(fmtDate(group.trialEndsAt))));
  tr.appendChild(cell(COLUMNS[5], textNode(fmtDate(group.paidUntil))));
  tr.appendChild(cell(COLUMNS[6], textNode(fmtDate(group.createdAt))));
  tr.appendChild(cell(COLUMNS[7], actionsNode(group), "pg-actions-cell"));
  return tr;
}

function setBox(text, withRetry) {
  const box = $("stateBox");
  const txt = $("stateText");
  txt.replaceChildren();
  txt.appendChild(document.createTextNode(text));
  if (withRetry) {
    txt.appendChild(document.createElement("br"));
    const retry = el("button", "pg-btn", "Try again");
    retry.type = "button";
    retry.addEventListener("click", loadGroups);
    txt.appendChild(retry);
  }
  box.classList.remove("hidden");
}

function render() {
  updateTabCounts();
  const rows = filteredGroups();
  const body = $("groupsBody");
  body.replaceChildren();

  const size = pageSize === 0 ? rows.length || 1 : pageSize;
  const pages = Math.max(1, Math.ceil(rows.length / size));
  if (page > pages) page = pages;
  const start = (page - 1) * size;
  const slice = rows.slice(start, start + size);

  slice.forEach((g) => body.appendChild(groupRow(g)));

  const hasRows = rows.length > 0;
  $("tableWrap").classList.toggle("hidden", !hasRows);
  $("pager").classList.toggle("hidden", !hasRows);
  if (!hasRows) {
    setBox(allGroups.length === 0 ? "No groups have been created yet." : "No groups in this state.");
  } else {
    $("stateBox").classList.add("hidden");
    const from = start + 1;
    const to = start + slice.length;
    $("pagerInfo").textContent = `Showing ${from}-${to} of ${rows.length}`;
    $("prevPage").disabled = page <= 1;
    $("nextPage").disabled = page >= pages;
  }
}

// ── Confirm / date dialog ──────────────────────────────────────────────────
let modalState = null;
let modalReturnFocus = null;

function closeModal() {
  $("actionModal").classList.add("hidden");
  modalState = null;
  if (modalReturnFocus && typeof modalReturnFocus.focus === "function") modalReturnFocus.focus();
  modalReturnFocus = null;
}

function openModal(config) {
  modalState = config;
  modalReturnFocus = document.activeElement;
  $("actionModalTitle").textContent = config.title;
  $("actionModalText").textContent = config.text;
  $("actionModalDateWrap").classList.toggle("hidden", !config.withDate);
  $("actionModalDate").value = "";
  $("actionModalError").classList.add("hidden");
  const ok = $("actionModalOk");
  ok.textContent = config.confirmLabel;
  ok.disabled = false;
  $("actionModal").classList.remove("hidden");
  (config.withDate ? $("actionModalDate") : ok).focus();
}

async function confirmModal() {
  if (!modalState) return;
  const config = modalState;
  const ok = $("actionModalOk");
  const errBox = $("actionModalError");
  errBox.classList.add("hidden");
  let body;
  try {
    body = config.send($("actionModalDate").value);
  } catch (error) {
    errBox.textContent = error.message;
    errBox.classList.remove("hidden");
    return;
  }
  ok.disabled = true;
  try {
    const result = await apiPost("platform.setSubscription", {groupId: config.group.groupId, ...body});
    // The server worked out the new state; copy what it sent back.
    config.group.subscriptionStatus = result.subscriptionStatus;
    config.group.trialEndsAt = result.trialEndsAt;
    config.group.paidUntil = result.paidUntil;
    config.group.state = result.state;
    config.group.daysLeft = result.daysLeft;
    closeModal();
    showNotice(config.done, "ok");
    render();
  } catch (error) {
    // Shown exactly as the server worded it (403 permission, 402 read-only, 422 bad date).
    errBox.textContent = error instanceof ApiError && error.message ?
      error.message :
      "Could not save the change. Please try again.";
    errBox.classList.remove("hidden");
    ok.disabled = false;
  }
}

// ── Loading ────────────────────────────────────────────────────────────────
async function loadLicence() {
  const line = $("licenceLine");
  try {
    const data = await apiGet("platform.licence");
    const status = String((data && data.status) || "");
    line.textContent = `Licence: ${LICENCE_LABELS[status] || status || "Unknown"}`;
  } catch (error) {
    line.textContent = "Licence: could not be read right now.";
  }
}

async function loadGroups() {
  clearNotice();
  $("tableWrap").classList.add("hidden");
  $("pager").classList.add("hidden");
  setBox("Loading groups...");
  try {
    const data = await apiGet("platform.groups");
    allGroups = Array.isArray(data && data.groups) ? data.groups : [];
    render();
    loadLicence();
  } catch (error) {
    $("stateBox").classList.add("hidden");
    $("licenceLine").classList.add("hidden");
    if (error instanceof ApiError && error.status === 403) {
      // The API's own plain message, e.g. "You do not have permission to perform this action."
      $("stateTabs").classList.add("hidden");
      showNotice(error.message, "error");
      return;
    }
    setBox(error instanceof ApiError && error.message ?
      error.message :
      "Could not load the groups.", true);
  }
}

function wireEvents() {
  $("stateTabs").addEventListener("click", (event) => {
    const tab = event.target.closest(".filter-tab");
    if (!tab) return;
    activeFilter = tab.dataset.filter || "all";
    page = 1;
    document.querySelectorAll("#stateTabs .filter-tab").forEach((t) => {
      const on = t === tab;
      t.classList.toggle("active", on);
      t.setAttribute("aria-selected", on ? "true" : "false");
    });
    render();
    $("groupsTable").scrollIntoView({behavior: "smooth", block: "start"});
  });

  $("pageSize").addEventListener("change", (event) => {
    pageSize = event.target.value === "all" ? 0 : Number(event.target.value);
    page = 1;
    render();
  });
  $("prevPage").addEventListener("click", () => {
    if (page > 1) {
      page -= 1;
      render();
    }
  });
  $("nextPage").addEventListener("click", () => {
    page += 1;
    render();
  });

  $("actionModalCancel").addEventListener("click", closeModal);
  $("actionModalOk").addEventListener("click", confirmModal);
  $("actionModal").addEventListener("click", (event) => {
    if (event.target === $("actionModal")) closeModal();
  });
  document.addEventListener("keydown", (event) => {
    if (event.key !== "Escape") return;
    closeHelp();
    if (modalState) closeModal();
  });
  document.addEventListener("click", (event) => {
    if (helpOwner && !event.target.closest(".pg-help-pop")) closeHelp();
  });
  window.addEventListener("resize", closeHelp);
  window.addEventListener("scroll", closeHelp, true);
}

async function init() {
  buildHead();
  wireEvents();
  // Spreadsheet view. This page already pages its own list (#pager, 10/25/50/All), so the grid's pager is off
  // (pager: false): it only sorts, filters and copies the rows the page has put on screen.
  enhanceTable($("groupsTable"), { label: "Groups", pager: false });
  try {
    await requireSession(); // redirects to login on 401
  } catch (error) {
    showNotice("Could not check your sign-in. Please reload the page.", "error");
    return;
  }
  await loadGroups();
}

document.addEventListener("DOMContentLoaded", () => {
  init();
});
