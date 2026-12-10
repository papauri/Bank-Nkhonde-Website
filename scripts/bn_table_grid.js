/**
 * bn_table_grid.js: spreadsheet-style view for an existing list <table> (owner FEATURE 2026-12-07,
 * .claude/TABLE_VIEW_PLAN.md). READ-ONLY and in place: it never rebuilds a row or a cell, so the page's own
 * buttons (Approve, Pay, Detail ...) and row click handlers keep working. It never reads or writes a money value
 * except the text already on screen; sorting by the number parsed from that text is display order only.
 *
 *   enhanceTable(table, opts) -> { refresh(), destroy() }   (one instance per table; a second call returns it)
 *     opts.label     accessible name of the table box (default: the table's id or "Table")
 *     opts.key       storage key suffix for the saved view/page size (default: table id, tbody id or "table")
 *     opts.pager     false = the page paginates by itself, so the grid only sorts/filters the rows it is given
 *                    (approve_registrations, platform_groups). Default true: 10 / 25 / 50 / All, 10 to start.
 *     opts.pageSize  starting page size (default 10; a size the user picked is saved and wins)
 *     opts.actionsMenu  "all": a row with 2 or more buttons keeps none in the row, all go into the "More" menu (default: the first stays)
 *     opts.defaultSort  { label: "Date", dir: -1 }: the column (by its heading text) the table starts sorted on, once,
 *                    when it has rows (history tables: newest first). The user's own clicks win afterwards.
 *   revealRow(tr)    makes sure a row is on the shown page (clears filters if they hide it); for deep links.
 *
 * Wide screens only (min-width 769px, the card CSS breakpoint). Below it nothing is added and the page's own card
 * layout stays. "Table view | Cards view" (only on .table-responsive tables) is remembered per page in localStorage.
 *
 * Sort: click a head = ascending, again = descending, third = page order. Numbers sort as numbers (the number
 * read from the shown text), dates as dates and times (a cell's data-sort "YYYY-MM-DDTHH:MM:SS" wins over its text),
 * text natural and case-insensitive, blanks last. Tables that mix data rows with detail rows (a colspan row right under
 * its parent) sort by the parent row: each detail row stays directly under its parent; totals rows (data-bntg-skip)
 * stay last. Such tables are sorted only (no filter boxes, no paging).
 *
 * Resize: drag the right edge of a heading; double-click the edge = fit to content. Widths are saved per table in
 * localStorage (bntg:w:<page>:<key>). The edge is a mouse/touch handle only: keyboard use is unchanged. Filter row (td cells, never th: column_help.js walks `thead th`):
 * a select for columns with few values, a box otherwise; numbers also take >, <, >=, <=. Select: click a cell, drag,
 * Shift+click or Shift+arrows; Ctrl/Cmd+C copies tab-separated text; "Copy table" copies every filtered row.
 *
 * Rows the page makes clickable (tr.is-clickable, e.g. open the loan): a plain click only selects the cell, a
 * double-click opens the row (the page's own handler, called through tr.click()); buttons and links act at once.
 *
 * Expand (toolbar): the toolbar, table box and pager are MOVED (same nodes, so every handler and the selection
 * survive) into a fixed full-screen layer; Esc or "Close" moves them back to the same place, restores the scroll
 * position and the page's scroll lock, and returns focus to the Expand button. No Fullscreen API needed.
 *
 * Row buttons: a cell that holds buttons gets .bntg-acts; with more than 2 of them the first stays in the row and the
 * rest move (same button nodes, so their listeners and the page's delegated handlers keep working) into a small
 * "More" menu inside the same cell. Cards view / narrow screens put them back in their original order.
 * Column sizes (STORY_PLAN S2): every column of a data row is marked from what it holds: bntg-fit (numbers, dates, row
 * buttons: one line, as wide as the content and no wider), bntg-num (a column of plain amounts: also right-aligned,
 * heading too) or bntg-text (words: may wrap, up to a readable width). The browser lays the columns out from their
 * content (table-layout auto); a width the user dragged still wins. Expand removes the readable-width cap, so nothing
 * is cut. A text cell that is still cut gets its full text as its title on hover; a figure that has a breakdown slip
 * (data-breakdown) never gets a second tooltip.
 *
 * Rows with a colspan cell (empty / "select a group" / detail rows) are structural: a colspan row that follows a data
 * row travels with it when the body is sorted; one before the first data row stays at the top.
 * Text reaches the page only through textContent. No API calls.
 */

const WIDE = "(min-width: 769px)";
const SIZES = [10, 25, 50, "all"];
const instances = new WeakMap();
const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: "base" });
const MONTHS = ["jan", "feb", "mar", "apr", "may", "jun", "jul", "aug", "sep", "oct", "nov", "dec"];
let uid = 0;
const MIN_W = 48, MAX_W = 1200; // saved / dragged column width limits, px
const clampW = (w) => Math.min(MAX_W, Math.max(MIN_W, Math.round(w)));

/* ---------- text helpers (pure) ---------- */

const SKIP_TAGS = new Set(["BUTTON", "SELECT", "INPUT", "TEXTAREA", "SVG", "SCRIPT", "STYLE"]);
const BLOCK_TAGS = new Set(["DIV", "P", "BR", "LI", "TR"]);

/** Shown text of a cell without its buttons, inputs and "?" helpers. */
function cellText(node) {
  let out = "";
  const walk = (n) => {
    for (const c of n.childNodes) {
      if (c.nodeType === 3) out += c.nodeValue;
      else if (c.nodeType === 1) {
        if (SKIP_TAGS.has(c.tagName.toUpperCase()) || c.classList.contains("bn-info-toggle") || c.hidden) continue;
        if (BLOCK_TAGS.has(c.tagName)) out += " ";
        walk(c);
        if (BLOCK_TAGS.has(c.tagName)) out += " ";
      }
    }
  };
  walk(node);
  return out.replace(/[\s  ]+/g, " ").trim();
}

const BLANK_RE = /^(?:|-|–|—|n\/a|none)$/i;
const isBlank = (t) => BLANK_RE.test(t);
// A shown amount at the start of the text: "MWK 1,234.00", "(500)", "12%", "MWK 1,000 of MWK 5,000 · 5 Dec 2026".
const NUM_RE = /^(\(?[-+]?\s*(?:MWK|MK|\$)?\s*[-+]?\d[\d,]*(?:\.\d+)?\)?\s*(?:%|MWK|MK)?)(?=$|\s+(?:of|\/|·|—|-|\()(?:\s|$))/i;

function parseNumber(t) {
  const m = NUM_RE.exec(t);
  if (!m) return NaN;
  const s = m[1];
  const neg = /^\(.*\)$/.test(s.trim()) || /(^|\s|\()-/.test(s);
  const n = Number(s.replace(/[^0-9.]/g, ""));
  return Number.isFinite(n) ? (neg ? -n : n) : NaN;
}

// 12/7/2026 is 12 July in a day-first locale and 7 December in a month-first one: the column decides (a part
// above 12 gives it away), otherwise the browser's own order.
const LOCALE_DMY = (() => {
  try {
    const p = new Intl.DateTimeFormat(undefined).formatToParts(new Date(2001, 10, 25));
    return p.findIndex((x) => x.type === "day") < p.findIndex((x) => x.type === "month");
  } catch (_) { return true; }
})();
const SLASH_DATE = /^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})/;

// "8 Dec 2026, 10:15" / "2026-12-08 10:15:30" / "8/12/2026 3:05 pm": the time that follows the date, in milliseconds.
const TIME_AFTER = /^[\sT,]*(\d{1,2}):(\d{2})(?::(\d{2}))?\s*(am|pm)?/i;
function timeMs(rest) {
  const m = TIME_AFTER.exec(rest || "");
  if (!m) return 0;
  let h = +m[1];
  if (m[4]) { h %= 12; if (m[4].toLowerCase() === "pm") h += 12; }
  return ((h * 60 + +m[2]) * 60 + +(m[3] || 0)) * 1000;
}

