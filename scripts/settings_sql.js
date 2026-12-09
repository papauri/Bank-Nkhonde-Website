/**
 * settings_sql.js — SQL port of settings.js ("my account": profile, photo,
 * password, sign out).
 *
 * Endpoints (all operate on the SESSION user — there is no uid parameter
 * anywhere, so this page structurally cannot touch another person's account):
 *   profile.get      -> my profile
 *   profile.update   -> edit my profile (whitelisted columns only)
 *   profile.password -> change my password (CURRENT password required)
 *   profile.avatar   -> profile photo, upload or remove (the server checks the
 *                       image and saves the URL itself)
 *   profile.changeEmail -> ask to change my sign-in email (CURRENT password
 *                       required); the server mails a confirm link to the new
 *                       address and an alert to the old one
 *   logout           -> destroys the server-side session
 *
 * Password change requires the current password — the Firebase original called
 * reauthenticateWithCredential() for the same reason: holding a live session must
 * not be enough to change the credential, or an unlocked phone / stolen cookie
 * could lock the real owner out of their money.
 *
 * Email is not edited in the profile form: it is the login identity and the
 * password-reset recipient, so it changes only through profile.changeEmail and
 * the link sent to the new address (pages/verify_email.html?mode=email-change).
 *
 * No data-bearing innerHTML — every value via textContent.
 */

import {apiGet, apiPost, requireSession, logout, ApiError, redirectToLogin} from "./api.js";
import { cardInfoEnabled, setCardInfoEnabled } from "./card_info.js";
import {imageProblem, postImageForm} from "./image_upload.js?v=20261204";

let profile = null;

export async function init() {
  setupEventListeners();

  try {
    await requireSession();
  } catch (error) {
    return;
  }

  await loadProfile();
}
if (!window.__bnSpa) {
  document.addEventListener("DOMContentLoaded", () => { init(); });
}

function setupEventListeners() {
  // Display > "Show info buttons on cards". A per-device viewing preference,
  // so it is stored locally and needs no server round-trip.
  const cardInfoSwitch = document.getElementById("prefShowCardInfo");
  if (cardInfoSwitch) {
    cardInfoSwitch.checked = cardInfoEnabled();
    cardInfoSwitch.addEventListener("change", (e) => {
      setCardInfoEnabled(e.target.checked);
      showToast(
        e.target.checked ? "Info buttons shown on cards." : "Info buttons hidden.",
        "success"
      );
    });
  }

  document.getElementById("personalForm")?.addEventListener("submit", savePersonalInfo);
  document.getElementById("professionalForm")?.addEventListener("submit", savePersonalInfo);
  document.getElementById("securityForm")?.addEventListener("submit", saveSecurityInfo);
  document.getElementById("passwordForm")?.addEventListener("submit", changePassword);
  document.getElementById("changePasswordForm")?.addEventListener("submit", changePassword);
  document.getElementById("changeEmailForm")?.addEventListener("submit", changeEmail);

  // No bank-account columns exist on the server yet (see api/handlers/profile.php
  // PROFILE_BASE_COLUMNS / PROFILE_KYC_COLUMNS) — there is nothing to POST this
  // form to. Toast-deferred rather than left as a silent full-page form submit.
  document.getElementById("bankAccountForm")?.addEventListener("submit", (e) => {
    e.preventDefault();
    showToast("Saving bank account details isn't available yet — no backend field exists for this yet.", "info");
  });

  // No email-verification endpoint exists yet (api/handlers/auth.php has no
  // resend-verification action) — toast-deferred rather than a dead click.
  document.getElementById("resendVerificationBtn")?.addEventListener("click", () => {
    showToast("Resending a verification email isn't available yet.", "info");
  });

  document.getElementById("testSoundBtn")?.addEventListener("click", playTestSound);

  const soundVolumeSlider = document.getElementById("soundVolumeSlider");
  soundVolumeSlider?.addEventListener("input", (e) => {
    setText("volumeValue", e.target.value);
  });

  document.getElementById("profilePictureInput")?.addEventListener("change", (e) => {
    uploadProfileImage(e.target.files?.[0] || null);
  });

  document.getElementById("removePhotoBtn")?.addEventListener("click", removeProfileImage);

  document.getElementById("logoutBtn")?.addEventListener("click", handleLogout);
  document.getElementById("signOutBtn")?.addEventListener("click", handleLogout);

  document.querySelectorAll(".settings-tab").forEach((tab) => {
    tab.addEventListener("click", () => {
      document.querySelectorAll(".settings-tab").forEach((t) => t.classList.remove("active"));
      document.querySelectorAll(".settings-panel").forEach((p) => p.classList.remove("active"));

      tab.classList.add("active");
      const panel = document.getElementById(`${tab.dataset.panel}Panel`);
      if (panel) panel.classList.add("active");
    });
  });
}

