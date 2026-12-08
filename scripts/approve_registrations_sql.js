/**
 * approve_registrations_sql.js - the "Invite Members" page (file name kept for
 * the router and nav). Traces to C5, reworked for EMAIL_PLAN T15.
 *
 * The SQL backend has no "pending registration awaiting approval" state: a person
 * joins through an invitation, never by being approved. So this page does only
 * what exists:
 *   - Group selector filtered to admin/senior_admin/treasurer (groups.mine).
 *   - A group link card: codes.create, shown as a LINK only (never the code),
 *     with Copy link. Made when the admin presses the button, once per group
 *     per page view.
 *   - An invite-by-email form: invitations.create, one address at a time.
 *     "Invitation emailed", or, when the server says mailSent is false, "Email
 *     is not set up: share the group link instead."
 *   - The group's invitations (invitations.list), filtered Pending / Accepted /
 *     Declined (the data-filter values stay the database values: pending,
 *     accepted, rejected), paginated 10 / 25 / 50 / All, every column with a "?".
 *
 * No data-bearing innerHTML - every email, group name, status and date is
 * inserted via textContent / createElement.
 */

import {
  apiGet,
  apiPost,
  requireSession,
  listMyGroups,
  ApiError,
  redirectToLogin,
} from "./api.js";
import {statusPill, formatDateTime, isoSortKey} from "./ui.js?v=20261217";
import {getParam, setParam, bindCardLinks, setTabCount, markTabSelected} from "./bn_list_ui.js";
import {pageStatInfo} from "./card_info.js";
import {enhanceTable} from "./bn_table_grid.js?v=20261209";

// ── Global state ────────────────────────────────────────────────────────────
let currentUser = null;
let selectedGroupId = null;
let adminGroups = [];
let allInvitations = [];
let currentFilter = "all";
let page = 1;
let pageSize = 10; // 0 means All
let groupLink = ""; // the link made for selectedGroupId, "" until made
let helpOwner = null;

const $ = (id) => document.getElementById(id);

// ── Init ────────────────────────────────────────────────────────────────────
/**
 * Router-compatible entry point. The SPA router (scripts/spa-router.js) calls
 * this directly after every content swap, and the guarded bootstrap below
 * covers a normal hard page load.
 * @return {Promise<void>}
 */
export async function init() {
  try {
    currentUser = await requireSession(); // redirects to login on 401
  } catch (error) {
    handleApiError(error, "Could not verify your session.");
    return;
  }
  setupEventListeners();
  setupHelpers();
  // Spreadsheet view of the invitations. This page already pages its own list (#pager, 10/25/50/All), so the grid's
  // pager is off (pager: false): it only sorts, filters and copies the rows the page has put on screen.
  const invitationsTable = $("pendingList")?.closest("table");
  if (invitationsTable) enhanceTable(invitationsTable, { label: "Invitations", pager: false });
  await loadAdminGroups();
}

if (!window.__bnSpa) {
  document.addEventListener("DOMContentLoaded", () => {
    init();
  });
}

// ── Event listeners ─────────────────────────────────────────────────────────
function syncInviteTabs() {
  const tabs = Array.from(document.querySelectorAll(".filter-tab"));
  const counts = {
    all: allInvitations.length,
    pending: allInvitations.filter((i) => i.status === "pending").length,
    accepted: allInvitations.filter((i) => i.status === "accepted").length,
    rejected: allInvitations.filter((i) => i.status === "rejected").length,
  };
  tabs.forEach((tab) => {
    tab.classList.toggle("active", tab.dataset.filter === currentFilter);
    setTabCount(tab, counts[tab.dataset.filter] ?? 0);
  });
  markTabSelected(tabs, tabs.find((t) => t.dataset.filter === currentFilter) || null);
}

function setFilter(filter) {
  currentFilter = filter;
  page = 1;
  filterAndDisplay();
}

function setupEventListeners() {
  // Headline figures select the matching tab and scroll to the list; ?tab= does the same on load.
  const wanted = getParam("tab");
  if (["all", "pending", "accepted", "rejected"].includes(wanted)) currentFilter = wanted;
  bindCardLinks(".bn-stat-link[data-inv-tab]", "inv-tab", setFilter, () => $("invitationsSection"));

  const groupSelect = $("groupSelector") || $("groupSelect");
  if (groupSelect) {
    groupSelect.addEventListener("change", (e) => {
      selectedGroupId = e.target.value;
      groupLink = "";
      resetLinkCard();
      if (selectedGroupId) {
        sessionStorage.setItem("selectedGroupId", selectedGroupId);
        loadInvitations();
      }
    });
  }

  document.querySelectorAll(".filter-tab").forEach((tab) => {
    tab.addEventListener("click", () => { setFilter(tab.dataset.filter); setParam("tab", tab.dataset.filter); });
  });

  $("getLinkBtn")?.addEventListener("click", handleGetLink);
  $("copyLinkBtn")?.addEventListener("click", handleCopyLink);
  $("inviteByEmailForm")?.addEventListener("submit", handleInviteByEmail);

  $("pageSize")?.addEventListener("change", (event) => {
    pageSize = event.target.value === "all" ? 0 : Number(event.target.value);
    page = 1;
    filterAndDisplay();
  });
  $("prevPage")?.addEventListener("click", () => {
    if (page > 1) {
      page -= 1;
      filterAndDisplay();
    }
  });
  $("nextPage")?.addEventListener("click", () => {
    page += 1;
    filterAndDisplay();
  });
}

