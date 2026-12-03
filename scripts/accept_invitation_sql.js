/**
 * accept_invitation_sql.js - the page behind the emailed invitation link (EMAIL_PLAN T9).
 *
 * The link carries ?invite= (a personal email invitation) or ?code= (a group join
 * code; ?token= is accepted as an alias for old links). The page asks
 * invitations.preview (no session needed) for the group name, logo and, for an
 * invite, the invited address and whether it already has an account. Then:
 *
 *   (a) signed in                 -> "Accept invitation"       -> invitations.accept
 *   (b) invite, account exists    -> inline sign-in, then accept
 *   (c) a new person              -> name + password (+ email for a code) -> invitations.accept
 *                                    (the server creates the account and opens the session)
 *   (d) bad, expired, missing link -> one plain sentence
 *
 * Everything that decides access (who may join, the read-only group check, the
 * email match, the account itself) is enforced by the server; the checks here only
 * save a round trip. Every text node goes through textContent, never innerHTML.
 * The password meter is the same scoring as scripts/reset_password_sql.js.
 */

import {apiGet, apiPost, getSession, login, logout, ApiError} from "./api.js";

const MIN_LENGTH = 8;
const DASHBOARD_URL = "user_dashboard.html";

const MSG_READ_ONLY = "This group is read-only: its trial or subscription has ended, so nobody can join right now.";
const MSG_WRONG_EMAIL = "This invitation was sent to a different email address. Sign in with the address it was sent to.";
const MSG_ACCOUNT_EXISTS = "An account with this email already exists. Sign in instead.";
const MSG_GENERIC = "Something went wrong. Check your connection and try again.";

