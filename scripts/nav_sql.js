/**
 * nav_sql.js — session-based navigation module for the SQL/PHP era.
 *
 * Single entry point that covers both the user-sidebar shell and the admin
 * sidebar/topbar/mobile-nav (both built on the shared renderSidebarNav()),
 * replacing shared-top-nav.js, unified-navigation.js, and admin-layout.js
 * for ported (_sql.js) pages. All 6 user pages use the "user-sidebar"
 * variant; the legacy "user" variant name is kept only as an alias to the
 * same sidebar shell, in case a stray/legacy page still declares it.
 *
 * Navigation is full-page (anchor href) by default. A pilot SPA content
 * router (scripts/spa-router.js) is bootstrapped from initNav() below and
 * takes over same-app navigation ONLY between the 3 whitelisted pages it
 * knows about (see PAGE_CONFIG in that file); every other page still
 * navigates the normal way, and every converted page's init() still starts
 * with `await requireSession()`, router-driven or not.
 *
 * Imports: api.js for the session/logout calls, and spa-router.js (imported
 * statically so its module-eval side effect — window.__bnSpa = true — lands
 * before any page's own DOMContentLoaded fires). Role/name shown here is UX
 * only — the server (require_role()) is the real gate.
 */

import {
  getSession,
  logout as apiLogout,
  listMyGroups,
  apiGet,
  apiPost,
  ApiError,
  redirectToLogin,
} from "./api.js";
import {imageProblem, postImageForm, safeLocalPath} from "./image_upload.js?v=20261204";
import {initSpaRouter} from "./spa-router.js?v=20261225";
import {formatDate} from "./ui.js?v=20261231";
import {initializeNotifications, cleanupNotifications} from "./notifications-handler_sql.js";

const LOGIN_URL = "../login.html";

/** Roles that route into the admin dashboard on group switch. */
const ADMIN_ROLES = ["admin", "senior_admin", "treasurer"];

/** Static icon markup — no interpolated data, safe as innerHTML. */
const ICONS = {
  logo: `<path d="M12 2L2 7l10 5 10-5-10-5z"/><path d="M2 17l10 5 10-5"/><path d="M2 12l10 5 10-5"/>`,
  grid: `<rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><line x1="12" y1="8" x2="12" y2="16"/><line x1="8" y1="12" x2="16" y2="12"/>`,
  bell: `<path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/>`,
  logout: `<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>`,
  burger: `<span></span><span></span><span></span>`,
  close: `<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>`,
  dashboard: `<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>`,
  settings: `<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/>`,
  loans: `<line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>`,
  payments: `<rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/>`,
  members: `<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>`,
  analytics: `<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/>`,
  switchUser: `<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>`,
  messages: `<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>`,
  activity: `<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>`,
  rules: `<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="16" y2="17"/><line x1="8" y1="9" x2="10" y2="9"/>`,
};

/** Nav items shared by the admin sidebar and admin mobile bottom-nav. */
/**
 * Admin sidebar. A `{section: "..."}` entry renders a heading rather than a
 * link, so related pages read as a group instead of a flat list of fourteen.
 *
 * SEVEN of these were fully built, routed and working but had NO nav entry at
 * all — Rules, Financial Reports, Contributions, Seed Money, Interest &
 * Penalties, Approvals and Broadcast were reachable only by typing the URL.
 * Anything added here must also be registered in PAGE_CONFIG (spa-router.js)
 * and carry the data-nav-* body attributes, or the page loads and does nothing.
 */
const ADMIN_NAV_ITEMS = [
  {nav: "dashboard", label: "Dashboard", href: "admin_dashboard.html", icon: ICONS.dashboard},
  {nav: "analytics", label: "Analytics", href: "analytics.html", icon: ICONS.analytics},
  {nav: "shareout", label: "Share-out", href: "cycle_shareout.html", icon: ICONS.analytics},

  {section: "Money"},
  {nav: "payments", label: "Payments", href: "manage_payments.html", icon: ICONS.payments},
  {nav: "sheet", label: "Sheet view", href: "group_sheet.html", icon: ICONS.payments},
  {nav: "loans", label: "Loans", href: "manage_loans.html", icon: ICONS.loans},
  {nav: "contributions", label: "Contributions", href: "contributions_overview.html", icon: ICONS.payments},
  {nav: "seed-money", label: "Seed money", href: "seed_money_overview.html", icon: ICONS.payments},
  {nav: "reports", label: "Reports", href: "financial_reports.html", icon: ICONS.analytics},

  {section: "Admin"},
  {nav: "members", label: "Members", href: "manage_members.html", icon: ICONS.members},
  {nav: "activity", label: "Activity", href: "activity.html", icon: ICONS.activity},
  {nav: "approvals", label: "Invite members", href: "approve_registrations.html", icon: ICONS.members},
  {nav: "rules", label: "Rules", href: "manage_rules.html", icon: ICONS.rules},
  {nav: "broadcast", label: "Broadcast", href: "broadcast_notifications.html", icon: ICONS.messages},
  {nav: "settings", label: "Settings", href: "settings.html", icon: ICONS.settings},
];

/** Nav items for the user-sidebar variant (dormant until pages opt in). */

/* QUICK ACTIONS for the member side, defined ONCE here so every user page
   carries the identical set. They used to exist only on user_dashboard, which
   donated its own hero buttons into the drawer — so the actions simply did not
   exist anywhere else, and a member on Contacts or Rules had no way back to
   "Upload Payment" without navigating home first.
   Every entry is a NAVIGATION, never a modal trigger: the modals live on the
   dashboard, so an action that needs one deep-links to it (?open=...) and the
   dashboard opens it on arrival. A button that silently does nothing off its
   home page is worse than no button. */
const USER_QUICK_ACTIONS = [
  {label: "Request Loan", href: "user_dashboard.html?open=loan-request"},
  {label: "Upload Payment", href: "user_dashboard.html?open=upload-payment"},
  {label: "My Loans", href: "loan_payments.html"},
  {label: "Analytics", href: "user_analytics.html"},
  {label: "Members", href: "contacts.html"},
  {label: "Rules", href: "view_rules.html"},
];

