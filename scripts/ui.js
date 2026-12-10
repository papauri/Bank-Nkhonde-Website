/**
 * ui.js — the shared UI kit.
 *
 * Every page had grown its own near-identical `emptyState(icon, text)` and had
 * no loading or status primitives at all, so screens drifted apart and empty
 * states were dead ends. These are the canonical builders.
 *
 * All DOM is built with createElement/textContent — this module never assigns
 * innerHTML, so nothing here can become an injection point.
 * Pairs with the component CSS in styles/design-system.css.
 */

/**
 * THE empty state (owner 2026-12-07): a bold line, one plain sentence, then the next action. No icon, no emoji.
 * Markup: div.bn-empty.empty-state > .empty-state-title + p.empty-state-text + .empty-state-actions > .btn.
 * Hide a card whose emptiness is by design instead of showing this.
 *
 * @param {Object} opts
 * @param {string} opts.title bold line: what is empty ("No pending loans")
 * @param {string=} opts.description ONE sentence: why, or what happens next
 * @param {Array<{label: string, onClick: (function()|undefined),
 *                href: (string|undefined), variant: (string|undefined)}>=}
 *        opts.actions the next action(s); one is the norm (a link or a button)
 * @param {boolean=} opts.good true when "empty" is a GOOD outcome (all caught up)
 * @return {HTMLElement}
 */
export function emptyState(opts = {}) {
  const wrap = document.createElement("div");
  wrap.className = "bn-empty empty-state" + (opts.good ? " is-good" : "");

  if (opts.title) {
    const t = document.createElement("div");
    t.className = "empty-state-title";
    t.textContent = opts.title;
    wrap.appendChild(t);
  }

  if (opts.description) {
    const d = document.createElement("p");
    d.className = "empty-state-text";
    d.textContent = opts.description;
    wrap.appendChild(d);
  }

  const actions = Array.isArray(opts.actions) ? opts.actions.filter(Boolean) : [];
  if (actions.length) {
    const row = document.createElement("div");
    row.className = "empty-state-actions";
    actions.forEach((a) => {
      // A navigation target is a real link (middle-click, open-in-new-tab all
      // work); an in-page action is a real button.
      const el = document.createElement(a.href ? "a" : "button");
      el.className = `btn btn-${a.variant || "secondary"} btn-sm`;
      el.textContent = a.label;
      if (a.href) {
        el.href = a.href;
      } else {
        el.type = "button";
        if (a.onClick) el.addEventListener("click", a.onClick);
      }
      row.appendChild(el);
    });
    wrap.appendChild(row);
  }

  return wrap;
}

/**
 * Skeleton rows shaped like table rows, so the layout holds its place while
 * data loads instead of collapsing and snapping back.
 * @param {number} rows
 * @param {number} cols
 * @return {DocumentFragment}
 */
export function skeletonRows(rows = 5, cols = 4) {
  const frag = document.createDocumentFragment();
  for (let r = 0; r < rows; r++) {
    const tr = document.createElement("tr");
    // Decorative: hidden from assistive tech, which should hear the real
    // content once it arrives, not a run of placeholder cells.
    tr.setAttribute("aria-hidden", "true");
    for (let c = 0; c < cols; c++) {
      const td = document.createElement("td");
      const line = document.createElement("div");
      line.className = "sk sk-line";
      // Vary the widths so it reads as content, not a block of identical bars.
      line.style.width = c === 0 ? "70%" : c === cols - 1 ? "40%" : "55%";
      td.appendChild(line);
      tr.appendChild(td);
    }
    frag.appendChild(tr);
  }
  return frag;
}

/**
 * Skeleton stat tiles, for a card/tile grid that is still loading.
 * @param {number} count
 * @return {DocumentFragment}
 */
export function skeletonTiles(count = 4) {
  const frag = document.createDocumentFragment();
  for (let i = 0; i < count; i++) {
    const tile = document.createElement("div");
    tile.className = "sk-tile";
    tile.setAttribute("aria-hidden", "true");
    const label = document.createElement("div");
    label.className = "sk sk-line w-40";
    const figure = document.createElement("div");
    figure.className = "sk sk-figure";
    tile.append(label, figure);
    frag.appendChild(tile);
  }
  return frag;
}

/**
 * A status pill. The dot means status is never carried by colour alone.
 * @param {string} text
 * @param {string=} tone "success" | "warning" | "danger" | "info" | ""
 * @return {HTMLElement}
 */
