<?php
/**
 * P1-8: a plain member calls every admin POST action with REAL target ids.
 * Every call must answer 403, and the group's rows must be byte-for-byte
 * unchanged afterwards (row count AND content of every group-scoped table).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnAuth = new stdClass();

function bn_auth_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->chair = bn_fixture_user('Auth chair');
    $c->groupId = bn_fixture_group($c->chair, 'Auth');
    bn_rules($c->groupId, [
        'seedMoneyAmount' => '10000.00',
        'seedMoneyDueDate' => bn_day(30),
        'monthlyContributionAmount' => '0.00',
        'loanInterestRateMonth1' => '15.00',
        'loanInterestRateMonth2' => '15.00',
        'loanInterestRateMonth3' => '15.00',
        'loanRulesMaxLoanAmount' => '1000000.00',
        'loanRulesMaxRepaymentMonths' => 3,
        'loanRulesMaxActiveLoansByMember' => 1,
        'loanPenaltyType' => 'fixed',
        'loanPenaltyDailyAmount' => '5000.00',
        'loanPenaltyEnabled' => 1,
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyDailyAmount' => '5000.00',
    ]);
    $c->member = bn_fixture_member($c->groupId, 'member', 'Plain member');
    $c->target = bn_fixture_member($c->groupId, 'member', 'Target member');

    // An approved loan of the member with a pending repayment.
    $d = bn_call('request_loan', $c->member, [], ['groupId' => $c->groupId, 'principalAmount' => '100000',
        'repaymentPeriod' => 1, 'purpose' => '[TEST]'], 201, 'member loan');
    $c->approvedLoan = (string) $d['loan']['loanId'];
    bn_call('approve_loan', $c->chair, [], ['loanId' => $c->approvedLoan], 200, 'approve member loan');
    $d = bn_call('record_repayment', $c->member, [], ['loanId' => $c->approvedLoan, 'amount' => '1000.00',
        'paymentMethod' => 'cash'], 201, 'pending repayment');
    $c->pendingRepayment = (string) $d['payment']['paymentId'];

    // A pending loan of another member.
    $d = bn_call('request_loan', $c->target, [], ['groupId' => $c->groupId, 'principalAmount' => '50000',
        'repaymentPeriod' => 1, 'purpose' => '[TEST]'], 201, 'target loan');
    $c->pendingLoan = (string) $d['loan']['loanId'];

    // A pending contribution and a live invitation code.
    $d = bn_call('record_payment', $c->member, [], ['groupId' => $c->groupId, 'paymentType' => 'seed_money',
        'paymentMethod' => 'cash', 'amount' => '10000.00'], 201, 'pending payment');
    $c->pendingPayment = (string) $d['payment']['paymentId'];
    $d = bn_call('create_invitation_code', $c->chair, [], ['groupId' => $c->groupId], 201, 'code');
    $c->codeId = (string) $d['codeId'];
    return $c;
}

/**
 * Order-independent fingerprint of every group-scoped table: count + content.
 */
function bn_auth_snapshot(string $groupId): array
{
    $g = [':g' => $groupId];
    $tables = [
        'groups' => 'SELECT * FROM `groups` WHERE groupId = :g',
        'group_rules' => 'SELECT * FROM group_rules WHERE groupId = :g',
        'members' => 'SELECT * FROM members WHERE groupId = :g',
        'loans' => 'SELECT * FROM loans WHERE groupId = :g',
        'loan_repayment_schedule' => 'SELECT * FROM loan_repayment_schedule WHERE loanId IN (SELECT loanId FROM loans WHERE groupId = :g)',
        'loan_payments' => 'SELECT * FROM loan_payments WHERE groupId = :g',
        'payments' => 'SELECT * FROM payments WHERE groupId = :g',
        'penalty_settlements' => 'SELECT * FROM penalty_settlements WHERE groupId = :g',
        'cycle_payouts' => 'SELECT * FROM cycle_payouts WHERE groupId = :g',
        'invitation_codes' => 'SELECT * FROM invitation_codes WHERE groupId = :g',
        'invitations' => 'SELECT * FROM invitations WHERE groupId = :g',
        'broadcasts' => 'SELECT * FROM broadcasts WHERE groupId = :g',
        'messages' => 'SELECT * FROM messages WHERE groupId = :g',
        'notifications' => 'SELECT * FROM notifications WHERE groupId = :g',
        'audit_logs' => 'SELECT * FROM audit_logs WHERE groupId = :g',
        'group_admins' => 'SELECT * FROM group_admins WHERE groupId = :g',
        'transactions' => 'SELECT * FROM transactions WHERE groupId = :g',
    ];
    $snap = [];
    foreach ($tables as $name => $sql) {
        $rows = array_map('json_encode', bn_rows($sql, $g));
        sort($rows);
        $snap[$name] = count($rows) . ':' . md5(implode("\n", $rows));
    }
    $snap['users@example.invalid'] = (string) count(bn_rows(
        "SELECT uid FROM users WHERE email IN ('auth.add@example.invalid','auth.create@example.invalid')"
    ));
    return $snap;
}

