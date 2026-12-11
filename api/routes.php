<?php
/**
 * Route table and the lib/handler load list, shared by the API front
 * controller (api/index.php) and the test harness (tests/bootstrap.php), so a
 * new lib or handler is added in exactly one place.
 *
 * Defines functions and the ROUTES constant only: no output, no session, no
 * headers, no DB connection.
 */

require_once __DIR__ . '/../config.php';

require_once __DIR__ . '/lib/http.php';
require_once __DIR__ . '/lib/session.php';
require_once __DIR__ . '/lib/password.php';
require_once __DIR__ . '/lib/email_template.php';
require_once __DIR__ . '/handlers/email_verify.php';
require_once __DIR__ . '/handlers/auth.php';
// files.php (which loads uploads.php) must come before handlers that
// validate upload URLs (groups.php, profile.php) — upload_web_url() is
// defined there and needed by their server-side prefix checks.
require_once __DIR__ . '/handlers/files.php';
require_once __DIR__ . '/handlers/groups.php';
require_once __DIR__ . '/handlers/members.php';
require_once __DIR__ . '/handlers/loans.php';
require_once __DIR__ . '/handlers/repayments.php';
require_once __DIR__ . '/handlers/payments.php';
// sheet.php AFTER payments.php — the grid reuses its obligation helpers.
require_once __DIR__ . '/handlers/sheet.php';
// expenses.php AFTER payments.php - PAYMENT_ADMIN_ROLES and payment_write_audit.
require_once __DIR__ . '/handlers/expenses.php';
require_once __DIR__ . '/handlers/rules.php';
require_once __DIR__ . '/handlers/profile.php';
require_once __DIR__ . '/handlers/reminders.php';
require_once __DIR__ . '/handlers/cycle.php';
// lifecycle.php AFTER cycle.php — it reuses cycle_compute_payout() so an exit
// payout and the cycle share-out can never disagree about what a member is owed.
require_once __DIR__ . '/handlers/lifecycle.php';
require_once __DIR__ . '/handlers/notifications.php';
require_once __DIR__ . '/handlers/messages.php';
require_once __DIR__ . '/handlers/password_reset.php';
require_once __DIR__ . '/handlers/email_change.php';
require_once __DIR__ . '/handlers/bank_details.php';
require_once __DIR__ . '/handlers/dashboard.php';
require_once __DIR__ . '/handlers/invitations.php';
require_once __DIR__ . '/handlers/exports.php';
require_once __DIR__ . '/handlers/statement.php';
require_once __DIR__ . '/handlers/activity.php';
require_once __DIR__ . '/lib/licence.php';
require_once __DIR__ . '/handlers/platform.php';

/**
 * action => [http method, handler]
 */
