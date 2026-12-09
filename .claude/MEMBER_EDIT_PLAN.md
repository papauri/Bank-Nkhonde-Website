# MEMBER_EDIT_PLAN: editing member details (owner 2026-12-09)

Owner: "How come there is no option to edit a members details like email. Not the stuff that doesnt require changing
but contact info for example. Admin should be able to do all edits and members only what they need, like contact
details".

## What exists today (checked 2026-12-09)
- Admin: Manage members > row "Edit" (scripts/manage_members_new_sql.js:417 -> openEditMemberModal :579). It can
  change name, phone and WhatsApp (members.update, api/handlers/members.php:402, whitelist :421; roles admin,
  senior_admin and treasurer), plus role and status. KYC is shown via buildKycDetails.
- Member: Settings (scripts/settings_sql.js:201) can change phone, WhatsApp, address, nationality and occupation
  (profile.update, api/handlers/profile.php:131).
- Email: nobody can change it. It is deliberately excluded (profile.php:127, :213) because it is the login and the
  address password resets go to.

## Owner decisions 2026-12-09 (AskUserQuestion, binding)
1. Admin changes a member's email: **the change happens at once, and both the old and the new address get an alert.**
2. A member changes their own email: **yes, with password + confirm link.**
   - They re-enter their password.
   - A confirm link goes to the NEW address; the change happens only when it is clicked.
   - The OLD address gets an alert.
   - Phone, WhatsApp and address stay freely editable, as today.
3. Admin can edit **all personal details**:
   - Name, phone, WhatsApp, email, address, occupation, nationality.
   - Date of birth, ID number, next of kin, guarantor and emergency contacts.
   - Money, role and join date are NOT in this form. Role and status keep their own controls.
   - Every admin edit shows in Activity, and the member gets a short notice.

## Tasks (CRITICAL: auth + people's data + outbound mail; spec-check before building)
- E1 Admin email change. Server checks:
  - require_role admin / senior_admin.
  - The target is a member of this group.
  - Valid format; unique in users (409).
  - Proposed guard (spec-check to confirm): refuse when the target is an admin or senior admin anywhere, or belongs to
    another group. This stops one group's admin taking over an account used elsewhere.
  - In one transaction: update users.email, cancel the target's open password-reset tokens, write an Activity/audit row.
  - Then send an alert to the OLD and the NEW address, through the project SMTP only.
  - A send failure is reported, never hidden.
- E2 Member's own email change.
  - profile.changeEmail {currentPassword, newEmail}: check the password; failures limited like profile.password.
  - Store a pending request: new table (additive DDL, TEST DB first, recorded for live) with a hashed token and a 24h
    expiry. Mail the confirm link to the new address, and send the old address an alert.
  - Limit: 3 per 15 minutes.
  - profile.confirmEmail {token}: single use, guarded UPDATE, the address must still be unique.
- E3 Admin edits all personal details.
  - Extend members.update to the KYC and contact fields where they are stored (find the columns; the KYC keys already
    pass through member_update_contacts_core).
  - Audit row with the changed field NAMES (not values), and a short notice to the member.
  - Client: Manage members Edit modal turns those fields from read-only into editable, and adds an Email field with a
    note saying the member gets an alert.
- E4 Member Settings: an "Email" row with a "Change email" button (password + new address -> "check your new inbox"),
  and a verify page for the link (reuse the pages/verify_email.html pattern).
- Tests: tests/db/MemberEditTest.php (gates, uniqueness, token expiry/reuse, alerts in the mail double, audit rows);
  browser check in tests/browser.

