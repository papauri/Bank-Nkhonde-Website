# SPEC: panel per-group subscriptions for Bank Nkhonde

Status: handover contract, 2026-12-03. Written by the Bank Nkhonde project for a LATER msp-control-panel session.
Nothing here is built yet. No panel or hotel repo was edited to write this. Source of the plan: `STATUS.md` (Owner
decisions) and `.claude/LAUNCH_PLAN.md` section 3 (P3-x) and section 4 (P4-x).

Goal: the panel licenses and bills the Bank Nkhonde install the way it does the hotels, but per savings group. One
business (tenant) in the panel. Each group is a unit under it.

## 1. Owner decisions (2026-12-03)
- ONE business (tenant) in the panel for the whole Bank Nkhonde install.
- Each savings group pays a FLAT monthly fee per group, as a recurring invoice line under that business.
- Groups self-sign-up through the onboarding wizard and get a free trial of TRIAL_DAYS days (env, default 30).
- A lapsed group (trial or paid period over) is READ-ONLY: its data is kept and exports still work. No deletion.

## 2. Today, with no panel change
- The owner bills each group by hand: one recurring invoice line per group in the panel, under the one business.
- On the app side, the platform-admin page (pages/platform_groups.html, being built in LAUNCH_PLAN P3-9) sets each
  group's paidUntil / trialEndsAt by hand (P3-6 platform.setSubscription). No automatic link to the panel yet.
- New group signup: the app emails OWNER_NOTIFY_EMAIL (P3-5). The owner then adds the group to monthly billing by hand.

## 3. Panel work (later panel session)
Each item is a panel change. The app side does not depend on it to launch.
- a. Per-tenant list of UNITS (groups): external_id = the app's groupId, name, status, trial_until, paid_until.
- b. The app reports its groups in the check-in request: id, name, member count, createdAt, trialEndsAt (see section 5).
- c. The signed answer adds:
     `groups: [{group_id, paid_until (Y-m-d|null), trial_until (Y-m-d|null), status: active|suspended|exempt}]`
     - status maps to the app's subscriptionStatus: active = 'auto', suspended = 'suspended', exempt = 'exempt'.
- d. Paying an invoice line for a group moves that group's paid_until forward, the same way extend_months works for
     tenants today.
- e. Automations per group: trial ending soon, trial ended, paid period ending, paid period ended. Each sends an email
     to the group chair. OPEN QUESTION Q2: the chair email is people's data and would leave the app. See section 6.
- f. New-group signup appears on the panel billing board, so the owner sees it without reading the app's mail.

## 4. App work (after the panel ships)
- a. HTTP check-in, ported from the hotel client (section 5). Sent on a timer and on demand from the platform page.
- b. Verify the signature (ECDSA P-256 / SHA-256, DER) against the public key in the code constant. An unverified
     answer changes nothing.
- c. For each verified `groups[]` entry, write groups.paidUntil, groups.trialEndsAt and groups.subscriptionStatus
     for the row whose id = group_id. The status mapping is in 3c.
- d. Unknown group_id values are IGNORED. Never create a group from the panel answer.
- e. A verified answer never SHORTENS a date unless its issued_at is newer than the last accepted one
     (anti-replay, the same rule as licence_last_issued_at in the hotel client).
- f. A panel outage never locks a group. If the check-in fails, the stored dates stay as they are.
- g. Status rules for a group: a suspended or lapsed group is read-only (LAUNCH_PLAN P3-3/P3-4). Exports still work.
- h. Config (env only): LICENCE_URL, LICENCE_TENANT, LICENCE_KEY, LICENCE_CONTACT. Inert until LICENCE_TENANT and the
     public key are both set (LAUNCH_PLAN P4-2). Until then the check-in never runs.
- i. The licence token is stored in system_settings, as P4-2 defines (licence_token, licence_last_issued_at, etc.).

Open for the app side: a platform-page edit has no issued_at. See Q4.

## 5. Request and response shape (copied from the hotel client)
Source, read only, never edited:
- `C:\Users\john-paul.chirwa\OneDrive\MSP\msp-control-panel\public\api\licence.php` lines 1-20 (header comment).
- `C:\Users\john-paul.chirwa\OneDrive\MSP\Liwonde_Sun_Hotel_2026\includes\licence.php` lines 1-60 (header comment).

Request: POST, JSON only, no cookies, no session.
- `{"tenant": "<slug>", "domain": "<site host>", "key": "<api key>", "version": "<app version>", ...optional blocks}`
- For Bank Nkhonde the optional block is `groups` (section 3b). The hotel's other optional blocks (backup, staff,
  maintenance, terms) are NOT used by this app and are out of scope.

Response: `{"payload": base64url(JSON), "sig": base64url(DER ECDSA P-256/SHA-256 over the JSON bytes)}`
- The payload carries `issued_at` and, per 3c, `groups: [...]`.
- The app decodes the payload only after the signature verifies.
- Tenant and domain are checked against the app's own values. A mismatch = the answer is refused.

Status in the app (same rule as the hotel): no token ever stored = writable (a panel outage never locks a new install).

## 6. Open questions (numbered, for the owner and the panel session)
1. Q1: Confirm the flat monthly fee amount per group, and whether it is one price or set per group. (Money: owner decides.)
2. Q2: May the panel send email to the group chair (name and email) from the app's data? If not, the panel sends
   only to the owner, and the chair is told by the app's own mail (SMTP, ProManaged mailbox) instead. Recommendation:
   send from the app, not the panel, so no chair data is stored in the panel.
3. Q3: Grace days after a lapse before read-only starts (0 today, as P3-3 says). Confirm 0, or give N days.
4. Q4: A manual platform-page edit has no issued_at. If the panel later sends dates for the same group, which wins?
   Recommendation: the newer of the two by time written, and a manual edit always wins once it is newer than the last
   accepted issued_at.
5. Q5: Does a group pay per member or flat? The owner said flat per group. Confirm no per-member tier now.
6. Q6: Should trial length (TRIAL_DAYS) be set per group in the panel, or only as the app env value? Recommendation:
   env value for now (P3-5).
7. Q7: When a group is suspended in the panel (non-payment), is it read-only at once, or after a notice period?
8. Q8: Which panel email template is used for the trial-ending and paid-ending notices? Owner to supply or approve.
9. Q9: Is the panel billing board (3f) allowed to show group names, or only counts and ids? Group names may be people's
   data (a village group name is low risk, but confirm).
10. Q10: Check-in frequency: every how many hours, and is an on-demand check from the platform page allowed?

## 7. Rules for both sides
- No panel edit and no hotel edit from Bank Nkhonde sessions (STATUS.md constraint).
- No live DB change without the owner's exact written OK (RULES.md Safety).
- Money values are integers in minor units where the app holds them; dates are Y-m-d only.
- A test run never touches the live Bank Nkhonde DB. Tests use the declared [TEST] DB only.
