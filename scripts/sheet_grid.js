/*
 * sheet_grid.js - spreadsheet-style grid engine (ES module, no API calls, no money maths).
 *
 * The grid only displays, edits and reports strings. Amounts are validated/normalised to "1000.00"
 * text and sent back as strings; the server does all money arithmetic. Totals are strings supplied
 * by the host (setTotals / row.total); the grid never adds anything up.
 * Importing this file in plain node is safe: `document` is only touched inside createSheetGrid().
 *
 * ---- Pure exports -------------------------------------------------------------------------------
 *   parsePastedText(text)  -> string[][]   TSV (Excel/Sheets clipboard). CRLF/LF/CR rows, one trailing
 *                                          newline ignored, "quoted" cells may hold tabs, newlines and
 *                                          doubled quotes ("").
 *   parseAmountText(text)  -> {ok:true, value:"1000.00"} | {ok:false, error}
 *                                          Max 2 dp, "1,000.00" ok, "5" -> "5.00"; "", "-5", "1.234",
 *                                          "abc" -> error.
 *
 * ---- createSheetGrid(container, options) -> grid ------------------------------------------------
 *   options.columns   [{key, label, type?: 'text'|'amount'|'phone'|'status', width?: px, help?: string}]
 *                     The first column is the sticky row header. 'amount' cells are validated through
 *                     parseAmountText; 'phone' cells through checkPhone (blank allowed, stored compact
 *                     "0991234567"); 'status' columns get a drop-down filter; others a text filter.
 *                     `help` text is shown behind a small "?" next to the column title.
 *   options.rows      [{id, values:{[colKey]: string}, total?: string, locked?: boolean, ...anything}]
 *   options.cellView(row, col, value) -> string | {text, title?, className?}   optional display override
 *   options.isEditable(row, col) -> boolean    default: !row.locked && !col.locked
 *   options.onEdit({rowId, colKey, value, oldValue, source:'edit'|'paste'}) -> void | false | {ok:false,error}
 *                     Called before an edit is applied; return false / {ok:false,error} to reject it.
 *   options.onPaste(result)   called after a paste with the same object paste() returns
 *   options.onChange(count)   called when the number of unsaved changed cells changes
 *   options.totals    {label?: string, values: {[colKey]: string}, grand?: string}   footer row
 *   options.totalColumnLabel / totalColumnHelp   heading + "?" text of the per-row total column
 *                     (shown when any row has a `total` string)
 *   options.readOnly  true = never editable, no toggle. Otherwise a "View only" toggle is shown, ON by
 *                     default; turn it off to edit.
 *
 *   grid.getChanges()      -> [{rowId, colKey, oldValue, value}]   unsaved edits (strings)
 *   grid.clearChanges()    call after a successful save: current values become the saved baseline
 *   grid.setRows(rows)     replace data (clears changes, undo and filters, keeps the sort)
 *   grid.setTotals(totals) replace the footer row
 *   grid.setViewOnly(bool) / grid.isViewOnly()
 *   grid.undo()            undo the last edit or paste (also Ctrl+Z)
 *   grid.discard()         drop ALL unsaved edits after a confirm ("Discard N unsaved changes?"), restore the
 *                          loaded values, clear undo; sends nothing. The toolbar's "Discard changes" button
 *                          (disabled with no changes) calls it. Returns true when it discarded.
 *   Amount cells show plain amounts with thousands commas ("5000.00" -> "5,000.00") and the editor adds commas
 *   as you type (scripts/amount_input.js); getChanges() still returns plain "5000.00" strings.
 *   grid.paste(text)       -> {applied, unchanged, outside, skipped:[{rowId,colKey,reason:'locked'|'invalid'|'rejected',message}]}
 *                            (plus viewOnly:true and nothing applied when View only is on)
 *   grid.destroy()
 *
 * Keys: arrows move; Tab / Shift+Tab move across (and leave the grid at the ends); Enter edits the cell,
 * and inside the editor saves and moves down; typing starts an edit; F2 edits keeping the text;
 * Esc cancels; Ctrl+Z undoes; Ctrl+V pastes a block starting at the selected cell.
 * DOM is built with createElement/textContent only. CSS is injected once, every class starts "bnsg-".
 */

import { attachAmountInput, formatAmountText } from './amount_input.js?v=20261213';
import { checkPhone } from './field_check.js?v=20261211';

// ---------------------------------------------------------------------------------------------
// Pure helpers (no DOM)
// ---------------------------------------------------------------------------------------------