LIVE DB: the E2 pending-request table must exist before deploy. Applied to the TEST DB 2026-12-09 by
`php tools/apply_launch_ddl.php` ("email_change_requests: CREATED"); database/schema.sql regenerated. Run this
exact statement on the live DB before deploying E1-E4 (additive, idempotent; reverse: none, DROP is forbidden):

    CREATE TABLE IF NOT EXISTS `email_change_requests` ( `requestId` INT UNSIGNED NOT NULL AUTO_INCREMENT, `uid` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL, `oldEmail` VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL, `newEmail` VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL, `tokenHash` CHAR(64) COLLATE utf8mb4_unicode_ci NOT NULL, `expiresAt` DATETIME NOT NULL, `usedAt` DATETIME NULL DEFAULT NULL, `requestedIp` VARCHAR(45) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL, `createdAt` DATETIME NOT NULL, PRIMARY KEY (`requestId`), UNIQUE KEY `uq_email_change_requests_tokenHash` (`tokenHash`), KEY `idx_email_change_requests_uid_createdAt` (`uid`,`createdAt`), CONSTRAINT `fk_email_change_requests_uid` FOREIGN KEY (`uid`) REFERENCES `users` (`uid`) ON DELETE CASCADE ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

Builder decisions (2026-12-09): a wrong password on profile.changeEmail is stored as a spent row (random tokenHash,
usedAt = createdAt) so it counts toward the 3-per-15-minutes limit and can never be confirmed. members.changeEmail
is behind the read-only gate (group data); profile.changeEmail/confirmEmail are exempt through profile.*.
profile.confirmEmail needs no session (like email.verify.confirm), sets emailVerified = 1 and ends every session
(passwordChangedAt); an admin change ends the member's sessions too but leaves emailVerified as it was. A changed
email refuses: no mail set up (503) before anything changes; an alert that fails after an admin change is a 502 that
says the address WAS changed. members.update now also writes fullName/phone/WhatsApp to `users` (Settings reads
users.* and would otherwise write the old values back over the admin's edit).

## S corrections (spec-check 2026-12-09, BINDING for the builder)
1. Fields:
   - Only on `users` (schema.sql:706-730): email, dateOfBirth (datetime), address, nationality, occupation,
     guarantorName/Phone/Relationship/Address, collateralDescription, idType, idNumber, nextOfKinName/Phone/Relationship.
   - fullName, phone and whatsappNumber are on BOTH `members` (per group) and `users`.
   - There is no emergency-contact column: treat it as next of kin, and add no DDL for it.
   - Admin members.list (members.php:33-42 and the fallback at :52-57) does not return address, nationality,
     occupation or dateOfBirth: add those four to both selects.
2. E1 and E2-confirm do all of this in ONE transaction:
   - users.email.
   - `members.email` for every group the user is in (NOT NULL; reminders mail it).
   - `group_admins.email`.
   - Clear users.emailVerifyTokenHash and emailVerifyExpiresAt, because an old link would verify the new address
     (email_verify.php:74-80).
   - Retire the user's open password_resets rows and their other pending email_change_requests rows.
3. NEVER add email to member_update_contacts_core. sheet.php:948 calls it directly, so an email change through it
   would skip the guard and the alerts. Email changes go through their own endpoints.
4. Store the email lowercased (auth.php:92). uq_users_email exists: catch duplicate-key error 1062 and return 409.
5. Guard for E1: refuse when the target is admin, senior_admin or treasurer in ANY group, has isPlatformAdmin=1, or
   belongs to any other group. Otherwise an admin could change the address and then use members.sendPasswordReset to
   take the account over.
6. Login does not check emailVerified. The session email goes stale (auth.php:116; invitations.php:301 reads it).
   Set users.passwordChangedAt=NOW() (this ends other sessions) or refresh the session email of the acting user.
7. profile.password has no wrong-password limit to copy. E2 limits by counting its own rows in email_change_requests
   (3 per 15 min, like password_reset.php:111-118), and counts wrong-password tries the same way (store failed
   attempts as rows with usedAt NULL and tokenHash of a random value, or a small counter: builder chooses, documents it).
8. Invitations use the column `invitedEmail`, not `email` (:273). A pending invitation is not changed.
9. audit_logs.groupId is NOT NULL with a foreign key. E2 writes one row per group the user is in, or none.
10. E3 must relax the hasMemberField 422 (members.php:420-431) so a body with only users-table fields is accepted.
    Activity needs new branches (activity.php:115-123).
11. E2 DDL (TEST DB first via the project's DDL tool; record it here for live):
    CREATE TABLE IF NOT EXISTS email_change_requests (requestId int unsigned NOT NULL AUTO_INCREMENT, uid varchar(128)
    NOT NULL, oldEmail varchar(255) NOT NULL, newEmail varchar(255) NOT NULL, tokenHash char(64) NOT NULL, expiresAt
    datetime NOT NULL, usedAt datetime DEFAULT NULL, requestedIp varchar(45) DEFAULT NULL, createdAt datetime NOT NULL,
    PRIMARY KEY (requestId), UNIQUE KEY uq_email_change_requests_tokenHash (tokenHash), KEY
    idx_email_change_requests_uid_createdAt (uid,createdAt), CONSTRAINT fk_email_change_requests_uid FOREIGN KEY (uid)
    REFERENCES users(uid) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    On confirm, swap only `WHERE uid=? AND email=oldEmail`.
