/**
 * reset_password_sql.js - redeems the emailed reset token.
 *
 * Reads ?token= from the URL and posts {token, password} to password.reset.perform.
 * The token check and the password rules are enforced server-side; the checks here
 * (8+ characters, both fields match) are only to save a round trip.
 * The strength meter uses the same scoring as the registration form
 * (scripts/registration-password-strength.js), which cannot be imported because it
 * binds to the registration form's DOM at load time.
 * Every text node goes through textContent, never innerHTML.
 */

import {apiPost, ApiError} from "./api.js";

const MIN_LENGTH = 8;

document.addEventListener("DOMContentLoaded", () => {
  const form = document.getElementById("resetForm");
  const successState = document.getElementById("successState");
  const invalidState = document.getElementById("invalidState");
  const pageTitle = document.getElementById("pageTitle");
  const pageSubtitle = document.getElementById("pageSubtitle");
  const formError = document.getElementById("formError");
  const passwordInput = document.getElementById("password");
  const confirmInput = document.getElementById("confirmPassword");
  const submitBtn = document.getElementById("submitBtn");
  const spinner = document.getElementById("spinner");
  const strengthBars = document.getElementById("strengthBars");
  const strengthText = document.getElementById("strengthText");
  const matchText = document.getElementById("matchText");

  const token = new URLSearchParams(window.location.search).get("token") || "";

  /** Show exactly one of the three states. */
  function showState(state) {
    form.hidden = state !== "form";
    successState.hidden = state !== "success";
    invalidState.hidden = state !== "invalid";
    if (state === "success") {
      pageTitle.textContent = "Password changed";
      pageSubtitle.textContent = "You can now sign in.";
    } else if (state === "invalid") {
      pageTitle.textContent = "Reset link not valid";
      pageSubtitle.textContent = "This link cannot be used.";
    }
  }

  function showFormError(message) {
    formError.textContent = message;
    formError.hidden = false;
  }

  function clearFormError() {
    formError.textContent = "";
    formError.hidden = true;
  }

  function setBusy(busy) {
    submitBtn.disabled = busy;
    spinner.classList.toggle("hidden", !busy);
  }

  // No token in the URL: nothing to redeem.
  if (token === "") {
    showState("invalid");
    return;
  }
  showState("form");

  /** Show/hide toggle for a password field. */
  function wireToggle(buttonId, input) {
    const button = document.getElementById(buttonId);
    button.addEventListener("click", () => {
      const reveal = input.type === "password";
      input.type = reveal ? "text" : "password";
      button.textContent = reveal ? "Hide" : "Show";
      button.setAttribute("aria-label", reveal ? "Hide password" : "Show password");
    });
  }
  wireToggle("togglePassword", passwordInput);
  wireToggle("toggleConfirmPassword", confirmInput);

  /** Same scoring as registration: length 6 and 8, mixed case, digit, symbol. */
  function scorePassword(password) {
    let score = 0;
    if (password.length >= 6) score++;
    if (password.length >= 8) score++;
    if (/[a-z]/.test(password) && /[A-Z]/.test(password)) score++;
    if (/\d/.test(password)) score++;
    if (/[^a-zA-Z0-9]/.test(password)) score++;
    return score;
  }

  function updateStrength() {
    const password = passwordInput.value;
    strengthBars.hidden = password === "";
    if (password === "") {
      strengthText.textContent = "";
      return;
    }
    const score = scorePassword(password);
    let label;
    let color;
    if (score <= 1) {
      label = "Weak";
      color = "var(--bn-danger)";
    } else if (score === 2) {
      label = "Fair";
      color = "var(--bn-warning)";
    } else if (score === 3) {
      label = "Good";
      color = "var(--bn-success)";
    } else {
      label = "Strong";
      color = "var(--bn-success-dark)";
    }
    strengthBars.querySelectorAll(".strength-bar").forEach((bar, index) => {
      bar.style.background = index < score ? color : "var(--bn-gray-lighter)";
    });
    strengthText.textContent = label;
    strengthText.style.color = color;
  }

  function updateMatch() {
    const confirm = confirmInput.value;
    if (confirm === "") {
      matchText.textContent = "";
      return;
    }
    const same = passwordInput.value === confirm;
    matchText.textContent = same ? "Passwords match" : "Passwords do not match";
    matchText.style.color = same ? "var(--bn-success-dark)" : "var(--bn-danger)";
  }

  passwordInput.addEventListener("input", () => {
    updateStrength();
    updateMatch();
  });
  confirmInput.addEventListener("input", updateMatch);

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    clearFormError();

    const password = passwordInput.value;
    if (password.length < MIN_LENGTH) {
      showFormError("Password must be at least 8 characters.");
      passwordInput.focus();
      return;
    }
    if (password !== confirmInput.value) {
      showFormError("The two passwords do not match.");
      confirmInput.focus();
      return;
    }

    setBusy(true);
    try {
      await apiPost("password.reset.perform", {token, password});
      passwordInput.value = "";
      confirmInput.value = "";
      showState("success");
    } catch (error) {
      if (error instanceof ApiError && error.status === 400) {
        // The server's one generic answer for a bad, expired or used token.
        showState("invalid");
      } else if (error instanceof ApiError && error.status === 422) {
        showFormError(error.message);
      } else {
        showFormError("Something went wrong. Check your connection and try again.");
      }
    } finally {
      setBusy(false);
    }
  });
});