/** Parse clipboard text (tab separated, optionally quoted) into rows of cells. */
export function parsePastedText(text) {
  const s = typeof text === 'string' ? text : '';
  const rows = [];
  let row = [];
  let field = '';
  let atRowStart = true;   // nothing consumed for the current row yet
  let i = 0;
  const n = s.length;
  while (i < n) {
    const ch = s[i];
    atRowStart = false;
    if (ch === '"' && field === '' && (i === 0 || s[i - 1] === '\t' || s[i - 1] === '\n' || s[i - 1] === '\r')) {
      // quoted cell: read to the closing quote ("" is a literal quote)
      i += 1;
      for (;;) {
        if (i >= n) break;               // unterminated: keep what we have
        if (s[i] === '"') {
          if (s[i + 1] === '"') { field += '"'; i += 2; continue; }
          i += 1;
          break;
        }
        field += s[i];
        i += 1;
      }
      continue;                          // the next char is a delimiter (or stray text, kept as is)
    }
    if (ch === '\t') {
      row.push(field); field = ''; i += 1;
    } else if (ch === '\r' || ch === '\n') {
      row.push(field); field = '';
      rows.push(row); row = [];
      atRowStart = true;
      i += (ch === '\r' && s[i + 1] === '\n') ? 2 : 1;
    } else {
      field += ch; i += 1;
    }
  }
  if (!atRowStart) { row.push(field); rows.push(row); }
  return rows;
}

const AMOUNT_RE = /^(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.(\d+))?$/;

/** Validate and normalise an amount typed or pasted by a person. Returns a string, never a number. */
export function parseAmountText(text) {
  if (typeof text !== 'string') return { ok: false, error: 'Enter an amount' };
  const t = text.trim();
  if (t === '') return { ok: false, error: 'Enter an amount' };
  if (t[0] === '-') return { ok: false, error: 'Amount cannot be negative' };
  const m = AMOUNT_RE.exec(t);
  if (!m) return { ok: false, error: 'Not a valid amount' };
  const frac = m[1] || '';
  if (frac.length > 2) return { ok: false, error: 'Use at most 2 decimal places' };
  const intPart = t.split('.')[0].replace(/,/g, '').replace(/^0+(?=\d)/, '');
  return { ok: true, value: intPart + '.' + (frac + '00').slice(0, 2) };
}

// Orders two normalised amount strings ("12.50") without turning them into numbers.
function compareAmountStrings(a, b) {
  const pa = parseAmountText(a); const pb = parseAmountText(b);
  if (!pa.ok && !pb.ok) return 0;
  if (!pa.ok) return 1;
  if (!pb.ok) return -1;
  const [ia, fa] = pa.value.split('.'); const [ib, fb] = pb.value.split('.');
  if (ia.length !== ib.length) return ia.length < ib.length ? -1 : 1;
  if (ia !== ib) return ia < ib ? -1 : 1;
  return fa === fb ? 0 : (fa < fb ? -1 : 1);
}

// ---------------------------------------------------------------------------------------------
// Styles (injected once)
// ---------------------------------------------------------------------------------------------