const ROUTES = [
    'register' => ['POST', 'register'],
    'login'    => ['POST', 'login'],
    'logout'   => ['POST', 'logout'],
    'session'  => ['GET', 'session_status_handler'],

    'password.reset.request' => ['POST', 'request_password_reset'],
    'password.reset.perform' => ['POST', 'perform_password_reset'],

    // Email confirmation (EMAIL_PLAN T4). confirm needs no session; resend is require_auth.
    'email.verify.confirm' => ['POST', 'email_verify_confirm'],
    'email.verify.resend'  => ['POST', 'email_verify_resend'],

    'groups.mine'   => ['GET', 'list_my_groups'],
    'groups.get'    => ['GET', 'get_group'],
    'groups.create' => ['POST', 'create_group'],
    'groups.update' => ['POST', 'update_group'],
    // Multipart; admin|senior_admin|treasurer; not write-gate exempt (EMAIL_PLAN T10).
    'groups.logo'   => ['POST', 'upload_group_logo'],
    // SECURITY_PLAN B: read by all four roles; changed by the active chair with password + emailed code.
    // Both POSTs are normal writes (refused on a read-only group).
    'groups.bankDetails'         => ['GET', 'get_group_bank_details'],
    'groups.bankDetails.request' => ['POST', 'request_group_bank_details_change'],
    'groups.bankDetails.confirm' => ['POST', 'confirm_group_bank_details_change'],

    'members.list'   => ['GET', 'list_members'],
    'members.add'    => ['POST', 'add_member'],
    'members.role'   => ['POST', 'change_member_role'],
    'members.status' => ['POST', 'update_member_status'],
    'members.update' => ['POST', 'update_member'],
    'members.remove' => ['POST', 'remove_member'],
    'members.create' => ['POST', 'create_member'],
    'members.sendPasswordReset' => ['POST', 'send_member_password_reset'],
    'members.changeEmail' => ['POST', 'change_member_email'],
    'members.loanLimits' => ['POST', 'set_member_loan_limits'],   // LIMITS_PLAN: admin/chair only, write-gated

    'loans.list'    => ['GET', 'list_loans'],
    'loans.get'     => ['GET', 'get_loan'],
    'loans.request' => ['POST', 'request_loan'],
    'loans.approve' => ['POST', 'approve_loan'],
    'loans.reject'  => ['POST', 'reject_loan'],
    'loans.force'   => ['POST', 'force_loan'],
    'loans.eligibility' => ['GET', 'loan_eligibility_endpoint'],
    // Group-wide lending transparency, readable by any member of the group.
    'loans.transparency' => ['GET', 'group_loan_transparency'],

    'repayments.balance' => ['GET', 'loan_balance'],
    'repayments.record'  => ['POST', 'record_repayment'],
    'repayments.approve' => ['POST', 'approve_repayment'],
    'repayments.waive'   => ['POST', 'waive_penalty'],
    'repayments.pending' => ['GET', 'pending_repayments'],
    'repayments.reject'  => ['POST', 'reject_repayment'],
    // C2b: undo the latest counted repayment of a loan, with a reason; chair/treasurer only, write-gated.
    'repayments.reverse' => ['POST', 'reverse_repayment'],
    'repayments.mine'    => ['GET', 'my_repayments'],

    'payments.list'        => ['GET', 'list_payments'],
    'payments.obligations' => ['GET', 'my_obligations'],
    'payments.record'      => ['POST', 'record_payment'],
    'payments.approve'     => ['POST', 'approve_payment'],
    'payments.reject'      => ['POST', 'reject_payment'],
    // C2b: undo the latest counted entry on a payment, with a reason; chair/treasurer only, write-gated.
    'payments.reverse'     => ['POST', 'reverse_payment'],
    'payments.waivePenalty' => ['POST', 'waive_contribution_penalty'],
    // SIMPLIFY_PLAN C3: group expenses (bank charges, transfer fees); admin roles, write-gated; void, never delete.
    'expenses.list'        => ['GET', 'expenses_list'],
    'expenses.record'      => ['POST', 'expenses_record'],
    'expenses.void'        => ['POST', 'expenses_void'],
    'payments.groupArrears' => ['GET', 'group_arrears_summary'],
    'payments.memberBreakdown' => ['GET', 'group_member_breakdown'],
    'payments.accountingSummary' => ['GET', 'group_accounting_summary'],
    // SIMPLIFY_PLAN C12: money in the group now (group totals only), any member; read-only.
    'payments.groupMoney'  => ['GET', 'group_money_now'],
    'payments.groupStats'  => ['GET', 'member_group_stats'],
    'payments.compliance'  => ['GET', 'group_compliance_summary'],
    // C15: Payments "Money by type" table (seed, monthly, service fee, late fees, all); admin roles, read-only.
    'payments.byType'      => ['GET', 'group_payments_by_type'],
    'payments.collections' => ['GET', 'group_collections_breakdown'],

    // Admin Sheet view (SHEETS_PLAN task 5): the contributions grid; admin roles only.
    'sheet.contributions' => ['GET', 'sheet_contributions'],
    // Task 6: bulk contribution save (validate|save), all-or-nothing, idempotent, audited.
    'sheet.saveContributions' => ['POST', 'sheet_save_contributions'],
    // C2b: undo every row a committed Sheet save counted (by its logId), all-or-nothing; chair/treasurer only.
    'sheet.reverse' => ['POST', 'sheet_reverse_contributions'],
    // Task 7: the Members tab (contact details only); admin roles only.
    'sheet.members' => ['GET', 'sheet_members'],
    'sheet.saveMembers' => ['POST', 'sheet_save_members'],

    'statement.get' => ['GET', 'get_statement'],

    // SIMPLIFY_PLAN C13: the Activity feed (any member; members see own + group-wide rows only).
    'activity.list' => ['GET', 'activity_list'],

    'rules.get'    => ['GET', 'get_rules'],
    'rules.update' => ['POST', 'update_rules'],

    // "My account" — always the session user; no uid parameter exists.
    'profile.get'      => ['GET', 'get_profile'],
    'profile.update'   => ['POST', 'update_profile'],
    'profile.password' => ['POST', 'change_password'],
    'profile.changeEmail'  => ['POST', 'profile_change_email'],
    'profile.confirmEmail' => ['POST', 'profile_confirm_email'],   // no session, like email.verify.confirm
    // Multipart; the session user only, no group (EMAIL_PLAN T11).
    'profile.avatar'   => ['POST', 'upload_profile_avatar'],

    'reminders.send' => ['POST', 'send_reminders'],

    'cycle.equity'         => ['GET', 'cycle_equity'],
    'cycle.payout.preview' => ['GET', 'cycle_payout_preview'],
    'cycle.settle'         => ['POST', 'cycle_settle'],
    'cycle.forced.preview' => ['GET', 'forced_loans_preview'],
    'cycle.payouts.list'   => ['GET', 'cycle_payouts_list'],
    // SHAREOUT_PLAN D4: the live dividend pool (all four roles).
    'cycle.pool'           => ['GET', 'cycle_pool'],
    // SHAREOUT_PLAN D8: the preview with the owner's manual adjustments (POST body).
    'cycle.payout.adjust'  => ['POST', 'cycle_payout_adjust_preview'],

    // Member lifecycle. senior_admin only — these move money out of the group.
    'lifecycle.preview' => ['GET', 'lifecycle_exit_preview'],
    'lifecycle.exit'    => ['POST', 'lifecycle_record_exit'],
    'lifecycle.settle'  => ['POST', 'lifecycle_settle_estate'],

    'notifications.list'    => ['GET', 'list_notifications'],
    'notifications.read'    => ['POST', 'mark_read'],
    'notifications.readAll' => ['POST', 'mark_all_read'],
    'notifications.dismiss' => ['POST', 'dismiss_notification'],

    'messages.list'   => ['GET', 'list_messages'],
    'messages.get'    => ['GET', 'get_message'],
    'messages.create' => ['POST', 'create_message'],
    'messages.reply'  => ['POST', 'reply_message'],
    'messages.update' => ['POST', 'update_message'],

    'broadcasts.list'   => ['GET', 'list_broadcasts'],
    'broadcasts.create' => ['POST', 'create_broadcast'],

    'dashboard.badges' => ['GET', 'dashboard_badges'],

    'files.upload' => ['POST', 'upload_proof'],

    'invitations.create'  => ['POST', 'create_invitation'],
    'invitations.list'    => ['GET', 'list_invitations'],
    'invitations.respond' => ['POST', 'respond_invitation'],
    // EMAIL_PLAN T7: preview needs no session; accept may create the account.
    'invitations.preview' => ['GET', 'preview_invitation'],
    'invitations.accept'  => ['POST', 'accept_invitation'],

    'codes.create' => ['POST', 'create_invitation_code'],
    'codes.list'   => ['GET', 'list_invitation_codes'],
    'codes.revoke' => ['POST', 'revoke_invitation_code'],
    'codes.redeem' => ['POST', 'redeem_invitation_code'],

    'exports.payments' => ['GET', 'export_payments'],
    'exports.loans'    => ['GET', 'export_loans'],
    'exports.members'  => ['GET', 'export_members'],
    'exports.report'   => ['GET', 'export_report'],
    'exports.statement' => ['GET', 'export_statement'],
    'exports.workbook' => ['GET', 'export_workbook'],
    'exports.preview'  => ['GET', 'export_preview'],

    // Platform admin (users.isPlatformAdmin, re-read on every call).
    'platform.groups'          => ['GET', 'platform_list_groups'],
    'platform.setSubscription' => ['POST', 'platform_set_subscription'],
    'platform.licence'         => ['GET', 'platform_licence_status'],
    'platform.verifyUser'      => ['POST', 'platform_verify_user'],
];

