/**
 * registration_sql.js — SQL port of scripts/registration.js. Traces to C5.
 *
 * MODEL CHANGE (recorded, not hidden): the Firebase original was a single
 * Firestore batch write that created the auth user, the group document (with a
 * deeply nested `rules` object), the member doc, the user doc, and a full year
 * of per-member payment documents — gated behind a senior-admin "approval code"
 * poll (`createInvitationCode` / `pollForApproval`). None of that exists in the
 * SQL API. The SQL-native flow is four separate calls:
 *
 *   register {email, fullName, password}
 *     -> login {email, password}                 (register() opens no session)
 *     -> profile.update {phone}                    (best-effort, non-fatal)
 *     -> groups.create {groupName, description}    (also inserts senior_admin membership)
 *     -> rules.update {groupId, ...whitelisted money fields}  (only if the form
 *                                                    collected any of them)
 *
 * There is no approval-code wait step — group creation is immediate for the
 * creator, same as accept_invitation_sql.js's join flow. No per-member payment
 * schedule rows are pre-created (that table/endpoint does not exist yet in the
 * SQL layer).
 *
 * EMAIL_PLAN T12: a person who is already signed in skips register/login. When
 * the account's email is not confirmed (register or the session says
 * emailVerificationRequired, or groups.create answers 403) a "Check your email"
 * panel waits with the form still in memory; "I have confirmed it" re-reads the
 * session (confirming ends the old one), signs in again if needed, then creates
 * the group. The invite step offers the group LINK and an invite-by-email box.
 *
 * No data-bearing innerHTML — every message via textContent/createElement.
 * scripts/registration.js is left intact as the rollback path.
 */

import {apiGet, apiPost, login, getSession, ApiError} from "./api.js";
import {PRESETS, presetRulesPayload, applyPresetToForm} from "./rule_presets.js?v=20261203b";

/*
 * P3-8 additions. A preset only pre-fills the form (applyPresetToForm); on save
 * the rules.update body is presetRulesPayload(chosen) with the form's own values
 * laid over it, so anything the chairperson edited wins. The money and rate
 * values come from scripts/rule_presets.js; nothing is calculated here. After
 * groups.create the wizard asks the server for a join code (codes.create),
 * then shows the trial end date from groups.get.
 */

const EXIT_POLICIES = ["principal_only", "principal_plus_share", "none"];
const OVERDUE_POLICIES = ["keep_on_loan", "rollover"];

/** "2027-01-02" or "2027-01-02 10:00:00" -> "2 January 2027" (display only). */
function longDate(value) {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value || ""));
  if (!m) return "";
  const d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
  return d.toLocaleDateString("en-GB", {day: "numeric", month: "long", year: "numeric"});
}

