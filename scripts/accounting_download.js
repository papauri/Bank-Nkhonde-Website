/**
 * accounting_download.js: the "Accounting download" panel.
 *
 * Admins download a filtered accounting workbook for the whole group (or one
 * member); a member downloads their own. The server does all the work:
 *   GET exports.preview  -> {filters, sheets:[{name, rows}], cycles:[{label, from, to, current}]}
 *   GET exports.workbook -> the file (downloadExport, anchor click)
 * Scoping is enforced server-side. Pass selfUid for the member page: there is
 * no member select and every request sends uid=selfUid, so the panel is always
 * the caller's OWN records, even for a group admin (the server accepts a
 * caller's own uid for any role, and answers 403 to a foreign uid for members).
 *
 * No money maths here: the panel only shows row COUNTS the server returned.
 * No innerHTML: every node is built with createElement + textContent.
 *
 * DOM ids (fixed contract, a browser test uses them): #acctFrom #acctTo
 * #acctCycle #acctUid (admin only) #acctType #acctStatus (checkboxes named
 * acctType / acctStatus) #acctPreview #acctError #acctDownloadXlsx
 * #acctDownloadCsv. The section element #accountingDownload lives in the page.
 */

import {apiGet, downloadExport, ApiError, redirectToLogin} from "./api.js";

const DEBOUNCE_MS = 300;

const TYPE_OPTIONS = [
  ["seed_money", "Seed money"],
  ["monthly_contribution", "Monthly contribution"],
  ["service_fee", "Service fee"],
  ["loan_repayment", "Loan repayment"],
  ["penalty", "Penalty"],
];

const STATUS_OPTIONS = [
  ["pending", "Pending"],
  ["approved", "Approved"],
  ["rejected", "Rejected"],
];

/** What each sheet's count means, by the sheet name the server sends. */
const SHEET_HELP = {
  "Contributions": "Rows on the Contributions sheet: seed money, monthly contributions and service fees recorded for this group, "
    + "filtered by the date (payment date), member, type and status above.",
  "Loans": "Rows on the Loans sheet: loans for this group, filtered by the date (date requested) and member above. "
    + "Shown when the type filter is empty or includes Loan repayment.",
  "Repayments": "Rows on the Repayments sheet: loan repayments for this group, filtered by the date (payment date), member and status above. "
    + "Shown when the type filter is empty or includes Loan repayment.",
  "Penalties": "Rows on the Penalties sheet: penalty settlements recorded for this group (paid, waived or part paid), "
    + "filtered by the date (settled date) and member above. Penalties still building up are not recorded and not listed.",
  "Payouts and Exits": "Rows on the Payouts and Exits sheet: cycle payouts and member exits settled in the chosen dates. "
    + "Only included when no type is ticked.",
  "Members": "Rows on the Members sheet: the group's members. Admins only, and only included when no type is ticked.",
};

/** Singular labels for a count of exactly 1 (lower-case sheet name -> label). */
const SINGULAR = {
  "contributions": "contribution",
  "loans": "loan",
  "repayments": "repayment",
  "penalties": "penalty",
  "payouts and exits": "payout or exit",
  "members": "member",
};