const USER_SIDEBAR_NAV_ITEMS = [
  {nav: "user_dashboard", label: "Dashboard", href: "user_dashboard.html", icon: ICONS.dashboard},
  {nav: "user_analytics", label: "Analytics", href: "user_analytics.html", icon: ICONS.analytics},
  {nav: "loan_payments", label: "Loan payments", href: "loan_payments.html", icon: ICONS.payments},
  {nav: "contacts", label: "Contacts", href: "contacts.html", icon: ICONS.members},
  {nav: "activity", label: "Activity", href: "activity.html", icon: ICONS.activity},
  {nav: "messages", label: "Messages", href: "messages.html", icon: ICONS.messages},
  {nav: "view_rules", label: "Rules", href: "view_rules.html", icon: ICONS.rules},
  {nav: "settings", label: "Settings", href: "settings.html", icon: ICONS.settings},
];

/**
 * The top-bar title IS the nav label (owner 2026-12-07: "top bar = nav label, no second h1"). One source: the
 * nav item lists above. A page that is not in a nav list falls back to the title it passed.
 * @param {string} activePage Nav identifier ("payments", "user_dashboard", ...).
 * @param {string} [fallback] Title to use when no nav item matches.
 * @return {string}
 */
export function navLabel(activePage, fallback = "") {
  const all = ADMIN_NAV_ITEMS.concat(USER_SIDEBAR_NAV_ITEMS);
  const hit = all.find((item) => item.nav && item.nav === activePage);
  return hit ? hit.label : fallback;
}

/**
 * Build an SVG element from a static icon key. Never pass user data here.
 * @param {string} key Key into ICONS.
 * @param {string} [size] Width/height attribute value.
 * @return {SVGElement} The svg element.
 */
function svgIcon(key, size = "20") {
  const svg = document.createElementNS("http://www.w3.org/2000/svg", "svg");
  svg.setAttribute("width", size);
  svg.setAttribute("height", size);
  svg.setAttribute("viewBox", "0 0 24 24");
  svg.setAttribute("fill", "none");
  svg.setAttribute("stroke", "currentColor");
  svg.setAttribute("stroke-width", "2");
  svg.setAttribute("stroke-linecap", "round");
  svg.setAttribute("stroke-linejoin", "round");
  svg.setAttribute("aria-hidden", "true");
  svg.setAttribute("focusable", "false");
  // Support both key lookup (e.g. "dashboard") and direct path strings
  // (e.g. when nav items store ICONS.dashboard directly).
  svg.innerHTML = ICONS[key] || key || "";
  return svg;
}

/**
 * Compute initials from a full name, safely (no HTML involved).
 * @param {string} fullName Display name.
 * @return {string} Up to two uppercase initials.
 */
function initialsFrom(fullName) {
  // Initials come from letters only, so "[TEST] Quick Chair" gives "TC" in the avatar, not "[Q".
  const lead = (w) => (String(w).match(/\p{L}/u) || [""])[0].toUpperCase();
  const parts = String(fullName || "").trim().split(/\s+/).filter((w) => lead(w));
  if (parts.length === 0) return "U";
  const first = lead(parts[0]);
  const last = parts.length > 1 ? lead(parts[parts.length - 1]) : "";
  return (first + last) || "U";
}

/**
 * Clear local session UX state and send the user to the login page. Called
 * unconditionally after a logout attempt, whether or not the server call
 * succeeded — never leave a user sitting on a signed-in page.
 */
function clearLocalSessionAndRedirect() {
  try {
    sessionStorage.removeItem("selectedGroupId");
    sessionStorage.removeItem("isAdmin");
    sessionStorage.removeItem("viewMode");
    sessionStorage.removeItem("userRole");
    localStorage.removeItem("selectedGroupId");
    localStorage.removeItem("userEmail");
  } catch (storageError) {
    // Storage may be unavailable (private browsing); ignore and continue.
  }
  window.location.href = LOGIN_URL;
}

/**
 * Perform logout via api.js, then redirect regardless of outcome.
 * @return {Promise<void>}
 */
async function handleLogout() {
  try {
    await apiLogout();
  } catch (error) {
    // Server call failed/rejected — still clear local state below.
  } finally {
    clearLocalSessionAndRedirect();
  }
}

/**
 * Show a toast notification. Message is rendered via textContent, so callers
 * may safely pass dynamic/user-influenced strings.
 * @param {string} message Text to display.
 * @param {string} [type] One of success|warning|danger|info.
 * @param {number} [duration] Milliseconds before auto-dismiss.
 */
export function showToast(message, type = "success", duration = 4000) {
  let container = document.getElementById("toastContainer");
  if (!container) {
    container = document.createElement("div");
    container.className = "toast-container";
    container.id = "toastContainer";
    document.body.appendChild(container);
  }

  const iconChar = {success: "✓", warning: "⚠", danger: "✕", info: "ℹ"}[type] || "ℹ";

  const toast = document.createElement("div");
  toast.className = `toast ${type}`;

  const iconEl = document.createElement("div");
  iconEl.className = "toast-icon";
  iconEl.textContent = iconChar;

  const contentEl = document.createElement("div");
  contentEl.className = "toast-content";
  const messageEl = document.createElement("p");
  messageEl.className = "toast-message";
  messageEl.textContent = message;
  contentEl.appendChild(messageEl);

  const closeBtn = document.createElement("button");
  closeBtn.className = "toast-close";
  closeBtn.type = "button";
  closeBtn.setAttribute("aria-label", "Dismiss");
  closeBtn.textContent = "×";
  closeBtn.addEventListener("click", () => toast.remove());

  toast.appendChild(iconEl);
  toast.appendChild(contentEl);
  toast.appendChild(closeBtn);
  container.appendChild(toast);

  setTimeout(() => {
    toast.classList.add("exiting");
    setTimeout(() => toast.remove(), 300);
  }, duration);
}

/**
 * Upload a new profile photo with profile.avatar. The server validates the
 * image, stores it and saves the URL itself; no group is needed.
 * @param {File} file Image file to upload.
 * @return {Promise<string>} The saved image URL.
 */
async function uploadNavAvatar(file) {
  const form = new FormData();
  form.append("file", file);
  const data = await postImageForm("profile.avatar", form);
  if (!data.profileImageUrl) {
    throw new ApiError("Upload did not return a file URL.", 200, data);
  }
  return data.profileImageUrl;
}

