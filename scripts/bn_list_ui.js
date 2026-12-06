// Small shared helpers for filtered lists (UI v2): ?tab= deep links, figure cards that jump to rows,
// filter chips with counts, tab count pills. Presentation and navigation only: no data is fetched or changed.

/** A URL query value, or "" when absent. */
export function getParam(name) {
  try {
    return new URLSearchParams(window.location.search).get(name) || "";
  } catch (e) {
    return "";
  }
}

/** Keep the address bar in step with the selected tab, without adding history entries. */
export function setParam(name, value) {
  try {
    const url = new URL(window.location.href);
    if (value) url.searchParams.set(name, value);
    else url.searchParams.delete(name);
    window.history.replaceState(window.history.state, "", url.pathname + url.search + url.hash);
  } catch (e) {
    /* address bar stays as it was */
  }
}

/** Scroll an element into view below the sticky top bar. */
export function scrollToEl(el) {
  if (el && el.scrollIntoView) el.scrollIntoView({ behavior: "smooth", block: "start" });
}

/**
 * Figure cards: every element matching `selector` carries data-<attr>="<key>". Click (or Enter on a
 * link) selects that key instead of reloading, updates ?tab=, and scrolls to `target`.
 */
export function bindCardLinks(selector, attr, onSelect, target, param = "tab") {
  document.querySelectorAll(selector).forEach((card) => {
    if (card.dataset.bnBound === "1") return;
    card.dataset.bnBound = "1";
    card.addEventListener("click", (e) => {
      e.preventDefault();
      const key = card.getAttribute(`data-${attr}`) || "";
      onSelect(key);
      setParam(param, key);
      scrollToEl(typeof target === "function" ? target() : target);
    });
  });
}

/**
 * Filter chips with counts: defs = [{key, label, count}]. Rebuilds the bar inside `container`.
 * Returns nothing; onSelect(key) is called on click.
 */
export function renderChips(container, defs, selectedKey, onSelect) {
  if (!container) return;
  container.textContent = "";
  defs.forEach((d) => {
    const b = document.createElement("button");
    b.type = "button";
    b.className = "bn-chip" + (d.key === selectedKey ? " is-selected" : "");
    b.setAttribute("aria-pressed", d.key === selectedKey ? "true" : "false");
    b.dataset.chip = d.key;
    const t = document.createElement("span");
    t.textContent = d.label;
    const c = document.createElement("span");
    c.className = "bn-chip-count";
    c.textContent = String(d.count);
    b.append(t, c);
    b.addEventListener("click", () => onSelect(d.key));
    container.appendChild(b);
  });
}

/** Set (or create) the count pill inside a tab button. */
export function setTabCount(tabEl, count) {
  if (!tabEl) return;
  let pill = tabEl.querySelector(".bn-tab-count");
  if (!pill) {
    pill = document.createElement("span");
    pill.className = "bn-tab-count";
    tabEl.appendChild(pill);
  }
  pill.textContent = String(count);
}

/** Selected look for tab buttons (bn-tab uses aria-selected / is-selected). */
export function markTabSelected(tabEls, selectedEl) {
  tabEls.forEach((t) => {
    const on = t === selectedEl;
    t.classList.toggle("is-selected", on);
    t.setAttribute("aria-selected", on ? "true" : "false");
  });
}

/** A whole table row that opens a detail view: click or Enter/Space. */
export function makeRowClickable(tr, label, onOpen) {
  tr.classList.add("is-clickable");
  tr.tabIndex = 0;
  tr.setAttribute("role", "link");
  if (label) tr.setAttribute("aria-label", label);
  tr.addEventListener("click", (e) => {
    if (e.target.closest("a, button, input, select, textarea, label")) return;
    onOpen(e);
  });
  tr.addEventListener("keydown", (e) => {
    if (e.target !== tr) return;
    if (e.key === "Enter" || e.key === " ") {
      e.preventDefault();
      onOpen(e);
    }
  });
}
