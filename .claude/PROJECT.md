# Bank Nkhonde: map card (updated 2026-11-23)
WHAT: Village-banking (ROSCA) web platform: groups, members, seed money, monthly contributions, service fees, loans with interest and penalties, arrears, share-out cycles, reports.
STACK: PHP (front controller API + handlers) + MySQL via PDO; vanilla JS ES modules; plain HTML/CSS; Firebase Hosting for static files (GitHub Actions); Firebase files are legacy.
LIVE SYSTEM: yes   (details: see CLAUDE.md, never copied here). Live status unconfirmed (STATUS.md asks the owner).
RUN / TEST / LINT: run: `php -S 127.0.0.1:8000` in project root (STATUS.md; hits the configured DB, use test data only). test: none (CLAUDE.md: no test framework). lint: none (no package.json). pre-deploy: `deploy-check.sh` (contents not read).
CRITICAL AREAS:
- money (contributions, loans, interest, balances, penalties) -> api/lib/money.php, api/lib/penalty.php, api/handlers/payments.php, api/handlers/repayments.php, api/handlers/statement.php, api/handlers/exports.php, scripts/utils_financial.js, scripts/manage_payments_sql.js, scripts/loan_payments_sql.js, pages/manage_payments.html, pages/loan_payments.html
- quantities -> api/handlers/rules.php, scripts/manage_rules_sql.js, pages/manage_rules.html, pages/view_rules.html
- time (payouts = cycle share-out) -> api/handlers/cycle.php, api/handlers/lifecycle.php, api/handlers/reminders.php, scripts/cycle_shareout_sql.js, pages/cycle_shareout.html
- access (group membership and roles) -> api/lib/session.php, api/lib/membership.php, api/lib/password.php, api/handlers/auth.php, api/handlers/password_reset.php, api/handlers/groups.php, api/handlers/members.php, scripts/login_sql.js, scripts/registration_sql.js, pages/approve_registrations.html
- security -> api/index.php, api/lib/uploads.php, api/handlers/files.php, .htaccess, config.php
- data (member personal data) -> config/database.php, config/env.php, api/handlers/profile.php, scripts/settings_sql.js, DATABASE_DOCUMENTATION.md
- messages -> api/lib/mailer.php, api/handlers/messages.php, api/handlers/notifications.php, api/handlers/invitations.php, scripts/messages_sql.js, scripts/notifications-handler_sql.js, scripts/broadcast_notifications_sql.js, scripts/invitation_code_sql.js
- decision -> api/handlers/loans.php, api/handlers/repayments.php, api/handlers/payments.php (approve/reject flows), scripts/manage_loans_sql.js, pages/manage_loans.html, pages/manage_payments.html
- state -> api/handlers/cycle.php, api/handlers/lifecycle.php, api/handlers/dashboard.php, scripts/nav_sql.js, scripts/page-bootstrap.js, scripts/spa-router.js
- integrations (no payment gateway found; email SMTP, uploads) -> api/lib/mailer.php, api/lib/uploads.php, .github/workflows/firebase-hosting-merge.yml, .github/workflows/firebase-hosting-pull-request.yml
KEY FILES:
- api/index.php - action router (`?action=x.y` to ROUTES map to handlers)
- api/handlers/*.php - one file per domain (loans, payments, repayments, cycle, groups, members, rules, statement, exports, ...)
- api/lib/session.php - require_role($groupId, [roles]) server-side role gate
- api/lib/money.php - integer minor-unit money helpers, compute_loan_schedule (reduced balance)
- api/lib/penalty.php - penalty helpers
- api/lib/http.php - json_response / json_error envelope
- scripts/api.js - client API wrapper (apiGet/apiPost, downloadExport)
- scripts/nav_sql.js - shared nav shell (user top-nav and admin sidebar)
- config/database.php - PDO connection (getDbConnection); config/env.php loads .env
- .claude/SYSTEM_MAP.md - per-surface scout maps (deep, large: read by offset/grep only)
- .claude/BUILD_PLAN.md - open work and owner decisions
CONVENTIONS: Differs from RULES.md: DDL is applied directly to live MySQL with no offline .sql files; money only as integer minor units, never floats; no innerHTML with server strings (createElement + textContent); roles are member, admin, senior_admin, treasurer; no build step; Firebase files are legacy, do not build on them. Old repo agents (.claude/agents/*) are retired except live-verifier.md and doc-curator.md.
DEEPER MAPS: .claude/SYSTEM_MAP.md | .claude/BUILD_PLAN.md | .claude/agents/live-verifier.md | .claude/agents/doc-curator.md | .claude/skills/build-loop/SKILL.md