document.addEventListener("DOMContentLoaded", () => {
  const registrationForm = document.getElementById("registrationForm");
  const phoneInput = document.getElementById("phone");
  const loadingOverlay = document.getElementById("spinner");
  const loadingMessage = document.getElementById("loadingText");
  const formFields = registrationForm
    ? registrationForm.querySelectorAll("input, button")
    : [];

  // intl-tel-input is a client-only UI widget (no backend dependency) — keep it.
  let iti;
  function initializeIntlTelInput() {
    if (!phoneInput) return;
    if (typeof window.intlTelInput !== "undefined") {
      iti = window.intlTelInput(phoneInput, {
        initialCountry: "mw",
        preferredCountries: ["mw", "us", "gb", "za", "tz", "zm"],
        separateDialCode: true,
        utilsScript: "https://cdnjs.cloudflare.com/ajax/libs/intl-tel-input/17.0.8/js/utils.min.js",
        allowDropdown: true,
        nationalMode: false,
      });
    } else {
      setTimeout(initializeIntlTelInput, 100);
    }
  }
  if (phoneInput) setTimeout(initializeIntlTelInput, 100);

  /**
   * Show/hide the loading overlay. Multi-line messages are rendered as
   * separate text nodes/line breaks built via the DOM — never innerHTML.
   * @param {boolean} show Whether to show the overlay.
   * @param {string} message Status text (may contain \n for line breaks).
   */
  function toggleLoadingOverlay(show = true, message = "Processing... Please wait.") {
    if (loadingMessage) {
      loadingMessage.replaceChildren();
      const lines = String(message).split("\n");
      lines.forEach((line, i) => {
        if (i > 0) loadingMessage.appendChild(document.createElement("br"));
        loadingMessage.appendChild(document.createTextNode(line));
      });
    }
    if (loadingOverlay) {
      loadingOverlay.classList.toggle("show", show);
      loadingOverlay.classList.toggle("hidden", !show);
    }
    document.body.style.pointerEvents = show ? "none" : "auto";
  }

  /**
   * @param {boolean} enable Whether to enable (true) or disable (false) inputs.
   */
  function toggleFormFields(enable = true) {
    formFields.forEach((field) => (field.disabled = !enable));
  }

  /**
   * Render text into an element via textContent, never innerHTML.
   * @param {?Element} el Target element.
   * @param {string} text Text to set.
   */
  function setText(el, text) {
    if (el) el.textContent = text;
  }

  /**
   * Success modal, ported 1:1 in behaviour but text-only (no innerHTML).
   * @param {string} title Modal title.
   * @param {string} message Modal body text.
   * @param {string} [buttonText] Button label.
   * @param {?Function} [onClose] Callback run after the modal closes.
   */
  function showSuccessDialog(title, message, buttonText = "OK", onClose = null) {
    const successModal = document.getElementById("successModal");
    const successModalTitle = document.getElementById("successModalTitle");
    const successModalMessage = document.getElementById("successModalMessage");
    const successModalButton = document.getElementById("successModalButton");

    if (!successModal || !successModalTitle || !successModalMessage || !successModalButton) {
      // No alert() fallback — surface via the plain error slot instead.
      setText(document.getElementById("errorMessage"), `${title}: ${message}`);
      document.getElementById("errorMessage")?.classList.remove("hidden");
      if (typeof onClose === "function") onClose();
      return;
    }

    document.body.style.pointerEvents = "auto";
    const titleSpan = successModalTitle.querySelector("span:last-child");
    if (titleSpan) setText(titleSpan, title);
    else setText(successModalTitle, title);

    setText(successModalMessage, message);
    setText(successModalButton, buttonText);
    successModalButton.disabled = false;
    successModalButton.style.pointerEvents = "auto";

    successModalButton.onclick = () => {
      closeSuccessModal();
      if (typeof onClose === "function") onClose();
    };

    successModal.classList.remove("hidden");
    successModal.classList.add("active");
    successModal.style.pointerEvents = "auto";
    document.body.style.overflow = "hidden";
  }

  function closeSuccessModal() {
    const successModal = document.getElementById("successModal");
    if (successModal) {
      successModal.classList.add("hidden");
      successModal.classList.remove("active");
      document.body.style.overflow = "";
    }
  }
  window.closeSuccessModal = closeSuccessModal;

  /**
   * Error modal, text-only (no innerHTML).
   * @param {string} title Modal title.
   * @param {string} message Modal body text.
   * @param {string} [buttonText] Button label.
   * @param {?Function} [onClose] Callback run after the modal closes.
   */
  function showErrorDialog(title, message, buttonText = "Close", onClose = null) {
    const errorModal = document.getElementById("errorModal");
    const errorModalTitle = document.getElementById("errorModalTitle");
    const errorModalMessage = document.getElementById("errorModalMessage");
    const errorModalButton = document.getElementById("errorModalButton");

    if (!errorModal || !errorModalTitle || !errorModalMessage || !errorModalButton) {
      const errEl = document.getElementById("errorMessage");
      setText(errEl, `${title}: ${message}`);
      errEl?.classList.remove("hidden");
      if (typeof onClose === "function") onClose();
      return;
    }

    document.body.style.pointerEvents = "auto";
    const titleSpan = errorModalTitle.querySelector("span:last-child");
    if (titleSpan) setText(titleSpan, title);
    else setText(errorModalTitle, title);

    setText(errorModalMessage, message);
    setText(errorModalButton, buttonText);
    errorModalButton.disabled = false;
    errorModalButton.style.pointerEvents = "auto";

    errorModalButton.onclick = () => {
      closeErrorModal();
      if (typeof onClose === "function") onClose();
    };

    errorModal.classList.remove("hidden");
    errorModal.classList.add("active");
    errorModal.style.pointerEvents = "auto";
    document.body.style.overflow = "hidden";
  }

  function closeErrorModal() {
    const errorModal = document.getElementById("errorModal");
    if (errorModal) {
      errorModal.classList.add("hidden");
      errorModal.classList.remove("active");
      document.body.style.overflow = "";
    }
  }
  window.closeErrorModal = closeErrorModal;

  document.addEventListener("click", (e) => {
    const successModal = document.getElementById("successModal");
    const errorModal = document.getElementById("errorModal");
    if (successModal && e.target === successModal) closeSuccessModal();
    if (errorModal && e.target === errorModal) closeErrorModal();
  });
  document.addEventListener("keydown", (e) => {
    if (e.key !== "Escape") return;
    const successModal = document.getElementById("successModal");
    const errorModal = document.getElementById("errorModal");
    if (successModal && !successModal.classList.contains("hidden")) closeSuccessModal();
    if (errorModal && !errorModal.classList.contains("hidden")) closeErrorModal();
  });

  // ── Validation (unchanged rules, password minimum raised to 8) ────────────
  function validateField(value, fieldName) {
    return value && value.trim() !== "" ? null : `${fieldName} is required.`;
  }

  function validateEmail(email) {
    const pattern = /^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/;
    return pattern.test(email) ? null : "Please enter a valid email address.";
  }

  function validateName(name) {
    const namePattern = /^[a-zA-Z\s'-]{2,}$/;
    if (name.length < 2) return "Name must be at least 2 characters long.";
    if (!namePattern.test(name)) {
      return "Name can only contain letters, spaces, hyphens, and apostrophes.";
    }
    return null;
  }

  /**
   * Password rule. The API enforces an 8-character minimum server-side
   * (register requires 8; the Firebase original allowed 6). Checking 8 here
   * up front avoids a confusing 422 round-trip.
   * @param {string} password Candidate password.
   * @return {?string} Error message, or null when valid.
   */
  function validatePassword(password) {
    if (password.length < 8) return "Password must be at least 8 characters long.";
    if (password.length > 50) return "Password is too long (max 50 characters).";
    if (!/(?=.*[0-9!@#$%^&*])/.test(password)) {
      return "Password should contain at least one number or special character.";
    }
    return null;
  }

  function validateNumericField(value, fieldName, minValue = 0, maxValue = Infinity, isPercentage = false) {
    if (value === undefined || value === null || value === "") {
      return `${fieldName} is required.`;
    }
    const cleaned = String(value).replace(/,/g, "");
    const parsed = parseFloat(cleaned);
    if (isNaN(parsed)) {
      return `${fieldName} must be a valid ${isPercentage ? "percentage" : "amount"}.`;
    }
    if (parsed < minValue || parsed > maxValue) {
      return `${fieldName} must be between ${minValue} and ${maxValue}${isPercentage ? "%" : ""}.`;
    }
    if (isPercentage && parsed > 100) return `${fieldName} cannot exceed 100%.`;
    return null;
  }

  function validatePhoneInput() {
    const errorElementId = "phoneError";
    const existing = document.getElementById(errorElementId);
    if (existing) existing.remove();
    if (!phoneInput || phoneInput.value.trim() === "") return false;

    const insertPhoneError = (text) => {
      const p = document.createElement("p");
      p.id = errorElementId;
      p.style.color = "red";
      p.textContent = text;
      phoneInput.insertAdjacentElement("afterend", p);
    };

    if (iti && typeof iti.isValidNumber === "function") {
      if (!iti.isValidNumber()) {
        insertPhoneError("Invalid phone number. Please check your input.");
        return false;
      }
    } else {
      const phoneValue = phoneInput.value.trim();
      if (!phoneValue.startsWith("+") && !phoneValue.startsWith("265")) {
        insertPhoneError("Please enter a valid phone number with country code.");
        return false;
      }
    }
    return true;
  }

  if (phoneInput) {
    phoneInput.addEventListener("blur", validatePhoneInput);
    phoneInput.addEventListener("input", validatePhoneInput);
  }

  function getCurrencyValue(id) {
    const el = document.getElementById(id);
    if (!el) return 0;
    return parseInt(el.value.replace(/[^\d]/g, ""), 10) || 0;
  }

  if (!registrationForm) return;

  // ── "?" helpers on the review rows ────────────────────────────────────────
  document.querySelectorAll(".help-q").forEach((button) => {
    button.addEventListener("click", () => {
      const target = document.getElementById(button.getAttribute("aria-controls"));
      if (!target) return;
      const nowHidden = target.classList.toggle("hidden");
      button.setAttribute("aria-expanded", nowHidden ? "false" : "true");
    });
  });

  // ── Rule preset picker (step 3) ───────────────────────────────────────────
  let chosenPreset = null; // a PRESETS key, or null = start from scratch
  let scratchSnapshot = null; // what the inputs held before the first pick

  // Every input a preset can fill, so "Start from scratch" can put them back.
  const PRESET_INPUT_IDS = [
    "maxMembers", "seedMoney", "monthlyContribution",
    "interestRateMonth1", "interestRateMonth2", "interestRateMonth3",
    "loanPenaltyEnabled", "seedMoneyDueDate", "cycleStartDate", "cycleLength",
    "interestMethod", "requireCollateral", "requireGuarantor",
    "exitPayoutPolicy", "minMembershipMonths", "overdueLoanPolicy",
  ];

  function fireInputEvents(node) {
    node.dispatchEvent(new Event("input", {bubbles: true}));
    node.dispatchEvent(new Event("change", {bubbles: true}));
  }

  function takeSnapshot() {
    scratchSnapshot = {};
    PRESET_INPUT_IDS.forEach((id) => {
      const node = document.getElementById(id);
      if (!node) return;
      scratchSnapshot[id] = node.type === "checkbox" ? node.checked : node.value;
    });
  }

  function restoreSnapshot() {
    if (!scratchSnapshot) return;
    Object.entries(scratchSnapshot).forEach(([id, value]) => {
      const node = document.getElementById(id);
      if (!node) return;
      if (node.type === "checkbox") node.checked = value;
      else node.value = value;
      fireInputEvents(node);
    });
  }

  function setSelectValue(id, value, fallback) {
    const node = document.getElementById(id);
    if (!node) return;
    const ok = Array.from(node.options).some((o) => o.value === String(value));
    node.value = ok ? String(value) : fallback;
  }

  function markPresetCards() {
    document.querySelectorAll("#presetCards .preset-card").forEach((card) => {
      const on = (card.dataset.preset || "") === (chosenPreset || "");
      card.setAttribute("aria-checked", on ? "true" : "false");
    });
  }

  function choosePreset(key) {
    const status = document.getElementById("presetStatus");
    if (!scratchSnapshot) takeSnapshot();
    try {
      if (key) {
        const result = applyPresetToForm(key, document);
        const rules = result.rules;
        // The three review rows are not covered by applyPresetToForm.
        setSelectValue("exitPayoutPolicy", rules.exitPayoutPolicy, "principal_only");
        setSelectValue("overdueLoanPolicy", rules.overdueLoanPolicy, "keep_on_loan");
        const months = document.getElementById("minMembershipMonths");
        if (months) months.value = String(rules.minMembershipMonths ?? 0);
        chosenPreset = key;
        if (status) status.textContent = "Rules filled in. Check them and change anything you like.";
      } else {
        restoreSnapshot();
        chosenPreset = null;
        if (status) status.textContent = "Starting from scratch. Fill in the rules yourself.";
      }
    } catch (presetError) {
      console.error("Applying preset failed", presetError);
      if (status) status.textContent = "Could not fill in that set of rules. You can enter them yourself.";
    }
    markPresetCards();
  }

  function buildPresetCards() {
    const holder = document.getElementById("presetCards");
    if (!holder) return;
    const addCard = (key, label, summary) => {
      const card = document.createElement("button");
      card.type = "button";
      card.className = "preset-card";
      card.dataset.preset = key || "";
      card.setAttribute("role", "radio");
      card.setAttribute("aria-checked", "false");
      const title = document.createElement("span");
      title.className = "preset-card-label";
      title.textContent = label;
      card.appendChild(title);
      const text = document.createElement("span");
      text.className = "preset-card-summary";
      text.textContent = summary;
      card.appendChild(text);
      card.addEventListener("click", () => choosePreset(key));
      holder.appendChild(card);
    };
    Object.entries(PRESETS).forEach(([key, preset]) => addCard(key, preset.label, preset.summary));
    addCard(null, "Start from scratch", "Fill in every rule yourself.");
    const status = document.createElement("span");
    status.id = "presetStatus";
    status.className = "help-text";
    status.setAttribute("role", "status");
    holder.insertAdjacentElement("afterend", status);
    markPresetCards();
  }
  buildPresetCards();

  /**
   * Lay the form's own values over the chosen preset. The inputs below are
   * filled by the preset but not otherwise saved by this form, so read them
   * back: whatever the chairperson edited wins. Keys the preset does not carry
   * are never added.
   */
  function presetWithFormEdits(key) {
    const rules = presetRulesPayload(key);
    const value = (id) => document.getElementById(id)?.value || "";
    const checked = (id) => document.getElementById(id)?.checked === true;

    const startedWith = {
      months: rules.cycleDurationMonths,
      start: rules.cycleDurationStartDate,
    };
    if ("cycleDurationMonths" in rules) {
      const months = parseInt(value("cycleLength"), 10);
      if (Number.isInteger(months) && months > 0) rules.cycleDurationMonths = months;
    }
    if ("cycleDurationStartDate" in rules && value("cycleStartDate")) {
      rules.cycleDurationStartDate = value("cycleStartDate");
    }
    if ("seedMoneyDueDate" in rules && value("seedMoneyDueDate")) {
      rules.seedMoneyDueDate = value("seedMoneyDueDate");
    }
    // The preset's end date only fits the preset's own start and length. If
    // either was changed, leave the end date out rather than send one that no
    // longer matches (the server refuses an end before the start).
    if ("cycleDurationEndDate" in rules &&
        (rules.cycleDurationMonths !== startedWith.months ||
         rules.cycleDurationStartDate !== startedWith.start)) {
      delete rules.cycleDurationEndDate;
    }
    if ("loanInterestCalculationMethod" in rules &&
        ["reduced_balance", "flat_rate"].includes(value("interestMethod"))) {
      rules.loanInterestCalculationMethod = value("interestMethod");
    }
    if ("loanRulesRequireCollateral" in rules) rules.loanRulesRequireCollateral = checked("requireCollateral");
    if ("guarantorsRequired" in rules) rules.guarantorsRequired = checked("requireGuarantor");
    return rules;
  }

  // ── After the group exists: invite members, then the trial date ──────────
  function hideWizard() {
    registrationForm.style.display = "none";
    const indicator = document.querySelector(".step-indicator");
    if (indicator) indicator.style.display = "none";
    const subtitle = document.querySelector(".registration-subtitle");
    if (subtitle) subtitle.textContent = "Your group is set up";
  }

  async function copyText(text, statusMessage) {
    const status = document.getElementById("copyStatus");
    try {
      await navigator.clipboard.writeText(text);
      setText(status, statusMessage);
    } catch (clipError) {
      // No clipboard access (older browser or plain http): select-and-copy fallback.
      const area = document.createElement("textarea");
      area.value = text;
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
      setText(status, copied ? statusMessage : "Could not copy. Select the text above and copy it by hand.");
    }
  }

  async function loadInviteCode(groupId) {
    const errorBox = document.getElementById("inviteError");
    const body = document.getElementById("inviteBody");
    const retry = document.getElementById("retryInviteBtn");
    errorBox.classList.add("hidden");
    body.classList.add("hidden");
    retry.classList.add("hidden");
    setText(document.getElementById("copyStatus"), "");
    try {
      const row = await apiPost("codes.create", {groupId});
      const code = String((row && row.code) || "");
      if (!code) throw new Error("No link came back.");
      // The link is the page that reads ?code= (pages/accept_invitation.html);
      // relative to this page so it works wherever the site is hosted. The
      // code itself is never shown: people only ever see the link.
      const link = new URL(`accept_invitation.html?code=${encodeURIComponent(code)}`, window.location.href).href;
      setText(document.getElementById("inviteLink"), link);
      document.getElementById("copyLinkBtn").onclick = () => copyText(link, "Link copied.");
      body.classList.remove("hidden");
    } catch (inviteErr) {
      // Shown as the server worded it (e.g. a read-only group answers 402).
      setText(errorBox, inviteErr instanceof ApiError && inviteErr.message ?
        inviteErr.message :
        "Could not make the group link. You can make one later from Invite Members.");
      errorBox.classList.remove("hidden");
      retry.classList.remove("hidden");
      retry.onclick = () => loadInviteCode(groupId);
    }
  }

  async function showDonePanel(groupId) {
    document.getElementById("invitePanel").classList.add("hidden");
    const panel = document.getElementById("donePanel");
    const text = document.getElementById("doneTrialText");
    panel.classList.remove("hidden");
    setText(text, "Checking your free trial...");
    document.getElementById("doneContinueBtn").onclick = () => {
      window.location.href = "complete_profile.html";
    };
    try {
      const group = await apiGet("groups.get", {groupId});
      const sub = group && group.subscription;
      const ends = sub ? longDate(sub.trialEndsAt) : "";
      if (sub && sub.state === "trial" && ends) {
        setText(text, `Your free trial runs until ${ends}.`);
      } else {
        setText(text, "Your group is set up.");
      }
    } catch (subError) {
      setText(text, "Your group is set up.");
    }
  }

  /** Invite by email: one address at a time (invitations.create). */
  function wireEmailInvite(groupId) {
    const input = document.getElementById("inviteEmail");
    const button = document.getElementById("sendInviteBtn");
    const status = document.getElementById("inviteMailStatus");
    const show = (kind, message) => {
      status.classList.remove("alert-success", "alert-warning", "alert-danger");
      status.classList.add(kind);
      setText(status, message);
      status.classList.remove("hidden");
    };
    status.classList.add("hidden");
    button.onclick = async () => {
      const address = input.value.trim();
      if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(address)) {
        show("alert-danger", "Enter a valid email address.");
        return;
      }
      button.disabled = true;
      try {
        const row = await apiPost("invitations.create", {groupId, invitedEmail: address});
        if (row && row.mailSent === false) {
          show("alert-warning", "Email is not set up: share the link instead.");
        } else {
          show("alert-success", "Invitation emailed");
          input.value = "";
        }
      } catch (inviteError) {
        show("alert-danger", inviteError instanceof ApiError && inviteError.message ?
          inviteError.message :
          "Could not send the invitation. Please try again.");
      } finally {
        button.disabled = false;
      }
    };
  }

  async function showInviteStep(groupId) {
    hideWizard();
    document.getElementById("verifyPanel").classList.add("hidden");
    document.getElementById("invitePanel").classList.remove("hidden");
    document.getElementById("inviteContinueBtn").onclick = () => showDonePanel(groupId);
    wireEmailInvite(groupId);
    await loadInviteCode(groupId);
  }

  // ── Signed in already, and the "Check your email" panel ───────────────────
  // A person who already has a session (for example one who closed the tab
  // after confirming) skips the account fields and the register/login calls.
  let signedInUser = null;
  const sessionReady = getSession().catch(() => null).then((user) => {
    if (!user) return;
    signedInUser = user;
    document.body.dataset.signedIn = "1";
    const nameInput = document.getElementById("fullName");
    const emailInput = document.getElementById("email");
    if (emailInput) emailInput.value = user.email || "";
    if (nameInput) nameInput.value = user.fullName || "";
    // Keep the name field when the account has none stored.
    const nameGroup = document.getElementById("nameGroup");
    if (nameGroup) nameGroup.hidden = !!user.fullName;
    const emailGroup = document.getElementById("emailGroup");
    if (emailGroup) emailGroup.hidden = true;
    const passwordRow = document.getElementById("passwordRow");
    if (passwordRow) passwordRow.hidden = true;
    // Hidden fields must not block the browser's own form check.
    ["email", "password", "confirmPassword"].forEach((id) => {
      document.getElementById(id)?.removeAttribute("required");
    });
    setText(document.getElementById("signedInNoteText"),
      `You are signed in as ${user.email || "your account"}. Your account is used for this group.`);
    document.getElementById("signedInNote")?.classList.remove("hidden");
  });

  /** What the check-email panel resumes: set when the panel opens. */
  let pendingGroup = null; // {email, password, finish}

  function showVerifyError(message) {
    const box = document.getElementById("verifyError");
    setText(box, message);
    box.classList.toggle("hidden", message === "");
  }

  function showVerifyPanel(email, password, finish) {
    pendingGroup = {email, password, finish};
    hideWizard();
    const subtitle = document.querySelector(".registration-subtitle");
    if (subtitle) subtitle.textContent = "Confirm your email";
    document.getElementById("invitePanel").classList.add("hidden");
    setText(document.getElementById("verifyAddress"), email);
    setText(document.getElementById("verifyStatus"), "");
    showVerifyError("");
    document.getElementById("verifyPanel").classList.remove("hidden");
  }

  document.getElementById("verifyResendBtn")?.addEventListener("click", async () => {
    const button = document.getElementById("verifyResendBtn");
    const status = document.getElementById("verifyStatus");
    showVerifyError("");
    setText(status, "");
    button.disabled = true;
    try {
      const result = await apiPost("email.verify.resend", {});
      if (result && result.emailVerified) {
        setText(status, "This address is already confirmed. Press \"I have confirmed it\".");
      } else if (result && result.throttled) {
        setText(status, "An email was sent a moment ago. Please wait two minutes before asking again.");
      } else if (result && result.mailSent) {
        setText(status, "We sent the email again.");
      } else {
        showVerifyError("We could not send the email.");
      }
    } catch (resendError) {
      if (resendError instanceof ApiError && resendError.status === 401) {
        showVerifyError("Your session has ended. Press \"I have confirmed it\" to sign in again.");
      } else {
        showVerifyError("We could not send the email.");
      }
    } finally {
      button.disabled = false;
    }
  });

  document.getElementById("verifyConfirmedBtn")?.addEventListener("click", async () => {
    if (!pendingGroup) return;
    const button = document.getElementById("verifyConfirmedBtn");
    showVerifyError("");
    setText(document.getElementById("verifyStatus"), "");
    button.disabled = true;
    toggleLoadingOverlay(true, "Checking...");
    try {
      // Confirming ends the old session on the server: re-read it first and
      // sign in again with what the form still holds if it is gone.
      let user = await getSession();
      if (!user) {
        if (!pendingGroup.password) {
          toggleLoadingOverlay(false);
          showVerifyError("Your session ended when you confirmed. Sign in again, then start the group again.");
          return;
        }
        await login(pendingGroup.email, pendingGroup.password);
        user = await getSession();
      }
      if (user && user.emailVerificationRequired) {
        toggleLoadingOverlay(false);
        showVerifyError("We cannot see your confirmation yet. Open the link in the email, then try again.");
        return;
      }
      toggleLoadingOverlay(true, "Setting up your group...");
      await pendingGroup.finish();
    } catch (confirmError) {
      toggleLoadingOverlay(false);
      if (confirmError instanceof ApiError && confirmError.status === 401) {
        showVerifyError("The sign-in did not work. Sign in on the sign-in page, then start the group again.");
      } else {
        showVerifyError(confirmError instanceof ApiError && confirmError.message ?
          confirmError.message :
          "Something went wrong. Check your connection and try again.");
      }
    } finally {
      button.disabled = false;
    }
  });

  registrationForm.addEventListener("submit", async (e) => {
    e.preventDefault();
    await sessionReady;

    const submitButton = document.getElementById("submitBtn") ||
      registrationForm.querySelector("button[type='submit']");
    if (submitButton) submitButton.disabled = true;

    const name = (document.getElementById("fullName") || document.getElementById("name"))
      ?.value?.trim() || "";
    const phone = (iti && iti.isValidNumber && iti.isValidNumber()) ?
      iti.getNumber() :
      (document.getElementById("phone")?.value?.trim() || "");
    const email = document.getElementById("email")?.value?.trim() || "";
    const password = document.getElementById("password")?.value?.trim() || "";
    const groupName = document.getElementById("groupName")?.value?.trim() || "";
    const groupDescription = document.getElementById("groupDescription")?.value?.trim() || "";

    // Rules-related fields (sent verbatim to rules.update — no client math).
    const seedMoney = getCurrencyValue("seedMoney");
    const monthlyContribution = getCurrencyValue("monthlyContribution");
    const serviceFee = getCurrencyValue("serviceFee");
    const maxLoanAmount = getCurrencyValue("maxLoanAmount");
    const minCycleLoanAmount = getCurrencyValue("minCycleLoanAmount");
    const contributionDueDay = parseInt(document.getElementById("contributionDueDay")?.value, 10) || 15;
    const gracePeriod = parseInt(document.getElementById("gracePeriod")?.value, 10) || 5;
    const loanGracePeriod = parseInt(document.getElementById("loanGracePeriod")?.value, 10) || 3;
    const interestRateMonth1El = document.getElementById("interestRateMonth1");
    const interestRateMonth2El = document.getElementById("interestRateMonth2");
    const interestRateMonth3El = document.getElementById("interestRateMonth3");
    const interestRateMonth1 = interestRateMonth1El ? parseFloat(interestRateMonth1El.value) : NaN;
    const interestRateMonth2 = interestRateMonth2El ? parseFloat(interestRateMonth2El.value) : NaN;
    const interestRateMonth3 = interestRateMonth3El ? parseFloat(interestRateMonth3El.value) : NaN;
    const penaltyType = document.querySelector('input[name="penaltyType"]:checked')?.value || "percentage";
    const dailyPenaltyFixed = penaltyType === "fixed" ? getCurrencyValue("dailyPenaltyFixed") : null;
    // Review-step rows (sent exactly as shown).
    const exitPayoutPolicy = document.getElementById("exitPayoutPolicy")?.value;
    const overdueLoanPolicy = document.getElementById("overdueLoanPolicy")?.value;
    const minMonthsRaw = (document.getElementById("minMembershipMonths")?.value || "").trim();
    const minMembershipMonths = /^\d+$/.test(minMonthsRaw) ? Number(minMonthsRaw) : null;

    // ── Validate ──────────────────────────────────────────────────────────
    const errors = [];
    // A signed-in person already has an account: no name, email or password to check.
    if (!signedInUser) {
      const nameError = validateName(name);
      if (nameError) errors.push(nameError);
      const emailError = validateEmail(email);
      if (emailError) errors.push(emailError);
      const passwordError = validatePassword(password);
      if (passwordError) errors.push(passwordError);
    }
    [
      validateField(phone, "Phone Number"),
      validateField(groupName, "Group Name"),
      validateNumericField(seedMoney, "Seed Money", 0),
      validateNumericField(monthlyContribution, "Monthly Contribution", 0),
      validateNumericField(serviceFee, "Service Fee", 0),
    ].forEach((err) => {
      if (err) errors.push(err);
    });

    const phoneValid = (iti && typeof iti.isValidNumber === "function") ?
      iti.isValidNumber() :
      (phone && phone.length > 8);
    if (!phoneValid) errors.push("Phone Number is invalid.");
    if (minMembershipMonths === null) {
      errors.push("Minimum months before a member may leave must be a whole number, 0 or more.");
    }

    if (errors.length > 0) {
      const errorEl = document.getElementById("errorMessage");
      if (errorEl) {
        setText(errorEl, errors.join(". "));
        errorEl.classList.remove("hidden");
      } else {
        showErrorDialog("Validation Errors", errors.join("\n"), "OK", () => {
          if (submitButton) submitButton.disabled = false;
        });
      }
      if (submitButton) submitButton.disabled = false;
      return;
    }

    // Steps 4 and 5: create the group and save its rules. A function so the
    // "Check your email" panel can run it later with the form still in memory.
    const finishGroup = async () => {
      // 4. Create the group (also inserts the creator as senior_admin).
      toggleLoadingOverlay(true, "Setting up your group...");
      // Optional membership cap — omitted entirely when left blank, so a group
      // with no limit stores NULL rather than an invented ceiling.
      const maxMembersRaw = document.getElementById("maxMembers")?.value?.trim();
      const maxMembersNum = maxMembersRaw ? Number(maxMembersRaw) : null;
      let group;
      try {
        group = await apiPost("groups.create", {
          groupName,
          description: groupDescription,
          ...(Number.isFinite(maxMembersNum) && maxMembersNum > 0
            ? { maxMembers: maxMembersNum }
            : {}),
        });
      } catch (createError) {
        // 403 = the email is not confirmed yet: show the "Check your email" panel.
        if (createError instanceof ApiError && createError.status === 403) {
          const retrying = pendingGroup !== null;
          toggleLoadingOverlay(false);
          showVerifyPanel(email, signedInUser ? "" : password, finishGroup);
          if (retrying) showVerifyError("We cannot see your confirmation yet. Open the link in the email, then try again.");
          return;
        }
        throw createError;
      }
      const groupId = group?.groupId;

      // 5. Send whitelisted money rules, only if this form collected any.
      const rulesBody = {groupId};
      let hasRules = false;
      const addRule = (key, value) => {
        if (value !== null && value !== undefined && !Number.isNaN(value)) {
          rulesBody[key] = value;
          hasRules = true;
        }
      };
      addRule("seedMoneyAmount", seedMoney);
      addRule("monthlyContributionAmount", monthlyContribution);

      /* Turn the obligation OFF when its amount is zero or blank.
         The amount alone is not enough: `seedMoneyRequired` /
         `monthlyContributionRequired` both default to 1 in the schema, so a
         group created without seed money still had a REQUIRED seed obligation
         of 0.00 — which is the shape that bars borrowing on an unpaid seed and
         puts a meaningless line in every member's "what I owe". Sending the
         flag explicitly makes "we don't use this" a real, stored answer. */
      if (seedMoney === null || Number(seedMoney) <= 0) {
        addRule("seedMoneyRequired", false);
      } else if (chosenPreset) {
        // An amount typed over a preset that had none: the edit wins.
        addRule("seedMoneyRequired", true);
      }
      if (monthlyContribution === null || Number(monthlyContribution) <= 0) {
        addRule("monthlyContributionRequired", false);
      } else if (chosenPreset) {
        addRule("monthlyContributionRequired", true);
      }
      // A service fee is opt-in: only mark it required when one was actually set.
      addRule("serviceFeeRequired", serviceFee !== null && Number(serviceFee) > 0);
      addRule("monthlyContributionDayOfMonth", contributionDueDay);
      addRule("serviceFeeAmount", serviceFee);
      addRule("loanInterestRateMonth1", interestRateMonth1);
      addRule("loanInterestRateMonth2", interestRateMonth2);
      addRule("loanInterestRateMonth3", interestRateMonth3);
      addRule("contributionPenaltyGracePeriodDays", gracePeriod);
      addRule("loanPenaltyGracePeriodDays", loanGracePeriod);
      /* Penalties are optional and are now an explicit, stored answer. Sent
         unconditionally (not only when false) so "we do charge penalties" is
         recorded as a decision rather than inferred from a schema default. */
      addRule("loanPenaltyEnabled", !!document.getElementById("loanPenaltyEnabled")?.checked);
      addRule("contributionPenaltyEnabled", !!document.getElementById("contributionPenaltyEnabled")?.checked);
      addRule("loanRulesMaxLoanAmount", maxLoanAmount || null);
      addRule("loanRulesMinCycleLoanAmount", minCycleLoanAmount || null);
      /* How the interest pool is divided at cycle end. This control used to be
         "Surplus/Profit Distribution" and was NEVER SENT — a group creator chose
         a distribution method and it was silently discarded, so every group ran
         on the schema default no matter what they picked. It is now a real,
         stored answer. Only the three values the server accepts are offered;
         anything else is rejected 422 by update_rules(). */
      const shareOutInterestMethod = document.getElementById("shareOutInterestMethod")?.value;
      if (["refund_to_payer", "split_equally", "split_by_contribution"].includes(shareOutInterestMethod)) {
        addRule("shareOutInterestMethod", shareOutInterestMethod);
      }
      // Fixed-amount daily penalty maps directly to the SQL column. A
      // percentage-rate penalty (the original's default mode) has no
      // equivalent column — see the deferred list in this file's header.
      if (dailyPenaltyFixed !== null) addRule("contributionPenaltyDailyAmount", dailyPenaltyFixed);

      // The three review-step rows are always sent, exactly as shown.
      if (EXIT_POLICIES.includes(exitPayoutPolicy)) addRule("exitPayoutPolicy", exitPayoutPolicy);
      if (OVERDUE_POLICIES.includes(overdueLoanPolicy)) addRule("overdueLoanPolicy", overdueLoanPolicy);
      addRule("minMembershipMonths", minMembershipMonths);

      // A chosen preset supplies every rule the form has no input for
      // (loansEnabled, loan cap multiple, guarantor counts, term band,
      // penalty settings...). The form's values go on top, so edits win.
      let rulesToSend = rulesBody;
      if (chosenPreset) {
        rulesToSend = {...presetWithFormEdits(chosenPreset), ...rulesBody};
        hasRules = true;
      }

      // The rules save is NOT "best effort". If it fails the group still exists,
      // but with DEFAULT money rules (seed money 0.00, default interest, no
      // penalty) — and the admin would walk away believing the figures they just
      // typed are in force. Members would then be told they owe nothing. A silent
      // failure here is a money bug, so say so plainly and send them to the rules
      // page instead of showing "Registration Complete!".
      let rulesSaved = true;
      let rulesError = null;
      if (hasRules && groupId) {
        toggleLoadingOverlay(true, "Saving your group's rules...");
        try {
          await apiPost("rules.update", rulesToSend);
        } catch (err) {
          rulesSaved = false;
          rulesError = err;
          console.error("Rules save failed", err);
        }
      }

      toggleLoadingOverlay(false);

      if (!rulesSaved) {
        showSuccessDialog(
            "Account created — but your group's rules were NOT saved",
            `Your account and group "${groupName}" exist, but the money rules ` +
            `(seed money, contributions, interest, penalties) could NOT be saved` +
            `${rulesError instanceof ApiError && rulesError.message ? `: ${rulesError.message}` : "."} ` +
            `The group is currently on default values. Open the group's rules ` +
            `page and set them before adding members.`,
            "Set the rules now",
            () => {
              window.location.href = "manage_rules.html";
            },
        );
        return;
      }

      // Group and rules are saved: offer the group link, then the trial date.
      await showInviteStep(groupId);
    };

    try {
      toggleLoadingOverlay(true, "Creating your account...");
      toggleFormFields(false);

      let verifyRequired = false;
      if (!signedInUser) {
        // 1. Register. Duplicate email is a distinct, explicit 409 branch — the
        // API deliberately tells the caller this one email is taken (that is
        // the whole point of a signup form); it does not leak anything beyond
        // that on the LOGIN endpoint, which stays generic.
        try {
          const registered = await apiPost("register", {email, fullName: name, password});
          verifyRequired = !!(registered && registered.emailVerificationRequired);
        } catch (error) {
          if (error instanceof ApiError && error.status === 409) {
            toggleLoadingOverlay(false);
            showErrorDialog(
                "Already Registered",
                "An account with that email already exists. Please log in instead.",
                "Go to Login",
                () => {
                  window.location.href = "../login.html";
                },
            );
            if (submitButton) submitButton.disabled = false;
            toggleFormFields(true);
            return;
          }
          if (error instanceof ApiError && error.status === 422) {
            toggleLoadingOverlay(false);
            showErrorDialog("Check Your Details", error.message, "OK", () => {
              if (submitButton) submitButton.disabled = false;
              toggleFormFields(true);
            });
            return;
          }
          throw error;
        }

        // 2. register() opens no session — log in explicitly.
        toggleLoadingOverlay(true, "Logging you in...");
        await login(email, password);
      }

      // 3. Best-effort profile phone (register doesn't accept it).
      try {
        await apiPost("profile.update", {phone});
      } catch (profileError) {
        // Non-fatal — the account and login already succeeded.
        console.warn("Profile phone update failed (non-critical):", profileError?.message);
      }

      // An unconfirmed address (register or the session says so): wait on the
      // "Check your email" panel; the form stays in memory.
      let current = null;
      try {
        current = await getSession();
      } catch (sessionError) {
        current = null;
      }
      if (verifyRequired || (current && current.emailVerificationRequired)) {
        toggleLoadingOverlay(false);
        showVerifyPanel(email, signedInUser ? "" : password, finishGroup);
        return;
      }

      await finishGroup();
    } catch (error) {
      toggleLoadingOverlay(false);
      toggleFormFields(true);

      let errorTitle = "Registration Error";
      let errorMessage = "An unexpected error occurred. Please try again.";
      if (error instanceof ApiError) {
        if (error.status === 0) {
          errorTitle = "Network Error";
          errorMessage = "Unable to connect to the server. Check your internet connection.";
        } else if (error.status === 422) {
          errorTitle = "Check Your Details";
          errorMessage = error.message;
        } else {
          errorMessage = error.message || errorMessage;
        }
      }

      showErrorDialog(errorTitle, errorMessage, "OK", () => {
        if (submitButton) submitButton.disabled = false;
      });
    }
  });
});

/*
 * DEFERRED — toast-and-report only, no invented endpoints:
 *
 * - Welcome/verification email: `register` sends nothing server-side (no
 *   endpoint exists for it). Needs an email hook if this is required.
 * - Senior-admin approval of a new registration (`createInvitationCode` +
 *   `pollForApproval` in the Firebase original): there is no pending-
 *   registration state in the SQL schema. Group creation is immediate.
 * - KYC/guarantor/collateral/required-documents toggles (nationalId,
 *   proofOfAddress, guarantor, employmentLetter, photo, bankDetails) and any
 *   rules-document upload: the `users` and `group_rules` tables have no
 *   columns for these — see BUILD_PLAN B20.
 * - Percentage-based penalty rate (`dailyPenaltyRate` / `loanPenaltyRate` /
 *   `maxPenaltyCap`): `group_rules` only has flat currency-amount penalty
 *   columns (loanPenaltyDailyAmount, contributionPenaltyDailyAmount), not a
 *   percentage rate. Only the fixed-amount penalty mode is wired here.
 * - Cycle settings (cycleStartDate, cycleLength, per-month cycleDates) and
 *   advanced settings (surplusDistribution, enableLoanBooking,
 *   autoMonthlyReports, allowPartialPayments, interestMethod,
 *   loanPeriodCalculation, requireCollateral, expectedMembers, governance
 *   free-text rules, WhatsApp number, co-admins): none of these map to a
 *   whitelisted rules.update or groups.create field. Not sent.
 * - Per-member payment-schedule pre-creation (seed money + 12 months of
 *   contribution rows) that the Firebase batch wrote up front: no endpoint
 *   creates payment rows ahead of an actual contribution being recorded.
 */