export function statusPill(text, tone) {
  const el = document.createElement("span");
  el.className = "status-pill" + (tone ? ` is-${tone}` : "");
  el.textContent = text;
  return el;
}

/**
 * Map a payment/loan status string onto a pill tone, so the same status always
 * looks the same everywhere in the app.
 * @param {string} status
 * @return {string}
 */
export function toneForStatus(status) {
  const s = String(status || "").toLowerCase();
  if (["approved", "completed", "paid", "active", "disbursed"].includes(s)) return "success";
  if (["pending", "submitted", "awaiting"].includes(s)) return "warning";
  if (["rejected", "cancelled", "defaulted", "overdue"].includes(s)) return "danger";
  return "info";
}

/**
 * A consistent section header: title (sentence case, the one .bn-section-title class), optional explanatory
 * line, optional actions on the right.
 * @param {Object} opts
 * @param {string} opts.title
 * @param {string=} opts.description
 * @param {Array<HTMLElement>=} opts.actions
 * @return {HTMLElement}
 */
export function sectionHead(opts = {}) {
  const head = document.createElement("div");
  head.className = "bn-section-head";

  const text = document.createElement("div");
  text.className = "bn-section-head-text";
  const title = document.createElement("h2");
  title.className = "bn-section-title";
  title.textContent = opts.title || "";
  text.appendChild(title);

  if (opts.description) {
    const d = document.createElement("p");
    d.className = "bn-section-desc";
    d.textContent = opts.description;
    text.appendChild(d);
  }
  head.appendChild(text);

  if (Array.isArray(opts.actions) && opts.actions.length) {
    const acts = document.createElement("div");
    acts.className = "bn-section-actions";
    opts.actions.forEach((a) => a && acts.appendChild(a));
    head.appendChild(acts);
  }

  return head;
}

/**
 * Make a `.page-stat` summary tile interactive.
 *
 * These tiles show the headline figures at the top of most admin pages and
 * were entirely dead — a user naturally taps "Pending: 4" expecting to be
 * shown those four things. This wires that expectation up.
 *
 * The tile becomes a real button (keyboard-operable, announced as
 * interactive) rather than a div with a click handler, and is idempotent so a
 * re-render never double-wires it.
 *
 * @param {string} valueElId id of the `.page-stat-value` inside the tile
 * @param {Object} opts
 * @param {function()=} opts.onClick in-page action (filter, switch tab…)
 * @param {string=} opts.href navigate instead
 * @param {string=} opts.label accessible description of what happens
 * @param {string=} opts.info optional "i" explainer text
 * @return {?HTMLElement} the tile, or null when not on this page
 */
export function makeStatClickable(valueElId, opts = {}) {
  const value = document.getElementById(valueElId);
  const tile = value ? value.closest(".page-stat") : null;
  if (!tile) return null;

  if (!opts.onClick && !opts.href) return tile;

  // Idempotent — a second call must not stack another listener.
  if (tile.dataset.bnClickable === "1") return tile;
  tile.dataset.bnClickable = "1";

  tile.classList.add("is-clickable");
  tile.setAttribute("role", "button");
  tile.setAttribute("tabindex", "0");
  if (opts.label) tile.setAttribute("aria-label", opts.label);

  const activate = () => {
    if (opts.href) {
      window.location.href = opts.href;
    } else if (opts.onClick) {
      opts.onClick();
    }
  };

  tile.addEventListener("click", (e) => {
    // Never swallow a click meant for the info toggle sitting in the corner.
    if (e.target.closest(".bn-info-toggle")) return;
    activate();
  });
  tile.addEventListener("keydown", (e) => {
    if (e.target !== tile) return;
    if (e.key === "Enter" || e.key === " ") {
      e.preventDefault();
      activate();
    }
  });

  return tile;
}

/**
 * Scroll an element into view — the honest destination for a summary figure
 * whose detail is already further down the same page.
 * @param {string} id
 * @return {function()}
 */
export function scrollToId(id) {
  return () => {
    document.getElementById(id)?.scrollIntoView({behavior: "smooth", block: "start"});
  };
}

