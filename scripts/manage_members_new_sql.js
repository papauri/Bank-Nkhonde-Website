/**
 * manage_members_new_sql.js — SQL port of manage_members_new.js (the LIVE
 * members-management page; the non-_new twin is dead — see BUILD_PLAN Phase 2).
 *
 * Ported to the PHP + MySQL API. Zero Firebase imports. Not wired into a page
 * until the atomic M4 cutover.
 *
 * What maps cleanly to existing endpoints:
 *   - roster + stats + filter/search   -> members.list (GET)
 *   - change a member's ROLE           -> members.role   (senior_admin only)
 *   - change a member's STATUS         -> members.status (admin+)
 *   - the admin group selector         -> groups.mine (filtered to admin roles)
 *
 * What does NOT yet have a SQL endpoint (named, not invented — deferred to a
 * backend cycle, each shows a toast rather than crashing):
 *   1. ADD MEMBER that creates a brand-new user account + profile + seed-money /
 *      contribution payment records + group stats. The Firebase flow spun up a
 *      secondary auth app and called updatePaymentsForNewMember(); the SQL
 *      members.add only attaches an ALREADY-registered user by email and does no
 *      payment init. A real "admin creates a member" needs members.create.
 *   2. FULL PROFILE EDIT: guarantor, ID, next-of-kin, collateral (B20) are now
 *      editable via the collapsed "KYC details" disclosure in the edit modal —
 *      all optional/skippable, sent through members.update. Career, emergency
 *      contact, notes, DOB, address, profile image are still deferred; a real
 *      profile endpoint is needed for those.
 *   3. HARD REMOVE from the group. members.status can set 'inactive'/'suspended'
 *      (offered via Edit), but a true delete needs members.remove.
 *
 * Security: no user-authored or server-sourced string is ever written through
 * innerHTML — every value goes in via textContent / createElement. The role and
 * status writes are re-authorised server-side (require_role); the client gating
 * here is UX only.
 */

import {
  apiGet,
  apiPost,
  logout,
  requireSession,
  listMyGroups,
  ApiError,
  redirectToLogin,
  downloadExport,
} from "./api.js";
import { getParam, setParam, bindCardLinks, setTabCount, markTabSelected } from "./bn_list_ui.js";
import { attachColumnHelp } from "./column_help.js";
import { enhanceTable } from "./bn_table_grid.js?v=20261229";
import { hideIfSingleGroup, formatDate, actionBarRight } from "./ui.js?v=20261231";
// The exit panels show money, and a bare "100000.00" is not a figure anyone
// should be asked to authorise a payout against.
import { formatCurrency } from "./utils_financial.js";

// ── Global state ────────────────────────────────────────────────────────────
let currentUser = null;
let selectedGroupId = null;
let adminGroups = []; // groups where the caller is admin/senior_admin/treasurer
let allMembers = [];
let currentFilter = "all";

/** The caller's role in the currently selected group (drives which writes to offer). */
function selectedGroupRole() {
  const g = adminGroups.find((x) => x.groupId === selectedGroupId || x.id === selectedGroupId);
  return g ? (g.myRole || "member") : "member";
}

// ── Init ────────────────────────────────────────────────────────────────────
/**
 * Router-compatible entry point. Body is identical to the former
 * DOMContentLoaded handler; the SPA router (scripts/spa-router.js) calls this
 * directly after every content swap, and the guarded bootstrap below covers
 * a normal hard page load.
 * @return {Promise<void>}
 */