// ── Load ────────────────────────────────────────────────────────────────────
async function loadProfile() {
  showSpinner(true);
  try {
    profile = await apiGet("profile.get");
    renderProfile();
  } catch (error) {
    handleApiError(error, "Failed to load your profile");
  } finally {
    showSpinner(false);
  }
}

function renderProfile() {
  if (!profile) return;

  setValue("fullName", profile.fullName);
  setValue("settingsFullName", profile.fullName);
  setValue("phone", profile.phone);
  setValue("settingsPhone", profile.phone);
  setValue("whatsappNumber", profile.whatsappNumber);
  setValue("address", profile.address);
  // Professional panel: `occupation` is the only professional-info column that
  // exists server-side (see api/handlers/profile.php PROFILE_BASE_COLUMNS) and
  // maps to the "Career/Profession" field. `jobTitle` and `workplace` have no
  // backing column yet, so they are left blank on load instead of faking data.
  // `nationality` has no corresponding input in this markup anymore.
  setValue("career", profile.occupation);
  setValue("dateOfBirth", toDateInput(profile.dateOfBirth));

  // Security panel: idType/idNumber are real columns (migration 011 — see
  // api/handlers/profile.php PROFILE_KYC_COLUMNS). Absent if that migration
  // hasn't run yet; setValue() blanks them harmlessly in that case.
  setValue("idType", profile.idType);
  setValue("idNumber", profile.idNumber);

  // Email is display-only here; it changes through the Email section (see the file header).
  setValue("email", profile.email);
  setText("profileEmail", profile.email);
  setText("currentEmailText", profile.email);
  const emailInput = document.getElementById("email");
  if (emailInput) {
    emailInput.disabled = true;
    emailInput.title = "Change your email in the Email section below.";
  }

  setText("displayName", profile.fullName || "");
  setText("profileName", profile.fullName || "");

  renderAvatar();
}

function renderAvatar() {
  const img = document.getElementById("profileImage");
  const initials = document.getElementById("profileInitials");
  const removeBtn = document.getElementById("removePhotoBtn");
  if (removeBtn) removeBtn.style.display = profile.profileImageUrl ? "" : "none";

  const name = profile.fullName || "";
  const initialsText = name
    ? name.split(" ").map((n) => n[0]).join("").toUpperCase().substring(0, 2)
    : "??";

  if (profile.profileImageUrl) {
    if (img) {
      img.src = profile.profileImageUrl;
      img.alt = profile.fullName || "Profile photo";
      img.style.display = "";
    }
    if (initials) initials.style.display = "none";
    return;
  }

  if (img) {
    img.src = "";
    img.style.display = "none";
  }
  if (initials) {
    initials.style.display = "";
    initials.textContent = initialsText;
  }
}

// ── Profile ─────────────────────────────────────────────────────────────────
async function savePersonalInfo(e) {
  e.preventDefault();

  const fullName = firstValue("fullName", "settingsFullName");
  if (!fullName || !fullName.trim()) {
    showToast("Full name is required", "error");
    return;
  }

  // Only fields profile.update whitelists. Email is deliberately absent.
  const payload = {
    fullName: fullName.trim(),
    phone: firstValue("phone", "settingsPhone") ?? "",
    whatsappNumber: valueOf("whatsappNumber") ?? "",
    address: valueOf("address") ?? "",
    // Only `career` has a real backend column (`occupation`). `jobTitle` and
    // `workplace` are UI-only until a migration adds columns for them (see
    // api/handlers/profile.php) and are deliberately not sent to the server.
    occupation: valueOf("career") ?? "",
  };

  const dob = valueOf("dateOfBirth");
  if (dob) payload.dateOfBirth = dob;

  showSpinner(true);
  try {
    profile = await apiPost("profile.update", payload);
    renderProfile();
    showToast("Profile updated", "success");
  } catch (error) {
    handleApiError(error, "Failed to update your profile");
  } finally {
    showSpinner(false);
  }
}

