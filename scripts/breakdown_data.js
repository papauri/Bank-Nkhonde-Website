/**
 * STORY_PLAN S1 (owner 2026-12-10): the DATA half of the hover/tap breakdowns and the highlight stamps.
 *
 * setBreakdown() puts the parts behind a figure on its element as data-breakdown (a JSON list of
 * {label, value}) for the shared slip (breakdown_popover.js, S2) to read. The slip opens on hover, focus and tap, so no
 * plain title is set (one tooltip, not two).
 * Every value is a SERVER money string already passed through formatCurrency by the caller: nothing is added,
 * subtracted or compared here.
 *
 * stampsFor() builds the small stamps (BEHIND, LATE, TOP BORROWER, TOP INTEREST) from flags the SERVER worked
 * out. createElement + textContent only.
 */

import "./breakdown_popover.js?v=20261228";

/**
 * @param {?Element} el the figure's element
 * @param {Array<{label: string, value: string}>} parts in display order; empty values are left out
 */
export function setBreakdown(el, parts) {
  if (!el) return;
  const list = (Array.isArray(parts) ? parts : [])
    .filter((p) => p && p.label && p.value != null && p.value !== "")
    .map((p) => ({ label: String(p.label), value: String(p.value) }));
  if (!list.length) {
    el.removeAttribute("data-breakdown");
    return;
  }
  el.setAttribute("data-breakdown", JSON.stringify(list));
  el.removeAttribute("title"); // the slip is the tooltip
  // Reachable by keyboard (the slip opens on focus); a link or button already is.
  if (!el.hasAttribute("tabindex") && !/^(A|BUTTON|INPUT|SELECT|TEXTAREA)$/.test(el.tagName)) el.setAttribute("tabindex", "0");
}

/** Stamp words and their badge colour (existing .badge-* classes). */
const STAMPS = {
  behind: ["BEHIND", "badge-danger"],
  late: ["LATE", "badge-danger"],
  topBorrower: ["TOP BORROWER", "badge-warning"],
  topInterest: ["TOP INTEREST", "badge-success"],
};

/** What each stamp means (its title). */
const STAMP_HELP = {
  behind: "Has money past its due date.",
  late: "Has a loan instalment past its due date.",
  topBorrower: "One of the 3 members who borrowed the most this cycle.",
  topInterest: "One of the 3 members who paid the most loan interest this cycle.",
};

/**
 * @param {{behind: boolean, late: boolean, topBorrower: boolean, topInterest: boolean}} flags server flags
 * @param {Object<string, string>=} help a different meaning (title) per stamp key, where a screen ranks or
 *     judges differently
 * @return {Array<HTMLElement>} the stamps, in a fixed order (problems first)
 */
export function stampsFor(flags, help = {}) {
  const out = [];
  for (const key of ["behind", "late", "topBorrower", "topInterest"]) {
    if (!flags || flags[key] !== true) continue;
    const [text, cls] = STAMPS[key];
    const s = document.createElement("span");
    s.className = `badge ${cls} bn-stamp`;
    s.dataset.stamp = key;
    s.textContent = text;
    s.title = (help && help[key]) || STAMP_HELP[key];
    out.push(s);
  }
  return out;
}

/**
 * The stamp words as plain text (for cells that only take text, e.g. the Sheet grid).
 * @param {Object} flags server flags
 * @return {Array<string>}
 */
export function stampWords(flags) {
  return ["behind", "late", "topBorrower", "topInterest"]
    .filter((key) => flags && flags[key] === true)
    .map((key) => STAMPS[key][0]);
}