/**
 * Show a photo (or the initials when url is empty) in the menu avatar and the
 * top-bar avatar once the nav is built (after an upload from the menu).
 * @param {string} url Image URL, or "" for initials.
 * @param {string} fullName Used for the alt text.
 */
function paintAvatars(url, fullName) {
  ["sidebarUser", "topbarAvatar"].forEach((rootId) => {
    const root = document.getElementById(rootId);
    const holder = root && (rootId === "topbarAvatar" ? root : root.querySelector(".sidebar-user-avatar"));
    if (!holder) return;
    holder.querySelectorAll("img").forEach((node) => node.remove());
    const initials = holder.querySelector("span");
    if (initials) initials.style.display = url ? "none" : "";
    if (url) {
      const img = document.createElement("img");
      img.src = url;
      img.alt = fullName || "";
      holder.insertBefore(img, holder.firstChild);
    }
  });
}

/* ============================================================
   ADMIN VARIANT — sidebar + topbar + mobile bottom nav
   ============================================================ */

/**
 * Build and inject a sidebar-shell nav (sidebar + topbar + mobile bottom-nav).
 * Shared by the admin variant and the user-sidebar variant; the caller
 * supplies which nav items, logo href, and footer "switch view" link to use.
 * @param {Object} user Session user ({fullName, role, ...}).
 * @param {Object} opts {activePage, pageTitle}
 * @param {Object} config {navItems, logoHref, footerSwitch}
 * @param {Array<Object>} config.navItems Nav item list ({nav, label, href, icon}).
 * @param {string} config.logoHref Sidebar logo link target.
 * @param {?{href: string, label: string, mobileLabel: (string|undefined)}}
 *     config.footerSwitch Optional "switch view" link rendered in the
 *     sidebar footer + mobile nav (mobileLabel overrides the shorter mobile
 *     bottom-nav text; defaults to label); pass null to omit it entirely.
 */