bn_test('auth_plain_member_gets_403_on_every_admin_post', function () use ($bnAuth) {
    $c = bn_auth_ctx($bnAuth);
    $g = $c->groupId;
    $calls = [
        'loans.approve' => ['approve_loan', ['loanId' => $c->pendingLoan]],
        'loans.reject' => ['reject_loan', ['loanId' => $c->pendingLoan, 'rejectionReason' => 'x']],
        'loans.force' => ['force_loan', ['groupId' => $g, 'borrowerId' => $c->target, 'forcedReason' => 'x',
            'principalAmount' => '1000', 'repaymentPeriod' => 1]],
        'repayments.approve' => ['approve_repayment', ['paymentId' => $c->pendingRepayment]],
        'repayments.reject' => ['reject_repayment', ['paymentId' => $c->pendingRepayment, 'rejectionReason' => 'x']],
        'repayments.waive' => ['waive_penalty', ['loanId' => $c->approvedLoan, 'waivedReason' => 'x']],
        'payments.approve' => ['approve_payment', ['paymentId' => $c->pendingPayment]],
        'payments.reject' => ['reject_payment', ['paymentId' => $c->pendingPayment, 'rejectionReason' => 'x']],
        'payments.waivePenalty' => ['waive_contribution_penalty', ['paymentId' => $c->pendingPayment, 'waivedReason' => 'x']],
        'rules.update' => ['update_rules', ['groupId' => $g, 'seedMoneyAmount' => '1.00']],
        'members.add' => ['add_member', ['groupId' => $g, 'email' => 'auth.add@example.invalid']],
        'members.role' => ['change_member_role', ['groupId' => $g, 'uid' => $c->target, 'role' => 'admin']],
        'members.status' => ['update_member_status', ['groupId' => $g, 'uid' => $c->target, 'status' => 'suspended']],
        'members.update' => ['update_member', ['groupId' => $g, 'uid' => $c->target, 'fullName' => 'x']],
        'members.changeEmail' => ['change_member_email', ['groupId' => $g, 'uid' => $c->target,
            'email' => 'auth.change@example.invalid']],
        'members.remove' => ['remove_member', ['groupId' => $g, 'uid' => $c->target]],
        'members.create' => ['create_member', ['groupId' => $g, 'email' => 'auth.create@example.invalid',
            'fullName' => 'x', 'role' => 'member']],
        'cycle.settle' => ['cycle_settle', ['groupId' => $g, 'confirm' => true]],
        'lifecycle.exit' => ['lifecycle_record_exit', ['groupId' => $g, 'uid' => $c->target, 'reason' => 'terminated']],
        'lifecycle.settle' => ['lifecycle_settle_estate', ['groupId' => $g, 'uid' => $c->target, 'confirmAmount' => '0.00']],
        'codes.create' => ['create_invitation_code', ['groupId' => $g]],
        'codes.revoke' => ['revoke_invitation_code', ['codeId' => $c->codeId]],
        'invitations.create' => ['create_invitation', ['groupId' => $g, 'invitedEmail' => 'auth.invite@example.invalid']],
        'broadcasts.create' => ['create_broadcast', ['groupId' => $g, 'title' => 'x', 'message' => 'x']],
        'reminders.send' => ['send_reminders', ['groupId' => $g]],
        'groups.update' => ['update_group', ['groupId' => $g, 'groupName' => '[TEST] hijacked']],
    ];

    $before = bn_auth_snapshot($g);
    $wrong = [];
    foreach ($calls as $action => [$fn, $body]) {
        [$code] = call_handler($fn, $c->member, [], $body);
        if ($code !== 403) {
            $wrong[] = "{$action}={$code}";
        }
        bn_assert_same([], $GLOBALS['__bn_outbox'], "{$action} sent no mail");
    }
    $after = bn_auth_snapshot($g);

    bn_assert_same([], $wrong, 'actions that did not answer 403');
    foreach ($before as $table => $fp) {
        bn_assert_same($fp, $after[$table], "{$table} unchanged (count:md5)");
    }
});
