<?php
/**
 * Quick-pass fixture: php tests/browser/quick_fixture.php [chairEmail memberEmail]
 *
 * Builds, in a few seconds, one "[TEST] Quick Pass Group" with a chair (senior_admin) and one member, both
 * test_bp_<random>@example.invalid (so tests/browser/cleanup_rows.php removes them), email verified, a known password
 * set with the app's hash_password, group rules (monthly contribution + loan cap) and a little data: 2 approved
 * contributions, 1 overdue month and 1 active (disbursed) loan. The last line printed is JSON:
 *   {"groupId":..,"chair":{"email":..,"pw":..},"member":{"email":..,"pw":..}}
 * Test DB only (bn_db_guard). CLI only.
 *
 * Ledger: the shared fixtures write every id into tests/.ledger.json so a crashed run can be cleaned. That file is
 * what `php tests/run.php --db` cleans up at its start and end, which would delete these rows mid-browser-run. So,
 * once the rows exist, this script takes ITS OWN ids out of the ledger again; cleanup_rows.php (by email) removes
 * them afterwards. If this script dies before that point the ids stay in the ledger and the next cleanup removes them.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}
require __DIR__ . '/../bootstrap.php';
require_once BN_TEST_ROOT . '/api/lib/password.php';
require_once __DIR__ . '/../lib/scenario.php';
$pdo = bn_db_guard();

const BN_QUICK_PW = 'Str0ng!Pass-2026'; // allow-secret

$emailOk = static fn (string $e): bool => (bool) preg_match('/^test_bp_[a-z0-9]+@example\.invalid$/', $e);
$rand = static fn (): string => substr(bin2hex(random_bytes(6)), 0, 10);
$chairEmail = (string) ($argv[1] ?? 'test_bp_' . $rand() . '@example.invalid');
$memberEmail = (string) ($argv[2] ?? 'test_bp_' . $rand() . '@example.invalid');
if (!$emailOk($chairEmail) || !$emailOk($memberEmail) || $chairEmail === $memberEmail) {
    fwrite(STDERR, "refused: emails must be two different test_bp_<id>@example.invalid addresses\n");
    exit(2);
}

// One DB writer at a time (same lock as tests/run.php --db and cleanup_rows.php): the ledger is shared.
$lock = fopen(__DIR__ . '/../.db-run.lock', 'c');
flock($lock, LOCK_EX);

$chair = bn_fixture_user('Quick Chair');
$groupId = bn_fixture_group($chair, 'Quick Pass Group');
$member = bn_fixture_member($groupId, 'member', 'Quick Member');

// Real addresses + known password + verified. Scoped to these two uids and the example.invalid domain.
$hash = hash_password(BN_QUICK_PW);
$upUser = $pdo->prepare(
    "UPDATE users SET email = :e, fullName = :n, passwordHash = :h, emailVerified = 1, updatedAt = NOW() "
    . "WHERE uid = :u AND email LIKE '%@example.invalid'"
);
$upMember = $pdo->prepare('UPDATE members SET email = :e, fullName = :n WHERE groupId = :g AND uid = :u');
foreach ([[$chair, $chairEmail, '[TEST] Quick Chair'], [$member, $memberEmail, '[TEST] Quick Member']] as [$uid, $email, $name]) {
    $upUser->execute([':e' => $email, ':n' => $name, ':h' => $hash, ':u' => $uid]);
    if ($upUser->rowCount() !== 1) {
        throw new RuntimeException("quick fixture: user update matched {$upUser->rowCount()} rows");
    }
    $upMember->execute([':e' => $email, ':n' => $name, ':g' => $groupId, ':u' => $uid]);
}

// Rules: cycle began 3 months ago, contribution due on the 5th, loan cap. No seed money so nothing else is "owed".
$cycleStart = new DateTimeImmutable('first day of -3 month 00:00:00');
bn_rules($groupId, [
    'cycleDurationStartDate' => $cycleStart->format('Y-m-d H:i:s'),
    'monthlyContributionAmount' => '20000.00',
    'monthlyContributionRequired' => 1,
    'monthlyContributionDayOfMonth' => 5,
    'seedMoneyRequired' => 0,
    'seedMoneyAmount' => '0.00',
    'loanRulesMaxLoanAmount' => '500000.00',
    'loansEnabled' => 1,
]);

// Two approved contributions by the member: the first two months of the cycle. The third month stays unpaid = overdue.
$monthNames = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October',
    'November', 'December'];
$ins = $pdo->prepare(
    'INSERT INTO payments (paymentId, paymentType, groupId, year, uid, totalAmount, amountPaid, arrears, '
    . 'approvalStatus, paymentStatus, dueDate, paidAt, approvedAt, approvedBy, paymentMethod, month, '
    . 'recordedManually, createdAt, updatedAt) '
    . "VALUES (:id, 'monthly_contribution', :g, :y, :u, '20000.00', '20000.00', '0.00', 'approved', 'Completed', "
    . ':due, :paid, :appr, :by, \'cash\', :m, 0, NOW(), NOW())'
);
foreach ([3, 2] as $back) {
    $d = new DateTimeImmutable("first day of -{$back} month 00:00:00");
    $due = $d->setDate((int) $d->format('Y'), (int) $d->format('n'), 5);
    $ins->execute([
        ':id' => bin2hex(random_bytes(16)), ':g' => $groupId, ':y' => (int) $d->format('Y'), ':u' => $member,
        ':due' => $due->format('Y-m-d H:i:s'), ':paid' => $due->modify('-2 day')->format('Y-m-d H:i:s'),
        ':appr' => $due->modify('-1 day')->format('Y-m-d H:i:s'), ':by' => $chair,
        ':m' => $monthNames[(int) $d->format('n') - 1],
    ]);
}

// One active loan for the member: disbursed 20 days ago, two instalments still to come.
$loanId = bn_fixture_loan_row($groupId, $member, [
    'borrowerName' => '[TEST] Quick Member',
    'borrowerEmail' => $memberEmail,
    'status' => 'disbursed',
    'disbursedAmount' => '100000.00',
    'disbursedAt' => bn_day(-20),
    'disbursedBy' => $chair,
    'disbursementMethod' => 'cash',
    'approvedAt' => bn_day(-21),
    'purpose' => '[TEST] Quick pass loan',
    'remainingBalance' => '100000.00',
]);
bn_fixture_schedule_row($loanId, 1, bn_day(10), '50000.00');
bn_fixture_schedule_row($loanId, 2, bn_day(40), '50000.00');

// Take this script's ids back out of the shared ledger (see the header), then print the result.
$ledger = bn_ledger_load();
$ledger['users'] = array_values(array_diff($ledger['users'], [$chair, $member]));
$ledger['groups'] = array_values(array_diff($ledger['groups'], [$groupId]));
if (file_put_contents(bn_ledger_path(), json_encode($ledger, JSON_PRETTY_PRINT), LOCK_EX) === false) {
    throw new RuntimeException('Could not rewrite tests/.ledger.json');
}

echo json_encode([
    'groupId' => $groupId,
    'chair' => ['email' => $chairEmail, 'pw' => BN_QUICK_PW],
    'member' => ['email' => $memberEmail, 'pw' => BN_QUICK_PW],
]) . "\n";