function renderSidebarNav(user, opts, config) {
  const {activePage = "dashboard", pageTitle = "Dashboard"} = opts;
  const {navItems, logoHref, footerSwitch} = config;

  const mainContent = document.getElementById("mainContent") || document.querySelector(".main-content");

  // Sidebar
  const sidebar = document.createElement("aside");
  sidebar.className = "sidebar";
  sidebar.id = "sidebar";

  const sidebarHeader = document.createElement("div");
  sidebarHeader.className = "sidebar-header";
  const sidebarLogo = document.createElement("a");
  sidebarLogo.href = logoHref;
  sidebarLogo.className = "sidebar-logo";
  const sidebarLogoIcon = document.createElement("div");
  sidebarLogoIcon.className = "sidebar-logo-icon";
  sidebarLogoIcon.appendChild(svgIcon("logo", "24"));
  const sidebarLogoText = document.createElement("span");
  sidebarLogoText.className = "sidebar-logo-text";
  sidebarLogoText.textContent = "Bank Nkhonde";
  // Group name under the product name; filled from groups.get by refreshSubscriptionNotice().
  const sidebarLogoCopy = document.createElement("span");
  sidebarLogoCopy.className = "sidebar-logo-copy";
  const sidebarGroupName = document.createElement("span");
  sidebarGroupName.className = "sidebar-group-name";
  sidebarGroupName.id = "sidebarGroupName";
  sidebarLogoCopy.appendChild(sidebarLogoText);
  sidebarLogoCopy.appendChild(sidebarGroupName);
  sidebarLogo.appendChild(sidebarLogoIcon);
  sidebarLogo.appendChild(sidebarLogoCopy);
  sidebarHeader.appendChild(sidebarLogo);

  /* Close affordance INSIDE the drawer. The burger that opens the drawer sits
     on the topbar (z-index --z-sticky); the open drawer (--z-fixed + 20) and
     its overlay (+10) both paint over that spot, so re-tapping the burger
     hits the drawer, not the button — the drawer could only be dismissed by
     Escape or by finding the dimmed strip beside it. Raising the burger above
     the drawer instead would float it over this very header. A close control
     in the drawer is the conventional fix and needs no z-order fight. */
  const sidebarCloseBtn = document.createElement("button");
  sidebarCloseBtn.type = "button";
  sidebarCloseBtn.className = "sidebar-close";
  sidebarCloseBtn.id = "sidebarCloseBtn";
  sidebarCloseBtn.setAttribute("aria-label", "Close menu");
  sidebarCloseBtn.appendChild(svgIcon("close", "20"));
  sidebarHeader.appendChild(sidebarCloseBtn);

  sidebar.appendChild(sidebarHeader);

  const sidebarNav = document.createElement("nav");
  sidebarNav.className = "sidebar-nav";
  navItems.forEach((item) => {
    // A section marker is a heading, not a destination.
    if (item.section) {
      const heading = document.createElement("div");
      heading.className = "sidebar-nav-section";
      heading.textContent = item.section;
      sidebarNav.appendChild(heading);
      return;
    }
    const a = document.createElement("a");
    a.href = item.href;
    const isActive = item.nav === activePage;
    a.className = "sidebar-nav-item" + (isActive ? " active" : "");
    a.setAttribute("data-nav", item.nav);
    if (isActive) a.setAttribute("aria-current", "page");
    a.appendChild(svgIcon(item.icon));
    const label = document.createElement("span");
    label.textContent = item.label;
    a.appendChild(label);
    sidebarNav.appendChild(a);
  });

  /* Quick actions in the drawer. On the MEMBER side these are now built here
     from USER_QUICK_ACTIONS, so every user page shows the same six. The slot
     also remains a landing area a page can append to (the admin side and any
     page-owned controls still work exactly as before); it collapses to nothing
     when empty. */
  const sidebarQuickActions = document.createElement("div");
  sidebarQuickActions.className = "sidebar-quick-actions";
  sidebarQuickActions.id = "sidebarQuickActions";

  if (navItems === USER_SIDEBAR_NAV_ITEMS) {
    const qaLabel = document.createElement("div");
    qaLabel.className = "sidebar-quick-actions-label";
    qaLabel.textContent = "Quick Actions";
    sidebarQuickActions.appendChild(qaLabel);

    const qaGrid = document.createElement("div");
    qaGrid.className = "sidebar-quick-actions-grid";
    for (const qa of USER_QUICK_ACTIONS) {
      const a = document.createElement("a");
      a.className = "sidebar-quick-action";
      a.href = qa.href;
      a.textContent = qa.label;
      qaGrid.appendChild(a);
    }
    sidebarQuickActions.appendChild(qaGrid);
  }

  sidebarNav.appendChild(sidebarQuickActions);

  sidebar.appendChild(sidebarNav);

  const sidebarFooter = document.createElement("div");
  sidebarFooter.className = "sidebar-footer";
  if (footerSwitch) {
    const switchUserLink = document.createElement("a");
    switchUserLink.href = footerSwitch.href;
    switchUserLink.className = "sidebar-nav-item";
    switchUserLink.title = footerSwitch.label;
    switchUserLink.appendChild(svgIcon("switchUser"));
    const switchLabel = document.createElement("span");
    switchLabel.textContent = footerSwitch.label;
    switchUserLink.appendChild(switchLabel);
    sidebarFooter.appendChild(switchUserLink);
  }

  const sidebarUser = document.createElement("div");
  sidebarUser.className = "sidebar-user";
  sidebarUser.id = "sidebarUser";
  // Click-to-change profile picture, mirroring the settings page's picker:
  // a <label> wraps a hidden file input so a click opens the OS file picker.
  // Uses its own input id (navProfilePictureInput) — the settings page's own
  // #profilePictureInput must keep working when this nav renders on that
  // same page.
  const sidebarAvatar = document.createElement("label");
  sidebarAvatar.className = "sidebar-user-avatar";
  sidebarAvatar.setAttribute("for", "navProfilePictureInput");
  sidebarAvatar.setAttribute("aria-label", "Change profile picture");
  sidebarAvatar.title = "Change profile picture";
  sidebarAvatar.tabIndex = 0;
  const sidebarInitials = document.createElement("span");
  sidebarInitials.id = "sidebarUserInitials";
  sidebarInitials.textContent = initialsFrom(user && user.fullName);
  if (user && user.profileImageUrl) {
    const sidebarImg = document.createElement("img");
    sidebarImg.src = user.profileImageUrl;
    sidebarImg.alt = (user && user.fullName) || "";
    sidebarInitials.style.display = "none";
    sidebarAvatar.appendChild(sidebarImg);
  }
  sidebarAvatar.appendChild(sidebarInitials);

  const sidebarAvatarInput = document.createElement("input");
  sidebarAvatarInput.type = "file";
  sidebarAvatarInput.accept = "image/*";
  sidebarAvatarInput.id = "navProfilePictureInput";
  sidebarAvatarInput.className = "sidebar-user-avatar-input";
  sidebarAvatar.appendChild(sidebarAvatarInput);

  // Labels aren't in the default tab order in most browsers even with a
  // `for` attribute, so tabIndex above plus this handler is what makes the
  // control keyboard-operable (Enter/Space opens the picker, same as a click).
  sidebarAvatar.addEventListener("keydown", (event) => {
    if (event.key === "Enter" || event.key === " " || event.key === "Spacebar") {
      event.preventDefault();
      sidebarAvatarInput.click();
    }
  });

  sidebarAvatarInput.addEventListener("change", async (event) => {
    const file = event.target.files && event.target.files[0];
    if (!file) return;

    const problem = imageProblem(file);
    if (problem) {
      showToast(problem, "danger");
      sidebarAvatarInput.value = "";
      return;
    }

    try {
      const uploadedUrl = await uploadNavAvatar(file);
      paintAvatars(uploadedUrl, (user && user.fullName) || "");
      showToast("Profile photo updated", "success");
    } catch (error) {
      if (error instanceof ApiError && error.status === 401) {
        redirectToLogin();
        return;
      }
      showToast((error && error.message) || "Failed to upload your photo.", "danger");
    } finally {
      sidebarAvatarInput.value = "";
    }
  });

  const sidebarInfo = document.createElement("div");
  sidebarInfo.className = "sidebar-user-info";
  const sidebarName = document.createElement("div");
  sidebarName.className = "sidebar-user-name";
  sidebarName.id = "sidebarUserName";
  sidebarName.textContent = (user && user.fullName) || "Admin";
  const sidebarRole = document.createElement("div");
  sidebarRole.className = "sidebar-user-role";
  // The session carries no role (roles are per group), so the old fallback
  // labelled every member "Administrator". Name the view instead.
  sidebarRole.textContent = (user && user.role) || (navItems === ADMIN_NAV_ITEMS ? "Admin view" : "Member view");
  sidebarInfo.appendChild(sidebarName);
  sidebarInfo.appendChild(sidebarRole);
  sidebarUser.appendChild(sidebarAvatar);
  sidebarUser.appendChild(sidebarInfo);

  const logoutBtnSidebar = document.createElement("button");
  logoutBtnSidebar.type = "button";
  logoutBtnSidebar.className = "user-menu-item danger";
  logoutBtnSidebar.id = "logoutBtnSidebar";
  logoutBtnSidebar.appendChild(svgIcon("logout"));
  const logoutLabel = document.createElement("span");
  logoutLabel.textContent = "Logout";
  logoutBtnSidebar.appendChild(logoutLabel);
  logoutBtnSidebar.addEventListener("click", handleLogout);
  sidebarUser.appendChild(logoutBtnSidebar);

  sidebarFooter.appendChild(sidebarUser);
  sidebar.appendChild(sidebarFooter);

  const overlay = document.createElement("div");
  overlay.className = "sidebar-overlay";
  overlay.id = "sidebarOverlay";

  if (mainContent && mainContent.parentElement) {
    mainContent.parentElement.insertBefore(sidebar, mainContent);
    mainContent.parentElement.insertBefore(overlay, mainContent);
  } else {
    document.body.insertBefore(sidebar, document.body.firstChild);
    document.body.insertBefore(overlay, sidebar.nextSibling);
  }

  // Topbar
  const topbar = document.createElement("header");
  topbar.className = "topbar";

  const topbarLeft = document.createElement("div");
  topbarLeft.className = "topbar-left";
  const mobileMenuBtn = document.createElement("button");
  mobileMenuBtn.type = "button";
  mobileMenuBtn.className = "mobile-menu-btn";
  mobileMenuBtn.id = "mobileMenuBtn";
  mobileMenuBtn.setAttribute("aria-label", "Open menu");
  mobileMenuBtn.setAttribute("aria-expanded", "false");
  mobileMenuBtn.setAttribute("aria-controls", "sidebar");
  mobileMenuBtn.innerHTML = ICONS.burger; // static markup only
  const titleWrapper = document.createElement("div");
  titleWrapper.className = "topbar-title-wrapper";
  const titleEl = document.createElement("h1");
  titleEl.className = "topbar-title";
  titleEl.textContent = navLabel(activePage, pageTitle);
  const dateEl = document.createElement("div");
  dateEl.id = "currentDate";
  titleWrapper.appendChild(titleEl);
  titleWrapper.appendChild(dateEl);
  topbarLeft.appendChild(mobileMenuBtn);
  topbarLeft.appendChild(titleWrapper);

  const topbarRight = document.createElement("div");
  topbarRight.className = "topbar-right";
  if (footerSwitch) {
    const topbarSwitch = document.createElement("a");
    topbarSwitch.href = footerSwitch.href;
    topbarSwitch.className = "topbar-switch";
    topbarSwitch.title = footerSwitch.label;
    topbarSwitch.setAttribute("aria-label", footerSwitch.label);
    topbarSwitch.appendChild(svgIcon("switchUser"));
    const topbarSwitchLabel = document.createElement("span");
    topbarSwitchLabel.className = "topbar-switch-label";
    topbarSwitchLabel.textContent = "User View";
    topbarSwitch.appendChild(topbarSwitchLabel);
    topbarRight.appendChild(topbarSwitch);
  }
  const notifBtn = document.createElement("button");
  notifBtn.type = "button";
  notifBtn.className = "topbar-btn";
  notifBtn.id = "notificationsBtn";
  notifBtn.setAttribute("aria-label", "Notifications");
  notifBtn.appendChild(svgIcon("bell"));
  const notifBadge = document.createElement("span");
  notifBadge.className = "topbar-btn-badge notification-badge";
  notifBadge.id = "notificationBadge";
  notifBadge.style.display = "none";
  notifBtn.appendChild(notifBadge);
  topbarRight.appendChild(notifBtn);

  const topbarAvatar = document.createElement("a");
  topbarAvatar.href = "settings.html";
  topbarAvatar.className = "topbar-avatar";
  topbarAvatar.id = "topbarAvatar";
  topbarAvatar.title = "Settings & Profile";
  const topbarInitials = document.createElement("span");
  topbarInitials.id = "topbarUserInitials";
  topbarInitials.textContent = initialsFrom(user && user.fullName);
  if (user && user.profileImageUrl) {
    const topbarImg = document.createElement("img");
    topbarImg.src = user.profileImageUrl;
    topbarImg.alt = (user && user.fullName) || "";
    topbarInitials.style.display = "none";
    topbarAvatar.appendChild(topbarImg);
  }
  topbarAvatar.appendChild(topbarInitials);
  topbarRight.appendChild(topbarAvatar);

  topbar.appendChild(topbarLeft);
  topbar.appendChild(topbarRight);

  if (mainContent) {
    mainContent.insertBefore(topbar, mainContent.firstChild);
  } else {
    document.body.insertBefore(topbar, document.body.firstChild);
  }

  updateCurrentDate(dateEl);

  // Mobile bottom nav
  const mobileNav = document.createElement("nav");
  mobileNav.className = "mobile-nav";
  const mobileNavItems = document.createElement("div");
  mobileNavItems.className = "mobile-nav-items";
  // Section markers are sidebar-only headings — filter them out before taking
  // the first four, or the bottom bar renders a heading as a dead tab.
  navItems.filter((item) => !item.section).slice(0, 4).forEach((item) => {
    const a = document.createElement("a");
    a.href = item.href;
    const isActive = item.nav === activePage;
    a.className = "mobile-nav-item" + (isActive ? " active" : "");
    a.setAttribute("data-nav", item.nav);
    if (isActive) a.setAttribute("aria-current", "page");
    a.appendChild(svgIcon(item.icon, "20"));
    const span = document.createElement("span");
    span.textContent = item.label;
    a.appendChild(span);
    mobileNavItems.appendChild(a);
  });
  if (footerSwitch) {
    const switchUserMobile = document.createElement("a");
    switchUserMobile.href = footerSwitch.href;
    switchUserMobile.className = "mobile-nav-item";
    switchUserMobile.appendChild(svgIcon("switchUser", "20"));
    const switchUserLabel = document.createElement("span");
    switchUserLabel.textContent = footerSwitch.mobileLabel || footerSwitch.label;
    switchUserMobile.appendChild(switchUserLabel);
    mobileNavItems.appendChild(switchUserMobile);
  }
  mobileNav.appendChild(mobileNavItems);
  document.body.appendChild(mobileNav);

  // Toast container
  if (!document.getElementById("toastContainer")) {
    const toastContainer = document.createElement("div");
    toastContainer.className = "toast-container";
    toastContainer.id = "toastContainer";
    document.body.appendChild(toastContainer);
  }

  // Sidebar toggle wiring
  if (mobileMenuBtn && sidebar && overlay) {
    /* Page-behind scroll lock. The drawer already has overscroll-behavior,
       which stops a flick inside it chaining to the page, but the page was
       still free to scroll under the open drawer via the dimmed strip. */
    const setScrollLock = (locked) => {
      document.body.classList.toggle("bn-drawer-open", locked);
    };
    const closeSidebar = () => {
      sidebar.classList.remove("open");
      overlay.classList.remove("open");
      setScrollLock(false);
      mobileMenuBtn.setAttribute("aria-expanded", "false");
      mobileMenuBtn.focus();
    };
    mobileMenuBtn.addEventListener("click", () => {
      const isOpen = sidebar.classList.toggle("open");
      overlay.classList.toggle("open", isOpen);
      setScrollLock(isOpen);
      mobileMenuBtn.setAttribute("aria-expanded", String(isOpen));
      if (isOpen) {
        // Focus the close control first: it is the way back out, and on a
        // phone it is the only always-visible one.
        if (sidebarCloseBtn) {
          sidebarCloseBtn.focus();
        } else {
          const firstLink = sidebar.querySelector("a[href], button:not([disabled])");
          if (firstLink) firstLink.focus();
        }
      }
    });
    if (sidebarCloseBtn) sidebarCloseBtn.addEventListener("click", closeSidebar);
    overlay.addEventListener("click", closeSidebar);
    document.addEventListener("keydown", (e) => {
      if (e.key === "Escape" && sidebar.classList.contains("open")) closeSidebar();
    });
  }
}