/**
 * Preset "pay this much" buttons that fill an amount field.
 *
 * WHY THIS IS SHARED: four different forms let someone record money (member and
 * admin, loan repayments and contributions). Each one previously pre-filled a
 * figure its own way, or not at all, so what the app suggested depended on which
 * screen you happened to be on.
 *
 * EVERY AMOUNT PASSED IN MUST ALREADY BE A SERVER FIGURE. This renders values
 * and writes the chosen one into the input — it never adds, subtracts or
 * apportions anything. Callers pass amounts straight from an API response
 * (repayments.balance `quickAmounts`, or an obligation's own `arrears` /
 * `totalAmount`); deriving a new figure in the browser is what A2 forbids.
 *
 * @param {HTMLElement} container emptied and refilled
 * @param {Array<{key:string,label:string,description?:string,amount:string}>} options
 * @param {HTMLInputElement} input the amount field to fill
 * @param {string} [customLabel] label for the "type my own" button
 */
export function renderQuickAmounts(container, options, input, customLabel) {
  if (!container) return;
  container.replaceChildren();

  const list = Array.isArray(options) ? options.filter((o) => o && o.amount) : [];
  if (!list.length) {
    container.hidden = true;
    return;
  }
  container.hidden = false;

  const label = document.createElement("p");
  label.className = "quick-amount-label";
  label.textContent = "Paying for";
  container.appendChild(label);

  const row = document.createElement("div");
  row.className = "quick-amount-row";

  const buttons = [];
  const select = (btn, value) => {
    for (const b of buttons) b.classList.toggle("is-selected", b === btn);
    if (!input) return;
    input.value = value === null ? "" : String(value);
    // Let any listener bound to the field (validation, hints) react as if the
    // member had typed it.
    input.dispatchEvent(new Event("input", { bubbles: true }));
    if (value === null) input.focus();
  };

  for (const opt of list) {
    const btn = document.createElement("button");
    btn.type = "button";
    btn.className = "quick-amount-btn";

    const top = document.createElement("span");
    top.className = "quick-amount-btn-label";
    top.textContent = opt.label;

    const amt = document.createElement("span");
    amt.className = "quick-amount-btn-amount";
    amt.textContent = formatAmountForChip(opt.amount);

    btn.append(top, amt);

    /* SAY WHAT THE MONEY IS FOR when a preset is part loan, part penalty.
       "Next instalment — MWK 237,000.01" reads as a 237,000 instalment; it is
       really 0.01 of instalment plus 237,000 of accrued penalty. The total was
       correct and the label hid what you were paying, which is worse than
       either problem alone. Only shown when BOTH parts are non-zero — on a
       penalty-only or penalty-free preset the headline already says it all. */
    const parts = opt.breakdown;
    if (parts && Number(parts.penalty) > 0 && Number(parts.loan) > 0) {
      const split = document.createElement("span");
      split.className = "quick-amount-btn-split";
      split.textContent = `${formatAmountForChip(parts.loan)} loan + ${formatAmountForChip(parts.penalty)} penalty`;
      btn.appendChild(split);
    }

    // When it is due. "How much" without "by when" is half the answer.
    if (opt.dueDate) {
        const due = document.createElement("span");
        due.className = "quick-amount-btn-due";
        due.textContent = formatDueForChip(opt.dueDate);
        btn.appendChild(due);
    }
    if (opt.description) btn.title = opt.description;
    btn.addEventListener("click", () => select(btn, opt.amount));
    buttons.push(btn);
    row.appendChild(btn);
  }

  const custom = document.createElement("button");
  custom.type = "button";
  custom.className = "quick-amount-btn quick-amount-btn-custom";
  const customTop = document.createElement("span");
  customTop.className = "quick-amount-btn-label";
  customTop.textContent = customLabel || "Another amount";
  const customSub = document.createElement("span");
  customSub.className = "quick-amount-btn-amount";
  customSub.textContent = "Type it in";
  custom.append(customTop, customSub);
  custom.addEventListener("click", () => select(custom, null));
  buttons.push(custom);
  row.appendChild(custom);

  container.appendChild(row);
}

/**
 * "Due 15 Sep 2026", or "Overdue since ..." when the date has passed.
 * Date presentation only — the overdue JUDGEMENT that drives money is the
 * server's (`overdue` flags on the schedule); this just phrases a date.
 * @param {string} dueDate
 * @return {string}
 */
function formatDueForChip(dueDate) {
  const d = new Date(String(dueDate).replace(" ", "T"));
  if (isNaN(d.getTime())) return "";
  const text = formatDate(d);
  const today = new Date();
  today.setHours(0, 0, 0, 0);
  return d < today ? `Overdue since ${text}` : `Due ${text}`;
}

/**
 * A short "what comes after this" list of remaining instalments and their dates.
 * @param {HTMLElement} container
 * @param {Array<{month:number,dueDate:?string,amount:string,overdue:boolean}>} rows
 */