function parseDate(t, dmy = LOCALE_DMY) {
  let m = /^(\d{4})-(\d{2})-(\d{2})/.exec(t);
  if (m) return Date.UTC(+m[1], +m[2] - 1, +m[3]) + timeMs(t.slice(m[0].length));
  m = SLASH_DATE.exec(t);
  if (m) return (dmy ? Date.UTC(+m[3], +m[2] - 1, +m[1]) : Date.UTC(+m[3], +m[1] - 1, +m[2])) + timeMs(t.slice(m[0].length));
  m = /^(?:(\d{1,2})(?:st|nd|rd|th)?\s+)?([A-Za-z]{3,9})\.?,?\s+(?:(\d{1,2})(?:st|nd|rd|th)?,?\s+)?(\d{4})/.exec(t);
  if (m) {
    const mi = MONTHS.indexOf(m[2].slice(0, 3).toLowerCase());
    if (mi >= 0) return Date.UTC(+m[4], mi, +(m[1] || m[3] || 1)) + timeMs(t.slice(m[0].length));
  }
  return NaN;
}

// data-sort written by ui.js isoSortKey: "YYYY-MM-DDTHH:MM:SS" (or a bare date). NaN when it is not one.
function isoToMs(v) {
  const m = /^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2}))?)?$/.exec(String(v).trim());
  return m ? Date.UTC(+m[1], +m[2] - 1, +m[3], +(m[4] || 0), +(m[5] || 0), +(m[6] || 0)) : NaN;
}

// A column of plain amounts / counts / percentages: "MWK 1,234.00", "(500)", "12%", "3".
const PLAIN_NUM_RE = /^\(?[-+]?\s*(?:MWK|MK|\$)?\s*[-+]?\d[\d,]*(?:\.\d+)?\)?\s*(?:%|MWK|MK)?$/i;
const COL_CLASSES = ["bntg-fit", "bntg-num", "bntg-text", "bntg-prog", "bntg-long", "bntg-hwrap"];

/** Mark a column's heading and cells by what it holds (see the header comment). Pure DOM class work, no text read or written. */
function markColumn(col, c, rows) {
  const filled = rows.map((r) => r.texts[c]).filter((v) => !isBlank(v));
  const num = col.kind === "number" && filled.length > 0 && filled.every((v) => PLAIN_NUM_RE.test(v));
  const fit = col.kind === "number" || col.kind === "date" || col.kind === "none";
  // A repayment progress bar: a small fixed column (the bar and its percentage), whatever the heading says.
  const prog = rows.some((r) => r.tr.cells[c] && r.tr.cells[c].querySelector(".loan-progress"));
  // A column of sentences: never squeezed to its longest word when the table is short of room (it scrolls instead).
  const long = !fit && filled.some((v) => v.length > 24);
  const set = (n) => {
    if (!n) return;
    n.classList.remove(...COL_CLASSES);
    n.classList.add(fit ? "bntg-fit" : "bntg-text");
    if (num) n.classList.add("bntg-num");
    if (prog) n.classList.add("bntg-prog");
    if (long) n.classList.add("bntg-long");
    if (n === col.th && cellText(n).length > 14) n.classList.add("bntg-hwrap");
  };
  set(col.th);
  for (const r of rows) set(r.tr.cells[c]);
}

/** Sort rows by { col, dir }: numbers by value, text natural, blanks last, ties keep page order (idx). Pure. */
function sortRows(rows, sort) {
  const { col, dir } = sort;
  return rows.slice().sort((a, b) => {
    const x = a.sorts[col], y = b.sorts[col];
    if (x == null && y == null) return a.idx - b.idx;
    if (x == null) return 1; // blanks last, whichever way it sorts
    if (y == null) return -1;
    const d = typeof x === "number" && typeof y === "number" ? x - y : collator.compare(String(x), String(y));
    return d !== 0 ? d * dir : a.idx - b.idx;
  });
}

/** Body order for a list of rows: leading structural rows, then each row followed by its detail rows, then totals. Pure. */
function layoutOrder(lead, rows, foot) {
  const out = lead.slice();
  for (const r of rows) { out.push(r.tr); for (const t of r.tail) out.push(t); }
  return out.concat(foot);
}

// Pure helpers, exported for tests/browser/grid_unit.mjs.
export const __test = { parseNumber, parseDate, isoToMs, sortRows, layoutOrder, isBlank };