/**
 * Build and inject the admin sidebar, topbar, and mobile bottom-nav.
 * Thin wrapper over renderSidebarNav with the admin-specific config.
 * @param {Object} user Session user ({fullName, role, ...}).
 * @param {Object} opts {activePage, pageTitle}
 */
function renderAdminNav(user, opts) {
  renderSidebarNav(user, opts, {
    navItems: ADMIN_NAV_ITEMS,
    logoHref: "admin_dashboard.html",
    footerSwitch: {href: "user_dashboard.html", label: "Switch to User View", mobileLabel: "User View"},
  });
}

/**
 * Build and inject the user-sidebar shell (sidebar + topbar + mobile
 * bottom-nav) using USER_SIDEBAR_NAV_ITEMS. Shows an "Admin View" footer
 * switch link only when the caller is an admin in AT LEAST ONE of their
 * groups — the server is the real gate on any admin page reached from it.
 *
 * Role is PER-GROUP (members.role) and is NOT carried on the session `user`
 * object, so we render the shell immediately without the switch, then
 * asynchronously look up the caller's group roles and inject the link if
 * they administer any group. This keeps the nav rendering instant instead of
 * blocking it on a second network call.
 * @param {Object} user Session user ({fullName, ...}).
 * @param {Object} opts {activePage, pageTitle}
 */