document.addEventListener("DOMContentLoaded", async () => {
  const $ = (id) => document.getElementById(id);

  const params = new URLSearchParams(window.location.search);
  const invite = (params.get("invite") || "").trim();
  const code = invite === "" ? (params.get("code") || params.get("token") || "").trim() : "";
  const linkParam = invite !== "" ? {invite} : {code};

  const states = {
    loading: $("loadingState"),
    invalid: $("invalidState"),
    signedIn: $("signedInState"),
    signin: $("signinForm"),
    new: $("newForm"),
  };

  // What the preview told us about the link.
  let preview = null;

  /** Show exactly one state. */
  function showState(name) {
    for (const [key, el] of Object.entries(states)) {
      el.hidden = key !== name;
    }
  }

  function showError(message) {
    const el = $("errorMessage");
    el.textContent = message;
    el.hidden = message === "";
  }

  function setBusy(busy) {
    $("spinner").classList.toggle("hidden", !busy);
    for (const id of ["acceptBtn", "signOutBtn", "signinBtn", "toNewBtn", "newBtn", "toSigninBtn"]) {
      $(id).disabled = busy;
    }
  }

  function showInvalid(message) {
    $("groupInfo").hidden = true;
    if (message) $("invalidText").textContent = message;
    showError("");
    showState("invalid");
  }

  /** Group name and, only when the group has one, its logo. */
  function showGroup(data) {
    $("groupName").textContent = data.groupName || "";
    const logo = $("groupLogo");
    const url = typeof data.logoUrl === "string" ? data.logoUrl : "";
    // Only a path on this site: a stored logo path starts with a single "/".
    if (url.startsWith("/") && !url.startsWith("//")) {
      logo.alt = data.groupName || "Group logo";
      logo.onerror = () => {
        logo.hidden = true;
      };
      logo.src = url;
      logo.hidden = false;
    } else {
      logo.hidden = true;
    }
    $("groupInfo").hidden = false;
    $("pageSubtitle").textContent = "You have been invited to join this group.";
  }

  function wireToggle(buttonId, input) {
    const button = $(buttonId);
    button.addEventListener("click", () => {
      const reveal = input.type === "password";
      input.type = reveal ? "text" : "password";
      button.textContent = reveal ? "Hide" : "Show";
      button.setAttribute("aria-label", reveal ? "Hide password" : "Show password");
    });
  }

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
    const password = $("newPassword").value;
    const bars = $("strengthBars");
    const text = $("strengthText");
    bars.hidden = password === "";
    if (password === "") {
      text.textContent = "";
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
    bars.querySelectorAll(".strength-bar").forEach((bar, index) => {
      bar.style.background = index < score ? color : "var(--bn-gray-lighter)";
    });
    text.textContent = label;
    text.style.color = color;
  }

  /** The sign-in form: the invited address is fixed; a code link lets the person type theirs. */
  function openSignin(email) {
    const input = $("signinEmail");
    if (email) input.value = email;
    input.readOnly = preview.kind === "invite";
    $("toNewBtn").hidden = preview.kind === "invite";
    showState("signin");
    (input.readOnly || input.value !== "" ? $("signinPassword") : input).focus();
  }

  function openNew() {
    const input = $("newEmail");
    if (preview.kind === "invite") {
      input.value = preview.invitedEmail || "";
      input.readOnly = true;
    } else {
      input.readOnly = false;
    }
    $("toSigninBtn").hidden = preview.kind === "invite";
    showState("new");
  }

  function openSignedIn(user) {
    const who = user && user.email ? " as " + user.email : "";
    $("signedInText").textContent = "You are signed in" + who + ".";
    showState("signedIn");
  }

  function goToDashboard(result) {
    if (result && result.groupId) {
      sessionStorage.setItem("selectedGroupId", result.groupId);
    }
    window.location.href = DASHBOARD_URL;
  }

  /**
   * Post the accept. `extra` carries the new-person fields. On success the page
   * leaves; on failure the message is shown and false is returned.
   */
  async function accept(extra, context) {
    try {
      const result = await apiPost("invitations.accept", {...linkParam, ...extra});
      goToDashboard(result);
      return true;
    } catch (error) {
      handleAcceptError(error, context);
      return false;
    }
  }

  /** Plain-words messages; `context` is "signedIn", "signin" or "new". */
  function handleAcceptError(error, context) {
    if (!(error instanceof ApiError)) {
      showError(MSG_GENERIC);
      return;
    }
    switch (error.status) {
      case 402:
        showError(MSG_READ_ONLY);
        break;
      case 403:
        showError(MSG_WRONG_EMAIL);
        break;
      case 404:
        showInvalid("This invitation link is invalid or has expired. Ask your group admin to send a new one.");
        break;
      case 409:
        if (context === "new") {
          openSignin($("newEmail").value.trim());
          showError(MSG_ACCOUNT_EXISTS);
        } else {
          showError(error.message || "You have already used this invitation.");
        }
        break;
      case 401:
        // The session ended: start again from whichever form fits the link.
        if (preview.kind === "invite" && preview.accountExists) {
          openSignin(preview.invitedEmail);
        } else {
          openNew();
        }
        showError("Your session has ended. Please sign in again.");
        break;
      case 422:
        showError(error.message || MSG_GENERIC);
        break;
      default:
        showError(MSG_GENERIC);
    }
  }

  // ---- Static wiring -------------------------------------------------------
  wireToggle("toggleSigninPassword", $("signinPassword"));
  wireToggle("toggleNewPassword", $("newPassword"));
  $("newPassword").addEventListener("input", updateStrength);

  $("toNewBtn").addEventListener("click", () => {
    showError("");
    openNew();
  });
  $("toSigninBtn").addEventListener("click", () => {
    showError("");
    openSignin($("newEmail").value.trim());
  });

  $("acceptBtn").addEventListener("click", async () => {
    showError("");
    setBusy(true);
    const ok = await accept({}, "signedIn");
    if (!ok) setBusy(false);
  });

  $("signOutBtn").addEventListener("click", async () => {
    showError("");
    setBusy(true);
    try {
      await logout();
    } catch (error) {
      // Nothing to undo: fall through to the sign-in form either way.
    }
    setBusy(false);
    if (preview.kind === "invite" && !preview.accountExists) {
      openNew();
    } else {
      openSignin(preview.kind === "invite" ? preview.invitedEmail : "");
    }
  });

  $("signinForm").addEventListener("submit", async (event) => {
    event.preventDefault();
    showError("");
    const email = $("signinEmail").value.trim();
    const password = $("signinPassword").value;
    if (email === "" || password === "") {
      showError("Enter your email and password.");
      return;
    }
    setBusy(true);
    try {
      const user = await login(email, password);
      $("signinPassword").value = "";
      const ok = await accept({}, "signin");
      if (!ok) {
        // Signed in but not joined: offer the Accept button for a retry.
        openSignedIn(user);
        setBusy(false);
      }
    } catch (error) {
      if (error instanceof ApiError && error.status === 401) {
        showError("The email or password is not correct.");
      } else {
        showError(MSG_GENERIC);
      }
      setBusy(false);
    }
  });

  $("newForm").addEventListener("submit", async (event) => {
    event.preventDefault();
    showError("");
    const fullName = $("newName").value.trim();
    const email = $("newEmail").value.trim();
    const password = $("newPassword").value;
    if (fullName === "") {
      showError("Enter your full name.");
      $("newName").focus();
      return;
    }
    if (preview.kind === "code" && email === "") {
      showError("Enter your email address.");
      $("newEmail").focus();
      return;
    }
    if (password.length < MIN_LENGTH) {
      showError("Password must be at least 8 characters.");
      $("newPassword").focus();
      return;
    }
    const extra = {fullName, password};
    if (preview.kind === "code") extra.email = email;
    setBusy(true);
    const ok = await accept(extra, "new");
    if (!ok) setBusy(false);
  });

  // ---- Start ---------------------------------------------------------------
  if (invite === "" && code === "") {
    showInvalid("This invitation link is incomplete. Ask your group admin to send it again.");
    return;
  }

  try {
    preview = await apiGet("invitations.preview", linkParam);
  } catch (error) {
    if (error instanceof ApiError && error.status === 0) {
      showInvalid("Could not reach the server. Check your connection and reload this page.");
    } else {
      showInvalid("This invitation link is invalid or has expired. Ask your group admin to send a new one.");
    }
    return;
  }
  showGroup(preview);

  let user = null;
  try {
    user = await getSession();
  } catch (error) {
    user = null;
  }

  if (user) {
    openSignedIn(user);
  } else if (preview.kind === "invite" && preview.accountExists) {
    openSignin(preview.invitedEmail);
  } else {
    openNew();
  }
});
