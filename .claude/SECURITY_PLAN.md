# Plan: admin password reset email + safe group bank details (2026-12-09)

Owner verbatim 2026-12-09: "Admins can also reset users password. Make sure there is full email reset options. Also make
sure the groups bank details can be edited by admin but are safe not just changing by single click but maybe entering
password again and verifying through email".

## OWNER DECISIONS 2026-12-09 (AskUserQuestion, BINDING)
- Admin reset = **email a reset link**. Admin clicks "Send password reset email" on a member's row; the member gets the
  same secure link as "Forgot password" and sets their own password. The admin never sees or sets it. The member is
  emailed "your password was changed" after ANY password change.
- Group bank details: **senior admin only** may change them. Admins and treasurer see them; members see them where
  they pay.
- Safety = **password + emailed code + alert**: the senior admin re-enters their password; a 6-digit code is emailed to
  their stored address and must be typed within 15 minutes before the change is saved; then every active member and
  admin is emailed "the group's bank details changed" (old vs new, account numbers masked to last 4) and it shows in
  Activity.

## Facts (grep 2026-12-09)
- Self-service reset exists: api/handlers/password_reset.php (request_password_reset ~64, perform_password_reset ~162;
  password_resets table: uid, tokenHash sha256, expiresAt +1h, requestedIp, usedAt; 15-min rate limit ~33; older tokens
  retired ~107; link = password_reset_base_url() . '/pages/reset_password.html?token='; mail via bn_email_render +
  send_mail; recipient = STORED users.email). Routes password.reset.request/perform (api/routes.php 57-58).
- profile.password = change_password (api/handlers/profile.php:317). No "password changed" email anywhere.
- Admin "add member" shows a one-time temp password (scripts/manage_members_new_sql.js ~511-560, page manage_members.html).
- No admin-triggered reset exists.
- Group bank details: NOTHING on the server. pages/settings.html ~620-668 + scripts/settings_sql.js ~67-72 is a MEMBER's
  personal bank form stub that saves nothing (toast "isn't available yet") - leave it alone (not this task).
- Write gate: api/routes.php BN_WRITE_GATE_EXEMPT (~209). Audit: payment_write_audit() api/handlers/payments.php:3829.
  verify_password() api/lib/password.php:16. Activity reads audit_logs (api/handlers/activity.php).
- Group settings live on pages/manage_rules.html (Rules > Group settings).

## TASKS
### A. Admin "send password reset email" + "password changed" notice (CRITICAL: access, messages) - builder-critical
A1 Refactor the issue-token-and-email part of request_password_reset into ONE helper used by both paths (no second
   token scheme). request_password_reset keeps its byte-identical generic response (no enumeration).
A2 NEW POST members.sendPasswordReset {groupId, uid}: require_role(groupId, admin/senior_admin/treasurer); target must be
   a member of THAT group (else 404); mail to the target's STORED email; same 15-min rate limit -> 429 with a plain
   message (caller is an authenticated admin, so no enumeration concern); response {sent:true, sentTo:"j***@gmail.com"}
   (masked). Audit row (who sent a reset to whom) so it shows in Activity. Exempt from the read-only write gate (account
   security, not group data). Never returns or logs the token.
A3 "Your password was changed" email after perform_password_reset AND change_password (and email-verify if it sets a
   password): plain text "If this was not you, use Forgot password on the login page or contact your group admin".
   A mail failure never blocks or reverts the change (log only).
A4 Client: manage_members (scripts/manage_members_new_sql.js) member row action "Send password reset email" -> confirm
   -> toast "Reset email sent to j***@gmail.com". Admin roles only (server re-checks).
A5 Tests tests/db/AdminPasswordResetTest.php: admin sends -> one password_resets row for the target, mail captured to the
   stored address, raw token not in DB; member caller 403; uid not in group 404; second send within 15 min 429; older
   token retired; password change sends the notice; request_password_reset response unchanged.

### B. Group bank details with password + emailed code (CRITICAL: money destination, access, migration) - db-builder (DDL) then builder-critical
B1 DDL (additive, TEST DB via tools/apply_launch_ddl.php, idempotent; record here and in BUILD_PLAN; LIVE needs it before
   deploy): table group_bank_details (groupId PK, bankName, accountName, accountNumber, branch, mobileMoneyProvider,
   mobileMoneyName, mobileMoneyNumber, notes VARCHAR(200), updatedBy, updatedAt) and table bank_detail_changes
   (changeId PK, groupId, requestedBy, oldJson, newJson, codeHash sha256, attempts TINYINT DEFAULT 0, expiresAt,
   confirmedAt NULL, cancelledAt NULL, createdAt).
B2 GET groups.bankDetails {groupId}: all four roles; returns the current details (full numbers - members need them to
   pay) + updatedAt + updatedByName; null when never set.
B3 POST groups.bankDetails.request {groupId, details, password}: senior_admin ONLY; verify_password against the caller's
   stored hash (wrong -> 403 plain message; 5 wrong tries in 15 min -> 429); validate fields (trimmed, lengths, account
   number digits/spaces/dashes only, at least bank account OR mobile money); cancel any pending change for the group;
   store pending with sha256 of a random_int 6-digit code, expiresAt +15 min; email the code to the CALLER's stored
   email. Response {changeId, sentTo masked, expiresAt}. Nothing applied yet.
