/**
 * STORY_PLAN S2 (owner 2026-12-10): the one hover / tap / focus "slip" behind a figure.
 *
 * Any element with data-breakdown (written by breakdown_data.js setBreakdown: a JSON list of {label, value}) shows a
 * small ledger slip next to it: label left, amount right in the serif. Mouse: hover. Keyboard: the element is
 * focusable (setBreakdown gives it tabindex 0), the slip opens on focus, Escape closes it. Touch: the first tap opens
 * the slip and does NOT follow the link or open the row the figure sits in; a second tap on the same figure goes
 * through; a tap anywhere else closes it.
 *
 * The slip is ONE fixed-position node on <body> (never inside a cell, so a table's sort, filter and copy never read
 * it). It only shows strings the server already formatted: nothing is added, summed or compared here.
 * Text reaches the page only through textContent. Imported for its side effect by breakdown_data.js.
 */

const SEL = "[data-breakdown]";
const SLIP_ID = "bnBreakdownSlip";
const GAP = 6; // px between figure and slip
const EDGE = 8; // px kept clear at the screen edge

let slip = null;
let current = null; // the element whose slip is open
let touching = false; // a touch is in progress (focus it causes must not open the slip on its own)
let wasOpen = false; // at touch start: was this very figure's slip already open?
let raf = 0;

/** The parts of an element, or [] when the attribute is not a list of {label, value}. */
function partsOf(el) {
  try {
    const list = JSON.parse(el.getAttribute("data-breakdown") || "[]");
    if (!Array.isArray(list)) return [];
    return list.filter((p) => p && typeof p.label === "string" && typeof p.value === "string");
  } catch (_) {
    return [];
  }
}

function ensureSlip() {
  if (slip && slip.isConnected) return slip;
  slip = document.createElement("div");
  slip.id = SLIP_ID;
  slip.className = "bn-slip";
  slip.setAttribute("role", "tooltip");
  slip.hidden = true;
  document.body.appendChild(slip);
  return slip;
}

/** Put the slip below the figure (above it when there is no room), inside the screen at any width. */
function place() {
  if (!slip || !current || !current.isConnected) { close(); return; }
  const r = current.getBoundingClientRect();
  const vw = document.documentElement.clientWidth;
  const vh = document.documentElement.clientHeight;
  slip.style.maxWidth = `${Math.max(160, Math.min(320, vw - 2 * EDGE))}px`;
  slip.style.left = "0px";
  slip.style.top = "0px";
  const w = slip.offsetWidth;
  const h = slip.offsetHeight;
  let left = r.left;
  if (left + w > vw - EDGE) left = r.right - w; // hang from the figure's right edge instead
  left = Math.max(EDGE, Math.min(left, vw - EDGE - w));
  let top = r.bottom + GAP;
  if (top + h > vh - EDGE && r.top - GAP - h >= EDGE) top = r.top - GAP - h;
  top = Math.max(EDGE, top);
  slip.style.left = `${Math.round(left)}px`;
  slip.style.top = `${Math.round(top)}px`;
}

function open(el) {
  const parts = partsOf(el);
  if (!parts.length) return;
  if (current && current !== el) current.removeAttribute("aria-describedby");
  const s = ensureSlip();
  s.replaceChildren();
  for (const p of parts) {
    const row = document.createElement("div");
    row.className = "bn-slip-row";
    const label = document.createElement("span");
    label.className = "bn-slip-label";
    label.textContent = p.label;
    const value = document.createElement("span");
    value.className = "bn-slip-value";
    value.textContent = p.value;
    row.append(label, value);
    s.appendChild(row);
  }
  current = el;
  el.setAttribute("aria-describedby", SLIP_ID);
  s.hidden = false;
  place();
}

function close() {
  if (current) current.removeAttribute("aria-describedby");
  current = null;
  if (slip) slip.hidden = true;
}

const figureOf = (t) => (t && t.closest ? t.closest(SEL) : null);

function onOver(e) {
  if (e.pointerType !== "mouse") return;
  const el = figureOf(e.target);
  if (el && el !== current) open(el);
}
function onOut(e) {
  if (e.pointerType !== "mouse" || !current) return;
  const el = figureOf(e.target);
  if (el && el === current && !(e.relatedTarget && el.contains(e.relatedTarget))) {
    // Keyboard focus keeps its slip; the mouse leaving only closes one the mouse opened.
    if (!(document.activeElement === el && el.matches(":focus-visible"))) close();
  }
}
function onFocusIn(e) {
  if (touching) return; // a tap focuses the figure; the tap handler decides
  const el = figureOf(e.target);
  if (el && el.matches(":focus-visible")) open(el); // a mouse click that focuses it is not a keyboard visit
}
function onFocusOut(e) {
  if (figureOf(e.target) === current) close();
}

function onPointerDown(e) {
  if (e.pointerType === "mouse") { touching = false; }
  else { touching = true; }
  const el = figureOf(e.target);
  wasOpen = !!el && el === current;
  // A press anywhere else closes the slip (outside tap).
  if (current && el !== current) close();
}
function endTouch() {
  setTimeout(() => { touching = false; }, 400);
}

/** Capture phase: runs before the link, the row and the figure card's own handlers. */
function onClick(e) {
  if (!touching) return;
  const el = figureOf(e.target);
  if (!el) return;
  if (wasOpen) {
    close(); // second tap on the same figure: let it do what it always did
    return;
  }
  e.preventDefault();
  e.stopPropagation();
  open(el);
}

function onKey(e) {
  if (e.key === "Escape" && current) close();
}
function onMove() {
  if (!current || raf) return;
  raf = requestAnimationFrame(() => { raf = 0; place(); });
}

/** Figures that have a slip are reachable by keyboard even when the page's script set the attribute directly. */
function makeFocusable(root) {
  const list = root.matches && root.matches(SEL) ? [root] : [];
  if (root.querySelectorAll) list.push(...root.querySelectorAll(SEL));
  for (const el of list) {
    // The plain title is the fallback for a page without this script; with it there must be only one tooltip.
    if (el.hasAttribute("title")) el.removeAttribute("title");
    if (!el.hasAttribute("tabindex") && !/^(A|BUTTON|INPUT|SELECT|TEXTAREA)$/.test(el.tagName)) el.setAttribute("tabindex", "0");
  }
}

function init() {
  if (typeof document === "undefined" || window.__bnBreakdownSlip) return;
  window.__bnBreakdownSlip = true;
  document.addEventListener("pointerover", onOver);
  document.addEventListener("pointerout", onOut);
  document.addEventListener("focusin", onFocusIn);
  document.addEventListener("focusout", onFocusOut);
  document.addEventListener("pointerdown", onPointerDown, true);
  document.addEventListener("pointerup", endTouch, true);
  document.addEventListener("pointercancel", endTouch, true);
  document.addEventListener("click", onClick, true);
  document.addEventListener("keydown", onKey);
  window.addEventListener("scroll", onMove, true);
  window.addEventListener("resize", onMove);
  makeFocusable(document);
  // Figures are drawn later by the page's own script: keep them focusable and free of a second tooltip.
  new MutationObserver((records) => {
    for (const r of records) {
      if (r.type === "attributes") makeFocusable(r.target);
      else for (const n of r.addedNodes) if (n.nodeType === 1) makeFocusable(n);
    }
    if (current && !current.isConnected) close();
  }).observe(document.documentElement, {
    subtree: true, childList: true, attributes: true, attributeFilter: ["data-breakdown"],
  });
}

init();
