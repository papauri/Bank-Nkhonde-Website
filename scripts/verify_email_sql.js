/**
 * verify_email_sql.js - spends the emailed confirmation token.
 *
 * Reads ?token= from the URL and posts {token} to email.verify.confirm (no session
 * needed). The server answers one generic 400 for an unknown, expired or already
 * used token; any failure here shows the same plain sentence.
 * Every text node goes through textContent, never innerHTML.
 */

import {apiPost} from "./api.js";

document.addEventListener("DOMContentLoaded", async () => {
  const loadingState = document.getElementById("loadingState");
  const successState = document.getElementById("successState");
  const invalidState = document.getElementById("invalidState");
  const pageTitle = document.getElementById("pageTitle");
  const pageSubtitle = document.getElementById("pageSubtitle");

  /** Show exactly one of the three states. */
  function showState(state) {
    loadingState.hidden = state !== "loading";
    successState.hidden = state !== "success";
    invalidState.hidden = state !== "invalid";
    if (state === "success") {
      pageTitle.textContent = "Email confirmed";
      pageSubtitle.textContent = "Thank you.";
    } else if (state === "invalid") {
      pageTitle.textContent = "Link not valid";
      pageSubtitle.textContent = "This link cannot be used.";
    }
  }

  const token = new URLSearchParams(window.location.search).get("token") || "";
  if (token === "") {
    showState("invalid");
    return;
  }

  try {
    await apiPost("email.verify.confirm", {token});
    showState("success");
  } catch (error) {
    showState("invalid");
  }
});
