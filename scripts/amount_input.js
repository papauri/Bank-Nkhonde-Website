/*
 * amount_input.js - thousands separators while a person types an amount (ES module; string operations only).
 *
 * This app moves real money, so nothing here ever turns text into a number: no Number(), parseFloat() or maths.
 * The commas are display only. What is sent to the server is always the PLAIN text from plainAmountText()
 * ("50,000.5" -> "50000.5"); the server and sheet_grid.js parseAmountText() do the real validation.
 * Importing this file in plain node is safe: `document` is never touched at import time.
 *
 * ---- Pure exports -------------------------------------------------------------------------------
 *   formatAmountText(text)       -> "50000" -> "50,000"; "50,000.5" -> "50,000.5"; " 1 000 " -> "1,000".
 *                                   Keeps digits and ONE ".", at most 2 decimals, drops everything else
 *                                   (minus, letters, spaces, a second "."), drops leading zeros, "." -> "0.".
 *   plainAmountText(text)        -> the same text without commas, spaces or a trailing ".": "50,000." -> "50000".
 *   formatAmountWithCaret(raw, caret, previous?, inputType?) -> {text, caret}
 *                                   caret stays at the same digit; backspace/delete over a comma removes the
 *                                   neighbouring digit instead of getting stuck.
 *
 * ---- DOM ----------------------------------------------------------------------------------------
 *   attachAmountInput(input, {onPreview?}) -> {setValue(text), plain(), detach()}
 *       Makes the input type="text" inputmode="decimal" and formats it as you type, paste or edit.
 *       Attaching twice to one input is a no-op (returns the same handle).
 *       onPreview(plainText) is the HOOK for the server preview line (SIMPLIFY_PLAN C10): called after every
 *       change with the plain amount string ("" when empty). Nothing is shown here; no preview is computed.
 *   setAmountValue(input, text)  -> sets a value (e.g. a loaded figure) already formatted.
 */

/** Keep digits and the first ".", at most 2 decimals. Returns {chars: string[], caret: number}. */
function keepChars(raw, caret) {
  const s = typeof raw === 'string' ? raw : (raw == null ? '' : String(raw));
  const stop = caret == null ? s.length : caret;
  const chars = [];
  let dot = false; let dec = 0; let c = 0;
  for (let i = 0; i < s.length; i++) {
    const ch = s[i];
    let keep = false;
    if (ch >= '0' && ch <= '9') {
      if (!dot) keep = true;
      else if (dec < 2) { dec += 1; keep = true; }
    } else if (ch === '.' && !dot) { dot = true; keep = true; }
    if (keep) { chars.push(ch); if (i < stop) c += 1; }
  }
  return { chars, caret: c };
}

/** "." -> "0."; leading zeros dropped ("0005" -> "5", "0.5" kept). */
function tidy(state) {
  const chars = state.chars; let c = state.caret;
  if (chars[0] === '.') { chars.unshift('0'); c += 1; }
  while (chars.length > 1 && chars[0] === '0' && chars[1] !== '.') { chars.shift(); if (c > 0) c -= 1; }
  return { chars, caret: c };
}

/** Insert a comma before every group of 3 integer digits; place the caret after `caret` kept characters. */
function build(state) {
  const chars = state.chars;
  const dotAt = chars.indexOf('.');
  const intLen = dotAt < 0 ? chars.length : dotAt;
  let text = ''; let outCaret = -1;
  for (let j = 0; j < chars.length; j++) {
    if (j === state.caret) outCaret = text.length;
    if (j > 0 && j < intLen && (intLen - j) % 3 === 0) text += ',';
    text += chars[j];
  }
  if (outCaret < 0) outCaret = text.length;
  return { text, caret: outCaret };
}

export function formatAmountText(text) {
  return build(tidy(keepChars(text, null))).text;
}

export function plainAmountText(text) {
  const t = formatAmountText(text).replace(/,/g, '');
  return t.charAt(t.length - 1) === '.' ? t.slice(0, -1) : t;
}

export function formatAmountWithCaret(raw, caret, previous, inputType) {
  const state = keepChars(raw, caret);
  if (typeof previous === 'string' && typeof inputType === 'string' && /^deleteContent(Backward|Forward)$/.test(inputType)
      && typeof raw === 'string' && raw.length < previous.length
      && state.chars.join('') === keepChars(previous, null).chars.join('')) {
    // Only a comma (or other separator) vanished: delete the digit next to it instead.
    if (inputType === 'deleteContentBackward') { if (state.caret > 0) { state.chars.splice(state.caret - 1, 1); state.caret -= 1; } }
    else if (state.caret < state.chars.length) state.chars.splice(state.caret, 1);
  }
  return build(tidy(state));
}

const HANDLES = new WeakMap();

export function setAmountValue(input, text) {
  const t = formatAmountText(text);
  input.value = t;
  const h = HANDLES.get(input);
  if (h) h.last = t;
  return t;
}

export function attachAmountInput(input, options = {}) {
  if (!input) return null;
  if (HANDLES.has(input)) return HANDLES.get(input).api;
  if (input.type !== 'text') input.type = 'text';
  input.inputMode = 'decimal';
  input.setAttribute('autocomplete', 'off');

  const state = { last: '', api: null };
  const notify = () => { if (typeof options.onPreview === 'function') options.onPreview(plainAmountText(input.value)); };

  const onInput = (e) => {
    const raw = input.value;
    const caret = typeof input.selectionStart === 'number' ? input.selectionStart : raw.length;
    const r = formatAmountWithCaret(raw, caret, state.last, e && e.inputType);
    if (r.text !== raw) {
      input.value = r.text;
      try { input.setSelectionRange(r.caret, r.caret); } catch (err) { /* not focusable yet */ }
    }
    state.last = r.text;
    notify();
  };
  const onBlur = () => {
    // "50." is not an amount: drop the dangling point when the person leaves the box.
    if (input.value.charAt(input.value.length - 1) === '.') { input.value = input.value.slice(0, -1); state.last = input.value; notify(); }
  };
  input.addEventListener('input', onInput);
  input.addEventListener('blur', onBlur);

  state.api = {
    setValue(text) { setAmountValue(input, text); notify(); },
    plain() { return plainAmountText(input.value); },
    detach() { input.removeEventListener('input', onInput); input.removeEventListener('blur', onBlur); HANDLES.delete(input); },
  };
  HANDLES.set(input, state);
  if (input.value !== '') { input.value = formatAmountText(input.value); state.last = input.value; }
  return state.api;
}