// ── "?" helpers ─────────────────────────────────────────────────────────────
function closeHelp() {
  helpOwner = null;
  const pop = $("helpPop");
  if (pop) pop.hidden = true;
}

function toggleHelp(button, text) {
  if (helpOwner === button) {
    closeHelp();
    return;
  }
  // Created on first use and re-created if the router removed it from <body>.
  let pop = $("helpPop");
  if (!pop || !pop.isConnected) {
    pop = document.createElement("div");
    pop.id = "helpPop";
    pop.className = "inv-help-pop";
    pop.setAttribute("role", "tooltip");
    document.body.appendChild(pop);
  }
  helpOwner = button;
  pop.textContent = text;
  pop.hidden = false;
  const rect = button.getBoundingClientRect();
  const width = pop.offsetWidth;
  const height = pop.offsetHeight;
  const left = Math.max(16, Math.min(rect.left, window.innerWidth - width - 16));
  let top = rect.bottom + 6;
  if (top + height > window.innerHeight - 8) top = Math.max(8, rect.top - height - 6);
  pop.style.left = `${left}px`;
  pop.style.top = `${top}px`;
}

function makeHelpButton(text, label) {
  const button = document.createElement("button");
  button.type = "button";
  button.className = "inv-help";
  button.textContent = "?";
  button.setAttribute("aria-label", label);
  button.addEventListener("click", (event) => {
    event.stopPropagation();
    toggleHelp(button, text);
  });
  return button;
}

function setupHelpers() {
  // Static "?" buttons on the two cards.
  document.querySelectorAll("button.inv-help[data-help]").forEach((button) => {
    const text = button.dataset.help;
    button.addEventListener("click", (event) => {
      event.stopPropagation();
      toggleHelp(button, text);
    });
  });

  // Column headers: wrap the label and add a "?".
  document.querySelectorAll("#invitationsSection th[data-help]").forEach((th) => {
    if (th.querySelector(".inv-th-inner")) return;
    const label = th.textContent.trim();
    const inner = document.createElement("span");
    inner.className = "inv-th-inner";
    const text = document.createElement("span");
    text.textContent = label;
    inner.append(text, makeHelpButton(th.dataset.help, `What does ${label} show?`));
    th.replaceChildren(inner);
  });

  // Figure cards.
  const stats = [
    ["pendingCount", "Pending", "Invitations you sent by email that nobody has answered yet. Counted from this group's invitation list."],
    ["approvedCount", "Accepted", "Invitations where the person accepted and joined the group. Counted from this group's invitation list."],
    ["rejectedCount", "Declined", "Invitations where the person said no. Counted from this group's invitation list."],
  ];
  stats.forEach(([id, title, description]) => {
    const card = $(id)?.closest(".page-stat, .bn-stat-link");
    if (card) pageStatInfo(card, {title, description});
  });

  if (!document.body.dataset.invHelpClose) {
    document.body.dataset.invHelpClose = "1";
    document.addEventListener("click", (event) => {
      if (helpOwner && !event.target.closest(".inv-help-pop")) closeHelp();
    });
    document.addEventListener("keydown", (event) => {
      if (event.key === "Escape" && helpOwner) closeHelp();
    });
  }
}

// ── Group link ──────────────────────────────────────────────────────────────
function showStatus(id, kind, message) {
  const box = $(id);
  if (!box) return;
  box.classList.remove("alert-success", "alert-warning", "alert-danger");
  if (message) box.classList.add(kind);
  box.textContent = message;
  box.hidden = message === "";
}

function resetLinkCard() {
  const body = $("linkBody");
  if (body) body.hidden = true;
  const button = $("getLinkBtn");
  if (button) button.hidden = false;
  showStatus("linkStatus", "", "");
}