export function renderUpcomingInstalments(container, rows) {
  if (!container) return;
  container.replaceChildren();

  const list = Array.isArray(rows) ? rows : [];
  // One remaining instalment IS the "next payment" chip — repeating it as a
  // schedule adds nothing.
  if (list.length < 2) {
    container.hidden = true;
    return;
  }
  container.hidden = false;

  const heading = document.createElement("p");
  heading.className = "quick-amount-label";
  heading.textContent = "Payments still to come";
  container.appendChild(heading);

  const ul = document.createElement("ul");
  ul.className = "upcoming-instalments";
  for (const row of list) {
    const li = document.createElement("li");
    li.className = row.overdue ? "upcoming-instalment is-overdue" : "upcoming-instalment";

    const when = document.createElement("span");
    when.textContent = row.dueDate ? formatDueForChip(row.dueDate) : `Instalment ${row.month}`;

    const amount = document.createElement("span");
    amount.className = "upcoming-instalment-amount";
    amount.textContent = formatAmountForChip(row.amount);

    li.append(when, amount);
    ul.appendChild(li);
  }
  container.appendChild(ul);
}

/** Chip amounts are display-only; the real value written to the input is the raw server string. */
function formatAmountForChip(amount) {
  const n = Number(amount);
  if (!Number.isFinite(n)) return String(amount);
  return `MWK ${n.toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

/* ============================================================
   PAGE SHELL HELPERS (U3, owner 2026-12-07 "uniformity in design")
   ============================================================ */

const MONTHS_SHORT = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];

/**
 * The one date format on every screen: "5 Dec 2026". Display only; it never decides anything.
 * Accepts a Date, a timestamp, or a server string ("2026-12-05", "2026-12-05 14:30:00", ISO). A date-only or
 * space-separated server string is read as written (no time-zone shift). Anything unreadable gives "".
 * @param {(Date|string|number|null|undefined)} value
 * @return {string}
 */
export function formatDate(value) {
  if (value === null || value === undefined || value === "") return "";
  let d;
  if (value instanceof Date) {
    d = value;
  } else if (typeof value === "string") {
    const m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?(?::\d{2})?$/.exec(value.trim());
    d = m ? new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3])) : new Date(value);
  } else {
    d = new Date(value);
  }
  if (isNaN(d.getTime())) return "";
  return `${d.getDate()} ${MONTHS_SHORT[d.getMonth()]} ${d.getFullYear()}`;
}

/**
 * Reads a Date / timestamp / server string into {d, hasTime}. "YYYY-MM-DD HH:MM[:SS]" is read as local time
 * (space replaced by "T", no UTC shift); a bare "YYYY-MM-DD" has no time. Unreadable gives null.
 * @param {(Date|string|number|null|undefined)} value
 * @return {?{d: Date, hasTime: boolean}}
 */
function readMoment(value) {
  if (value === null || value === undefined || value === "") return null;
  let d;
  let hasTime = true;
  if (value instanceof Date) {
    d = value;
  } else if (typeof value === "string") {
    const s = value.trim();
    if (/^\d{4}-\d{2}-\d{2}$/.test(s)) {
      const p = s.split("-");
      d = new Date(Number(p[0]), Number(p[1]) - 1, Number(p[2]));
      hasTime = false;
    } else if (/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/.test(s)) {
      d = new Date(s.replace(" ", "T"));
    } else {
      d = new Date(s);
    }
  } else {
    d = new Date(value);
  }
  if (isNaN(d.getTime())) return null;
  return {d, hasTime};
}

function pad2(n) {
  return n < 10 ? "0" + n : String(n);
}

/**
 * A moment on every history/list screen: "8 Dec 2026, 10:15" (24-hour). A date-only value shows the date alone
 * (no invented 00:00). Display only. Empty or unreadable gives "-".
 * @param {(Date|string|number|null|undefined)} value
 * @return {string}
 */
export function formatDateTime(value) {
  const m = readMoment(value);
  if (!m) return "-";
  const day = `${m.d.getDate()} ${MONTHS_SHORT[m.d.getMonth()]} ${m.d.getFullYear()}`;
  // Exactly 00:00:00 is a date stored as a DATETIME: show the date alone.
  const midnight = m.d.getHours() === 0 && m.d.getMinutes() === 0 && m.d.getSeconds() === 0;
  return m.hasTime && !midnight ? `${day}, ${pad2(m.d.getHours())}:${pad2(m.d.getMinutes())}` : day;
}

/**
 * Sort key for a date cell (data-sort): "YYYY-MM-DDTHH:MM:SS" in local time, or "" when empty/unreadable.
 * @param {(Date|string|number|null|undefined)} value
 * @return {string}
 */
export function isoSortKey(value) {
  const m = readMoment(value);
  if (!m) return "";
  const d = m.d;
  return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}T${pad2(d.getHours())}:${pad2(d.getMinutes())}:${pad2(d.getSeconds())}`;
}