function renderUserSidebarNav(user, opts) {
  renderSidebarNav(user, opts, {
    navItems: USER_SIDEBAR_NAV_ITEMS,
    logoHref: "user_dashboard.html",
    footerSwitch: null,
  });

  listMyGroups()
    .then((groups) => {
      const isAdminSomewhere = Array.isArray(groups) &&
        groups.some((g) => g && ADMIN_ROLES.includes(g.myRole));
      if (isAdminSomewhere) injectAdminViewSwitch();
    })
    .catch(() => {
      // A failed group lookup just means the switch link is omitted this
      // load — the admin portal is still reachable directly by URL and every
      // admin page re-checks the role server-side. Not fatal to the nav.
    });
}

/**
 * The view (shell) the person is in, remembered for the tab so a page shared
 * by both shells (Settings) can render the one they came from. Written by
 * initNav on every page render; cleared on logout.
 * @return {"admin"|"user"|null}
 */
export function readView() {
  try {
    const v = sessionStorage.getItem("viewMode");
    return v === "admin" || v === "user" ? v : null;
  } catch (error) {
    return null;
  }
}

/** @param {"admin"|"user"} view The view the page just rendered. */
function rememberView(view) {
  try {
    sessionStorage.setItem("viewMode", view);
  } catch (error) {
    // Storage blocked: the shared page falls back to the user view.
  }
}

/**
 * Whether the caller is an admin in at least one group (same rule as the
 * "Admin View" switch). A failed lookup counts as "no", so a shared page
 * falls back to the user shell.
 * @return {Promise<boolean>}
 */
async function administersAGroup() {
  try {
    const groups = await listMyGroups();
    return Array.isArray(groups) &&
      groups.some((g) => g && ADMIN_ROLES.includes(g.myRole));
  } catch (error) {
    return false;
  }
}

/**
 * Insert the "Admin View" switch link into the already-rendered user-sidebar
 * footer and mobile bottom-nav. Idempotent — a second call (e.g. an SPA
 * re-render) is a no-op. Used only on the user shell, once the caller is
 * confirmed to administer at least one group.
 */
function injectAdminViewSwitch() {
  const href = "admin_dashboard.html";

  const sidebarFooter = document.querySelector(".sidebar-footer");
  if (
    sidebarFooter &&
    !sidebarFooter.querySelector('[data-nav="admin-switch"]')
  ) {
    const link = document.createElement("a");
    link.href = href;
    link.className = "sidebar-nav-item";
    link.setAttribute("data-nav", "admin-switch");
    link.title = "Admin View";
    link.appendChild(svgIcon("switchUser"));
    const span = document.createElement("span");
    span.textContent = "Admin View";
    link.appendChild(span);
    // Match renderSidebarNav's footerSwitch position: above the user block.
    sidebarFooter.insertBefore(
      link,
      sidebarFooter.querySelector(".sidebar-user")
    );
  }

  const mobileItems = document.querySelector(".mobile-nav .mobile-nav-items");
  if (
    mobileItems &&
    !mobileItems.querySelector('[data-nav="admin-switch"]')
  ) {
    const link = document.createElement("a");
    link.href = href;
    link.className = "mobile-nav-item";
    link.setAttribute("data-nav", "admin-switch");
    link.appendChild(svgIcon("switchUser", "20"));
    const span = document.createElement("span");
    span.textContent = "Admin";
    link.appendChild(span);
    mobileItems.appendChild(link);
  }

  const topbarRight = document.querySelector(".topbar-right");
  if (
    topbarRight &&
    !topbarRight.querySelector('[data-nav="admin-switch-top"]')
  ) {
    const topbarLink = document.createElement("a");
    topbarLink.href = href;
    topbarLink.className = "topbar-switch";
    topbarLink.setAttribute("data-nav", "admin-switch-top");
    topbarLink.title = "Admin View";
    topbarLink.setAttribute("aria-label", "Admin View");
    topbarLink.appendChild(svgIcon("switchUser"));
    const topbarSpan = document.createElement("span");
    topbarSpan.className = "topbar-switch-label";
    topbarSpan.textContent = "Admin View";
    topbarLink.appendChild(topbarSpan);
    topbarRight.insertBefore(topbarLink, topbarRight.firstChild);
  }
}

/* ============================================================
   EMAIL CONFIRMATION BANNER
   ============================================================ */

const EMAIL_NOTICE_ID = "emailVerifyNotice";

/**
 * Show a plain banner asking an unverified user to confirm their email. Shown
 * only when the session says verification is required and not yet done; the
 * server decides both, this only displays them. Text via textContent.
 * @param {?Object} user Session user ({email, emailVerified, emailVerificationRequired}).
 */
