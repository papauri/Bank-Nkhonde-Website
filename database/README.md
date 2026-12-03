# database/

`schema.sql` is the owner-approved launch snapshot (2026-12-03): structure only, no rows, for a fresh production
database. It is the one exception to the "no .sql files" rule in `CLAUDE.md`. Regenerate it from the test DB with
`php tools/dump_schema.php` (read-only, refuses any DB other than the test DB).

## Server requirements (check before step 1)
- PHP 8.1 or newer (tested on 8.3) with pdo_mysql, openssl, fileinfo and mbstring. In cPanel: "Select PHP Version".
- MySQL 8.0 / MariaDB 10.4 or newer (utf8mb4_unicode_ci).
- Apache 2.4 with mod_rewrite and `AllowOverride All` for the site folder. Without the override Apache ignores the
  `.htaccess` files: `.env` and `tools/`, `tests/`, `database/` are no longer denied, and the uploads guards fail.
- PHP must be able to write to `uploads/proofs/`, `uploads/logos/` and `uploads/avatars/` (cPanel: 755 folders
  owned by the account user is normal).

## Launch steps

1. In cPanel, create an EMPTY MySQL database and a user with rights on it.
2. In phpMyAdmin, select that database and import `schema.sql`. It uses plain `CREATE TABLE`, so it fails loudly on a
   database that already has these tables: never import it into one that does.
3. On the server, create `.env` from `.env.example`: the new DB credentials (on cPanel `DB_HOST` is usually
   `localhost`), `APP_ENV=PROD`, `APP_BASE_URL`
   (the site's public URL), every `SMTP_*` key (`SMTP_SECURE=ssl`, port 465), and `OWNER_NOTIFY_EMAIL` / `TRIAL_DAYS`
   if wanted. Leave the `LICENCE_*` keys blank until the MSP control panel side is ready
   (`.claude/SPEC_panel-per-group-subscriptions.md`). Without working SMTP, sign-up still works but no verification, reset or invitation email goes out.
4. On the dev machine, create `.claude/LIVE_TARGETS` (it does not exist yet) and add the prod DB name to it, so the
   test guard and tools refuse it.
5. Register the first platform admin in the app as a normal user, then run this ON THE SERVER (cPanel Terminal, in
   the site folder, where `.env` already points at prod; do not repoint the dev machine's `.env`):
   `php tools/make_platform_admin.php --email=<address> --i-know-this-is-prod`
   It only flags an existing account: `Rows affected: 0` means that email has not registered yet.
6. Never run `php tests/run.php`, `tools/dump_schema.php` or `tools/apply_launch_ddl.php` against prod; the only tool
   meant for prod is step 5's. Their DB guard refuses any DB other than the test DB `p601229_bank_nkhonde_website`,
   and the test guard also refuses anything listed in `.claude/LIVE_TARGETS`.
