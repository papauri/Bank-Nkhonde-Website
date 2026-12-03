/**
 * complete_profile_sql.js — SQL port of complete_profile.js (fill in your profile
 * after first login). Traces to C5.
 *
 * Loads via profile.get, saves via profile.update, photo via profile.avatar — all
 * operate on the SESSION user (no uid parameter exists).
 *
 * SCHEMA LIMITATION (recorded, not hidden): the Firebase form captured ~21 fields
 * including guarantor, collateral, ID, emergency/next-of-kin, career. The SQL
 * `users` table + `profile.update` whitelist currently support:
 * fullName, phone, whatsappNumber, address, nationality, occupation, dateOfBirth,
 * profileImageUrl, plus the optional KYC set (B20): guarantorName, guarantorPhone,
 * guarantorRelationship, guarantorAddress, collateralDescription, idType, idNumber,
 * nextOfKinName, nextOfKinPhone, nextOfKinRelationship. All of the KYC fields are
 * non-mandatory — blank is sent as "" and the backend stores it as NULL. Remaining
 * markup fields (jobTitle, workplace, workAddress, nationalId, emergencyContact,
 * emergencyContactPhone, notes) still have no columns and are NOT sent.
 *
 * No data-bearing innerHTML — the photo preview uses createElement.
 */

import {apiGet, apiPost, requireSession, ApiError, redirectToLogin} from "./api.js";
import {imageProblem, postImageForm} from "./image_upload.js?v=20261204";

// The subset the SQL profile actually persists.
const SUPPORTED_FIELDS = [
  "fullName", "phone", "whatsappNumber", "address",
  "nationality", "occupation", "dateOfBirth",
];

// Optional KYC fields (B20) — never required, always sent (blank = clear/NULL).
const KYC_FIELDS = [
  "guarantorName", "guarantorPhone", "guarantorRelationship", "guarantorAddress",
  "collateralDescription", "idType", "idNumber",
  "nextOfKinName", "nextOfKinPhone", "nextOfKinRelationship",
];

let profile = null;
let pendingPhoto = null;

document.addEventListener("DOMContentLoaded", async () => {
  document.getElementById("profileForm")?.addEventListener("submit", (e) => {
    e.preventDefault();
    hideError();
    saveProfile();
  });

  document.getElementById("profilePictureInput")?.addEventListener("change", onPhotoSelected);

  try {
    await requireSession();
  } catch (error) {
    return;
  }

  await loadExistingProfile();
});

async function loadExistingProfile() {
  showSpinner(true, "Loading profile...");
  try {
    profile = await apiGet("profile.get");

    SUPPORTED_FIELDS.concat(KYC_FIELDS).forEach((field) => {
      const el = document.getElementById(field);
      if (!el) return;
      let value = profile[field];
      if (field === "dateOfBirth" && value) value = String(value).substring(0, 10);
      if (value != null) el.value = value;
    });

    if (profile.profileImageUrl) renderPhoto(profile.profileImageUrl);
  } catch (error) {
    // Loading failure shouldn't block filling the form — just let them proceed,
    // but they still need to know the pre-fill didn't happen.
    console.error("Could not load profile", error);
    showToast("We couldn't load your saved profile — you can still fill this out.", "warning");
  } finally {
    showSpinner(false);
  }
}

function onPhotoSelected(e) {
  const file = e.target.files?.[0];
  if (!file) return;

  const problem = imageProblem(file);
  if (problem) {
    showError(problem);
    return;
  }
  hideError();
  pendingPhoto = file;

  // Local preview via createElement — no innerHTML, no data URI in a string.
  const reader = new FileReader();
  reader.onload = (ev) => renderPhoto(ev.target.result);
  reader.readAsDataURL(file);
}

function renderPhoto(src) {
  const preview = document.getElementById("profilePicturePreview");
  if (!preview) return;
  preview.textContent = "";
  const img = document.createElement("img");
  img.src = src;
  img.alt = "Profile";
  preview.appendChild(img);
}

async function saveProfile() {
  const submitBtn = document.getElementById("submitProfileBtn");

  const getValue = (id) => {
    const el = document.getElementById(id);
    return el ? el.value.trim() : "";
  };

  const fullName = getValue("fullName");
  const phone = getValue("phone");
  const address = getValue("address");
  if (!fullName) return showError("Please enter your full name.");
  if (!phone) return showError("Please enter your phone number.");
  if (!address) return showError("Please enter your address.");

  if (submitBtn) submitBtn.disabled = true;
  showSpinner(true, "Saving your profile...");

  try {
    // Photo first. profile.avatar saves the photo on its own, so a failed photo
    // must not lose the rest of the profile: say why, then carry on without it.
    let photoFailed = false;
    if (pendingPhoto) {
      showSpinner(true, "Uploading profile picture...");
      try {
        await uploadAvatar(pendingPhoto);
        pendingPhoto = null;
      } catch (uploadError) {
        if (uploadError instanceof ApiError && uploadError.status === 401) {
          redirectToLogin();
          return;
        }
        console.error("Photo upload failed", uploadError);
        photoFailed = true;
        showToast(
          `Your photo was not saved. ${(uploadError && uploadError.message) || ""} You can add it later in Settings.`.replace(/\s+/g, " "),
          "warning",
        );
      }
    }

    const payload = {
      fullName,
      phone,
      whatsappNumber: getValue("whatsappNumber") || phone,
      address,
      nationality: getValue("nationality"),
      occupation: getValue("occupation"),
    };
    const dob = getValue("dateOfBirth");
    if (dob) payload.dateOfBirth = dob;

    // Optional KYC fields (B20) — always included; blank means "leave/clear".
    KYC_FIELDS.forEach((field) => {
      payload[field] = getValue(field);
    });

    profile = await apiPost("profile.update", payload);

    showSpinner(false);
    showToast("Profile completed! Welcome to Bank Nkhonde.", "success");
    setTimeout(() => {
      window.location.href = "user_dashboard.html";
    }, photoFailed ? 4500 : 1200); // leave time to read why the photo was not saved
  } catch (error) {
    showSpinner(false);
    if (error instanceof ApiError && error.status === 401) {
      redirectToLogin();
      return;
    }
    showError(`Error saving profile: ${error.message || "please try again."}`);
    if (submitBtn) submitBtn.disabled = false;
  }
}

/** Upload the chosen photo with profile.avatar (no group needed). */
async function uploadAvatar(file) {
  const form = new FormData();
  form.append("file", file);
  return postImageForm("profile.avatar", form);
}

// ── Helpers ─────────────────────────────────────────────────────────────────
function showSpinner(show, message) {
  const spinner = document.getElementById("spinner");
  if (spinner) spinner.classList.toggle("hidden", !show);
  const loadingText = document.getElementById("loadingText");
  if (loadingText && message) loadingText.textContent = message;
}

function showError(message) {
  const err = document.getElementById("errorMessage");
  if (err) {
    err.textContent = message;
    err.classList.remove("hidden");
    err.scrollIntoView({behavior: "smooth", block: "center"});
  }
  showSpinner(false);
  const submitBtn = document.getElementById("submitProfileBtn");
  if (submitBtn) submitBtn.disabled = false;
}

function hideError() {
  document.getElementById("errorMessage")?.classList.add("hidden");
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
  close.innerHTML = "&times;"; // static entity only
  close.addEventListener("click", () => toast.remove());
  toast.append(span, close);
  container.appendChild(toast);
  setTimeout(() => toast.classList.add("show"), 10);
  setTimeout(() => {
    toast.classList.remove("show");
    setTimeout(() => toast.remove(), 300);
  }, 5000);
}
