/**
 * reverse_entry_modal.js - the one "Reverse entry" modal (SIMPLIFY_PLAN C2b, owner 2026-12-11: reverse wrong
 * entries, chair and treasurer only).
 *
 *   openReverseEntryModal({ kind, memberName, what, preview, submit, onDone })
 *
 * Used by Payments (payments.reverse) and Loans (repayments.reverse). On open it asks the server for a preview
 * (the same request with preview: true, nothing kept): the amount that will be undone, any late fee undone with
 * it, and the date it was paid. A refusal (not the latest entry, your own entry, a shared-out cycle) is the
 * server's own sentence, and Confirm stays off. Nothing is worked out here.
 * Built with createElement + textContent only: every value is server data.
 */
import { formatCurrency } from "./utils_financial.js";
import { formatDateTime } from "./ui.js?v=20261231";

function el(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text != null) node.textContent = text;
  return node;
}

/**
 * @param {Object} o
 * @param {"payment"|"repayment"} o.kind
 * @param {string} o.memberName whose entry it is
 * @param {string} o.what       what the entry is on, e.g. "Seed money" or "Loan LN-0004"
 * @param {function(): Promise<Object>} o.preview  resolves to the server's `reversal` {amount, penaltyAmount, paidAt}; throws on refusal
 * @param {function(string): Promise<*>} o.submit  posts the reason; throws on refusal
 * @param {function(): void} [o.onDone] after a successful reversal (toast + reload belong to the caller)
 */
export function openReverseEntryModal(o) {
  const overlay = el("div", "modal-overlay active");
  overlay.id = "reverseEntryModal";
  const content = el("div", "modal-content");
  content.style.maxWidth = "460px";

  const header = el("div", "modal-header");
  const title = el("h2", "modal-title", "Reverse entry");
  const closeBtn = el("button", "modal-close", "×");
  closeBtn.type = "button";
  closeBtn.setAttribute("aria-label", "Close");
  header.append(title, closeBtn);

  const body = el("div", "modal-body");
  const facts = el("p", null, `${o.memberName || "Member"}: ${o.what || "entry"}`);
  facts.style.cssText = "margin: 0 0 var(--bn-space-3);";
  const undo = el("div", null, "Checking what will be undone...");
  undo.style.cssText = "margin-bottom: var(--bn-space-3);";
  const note = el("small", null,
    "The entry is kept in the history, marked reversed. The member's balance and standing go back to what they "
    + "were before it, and the reversal shows in Activity with your reason.");
  note.style.cssText = "display: block; color: var(--bn-gray); margin-bottom: var(--bn-space-3);";

  const reasonId = "reverseEntryReason";
  const reasonLabel = el("label", "form-label", "Reason (required)");
  reasonLabel.htmlFor = reasonId;
  const reasonInput = el("textarea", "form-input");
  reasonInput.id = reasonId;
  reasonInput.rows = 3;
  reasonInput.maxLength = 255;
  reasonInput.placeholder = "Why this entry was wrong";

  const error = el("p");
  error.setAttribute("role", "alert");
  error.style.cssText = "margin: var(--bn-space-2) 0 0; color: var(--bn-danger); font-size: var(--bn-text-sm);";

  body.append(facts, undo, note, reasonLabel, reasonInput, error);

  const footer = el("div", "modal-footer");
  const cancelBtn = el("button", "btn btn-ghost", "Cancel");
  cancelBtn.type = "button";
  const confirmBtn = el("button", "btn btn-danger", "Reverse");
  confirmBtn.type = "button";
  confirmBtn.disabled = true;
  footer.append(cancelBtn, confirmBtn);

  content.append(header, body, footer);
  overlay.appendChild(content);
  document.body.appendChild(overlay);

  const onEsc = (e) => { if (e.key === "Escape") close(); };
  function close() {
    overlay.remove();
    document.removeEventListener("keydown", onEsc);
  }
  closeBtn.addEventListener("click", close);
  cancelBtn.addEventListener("click", close);
  overlay.addEventListener("click", (e) => { if (e.target === overlay) close(); });
  document.addEventListener("keydown", onEsc);

  Promise.resolve()
    .then(() => o.preview())
    .then((r) => {
      undo.replaceChildren();
      const line = el("div");
      line.append(el("span", null, "Will be undone: "), el("strong", null, formatCurrency(r.amount)));
      undo.appendChild(line);
      if (r.penaltyAmount && r.penaltyAmount !== "0.00") {
        // A contribution's late fee is paid on top of it; a repayment's is inside its amount.
        undo.appendChild(el("div", null, o.kind === "payment"
          ? `Late fee paid with it, also undone: ${formatCurrency(r.penaltyAmount)}`
          : `Includes late fee: ${formatCurrency(r.penaltyAmount)}`));
      }
      if (r.paidAt) undo.appendChild(el("div", null, `Paid ${formatDateTime(r.paidAt)}`));
      confirmBtn.disabled = false;
      reasonInput.focus();
    })
    .catch((err) => {
      undo.replaceChildren();
      // The server's own sentence, e.g. "Only the latest repayment on a loan can be reversed; ..."
      error.textContent = (err && err.message) || "This entry cannot be reversed.";
    });

  confirmBtn.addEventListener("click", async () => {
    const reason = reasonInput.value.trim();
    error.textContent = "";
    if (reason.length < 3) { error.textContent = "Give a reason (at least 3 characters)."; reasonInput.focus(); return; }
    confirmBtn.disabled = true;
    cancelBtn.disabled = true;
    try {
      await o.submit(reason);
      close();
      if (typeof o.onDone === "function") o.onDone();
    } catch (err) {
      error.textContent = (err && err.message) || "The entry could not be reversed.";
      confirmBtn.disabled = false;
      cancelBtn.disabled = false;
    }
  });
}