/**
 * "More" menu for the page action bar and any button row: one toggle button that opens a short list of plain
 * actions. Closes on outside click, Escape, or choosing an item. Items are links (href) or buttons (onClick).
 * @param {Array<{label: string, onClick: (function()|undefined), href: (string|undefined)}>} items
 * @param {string=} label toggle text, default "More"
 * @return {?HTMLElement} null when there are no items
 */
export function moreMenu(items, label) {
  const list = Array.isArray(items) ? items.filter(Boolean) : [];
  if (!list.length) return null;

  const wrap = document.createElement("div");
  wrap.className = "bn-more";

  const toggle = document.createElement("button");
  toggle.type = "button";
  toggle.className = "btn btn-secondary bn-more-toggle";
  toggle.textContent = label || "More";
  toggle.setAttribute("aria-haspopup", "true");
  toggle.setAttribute("aria-expanded", "false");

  const menu = document.createElement("div");
  menu.className = "bn-more-menu";
  menu.hidden = true;

  const close = () => {
    menu.hidden = true;
    toggle.setAttribute("aria-expanded", "false");
    document.removeEventListener("click", onDocClick, true);
    document.removeEventListener("keydown", onKey, true);
  };
  const onDocClick = (e) => { if (!wrap.contains(e.target)) close(); };
  const onKey = (e) => { if (e.key === "Escape") { close(); toggle.focus(); } };

  list.forEach((item) => {
    const el = document.createElement(item.href ? "a" : "button");
    el.className = "bn-more-item";
    el.textContent = item.label;
    if (item.href) {
      el.href = item.href;
    } else {
      el.type = "button";
      el.addEventListener("click", () => { close(); if (item.onClick) item.onClick(); });
    }
    menu.appendChild(el);
  });

  toggle.addEventListener("click", () => {
    if (!menu.hidden) { close(); return; }
    menu.hidden = false;
    toggle.setAttribute("aria-expanded", "true");
    document.addEventListener("click", onDocClick, true);
    document.addEventListener("keydown", onKey, true);
  });

  wrap.append(toggle, menu);
  return wrap;
}

/**
 * The right-hand side of the standard action bar: ONE primary action, then a More menu for the rest.
 * Put the result inside <div class="bn-actionbar"> after the group select (see styles/design-system.css).
 * @param {Object} opts
 * @param {{label: string, onClick: (function()|undefined), href: (string|undefined)}=} opts.primary
 * @param {Array<{label: string, onClick: (function()|undefined), href: (string|undefined)}>=} opts.more
 * @return {HTMLElement} div.bn-actionbar-right
 */
export function actionBarRight(opts = {}) {
  const right = document.createElement("div");
  right.className = "bn-actionbar-right";
  const p = opts.primary;
  if (p) {
    const el = document.createElement(p.href ? "a" : "button");
    el.className = "btn btn-primary";
    el.textContent = p.label;
    if (p.href) {
      el.href = p.href;
    } else {
      el.type = "button";
      if (p.onClick) el.addEventListener("click", p.onClick);
    }
    right.appendChild(el);
  }
  const more = moreMenu(opts.more);
  if (more) right.appendChild(more);
  return right;
}

/**
 * Hide the group picker when the user has only one group (a picker with one choice is noise). Call it after
 * the options are filled. The select itself stays in the DOM, so existing code that reads its value still works.
 * @param {?HTMLSelectElement} select the group <select>
 * @param {?HTMLElement=} holder what to hide (default: the .bn-actionbar-left around it, else the select)
 */
export function hideIfSingleGroup(select, holder) {
  if (!select) return;
  const real = Array.from(select.options).filter((o) => o.value !== "");
  const box = holder || select.closest(".bn-actionbar-left") || select;
  // Hide only when exactly one real group exists AND it is already the selected one; a picker still showing its
  // placeholder is the user's only way to choose.
  box.hidden = real.length === 1 && select.value === real[0].value;
}
