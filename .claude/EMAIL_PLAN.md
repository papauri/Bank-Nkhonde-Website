# Plan: email confirmation, email invites, branded mail, group logo, avatars (2026-12-03)
GOAL: Owner 2026-12-03 (verbatim): "remove any legacy logic like confirmation codes and replace with things like email
confirmation with a proper logo in email or the group's logo and have users avatar if they want". FEATURE (owner's
words). New users confirm their email by link; invites go out by email with a link that also works for people with no
account; every mail is branded; groups can upload a logo; users can optionally upload an avatar.

## Findings (from the code)
- "Confirmation codes": no page has an input where anyone TYPES a code (grep of pages/*.html, scripts/*_sql.js). The
  legacy pieces are:
  - Wizard "Join code" box + "Copy code": `pages/admin_registration.html:1368`, `pages/admin_registration.html:1396-1418`,
    `scripts/registration_sql.js:523-551` (codes.create, shows the raw 8-char code).
  - Accept page redeems `?code=` only when signed in (`scripts/accept_invitation_sql.js:26-48`): useless to a newcomer.
  - Firebase "approval code" model survives as labels + stubs: nav "Approve Registrations" (`scripts/nav_sql.js:87`),
    "Pending/Approved Registrations" (`pages/approve_registrations.html:6-60`), dead toasts
    (`scripts/approve_registrations_sql.js:351-364`).
  - Email invites (`api/handlers/invitations.php:79-112`) send NO mail, carry no token, and respond has no UI caller.
- Kept: codes.* routes/table (tests + redeem gate) and a copyable group LINK. Left alone: `scripts/invitation_code_sql.js`
  (unloaded; delete needs sign-off) and the members.add temp password (`api/handlers/members.php:547`, not a code).
- Avatar today: the upload goes through files.upload, which needs a groupId and accepts PDF
  (`api/handlers/files.php:40-48`), then profile.update. The sidebar shows the image; the top bar shows initials only
  (`scripts/nav_sql.js:599-608`). J11's sidebar question is already owner-settled (`.claude/BUILD_PLAN.md:438`).

## Design decisions (main-session assumptions, recorded)
- Tokens copy `api/handlers/password_reset.php:97-221`: random_bytes(32), only sha256 stored, single use (guarded
  UPDATE, rowCount 1), one generic error, recipient always from the DB, never the body.
- Additive columns, no new table: users.emailVerifyTokenHash CHAR(64) NULL, users.emailVerifyExpiresAt DATETIME NULL,
  users.emailVerifySentAt DATETIME NULL; invitations.tokenHash CHAR(64) NULL, invitations.tokenExpiresAt DATETIME NULL,
  invitations.sentAt DATETIME NULL; groups.logoUrl VARCHAR(512) NULL. Verify link 24 h, invite link 14 days.
- "Mail configured" = smtp_config() does not throw AND APP_BASE_URL set. Not configured: no verify mail, every gate
  skipped, session says emailVerificationRequired=false. Prod can never be locked out.
- Soft gate: nav banner + Resend. ONE hard gate: groups.create answers 403 for an unverified user when mail is
  configured (the 12 unverified test-DB users are blocked only from a NEW group).
- Wizard: register + login, then a "Check your email" panel in the SAME tab with the form in memory. The link verifies
  on any device; "I have confirmed it" re-reads session, then creates the group. A closed tab is covered because the
  wizard skips the account step for a signed-in user (login sends group-less users there, `scripts/login_sql.js:177-179`).
  Abuse stays low: one trial per chair (D5) plus a confirmed email. Nothing is stored server-side.
- Accept page: `?invite=` + no account -> a PRE-VERIFIED account, then join; `?invite=` + an account -> inline sign-in,
  email must match; `?code=` + no account -> an UNVERIFIED account + verify mail. Every join keeps group_is_writable
  (402) + the member cap. `?token=` stays an alias of `?code=`.
- Write gate: ONE new exempt entry 'email.verify.*'. invitations.accept and groups.logo are gated; profile.avatar is
  covered by 'profile.*'.
- Template (NEW api/lib/email_template.php):
  - table layout, inline styles; solid navy header (#0A1628 = --bn-primary) with the text wordmark "Bank Nkhonde";
    one gold button (#C9A227);
  - group logo `<img>` only when logoUrl is set: ORIGIN of APP_BASE_URL + stored path (already includes APP_BASE_PATH),
    alt = group name, no data URIs, no CID; all values escaped; plain-text alternative always returned.
- Images: logos png/jpg (webp fails in classic Outlook), avatars png/jpg/webp; 1 MB cap; finfo + getimagesize; NEW
  public no-exec folders uploads/logos/ and uploads/avatars/ with the `uploads/proofs/.htaccess` rules.
- Limits: verify resend 1 per 2 min; invites 30/group/hour; one pending invite per (group, email), a repeat resends.
- No real mail in ANY proof: `.env` has SMTP set, so every php -S proof runs through a mail sink (T2b). CLI tests use the
  `tests/bootstrap.php:73-86` double. Raw tokens for UI proofs come from the sink outbox files.

## DONE WHEN
(Ticked 2026-12-11 on evidence: full_pass 177 steps 0 fail incl. sign-up verify mail + link, invite link create/sign-in, password reset, logo upload/remove, avatar; MailerHeaderTest; php tests/run.php 380/0.)
- [x] No page shows or asks for a join CODE; wizard and Invite page offer a copyable group LINK.
- [x] A new signup gets one branded verify mail; the link verifies once and expires after 24 h.
- [x] groups.create refuses an unverified user only when mail is configured; the wizard completes in both modes.
- [x] An email invite sends a branded mail; its link lets a non-registered person create a verified account and join,
      and an existing user sign in and join; a lapsed group still answers 402.
- [x] admin/senior_admin upload and remove a group logo (png/jpg, max 1 MB); it shows in the nav and in group mails.
- [x] Users optionally upload/remove an avatar without needing a group; sidebar + top bar show it, initials otherwise.
- [x] Mailer: RFC 2047 subject and names, subject cap, control characters stripped.
- [x] `php tests/run.php` passes in full (more than 74); every HTML mail rendered and screenshotted; no real mail sent.


## T0 spec-check corrections (2026-12-03). BINDING; they override the plan where they differ
1. groups.logo gate = admin | senior_admin | treasurer (project rule, api/lib/session.php:116-121).
2. Lockout guard: NEW platform.verifyUser (platform admin marks a user's email verified; exempt under platform.*).
   email.verify.resend returns mailSent so the page can say the mail did not go.
3. T12's "SMTP blank" mode: loadEnv putenv()s every .env line (config/env.php:42), so an env override cannot blank it.
   The sink (tests/browser/mail_sink.php) does require_once config/env.php, THEN blanks SMTP_HOST when
   BN_SINK_NO_SMTP=1.
4. T7 invite email match: compare against users.email read by the session uid, case-insensitively (never
   $_SESSION['email']). The session start copies api/handlers/auth.php:91-94 (incl. session_regenerate_id) and runs
   only AFTER commit.
5. T1 indexes: name them (idx_users_emailVerifyTokenHash, idx_invitations_tokenHash) and guard by INDEX_NAME in
   INFORMATION_SCHEMA.STATISTICS, not by the NON_UNIQUE=0 lookup.
6. T10 store_image_upload keeps is_uploaded_file + move_uploaded_file, and checks Content-Length (1 MB) BEFORE
   require_role, as api/handlers/files.php:33-37 does.
7. (main session) Account-squat fix:
   - additive users.passwordChangedAt DATETIME NULL (T1)
   - login + accept store $_SESSION['authAt'] = time()
   - current_user() (api/lib/session.php) rejects a session whose authAt is earlier than passwordChangedAt
   - password.reset.perform and profile.password set passwordChangedAt = NOW()
   - email.verify.confirm and invite-accept of a NOT-yet-verified account also set passwordChangedAt = NOW(), so a
     squatter's earlier session dies the moment the real owner proves the address
   - a test proves an old session is refused after a reset
8. LATER: invitations.preview has no rate limit (8-hex codes); add a per-IP throttle after launch.

## TASKS
"After commit": wait until the other builder's uncommitted work is committed (cycle.php, repayments.php, lifecycle.php,
config.php, `tools/apply_launch_ddl.php`, `pages/admin_registration.html`, `scripts/registration_sql.js`,
`tests/db/ExitCycleTest.php`, `tests/lib/scenario.php`, `pages/cycle_shareout.html`); re-grep line numbers after it.
One `--db` run at a time (shared ledger). "par" = may run in parallel with the named task; file sets disjoint.
SINK = php -d auto_prepend_file=tests/browser/mail_sink.php -S 127.0.0.1:8000 (test DB). Every UI proof first runs
`curl -I http://127.0.0.1:8000/api/index.php?action=session` and aborts unless it shows X-BN-Mail-Sink: 1.

| # | What | Risk | Owner | Depends |
|---|------|------|-------|---------|
| T0 | Spec-check this plan (auth + migration build) | CRITICAL | spec-check | none |
| T1 | Additive DDL: 7 columns + 2 indexes, test DB only | CRITICAL data | db-builder | T0, after commit |
| T2 | Mailer header fixes + mail_is_configured + template | CRITICAL messages | builder-critical | T0; par T1 |
| T2b | Mail sink + browser harness into tests/browser/ | CRITICAL messages | builder-critical | T2 |
| T3 | Rewire the 3 existing send_mail callers to the template | CRITICAL messages | builder-critical | T1, T2b |
| T4 | Verification server: register mail, confirm, resend, session flags | CRITICAL access | builder-critical | T3 |
| T5 | Hard gate on groups.create + fixtures + SignupTest | CRITICAL access | builder-critical | T4 |
| T6 | invitations.create sends a tokened invite mail | CRITICAL messages | builder-critical | T5 |
| T7 | invitations.preview + invitations.accept | CRITICAL access | builder-critical | T6 |
| T8 | Verify page (NEW) | CRITICAL access | ui-builder | T4; par T5 |
| T9 | Accept page rebuilt on preview/accept | CRITICAL access | ui-builder | T7 |
| T10 | Logo server: validator, logos folder, groups.logo, logoUrl | CRITICAL security | builder-critical | T7; par T9 |
| T11 | Avatar server: profile.avatar, avatars folder, prefix check | CRITICAL security | builder-critical | T10 |
| T12 | Wizard: signed-in skip, check-email panel, link-only invite | CRITICAL access | ui-builder | T5, after commit; par T11 |
| T13 | Nav: banner, top-bar avatar, group logo, avatar upload, label | CRITICAL people's data | ui-builder | T4, T10, T11 |
| T14 | Logo UI (rules governance tab) + avatar UI (settings, profile) | CRITICAL security | ui-builder | T13 |
| T15 | Invite Members page: drop approval legacy, link card, mail status | CRITICAL messages | ui-builder | T6; par T14 |
| T16 | Render every mail + headless screenshots | NORMAL | builder | T3-T11 |
| T17 | Password reset page (forgot-password is BROKEN today: the link targets /reset_password.html, which does not exist; `api/handlers/password_reset.php:128`, `scripts/login_sql.js:256`) | CRITICAL access | ui-builder (+ builder-critical if the server link changes) | T3 |

**T0 spec-check.** Check the Design decisions against `api/handlers/password_reset.php:97-221`,
`api/handlers/auth.php:13-100`, `api/handlers/invitations.php:79-474` and `api/routes.php:160-215`. DONE WHEN: a PASS
or a BLOCKERS list.
**T1 DDL.** `tools/apply_launch_ddl.php:45-80` ($columns): the 7 columns. Non-unique KEYs on invitations.tokenHash and
users.emailVerifyTokenHash, guarded by INFORMATION_SCHEMA like `tools/apply_launch_ddl.php:108-145`; extend the proof
block. TEST DB only. DONE WHEN: `php tools/apply_launch_ddl.php` -> exit 0, 7 columns ADDED; a 2nd run says already present.
**T2 mailer + template.** `api/lib/mailer.php:51-63`: pure helpers mail_header_clean (strip \x00-\x1F, \x7F),
mail_header_encode (RFC 2047 =?UTF-8?B?..?= only for non-ASCII), mail_subject_cap (150, mb-safe); used at
`api/lib/mailer.php:124-130` and `api/lib/mailer.php:188-198` (Subject, To and From names). Add mail_is_configured().
NEW api/lib/email_template.php (bn_app_origin, bn_absolute_url, bn_email_render([heading, greetingName, paragraphs,
button, groupName, groupLogoUrl, footer]) -> ['text','html']), required in `api/routes.php:13-41`. NEW
tests/unit/MailerHeaderTest.php, NEW tests/unit/EmailTemplateTest.php (escaping; img only with a logo, absolute src,
alt, no "data:"; text has the link). DONE WHEN: `php tests/run.php --unit` -> both new files run, 0 failed.
**T2b sink.** NEW tests/browser/mail_sink.php: defines send_mail first (mailer.php skips its own, like the bootstrap
double), writes each mail as JSON to tests/out/outbox/, sends header X-BN-Mail-Sink: 1. The browser pass already lives at tests/browser/onboarding.mjs (with self-cleanup tests/browser/cleanup_rows.php); extend it or add sibling scripts. `.gitignore:70-72`: add tests/out/. DONE WHEN: on SINK, curl -I session shows
the header; a password.reset.request for a test user writes 1 JSON file; no SMTP connect.
**T3 rewire.** To bn_email_render, nothing else: `api/handlers/groups.php:88-111` (owner notify),
`api/handlers/password_reset.php:126-143` (keep the generic response), `api/handlers/reminders.php:150-185` (group name +
logoUrl from the same query). NEW tests/db/EmailTest.php. DONE WHEN: `php tests/run.php` -> EmailTest runs (reset ->
1 mail, wordmark + link in html and text; owner mail has the wordmark), 0 failed.
**T4 verification server.**
- register (`api/handlers/auth.php:13-63`): when configured, a 24 h token + branded mail with the link
  APP_BASE_URL/pages/verify_email.html?token=RAW. A mail failure is logged; still 201; the response adds
  emailVerificationRequired. session (`api/handlers/auth.php:139-156`): add emailVerified + emailVerificationRequired.
- NEW api/handlers/email_verify.php:
  - email.verify.confirm (POST {token}, no session): a guarded UPDATE sets verified and clears hash + expiry; one
    generic 400; no session opened.
  - email.verify.resend (POST, require_auth): the same 200 when already verified or throttled.
- Wire `api/routes.php:13-41`, `api/routes.php:45-160`, exempt `api/routes.php:171-185`; pin `tests/static/WriteGateTest.php:42-46`.
- NEW tests/db/EmailVerifyTest.php (ledger every registered uid): 1 mail; hash is not the token; confirm works once;
  expired fails; throttle; SMTP_HOST blanked by putenv (restored) -> no mail, required=false.
- DONE WHEN: `php tests/run.php` -> EmailVerifyTest runs, 0 failed.
**T5 hard gate.** `api/handlers/groups.php:115-141` after the user lookup: configured + unverified -> 403 "Confirm your
email address before creating a group.", no row. `tests/lib/fixtures.php:122-139`: fixture users get emailVerified=1.
`tests/db/SignupTest.php:95-112`: unverified -> 403 and no group; SMTP blank -> allowed. DONE WHEN: `php tests/run.php`
-> the 2 new SignupTest cases run, 0 failed.
**T6 invite mail.** `api/handlers/invitations.php:79-112`:
- lower-case the email; rate limit; one pending per (group, email), refreshed and resent; 14-day token;
- commit, THEN a branded mail (inviter, group, logo, APP_BASE_URL/pages/accept_invitation.html?invite=RAW);
- the response adds mailSent (false if not configured or the send failed), still 201;
- list (`api/handlers/invitations.php:115-135`) never returns token columns; `tests/db/AuthTest.php:128-141` holds.
- NEW tests/db/InviteTest.php: 1 mail to the invited address; token not in DB; duplicate -> 1 row + resend; throttle.
- DONE WHEN: `php tests/run.php` -> InviteTest runs, 0 failed.
**T7 preview + accept.** `api/handlers/invitations.php` after line 239; routes `api/routes.php:140-147`.
- invitations.preview (GET invite|code, no auth, one generic 404) -> groupName, logoUrl; for an invite also
  invitedEmail, accountExists.
- invitations.accept (POST invite|code, fullName?, password?, email? for code), ONE transaction with row locks:
  - signed in: an invite email must match (403); an invite sets emailVerified=1;
  - not signed in + name + password: create the user (invite: invited email, verified; code: given email,
    unverified, verify mail after commit); a duplicate email -> 409; open a session as `api/handlers/auth.php:87-91`;
  - the handler body itself contains `group_is_writable(` (WriteGateTest greps the handler source) -> 402; then
    insert_member_from_user;
  - mark the invite accepted and clear the token; record a code use as `api/handlers/invitations.php:414-440`;
  - codes.redeem unchanged.
- Extend InviteTest: invite + new account is verified and a member, token reuse 4xx; wrong email 403; lapsed 402
  (pattern `tests/db/ReadOnlyTest.php:106`); code + new account -> unverified + 1 mail; bad preview 404. Check
  start_secure_session under the CLI harness (or assert $_SESSION['uid']).
- DONE WHEN: `php tests/run.php` -> the new InviteTest cases run, 0 failed.
**T8 verify page.** NEW pages/verify_email.html + NEW scripts/verify_email_sql.js, styled like
`pages/accept_invitation.html:1-110`; posts email.verify.confirm. Success: "Email confirmed. Go back to the tab where you
were signing up, or sign in." with a link to `login.html`. Failure: generic + "sign in to get a new link". textContent
only, no emoji. DONE WHEN: on SINK, node tests/browser/bn_browser_pass.mjs (verify steps; token from the outbox) shows
success, then the error on reuse; screenshots saved.
**T9 accept page.** `pages/accept_invitation.html:105-152`, `scripts/accept_invitation_sql.js:1-117`: read ?invite= or
?code=/?token=, preview, then the group name + logo `<img>`. States: signed in -> Accept; account exists -> inline
sign-in, then accept; new -> name + password (+ email for a code) -> `pages/user_dashboard.html`. Remove the emoji
(`pages/accept_invitation.html:113`). DONE WHEN: on SINK, the browser pass covers all 3 states; screenshots saved.
**T10 logo server.**
- `api/lib/uploads.php:23-180`: pure upload_validate_image(tmpPath, size, mimes, max) plus
  store_image_upload(file, 'logos'|'avatars', mimes, max) with realpath containment; store_proof_upload unchanged.
- NEW uploads/logos/.htaccess + index.html (copy `uploads/proofs/.htaccess`, `uploads/proofs/index.html`).
  `.gitignore:46-48`: ignore/exception lines for logos and avatars.
- groups.logo (POST multipart, require_role admin|senior_admin, remove=1 clears; the server writes logoUrl itself)
  after `api/handlers/groups.php:252`, route `api/routes.php:55-58`; get_group adds logoUrl (`api/handlers/groups.php:50-58`).
- NEW tests/unit/UploadValidateTest.php (inline base64 png): png passes; gif, php-as-png, oversize, and webp-for-logo fail.
- DONE WHEN: `php tests/run.php --unit` -> 0 failed, and live-verifier curl on SINK: upload 200 with url under
  /uploads/logos/, GET -> image/png, member -> 403.
**T11 avatar server.** profile.avatar (multipart, require_auth, no group): store_image_upload('avatars'); updates users +
members like `api/handlers/profile.php:205-229`; remove=1 clears. `api/handlers/profile.php:187-197`: accept the proofs
(legacy) and avatars prefixes. Route `api/routes.php:105-107`. NEW uploads/avatars/.htaccess + index.html. DONE WHEN:
`php tests/run.php` -> 0 failed; curl on SINK: a group-less user uploads -> 200, url under /uploads/avatars/.
**T12 wizard (after commit).** `scripts/registration_sql.js:663-735`:
- a session on load -> hide account fields, skip register/login;
- emailVerificationRequired or a 403 from groups.create -> NEW panel with "I have confirmed it" (re-read session,
  then groups.create with the in-memory form) and "Send the email again" (email.verify.resend).
`scripts/registration_sql.js:523-551`: link only. `pages/admin_registration.html:1368`, `pages/admin_registration.html:1396-1418`:
drop the Join code row and Copy code; copy "Share this link (for example on WhatsApp). New members can create their
account from it."; add the panel markup. DONE WHEN: wizard browser pass in both modes (SINK: panel -> confirm via the
outbox token -> group created; SINK with SMTP_HOST blank in env: straight through); screenshots.
**T13 nav.** `scripts/nav_sql.js`:
- `scripts/nav_sql.js:87`: "Invite Members".
- `scripts/nav_sql.js:254-293`: upload via profile.avatar, no groupId.
- `scripts/nav_sql.js:325-338`: the group logo img when groups.get has logoUrl (reuse the fetch at
  `scripts/nav_sql.js:872-895`).
- `scripts/nav_sql.js:599-608`: top-bar avatar img, else initials.
- Email banner (pattern `scripts/nav_sql.js:829-870`): solid, plain words, Resend.
- DONE WHEN: browser pass on SINK, admin + member shells, with/without avatar, logo, verified; screenshots.
**T14 logo + avatar UI.** Logo card in `pages/manage_rules.html:410-416` (preview, Upload, Remove, "?" helper: "Shown in
the menu and on emails sent for this group. PNG or JPG, up to 1 MB."); wire `scripts/manage_rules_sql.js:104-135` + an
upload function like `scripts/manage_rules_sql.js:575-600`. Avatar: `scripts/settings_sql.js:280-300`,
`scripts/settings_sql.js:366-400` -> profile.avatar + "Remove photo" at `pages/settings.html:390-403`;
`scripts/complete_profile_sql.js:135-141`, `scripts/complete_profile_sql.js:182-210` -> profile.avatar. DONE WHEN:
browser pass on SINK: upload, see it in the nav, remove, initials return.
**T15 Invite Members page.** `pages/approve_registrations.html:1-87`: "Invite Members" / "Invitations"; labels Pending /
Accepted / Declined, but data-filter keeps the DB values (pending/accepted/rejected).
`scripts/approve_registrations_sql.js:80-110`, `scripts/approve_registrations_sql.js:140-185`: "Invitation emailed", or,
when mailSent is false, "Email is not set up: share the group link instead"; a group-link card (codes.create -> link
only, Copy link). Delete the stubs at `scripts/approve_registrations_sql.js:351-364`. DONE WHEN: browser pass on SINK:
an invite is sent, its row and outbox mail appear, Copy link works.
**T16 render proof.** NEW tests/render_emails.php (CLI, bn_db_guard) triggers verify, invite, invite with logo, reset,
reminder and owner notify in-process, writing tests/out/emails/NAME.html. NEW tests/browser/email_shots.mjs takes
screenshots at 600 and 375 px. DONE WHEN: php tests/render_emails.php -> 6 files; node tests/browser/email_shots.mjs ->
12 PNGs; wordmark, logo, button and escaping checked by eye.
**T17 reset page.** NEW pages/reset_password.html + scripts/reset_password_sql.js (or fix the link to an existing page), posting password.reset.perform with the token; the same look as T8. DONE WHEN: on SINK, the browser pass requests a reset, takes the token from the outbox, sets a new password, and logs in with it.
**T16b real-inbox proof (owner 2026-12-03: "For test emails to send to use my email").** After T16, send ONE real copy
of each email type (verify, invite, invite with a group logo, reset, reminder, owner notify) through the project SMTP
(.env, ProManaged mailbox) to the owner's own address. The address is NOT stored in the repo: pass it as a CLI
argument to NEW tests/send_sample_emails.php (CLI only, test DB guard, sample data, "[TEST]" in each subject).
Automated tests never send real mail.
OPEN QUESTIONS FOR THE OWNER: none. Every decision above is a recorded assumption the owner may override.
LATER: replaced logo/avatar files stay on disk; `scripts/invitation_code_sql.js` is dead.
LATER (T3-T7 review):
- invitations.respond needs no token and ignores tokenExpiresAt (admin-visible invitationId only).
- accept does not lock the group row: two concurrent accepts can pass the member cap (same as respond and redeem).
- A session started in the same second as a password change is accepted.
- verify-confirm ends the registrant's own session; a squatter who knows the password can sign in again (only a reset removes them).
- invitations.preview has no rate limit; platform.verifyUser has no audit row; the reset token stays in the page URL.
