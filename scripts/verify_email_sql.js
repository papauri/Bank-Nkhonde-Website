/**
 * verify_email_sql.js - spends the emailed confirmation token.
 *
 * Reads ?token= from the URL and posts {token} to email.verify.confirm (no session
 * needed). The server answers one generic 400 for an unknown, expired or already
 * used token; any failure here shows the same plain sentence.
 * Every text node goes through textContent, never innerHTML.
 *
 * ?mode=email-change (MEMBER_EDIT_PLAN E4): the link from "Change email" in
 * Settings. Posts {token} to profile.confirmEmail (no session needed); the
 * server swaps the address only while the account still has the old one.
 */

import {apiPost} from "./api.js";

document.addEventListener("DOMContentLoaded", async () => {
  const loadingState = document.getElementById("loadingState");
  const successState = document.getElementById("successState");
  const invalidState = document.getElementById("invalidState");
  const pageTitle = document.getElementById("pageTitle");
  const pageSubtitle = document.getElementById("pageSubtitle");

  const params = new URLSearchParams(window.location.search);
  const isChange = params.get("mode") === "email-change";

  /** Set the message and the button text of one state block. */
  function setStateText(block, message, button) {
    const p = block.querySelector(".verify-message");
    const a = block.querySelector("a");
    if (p) p.textContent = message;
    if (a) a.textContent = button;
  }

  if (isChange) {
    document.title = "Confirm your new email - Bank Nkhonde";
    pageTitle.textContent = "Confirming your new email";
    setStateText(successState, "Your email address was changed. Sign in with your new email from now on.", "Sign in");
    setStateText(invalidState, "This confirmation link is invalid or has expired.", "Sign in");
  }

  /** Show exactly one of the three states. */
  function showState(state) {
    loadingState.hidden = state !== "loading";
    successState.hidden = state !== "success";
    invalidState.hidden = state !== "invalid";
    if (state === "success") {
      pageTitle.textContent = isChange ? "Email changed" : "Email confirmed";
      pageSubtitle.textContent = "Thank you.";
    } else if (state === "invalid") {
      pageTitle.textContent = "Link not valid";
      pageSubtitle.textContent = "This link cannot be used.";
    }
  }

  const token = params.get("token") || "";
  if (token === "") {
    showState("invalid");
    return;
  }

  try {
    await apiPost(isChange ? "profile.confirmEmail" : "email.verify.confirm", {token});
    showState("success");
  } catch (error) {
    // 409: the new address was taken by another account meanwhile (server wording).
    if (isChange && error && error.status === 409 && error.message) {
      setStateText(invalidState, error.message, "Sign in");
    }
    showState("invalid");
  }
});