async function handleGetLink() {
  if (!selectedGroupId) {
    showStatus("linkStatus", "alert-danger", "Select a group first.");
    return;
  }
  const button = $("getLinkBtn");
  button.disabled = true;
  showStatus("linkStatus", "", "");
  try {
    const row = await apiPost("codes.create", {groupId: selectedGroupId});
    const code = String((row && row.code) || "");
    if (!code) throw new Error("No link came back.");
    // The accept page reads ?code=; relative to this page so it works wherever
    // the site is hosted. Only the link is shown, never the code.
    groupLink = new URL(`accept_invitation.html?code=${encodeURIComponent(code)}`, window.location.href).href;
    $("groupLink").textContent = groupLink;
    $("linkBody").hidden = false;
    button.hidden = true;
  } catch (error) {
    showStatus("linkStatus", "alert-danger", error instanceof ApiError && error.message ?
      error.message :
      "Could not make the group link. Please try again.");
  } finally {
    button.disabled = false;
  }
}

async function handleCopyLink() {
  if (!groupLink) return;
  try {
    await navigator.clipboard.writeText(groupLink);
    showStatus("linkStatus", "alert-success", "Link copied.");
  } catch (clipError) {
    // No clipboard access (older browser or plain http): select-and-copy fallback.
    const area = document.createElement("textarea");
    area.value = groupLink;
    area.setAttribute("readonly", "");
    area.style.position = "fixed";
    area.style.opacity = "0";
    document.body.appendChild(area);
    area.select();
    let copied = false;
    try {
      copied = document.execCommand("copy");
    } catch (execError) {
      copied = false;
    }
    area.remove();
    showStatus("linkStatus", copied ? "alert-success" : "alert-warning",
      copied ? "Link copied." : "Could not copy. Select the link above and copy it by hand.");
  }
}

// ── Invite by email ─────────────────────────────────────────────────────────
async function handleInviteByEmail(e) {
  e.preventDefault();
  if (!selectedGroupId) {
    showStatus("inviteStatus", "alert-danger", "Select a group first.");
    return;
  }
  const input = $("inviteEmailInput");
  const invitedEmail = (input?.value || "").trim();
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(invitedEmail)) {
    showStatus("inviteStatus", "alert-danger", "Enter a valid email address.");
    return;
  }

  const button = $("sendInviteBtn");
  button.disabled = true;
  showStatus("inviteStatus", "", "");
  try {
    const row = await apiPost("invitations.create", {groupId: selectedGroupId, invitedEmail});
    if (input) input.value = "";
    if (row && row.mailSent === false) {
      showStatus("inviteStatus", "alert-warning", "Email is not set up: share the group link instead.");
    } else {
      showStatus("inviteStatus", "alert-success", "Invitation emailed");
    }
    await loadInvitations();
  } catch (error) {
    if (error instanceof ApiError && error.status === 401) {
      redirectToLogin();
      return;
    }
    showStatus("inviteStatus", "alert-danger", error instanceof ApiError && error.status === 402 ?
      "This group is read-only: its trial or subscription has ended, so nobody can be invited right now." :
      error instanceof ApiError && error.message ?
        error.message :
        "Could not send the invitation. Please try again.");
  } finally {
    button.disabled = false;
  }
}

// ── Load the caller's admin groups ──────────────────────────────────────────
async function loadAdminGroups() {
  showLoading(true);
  try {
    const groups = await listMyGroups();
    adminGroups = groups.filter((g) =>
      ["admin", "senior_admin", "treasurer"].includes(g.myRole));

    if (adminGroups.length === 0) {
      showToast("You are not an admin of any groups", "warning");
      renderGroupOptions();
      displayInvitations([]);
      return;
    }

    renderGroupOptions();

    const sessionGroupId = sessionStorage.getItem("selectedGroupId");
    const match = adminGroups.find((g) => (g.groupId || g.id) === sessionGroupId);
    const chosen = match || adminGroups[0];
    selectedGroupId = chosen.groupId || chosen.id;
    sessionStorage.setItem("selectedGroupId", selectedGroupId);

    const groupSelect = $("groupSelector") || $("groupSelect");
    if (groupSelect) groupSelect.value = selectedGroupId;

    await loadInvitations();
  } catch (error) {
    handleApiError(error, "Failed to load groups");
  } finally {
    showLoading(false);
  }
}

function renderGroupOptions() {
  const groupSelect = $("groupSelector") || $("groupSelect");
  if (!groupSelect) return;
  groupSelect.textContent = "";

  const placeholder = document.createElement("option");
  placeholder.value = "";
  placeholder.textContent = "Select a group...";
  groupSelect.appendChild(placeholder);

  adminGroups.forEach((group) => {
    const option = document.createElement("option");
    option.value = group.groupId || group.id;
    option.textContent = group.groupName || group.name || "Unnamed group";
    groupSelect.appendChild(option);
  });
}