B4 POST groups.bankDetails.confirm {groupId, changeId, code}: senior_admin, same uid as requestedBy; not expired/
   confirmed/cancelled; attempts < 5 (each wrong code +1, 5th wrong cancels); hash_equals; then in ONE transaction:
   upsert group_bank_details, mark confirmed, audit row (masked old/new). After commit: email every active member +
   admin "The group's bank details changed" (masked old vs new, who, when, "if you did not expect this contact your
   chair"). Mail failures logged only.
B5 Both B3/B4 are normal writes (refused on a read-only group). GET is open.
B6 Client: Rules > Group settings (pages/manage_rules.html + its script): a compact "Group bank account" block (current
   details, last changed by/when) + "Change" (senior admin only; others read-only) -> modal step 1 fields + "Your
   password" -> step 2 "Enter the 6-digit code we emailed to j***@..." -> saved. Members: the upload-payment modal on the
   member dashboard shows "Pay to: <bank> <account name> <number> / <mobile money>" read-only with a copy button.
B7 Tests tests/db/BankDetailsTest.php: member/admin/treasurer can read; only senior_admin can request (others 403);
   wrong password 403 + nothing stored; code emailed to the caller's stored address only; wrong code x5 cancels; expired
   code refused; other uid cannot confirm; success applies + audit row + notice mails to all active members; read-only
   group refuses request.

## S corrections (spec-check 2026-12-09, BINDING; pasted by the main session)
1. B3/B4: require_role checks role only, not status (session.php:156-164); exit (lifecycle.php:369) / suspend (members.php:734)
   keep role='senior_admin'. B3 and B4 also require members.status='active' for the caller; B4 re-checks at confirm.
2. B3 rate limit needs a store: add a failures table (e.g. bank_detail_pw_failures {id, groupId, uid, createdAt}) to the
   B1 DDL. B7 asserts "nothing applied" (not "nothing stored").
3. B4 concurrency: ONE guarded UPDATE attempts=attempts+1 WHERE attempts<5 AND confirmedAt IS NULL AND cancelledAt IS NULL
   AND expiresAt>NOW(); guarded confirm needing rowCount=1; read the CURRENT details FOR UPDATE at confirm time for "old"
   (not oldJson).
4. Activity reads audit_logs only for rules.update (activity.php:114-116, types :26). Add a GROUP-scope branch for the
   bank-details audit action and an OWN-scope branch for "password reset email sent" (forUid = al.entityId = target uid)
   so other members never see it.
5. A1/A2: existing limit is 3 per 15 min (password_reset.php:95), not 1 -> A5 test = 4th send 429. The shared helper
   RETURNS a status and never emits a response. Send failure or !mail_is_configured() -> an error to the admin, never
   sent:true (the public request path keeps its generic response).
6. A3: email_verify sets no password (email_verify.php:74-79) -> no notice there. change_password must also SELECT email
   (profile.php:337). Notices go to users.email, never members.email.
7. B6: until the LIVE DDL is applied GET groups.bankDetails fails -> the payment modal catches it and hides the block,
   never breaks the upload.
8. A2: add 'members.sendPasswordReset' to BN_WRITE_GATE_EXEMPT (routes.php:209).

## B1 DDL - applied to the TEST DB 2026-12-10 (tools/apply_launch_ddl.php: CREATED x3); database/schema.sql regenerated
LIVE DB (run before task B ships, in this order; additive, idempotent):
```sql
CREATE TABLE IF NOT EXISTS `group_bank_details` (
  `groupId` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `bankName` VARCHAR(100) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `accountName` VARCHAR(100) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `accountNumber` VARCHAR(40) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `branch` VARCHAR(100) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `mobileMoneyProvider` VARCHAR(50) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `mobileMoneyName` VARCHAR(100) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `mobileMoneyNumber` VARCHAR(20) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `notes` VARCHAR(200) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `updatedBy` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `updatedAt` DATETIME NOT NULL,
  PRIMARY KEY (`groupId`),
  KEY `idx_group_bank_details_updatedBy` (`updatedBy`),
  CONSTRAINT `fk_group_bank_details_groupId` FOREIGN KEY (`groupId`) REFERENCES `groups` (`groupId`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_group_bank_details_updatedBy` FOREIGN KEY (`updatedBy`) REFERENCES `users` (`uid`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bank_detail_changes` (
  `changeId` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `groupId` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `requestedBy` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `oldJson` JSON NULL,
  `newJson` JSON NOT NULL,
  `codeHash` CHAR(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `expiresAt` DATETIME NOT NULL,
  `confirmedAt` DATETIME NULL DEFAULT NULL,
  `cancelledAt` DATETIME NULL DEFAULT NULL,
  `createdAt` DATETIME NOT NULL,
  PRIMARY KEY (`changeId`),
  KEY `idx_bank_detail_changes_group_createdAt` (`groupId`,`createdAt`),
  KEY `idx_bank_detail_changes_requestedBy` (`requestedBy`),
  CONSTRAINT `fk_bank_detail_changes_groupId` FOREIGN KEY (`groupId`) REFERENCES `groups` (`groupId`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_bank_detail_changes_requestedBy` FOREIGN KEY (`requestedBy`) REFERENCES `users` (`uid`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bank_detail_pw_failures` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `groupId` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `uid` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `createdAt` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_bank_detail_pw_failures_uid_createdAt` (`uid`,`createdAt`),
  KEY `idx_bank_detail_pw_failures_groupId` (`groupId`),
  CONSTRAINT `fk_bank_detail_pw_failures_groupId` FOREIGN KEY (`groupId`) REFERENCES `groups` (`groupId`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_bank_detail_pw_failures_uid` FOREIGN KEY (`uid`) REFERENCES `users` (`uid`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```
Reverse: none (DROP TABLE is forbidden; empty tables change nothing).

LATER: no CSRF token (SameSite=Lax only, auth.php:146); no cap on code sends; plain sha256 of a 6-digit code; a typo in an
unverified email sends the link to a stranger.