/**
 * Security panel's ID fields — real columns (idType/idNumber, migration 011),
 * saved through the same whitelisted profile.update endpoint as the other
 * panels. Was previously not wired to anything (this form's submit fell
 * through to a native page reload).
 */
async function saveSecurityInfo(e) {
  e.preventDefault();

  const payload = {
    idType: valueOf("idType") ?? "",
    idNumber: valueOf("idNumber") ?? "",
  };

  showSpinner(true);
  try {
    profile = await apiPost("profile.update", payload);
    renderProfile();
    showToast("Security info updated", "success");
  } catch (error) {
    handleApiError(error, "Failed to update your security info");
  } finally {
    showSpinner(false);
  }
}

/** Client-only test tone for the notification-sound preview — no backend involved. */
function playTestSound() {
  try {
    const AudioCtx = window.AudioContext || window.webkitAudioContext;
    if (!AudioCtx) {
      showToast("Sound preview isn't supported in this browser.", "warning");
      return;
    }
    const ctx = new AudioCtx();
    const volumePercent = Number(document.getElementById("soundVolumeSlider")?.value ?? 70);
    const soundType = document.getElementById("soundTypeSelector")?.value || "chime";
    const FREQUENCY_BY_TYPE = {chime: 880, bell: 660, notification: 1046.5};

    const oscillator = ctx.createOscillator();
    const gainNode = ctx.createGain();
    oscillator.type = "sine";
    oscillator.frequency.value = FREQUENCY_BY_TYPE[soundType] || 880;
    gainNode.gain.value = Math.min(Math.max(volumePercent, 0), 100) / 100 * 0.3;

    oscillator.connect(gainNode);
    gainNode.connect(ctx.destination);
    oscillator.start();
    oscillator.stop(ctx.currentTime + 0.35);
    oscillator.onended = () => ctx.close();
  } catch (error) {
    console.error("Failed to play test sound", error);
    showToast("Could not play the test sound.", "error");
  }
}

async function uploadProfileImage(file) {
  if (!file) return;

  const problem = imageProblem(file);
  if (problem) {
    showToast(problem, "error");
    const input = document.getElementById("profilePictureInput");
    if (input) input.value = "";
    return;
  }

  const form = new FormData();
  form.append("file", file);
  await saveAvatar(form, "Profile photo updated", "Failed to upload your photo");
}

async function removeProfileImage() {
  const form = new FormData();
  form.append("remove", "1");
  await saveAvatar(form, "Profile photo removed", "Failed to remove your photo");
}

/**
 * Send profile.avatar (upload or remove=1). The server validates the image,
 * stores it and saves the URL for the signed-in user; no group is needed.
 */
async function saveAvatar(form, doneMessage, failMessage) {
  const removeBtn = document.getElementById("removePhotoBtn");
  if (removeBtn) removeBtn.disabled = true;
  showSpinner(true);
  try {
    const data = await postImageForm("profile.avatar", form);
    if (!profile) profile = {};
    profile.profileImageUrl = data.profileImageUrl || null;
    renderAvatar();
    window.dispatchEvent(new CustomEvent("bn:avatar", {
      detail: {url: profile.profileImageUrl || "", fullName: profile.fullName || ""},
    }));
    showToast(doneMessage, "success");
  } catch (error) {
    handleApiError(error, failMessage);
  } finally {
    showSpinner(false);
    if (removeBtn) removeBtn.disabled = false;
    const input = document.getElementById("profilePictureInput");
    if (input) input.value = "";
  }
}

// ── Password ────────────────────────────────────────────────────────────────
/**
 * profile.changeEmail: password + new address. Nothing changes until the link
 * sent to the new address is opened.
 */