const STYLE_ID = "acctDownloadStyles";
const CSS = `
.acct-grid { display: grid; gap: 16px; grid-template-columns: repeat(auto-fit, minmax(min(220px, 100%), 1fr)); }
.acct-field { min-width: 0; margin: 0; padding: 0; border: 0; }
.acct-field .form-input, .acct-field .form-select { min-width: 0; max-width: 100%; box-sizing: border-box; min-height: 44px; }
.acct-label-row { display: flex; align-items: center; gap: 8px; margin-bottom: 8px; }
.acct-label-row .form-label { margin: 0; padding: 0; }
.acct-help { display: inline-flex; align-items: center; justify-content: center; width: 24px; height: 24px; padding: 0;
  border-radius: 50%; border: 1px solid var(--bn-gray-400); background: var(--bn-white); color: var(--bn-gray-700);
  font-size: var(--bn-text-xs); font-weight: 700; line-height: 1; cursor: pointer; flex-shrink: 0; }
.acct-help:focus-visible, .acct-check input:focus-visible { outline: 2px solid var(--bn-accent); outline-offset: 2px; }
.acct-help-text { margin: 8px 0 0; padding: 8px 12px; background: var(--bn-gray-50); border-left: 3px solid var(--bn-accent);
  color: var(--bn-gray-700); font-size: var(--bn-text-sm); overflow-wrap: anywhere; }
.acct-checks { display: flex; flex-wrap: wrap; gap: 4px 16px; }
.acct-check { display: inline-flex; align-items: center; gap: 8px; min-height: 44px; cursor: pointer; font-size: var(--bn-text-sm); }
.acct-check input { width: 20px; height: 20px; margin: 0; flex-shrink: 0; accent-color: var(--bn-accent); }
.acct-hint { margin: 4px 0 0; color: var(--bn-gray); font-size: var(--bn-text-xs); }
.acct-preview { margin-top: 16px; padding: 12px 16px; background: var(--bn-gray-50); border: 1px solid var(--bn-gray-lighter);
  border-radius: var(--bn-radius-lg); overflow-wrap: anywhere; }
.acct-preview p { margin: 0; }
.acct-preview-help { margin-top: 8px; }
.acct-count-help { display: flex; flex-wrap: wrap; gap: 4px 16px; font-size: var(--bn-text-xs); color: var(--bn-gray); }
.acct-count-item { display: inline-flex; align-items: center; gap: 6px; }
.acct-error { margin-top: 16px; }
.acct-error[hidden] { display: none; }
.acct-actions { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 16px; }
.acct-actions .btn { min-height: 44px; }
@media (max-width: 480px) { .acct-actions .btn { flex: 1 1 100%; } }
`;

/**
 * Plain element helper.
 * @param {string} tag
 * @param {string} [className]
 * @param {string} [text]
 * @return {HTMLElement}
 */
function el(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined) node.textContent = text;
  return node;
}

function ensureStyles() {
  if (document.getElementById(STYLE_ID)) return;
  const style = el("style");
  style.id = STYLE_ID;
  style.textContent = CSS;
  document.head.appendChild(style);
}

/**
 * A "?" button that toggles a note. The note is a plain paragraph placed by
 * the caller, so nothing can be clipped at phone width.
 * @param {string} label accessible name
 * @param {HTMLElement} note the paragraph to show/hide
 * @return {HTMLButtonElement}
 */
function helpButton(label, note) {
  const button = el("button", "acct-help", "?");
  button.type = "button";
  button.setAttribute("aria-label", label);
  button.setAttribute("aria-expanded", "false");
  button.addEventListener("click", () => {
    const open = note.hidden;
    note.hidden = !open;
    button.setAttribute("aria-expanded", open ? "true" : "false");
  });
  return button;
}

/**
 * A labelled field wrapper with a "?" helper.
 * @param {string} labelText
 * @param {string} helpText
 * @param {string} [forId] id of the control the label points at
 * @return {{wrap: HTMLElement, note: HTMLElement}}
 */
function fieldShell(labelText, helpText, forId) {
  const wrap = el("div", "acct-field");
  const row = el("div", "acct-label-row");
  const label = el("label", "form-label", labelText);
  if (forId) label.htmlFor = forId;
  const note = el("p", "acct-help-text", helpText);
  note.hidden = true;
  row.append(label, helpButton(`What does ${labelText} do?`, note));
  wrap.append(row, note);
  return {wrap, note};
}