/**
 * POST actions that stay open when a group is read-only (lapsed or suspended
 * subscription, LAUNCH_PLAN P3-4 and decision D4). A trailing '.*' matches
 * every action under that prefix. Everything else that is POST is a write and
 * is refused by require_role() with 402 on a read-only group.
 *   - account actions that are not group data (incl. email.verify.*);
 *   - groups.create (a new group starts its own trial);
 *   - platform.* (the platform admin re-opens groups);
 *   - D4: settling money owed to people is never trapped by a lapse.
 */
const BN_WRITE_GATE_EXEMPT = [
    'register',
    'login',
    'logout',
    'password.reset.*',
    'members.sendPasswordReset',   // account security (owner 2026-12-09), not group data
    'email.verify.*',
    'profile.*',
    'notifications.read',
    'notifications.readAll',
    'notifications.dismiss',
    'groups.create',
    'platform.*',
    'cycle.settle',
    'cycle.payout.adjust',   // D4 + SHAREOUT D8: previews adjustments, writes nothing; settle re-checks
    'lifecycle.exit',
    'lifecycle.settle',
];

if (!function_exists('bn_route_is_exempt')) {
    function bn_route_is_exempt(string $action): bool
    {
        foreach (BN_WRITE_GATE_EXEMPT as $entry) {
            if (substr($entry, -2) === '.*') {
                $prefix = substr($entry, 0, -1);           // keeps the dot
                if (strncmp($action, $prefix, strlen($prefix)) === 0 && strlen($action) > strlen($prefix)) {
                    return true;
                }
            } elseif ($action === $entry) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('bn_route_is_write')) {
    /**
     * The request write flag for the read-only gate: POST and not exempt.
     * Used by the router (api/index.php) and the test harness (tests/lib/call.php).
     */
    function bn_route_is_write(string $action, string $method): bool
    {
        return $method === 'POST' && !bn_route_is_exempt($action);
    }
}