function renderEmailNotice(user) {
  const existing = document.getElementById(EMAIL_NOTICE_ID);
  if (existing) existing.remove();
  if (!user || !user.emailVerificationRequired || user.emailVerified) return;

  const notice = document.createElement("div");
  notice.id = EMAIL_NOTICE_ID;
  notice.setAttribute("role", "status");
  notice.style.cssText =
    "display: flex; flex-wrap: wrap; align-items: center; gap: var(--bn-space-2) var(--bn-space-3); " +
    "padding: var(--bn-space-3) var(--bn-space-4); background: var(--bn-gray-100); " +
    "color: var(--bn-dark); border-bottom: 1px solid var(--bn-gray-lighter); " +
    "font-size: var(--bn-text-sm); line-height: var(--bn-leading-snug);";

  const text = document.createElement("span");
  text.style.cssText = "flex: 1 1 240px; min-width: 0; overflow-wrap: anywhere;";
  text.textContent = user.email ?
    `Please confirm your email address. We sent a link to ${user.email}.` :
    "Please confirm your email address. We sent you a link.";

  const button = document.createElement("button");
  button.type = "button";
  button.textContent = "Send it again";
  button.style.cssText =
    "min-height: 44px; padding: 0 var(--bn-space-4); border: 0; cursor: pointer; " +
    "border-radius: var(--bn-radius-md); background: var(--bn-accent); color: var(--bn-white); " +
    "font: inherit; font-weight: 600;";

  const status = document.createElement("span");
  status.setAttribute("aria-live", "polite");
  status.style.cssText = "font-weight: 600;";

  button.addEventListener("click", async () => {
    button.disabled = true;
    status.textContent = "";
    try {
      const result = await apiPost("email.verify.resend", {});
      if (result && result.emailVerified) {
        notice.remove();
        return;
      }
      if (result && result.throttled) {
        status.textContent = "Please wait a minute";
      } else if (result && result.mailSent) {
        status.textContent = "Sent";
      } else {
        status.textContent = "We could not send the email";
      }
    } catch (error) {
      status.textContent = "We could not send the email";
    } finally {
      button.disabled = false;
    }
  });

  notice.append(text, button, status);

  const topbar = document.querySelector(".topbar");
  if (topbar) {
    topbar.insertAdjacentElement("afterend", notice);
  } else {
    document.body.insertBefore(notice, document.body.firstChild);
  }
}

/* ============================================================
   GROUP LOGO (menu)
   ============================================================ */

/**
 * Show the group's logo in the menu header in place of the stock icon, or put
 * the icon back when there is no usable logo. Only a same-origin path that
 * starts with a single "/" is accepted.
 * @param {*} logoUrl groups.get logoUrl.
 */
function renderGroupLogo(logoUrl) {
  const holder = document.querySelector(".sidebar-logo");
  if (!holder) return;
  holder.querySelectorAll(".sidebar-group-logo").forEach((node) => node.remove());
  const icon = holder.querySelector(".sidebar-logo-icon");
  const path = safeLocalPath(logoUrl);
  if (icon) icon.style.display = path ? "none" : "";
  if (!path) return;

  const img = document.createElement("img");
  img.className = "sidebar-group-logo";
  img.alt = "Group logo";
  img.style.cssText =
    "width: 40px; height: 40px; flex-shrink: 0; object-fit: contain; " +
    "background: var(--bn-white); border-radius: var(--bn-radius-md);";
  img.addEventListener("error", () => {
    img.remove();
    if (icon) icon.style.display = "";
  });
  img.src = path;
  holder.insertBefore(img, holder.firstChild);
}

/**
 * Show the group's name under the product name in the menu header (display only, textContent).
 * @param {*} name groups.get groupName; anything that is not a non-empty string clears it.
 */
function renderGroupName(name) {
  const el = document.getElementById("sidebarGroupName");
  if (!el) return;
  const text = typeof name === "string" ? name.trim() : "";
  el.textContent = text;
  el.title = text;
}

/* ============================================================
   TRIAL / READ-ONLY NOTICE (LAUNCH_PLAN P3-8)
   ============================================================ */

const NOTICE_ID = "subscriptionNotice";
let noticeGroupId = null;
let noticeToken = 0;

/**
 * Show or clear the one-line subscription notice under the top bar. Display
 * only: the server enforces read-only (HTTP 402) on every write. Text is set
 * with textContent; the state comes from groups.get `subscription`.
 * @param {?Object} subscription {state, daysLeft} from groups.get.
 */
function renderSubscriptionNotice(subscription) {
  const existing = document.getElementById(NOTICE_ID);
  if (existing) existing.remove();
  if (!subscription) return;

  const state = subscription.state;
  const daysLeft = Number(subscription.daysLeft);
  let text = "";
  let background = "";
  if (state === "trial" && Number.isFinite(daysLeft) && daysLeft <= 7) {
    text = daysLeft === 0 ?
      "Free trial: ends today. Contact us to continue." :
      `Free trial: ${daysLeft} ${daysLeft === 1 ? "day" : "days"} left. Contact us to continue.`;
    background = "warning";
  } else if (state === "lapsed" || state === "suspended") {
    text = "This group is read-only: its trial or subscription has ended. You can still view and export.";
    background = "danger";
  }
  if (!text) return;

  const notice = document.createElement("div");
  notice.id = NOTICE_ID;
  notice.setAttribute("role", "status");
  // Look comes from admin-layout.css (.bn-notice): a tinted strip with dark text, not a solid block.
  notice.className = "bn-notice bn-notice-" + background;
  notice.textContent = text;

  const topbar = document.querySelector(".topbar");
  if (topbar) {
    topbar.insertAdjacentElement("afterend", notice);
  } else {
    document.body.insertBefore(notice, document.body.firstChild);
  }
}

/**
 * Load the current group's subscription state (groups.get, once per group)
 * and show the notice. Silent on any failure: the notice is a courtesy and
 * the server is the real gate. Pages that switch group may call this again.
 * @param {string} [groupIdOverride] Group to check; defaults to the stored one.
 */
export async function refreshSubscriptionNotice(groupIdOverride) {
  const groupId = (typeof groupIdOverride === "string" && groupIdOverride) ||
    sessionStorage.getItem("selectedGroupId") ||
    localStorage.getItem("selectedGroupId") || "";
  if (groupId === noticeGroupId) return; // same group: already shown or in flight
  noticeGroupId = groupId;
  const token = ++noticeToken;
  // Drop the previous group's notice first, so it never outlives a switch.
  renderSubscriptionNotice(null);
  renderGroupLogo("");
  renderGroupName("");
  if (!groupId) return;
  try {
    const group = await apiGet("groups.get", {groupId});
    // A newer switch happened while this was loading: ignore the late answer.
    if (token === noticeToken) {
      renderSubscriptionNotice(group && group.subscription);
      renderGroupLogo(group && group.logoUrl);
      renderGroupName(group && group.groupName);
    }
  } catch (error) {
    // No notice rather than a stale one; allow a retry on the next change.
    if (token === noticeToken) noticeGroupId = null;
  }
}