const STYLE_ID = 'bnsg-style';
const CSS = `
.bnsg{--bnsg-line:#E2E8F0;--bnsg-head:var(--bn-gray-100,#F1F5F9);--bnsg-ink:var(--bn-gray-900,#1E293B);--bnsg-muted:var(--bn-gray-700,#475569);--bnsg-accent:var(--bn-accent,#C9A227);--bnsg-changed:#FBF1CC;--bnsg-locked:var(--bn-gray-50,#F8FAFC);--bnsg-bad:var(--bn-danger-dark,#B91C1C);--bnsg-head-h:40px;font-size:14px;color:var(--bnsg-ink);max-width:100%;box-sizing:border-box}
.bnsg *{box-sizing:border-box}
.bnsg-bar{display:flex;flex-wrap:wrap;align-items:center;gap:8px 16px;margin:0 0 8px}
.bnsg-toggle{display:inline-flex;align-items:center;gap:8px;min-height:40px;cursor:pointer;font-weight:600}
.bnsg-toggle input{width:18px;height:18px;accent-color:var(--bnsg-accent)}
.bnsg-btn{min-height:40px;padding:0 14px;border:1px solid var(--bnsg-line);border-radius:6px;background:#fff;color:var(--bnsg-ink);font:inherit;cursor:pointer}
.bnsg-btn:disabled{opacity:.5;cursor:default}
.bnsg-count{color:var(--bnsg-muted)}
.bnsg-note{min-height:20px;margin:0 0 8px;color:var(--bnsg-muted)}
.bnsg-note.bnsg-bad{color:var(--bnsg-bad)}
.bnsg-scroll{max-height:var(--bnsg-max-height,70vh);overflow:auto;border:1px solid var(--bnsg-line);border-radius:6px;background:#fff;scroll-padding:84px 150px 44px 150px}
.bnsg-table{border-collapse:separate;border-spacing:0;width:max-content;min-width:100%}
.bnsg-table th,.bnsg-table td{border-right:1px solid var(--bnsg-line);border-bottom:1px solid var(--bnsg-line);padding:0 10px;text-align:left;vertical-align:middle;background:#fff}
.bnsg-table thead th{position:sticky;top:0;z-index:3;height:var(--bnsg-head-h);background:var(--bnsg-head);font-weight:600;white-space:nowrap}
.bnsg-table thead tr.bnsg-filters th{top:var(--bnsg-head-h);height:44px;padding:4px 6px;font-weight:400}
.bnsg-table tfoot td{position:sticky;bottom:0;z-index:2;background:var(--bnsg-head);font-weight:600;height:40px}
.bnsg-table td:first-child,.bnsg-table th:first-child{position:sticky;left:0;min-width:140px}
.bnsg-table tbody td:first-child{z-index:1;font-weight:600}
.bnsg-table thead th:first-child{z-index:4}
.bnsg-table tfoot td:first-child{z-index:3}
.bnsg-cell{height:40px;min-width:90px;white-space:nowrap;cursor:cell;outline:none}
.bnsg-cell.bnsg-amount,.bnsg-total.bnsg-amount,.bnsg-table tfoot td.bnsg-amount{text-align:right;font-variant-numeric:tabular-nums}
.bnsg-cell.bnsg-locked{background:var(--bnsg-locked);color:var(--bnsg-muted)}
.bnsg-cell.bnsg-changed{background:var(--bnsg-changed);box-shadow:inset 3px 0 0 var(--bnsg-accent)}
.bnsg-cell.bnsg-sel{outline:2px solid var(--bnsg-accent);outline-offset:-2px}
.bnsg-total{white-space:nowrap;font-weight:600;text-align:right;background:var(--bnsg-locked)}
.bnsg-sort{display:inline-flex;align-items:center;gap:4px;min-height:36px;padding:0;border:0;background:none;color:inherit;font:inherit;font-weight:600;cursor:pointer}
.bnsg-help{display:inline-flex;align-items:center;justify-content:center;width:18px;height:18px;margin-left:6px;border:1px solid var(--bnsg-muted);border-radius:50%;font-size:11px;font-weight:700;color:var(--bnsg-muted);cursor:help;vertical-align:middle}
.bnsg-filter{width:100%;min-width:80px;height:34px;padding:0 6px;border:1px solid var(--bnsg-line);border-radius:4px;background:#fff;color:var(--bnsg-ink);font:inherit}
.bnsg-editor{width:100%;min-width:80px;height:34px;padding:0 6px;border:2px solid var(--bnsg-accent);border-radius:4px;background:#fff;color:var(--bnsg-ink);font:inherit;font-size:16px}
.bnsg-editor[aria-invalid="true"]{border-color:var(--bnsg-bad)}
.bnsg-empty{padding:16px;color:var(--bnsg-muted)}
@media (max-width:640px){.bnsg-table td:first-child,.bnsg-table th:first-child{min-width:112px}}
`;

function ensureStyle(doc) {
  if (doc.getElementById(STYLE_ID)) return;
  const st = doc.createElement('style');
  st.id = STYLE_ID;
  st.textContent = CSS;
  (doc.head || doc.documentElement).appendChild(st);
}

// ---------------------------------------------------------------------------------------------
// Grid
// ---------------------------------------------------------------------------------------------

