/**
 * waive_fee_modal.js - the one "Waive late fee" modal (owner 2026-12-11: "have admins be able to easily waive fees").
 *
 *   openWaiveFeeModal({ memberName, what, outstanding, submit, onDone })
 *
 * Used by Loans (repayments.waive) and Payments (payments.waivePenalty). The amount box is prefilled with the whole
 * outstanding fee (the server's own string); the admin may type a smaller amount, and must give a reason. Nothing is
 * worked out here: the plain amount text and the reason go to `submit(amount, reason)`, and the server decides (it
 * refuses more than is owed, zero, or a short reason, and its sentence is shown in the modal).
 * Built with createElement + textContent only: every value is server data.
 */
import { formatCurrency } from "./utils_financial.js";
import { attachAmountInput } from "./amount_input.js?v=20261213";
import { attachCardInfo, infoContent } from "./card_info.js";

function el(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text != null) node.textContent = text;
  return node;
}

/**
 * @param {Object} o
 * @param {string} o.memberName  whose fee it is
 * @param {string} o.what        what the fee is on, e.g. "Loan LN-0004" or "Seed money"
 * @param {string} o.outstanding the server's outstanding late fee, a bare decimal string ("30000.00")
 * @param {function(?string, string): Promise<*>} o.submit  posts (amount plain text, or null = the whole fee, reason); throws on refusal
 * @param {function(): void} [o.onDone] after a successful waiver (toast + reload belong to the caller)
 */
export function openWaiveFeeModal(o) {
  const overlay = el("div", "modal-overlay active");
  overlay.id = "waiveFeeModal";
  const content = el("div", "modal-content");
  content.style.maxWidth = "460px";

  const header = el("div", "modal-header");
  const title = el("h2", "modal-title", "Waive late fee");
  const closeBtn = el("button", "modal-close", "×");
  closeBtn.type = "button";
  closeBtn.setAttribute("aria-label", "Close");
  header.append(title, closeBtn);

  const body = el("div", "modal-body");
  const facts = el("p");
  facts.style.cssText = "margin: 0 0 var(--bn-space-3);";
  facts.textContent = `${o.memberName || "Member"}: ${o.what || "late fee"}`;
  body.appendChild(facts);

  const owedLine = el("div");
  owedLine.style.cssText = "display: flex; align-items: center; gap: var(--bn-space-2); margin-bottom: var(--bn-space-3);";
  const owedLabel = el("span", null, "Late fee owed today:");
  owedLabel.setAttribute("data-info-label", "");
  const owedValue = el("strong", null, formatCurrency(o.outstanding));
  owedLine.append(owedLabel, owedValue);
  attachCardInfo(owedLine, {
    label: "About Late fee owed today",
    content: infoContent({
      title: "Late fee owed today",
      description: "The late fee still unpaid on this item today, from the group's late-fee rule, after any fee "
        + "already paid or waived. Waiving part of it leaves the rest owed.",
    }),
  });
  body.appendChild(owedLine);

  const amountId = "waiveFeeAmount";
  const amountLabel = el("label", "form-label", "Amount to waive");
  amountLabel.htmlFor = amountId;
  const amountInput = el("input", "form-input");
  amountInput.id = amountId;
  amountInput.type = "text";
  const amount = attachAmountInput(amountInput);
  amount.setValue(String(o.outstanding));
  const fullText = amount.plain();   // left as filled in = "the whole fee as it stands when saved" (fees grow daily)
  const amountHint = el("small", null, "The whole fee is filled in. Type a smaller amount to waive only part of it.");
  amountHint.style.cssText = "display: block; color: var(--bn-gray); margin-bottom: var(--bn-space-3);";

  const reasonId = "waiveFeeReason";
  const reasonLabel = el("label", "form-label", "Reason (required)");
  reasonLabel.htmlFor = reasonId;
  const reasonInput = el("textarea", "form-input");
  reasonInput.id = reasonId;
  reasonInput.rows = 3;
  reasonInput.maxLength = 255;
  reasonInput.placeholder = "Why the group is waiving this fee";

  const error = el("p");
  error.setAttribute("role", "alert");
  error.style.cssText = "margin: var(--bn-space-2) 0 0; color: var(--bn-danger); font-size: var(--bn-text-sm);";

  body.append(amountLabel, amountInput, amountHint, reasonLabel, reasonInput, error);

  const footer = el("div", "modal-footer");
  const cancelBtn = el("button", "btn btn-ghost", "Cancel");
  cancelBtn.type = "button";
  const confirmBtn = el("button", "btn btn-primary", "Waive fee");
  confirmBtn.type = "button";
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

  confirmBtn.addEventListener("click", async () => {
    const amountText = amount.plain();
    const reason = reasonInput.value.trim();
    error.textContent = "";
    if (amountText === "") { error.textContent = "Enter the amount to waive."; amountInput.focus(); return; }
    if (reason.length < 3) { error.textContent = "Give a reason (at least 3 characters)."; reasonInput.focus(); return; }
    confirmBtn.disabled = true;
    cancelBtn.disabled = true;
    try {
      await o.submit(amountText === fullText ? null : amountText, reason);
      close();
      if (typeof o.onDone === "function") o.onDone();
    } catch (err) {
      // The server's own sentence, e.g. "You can waive at most 30000.00."
      error.textContent = (err && err.message) || "The fee could not be waived.";
      confirmBtn.disabled = false;
      cancelBtn.disabled = false;
    }
  });

  reasonInput.focus();
}