export async function init() {
  setupEventListeners();
  // Spreadsheet view of the roster; this page has no pager of its own, so the grid pages it.
  const rosterTable = document.getElementById("membersList")?.closest("table");
  if (rosterTable) enhanceTable(rosterTable, { label: "Members" });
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

// ── Event listeners ─────────────────────────────────────────────────────────
function setupEventListeners() {
  // Termination / death, and the estate settlement that follows a death.
  setupMemberExit();

  // Headline figures select the matching tab and scroll to the list; ?tab= does the same on load.
  const MEMBER_TABS = ["all", "active", "admin", "member", "pending"];
  const selectMemberTab = (tab) => {
    currentFilter = MEMBER_TABS.includes(tab) ? tab : "all";
    syncMemberTabs();
    filterMembers();
  };
  const wantedTab = getParam("tab");
  if (MEMBER_TABS.includes(wantedTab)) currentFilter = wantedTab;
  syncMemberTabs();
  bindCardLinks(".bn-stat-link[data-member-tab]", "member-tab", selectMemberTab, () => document.getElementById("membersTable"));

  // Restored after the UI v2 rewrite dropped them (review 2026-12-07): group switch, export, add/edit/remove.
  const groupSelect = document.getElementById("groupSelect");
  if (groupSelect) {
    groupSelect.addEventListener("change", (e) => {
      selectedGroupId = e.target.value;
      if (selectedGroupId) {
        sessionStorage.setItem("selectedGroupId", selectedGroupId);
        loadMembers();
      }
    });
  }

  // One primary action and a More menu (shared action bar).
  const bar = document.getElementById("membersActionbar");
  if (bar && !bar.querySelector(".bn-actionbar-right")) {
    bar.appendChild(actionBarRight({
      primary: { label: "Add new member", onClick: openAddMemberModal },
      more: [{
        label: "Export to Excel",
        onClick: () => {
          if (!selectedGroupId) {
            showToast("Select a group first", "info");
            return;
          }
          downloadExport("exports.members", {groupId: selectedGroupId});
        },
      }],
    }));
  }

  document.getElementById("addMemberForm")?.addEventListener("submit", handleAddMember);
  document.getElementById("editMemberForm")?.addEventListener("submit", handleEditMember);

  document.getElementById("closeAddMemberModal")?.addEventListener("click", closeAddMemberModal);
  document.getElementById("cancelAddMember")?.addEventListener("click", closeAddMemberModal);
  document.getElementById("closeEditMemberModal")?.addEventListener("click", closeEditMemberModal);
  document.getElementById("cancelEditMember")?.addEventListener("click", closeEditMemberModal);
  document.getElementById("closeDeleteMemberModal")?.addEventListener("click", closeDeleteMemberModal);
  document.getElementById("cancelDeleteMember")?.addEventListener("click", closeDeleteMemberModal);
  document.getElementById("confirmDeleteMember")?.addEventListener("click", confirmDeleteMember);

  document.getElementById("addMemberModal")?.addEventListener("click", (e) => {
    if (e.target.id === "addMemberModal") closeAddMemberModal();
  });
  document.getElementById("editMemberModal")?.addEventListener("click", (e) => {
    if (e.target.id === "editMemberModal") closeEditMemberModal();
  });
  document.getElementById("deleteMemberModal")?.addEventListener("click", (e) => {
    if (e.target.id === "deleteMemberModal") closeDeleteMemberModal();
  });

  document.querySelectorAll(".filter-tab").forEach((tab) => {
    tab.addEventListener("click", () => {
      currentFilter = tab.dataset.filter;
      setParam("tab", currentFilter);
      syncMemberTabs();
      filterMembers();
    });
  });

  document.getElementById("searchMembers")?.addEventListener("input", () => {
    filterMembers();
  });
}

// ── Load the caller's admin groups ──────────────────────────────────────────
async function loadAdminGroups() {
  showLoading(true);
  try {
    const groups = await listMyGroups();
    // This page manages members, so only groups where the caller can manage them.
    adminGroups = groups.filter((g) =>
      ["admin", "senior_admin", "treasurer"].includes(g.myRole));

    if (adminGroups.length === 0) {
      showToast("You are not an admin of any groups", "warning");
      renderGroupOptions();
      return;
    }

    renderGroupOptions();

    const sessionGroupId = sessionStorage.getItem("selectedGroupId");
    const match = adminGroups.find((g) => (g.groupId || g.id) === sessionGroupId);
    const chosen = match || adminGroups[0];
    selectedGroupId = chosen.groupId || chosen.id;
    sessionStorage.setItem("selectedGroupId", selectedGroupId);

    const groupSelect = document.getElementById("groupSelect");
    if (groupSelect) { groupSelect.value = selectedGroupId; hideIfSingleGroup(groupSelect); }

    await loadMembers();
  } catch (error) {
    handleApiError(error, "Failed to load groups");
  } finally {
    showLoading(false);
  }
}

function renderGroupOptions() {
  const groupSelect = document.getElementById("groupSelect");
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

// ── Load members ────────────────────────────────────────────────────────────
async function loadMembers() {
  if (!selectedGroupId) return;
  showLoading(true);
  try {
    const data = await apiGet("members.list", {groupId: selectedGroupId});
    allMembers = Array.isArray(data && data.members) ? data.members : [];
    updateStats();
    filterMembers();
  } catch (error) {
    handleApiError(error, "Failed to load members");
  } finally {
    showLoading(false);
  }
}

// ── Filter + search ─────────────────────────────────────────────────────────
/** Selected look on the tabs, and a count pill on each (counts come from the loaded roster). */
function syncMemberTabs() {
  const tabs = Array.from(document.querySelectorAll(".filter-tab"));
  const isAdmin = (m) => m.role === "admin" || m.role === "senior_admin" || m.role === "treasurer";
  const counts = {
    all: allMembers.length,
    active: allMembers.filter((m) => m.status === "active").length,
    admin: allMembers.filter(isAdmin).length,
    member: allMembers.filter((m) => m.role === "member" && m.status !== "suspended").length,
    pending: allMembers.filter((m) => m.status === "pending").length,
  };
  tabs.forEach((t) => {
    t.classList.toggle("active", t.dataset.filter === currentFilter);
    setTabCount(t, counts[t.dataset.filter] ?? 0);
  });
  markTabSelected(tabs, tabs.find((t) => t.dataset.filter === currentFilter) || null);
}

function filterMembers() {
  syncMemberTabs();
  const searchTerm = (document.getElementById("searchMembers")?.value || "").toLowerCase();
  let filtered = allMembers;

  if (currentFilter === "admin") {
    filtered = filtered.filter((m) => m.role === "admin" || m.role === "senior_admin" || m.role === "treasurer");
  } else if (currentFilter === "member") {
    filtered = filtered.filter((m) => m.role === "member" && m.status !== "suspended");
  } else if (currentFilter === "active") {
    filtered = filtered.filter((m) => m.status === "active");
  } else if (currentFilter === "pending") {
    filtered = filtered.filter((m) => m.status === "pending");
  }

  if (searchTerm) {
    filtered = filtered.filter((m) =>
      (m.fullName || "").toLowerCase().includes(searchTerm) ||
      (m.email || "").toLowerCase().includes(searchTerm) ||
      (m.phone || "").toLowerCase().includes(searchTerm));
  }

  displayMembers(filtered);
}

// ── Stats ───────────────────────────────────────────────────────────────────
function updateStats() {
  attachColumnHelp(".table-container .table", {
    "Role": "The member's role in this group: member, admin, chair or treasurer.",
    "Contact": "The email and phone number the member gave. Shown as email, then phone when there is one.",
    "Status": "Active, pending, or no longer in the group (terminated or deceased).",
  });
}

// ── Render roster ───────────────────────────────────────────────────────────
function displayMembers(members) {
  const list = document.getElementById("membersList");
  if (!list) return;
  list.textContent = "";

  if (members.length === 0) {
    let text = "Add your first member to get started";
    if (allMembers.length > 0 && currentFilter === "member") {
      text = "All current members have admin roles. Switch to 'All' or 'Admins' tab to see them.";
    } else if (allMembers.length > 0 && currentFilter === "admin") {
      text = "No members with admin role found. Switch to 'All' tab to see all members.";
    } else if (allMembers.length > 0 && (currentFilter === "pending" || currentFilter === "active")) {
      text = `No ${currentFilter} members right now.`;
    } else if (allMembers.length > 0 && document.getElementById("searchMembers")?.value) {
      text = "No members match that search.";
    } else if (!selectedGroupId) {
      text = "Choose a group from the dropdown above to view its members.";
    }

    list.appendChild(emptyTableRow(text));
    return;
  }

  members.forEach((member) => list.appendChild(createMemberRow(member)));
}

/**
 * Renders one member as a <tr> for the .table.table-responsive component
 * (pure-CSS desktop table / mobile card collapse — see design-system.css),
 * matching the pattern createPaymentRow() uses in manage_payments_sql.js.
 * Carries every field createMemberCard() used to show: avatar+name+YOU badge,
 * role badge, phone, email, joined date, status, and the edit/remove actions.
 */
function createMemberRow(member) {
  const initials = member.fullName
    ? member.fullName.split(" ").map((n) => n[0]).join("").toUpperCase().substring(0, 2)
    : "??";

  const roleClass = (member.role === "member") ? "member" : "admin";
  const roleName = member.role === "senior_admin" ? "Chair"
    : member.role === "treasurer" ? "Treasurer"
      : member.role === "admin" ? "Admin" : "Member";

  const joinedDate = member.joinedAt ? (formatDate(member.joinedAt) || "N/A") : "N/A";
  const isCurrentUser = member.uid === currentUser?.uid;

  const row = el("tr");

  // Member: avatar + name (+ YOU badge)
  const memberCell = el("td");
  memberCell.dataset.label = "Member";
  const memberWrap = el("div", "member-info");
  const avatar = el("div", "member-avatar");
  if (member.profileImageUrl) {
    const img = document.createElement("img");
    img.src = member.profileImageUrl;
    img.alt = member.fullName || "Member";
    avatar.appendChild(img);
  } else {
    avatar.textContent = initials;
  }
  const nameEl = el("div", "member-name");
  nameEl.textContent = member.fullName || "Unknown";
  if (isCurrentUser) {
    const you = document.createElement("span");
    you.textContent = "You";
    you.style.cssText = "background: var(--bn-gray-100); color: var(--bn-gray-700); padding: 2px 8px; border-radius: 999px; font-size: var(--bn-text-xs); font-weight: 600; margin-left: 8px;";
    nameEl.appendChild(you);
  }
  memberWrap.append(avatar, nameEl);
  memberCell.appendChild(memberWrap);
  row.appendChild(memberCell);

  // Role
  const roleCell = el("td");
  roleCell.dataset.label = "Role";
  const roleBadge = el("span", `member-role ${roleClass}`);
  roleBadge.textContent = roleName;
  roleCell.appendChild(roleBadge);
  row.appendChild(roleCell);

  // Contact: email, then phone when there is one (one single-line cell)
  const contactCell = el("td");
  contactCell.dataset.label = "Contact";
  contactCell.textContent = [member.email, member.phone].filter(Boolean).join(" · ") || "N/A";
  row.appendChild(contactCell);

  // Joined
  const joinedCell = el("td");
  joinedCell.dataset.label = "Joined";
  joinedCell.textContent = joinedDate;
  row.appendChild(joinedCell);

  // Status
  const statusCell = el("td");
  statusCell.dataset.label = "Status";
  // A member who has LEFT is not an ordinary member with an unusual status —
  // say so in words, so an admin cannot read "terminated" as a passing state.
  const exited = ["terminated", "deceased"].includes(String(member.status));
  if (exited) {
    const badge = el("span", "exit-badge");
    badge.textContent = member.status === "deceased" ? "Deceased" : "Terminated";
    statusCell.appendChild(badge);
    if (member.exitSettledAt) {
      const paid = el("div");
      paid.style.cssText = "font-size: var(--bn-text-xs); color: var(--bn-gray); margin-top: 3px;";
      paid.textContent = "Estate settled";
      statusCell.appendChild(paid);
    }
    row.classList.add("member-exited");
  } else {
    statusCell.textContent = member.status || "N/A";
  }
  row.appendChild(statusCell);

  // Actions — only the writes the SQL backend actually supports.
  const actionsCell = el("td");
  actionsCell.dataset.label = "Actions";
  const actions = el("div", "member-actions");
  const editBtn = el("button", "btn btn-ghost btn-sm");
  editBtn.textContent = "Edit";
  editBtn.addEventListener("click", () => openEditMemberModal(member));
  actions.appendChild(editBtn);

  if (isCurrentUser) {
    const disabled = el("button", "btn btn-ghost btn-sm");
    disabled.textContent = "Remove";
    disabled.disabled = true;
    disabled.title = "You cannot remove yourself";
    disabled.style.cssText = "color: var(--bn-gray); cursor: not-allowed; opacity: 0.5;";
    actions.appendChild(disabled);
  } else {
    const removeBtn = el("button", "btn btn-ghost btn-sm");
    removeBtn.textContent = "Remove";
    removeBtn.style.color = "var(--bn-danger)";
    removeBtn.addEventListener("click", () => openDeleteMemberModal(member));
    actions.appendChild(removeBtn);

    // Owner 2026-12-09: email the member the same link as "Forgot password";
    // the admin never sees or sets the password. Server re-checks the role.
    if (!exited && ["admin", "senior_admin", "treasurer"].includes(selectedGroupRole())) {
      const resetBtn = el("button", "btn btn-ghost btn-sm");
      resetBtn.textContent = "Send reset email";
      resetBtn.title = "Send password reset email";
      resetBtn.addEventListener("click", () => sendPasswordResetEmail(member, resetBtn));
      actions.appendChild(resetBtn);
    }

    /* EXIT — termination or death. Offered only to a senior admin, because the
       server refuses anyone else; showing it to an admin or treasurer would be
       offering a button that always fails. A deceased member whose estate is
       unsettled gets the settle action instead, so the second step cannot be
       forgotten. */
    if (selectedGroupRole() === "senior_admin") {
      if (member.status === "deceased" && !member.exitSettledAt) {
        const settleBtn = el("button", "btn btn-accent btn-sm");
        settleBtn.textContent = "Pay out for a deceased member";
        settleBtn.addEventListener("click", () => openSettleEstateModal(member));
        actions.appendChild(settleBtn);
      } else if (!exited) {
        const exitBtn = el("button", "btn btn-ghost btn-sm");
        exitBtn.textContent = "Member leaves";
        exitBtn.addEventListener("click", () => openMemberExitModal(member));
        actions.appendChild(exitBtn);
      }
    }
  }
  actionsCell.appendChild(actions);
  row.appendChild(actionsCell);

  return row;
}

function emptyTableRow(text) {
  const row = el("tr");
  const cell = el("td");
  cell.colSpan = 6;
  cell.dataset.label = "";
  cell.style.cssText = "text-align: center; padding: var(--bn-space-4); color: var(--bn-gray);";
  cell.textContent = text;
  row.appendChild(cell);
  return row;
}

// ── Add member (members.create — creates the account + membership) ───────────
function openAddMemberModal() {
  if (!selectedGroupId) {
    showToast("Please select a group first", "error");
    return;
  }
  document.getElementById("addMemberForm")?.reset();
  const preview = document.getElementById("memberProfilePreview");
  if (preview) preview.textContent = "👤";
  showModal("addMemberModal");
}

function closeAddMemberModal() {
  hideModal("addMemberModal");
}

async function handleAddMember(e) {
  e.preventDefault();
  if (!selectedGroupId) {
    showToast("Please select a group first", "error");
    return;
  }

  const fullName = document.getElementById("memberName")?.value.trim();
  const email = document.getElementById("memberEmail")?.value.trim();
  const phone = document.getElementById("memberPhone")?.value.trim();
  const role = document.getElementById("memberRole")?.value || "member";

  if (!fullName) {
    showToast("Full name is required", "error");
    return;
  }
  if (!email) {
    showToast("Email is required", "error");
    return;
  }

  showLoading(true);
  try {
    // The server creates the user account (with a temporary password it returns
    // once) AND the membership in one transaction. Obligations derive on read.
    const member = await apiPost("members.create", {
      groupId: selectedGroupId,
      fullName,
      email,
      phone: phone || undefined,
      role,
    });
    closeAddMemberModal();

    const temp = member && member.temporaryPassword;
    if (temp) {
      // Surface the one-time temp password in a persistent way, not only a
      // 5-second toast: write it into the members list header if a slot exists.
      showTemporaryPassword(fullName, temp);
    }
    showToast(`Member ${fullName} added successfully`, "success");
    await loadMembers();
  } catch (error) {
    handleApiError(error, "Failed to add member");
  } finally {
    showLoading(false);
  }
}

/**
 * The temp password is shown ONCE and never again, so a disappearing toast is
 * the wrong surface. Render a dismissible banner the admin must close.
 */
function showTemporaryPassword(fullName, tempPassword) {
  // membersList is now a <tbody>; its grandparent is the .table-container div
  // (tbody -> table -> table-container) — a banner <div> can't legally live
  // inside a <table>, so it goes above the table in that container instead.
  const host = document.getElementById("membersList")?.parentElement?.parentElement || document.body;
  const banner = el("div", "temp-password-banner");
  banner.style.cssText = "background: var(--bn-accent-subtle, #fff8e1); border: 1px solid var(--bn-accent, #C8A45A); border-radius: 8px; padding: 12px 16px; margin-bottom: 16px; display: flex; align-items: center; justify-content: space-between; gap: 12px;";

  const text = document.createElement("div");
  const strong = document.createElement("strong");
  strong.textContent = `Temporary password for ${fullName}: `;
  const code = document.createElement("code");
  code.textContent = tempPassword;
  code.style.cssText = "font-size: 1rem;";
  const hint = document.createElement("div");
  hint.textContent = "Share it securely. They should change it on first login. This is shown only once.";
  hint.style.cssText = "font-size: var(--bn-text-xs, 12px); color: var(--bn-gray, #777); margin-top: 4px;";
  text.append(strong, code, hint);

  const close = el("button", "btn btn-ghost btn-sm");
  close.textContent = "Dismiss";
  close.addEventListener("click", () => banner.remove());

  banner.append(text, close);
  host.insertBefore(banner, host.firstChild);
}

// ── Edit member (personal details, email, role, status) ─────────────────────
function openEditMemberModal(member) {
  const modal = document.getElementById("editMemberModal");
  if (!modal) {
    showToast("Edit modal not found", "error");
    return;
  }
  if (!member || !member.uid) {
    showToast("Invalid member data", "error");
    return;
  }

  const idInput = document.getElementById("editMemberId");
  if (idInput) idInput.value = member.uid;

  const preview = document.getElementById("editMemberProfilePreview");
  if (preview) {
    preview.textContent = "";
    if (member.profileImageUrl) {
      const img = document.createElement("img");
      img.src = member.profileImageUrl;
      img.alt = member.fullName || "Member";
      preview.appendChild(img);
    } else {
      preview.textContent = member.fullName
        ? member.fullName.split(" ").map((n) => n[0]).join("").toUpperCase().substring(0, 2)
        : "??";
    }
  }

  const callerRole = selectedGroupRole();
  const isSenior = callerRole === "senior_admin";

  const fields = document.getElementById("editFormFields");
  if (fields) {
    fields.textContent = "";
    fields.appendChild(buildEditFields(member, isSenior, callerRole));
  }

  showModal("editMemberModal");
}

/**
 * Personal details (members.update), email (members.changeEmail: admin and
 * chair only, plain members of this group only, re-checked on the server),
 * role (senior_admin only) and status (admin+). Money and join date are not here.
 */
function buildEditFields(member, isSenior, callerRole) {
  const frag = document.createDocumentFragment();

  const personal = el("div", "form-section");
  const personalTitle = el("h4", "form-section-title");
  personalTitle.textContent = "Personal details";
  personal.appendChild(personalTitle);
  personal.appendChild(textField("editMemberName", "Full name", member.fullName || ""));

  const emailGroup = textField("editMemberEmail", "Email", member.email || "", "email");
  const emailInput = emailGroup.querySelector("input");
  const emailNote = el("p", "form-hint");
  const canChangeEmail = (callerRole === "admin" || callerRole === "senior_admin") && member.role === "member";
  if (canChangeEmail) {
    emailNote.textContent = "The member gets an email about this change.";
  } else {
    emailInput.disabled = true;
    emailNote.textContent = member.role === "member"
      ? "Only an admin or the chair can change a member's email."
      : "Admins, treasurers and the chair change their own email in Settings.";
  }
  emailGroup.appendChild(emailNote);
  personal.appendChild(emailGroup);

  personal.appendChild(textField("editMemberPhone", "Phone", member.phone || "", "tel"));
  personal.appendChild(textField("editMemberWhatsApp", "WhatsApp", member.whatsappNumber || "", "tel"));
  PERSONAL_FIELD_DEFS.forEach(([id, memberKey, label]) => {
    personal.appendChild(textField(id, label, member[memberKey] || ""));
  });
  personal.appendChild(textField("editMemberDob", "Date of birth", dateOnly(member.dateOfBirth), "date"));
  frag.appendChild(personal);

  frag.appendChild(buildKycDetails(member));
  frag.appendChild(buildLoanLimits(member, callerRole));

  const section = el("div", "form-section");
  const title = el("h4", "form-section-title");
  title.textContent = "Role & Status";
  section.appendChild(title);

  const row = el("div", "form-row");

  // Role (senior_admin only)
  const roleGroup = el("div", "form-group");
  const roleLabel = el("label", "form-label");
  roleLabel.textContent = "Role";
  const roleSelect = document.createElement("select");
  roleSelect.className = "form-select";
  roleSelect.id = "editMemberRole";
  [["member", "Member"], ["admin", "Admin"], ["treasurer", "Treasurer"], ["senior_admin", "Chair"]]
    .forEach(([val, text]) => {
      const opt = document.createElement("option");
      opt.value = val;
      opt.textContent = text;
      if (member.role === val) opt.selected = true;
      roleSelect.appendChild(opt);
    });
  if (!isSenior) {
    roleSelect.disabled = true;
    roleSelect.title = "Only a senior admin can change roles";
  }
  roleGroup.append(roleLabel, roleSelect);

  // Status (admin+)
  const statusGroup = el("div", "form-group");
  const statusLabel = el("label", "form-label");
  statusLabel.textContent = "Status";
  const statusSelect = document.createElement("select");
  statusSelect.className = "form-select";
  statusSelect.id = "editMemberStatus";
  [["active", "Active"], ["inactive", "Inactive"], ["suspended", "Suspended"]]
    .forEach(([val, text]) => {
      const opt = document.createElement("option");
      opt.value = val;
      opt.textContent = text;
      if (member.status === val) opt.selected = true;
      statusSelect.appendChild(opt);
    });
  statusGroup.append(statusLabel, statusSelect);

  row.append(roleGroup, statusGroup);
  section.appendChild(row);

  if (!isSenior) {
    const note = el("p", "help-text");
    note.textContent = "You can change a member's status. Only a senior admin can change roles.";
    note.style.cssText = "font-size: var(--bn-text-xs); color: var(--bn-gray); margin-top: var(--bn-space-2);";
    section.appendChild(note);
  }

  frag.appendChild(section);
  return frag;
}

/**
 * KYC fields (B20) — guarantor, collateral, ID, next-of-kin. All optional: an
 * admin can leave this whole disclosure untouched (skip) or fill in only some
 * fields (override just those). Collapsed by default so it doesn't clutter the
 * primary role/status edit flow.
 */
// users-table personal fields (members.list returns them for admins).
const PERSONAL_FIELD_DEFS = [
  ["editMemberAddress", "address", "Address"],
  ["editMemberNationality", "nationality", "Nationality"],
  ["editMemberOccupation", "occupation", "Occupation"],
];

/** "1990-05-01 00:00:00" -> "1990-05-01" (the date input's value); "" when empty. */
function dateOnly(value) {
  return value ? String(value).slice(0, 10) : "";
}

const KYC_FIELD_DEFS = [
  ["editMemberGuarantorName", "guarantorName", "Guarantor Name"],
  ["editMemberGuarantorPhone", "guarantorPhone", "Guarantor Phone"],
  ["editMemberGuarantorRelationship", "guarantorRelationship", "Guarantor Relationship"],
  ["editMemberGuarantorAddress", "guarantorAddress", "Guarantor Address"],
  ["editMemberCollateralDescription", "collateralDescription", "Collateral Description"],
  ["editMemberIdType", "idType", "ID Type"],
  ["editMemberIdNumber", "idNumber", "ID Number"],
  ["editMemberNextOfKinName", "nextOfKinName", "Next of Kin Name"],
  ["editMemberNextOfKinPhone", "nextOfKinPhone", "Next of Kin Phone"],
  ["editMemberNextOfKinRelationship", "nextOfKinRelationship", "Next of Kin Relationship"],
];

function buildKycDetails(member) {
  const details = document.createElement("details");
  details.className = "form-section";
  details.id = "editMemberKycDetails";

  const summary = document.createElement("summary");
  summary.className = "form-section-title";
  summary.textContent = "ID, next of kin and guarantor (optional)";
  details.appendChild(summary);

  const note = el("p", "help-text");
  note.textContent = "Leave any of these blank to skip. Only the fields you change are saved.";
  note.style.cssText = "font-size: var(--bn-text-xs); color: var(--bn-gray); margin: var(--bn-space-2) 0;";
  details.appendChild(note);

  KYC_FIELD_DEFS.forEach(([id, memberKey, label]) => {
    details.appendChild(textField(id, label, member[memberKey] || "", /Phone$/.test(memberKey) ? "tel" : "text"));
  });

  return details;
}

/**
 * LIMITS_PLAN (owner 2026-12-10): this member's own loan limits, saved through members.loanLimits (admin and
 * chair only, re-checked on the server). Blank = the group's rule. The server checks every value.
 */
function buildLoanLimits(member, callerRole) {
  const section = el("div", "form-section");
  section.id = "editMemberLoanLimits";
  const title = el("h4", "form-section-title");
  title.textContent = "Loan limits";
  section.appendChild(title);

  // Same rules the server enforces: admin/chair only, never your own, only the chair acts on a chair.
  const isSelf = member.uid === currentUser?.uid;
  const chairTarget = member.role === "senior_admin" && callerRole !== "senior_admin";
  const canSet = (callerRole === "admin" || callerRole === "senior_admin") && !isSelf && !chairTarget;
  const row = el("div", "form-row");
  const amountGroup = textField("editMemberMaxLoanAmount", "Max amount per loan (MWK)", member.maxLoanAmount ?? "");
  const amountInput = amountGroup.querySelector("input");
  amountInput.inputMode = "decimal";
  const countGroup = textField("editMemberMaxActiveLoans", "Max loans at once",
    member.maxActiveLoans == null ? "" : String(member.maxActiveLoans), "number");
  const countInput = countGroup.querySelector("input");
  countInput.min = "1";
  countInput.step = "1";
  if (!canSet) {
    amountInput.disabled = true;
    countInput.disabled = true;
  }
  row.append(amountGroup, countGroup);
  section.appendChild(row);

  const hint = el("p", "form-hint");
  hint.id = "editMemberLoanLimitsHint";
  hint.textContent = canSet
    ? "Leave blank to use the group rule."
    : isSelf
      ? "Another admin must change your own loan limits."
      : chairTarget
        ? "Only the chair can change a chair's loan limits."
        : "Only an admin or the chair can change loan limits.";
  section.appendChild(hint);
  if (canSet) fillLoanLimitHint(hint);
  return section;
}

/** "Leave blank to use the group rule (MWK X / N loans)", from rules.get. Display only. */
async function fillLoanLimitHint(hint) {
  const groupId = selectedGroupId;
  try {
    const rules = await apiGet("rules.get", { groupId });
    if (!hint.isConnected || groupId !== selectedGroupId) return;
    const raw = rules?.loanRulesMaxLoanAmount;
    // 0.00 (or nothing) is the group's stored "no limit per loan"; never shown as MWK 0.
    const noCap = raw == null || /^\s*0*(\.0*)?\s*$/.test(String(raw));
    const amountText = noCap ? "no limit per loan" : formatCurrency(raw);
    const count = rules?.loanRulesMaxActiveLoansByMember ?? 1;
    hint.textContent = `Leave blank to use the group rule (${amountText} / ${count} ${Number(count) === 1 ? "loan" : "loans"}).`;
  } catch {
    // Keep the plain hint; the server still applies the group rule.
  }
}

async function handleEditMember(e) {
  e.preventDefault();
  const uid = document.getElementById("editMemberId")?.value;
  if (!uid || !selectedGroupId) return;

  const roleSelect = document.getElementById("editMemberRole");
  const statusSelect = document.getElementById("editMemberStatus");
  const newRole = roleSelect?.value;
  const newStatus = statusSelect?.value;

  const original = allMembers.find((m) => m.uid === uid);
  if (!original) {
    showToast("Member not found", "error");
    return;
  }

  const roleChanged = !roleSelect?.disabled && newRole && newRole !== original.role;
  const statusChanged = newStatus && newStatus !== original.status;

  // Profile fields (members.update whitelist = exactly these three + profileImageUrl).
  const newName = document.getElementById("editMemberName")?.value.trim();
  const newPhone = document.getElementById("editMemberPhone")?.value.trim();
  const newWhatsApp = document.getElementById("editMemberWhatsApp")?.value.trim();

  if (newName !== undefined && newName === "") {
    showToast("Full name cannot be empty", "error");
    return;
  }

  const profileChanges = {};
  if (newName !== undefined && newName !== (original.fullName || "")) profileChanges.fullName = newName;
  if (newPhone !== undefined && newPhone !== (original.phone || "")) profileChanges.phone = newPhone;
  if (newWhatsApp !== undefined && newWhatsApp !== (original.whatsappNumber || "")) profileChanges.whatsappNumber = newWhatsApp;

  // Personal + KYC fields — only send the ones the admin actually changed from
  // what was loaded, so an untouched field sends nothing.
  [...PERSONAL_FIELD_DEFS, ...KYC_FIELD_DEFS].forEach(([id, memberKey]) => {
    const input = document.getElementById(id);
    if (!input) return;
    const newValue = input.value.trim();
    if (newValue !== (original[memberKey] || "")) profileChanges[memberKey] = newValue;
  });
  const dobInput = document.getElementById("editMemberDob");
  if (dobInput && dobInput.value !== dateOnly(original.dateOfBirth)) profileChanges.dateOfBirth = dobInput.value;

  const profileChanged = Object.keys(profileChanges).length > 0;

  // Email goes through its own endpoint (members.changeEmail), never members.update.
  const emailInput = document.getElementById("editMemberEmail");
  const newEmail = emailInput && !emailInput.disabled ? emailInput.value.trim().toLowerCase() : "";
  const emailChanged = newEmail !== "" && newEmail !== (original.email || "").trim().toLowerCase();
  if (emailInput && !emailInput.disabled && newEmail === "") {
    showToast("Email cannot be empty", "error");
    return;
  }

  // Loan limits (members.loanLimits): only the ones changed from what was loaded. "" clears to the group rule.
  const limitChanges = {};
  const maxAmountInput = document.getElementById("editMemberMaxLoanAmount");
  if (maxAmountInput && !maxAmountInput.disabled) {
    const v = maxAmountInput.value.trim();
    if (v !== String(original.maxLoanAmount ?? "")) limitChanges.maxLoanAmount = v;
  }
  const maxCountInput = document.getElementById("editMemberMaxActiveLoans");
  if (maxCountInput && !maxCountInput.disabled) {
    const v = maxCountInput.value.trim();
    if (v !== (original.maxActiveLoans == null ? "" : String(original.maxActiveLoans))) limitChanges.maxActiveLoans = v;
  }
  const limitsChanged = Object.keys(limitChanges).length > 0;

  if (!roleChanged && !statusChanged && !profileChanged && !emailChanged && !limitsChanged) {
    closeEditMemberModal();
    showToast("No changes to save.", "info");
    return;
  }

  showLoading(true);
  try {
    // Profile → status → role. Each is a separate, independently authorised call
    // (profile+status are admin+, role is senior_admin-only, all re-checked server-side).
    if (profileChanged) {
      await apiPost("members.update", {groupId: selectedGroupId, uid, ...profileChanges});
    }
    if (emailChanged) {
      await apiPost("members.changeEmail", {groupId: selectedGroupId, uid, email: newEmail});
    }
    if (limitsChanged) {
      await apiPost("members.loanLimits", {groupId: selectedGroupId, uid, ...limitChanges});
    }
    if (statusChanged) {
      await apiPost("members.status", {groupId: selectedGroupId, uid, status: newStatus});
    }
    if (roleChanged) {
      await apiPost("members.role", {groupId: selectedGroupId, uid, role: newRole});
    }
    closeEditMemberModal();
    showToast(emailChanged ? "Member updated. Both email addresses were told about the change." : "Member updated successfully", "success");
    await loadMembers();
  } catch (error) {
    handleApiError(error, "Failed to update member");
    // Part of the edit may already be saved (an email change whose alert failed is still a change).
    await loadMembers();
  } finally {
    showLoading(false);
  }
}

function closeEditMemberModal() {
  hideModal("editMemberModal");
}

// ── Remove (deferred — needs members.remove; status change offered via Edit) ─
function openDeleteMemberModal(member) {
  const modal = document.getElementById("deleteMemberModal");
  if (!modal) {
    showToast("Removing a member isn't available yet — set their status to Inactive via Edit instead.", "warning");
    return;
  }
  if (member.uid === currentUser?.uid) {
    showToast("You cannot remove yourself from the group. Ask another admin to remove you.", "warning");
    return;
  }
  setText("deleteMemberName", member.fullName || "this member");
  const idInput = document.getElementById("deleteMemberId");
  if (idInput) idInput.value = member.uid;
  showModal("deleteMemberModal");
}

function closeDeleteMemberModal() {
  hideModal("deleteMemberModal");
}

async function confirmDeleteMember() {
  const uid = document.getElementById("deleteMemberId")?.value;
  if (!uid || !selectedGroupId) return;

  if (uid === currentUser?.uid) {
    showToast("You cannot remove yourself from the group.", "error");
    closeDeleteMemberModal();
    return;
  }

  showLoading(true);
  closeDeleteMemberModal();
  try {
    await apiPost("members.remove", {groupId: selectedGroupId, uid});
    showToast("Member removed successfully", "success");
    await loadMembers();
  } catch (error) {
    // The server refuses to DELETE a member who has any loan/payment/repayment
    // history (409) — the honest fix is deactivation, not deletion.
    if (error instanceof ApiError && error.status === 409) {
      showToast(
        error.message || "This member has financial history — set their status to Inactive via Edit instead.",
        "warning",
      );
    } else {
      handleApiError(error, "Failed to remove member");
    }
  } finally {
    showLoading(false);
  }
}

// ── Send password reset email (members.sendPasswordReset) ───────────────────
async function sendPasswordResetEmail(member, btn) {
  if (!selectedGroupId || !member?.uid) return;
  const name = member.fullName || "this member";
  if (!window.confirm(`Send a password reset email to ${name}? They get a link to choose a new password themselves.`)) {
    return;
  }
  btn.disabled = true; // a double click would spend 2 of the 3 sends allowed per 15 minutes
  try {
    const res = await apiPost("members.sendPasswordReset", {groupId: selectedGroupId, uid: member.uid});
    showToast(`Reset email sent to ${res.sentTo}`, "success");
  } catch (error) {
    handleApiError(error, "Could not send the reset email");
  } finally {
    btn.disabled = false;
  }
}

// ── Helpers ─────────────────────────────────────────────────────────────────
function el(tag, className) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  return node;
}

function setText(id, value) {
  const node = document.getElementById(id);
  if (node) node.textContent = String(value);
}

/** A labelled text input inside a .form-group, built with no innerHTML. */
function textField(id, label, value, type = "text") {
  const group = el("div", "form-group");
  const lab = el("label", "form-label");
  lab.textContent = label;
  lab.htmlFor = id;
  const input = document.createElement("input");
  input.type = type;
  input.className = "form-input";
  input.id = id;
  input.value = value || "";
  group.append(lab, input);
  return group;
}

function showModal(id) {
  const modal = document.getElementById(id);
  if (!modal) return;
  modal.classList.add("active");
  modal.classList.remove("hidden");
  modal.style.display = "flex";
  document.body.style.overflow = "hidden";
}

function hideModal(id) {
  const modal = document.getElementById(id);
  if (!modal) return;
  modal.classList.remove("active");
  modal.classList.add("hidden");
  modal.style.display = "none";
  document.body.style.overflow = "";
}

function showLoading(show) {
  const overlay = document.getElementById("loadingOverlay");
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
  const container = document.getElementById("toastContainer");
  if (!container) {
    // No alert() — keep to the app's toast contract; degrade silently to console.
    console.log(`[${type}] ${message}`);
    return;
  }
  const toast = document.createElement("div");
  toast.className = `toast toast-${type}`;

  const span = document.createElement("span");
  span.textContent = message;
  const close = document.createElement("button");
  close.className = "toast-close";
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

/* ── Member exit: termination and death ──────────────────────────────────────
   Two deliberately separate steps, mirroring the API:

     lifecycle.exit    — records WHAT HAPPENED. Moves no money.
     lifecycle.settle  — pays a DECEASED member's estate and removes that money
                         from the group. Deceased only; a terminated member is
                         paid by the cycle-end share-out, where the admin sets
                         the final figure.

   Every figure shown here is a formatted string from lifecycle.preview. This
   file computes no money — it only chooses which of the server's own numbers to
   display for the reason the admin has picked.

   The server gates all three endpoints to senior_admin. Any role check here is
   UX (do not offer what will be refused), never the gate.
──────────────────────────────────────────────────────────────────────────── */

/** The member the exit/settle modals are currently acting on. */
let exitTarget = null;
/** Last lifecycle.preview payload, so switching reason needs no new request. */
let exitPreview = null;

/**
 * One labelled line in the consequence panel.
 * @param {string} label
 * @param {string} value already formatted by the server
 * @param {"out"|"total"|""} tone
 * @return {HTMLElement}
 */
function exitLine(label, value, tone) {
  const row = el("div", "exit-line");
  const l = el("span", "exit-line-label");
  l.textContent = label;
  const v = el("span", "exit-line-value" + (tone === "out" ? " is-out" : tone === "total" ? " is-total" : ""));
  // The server sends a bare money string ("100000.00"). Formatted here so the
  // admin authorising a payout reads MWK 100,000.00, not a raw decimal.
  v.textContent = formatCurrency(value);
  row.append(l, v);
  return row;
}

/**
 * Redraw the consequence panel for whichever reason is selected. Reads only the
 * cached preview, so changing the reason costs no request.
 */
function renderExitConsequence() {
  const host = document.getElementById("exitConsequence");
  const reasonEl = document.getElementById("exitReason");
  const paidToGroup = document.getElementById("exitPaidToGroup");
  if (!host || !reasonEl) return;

  const reason = reasonEl.value;
  // "Paid to" only means anything when someone else receives the money.
  if (paidToGroup) paidToGroup.hidden = reason !== "deceased";

  host.replaceChildren();
  if (!exitPreview) {
    const p = el("p", "exit-note");
    p.textContent = "Checking what this member is owed…";
    host.appendChild(p);
    return;
  }

  const ent = exitPreview.entitlement || {};
  const loan = exitPreview.outstandingLoan || {};

  if (reason === "deceased") {
    const d = exitPreview.ifDeceased || {};
    host.appendChild(exitLine("Savings returned", d.savingsReturned || "0.00", ""));
    host.appendChild(exitLine("Interest share", d.interestRefund || "0.00", ""));
    if (Number(d.penaltyShare) > 0) {
      host.appendChild(exitLine("Penalty share", d.penaltyShare, ""));
    }
    host.appendChild(exitLine("Paid to next of kin", d.payout || "0.00", "total"));
    if (Number(d.loanWrittenOff) > 0) {
      host.appendChild(exitLine("Loan written off (a loss to the group)", d.loanWrittenOff, "out"));
    }
    const note = el("p", "exit-note");
    note.textContent = d.note || "";
    host.appendChild(note);
    return;
  }

  // Terminated / resigned — nothing is paid now.
  const t = exitPreview.ifTerminated || {};
  host.appendChild(exitLine("Owed at cycle end (today's figure)", ent.total || "0.00", "total"));
  if (Number(loan.total) > 0) {
    host.appendChild(exitLine("Loan they still owe", loan.total, "out"));
  }
  const note = el("p", "exit-note");
  note.textContent = t.note || "";
  host.appendChild(note);

  if (ent.returnsCapital === false) {
    const cap = el("p", "exit-note");
    cap.textContent = "This group does not return savings at cycle end, so the figure above is "
      + "their share of interest and penalties only.";
    host.appendChild(cap);
  }
}

/**
 * Open the exit modal for one member and load what it would cost.
 * @param {Object} member
 */
async function openMemberExitModal(member) {
  const modal = document.getElementById("memberExitModal");
  if (!modal) return;

  if (member.uid === (currentUser && currentUser.uid)) {
    showToast("You cannot record your own exit. Ask another senior admin.", "warning");
    return;
  }

  exitTarget = member;
  exitPreview = null;
  setText("exitMemberName", member.fullName || "This member");
  const reasonEl = document.getElementById("exitReason");
  if (reasonEl) reasonEl.value = "terminated";
  ["exitDate", "exitPaidTo", "exitNotes"].forEach((id) => {
    const f = document.getElementById(id);
    if (f) f.value = "";
  });
  renderExitConsequence();
  modal.classList.add("open");
  modal.style.display = "flex";

  try {
    exitPreview = await apiGet("lifecycle.preview", {
      groupId: selectedGroupId,
      uid: member.uid,
    });
  } catch (e) {
    exitPreview = null;
    const host = document.getElementById("exitConsequence");
    if (host) {
      host.replaceChildren();
      const p = el("p", "exit-note");
      // Never imply a figure we could not confirm.
      p.textContent = (e instanceof ApiError && e.status === 403)
        ? "Only a senior admin can record a member exit."
        : "We could not work out what this member is owed just now.";
      host.appendChild(p);
    }
    return;
  }
  renderExitConsequence();
}

/** Close both exit modals. */
function closeExitModals() {
  ["memberExitModal", "settleEstateModal"].forEach((id) => {
    const m = document.getElementById(id);
    if (m) { m.classList.remove("open"); m.style.display = "none"; }
  });
}

/** POST the exit. Records only — never pays. */
async function submitMemberExit() {
  if (!exitTarget) return;
  const btn = document.getElementById("confirmMemberExit");
  const reason = (document.getElementById("exitReason") || {}).value || "terminated";
  const payload = {
    groupId: selectedGroupId,
    uid: exitTarget.uid,
    reason,
    exitDate: (document.getElementById("exitDate") || {}).value || "",
    notes: (document.getElementById("exitNotes") || {}).value || "",
    paidTo: (document.getElementById("exitPaidTo") || {}).value || "",
  };

  if (btn) { btn.disabled = true; btn.textContent = "Recording…"; }
  try {
    const res = await apiPost("lifecycle.exit", payload);
    closeExitModals();
    showToast(res.message || "Exit recorded.", "success");
    await loadMembers();
    // A death needs its estate settling, so go straight there rather than
    // leaving the admin to remember a second step.
    if (res.settlementRequired) {
      openSettleEstateModal(Object.assign({}, exitTarget, { status: "deceased" }));
    }
  } catch (e) {
    showToast(e instanceof ApiError ? e.message : "Could not record the exit.", "error");
  } finally {
    if (btn) { btn.disabled = false; btn.textContent = "Member leaves"; }
  }
}

/**
 * Open the estate-settlement confirmation for a deceased member.
 * @param {Object} member
 */
async function openSettleEstateModal(member) {
  const modal = document.getElementById("settleEstateModal");
  if (!modal) return;

  exitTarget = member;
  setText("settleMemberName", member.fullName || "This member");
  const host = document.getElementById("settleBreakdown");
  if (host) {
    host.replaceChildren();
    const p = el("p", "exit-note");
    p.textContent = "Working out what the estate is owed…";
    host.appendChild(p);
  }
  modal.classList.add("open");
  modal.style.display = "flex";

  try {
    exitPreview = await apiGet("lifecycle.preview", {
      groupId: selectedGroupId,
      uid: member.uid,
    });
  } catch (e) {
    if (host) {
      host.replaceChildren();
      const p = el("p", "exit-note");
      p.textContent = "We could not work out what the estate is owed just now.";
      host.appendChild(p);
    }
    return;
  }

  const d = exitPreview.ifDeceased || {};
  if (host) {
    host.replaceChildren();
    host.appendChild(exitLine("Savings returned", d.savingsReturned || "0.00", ""));
    host.appendChild(exitLine("Interest share", d.interestRefund || "0.00", ""));
    if (Number(d.penaltyShare) > 0) {
      host.appendChild(exitLine("Penalty share", d.penaltyShare, ""));
    }
    host.appendChild(exitLine("Total to pay", d.payout || "0.00", "total"));
    if (Number(d.loanWrittenOff) > 0) {
      host.appendChild(exitLine("Loan written off (a loss to the group)", d.loanWrittenOff, "out"));
    }
  }
}

/** POST the settlement. This is the step that moves money. */
async function submitSettleEstate() {
  if (!exitTarget || !exitPreview) return;
  const btn = document.getElementById("confirmSettleEstate");
  // The server re-computes and refuses if this no longer matches — that is what
  // makes a stale panel fail loudly instead of paying an unapproved figure.
  const confirmAmount = (exitPreview.ifDeceased || {}).payout;

  if (btn) { btn.disabled = true; btn.textContent = "Paying…"; }
  try {
    const res = await apiPost("lifecycle.settle", {
      groupId: selectedGroupId,
      uid: exitTarget.uid,
      confirmAmount,
      paidTo: (document.getElementById("exitPaidTo") || {}).value || "",
    });
    closeExitModals();
    showToast("Estate settled — " + res.paidOut + " paid out.", "success");
    await loadMembers();
  } catch (e) {
    showToast(e instanceof ApiError ? e.message : "Could not settle the estate.", "error");
  } finally {
    if (btn) { btn.disabled = false; btn.textContent = "Pay the estate"; }
  }
}

/** Wire the exit modals. Called once from init. */
function setupMemberExit() {
  const r = document.getElementById("exitReason");
  if (r) r.addEventListener("change", renderExitConsequence);
  const c = document.getElementById("confirmMemberExit");
  if (c) c.addEventListener("click", submitMemberExit);
  const s = document.getElementById("confirmSettleEstate");
  if (s) s.addEventListener("click", submitSettleEstate);
  ["closeMemberExitModal", "cancelMemberExit", "closeSettleEstateModal", "cancelSettleEstate"]
    .forEach((id) => {
      const b = document.getElementById(id);
      if (b) b.addEventListener("click", closeExitModals);
    });
}