function checkGroup(id, name, options, labelText, helpText, hint) {
  const wrap = el("div", "acct-field");
  wrap.setAttribute("role", "group");
  wrap.setAttribute("aria-labelledby", id + "Label");
  const row = el("div", "acct-label-row");
  const legend = el("span", "form-label", labelText);
  legend.id = id + "Label";
  const note = el("p", "acct-help-text", helpText);
  note.hidden = true;
  row.append(legend, helpButton(`What does ${labelText} do?`, note));
  const list = el("div", "acct-checks");
  list.id = id;
  for (const [value, text] of options) {
    const label = el("label", "acct-check");
    const box = el("input");
    box.type = "checkbox";
    box.name = name;
    box.value = value;
    label.append(box, el("span", "", text));
    list.appendChild(label);
  }
  wrap.append(row, note, list, el("p", "acct-hint", hint));
  return wrap;
}

/**
 * Mount (or re-point) the panel.
 * @param {HTMLElement} container empty element to render into
 * @param {{groupId: string, isAdmin: boolean, selfUid?: string, members?: Array<{uid: string, fullName?: string}>}} options
 * @return {{update: function({groupId?: string, members?: Array}): void}|null}
 */
export function mountAccountingDownload(container, options) {
  if (!container) return null;
  if (container.__acctPanel && container.contains(container.__acctPanel.root)) {
    container.__acctPanel.update(options || {});
    return container.__acctPanel;
  }

  ensureStyles();
  const selfUid = (options && options.selfUid) || "";
  const isAdmin = !!(options && options.isAdmin) && !selfUid;
  let groupId = (options && options.groupId) || "";
  let members = Array.isArray(options && options.members) ? options.members : [];
  let cycles = [];
  let cyclesKey = "";
  let timer = null;
  let requestSeq = 0;
  let blocked = false;

  container.textContent = "";
  const root = el("div", "acct-panel");

  const grid = el("div", "acct-grid");

  // Dates
  const fromShell = fieldShell("From", "Only include records dated on or after this day. Leave empty for no start date.", "acctFrom");
  const fromInput = el("input", "form-input");
  fromInput.type = "date";
  fromInput.id = "acctFrom";
  fromShell.wrap.appendChild(fromInput);

  const toShell = fieldShell("To", "Only include records dated on or before this day. Leave empty for no end date.", "acctTo");
  const toInput = el("input", "form-input");
  toInput.type = "date";
  toInput.id = "acctTo";
  toShell.wrap.appendChild(toInput);

  // Cycle preset
  const cycleShell = fieldShell("Cycle", "Fills From and To with the dates of a share-out cycle of this group. "
    + "Change a date by hand and this goes back to Custom dates.", "acctCycle");
  const cycleSelect = el("select", "form-select");
  cycleSelect.id = "acctCycle";
  cycleShell.wrap.appendChild(cycleSelect);

  grid.append(fromShell.wrap, toShell.wrap, cycleShell.wrap);

  // Member (admin only)
  let uidSelect = null;
  if (isAdmin) {
    const uidShell = fieldShell("Member", "Choose one member to download only their records. "
      + "All members downloads the whole group.", "acctUid");
    uidSelect = el("select", "form-select");
    uidSelect.id = "acctUid";
    uidShell.wrap.appendChild(uidSelect);
    grid.appendChild(uidShell.wrap);
  }

  const typeGroup = checkGroup("acctType", "acctType", TYPE_OPTIONS, "Type",
    "Which kinds of record to include. Ticking a type keeps only the sheets for it. "
    + "Loans and Repayments go with Loan repayment. Payouts and Exits"
    + (isAdmin ? " and Members" : "") + " are included only when nothing is ticked.",
    "Nothing ticked means all types.");
  const statusGroup = checkGroup("acctStatus", "acctStatus", STATUS_OPTIONS, "Status",
    "Keeps contributions and repayments with the ticked approval status. It does not change the other sheets.",
    "Nothing ticked means all statuses.");
  grid.append(typeGroup, statusGroup);

  // Preview
  const preview = el("div", "acct-preview");
  preview.id = "acctPreview";
  preview.setAttribute("aria-live", "polite");
  const previewHelp = el("div", "acct-preview-help");

  // Error
  const errorBox = el("div", "alert alert-danger acct-error");
  errorBox.id = "acctError";
  errorBox.setAttribute("role", "alert");
  errorBox.hidden = true;

  // Buttons
  const actions = el("div", "acct-actions");
  const xlsxBtn = el("button", "btn btn-primary", "Download Excel");
  xlsxBtn.type = "button";
  xlsxBtn.id = "acctDownloadXlsx";
  const csvBtn = el("button", "btn btn-secondary", "Download CSV");
  csvBtn.type = "button";
  csvBtn.id = "acctDownloadCsv";
  actions.append(xlsxBtn, csvBtn);

  root.append(grid, preview, previewHelp, errorBox, actions);
  container.appendChild(root);

  // ── helpers ──────────────────────────────────────────────────────────────
  const checked = (name) => Array.from(root.querySelectorAll(`input[name="${name}"]:checked`)).map((box) => box.value);

  /** The filters as the server names them; empty ones are left out. */
  function filters() {
    const out = {groupId};
    if (fromInput.value) out.from = fromInput.value;
    if (toInput.value) out.to = toInput.value;
    if (selfUid) out.uid = selfUid;
    else if (isAdmin && uidSelect && uidSelect.value) out.uid = uidSelect.value;
    const types = checked("acctType");
    if (types.length) out.type = types.join(",");
    const statuses = checked("acctStatus");
    if (statuses.length) out.status = statuses.join(",");
    return out;
  }

  function setButtons() {
    const off = !groupId || blocked;
    xlsxBtn.disabled = off;
    csvBtn.disabled = off;
  }

  function setError(message) {
    errorBox.textContent = message || "";
    errorBox.hidden = !message;
    blocked = !!message;
    setButtons();
  }

  function setPreviewMessage(text) {
    preview.textContent = "";
    previewHelp.textContent = "";
    preview.appendChild(el("p", "", text));
  }

  function renderMembers() {
    if (!uidSelect) return;
    const keep = uidSelect.value;
    uidSelect.textContent = "";
    const all = el("option", "", "All members");
    all.value = "";
    uidSelect.appendChild(all);
    for (const member of members) {
      if (!member || !member.uid) continue;
      const option = el("option", "", member.fullName || "Unknown");
      option.value = member.uid;
      uidSelect.appendChild(option);
    }
    uidSelect.value = members.some((m) => m && m.uid === keep) ? keep : "";
  }

  function renderCycles(list) {
    const key = JSON.stringify(list);
    if (key === cyclesKey) return;
    cyclesKey = key;
    cycles = list;
    const keep = cycleSelect.value;
    cycleSelect.textContent = "";
    const custom = el("option", "", "Custom dates");
    custom.value = "";
    cycleSelect.appendChild(custom);
    list.forEach((cycle, index) => {
      const option = el("option", "", String(cycle.label || "Cycle"));
      option.value = String(index);
      cycleSelect.appendChild(option);
    });
    cycleSelect.value = keep !== "" && list[Number(keep)] ? keep : "";
  }

  function renderPreview(data) {
    preview.textContent = "";
    previewHelp.textContent = "";
    const sheets = Array.isArray(data && data.sheets) ? data.sheets : [];
    if (sheets.length === 0) {
      preview.appendChild(el("p", "", "Nothing will be included for these filters."));
      return;
    }
    // #acctPreview holds the sentence only; the "?" helpers sit just below it.
    const parts = sheets.map((sheet) => {
      const n = Number(sheet.rows) || 0;
      const name = String(sheet.name || "").toLowerCase();
      return `${n} ${n === 1 ? (SINGULAR[name] || name) : name}`;
    });
    preview.appendChild(el("p", "", parts.join(", ") + " will be included."));

    const note = el("p", "acct-help-text", "");
    note.hidden = true;
    let openFor = null;
    const row = el("div", "acct-count-help");
    for (const sheet of sheets) {
      const name = String(sheet.name || "");
      const item = el("span", "acct-count-item");
      item.appendChild(el("span", "", name));
      const button = el("button", "acct-help", "?");
      button.type = "button";
      button.setAttribute("aria-label", `What does the ${name} count show?`);
      button.setAttribute("aria-expanded", "false");
      button.addEventListener("click", () => {
        const same = openFor === button && !note.hidden;
        row.querySelectorAll(".acct-help").forEach((b) => b.setAttribute("aria-expanded", "false"));
        if (same) {
          note.hidden = true;
          openFor = null;
          return;
        }
        note.textContent = SHEET_HELP[name] || `Rows on the ${name} sheet, for the filters above.`;
        note.hidden = false;
        button.setAttribute("aria-expanded", "true");
        openFor = button;
      });
      item.appendChild(button);
      row.appendChild(item);
    }
    previewHelp.append(row, note);
  }

  async function refresh() {
    if (!container.isConnected) return;
    if (!groupId) {
      requestSeq += 1;
      setError("");
      setPreviewMessage("Select a group first.");
      return;
    }
    const seq = ++requestSeq;
    setPreviewMessage("Counting rows...");
    try {
      const data = await apiGet("exports.preview", filters());
      if (seq !== requestSeq) return; // a newer change replaced this request
      setError("");
      renderCycles(Array.isArray(data && data.cycles) ? data.cycles : []);
      renderPreview(data);
    } catch (error) {
      if (seq !== requestSeq) return;
      if (error instanceof ApiError && error.status === 401) {
        redirectToLogin();
        return;
      }
      const message = error instanceof ApiError && error.message
        ? error.message
        : "Could not check what will be included. Please try again.";
      setPreviewMessage("Nothing to show until the problem above is fixed.");
      setError(message);
    }
  }

  function schedule() {
    clearTimeout(timer);
    // Invalidate any request already in flight so its answer is ignored.
    requestSeq += 1;
    timer = setTimeout(refresh, DEBOUNCE_MS);
  }

  function download(format) {
    if (!groupId || blocked) return;
    downloadExport("exports.workbook", {...filters(), format});
  }

  // ── events ───────────────────────────────────────────────────────────────
  const dateChanged = () => {
    cycleSelect.value = "";
    schedule();
  };
  fromInput.addEventListener("change", dateChanged);
  toInput.addEventListener("change", dateChanged);
  cycleSelect.addEventListener("change", () => {
    const cycle = cycleSelect.value === "" ? null : cycles[Number(cycleSelect.value)];
    if (cycle) {
      fromInput.value = cycle.from || "";
      toInput.value = cycle.to || "";
    }
    schedule();
  });
  if (uidSelect) uidSelect.addEventListener("change", schedule);
  root.querySelectorAll('input[type="checkbox"]').forEach((box) => box.addEventListener("change", schedule));
  xlsxBtn.addEventListener("click", () => download("xlsx"));
  csvBtn.addEventListener("click", () => download("csv"));

  const panel = {
    root,
    /**
     * Point the panel at another group and/or a new member list.
     * @param {{groupId?: string, members?: Array}} next
     */
    update(next) {
      let changed = false;
      if (Array.isArray(next.members)) {
        members = next.members;
        renderMembers();
      }
      if (typeof next.groupId === "string" && next.groupId !== groupId) {
        groupId = next.groupId;
        // Another group: its members and cycles are not this group's.
        cyclesKey = "";
        renderCycles([]);
        fromInput.value = "";
        toInput.value = "";
        if (uidSelect) uidSelect.value = "";
        changed = true;
      }
      setButtons();
      if (changed || Array.isArray(next.members)) schedule();
    },
  };
  container.__acctPanel = panel;

  renderMembers();
  renderCycles([]);
  setButtons();
  refresh();
  return panel;
}
