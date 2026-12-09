# DATES_PLAN: dates on every money card and table (owner 2026-12-09)

Owner, with a screenshot of the member dashboard "Loans in the group" card: "Sections and tables like these are still
missing vital info like dates for example like how much money in the group someone can avail".

Rule: every money figure says WHEN it is true ("As of 9 Dec 2026, 14:05" or the period it covers); every money table
shows when each row happened or is due. A member sees how much they can ask for. Display only: dates and limits come
from the server, never client-side money maths. PATCH-sized per screen; server additions are read-only fields.

## L1 THE LEDGER BOOK identity (owner 2026-12-10; SUPERSEDES the D0 look below)
Owner: "This looks like a typical AI vibe created UI. Can we do things different. Everyone is making the same sort
of app design." Chosen: **The ledger book**, a treasurer's book made digital:
- Paper-white background.
- Ruled lines under rows.
- Ledger-style serif for figures and headings, with lining tabular figures.
- Blue-black ink for normal text, red ink for overdue and money owed.
- Status as small stamps: PAID / LATE / WAITING.
Owner: keep the landing-page clock graphic; "make a decision on the colors". Decided:
- Stamps carry the status colour: PAID green ink; LATE / OVERDUE / REFUSED red ink; WAITING ochre.
- Decorative chips (month labels, counts) become plain grey text, not pills.
- Money format unchanged (formatCurrency, decimals).
- Behaviour unchanged.

## D0 New look, done together with the dates (owner 2026-12-09)
Owner: the cards and fonts "are not modern", "they look very AI". Chosen: **Clean finance app**.
- Font Inter (replacing IBM Plex Sans in styles/design-system.css:11 and :140), with tabular figures for numbers.
- Figure card: small grey label on top, big bold figure, one grey line underneath (the date or detail).
- White cards, 12px corners, 1px border, no heavy shadow.
- Colour only for status (red = overdue). No accent colour on every tile, no tinted chips used as decoration.
- Do it once in the shared design system (one figure-card component), then point every page's cards at it.
- Keep the money format exactly as it is (formatCurrency, with decimals).

## D1 Loans in the group (member dashboard) - FIRST
- Money in the group: show payments.groupMoney `asOf` (payments.php:3581, already sent; renderer
  scripts/user_dashboard_sql.js:1114 ignores it) + "The group can lend up to MWK X now" (availableToLend).
- "You can ask for up to MWK X": the smaller of loans.eligibility `maxLoanAmount` (null = no cap) and groupMoney
  `availableToLend`, chosen SERVER-side (new read-only field), with the reason when not eligible.
- Still owed to the group (user_dashboard_sql.js:1134): "as of" stamp.
- Members' loans table (user_dashboard_sql.js:1170-1255): add "Last loan on" and "Due by" columns. Server:
  group_loan_transparency (loans.php:824, per-member output ~865-873) adds lastLoanOn + dueBy (earliest maturity
  of the member's open loans, same maturity rule as the dashboard "due" rule) and summary.asOf.
- "?" on every figure; rows per page default 10.

## D2 the rest (scout list 2026-12-09; fix the same way after D1)
- user_analytics: Contributed / Loan balance / Overdue cards (user_analytics_sql.js:351-361); breakdowns (:430-472).
- loan_payments: loans table has no borrowed-on column (loan_payments.html:308-317; loans.list).
- admin_dashboard: Money received (admin_dashboard.html:655), Cash left (admin_dashboard_sql.js:1951), Members who
  owe (:661-699), Active loans (:2060-2096), Money paid (:2028-2051), Waiting for you to approve (:2105-2130, no
  submitted-on), Overdue (:2145-2168). payments.accountingSummary (payments.php:3536-3548) needs asOf.
- manage_loans: stat cards (manage_loans.html:675-687), interest panel (manage_loans_sql.js:701-712), loans table
  (no last-paid / next due column; nextDueDate already selected loans.php:649).
- manage_payments: Money by type table (period not printed, manage_payments_sql.js:646-667); payments table has no
  Month / Paid on column on screen (export has them, :2120).
- financial_reports: Group money summary (financial_reports_sql.js:363-372) no as-of / period; member contributions
  and loan summary tables (:409-411).