export function createSheetGrid(container, options = {}) {
  const doc = container.ownerDocument;
  ensureStyle(doc);

  const columns = (options.columns || []).slice();
  const nCols = columns.length;
  const forcedReadOnly = options.readOnly === true;
  const k = (rowId, colKey) => String(rowId) + '\u0001' + colKey;

  let entries = [];                 // {row, values, orig}
  let view = [];                    // visible entries (filtered + sorted)
  let tdGrid = [];                  // tdGrid[r][c]
  let totals = options.totals || null;
  let hasRowTotals = false;
  let viewOnly = true;
  let sort = { key: null, dir: 0 };  // dir 1 asc, -1 desc, 0 none
  let filters = {};
  const pending = new Map();
  let undoStack = [];
  let sel = null;                   // {entry, c}
  let editing = null;               // {entry, c, td, input, source}
  let lastCount = 0;

  // ---- DOM skeleton ----
  const root = doc.createElement('div');
  root.className = 'bnsg';
  const bar = doc.createElement('div'); bar.className = 'bnsg-bar';
  let toggleBox = null;
  if (!forcedReadOnly) {
    const label = doc.createElement('label'); label.className = 'bnsg-toggle';
    toggleBox = doc.createElement('input'); toggleBox.type = 'checkbox'; toggleBox.checked = true;
    const lt = doc.createElement('span'); lt.textContent = 'View only';
    label.append(toggleBox, lt);
    bar.appendChild(label);
  }
  const undoBtn = doc.createElement('button'); undoBtn.type = 'button'; undoBtn.className = 'bnsg-btn';
  undoBtn.textContent = 'Undo'; undoBtn.disabled = true;
  const discardBtn = doc.createElement('button'); discardBtn.type = 'button'; discardBtn.className = 'bnsg-btn';
  discardBtn.textContent = 'Discard changes'; discardBtn.disabled = true;
  discardBtn.title = 'Drop every unsaved change and go back to the loaded values. Nothing is sent.';
  const countEl = doc.createElement('span'); countEl.className = 'bnsg-count';
  if (!forcedReadOnly) bar.append(undoBtn, discardBtn, countEl);
  const note = doc.createElement('div'); note.className = 'bnsg-note'; note.setAttribute('role', 'status'); note.setAttribute('aria-live', 'polite');
  const scroll = doc.createElement('div'); scroll.className = 'bnsg-scroll';
  const table = doc.createElement('table'); table.className = 'bnsg-table'; table.setAttribute('role', 'grid');
  const thead = doc.createElement('thead'); const tbody = doc.createElement('tbody'); const tfoot = doc.createElement('tfoot');
  table.append(thead, tbody, tfoot);
  scroll.appendChild(table);
  root.append(bar, note, scroll);
  container.replaceChildren(root);

  function say(msg, bad) {
    note.textContent = msg || '';
    note.classList.toggle('bnsg-bad', !!bad);
  }

  // ---- data ----
  function loadRows(rows) {
    entries = (rows || []).map((row) => {
      const values = Object.assign({}, row.values || {});
      return { row: Object.assign({}, row, { values }), values, orig: Object.assign({}, values) };
    });
    hasRowTotals = entries.some((e) => e.row.total != null);
    pending.clear(); undoStack = []; editing = null; sel = null; filters = {};
  }

  function isEditable(entry, col) {
    if (forcedReadOnly || viewOnly) return false;
    if (typeof options.isEditable === 'function') return !!options.isEditable(entry.row, col);
    return !entry.row.locked && !col.locked;
  }

  function viewOf(entry, col) {
    const value = entry.values[col.key] == null ? '' : String(entry.values[col.key]);
    let out = { text: value };
    if (typeof options.cellView === 'function') {
      const r = options.cellView(entry.row, col, value);
      if (typeof r === 'string') out = { text: r };
      else if (r && typeof r === 'object') out = Object.assign({ text: value }, r, { text: r.text == null ? value : String(r.text) });
    }
    return out;
  }

  function recount() {
    const n = pending.size;
    countEl.textContent = n === 0 ? 'No unsaved changes' : (n === 1 ? '1 unsaved change' : n + ' unsaved changes');
    undoBtn.disabled = undoStack.length === 0;
    discardBtn.disabled = n === 0;
    if (n !== lastCount) { lastCount = n; if (typeof options.onChange === 'function') options.onChange(n); }
  }

  function setPending(entry, col) {
    const orig = entry.orig[col.key] == null ? '' : entry.orig[col.key];
    const cur = entry.values[col.key] == null ? '' : entry.values[col.key];
    const key = k(entry.row.id, col.key);
    if (orig === cur) pending.delete(key);
    else pending.set(key, { rowId: entry.row.id, colKey: col.key, oldValue: orig, value: cur });
  }

  // Validate (and normalise) a candidate value; does not write anything.
  function check(entry, col, raw, source) {
    let v = String(raw == null ? '' : raw);
    if (col.type === 'amount') {
      if (v.charAt(v.length - 1) === '.') v = v.slice(0, -1);   // "50." typed or pasted: the point is dropped, not an error
      const p = parseAmountText(v);
      if (!p.ok) return { ok: false, reason: 'invalid', message: p.error };
      v = p.value;
    } else if (col.type === 'phone') {
      const p = checkPhone(v);   // blank clears the number; otherwise 9-15 digits, stored compact
      if (!p.ok) return { ok: false, reason: 'invalid', message: p.error };
      v = p.value;
    }
    const old = entry.values[col.key] == null ? '' : String(entry.values[col.key]);
    if (v === old) return { ok: true, changed: false };
    if (typeof options.onEdit === 'function') {
      const r = options.onEdit({ rowId: entry.row.id, colKey: col.key, value: v, oldValue: old, source });
      if (r === false || (r && r.ok === false)) return { ok: false, reason: 'rejected', message: (r && r.error) || 'Change not allowed' };
    }
    return { ok: true, changed: true, value: v, old };
  }

  function commitChange(entry, col, value) {
    entry.values[col.key] = value;
    setPending(entry, col);
  }

  // ---- header ----
  function buildHead() {
    thead.replaceChildren();
    const hr = doc.createElement('tr');
    columns.forEach((col, c) => {
      const th = doc.createElement('th'); th.scope = 'col';
      if (col.width) th.style.minWidth = col.width + 'px';
      const b = doc.createElement('button'); b.type = 'button'; b.className = 'bnsg-sort';
      const lab = doc.createElement('span'); lab.textContent = col.label == null ? col.key : col.label;
      const arrow = doc.createElement('span'); arrow.className = 'bnsg-arrow'; arrow.setAttribute('aria-hidden', 'true');
      b.append(lab, arrow);
      b.addEventListener('click', () => {
        if (sort.key !== col.key) sort = { key: col.key, dir: 1 };
        else sort = sort.dir === 1 ? { key: col.key, dir: -1 } : { key: null, dir: 0 };
        renderBody(); paintSortHeaders();
      });
      th.appendChild(b);
      th.dataset.key = col.key;
      if (col.help) th.appendChild(helpMark(col.help));
      hr.appendChild(th);
    });
    if (hasRowTotals) {
      const th = doc.createElement('th'); th.scope = 'col';
      th.appendChild(doc.createTextNode(options.totalColumnLabel || 'Total'));
      if (options.totalColumnHelp) th.appendChild(helpMark(options.totalColumnHelp));
      hr.appendChild(th);
    }
    thead.appendChild(hr);

    const fr = doc.createElement('tr'); fr.className = 'bnsg-filters';
    columns.forEach((col) => {
      const th = doc.createElement('th');
      let ctl;
      if (col.type === 'status') {
        ctl = doc.createElement('select');
        const all = doc.createElement('option'); all.value = ''; all.textContent = 'All';
        ctl.appendChild(all);
        const seen = new Set();
        entries.forEach((e) => { const t = viewOf(e, col).text; if (t !== '' && !seen.has(t)) seen.add(t); });
        Array.from(seen).sort().forEach((t) => { const o = doc.createElement('option'); o.value = t; o.textContent = t; ctl.appendChild(o); });
        ctl.addEventListener('change', () => { filters[col.key] = ctl.value; renderBody(); });
      } else {
        ctl = doc.createElement('input'); ctl.type = 'search'; ctl.placeholder = 'Filter';
        ctl.addEventListener('input', () => { filters[col.key] = ctl.value; renderBody(); });
      }
      ctl.className = 'bnsg-filter';
      ctl.setAttribute('aria-label', 'Filter ' + (col.label == null ? col.key : col.label));
      th.appendChild(ctl); fr.appendChild(th);
    });
    if (hasRowTotals) fr.appendChild(doc.createElement('th'));
    thead.appendChild(fr);
    paintSortHeaders();
  }

  function helpMark(text) {
    const h = doc.createElement('span'); h.className = 'bnsg-help'; h.textContent = '?';
    h.tabIndex = 0; h.setAttribute('role', 'button'); h.title = text; h.setAttribute('aria-label', text);
    const show = () => say(text, false);
    h.addEventListener('click', show);
    h.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); show(); } });
    return h;
  }

  function paintSortHeaders() {
    const ths = thead.firstChild ? thead.firstChild.children : [];
    for (let i = 0; i < nCols && i < ths.length; i++) {
      const col = columns[i];
      const on = sort.key === col.key && sort.dir !== 0;
      ths[i].setAttribute('aria-sort', on ? (sort.dir === 1 ? 'ascending' : 'descending') : 'none');
      const ar = ths[i].querySelector('.bnsg-arrow');
      if (ar) ar.textContent = on ? (sort.dir === 1 ? '▲' : '▼') : '';
    }
  }

  // ---- body ----
  function computeView() {
    let list = entries.filter((e) => columns.every((col) => {
      const f = filters[col.key];
      if (!f) return true;
      const t = viewOf(e, col).text;
      return col.type === 'status' ? t === f : t.toLowerCase().includes(f.toLowerCase());
    }));
    if (sort.key && sort.dir !== 0) {
      const col = columns.find((x) => x.key === sort.key);
      const dir = sort.dir;
      list = list.map((e, i) => ({ e, i })).sort((a, b) => {
        const ta = viewOf(a.e, col).text; const tb = viewOf(b.e, col).text;
        const r = col.type === 'amount' ? compareAmountStrings(ta, tb) : ta.localeCompare(tb, undefined, { numeric: true, sensitivity: 'base' });
        return r !== 0 ? r * dir : a.i - b.i;
      }).map((x) => x.e);
    }
    return list;
  }

  function renderBody(focusSel) {
    const hadFocus = focusSel || root.contains(doc.activeElement) && doc.activeElement.classList.contains('bnsg-cell');
    editing = null;
    view = computeView();
    tdGrid = [];
    tbody.replaceChildren();
    if (view.length === 0) {
      const tr = doc.createElement('tr'); const td = doc.createElement('td');
      td.colSpan = nCols + (hasRowTotals ? 1 : 0); td.className = 'bnsg-empty';
      td.textContent = entries.length === 0 ? 'No rows to show.' : 'No rows match the filters.';
      tr.appendChild(td); tbody.appendChild(tr);
    }
    if (!sel || view.indexOf(sel.entry) < 0) sel = view.length ? { entry: view[0], c: 0 } : null;
    view.forEach((entry, r) => {
      const tr = doc.createElement('tr');
      const tds = [];
      columns.forEach((col, c) => {
        const td = doc.createElement('td');
        td.dataset.r = String(r); td.dataset.c = String(c);
        td.setAttribute('role', 'gridcell');
        paintCell(td, entry, col, c);
        tds.push(td); tr.appendChild(td);
      });
      if (hasRowTotals) {
        const td = doc.createElement('td'); td.className = 'bnsg-total';
        td.textContent = entry.row.total == null ? '' : String(entry.row.total);
        tr.appendChild(td);
      }
      tdGrid.push(tds); tbody.appendChild(tr);
    });
    renderFoot();
    markSelection(hadFocus);
    recount();
  }

  function paintCell(td, entry, col, c) {
    const v = viewOf(entry, col);
    const cls = ['bnsg-cell'];
    if (col.type === 'amount') cls.push('bnsg-amount');
    if (!viewOnly && !forcedReadOnly && !isEditable(entry, col)) cls.push('bnsg-locked');
    if (pending.has(k(entry.row.id, col.key))) cls.push('bnsg-changed');
    if (v.className) cls.push(String(v.className));
    td.className = cls.join(' ');
    td.tabIndex = -1;
    // A plain committed amount ("50000.00") is shown with commas; status words from cellView are left as they are.
    td.textContent = col.type === 'amount' && /^\d+(\.\d+)?$/.test(v.text) ? formatAmountText(v.text) : v.text;
    if (v.title) td.title = v.title; else td.removeAttribute('title');
  }

  function renderFoot() {
    tfoot.replaceChildren();
    if (!totals) return;
    const tr = doc.createElement('tr');
    columns.forEach((col, c) => {
      const td = doc.createElement('td');
      if (c === 0) td.textContent = totals.label || 'Total';
      else {
        td.textContent = totals.values && totals.values[col.key] != null ? String(totals.values[col.key]) : '';
        if (col.type === 'amount') td.className = 'bnsg-amount';
      }
      tr.appendChild(td);
    });
    if (hasRowTotals) {
      const td = doc.createElement('td'); td.className = 'bnsg-amount';
      td.textContent = totals.grand != null ? String(totals.grand) : '';
      tr.appendChild(td);
    }
    tfoot.appendChild(tr);
  }

  function selPos() {
    if (!sel) return null;
    const r = view.indexOf(sel.entry);
    return r < 0 ? null : { r, c: sel.c };
  }

  function markSelection(focus) {
    tdGrid.forEach((row) => row.forEach((td) => { td.tabIndex = -1; td.classList.remove('bnsg-sel'); td.removeAttribute('aria-selected'); }));
    const p = selPos();
    if (!p) return;
    const td = tdGrid[p.r][p.c];
    td.tabIndex = 0; td.classList.add('bnsg-sel'); td.setAttribute('aria-selected', 'true');
    if (focus) td.focus();
  }

  function moveTo(r, c, focus) {
    if (!view.length) return;
    r = Math.max(0, Math.min(view.length - 1, r));
    c = Math.max(0, Math.min(nCols - 1, c));
    sel = { entry: view[r], c };
    markSelection(focus !== false);
  }

  // ---- editing ----
  function startEdit(initial) {
    const p = selPos();
    if (!p || editing) return false;
    const entry = view[p.r]; const col = columns[p.c];
    if (!isEditable(entry, col)) {
      say(viewOnly ? 'View only is on. Turn it off to edit.' : 'This cell is locked.', false);
      return false;
    }
    const td = tdGrid[p.r][p.c];
    const input = doc.createElement('input'); input.type = 'text'; input.className = 'bnsg-editor';
    input.setAttribute('aria-label', 'Edit ' + (col.label == null ? col.key : col.label));
    input.value = initial != null ? initial : (entry.values[col.key] == null ? '' : String(entry.values[col.key]));
    if (col.type === 'amount') attachAmountInput(input);   // commas as you type; added before the grid's own blur handler
    if (col.type === 'phone') input.inputMode = 'tel';     // phone keypad on mobiles
    td.replaceChildren(input);
    editing = { entry, c: p.c, td, input };
    input.addEventListener('keydown', (e) => {
      e.stopPropagation();
      if (e.key === 'Enter') { e.preventDefault(); finishEdit(true, e.shiftKey ? -1 : 1, 0); }
      else if (e.key === 'Tab') { e.preventDefault(); finishEdit(true, 0, e.shiftKey ? -1 : 1); }
      else if (e.key === 'Escape') { e.preventDefault(); finishEdit(false, 0, 0); }
    });
    input.addEventListener('input', () => input.removeAttribute('aria-invalid'));
    input.addEventListener('blur', () => { if (editing && editing.input === input) finishEdit(true, 0, 0, true); });
    input.focus();
    if (initial == null) input.select(); else input.setSelectionRange(input.value.length, input.value.length);
    return true;
  }

  function finishEdit(commit, dr, dc, fromBlur) {
    const ed = editing;
    if (!ed) return;
    const col = columns[ed.c];
    const p = selPos();
    if (commit) {
      const res = check(ed.entry, col, ed.input.value, 'edit');
      if (!res.ok) {
        say(res.message, true);
        if (!fromBlur) { ed.input.setAttribute('aria-invalid', 'true'); ed.input.focus(); return; }
        commit = false;            // lost focus with a bad value: drop it, keep the message
      } else if (res.changed) {
        commitChange(ed.entry, col, res.value);
        pushUndo([{ entry: ed.entry, col, prev: res.old, next: res.value }]);
        say('', false);
      } else say('', false);
    } else say('', false);
    editing = null;
    let r = p ? p.r : 0; let c = ed.c;
    if (dc) {
      c += dc;
      if (c >= nCols) { c = 0; r += 1; } else if (c < 0) { c = nCols - 1; r -= 1; }
    }
    if (dr) r += dr;
    r = Math.max(0, Math.min(view.length - 1, r));
    sel = { entry: view[r] || ed.entry, c };
    renderBody(!fromBlur);
  }

  function pushUndo(batch) {
    undoStack.push(batch);
    if (undoStack.length > 200) undoStack.shift();
  }

  function undo() {
    if (editing || viewOnly || !undoStack.length) return false;
    const batch = undoStack.pop();
    batch.forEach((ch) => { ch.entry.values[ch.col.key] = ch.prev; setPending(ch.entry, ch.col); });
    const last = batch[batch.length - 1];
    sel = { entry: last.entry, c: columns.indexOf(last.col) };
    renderBody(true);
    say(batch.length === 1 ? 'Undid 1 change.' : 'Undid ' + batch.length + ' changes.', false);
    return true;
  }

  // ---- discard (U9): drop every unsaved edit, back to the loaded values; nothing is sent ----
  function discard() {
    const n = pending.size;
    if (n === 0 || forcedReadOnly) return false;
    const ask = doc.defaultView && typeof doc.defaultView.confirm === 'function' ? doc.defaultView.confirm : null;
    const question = 'Discard ' + n + ' unsaved ' + (n === 1 ? 'change' : 'changes') + '?';
    if (ask && !ask.call(doc.defaultView, question)) return false;
    entries.forEach((e) => { Object.keys(e.values).forEach((key) => { delete e.values[key]; }); Object.assign(e.values, e.orig); });
    pending.clear(); undoStack = []; editing = null;
    renderBody(false);
    say('Discarded ' + n + (n === 1 ? ' change' : ' changes') + '. The loaded values are back.', false);
    return true;
  }

  // ---- paste ----
  function paste(text) {
    const result = { applied: 0, unchanged: 0, outside: 0, skipped: [] };
    if (forcedReadOnly || viewOnly) {
      result.viewOnly = true;
      say('View only is on. Turn it off to paste.', true);
      if (typeof options.onPaste === 'function') options.onPaste(result);
      return result;
    }
    const grid = parsePastedText(text);
    const p = selPos();
    if (!grid.length || !p) { say('Nothing to paste.', false); return result; }
    const batch = [];
    grid.forEach((cells, i) => {
      cells.forEach((cellText, j) => {
        const r = p.r + i; const c = p.c + j;
        if (r >= view.length || c >= nCols) { result.outside += 1; return; }
        const entry = view[r]; const col = columns[c];
        if (!isEditable(entry, col)) {
          result.skipped.push({ rowId: entry.row.id, colKey: col.key, reason: 'locked', message: 'Locked' });
          return;
        }
        const res = check(entry, col, cellText, 'paste');
        if (!res.ok) { result.skipped.push({ rowId: entry.row.id, colKey: col.key, reason: res.reason, message: res.message }); return; }
        if (!res.changed) { result.unchanged += 1; return; }
        commitChange(entry, col, res.value);
        batch.push({ entry, col, prev: res.old, next: res.value });
        result.applied += 1;
      });
    });
    if (batch.length) pushUndo(batch);
    renderBody(true);
    finishPaste(result);
    return result;
  }

  function finishPaste(result) {
    const parts = ['Pasted ' + result.applied + (result.applied === 1 ? ' cell' : ' cells') + '.'];
    const locked = result.skipped.filter((s) => s.reason === 'locked').length;
    const bad = result.skipped.length - locked;
    if (locked) parts.push(locked + ' locked skipped.');
    if (bad) parts.push(bad + ' not accepted.');
    if (result.outside) parts.push(result.outside + ' outside the grid ignored.');
    if (result.applied || result.skipped.length || result.outside) say(parts.join(' '), result.skipped.length > 0 || result.outside > 0);
    if (typeof options.onPaste === 'function') options.onPaste(result);
  }

  // ---- events ----
  function cellOf(target) {
    const td = target && target.closest ? target.closest('td.bnsg-cell') : null;
    return td && tbody.contains(td) ? td : null;
  }

  function selectTd(td, focus) {
    const r = Number(td.dataset.r); const c = Number(td.dataset.c);
    sel = { entry: view[r], c };
    markSelection(focus);
  }

  const onClick = (e) => {
    const td = cellOf(e.target);
    if (!td || (editing && editing.td === td)) return;
    const already = sel && view[Number(td.dataset.r)] === sel.entry && Number(td.dataset.c) === sel.c;
    selectTd(td, true);
    if (already && !viewOnly) startEdit(null);   // tap/click a selected cell to edit
  };
  const onDblClick = (e) => { const td = cellOf(e.target); if (td && !editing) { selectTd(td, true); startEdit(null); } };

  const onKey = (e) => {
    const td = cellOf(e.target);
    if (!td || editing) return;
    const p = selPos();
    if (!p) return;
    const mod = e.ctrlKey || e.metaKey;
    if (mod && (e.key === 'z' || e.key === 'Z')) { e.preventDefault(); undo(); return; }
    if (mod || e.altKey) return;
    switch (e.key) {
      case 'ArrowUp': e.preventDefault(); moveTo(p.r - 1, p.c); return;
      case 'ArrowDown': e.preventDefault(); moveTo(p.r + 1, p.c); return;
      case 'ArrowLeft': e.preventDefault(); moveTo(p.r, p.c - 1); return;
      case 'ArrowRight': e.preventDefault(); moveTo(p.r, p.c + 1); return;
      case 'Tab': {
        const back = e.shiftKey;
        let r = p.r; let c = p.c + (back ? -1 : 1);
        if (c >= nCols) { c = 0; r += 1; } else if (c < 0) { c = nCols - 1; r -= 1; }
        if (r < 0 || r >= view.length) return;     // leave the grid
        e.preventDefault(); moveTo(r, c); return;
      }
      case 'Enter':
        e.preventDefault();
        if (!startEdit(null)) moveTo(p.r + (e.shiftKey ? -1 : 1), p.c);
        return;
      case 'F2': e.preventDefault(); startEdit(null); return;
      case 'Escape': say('', false); return;
      default:
        if (e.key.length === 1) { e.preventDefault(); startEdit(e.key); }
    }
  };

  const onPaste = (e) => {
    if (editing || !cellOf(e.target)) return;
    const cd = e.clipboardData || (doc.defaultView && doc.defaultView.clipboardData);
    if (!cd) return;
    e.preventDefault();
    paste(cd.getData('text'));
  };

  root.addEventListener('click', onClick);
  root.addEventListener('dblclick', onDblClick);
  root.addEventListener('keydown', onKey);
  root.addEventListener('paste', onPaste);
  undoBtn.addEventListener('click', () => { undo(); const p = selPos(); if (p && tdGrid[p.r]) tdGrid[p.r][p.c].focus(); });
  discardBtn.addEventListener('click', discard);
  if (toggleBox) toggleBox.addEventListener('change', () => api.setViewOnly(toggleBox.checked));

  // ---- public API ----
  const api = {
    getChanges() { return Array.from(pending.values()).map((x) => Object.assign({}, x)); },
    clearChanges() {
      entries.forEach((e) => { e.orig = Object.assign({}, e.values); });
      pending.clear(); undoStack = [];
      renderBody(false);
    },
    setRows(rows) { loadRows(rows); buildHead(); renderBody(false); },
    setTotals(t) { totals = t || null; renderFoot(); },
    setViewOnly(on) {
      viewOnly = forcedReadOnly ? true : !!on;
      if (toggleBox) toggleBox.checked = viewOnly;
      say(viewOnly ? '' : 'Editing is on. Changes stay highlighted until saved.', false);
      renderBody(false);
    },
    isViewOnly() { return viewOnly; },
    undo,
    discard,
    paste,
    destroy() {
      root.removeEventListener('click', onClick);
      root.removeEventListener('dblclick', onDblClick);
      root.removeEventListener('keydown', onKey);
      root.removeEventListener('paste', onPaste);
      container.replaceChildren();
    },
  };

  viewOnly = true;
  loadRows(options.rows);
  buildHead();
  renderBody(false);
  return api;
}