// ── Load invitations for the selected group ─────────────────────────────────
async function loadInvitations() {
  if (!selectedGroupId) return;
  showLoading(true);
  try {
    const data = await apiGet("invitations.list", {groupId: selectedGroupId});
    allInvitations = Array.isArray(data && data.invitations) ? data.invitations : [];
    updateStats(allInvitations);
    filterAndDisplay();
  } catch (error) {
    handleApiError(error, "Failed to load invitations");
    displayInvitations([], "Could not load the invitations. Reload the page to try again.");
  } finally {
    showLoading(false);
  }
}

function updateStats(invitations) {
  setText("pendingCount", invitations.filter((i) => i.status === "pending").length);
  setText("approvedCount", invitations.filter((i) => i.status === "accepted").length);
  setText("rejectedCount", invitations.filter((i) => i.status === "rejected").length);
}

function filterAndDisplay() {
  syncInviteTabs();
  let filtered = allInvitations;
  if (currentFilter !== "all") {
    filtered = filtered.filter((i) => i.status === currentFilter);
  }
  displayInvitations(filtered);
}

// ── Render ──────────────────────────────────────────────────────────────────
const FILTER_WORDS = {pending: "pending", accepted: "accepted", rejected: "declined"};

function displayInvitations(invitations, errorText) {
  const list = $("pendingList");
  if (!list) return;
  list.textContent = "";

  const pager = $("pager");
  if (invitations.length === 0) {
    const word = FILTER_WORDS[currentFilter] ? `${FILTER_WORDS[currentFilter]} ` : "";
    const message = errorText || (selectedGroupId ?
      `No ${word}invitations found.` :
      "Select a group to see its invitations.");
    list.appendChild(emptyTableRow(message));
    if (pager) pager.hidden = true;
    return;
  }

  const size = pageSize === 0 ? invitations.length : pageSize;
  const pages = Math.max(1, Math.ceil(invitations.length / size));
  if (page > pages) page = pages;
  const start = (page - 1) * size;
  const slice = invitations.slice(start, start + size);

  slice.forEach((invitation) => list.appendChild(createInvitationRow(invitation)));

  if (pager) {
    pager.hidden = false;
    setText("pagerInfo", `Showing ${start + 1}-${start + slice.length} of ${invitations.length}`);
    $("prevPage").disabled = page <= 1;
    $("nextPage").disabled = page >= pages;
  }
}

/**
 * One invitation as a <tr> for the .table.table-responsive component (desktop
 * table / mobile card collapse - see design-system.css).
 */
function createInvitationRow(invitation) {
  const tone = invitation.status === "accepted" ? "success"
    : invitation.status === "rejected" ? "danger" : "warning";
  const statusText = invitation.status === "accepted" ? "Accepted"
    : invitation.status === "rejected" ? "Declined" : "Pending";

  const row = el("tr");

  const emailCell = el("td");
  emailCell.dataset.label = "Email";
  emailCell.style.overflowWrap = "anywhere";
  emailCell.textContent = invitation.invitedEmail || "Unknown";
  row.appendChild(emailCell);

  const statusCell = el("td");
  statusCell.dataset.label = "Status";
  statusCell.appendChild(statusPill(statusText, tone));
  row.appendChild(statusCell);

  const invitedCell = el("td");
  invitedCell.dataset.label = "Invited";
  invitedCell.textContent = invitation.createdAt ? formatDateTime(invitation.createdAt) : "Unknown";
  invitedCell.dataset.sort = isoSortKey(invitation.createdAt);
  row.appendChild(invitedCell);

  const respondedCell = el("td");
  respondedCell.dataset.label = invitation.respondedAt ? "Answered" : "";
  respondedCell.textContent = invitation.respondedAt ? formatDateTime(invitation.respondedAt) : "";
  respondedCell.dataset.sort = isoSortKey(invitation.respondedAt);
  row.appendChild(respondedCell);

  const noteCell = el("td");
  if (invitation.status === "pending") {
    noteCell.dataset.label = "Note";
    noteCell.classList.add("help-text");
    noteCell.textContent = "Waiting for the person to accept or decline.";
  } else {
    noteCell.dataset.label = "";
  }
  row.appendChild(noteCell);

  return row;
}

function emptyTableRow(text) {
  const row = el("tr");
  const cell = el("td");
  cell.colSpan = 5;
  cell.dataset.label = "";
  cell.style.cssText = "text-align: center; padding: var(--bn-space-4); color: var(--bn-gray);";
  cell.textContent = text;
  row.appendChild(cell);
  return row;
}

// ── Helpers ─────────────────────────────────────────────────────────────────
function el(tag, className) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  return node;
}

function setText(id, value) {
  const node = $(id);
  if (node) node.textContent = String(value);
}

function showLoading(show) {
  const overlay = $("spinner") || $("loadingOverlay");
  if (!overlay) return;
  overlay.classList.toggle("hidden", !show);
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
  const container = $("toastContainer");
  if (!container) {
    // No alert() - keep to the app's toast contract; degrade silently to console.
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
