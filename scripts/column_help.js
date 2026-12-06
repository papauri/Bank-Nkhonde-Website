/**
 * column_help.js: puts the small "?" helper after a table column heading.
 *
 *   attachColumnHelp(tableOrSelector, { "Heading text": "What it counts, from where, for which period." })
 *
 * Keys are the heading's own text (trimmed, case-sensitive). Headings without a key are left alone
 * (self-explanatory columns). Safe to call again after a table is rebuilt: a heading that already
 * carries a helper is skipped. Presentation only: no data is read or changed.
 */
import { attachCardInfo, infoContent } from "./card_info.js";

export function attachColumnHelp(table, help) {
  const t = typeof table === "string" ? document.querySelector(table) : table;
  if (!t || !help) return;
  t.querySelectorAll("thead th").forEach((th) => {
    if (th.querySelector("[data-info-label]")) return;
    const label = th.textContent.trim();
    const text = help[label];
    if (!text) return;
    const span = document.createElement("span");
    span.setAttribute("data-info-label", "");
    span.textContent = label;
    th.textContent = "";
    th.appendChild(span);
    attachCardInfo(th, {
      label: `About ${label}`,
      content: infoContent({ title: label, description: text }),
    });
  });
}