async function changeEmail(e) {
  e.preventDefault();

  const currentPassword = valueOf("changeEmailPassword") || "";
  const newEmail = (valueOf("changeEmailNew") || "").trim();
  if (!currentPassword) {
    showToast("Enter your current password", "error");
    return;
  }
  if (!newEmail) {
    showToast("Enter the new email address", "error");
    return;
  }

  const status = document.getElementById("changeEmailStatus");
  if (status) status.hidden = true;

  showSpinner(true);
  try {
    const res = await apiPost("profile.changeEmail", {currentPassword, newEmail});
    setValue("changeEmailPassword", "");
    setValue("changeEmailNew", "");
    if (status) {
      status.textContent = `Check your new inbox (${res && res.sentTo ? res.sentTo : newEmail}) to confirm. The link works for 24 hours.`;
      status.hidden = false;
    }
    showToast("Check your new inbox to confirm", "success");
  } catch (error) {
    handleApiError(error, "Could not change your email");
  } finally {
    showSpinner(false);
  }
}

async function changePassword(e) {
  e.preventDefault();

  const currentPassword = firstValue("currentPassword", "oldPassword") || "";
  const newPassword = firstValue("newPassword", "password") || "";
  const confirmPassword = firstValue("confirmPassword", "confirmNewPassword") || "";

  if (!currentPassword) {
    showToast("Enter your current password", "error");
    return;
  }
  if (newPassword.length < 8) {
    showToast("Your new password must be at least 8 characters", "error");
    return;
  }
  if (newPassword !== confirmPassword) {
    showToast("The new passwords do not match", "error");
    return;
  }

  showSpinner(true);
  try {
    await apiPost("profile.password", {currentPassword, newPassword});

    document.getElementById("passwordForm")?.reset();
    document.getElementById("changePasswordForm")?.reset();
    showToast("Password changed", "success");
  } catch (error) {
    // 403 = the current password was wrong. Say exactly that; it is the caller's
    // own account, so there is nothing to leak.
    if (error instanceof ApiError && error.status === 403) {
      showToast("Your current password is incorrect.", "error");
    } else {
      handleApiError(error, "Failed to change your password");
    }
  } finally {
    showSpinner(false);
  }
}

// ── Sign out ────────────────────────────────────────────────────────────────
async function handleLogout() {
  try {
    await logout(); // destroys the SERVER-side session; the cookie alone is not the session
  } catch (error) {
    // Even if the call fails, clear local state and leave — a user who clicked
    // "sign out" must never be left looking at a signed-in page.
    console.error("Logout failed", error);
  } finally {
    sessionStorage.clear();
    localStorage.removeItem("selectedGroupId");
    redirectToLogin();
  }
}

// ── Helpers ─────────────────────────────────────────────────────────────────
function valueOf(id) {
  const node = document.getElementById(id);
  return node ? node.value : null;
}

/** The markup uses different ids across the two settings layouts. */
function firstValue(...ids) {
  for (const id of ids) {
    const node = document.getElementById(id);
    if (node && typeof node.value === "string") return node.value;
  }
  return null;
}

function setValue(id, value) {
  const node = document.getElementById(id);
  if (node) node.value = value == null ? "" : String(value);
}

function setText(id, value) {
  const node = document.getElementById(id);
  if (node) node.textContent = value == null ? "" : String(value);
}

/** 'YYYY-MM-DD HH:MM:SS' -> 'YYYY-MM-DD' for an <input type="date">. */
function toDateInput(value) {
  if (!value) return "";
  const str = String(value);
  return str.length >= 10 ? str.substring(0, 10) : "";
}

function showSpinner(visible) {
  const spinner = document.getElementById("spinner") ||
    document.getElementById("loadingOverlay");
  if (spinner) spinner.classList.toggle("hidden", !visible);
}

function handleApiError(error, fallback) {
  if (error instanceof ApiError) {
    if (error.status === 401) {
      redirectToLogin();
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
  const toast = document.createElement("div");
  toast.className = `toast toast-${type}`;

  const span = document.createElement("span");
  span.textContent = message;

  const close = document.createElement("button");
  close.className = "toast-close";
  close.innerHTML = "&times;"; // static entity, never user data
  close.addEventListener("click", () => toast.remove());

  toast.append(span, close);
  container.appendChild(toast);

  setTimeout(() => toast.classList.add("show"), 10);
  setTimeout(() => {
    toast.classList.remove("show");
    setTimeout(() => toast.remove(), 300);
  }, 5000);
}