/**
 * Tell the nav the selected group changed. Pages store the choice with
 * sessionStorage/localStorage.setItem("selectedGroupId", id) and never call
 * the nav, so watch those writes once and dispatch one "bn:groupchange"
 * CustomEvent; the notice (and anything else) listens for it.
 */
function watchGroupChange() {
  if (window.__bnGroupWatch) return;
  window.__bnGroupWatch = true;
  const original = Storage.prototype.setItem;
  Storage.prototype.setItem = function(key, value) {
    const previous = key === "selectedGroupId" ? this.getItem(key) : null;
    original.call(this, key, value);
    if (key === "selectedGroupId" && previous !== String(value)) {
      window.dispatchEvent(new CustomEvent("bn:groupchange", {detail: {groupId: String(value)}}));
    }
  };
  window.addEventListener("bn:groupchange", () => {
    refreshSubscriptionNotice();
  });
  // Another tab changed the stored group.
  window.addEventListener("storage", (event) => {
    if (event.key === "selectedGroupId") refreshSubscriptionNotice();
  });
  // The group page just saved or removed the logo: show it without a reload.
  window.addEventListener("bn:grouplogo", (event) => {
    const detail = (event && event.detail) || {};
    // Only paint the logo of the group this nav is showing (pages may differ on which
    // stored group they read first).
    if (!detail.groupId || String(detail.groupId) !== String(noticeGroupId)) return;
    renderGroupLogo(detail.logoUrl);
  });
  // The settings page just saved or removed the user's photo.
  window.addEventListener("bn:avatar", (event) => {
    const detail = (event && event.detail) || {};
    paintAvatars(detail.url || "", detail.fullName || "");
  });
}

/**
 * Refresh the topbar's date text.
 * @param {HTMLElement} dateEl Target element (falls back to lookup by id).
 */
function updateCurrentDate(dateEl) {
  const el = dateEl || document.getElementById("currentDate");
  if (!el) return;
  el.textContent = formatDate(new Date()); // "7 Dec 2026", the one date format
}

/* ============================================================
   PUBLIC ENTRY POINT
   ============================================================ */

/**
 * Initialize navigation for the current page.
 * @param {Object} options
 * @param {"user"|"admin"|"user-sidebar"|"auto"} options.variant Which nav
 *     surface to render ("admin" renders the admin sidebar; "user-sidebar" and
 *     the legacy "user" alias both render the user-sidebar shell; "auto" =
 *     the remembered view, user by default, admin only for a group admin).
 * @param {string} [options.activePage] Nav identifier to mark active.
 * @param {string} [options.pageTitle] Topbar title.
 * @return {Promise<Object|null>} The session user (or null if the session
 *     lookup failed but rendering still proceeded with a placeholder).
 */
export async function initNav(options = {}) {
  const {variant = "user"} = options;

  let user = null;
  try {
    user = await getSession();
  } catch (error) {
    user = null;
  }

  // "auto" (Settings, linked from both shells) = the shell the person came
  // from: the remembered view, "user" when there is none, and never "admin"
  // for someone who administers no group.
  let shell = variant;
  if (variant === "auto") {
    const wantsAdmin = readView() === "admin";
    shell = wantsAdmin && await administersAGroup() ? "admin" : "user";
  }

  if (shell === "admin") {
    rememberView("admin");
    renderAdminNav(user, options);
  } else {
    // "user-sidebar" is the only live user variant; "user" is kept as an
    // alias to the same sidebar shell for any stray/legacy page.
    rememberView("user");
    renderUserSidebarNav(user, options);
  }

  // Bootstrap the pilot SPA router once per page load. Inert on any page
  // that isn't one of the 3 whitelisted pages; does not rebuild the sidebar
  // or topbar on navigation — see updateActiveNav() for the chrome update
  // the router does perform on a content swap.
  initSpaRouter();

  // Wire up the notification bell + badge polling. The bell is rendered by
  // renderSidebarNav() above; initializeNotifications() attaches the click
  // handler, dropdown, and starts the 60s polling loop. Safe to call even
  // if the bell isn't present (it returns early).
  const notifBtn = document.getElementById("notificationsBtn");
  if (notifBtn) {
    // The groupId is resolved from the session-selected group; if none is
    // selected yet the handler will skip polling until one is picked.
    const groupId = sessionStorage.getItem("selectedGroupId") || "";
    initializeNotifications(user && user.userId, groupId);
  }

  // Trial / read-only notice. Pages pick (and switch) their group after the
  // nav renders; every selectedGroupId write fires "bn:groupchange".
  watchGroupChange();
  refreshSubscriptionNotice();
  renderEmailNotice(user);

  return user;
}

/**
 * Update just the active-link highlight (sidebar + admin mobile bottom nav)
 * and the topbar title, without touching or rebuilding any other nav DOM.
 * Called by spa-router.js after each content swap between the whitelisted
 * pages — never rebuilds the sidebar/topbar (no initNav call per navigation).
 * @param {string} activePage Nav identifier, e.g. "loans" (matches
 *     ADMIN_NAV_ITEMS[].nav / the elements' data-nav attribute).
 * @param {string} [pageTitle] New topbar title text.
 */
export function updateActiveNav(activePage, pageTitle) {
  document.querySelectorAll("[data-nav]").forEach((el) => {
    const isActive = el.getAttribute("data-nav") === activePage;
    el.classList.toggle("active", isActive);
    if (isActive) {
      el.setAttribute("aria-current", "page");
    } else {
      el.removeAttribute("aria-current");
    }
  });

  if (typeof pageTitle === "string") {
    const titleEl = document.querySelector(".topbar-title");
    if (titleEl) titleEl.textContent = navLabel(activePage, pageTitle);
  }
}

// Re-export the session gate directly so callers only need to import this
// module for both nav rendering and the page auth gate, if convenient.
export {getSession};
