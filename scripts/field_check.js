/*
 * field_check.js - instant checks on phone, email and number fields (ES module, no API calls).
 *
 * The server is the gate (api/lib/validate.php for phones; email and number checks in each handler).
 * This file only tells the person straight away, under the field, what is wrong:
 *   input[type=tel]     9 to 15 digits; spaces, dashes, dots, brackets and one leading "+" allowed
 *   input[type=email]   name@place.domain
 *   input[type=number]  digits only, inside the field's min/max, a whole number when the field has
 *                       no step or step="1" (step mismatches such as step=1000 are NOT checked)
 * A phone left exactly as it was when the field was first entered is not flagged (the server keeps an
 * unchanged saved number), so an old number never blocks saving the rest of a form.
 * Blank is never flagged here: "required" stays with each page's own checks.
 * Phone and email problems also go into setCustomValidity, so a normal form submit is stopped by the
 * browser. Fields inside an intl-tel-input wrapper (.iti) are left to that widget.
 *
 * Importing the file switches the live checks on for the whole page (once). Exports:
 *   checkPhone(text) -> {ok:true, value:"+265991234567"|""} | {ok:false, error}
 *   checkEmail(text) -> {ok:true} | {ok:false, error}
 *   fieldProblem(input) -> string | null
 *   checkFields(root) -> boolean   shows every problem under root, focuses the first; true = all fine
 * DOM is built with createElement/textContent only.
 */

export const PHONE_HINT = "Use 9 to 15 digits, for example 0991 234 567 or +265 991 234 567.";

/** Same rule as bn_phone_normalize() in api/lib/validate.php. */
export function checkPhone(text) {
  const t = String(text == null ? "" : text).trim();
  if (t === "") return { ok: true, value: "" };
  const compact = t.replace(/[\s\-().]+/g, "");
  if (!/^\+?[0-9]{9,15}$/.test(compact)) return { ok: false, error: "Not a valid phone number. " + PHONE_HINT };
  return { ok: true, value: compact };
}

const EMAIL_RE = /^[^\s@]+@[^\s@.]+(?:\.[^\s@.]+)+$/;

export function checkEmail(text) {
  const t = String(text == null ? "" : text).trim();
  if (t === "") return { ok: true };
  if (t.length > 255 || !EMAIL_RE.test(t)) return { ok: false, error: "Not a valid email address, for example name@example.com." };
  return { ok: true };
}

function isWholeOnly(input) {
  const step = input.getAttribute("step");
  return step == null || step.trim() === "" || step.trim() === "1";
}

function skipped(input) {
  if (!input || input.disabled || input.readOnly) return true;
  if (input.closest && input.closest(".iti")) return true;   // intl-tel-input validates its own field
  return false;
}

/** The plain-words problem with this field's current value, or null. */
export function fieldProblem(input) {
  if (skipped(input)) return null;
  const type = (input.getAttribute("type") || "").toLowerCase();
  if (type === "tel") {
    // A number already saved (the value when the field was first entered) is left alone: the server keeps it too.
    if (input.dataset.bnStart !== undefined && input.value === input.dataset.bnStart) return null;
    const r = checkPhone(input.value);
    return r.ok ? null : r.error;
  }
  if (type === "email") {
    if (input.validity && input.validity.typeMismatch) return checkEmail("@").error;
    const r = checkEmail(input.value);
    return r.ok ? null : r.error;
  }
  if (type === "number") {
    const v = input.validity || {};
    if (v.badInput) return "Enter a number using digits only.";
    if (input.value === "") return null;
    if (v.rangeUnderflow) return "Enter " + input.getAttribute("min") + " or more.";
    if (v.rangeOverflow) return "Enter " + input.getAttribute("max") + " or less.";
    if (isWholeOnly(input) && !/^-?\d+(?:\.0+)?$/.test(input.value.trim())) return "Enter a whole number (no decimals).";
  }
  return null;
}

let seq = 0;

function messageFor(input, create) {
  const id = input.dataset.bnFieldMsg;
  let msg = id ? document.getElementById(id) : null;
  if (msg || !create) return msg;
  msg = document.createElement("p");
  msg.className = "bn-field-msg";
  msg.id = "bnFieldMsg" + (++seq);
  msg.setAttribute("role", "alert");
  input.dataset.bnFieldMsg = msg.id;
  const described = (input.getAttribute("aria-describedby") || "").trim();
  input.setAttribute("aria-describedby", (described ? described + " " : "") + msg.id);
  input.insertAdjacentElement("afterend", msg);
  return msg;
}

/** Show or clear the message under one field. Returns true when the field is fine. */
function showProblem(input) {
  const problem = fieldProblem(input);
  const type = (input.getAttribute("type") || "").toLowerCase();
  if ((type === "tel" || type === "email") && typeof input.setCustomValidity === "function" && !skipped(input)) {
    input.setCustomValidity(problem || "");
  }
  const msg = messageFor(input, !!problem);
  if (problem) {
    msg.textContent = problem;
    msg.hidden = false;
    input.setAttribute("aria-invalid", "true");
  } else {
    if (msg) { msg.textContent = ""; msg.hidden = true; }
    input.removeAttribute("aria-invalid");
  }
  return !problem;
}

const SELECTOR = 'input[type="tel"], input[type="email"], input[type="number"]';

function isShown(input) {
  return !!(input.getClientRects && input.getClientRects().length);
}

/** Check every shown phone/email/number field under root. Focuses the first problem. */
export function checkFields(root) {
  const scope = root || document;
  let first = null;
  scope.querySelectorAll(SELECTOR).forEach((input) => {
    if (!isShown(input)) return;
    if (!showProblem(input) && !first) first = input;
  });
  if (first) first.focus();
  return !first;
}

function injectCss() {
  if (document.getElementById("bn-field-check-css")) return;
  const style = document.createElement("style");
  style.id = "bn-field-check-css";
  style.textContent =
    ".bn-field-msg{margin:4px 0 0;color:var(--bn-danger,#A8201A);font-size:0.8125rem;line-height:1.35}" +
    'input[aria-invalid="true"]{border-color:var(--bn-danger,#A8201A)}';
  document.head.appendChild(style);
}

function init() {
  if (typeof document === "undefined" || window.__bnFieldCheck) return;
  window.__bnFieldCheck = true;
  injectCss();
  const target = (e) => (e.target && e.target.matches && e.target.matches(SELECTOR) ? e.target : null);
  // Leaving a field (or changing it) shows the problem; while typing, a message only clears.
  document.addEventListener("focusin", (e) => {
    const t = target(e);
    if (t && t.dataset.bnStart === undefined) t.dataset.bnStart = t.value;
  });
  document.addEventListener("focusout", (e) => { const t = target(e); if (t) showProblem(t); });
  document.addEventListener("change", (e) => { const t = target(e); if (t) showProblem(t); });
  document.addEventListener("input", (e) => {
    const t = target(e);
    if (!t) return;
    if (t.getAttribute("aria-invalid") === "true") showProblem(t);
    else if (typeof t.setCustomValidity === "function" && /^(tel|email)$/i.test(t.getAttribute("type") || "") && !skipped(t)) {
      const p = fieldProblem(t);
      t.setCustomValidity(p || "");   // a normal submit is stopped even before the field is left
    }
  });
}

init();