const tsv = (s) => (/["\t\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s);

/* ---------- public API ---------- */

export function enhanceTable(table, opts = {}) {
  if (!table || table.tagName !== "TABLE") return null;
  const had = instances.get(table);
  if (had) return had.api;
  const inst = createInstance(table, opts);
  instances.set(table, inst);
  return inst.api;
}

/** Put a row on the shown page (clearing filters that hide it). Safe on any row; does nothing when not enhanced. */
export function revealRow(tr) {
  const table = tr && tr.closest && tr.closest("table");
  const inst = table && instances.get(table);
  if (inst) inst.reveal(tr);
}

/* ---------- instance ---------- */

function createInstance(table, opts) {
  const mq = window.matchMedia(WIDE);
  const key = String(opts.key || table.id || (table.tBodies[0] && table.tBodies[0].id) || "table");
  const store = (k) => `bntg:${k}:${location.pathname.split("/").pop()}:${key}`;
  const label = opts.label || table.id || "Table";
  const usePager = opts.pager !== false;
  const responsive = table.classList.contains("table-responsive");

  const st = {
    mode: "off", // off | grid | cards
    view: readStore(store("view")) === "cards" && responsive ? "cards" : "table",
    size: normSize(readStore(store("size"))) ?? normSize(opts.pageSize) ?? 10,
    page: 0,
    sort: null, // { col, dir }
    filters: new Map(), // col -> text
    sig: "", // header signature: filters/sort reset when the columns change
    fsig: "", // filter-box signature
    cols: [], // [{ th, label, kind, sortable, filterable, options }]
    rows: [], // [{ tr, idx, texts[], sorts[] }]
    mixed: false,
    lead: [], // structural rows above the first data row (stay at the top)
    foot: [], // totals rows (data-bntg-skip) and what follows them (stay last)
    defaulted: false, // opts.defaultSort already applied
    defaultCol: -1, // the column opts.defaultSort sorted, until the user first clicks a head (that click goes to ascending)
    widths: loadWidths(), // column key -> saved px
    drag: null, // { c, startX, startW, w, moved } while a heading edge is dragged
    swallowHead: false,
    shown: [], // rows on the current page, in display order
    filtered: 0,
    sel: null, // { a:{r,c}, f:{r,c} }
    selCells: [],
    dragging: false,
    swallow: false,
    passClick: false,
    nextIdx: 0,
  };
  const rowIdx = new WeakMap();
  const addedLabels = [];
  const autoTitled = new WeakSet(); // cells whose title we set because their text was cut

  let box = null, bar = null, pager = null, emptyMsg = null, filterRow = null, ro = null;
  let hintEl, expandBtn, layer = null, home = null, prevScroll = null;
  let filterBtn, filtersOpen = false; // the filter boxes stay hidden (and take no header room) until "Filter" is pressed
  let countEl, clearBtn, copyBtn, noteEl, switchEl, sizeSel, pageInfo, prevBtn, nextBtn;
  let wrapped = null; // our wrapper div, when the table had no .table-container
  let obs = null, timer = null, noteTimer = null;
  let openMenu = null; // { wrap, toggle, menu, td } while a "More" menu is open

  const q = (sel, root = table) => root.querySelector(sel);
  const tbody = () => table.tBodies[0] || null;

  /* ----- storage ----- */
  function readStore(k) { try { return localStorage.getItem(k); } catch (_) { return null; } }
  function writeStore(k, v) { try { localStorage.setItem(k, String(v)); } catch (_) { /* private mode */ } }
  function normSize(v) {
    if (v === "all" || v === 0 || v === "0") return "all";
    const n = Number(v);
    return SIZES.includes(n) ? n : null;
  }

  /* ----- DOM writes that must not re-trigger our own observer ----- */
  function quiet(fn) {
    if (obs) obs.disconnect();
    try { fn(); } finally { watch(); }
  }
  function watch() {
    if (!obs || st.mode === "off") return;
    const tb = tbody();
    if (tb) obs.observe(tb, { childList: true });
    if (table.tHead) obs.observe(table.tHead, { childList: true, subtree: true, characterData: true });
  }
  function schedule() {
    clearTimeout(timer);
    timer = setTimeout(() => { if (st.mode !== "off") { rebuild(); } }, 60);
  }

  /* ----- build the shell (toolbar, pager, filter row) once ----- */
  function el(tag, cls, text) {
    const e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text != null) e.textContent = text;
    return e;
  }
  function button(text, cls, onClick) {
    const b = el("button", cls, text);
    b.type = "button";
    b.addEventListener("click", onClick);
    return b;
  }

  function ensureShell() {
    if (box) return;
    box = table.closest(".table-container");
    if (!box) {
      wrapped = el("div", "table-container");
      table.parentNode.insertBefore(wrapped, table);
      wrapped.appendChild(table);
      box = wrapped;
    }
    box.setAttribute("tabindex", "0");
    box.setAttribute("role", "region");
    box.setAttribute("aria-label", `${label} (sortable, filterable table)`);

    bar = el("div", "bntg-bar");
    countEl = el("span", "bntg-count");
    countEl.setAttribute("role", "status");
    filterBtn = button("Filter", "btn btn-ghost btn-sm", () => { filtersOpen = !filtersOpen; apply(); });
    filterBtn.title = "Show or hide the filter boxes above each column";
    filterBtn.setAttribute("aria-expanded", "false");
    filterBtn.hidden = true;
    clearBtn = button("Clear filters", "btn btn-ghost btn-sm", clearFilters);
    copyBtn = button("Copy table", "btn btn-secondary btn-sm", copyAll);
    copyBtn.title = "Copies every row that passes the filters, with the headings, ready to paste into Excel";
    hintEl = el("span", "bntg-hint", "Double-click a row to open it");
    hintEl.hidden = true;
    noteEl = el("span", "bntg-note");
    noteEl.setAttribute("aria-live", "polite");
    const spacer = el("span", "bntg-spacer");
    expandBtn = button("Expand", "btn btn-secondary btn-sm", () => (layer ? collapse() : expand()));
    expandBtn.title = "Open the table full screen (Esc closes it)";
    expandBtn.setAttribute("aria-haspopup", "dialog");
    bar.append(countEl, hintEl, noteEl, spacer, filterBtn, clearBtn, copyBtn, expandBtn);
    if (responsive) {
      switchEl = el("div", "bntg-switch");
      switchEl.setAttribute("role", "group");
      switchEl.setAttribute("aria-label", "View");
      for (const [v, text] of [["table", "Table view"], ["cards", "Cards view"]]) {
        const b = button(text, "bntg-switch-btn", () => setView(v));
        b.dataset.view = v;
        switchEl.appendChild(b);
      }
      bar.appendChild(switchEl);
    }
    box.parentNode.insertBefore(bar, box);

    emptyMsg = el("div", "bntg-empty", "No rows match the filters.");
    emptyMsg.hidden = true;
    box.parentNode.insertBefore(emptyMsg, box.nextSibling);

    if (usePager) {
      pager = el("div", "bntg-pager");
      const lab = el("label", "bntg-pager-label", "Rows per page");
      sizeSel = el("select", "bntg-size");
      sizeSel.id = `bntg-size-${++uid}`;
      lab.htmlFor = sizeSel.id;
      for (const s of SIZES) {
        const o = el("option", null, s === "all" ? "All" : String(s));
        o.value = String(s);
        sizeSel.appendChild(o);
      }
      sizeSel.value = String(st.size);
      sizeSel.addEventListener("change", () => {
        st.size = normSize(sizeSel.value) ?? 10;
        writeStore(store("size"), st.size);
        st.page = 0;
        apply();
      });
      pageInfo = el("span", "bntg-pager-info");
      pageInfo.setAttribute("aria-live", "polite");
      prevBtn = button("Previous", "btn btn-secondary btn-sm", () => { st.page = Math.max(0, st.page - 1); apply(); });
      nextBtn = button("Next", "btn btn-secondary btn-sm", () => { st.page += 1; apply(); });
      pager.append(lab, sizeSel, pageInfo, el("span", "bntg-spacer"), prevBtn, nextBtn);
      emptyMsg.parentNode.insertBefore(pager, emptyMsg.nextSibling);
    }

    // A table drawn while hidden (a modal) has no measurable header height: lay the sticky rows out again once it shows.
    if (typeof ResizeObserver !== "undefined") {
      ro = new ResizeObserver(() => { if (st.mode === "grid") quiet(layoutSticky); });
      ro.observe(box);
    }

    wireEvents();
  }

  /* ----- expand full screen ----- */
  function expand() {
    if (layer || st.mode !== "grid") return;
    closeInfoOpen();
    closeMenu();
    home = document.createComment("bntg-home");
    bar.parentNode.insertBefore(home, bar);
    prevScroll = { top: box.scrollTop, left: box.scrollLeft, wx: window.scrollX, wy: window.scrollY };
    layer = el("div", "bntg-layer");
    layer.setAttribute("role", "dialog");
    layer.setAttribute("aria-modal", "true");
    layer.setAttribute("aria-label", `${label} (full screen)`);
    layer.append(bar, box, emptyMsg);
    if (pager) layer.appendChild(pager);
    obs && obs.disconnect();
    document.body.appendChild(layer);
    watch();
    document.documentElement.classList.add("bntg-locked"); // page scroll lock (a class: page scripts also write body.style.overflow)
    expandBtn.textContent = "Close";
    expandBtn.title = "Back to the page (Esc)";
    expandBtn.setAttribute("aria-expanded", "true");
    box.scrollTop = prevScroll.top;
    box.scrollLeft = prevScroll.left;
    box.focus({ preventScroll: true });
    quiet(layoutSticky);
  }

  function collapse(refocus = true) {
    if (!layer) return;
    closeMenu();
    const top = box.scrollTop, left = box.scrollLeft;
    obs && obs.disconnect();
    if (home && home.parentNode) {
      const at = home.parentNode;
      at.insertBefore(bar, home);
      at.insertBefore(box, home);
      at.insertBefore(emptyMsg, home);
      if (pager) at.insertBefore(pager, home);
      home.remove();
    }
    layer.remove();
    layer = null;
    home = null;
    document.documentElement.classList.remove("bntg-locked");
    expandBtn.textContent = "Expand";
    expandBtn.title = "Open the table full screen (Esc closes it)";
    expandBtn.removeAttribute("aria-expanded");
    watch();
    box.scrollTop = top;
    box.scrollLeft = left;
    // The page was shorter while the table sat in the layer, so the browser may have clamped its scroll.
    window.scrollTo(prevScroll.wx, prevScroll.wy);
    quiet(layoutSticky);
    if (refocus) expandBtn.focus({ preventScroll: true });
  }

  function closeInfoOpen() {
    const p = document.querySelector(".bn-info-panel");
    if (p && p.parentNode) document.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape" }));
  }

  function onLayerKey(e) {
    if (e.key !== "Escape" || !layer) return;
    if (document.querySelector(".bn-info-panel") || e.target.closest && e.target.closest("select")) return; // those use Esc first
    e.preventDefault();
    collapse();
  }

  /* ----- mode ----- */
  function syncMode() {
    const next = !mq.matches ? "off" : st.view === "cards" ? "cards" : "grid";
    if (next === st.mode) return;
    st.mode = next;
    if (next !== "grid" && layer) collapse(false);
    if (next === "off") return teardown();
    ensureShell();
    quiet(() => {
      bar.hidden = false;
      box.classList.toggle("bntg-scroll", next === "grid");
      box.classList.toggle("bntg-cards", next === "cards");
      table.classList.toggle("bntg", next === "grid");
      if (switchEl) switchEl.querySelectorAll("button").forEach((b) => b.setAttribute("aria-pressed", String(b.dataset.view === (next === "cards" ? "cards" : "table"))));
    });
    if (!obs) obs = new MutationObserver(schedule);
    rebuild();
  }

  function setView(v) {
    st.view = v;
    writeStore(store("view"), v);
    syncMode();
    // syncMode returns early when the mode did not change; same view clicked again is a no-op.
  }

  function teardown() {
    clearTimeout(timer);
    closeMenu();
    if (obs) obs.disconnect();
    clearSelection();
    quiet(() => {
      if (!box) return;
      restoreOrder();
      clearWidths();
      st.rows.forEach((r) => { r.tr.classList.remove("bntg-off"); unfoldActions(r.tr); });
      box.classList.remove("bntg-scroll", "bntg-cards");
      table.classList.remove("bntg");
      bar.hidden = true;
      emptyMsg.hidden = true;
      if (pager) pager.hidden = true;
      if (filterRow) filterRow.hidden = true;
      table.querySelectorAll("thead th").forEach((th) => {
        th.removeAttribute("aria-sort");
        th.removeAttribute("tabindex");
        th.style.top = "";
        th.classList.remove("bntg-sortable");
      });
      while (addedLabels.length) addedLabels.pop().removeAttribute("data-label");
    });
    if (obs) obs.disconnect(); // quiet() re-armed it; mode is off
  }

  /* ----- read the table ----- */
  function headerGrid() {
    const head = table.tHead;
    if (!head) return [];
    const trs = Array.from(head.rows).filter((r) => !r.classList.contains("bntg-filters"));
    const grid = [];
    trs.forEach((tr, ri) => {
      let ci = 0;
      for (const cell of tr.cells) {
        // A head the page has hidden (cycle_shareout's optional columns) has no cell in the body rows either.
        if (cell.hidden || getComputedStyle(cell).display === "none") continue;
        while (grid[ri] && grid[ri][ci]) ci++;
        for (let r = 0; r < (cell.rowSpan || 1); r++) {
          for (let c = 0; c < (cell.colSpan || 1); c++) {
            (grid[ri + r] || (grid[ri + r] = []))[ci + c] = cell;
          }
        }
        ci += cell.colSpan || 1;
      }
    });
    return grid;
  }

  function rebuild() {
    const tb = tbody();
    if (!tb) return;
    const grid = headerGrid();
    const bottom = grid[grid.length - 1] || [];
    const ncols = bottom.length;
    const trs = Array.from(tb.children).filter((n) => n.tagName === "TR");
    // A row marked data-bntg-skip (a totals row) stays where it is, like a colspan row.
    const isData = (tr) => ncols > 0 && tr.cells.length === ncols && !tr.hasAttribute("data-bntg-skip") && !Array.from(tr.cells).some((c) => c.colSpan > 1);
    const data = trs.filter(isData);
    st.mixed = data.length > 0 && data.length !== trs.length;

    // Original (page) order: a row seen for the first time takes the next number in DOM order. A structural row
    // (colspan / totals) after a data row is that row's detail row (tail) and moves with it; a totals row, and what
    // follows it, stays last (foot); structural rows above the first data row stay on top (lead).
    const rows = [], lead = [], foot = [];
    let into = lead;
    for (const tr of trs) {
      if (isData(tr)) {
        let idx = rowIdx.get(tr);
        if (idx == null) { idx = st.nextIdx++; rowIdx.set(tr, idx); }
        const texts = Array.from(tr.cells).map(cellText);
        const row = { tr, idx, texts, sorts: [], tail: [] };
        rows.push(row);
        into = row.tail;
      } else if (tr.hasAttribute("data-bntg-skip")) {
        foot.push(tr);
        into = foot;
      } else into.push(tr);
    }
    st.lead = lead;
    st.foot = foot;
    // Rows that came back from the page already in order but with fresh numbers keep their order via idx.
    rows.sort((a, b) => a.idx - b.idx);

    // Cards view needs a label on every cell; the page's own labels are never replaced.
    if (responsive) {
      quiet(() => {
        for (const tr of data) {
          Array.from(tr.cells).forEach((td, i) => {
            if (!td.hasAttribute("data-label") && bottom[i]) {
              td.setAttribute("data-label", cellText(bottom[i]));
              addedLabels.push(td);
            }
          });
        }
      });
    }

    const cols = [];
    for (let c = 0; c < ncols; c++) {
      const th = bottom[c];
      const values = rows.map((r) => r.texts[c]);
      const filled = values.filter((v) => !isBlank(v));
      let kind = "none";
      if (filled.length) {
        const nums = filled.filter((v) => !Number.isNaN(parseNumber(v))).length;
        const dates = filled.filter((v) => !Number.isNaN(parseDate(v))).length;
        kind = nums / filled.length >= 0.8 ? "number" : dates / filled.length >= 0.8 ? "date" : "text";
        // A cell's own data-sort says what the column is: ISO date-times are dates, plain numbers are numbers.
        const forcedVals = rows.filter((r) => !isBlank(r.texts[c])).map((r) => r.tr.cells[c] && r.tr.cells[c].getAttribute("data-sort")).filter((v) => v);
        if (forcedVals.length / filled.length >= 0.8) {
          if (forcedVals.every((v) => !Number.isNaN(isoToMs(v)))) kind = "date";
          else if (forcedVals.every((v) => v.trim() !== "" && Number.isFinite(Number(v)))) kind = "number";
        }
      }
      let dmy = LOCALE_DMY;
      for (const v of filled) {
        const sm = SLASH_DATE.exec(v);
        if (sm) { if (+sm[1] > 12) { dmy = true; break; } if (+sm[2] > 12) { dmy = false; break; } }
      }
      const distinct = Array.from(new Set(filled));
      const headCell = th && th.parentNode && th.parentNode.parentNode === table.tHead;
      const col = {
        th: headCell ? th : null,
        label: th ? cellText(th) || `Column ${c + 1}` : `Column ${c + 1}`,
        kind,
        dmy,
        sortable: kind !== "none" && !!headCell,
        filterable: kind !== "none" && !st.mixed,
        options: kind === "text" && filled.length >= 3 && distinct.length <= 8 && distinct.length < filled.length
          ? distinct.sort((a, b) => collator.compare(a, b)) : null,
      };
      cols.push(col);
    }
    rows.forEach((r) => {
      r.sorts = cols.map((col, c) => {
        const td = r.tr.cells[c];
        const t = r.texts[c];
        if (isBlank(t) || col.kind === "none") return null;
        const forced = td && td.getAttribute("data-sort");
        if (forced != null && forced !== "") {
          const iso = isoToMs(forced);
          if (!Number.isNaN(iso)) return iso;
          const n = Number(forced);
          return Number.isNaN(n) ? forced.toLowerCase() : n;
        }
        if (col.kind === "number") { const n = parseNumber(t); return Number.isNaN(n) ? null : n; }
        if (col.kind === "date") { const n = parseDate(t, col.dmy); return Number.isNaN(n) ? null : n; }
        return t;
      });
    });

    const sig = cols.map((c) => c.label).join("|");
    if (sig !== st.sig) {
      st.sig = sig;
      st.sort = null;
      st.defaultCol = -1;
      st.defaulted = false;
      st.filters.clear();
    }
    // opts.defaultSort: start on this column once (history tables: newest first). Waits for rows and a sortable head.
    if (!st.defaulted && opts.defaultSort && rows.length) {
      const want = String(opts.defaultSort.label || "").trim().toLowerCase();
      const dc = cols.findIndex((col) => col.sortable && col.label.toLowerCase() === want);
      if (dc >= 0) {
        st.sort = { col: dc, dir: opts.defaultSort.dir === 1 ? 1 : -1 };
        st.defaultCol = dc;
        st.defaulted = true;
      }
    }
    // The filter boxes are rebuilt when a column becomes (or stops being) filterable or changes box type.
    const fsig = cols.map((c) => `${c.label}:${c.filterable ? (c.options ? "s" : "t") : "-"}`).join("|");
    if (fsig !== st.fsig) {
      st.fsig = fsig;
      if (filterRow) { filterRow.remove(); filterRow = null; }
      for (const c of Array.from(st.filters.keys())) if (!cols[c] || !cols[c].filterable) st.filters.delete(c);
    }
    st.cols = cols;
    st.rows = rows;
    quiet(() => cols.forEach((col, c) => markColumn(col, c, rows)));
    // The last column, when it only holds buttons, stays in view at the right edge.
    const last = cols.length - 1;
    const pin = last > 0 && cols[last].kind === "none" && rows.length > 0;
    quiet(() => {
      for (const r of rows) { if (st.mode === "grid") foldActions(r.tr); else unfoldActions(r.tr); }
      if (cols[last] && cols[last].th) cols[last].th.classList.toggle("bntg-pin", pin);
      for (const r of rows) for (let c = 0; c < r.tr.cells.length; c++) r.tr.cells[c].classList.toggle("bntg-pin", pin && c === last);
    });
    quiet(() => {
      buildHead(grid);
      buildFilterRow();
      if (filterRow && filterRow.cells[last]) filterRow.cells[last].classList.toggle("bntg-pin", pin);
      applyWidths();
    });
    clearSelection();
    apply();
  }

  /* ----- row buttons: compact, and a "More" menu when a row has more than 2 ----- */
  const actionNodes = (td) => Array.from(td.querySelectorAll("button, a.btn")).filter((b) => !b.classList.contains("bn-info-toggle") && !b.classList.contains("bntg-more-btn"));

  function foldActions(tr) {
    for (const td of tr.cells) {
      const acts = actionNodes(td);
      if (!acts.length) { td.classList.remove("bntg-acts"); continue; }
      td.classList.add("bntg-acts");
      const host = acts[0].parentElement;
      if (host !== td) host.classList.add("bntg-actbox");
      // opts.actionsMenu "all": every action of a row with 2 or more goes into the "More" menu (the loans table needs the room).
      const inRow = opts.actionsMenu === "all" ? 0 : 1;
      if (acts.length <= (inRow ? 2 : 1) || td.querySelector(".bntg-more") || acts.some((b) => b.parentElement !== host)) continue;
      const wrap = el("span", "bntg-more");
      const toggle = button("More", "btn btn-secondary bntg-more-btn", () => (openMenu && openMenu.toggle === toggle ? closeMenu(true) : showMenu(wrap, toggle, menu, td)));
      toggle.setAttribute("aria-haspopup", "true");
      toggle.setAttribute("aria-expanded", "false");
      toggle.setAttribute("aria-label", "More actions");
      const menu = el("div", "bntg-menu");
      menu.setAttribute("role", "group");
      menu.setAttribute("aria-label", "More actions");
      menu.hidden = true;
      for (const b of acts.slice(inRow)) menu.appendChild(b); // same nodes: listeners stay
      menu.addEventListener("click", (e) => { if (e.target.closest("button, a")) closeMenu(); }); // after the button's own handler
      wrap.addEventListener("keydown", (e) => onMenuKey(e, toggle, menu));
      wrap.append(toggle, menu);
      host.appendChild(wrap);
    }
  }

  function unfoldActions(tr) {
    for (const td of tr.cells) {
      const wrap = td.querySelector(".bntg-more");
      if (wrap) {
        if (openMenu && openMenu.wrap === wrap) openMenu = null;
        const menu = wrap.querySelector(".bntg-menu");
        if (menu) for (const b of Array.from(menu.children)) wrap.parentNode.insertBefore(b, wrap);
        wrap.remove();
      }
      td.classList.remove("bntg-acts", "bntg-menu-open");
      td.querySelectorAll(".bntg-actbox").forEach((n) => n.classList.remove("bntg-actbox"));
    }
  }

  function showMenu(wrap, toggle, menu, td) {
    closeMenu();
    menu.style.visibility = "hidden";
    menu.hidden = false;
    const r = toggle.getBoundingClientRect();
    const w = menu.offsetWidth, h = menu.offsetHeight;
    const left = Math.min(Math.max(8, r.right - w), Math.max(8, window.innerWidth - w - 8));
    let top = r.bottom + 4;
    if (top + h > window.innerHeight - 8 && r.top - h - 4 >= 8) top = r.top - h - 4;
    menu.style.left = `${left}px`;
    menu.style.top = `${top}px`;
    menu.style.visibility = "";
    toggle.setAttribute("aria-expanded", "true");
    td.classList.add("bntg-menu-open");
    openMenu = { wrap, toggle, menu, td };
  }

  function closeMenu(refocus = false) {
    if (!openMenu) return;
    const { toggle, menu, td } = openMenu;
    openMenu = null;
    menu.hidden = true;
    toggle.setAttribute("aria-expanded", "false");
    td.classList.remove("bntg-menu-open");
    if (refocus) toggle.focus({ preventScroll: true });
  }

  function onMenuKey(e, toggle, menu) {
    if (e.key === "Escape" && openMenu && openMenu.menu === menu) {
      e.stopPropagation(); // the full-screen layer also closes on Esc: this one only closes the menu
      closeMenu(true);
      return;
    }
    if (e.key !== "ArrowDown" && e.key !== "ArrowUp") return;
    const items = Array.from(menu.querySelectorAll("button:not(:disabled), a[href]"));
    if (!items.length) return;
    if (!openMenu || openMenu.menu !== menu) {
      if (e.target !== toggle) return;
      e.preventDefault();
      toggle.click();
      (items[0] || toggle).focus();
      return;
    }
    e.preventDefault();
    const i = items.indexOf(document.activeElement);
    const next = e.key === "ArrowDown" ? (i + 1) % items.length : (i <= 0 ? items.length - 1 : i - 1);
    items[next].focus();
  }

  function onMenuOutside(e) {
    if (openMenu && !openMenu.wrap.contains(e.target)) closeMenu();
  }
  function onMenuFocus(e) {
    if (openMenu && !openMenu.wrap.contains(e.target)) closeMenu();
  }
  function onMenuScroll(e) {
    if (openMenu && !(e.target && e.target.nodeType === 1 && openMenu.menu.contains(e.target))) closeMenu();
  }

  /* ----- header (sort) ----- */
  function buildHead() {
    const head = table.tHead;
    if (!head) return;
    st.cols.forEach((col, c) => {
      if (!col.th) return;
      const th = col.th;
      th.classList.toggle("bntg-sortable", col.sortable);
      if (col.sortable) {
        th.setAttribute("tabindex", "0");
        th.setAttribute("aria-sort", st.sort && st.sort.col === c ? (st.sort.dir > 0 ? "ascending" : "descending") : "none");
      } else {
        th.removeAttribute("tabindex");
        th.removeAttribute("aria-sort");
      }
    });
  }

  function colOfTh(th) {
    return st.cols.findIndex((c) => c.th === th);
  }

  function onHeadClick(e) {
    if (e.target.closest("button, a, input, select, textarea, .bntg-rz")) return;
    if (st.swallowHead) { st.swallowHead = false; return; } // the click that ends a column drag is not a sort
    const th = e.target.closest("th");
    if (!th || !table.tHead.contains(th)) return;
    const c = colOfTh(th);
    if (c < 0 || !st.cols[c].sortable) return;
    if (!st.sort || st.sort.col !== c) st.sort = { col: c, dir: 1 };
    else if (st.sort.dir === 1 || st.defaultCol === c) st.sort = { col: c, dir: st.sort.dir === 1 ? -1 : 1 }; // the started-newest-first head goes to ascending next
    else st.sort = null;
    st.defaultCol = -1;
    clearSelection();
    quiet(buildHead);
    apply();
  }

  function onHeadKey(e) {
    if ((e.key === "Enter" || e.key === " ") && e.target.matches && e.target.matches("th.bntg-sortable")) {
      e.preventDefault();
      onHeadClick(e);
    }
  }

  /* ----- column widths: drag a heading's right edge; double-click = fit to content ----- */
  function loadWidths() {
    try {
      const o = JSON.parse(readStore(store("w")) || "{}");
      const out = {};
      if (o && typeof o === "object") for (const [k, v] of Object.entries(o)) if (Number.isFinite(v)) out[k] = clampW(v);
      return out;
    } catch (_) { return {}; }
  }
  function saveWidths() { writeStore(store("w"), JSON.stringify(st.widths)); }

  // Same label twice in one head: the second is "Label#1".
  function colKeys() {
    const seen = new Map();
    return st.cols.map((col) => {
      const n = seen.get(col.label) || 0;
      seen.set(col.label, n + 1);
      return n ? `${col.label}#${n}` : col.label;
    });
  }

  const SIZED_PROPS = ["width", "min-width", "max-width", "box-sizing", "overflow", "text-overflow"];
  function sizeCell(td, w) {
    td.classList.add("bntg-w");
    td.style.boxSizing = "border-box";
    td.style.width = td.style.minWidth = td.style.maxWidth = `${w}px`;
    if (!td.classList.contains("bntg-acts")) { td.style.overflow = "hidden"; td.style.textOverflow = "ellipsis"; }
    if (autoTitled.has(td)) { td.removeAttribute("title"); autoTitled.delete(td); } // re-measured on the next hover
  }
  function setColWidth(c, w) {
    const col = st.cols[c];
    if (!col) return;
    if (col.th) sizeCell(col.th, w);
    if (filterRow && filterRow.cells[c]) sizeCell(filterRow.cells[c], w);
    for (const r of st.rows) if (r.tr.cells[c]) sizeCell(r.tr.cells[c], w);
  }
  function clearWidths() {
    table.querySelectorAll(".bntg-w").forEach((n) => {
      n.classList.remove("bntg-w");
      for (const p of SIZED_PROPS) n.style.removeProperty(p);
    });
    table.querySelectorAll(".bntg-rz").forEach((n) => n.remove());
  }
  /** Handles on every sortable-or-not heading cell (grid mode only) and the saved widths on every cell. */
  function applyWidths() {
    if (st.mode !== "grid") { clearWidths(); return; }
    const keys = colKeys();
    st.cols.forEach((col, c) => {
      if (!col.th) return;
      if (!col.th.querySelector(":scope > .bntg-rz")) {
        const h = el("span", "bntg-rz");
        h.setAttribute("aria-hidden", "true");
        h.title = "Drag to resize. Double-click to fit the text.";
        col.th.appendChild(h);
      }
      const w = st.widths[keys[c]];
      if (w) setColWidth(c, w);
    });
  }

  /** Width that shows every cell of column c in full: the cells are let go for a moment and the table measured at its natural width. */
  function fitWidth(c) {
    const col = st.cols[c];
    if (!col || !col.th) return MIN_W;
    const cells = [col.th];
    for (const r of st.rows) if (r.tr.cells[c]) cells.push(r.tr.cells[c]);
    const saved = cells.map((n) => n.style.cssText);
    const tableWidth = table.style.width;
    table.style.width = "max-content";
    for (const n of cells) { n.style.width = "auto"; n.style.minWidth = "0"; n.style.maxWidth = "none"; n.style.overflow = "visible"; }
    let need = 0;
    for (const n of cells) if (n.getClientRects().length) need = Math.max(need, n.getBoundingClientRect().width);
    cells.forEach((n, i) => { n.style.cssText = saved[i]; });
    table.style.width = tableWidth;
    return clampW(Math.ceil(need) + 2);
  }

  function onRzDown(e) {
    const h = e.target.closest && e.target.closest(".bntg-rz");
    if (!h || e.button > 0 || st.mode !== "grid") return;
    const th = h.parentNode;
    const c = colOfTh(th);
    if (c < 0) return;
    e.preventDefault();
    e.stopPropagation();
    st.drag = { c, startX: e.clientX, startW: th.getBoundingClientRect().width, w: null, moved: false };
    h.classList.add("is-active");
    table.classList.add("bntg-resizing");
    document.addEventListener("pointermove", onRzMove);
    document.addEventListener("pointerup", onRzUp);
    document.addEventListener("pointercancel", onRzUp);
  }
  function onRzMove(e) {
    const d = st.drag;
    if (!d) return;
    const dx = e.clientX - d.startX;
    if (!d.moved && Math.abs(dx) < 3) return;
    d.moved = true;
    d.w = clampW(d.startW + dx);
    setColWidth(d.c, d.w);
  }
  function onRzUp() {
    const d = st.drag;
    st.drag = null;
    document.removeEventListener("pointermove", onRzMove);
    document.removeEventListener("pointerup", onRzUp);
    document.removeEventListener("pointercancel", onRzUp);
    table.classList.remove("bntg-resizing");
    table.querySelectorAll(".bntg-rz.is-active").forEach((n) => n.classList.remove("is-active"));
    if (!d || !d.moved) return;
    st.widths[colKeys()[d.c]] = d.w;
    saveWidths();
    st.swallowHead = true; // the mouse-up lands on the heading and would sort it
    setTimeout(() => { st.swallowHead = false; }, 0);
  }
  function onRzDblClick(e) {
    const h = e.target.closest && e.target.closest(".bntg-rz");
    if (!h || st.mode !== "grid") return;
    const c = colOfTh(h.parentNode);
    if (c < 0) return;
    e.preventDefault();
    const w = fitWidth(c);
    st.widths[colKeys()[c]] = w;
    saveWidths();
    setColWidth(c, w);
  }

  /* ----- filter row ----- */
  function buildFilterRow() {
    const head = table.tHead;
    if (!head) return;
    const wanted = st.cols.some((c) => c.filterable);
    if (!wanted) { if (filterRow) filterRow.hidden = true; return; }
    if (!filterRow) {
      filterRow = el("tr", "bntg-filters");
      st.cols.forEach((col, c) => {
        const td = el("td", "bntg-ftd");
        if (col.filterable) {
          let ctl;
          if (col.options) {
            ctl = el("select", "bntg-f");
            const all = el("option", null, "All");
            all.value = "";
            ctl.appendChild(all);
            for (const o of col.options) {
              const op = el("option", null, o);
              op.value = o;
              ctl.appendChild(op);
            }
            ctl.value = col.options.includes(st.filters.get(c)) ? st.filters.get(c) : "";
            ctl.addEventListener("change", () => setFilter(c, ctl.value));
          } else {
            ctl = el("input", "bntg-f");
            ctl.type = "text";
            ctl.placeholder = col.kind === "number" ? ">1000" : "Filter";
            if (col.kind === "number") ctl.title = "Type text, or a test such as >1000, <=500";
            ctl.autocomplete = "off";
            ctl.value = st.filters.get(c) || "";
            ctl.addEventListener("input", () => setFilter(c, ctl.value));
          }
          ctl.setAttribute("aria-label", `Filter ${col.label}`);
          td.appendChild(ctl);
        }
        filterRow.appendChild(td);
      });
      head.appendChild(filterRow);
    } else {
      // Same columns: keep the boxes (and the user's typing); refresh select options only.
      filterRow.hidden = false;
      st.cols.forEach((col, c) => {
        const ctl = filterRow.cells[c] && filterRow.cells[c].firstChild;
        if (ctl && ctl.tagName === "SELECT" && col.options) {
          const cur = ctl.value;
          while (ctl.options.length > 1) ctl.remove(1);
          for (const o of col.options) {
            const op = el("option", null, o);
            op.value = o;
            ctl.appendChild(op);
          }
          ctl.value = col.options.includes(cur) ? cur : "";
          if (ctl.value !== cur) st.filters.delete(c);
        }
      });
    }
  }

  function setFilter(c, v) {
    const val = String(v).trim();
    if (val) st.filters.set(c, val); else st.filters.delete(c);
    st.page = 0;
    clearSelection();
    apply();
  }

  function clearFilters() {
    st.filters.clear();
    if (filterRow) filterRow.querySelectorAll(".bntg-f").forEach((f) => { f.value = ""; });
    st.page = 0;
    clearSelection();
    apply();
  }

  function passes(row) {
    for (const [c, f] of st.filters) {
      const col = st.cols[c];
      if (!col) continue;
      const text = row.texts[c] || "";
      if (col.options) { if (text !== f) return false; continue; }
      if (col.kind === "number") {
        const m = /^(>=|<=|>|<|=)\s*(-?[\d,]*\.?\d+)\s*$/.exec(f);
        if (m) {
          const v = row.sorts[c];
          const n = Number(m[2].replace(/,/g, ""));
          if (v == null || typeof v !== "number") return false;
          const ok = m[1] === ">" ? v > n : m[1] === "<" ? v < n : m[1] === ">=" ? v >= n : m[1] === "<=" ? v <= n : v === n;
          if (!ok) return false;
          continue;
        }
      }
      if (!text.toLowerCase().includes(f.toLowerCase())) return false;
    }
    return true;
  }

  /* ----- apply: filter -> sort -> page -> DOM ----- */
  function restoreOrder() {
    const tb = tbody();
    if (!tb) return;
    placeRows(layoutOrder(st.lead, st.rows.slice().sort((a, b) => a.idx - b.idx), st.foot));
  }

  function placeRows(order) {
    const tb = tbody();
    let cur = tb.firstElementChild;
    for (const tr of order) {
      if (tr === cur) { cur = cur.nextElementSibling; continue; }
      tb.insertBefore(tr, cur);
    }
  }

  function apply() {
    if (st.mode === "off") return;
    closeMenu();
    const total = st.rows.length;
    const live = st.mode === "grid" && !st.mixed; // filter + page
    let list = st.rows.slice();
    if (live) list = list.filter(passes);
    // Sorting also works on a body with detail rows: a row moves together with its detail rows (row.tail).
    if (st.mode === "grid" && st.sort) list = sortRows(list, st.sort);
    st.filtered = list.length;
    let slice = list;
    let pages = 1;
    if (live && usePager && st.size !== "all") {
      pages = Math.max(1, Math.ceil(list.length / st.size));
      st.page = Math.min(Math.max(0, st.page), pages - 1);
      slice = list.slice(st.page * st.size, (st.page + 1) * st.size);
    } else st.page = 0;
    const shownSet = new Set(slice);
    st.shown = slice;

    quiet(() => {
      if (st.mode === "cards") {
        restoreOrder();
        st.rows.forEach((r) => r.tr.classList.remove("bntg-off"));
        st.shown = st.rows;
      } else if (st.mixed) {
        placeRows(layoutOrder(st.lead, list, st.foot));
        st.rows.forEach((r) => r.tr.classList.remove("bntg-off"));
        st.shown = list;
      } else {
        const inList = new Set(list);
        const rest = st.rows.filter((r) => !inList.has(r)).sort((a, b) => a.idx - b.idx);
        placeRows(layoutOrder(st.lead, list.concat(rest), st.foot));
        st.rows.forEach((r) => r.tr.classList.toggle("bntg-off", !shownSet.has(r)));
      }
      // Count, empty note, pager.
      const nFilters = st.filters.size;
      if (st.mode === "cards" || st.mixed) countEl.textContent = `${total} ${total === 1 ? "row" : "rows"}`;
      else countEl.textContent = `Showing ${list.length} of ${total}`;
      bar.hidden = total === 0; // nothing but an empty / loading message: no toolbar
      clearBtn.hidden = st.mode === "cards" || st.mixed;
      clearBtn.disabled = nFilters === 0;
      // Small tables (10 rows or fewer) hide the per-column filter row until "Filter" is pressed; a filter that is
      // already typed keeps the row open so it can be seen and cleared.
      const canFilter = live && st.cols.some((c) => c.filterable);
      const small = true; // every table: filter boxes hidden (no header room) until "Filter" is pressed
      filterBtn.hidden = !canFilter;
      filterBtn.setAttribute("aria-expanded", String(filtersOpen || nFilters > 0));
      if (filterRow && canFilter) filterRow.hidden = small && !filtersOpen && nFilters === 0;
      copyBtn.hidden = st.mode === "cards";
      expandBtn.hidden = st.mode !== "grid";
      hintEl.hidden = !(st.mode === "grid" && st.rows.some((r) => r.tr.classList.contains("is-clickable")));
      emptyMsg.hidden = !(live && total > 0 && list.length === 0);
      if (pager) {
        pager.hidden = !(live && total > 0);
        if (!pager.hidden) {
          sizeSel.value = String(st.size);
          const from = list.length ? st.page * (st.size === "all" ? 0 : st.size) + 1 : 0;
          const to = list.length ? from + slice.length - 1 : 0;
          pageInfo.textContent = list.length ? `${from}–${to} of ${list.length}` : "0 rows";
          prevBtn.disabled = st.page <= 0;
          nextBtn.disabled = st.page >= pages - 1;
        }
      }
      layoutSticky();
    });
    paintSelection();
  }

  /** Header rows stick one under the other: each head cell gets the combined height of the rows above it. */
  function layoutSticky() {
    if (st.mode !== "grid" || !table.tHead) return;
    let top = 0;
    for (const tr of table.tHead.rows) {
      if (tr.hidden) continue;
      for (const c of tr.cells) c.style.top = `${top}px`;
      top += tr.getBoundingClientRect().height;
    }
  }

  function reveal(tr) {
    if (st.mode !== "grid") return;
    clearTimeout(timer);
    rebuild(); // the page may have just re-rendered: the observer has not run yet
    const row = st.rows.find((r) => r.tr === tr);
    if (!row) return;
    if (!passes(row)) { clearFilters(); }
    if (usePager && st.size !== "all") {
      let list = st.rows.filter(passes);
      if (st.sort) list = sortRows(list, st.sort);
      const i = list.indexOf(row);
      if (i >= 0) { st.page = Math.floor(i / st.size); apply(); }
    }
  }

  /* ----- selection ----- */
  const cellAt = (r, c) => {
    const row = st.shown[r];
    return row ? row.tr.cells[c] : null;
  };

  function posOf(td) {
    const tr = td.parentNode;
    const r = st.shown.findIndex((x) => x.tr === tr);
    return r < 0 ? null : { r, c: td.cellIndex };
  }

  function clearSelection() {
    st.sel = null;
    paintSelection();
  }

  function paintSelection() {
    for (const td of st.selCells) td.classList.remove("bntg-sel", "bntg-active");
    st.selCells = [];
    if (!st.sel || st.mode !== "grid") return;
    const { a, f } = st.sel;
    const r0 = Math.min(a.r, f.r), r1 = Math.max(a.r, f.r), c0 = Math.min(a.c, f.c), c1 = Math.max(a.c, f.c);
    for (let r = r0; r <= r1; r++) {
      for (let c = c0; c <= c1; c++) {
        const td = cellAt(r, c);
        if (!td) continue;
        td.classList.add("bntg-sel");
        st.selCells.push(td);
      }
    }
    const act = cellAt(f.r, f.c);
    if (act) { act.classList.add("bntg-active"); }
  }

  function selectedText() {
    if (!st.sel) return "";
    const { a, f } = st.sel;
    const r0 = Math.min(a.r, f.r), r1 = Math.max(a.r, f.r), c0 = Math.min(a.c, f.c), c1 = Math.max(a.c, f.c);
    const lines = [];
    for (let r = r0; r <= r1; r++) {
      const row = st.shown[r];
      if (!row) continue;
      const cells = [];
      for (let c = c0; c <= c1; c++) cells.push(tsv(row.texts[c] || ""));
      lines.push(cells.join("\t"));
    }
    return lines.join("\n") + "\n";
  }

  function allText() {
    const head = st.cols.map((c) => tsv(c.label)).join("\t");
    let list = st.rows.filter((r) => (st.mixed ? true : passes(r)));
    if (st.sort) list = sortRows(list, st.sort);
    return [head].concat(list.map((r) => r.texts.map(tsv).join("\t"))).join("\n") + "\n";
  }

  function note(text) {
    noteEl.textContent = text;
    clearTimeout(noteTimer);
    noteTimer = setTimeout(() => { noteEl.textContent = ""; }, 2500);
  }

  function copyAll() {
    const text = allText();
    const n = text.split("\n").length - 2;
    const done = () => note(`Copied ${n} ${n === 1 ? "row" : "rows"}`);
    const fallback = () => {
      const ta = el("textarea");
      ta.value = text;
      ta.setAttribute("readonly", "");
      ta.style.cssText = "position:fixed;left:-9999px;top:0";
      document.body.appendChild(ta);
      ta.select();
      let ok = false;
      try { ok = document.execCommand("copy"); } catch (_) { ok = false; }
      ta.remove();
      note(ok ? `Copied ${n} ${n === 1 ? "row" : "rows"}` : "Could not copy");
    };
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(done, fallback);
    else fallback();
  }

  function isTyping(t) {
    return !!(t && t.closest && t.closest("input, select, textarea, [contenteditable='true']"));
  }

  function onMouseDown(e) {
    if (e.button !== 0 || st.mode !== "grid") return;
    if (e.target.closest("button, a, input, select, textarea, label, [role='button']")) return;
    const td = e.target.closest("tbody td");
    if (!td || !table.contains(td)) return;
    const p = posOf(td);
    if (!p) return;
    box.focus({ preventScroll: true });
    if (e.shiftKey && st.sel) st.sel.f = p;
    else st.sel = { a: p, f: p };
    st.dragging = true;
    table.classList.add("bntg-dragging");
    paintSelection();
  }

  function onMouseOver(e) {
    const cell = e.target.closest && e.target.closest("tbody td");
    if (cell && !cell.title && !cell.matches("[data-breakdown]") && !cell.querySelector("[data-breakdown]")) {
      // Cut off by the cell itself, or by a box inside it (a name with its own ellipsis): the full text is the title.
      let cut = cell.scrollWidth > cell.clientWidth + 1;
      if (!cut) for (const n of cell.querySelectorAll("*")) { if (n.scrollWidth > n.clientWidth + 1) { cut = true; break; } }
      if (cut) { cell.title = cellText(cell); autoTitled.add(cell); }
    }
    if (!st.dragging) return;
    const td = e.target.closest && e.target.closest("tbody td");
    if (!td) return;
    const p = posOf(td);
    if (p && st.sel && (p.r !== st.sel.f.r || p.c !== st.sel.f.c)) {
      st.sel.f = p;
      paintSelection();
    }
  }

  function onMouseUp() {
    if (!st.dragging) return;
    st.dragging = false;
    table.classList.remove("bntg-dragging");
    if (st.sel && (st.sel.a.r !== st.sel.f.r || st.sel.a.c !== st.sel.f.c)) {
      // A drag across cells ends in a click on their common row: do not let that open the row.
      st.swallow = true;
      setTimeout(() => { st.swallow = false; }, 0);
    }
  }

  function onClickCapture(e) {
    if (st.swallow) {
      st.swallow = false;
      e.stopPropagation();
      e.preventDefault();
      return;
    }
    // Rows the page makes clickable (tr.is-clickable opens something): in the grid a plain click on a cell only
    // SELECTS it; a double-click (or Enter on the row, which the page handles) opens the row. Buttons and links
    // in the row still act at once.
    if (st.mode === "grid" && !st.passClick && e.target.closest) {
      const tr = e.target.closest("tbody tr.is-clickable");
      if (tr && table.contains(tr) && !e.target.closest("a, button, input, select, textarea, label")) {
        e.stopPropagation();
      }
    }
  }

  function onDblClick(e) {
    if (st.mode !== "grid" || !e.target.closest) return;
    const tr = e.target.closest("tbody tr.is-clickable");
    if (!tr || !table.contains(tr) || e.target.closest("a, button, input, select, textarea, label")) return;
    st.passClick = true;
    try { tr.click(); } finally { st.passClick = false; }
  }

  function onKey(e) {
    if (st.mode !== "grid" || isTyping(e.target)) return;
    if ((e.ctrlKey || e.metaKey) && (e.key === "a" || e.key === "A") && st.shown.length && st.cols.length) {
      e.preventDefault();
      st.sel = { a: { r: 0, c: 0 }, f: { r: st.shown.length - 1, c: st.cols.length - 1 } };
      paintSelection();
      return;
    }
    if (!st.sel) return;
    if (e.key === "Escape") { if (!layer) clearSelection(); return; }
    const d = { ArrowUp: [-1, 0], ArrowDown: [1, 0], ArrowLeft: [0, -1], ArrowRight: [0, 1] }[e.key];
    if (!d || e.ctrlKey || e.metaKey || e.altKey) return;
    e.preventDefault();
    const f = st.sel.f;
    const nf = {
      r: Math.min(Math.max(0, f.r + d[0]), st.shown.length - 1),
      c: Math.min(Math.max(0, f.c + d[1]), st.cols.length - 1),
    };
    st.sel = e.shiftKey ? { a: st.sel.a, f: nf } : { a: nf, f: nf };
    paintSelection();
    const act = cellAt(nf.r, nf.c);
    if (act && act.scrollIntoView) act.scrollIntoView({ block: "nearest", inline: "nearest" });
  }

  function onCopy(e) {
    // On the document, so Ctrl+C still copies the selection when focus went back to the Expand button.
    if (st.mode !== "grid" || !st.sel || isTyping(e.target)) return;
    if (!(box.contains(e.target) || bar.contains(e.target))) return;
    const text = selectedText();
    if (!text || !e.clipboardData) return;
    e.clipboardData.setData("text/plain", text);
    e.preventDefault();
  }

  function onDocDown(e) {
    if (!table.isConnected && !layer) { api.destroy(); return; }
    if (!st.sel || !box) return;
    if (box.contains(e.target) || (bar && bar.contains(e.target))) return;
    clearSelection();
  }

  function wireEvents() {
    table.addEventListener("mousedown", onMouseDown);
    table.addEventListener("mouseover", onMouseOver);
    table.addEventListener("click", onClickCapture, true);
    table.addEventListener("dblclick", onDblClick);
    document.addEventListener("mouseup", onMouseUp);
    document.addEventListener("mousedown", onDocDown);
    document.addEventListener("keydown", onLayerKey);
    box.addEventListener("keydown", onKey);
    document.addEventListener("copy", onCopy);
    document.addEventListener("mousedown", onMenuOutside);
    document.addEventListener("focusin", onMenuFocus);
    document.addEventListener("scroll", onMenuScroll, true);
    window.addEventListener("resize", onMenuScroll);
    if (table.tHead) {
      table.tHead.addEventListener("click", onHeadClick);
      table.tHead.addEventListener("keydown", onHeadKey);
      table.tHead.addEventListener("pointerdown", onRzDown);
      table.tHead.addEventListener("dblclick", onRzDblClick);
    }
  }

  /* ----- start ----- */
  const onMq = () => {
    // The SPA router swaps page content: an old table that is no longer in the page lets go of everything.
    if (!table.isConnected) { api.destroy(); return; }
    syncMode();
  };
  if (mq.addEventListener) mq.addEventListener("change", onMq); else mq.addListener(onMq);
  syncMode();

  const api = {
    refresh() { if (st.mode !== "off") rebuild(); },
    destroy() {
      if (mq.removeEventListener) mq.removeEventListener("change", onMq); else mq.removeListener(onMq);
      st.mode = "off";
      if (ro) { ro.disconnect(); ro = null; }
      if (layer) collapse(false);
      document.removeEventListener("keydown", onLayerKey);
      document.removeEventListener("copy", onCopy);
      document.removeEventListener("mousedown", onMenuOutside);
      document.removeEventListener("focusin", onMenuFocus);
      document.removeEventListener("scroll", onMenuScroll, true);
      window.removeEventListener("resize", onMenuScroll);
      teardown();
      document.removeEventListener("mouseup", onMouseUp);
      document.removeEventListener("mousedown", onDocDown);
      instances.delete(table);
    },
  };
  return { api, reveal };
}
