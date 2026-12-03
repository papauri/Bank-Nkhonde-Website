<?php
/**
 * Loan rollover engine (LAUNCH_PLAN 3C item 10, P3-12).
 *
 * THE RULE (Money Masters rulebook g): "Any balances carried over above the
 * stated time frames to be charged 15% interest and shall be treated as a new
 * loan (rollover)."
 *
 *   For each FULL monthly anniversary of the loan's final scheduled due date
 *   that has passed by asOf:
 *       charge_k = overdueRatePct x principal outstanding at anniversary k
 *   rounded half-up per anniversary (money_div_round_half_up), simple interest.
 *
 * DERIVED AT READ TIME, like compute_loan_penalty(): no cron, no stored
 * accrual. Only PAID rollover interest is persisted, as
 * loan_payments.rolloverInterestPortion (a subset of interestPortion, so it
 * flows into the cycle interest pool like any other interest). Outstanding =
 * accrued - paid, so re-reading or re-running can never charge twice.
 *
 * The policy and rate come from the LOAN row (loans.overduePolicy /
 * overdueRatePct, fixed at approval by loan_overdue_terms()), re-read here by
 * loanId so a narrow caller SELECT can never make a rollover loan read as
 * keep_on_loan, and a later group-rule change can never charge backwards.
 *
 * Dates (whole days, rollover_day(), all in the app zone ROLLOVER_TZ):
 *   - anniversary k = final due date + k calendar months, day clamped to the
 *     target month's end (31 Jan + 1 = 28 Feb), always counted from the final
 *     date, never chained;
 *   - anniversary k is charged once asOf >= anniversary k (same "a full month
 *     has elapsed on the same day-of-month" convention as the monthly penalty);
 *   - a repayment reduces the principal of anniversary k only when its paidAt
 *     day is STRICTLY BEFORE anniversary k. A payment made on the anniversary
 *     day itself is after that day's charge, so recording a payment can never
 *     reduce a charge it was already allocated against (no overpaid rollover).
 *
 * BL-6: rollover interest never enters loan_repayment_schedule, so it is NOT
 * part of the loan penalty's overdue-amount base (penalty.php builds that from
 * schedule balances only).
 */

require_once __DIR__ . '/money.php';
require_once __DIR__ . '/penalty.php';

// The only loan statuses that can owe rollover interest. A completed loan is
// cleared; a defaulted loan has been written off (lifecycle.php).
const ROLLOVER_OPEN_STATUSES = ['approved', 'disbursed'];

// Safety stop on the anniversary loop (100 years of months).
const ROLLOVER_MAX_PERIODS = 1200;

// The app's time zone (config.php). loan_payments.paidAt/approvedAt are written
// by MySQL NOW(), whose session zone is set to the same Malawi time (UTC+2) in
// config/database.php, so a payment at 00:30 here is stored on this day, not
// the previous one (which would wrongly lower that day's anniversary charge).
const ROLLOVER_TZ = 'Africa/Blantyre';

if (!function_exists('rollover_day')) {
    /**
     * Midnight of a date/datetime string's calendar day, read in the app zone
     * (a stored DATETIME carries no zone; it was written in ROLLOVER_TZ).
     *
     * @throws InvalidArgumentException on an unparseable date.
     */
    function rollover_day(string $value): DateTimeImmutable
    {
        try {
            $date = new DateTimeImmutable($value, new DateTimeZone(ROLLOVER_TZ));
        } catch (Exception $e) {
            throw new InvalidArgumentException('Invalid date value.');
        }

        return $date->setTime(0, 0, 0);
    }
}

if (!function_exists('rollover_add_months_clamped')) {
    /**
     * $day + $months calendar months, the day clamped to the target month's
     * last day. Same arithmetic as lifecycle_add_months_clamped() (a lib cannot
     * require a handler).
     */
    function rollover_add_months_clamped(DateTimeImmutable $day, int $months): DateTimeImmutable
    {
        $monthIndex = (int) $day->format('Y') * 12 + ((int) $day->format('n') - 1) + $months;
        $year = intdiv($monthIndex, 12);
        $month = $monthIndex % 12 + 1;
        $first = $day->setDate($year, $month, 1);
        $dom = min((int) $day->format('j'), (int) $first->format('t'));

        return $first->setDate($year, $month, $dom);
    }
}

if (!function_exists('compute_loan_rollover')) {
    /**
     * Live rollover-interest position for one loan.
     *
     * @param array       $loan needs loanId (policy, rate and status are re-read)
     * @param string|null $asOf defaults to today
     *
     * @return array{
     *     policy:string, ratePct:?string, finalDueDate:?string, asOf:string,
     *     periodsCharged:int,
     *     charges:array<int,array{anniversary:string,principal:string,interest:string}>,
     *     amountAccrued:string, amountPaid:string, amountOutstanding:string
     * }
     *
     * @throws RuntimeException when a rollover loan has no usable rate.
     */
    function compute_loan_rollover(PDO $pdo, array $loan, ?string $asOf = null): array
    {
        $asOfDay = rollover_day($asOf ?? 'now');

        $loanId = (string) ($loan['loanId'] ?? '');
        if ($loanId === '') {
            throw new RuntimeException('compute_loan_rollover requires a loan with a loanId.');
        }

        $stmt = $pdo->prepare(
            'SELECT status, overduePolicy, overdueRatePct FROM loans WHERE loanId = :loanId LIMIT 1'
        );
        $stmt->execute([':loanId' => $loanId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new RuntimeException('compute_loan_rollover: loan not found.');
        }

        $policy = (string) ($row['overduePolicy'] ?? 'keep_on_loan');
        $rateRaw = $row['overdueRatePct'] === null ? '' : trim((string) $row['overdueRatePct']);

        $result = [
            'policy' => $policy === 'rollover' ? 'rollover' : 'keep_on_loan',
            'ratePct' => $rateRaw === '' ? null : $rateRaw,
            'finalDueDate' => null,
            'asOf' => $asOfDay->format('Y-m-d'),
            'periodsCharged' => 0,
            'charges' => [],
            'amountAccrued' => '0.00',
            'amountPaid' => '0.00',
            'amountOutstanding' => '0.00',
        ];

        // keep_on_loan (the default) accrues nothing, and only an open loan can.
        if ($result['policy'] !== 'rollover'
            || !in_array((string) $row['status'], ROLLOVER_OPEN_STATUSES, true)) {
            return $result;
        }

        // A rollover loan with no rate is refused loudly, never charged zero.
        if ($rateRaw === '') {
            throw new RuntimeException('This loan rolls over but has no overdue interest rate recorded.');
        }
        try {
            $rateHundredths = money_rate_to_hundredths($rateRaw);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException('This loan\'s overdue interest rate is not a valid percentage.');
        }

        // The schedule is the authority for the final date and for the principal
        // still owed now. Split rule = repayment_split_instalment(): money paid
        // into an instalment clears its interest first, then its principal.
        $schedStmt = $pdo->prepare(
            'SELECT dueDate, principalDue, interestDue, amountPaid FROM loan_repayment_schedule '
            . 'WHERE loanId = :loanId ORDER BY month ASC'
        );
        $schedStmt->execute([':loanId' => $loanId]);
        $schedule = $schedStmt->fetchAll();
        if ($schedule === []) {
            return $result;
        }

        $finalDay = null;
        $principalNowMinor = 0;
        foreach ($schedule as $s) {
            $due = rollover_day((string) $s['dueDate']);
            if ($finalDay === null || $due > $finalDay) {
                $finalDay = $due;
            }
            $interestDue = money_to_minor(trim((string) $s['interestDue']));
            $principalDue = money_to_minor(trim((string) $s['principalDue']));
            $paid = money_to_minor(trim((string) $s['amountPaid']));
            $principalPaid = $paid - min($paid, $interestDue);
            $principalNowMinor += max(0, $principalDue - $principalPaid);
        }
        $result['finalDueDate'] = $finalDay->format('Y-m-d');

        // Approved repayments: their principal (to rebuild the principal owed at
        // each anniversary) and the rollover interest already paid. Row-wise in
        // minor units, never SQL SUM().
        $payStmt = $pdo->prepare(
            'SELECT principalPortion, rolloverInterestPortion, paidAt, approvedAt, createdAt '
            . "FROM loan_payments WHERE loanId = :loanId AND status = 'approved'"
        );
        $payStmt->execute([':loanId' => $loanId]);

        $paidRolloverMinor = 0;
        $principalByDay = [];
        foreach ($payStmt->fetchAll() as $p) {
            $paidRolloverMinor += money_to_minor(trim((string) ($p['rolloverInterestPortion'] ?? '0.00')));
            $principalMinor = money_to_minor(trim((string) ($p['principalPortion'] ?? '0.00')));
            if ($principalMinor <= 0) {
                continue;
            }
            $when = $p['paidAt'] ?? $p['approvedAt'] ?? $p['createdAt'];
            $principalByDay[] = [
                'day' => $when === null ? $asOfDay : rollover_day((string) $when),
                'minor' => $principalMinor,
            ];
        }

        $accruedMinor = 0;
        for ($k = 1; $k <= ROLLOVER_MAX_PERIODS; $k++) {
            $anniversary = rollover_add_months_clamped($finalDay, $k);
            if ($anniversary > $asOfDay) {
                break;
            }

            // Principal owed at the anniversary = owed now + principal repaid on
            // or after that day (it had not been repaid yet when the month ended).
            $principalAtMinor = $principalNowMinor;
            foreach ($principalByDay as $pp) {
                if ($pp['day'] >= $anniversary) {
                    $principalAtMinor += $pp['minor'];
                }
            }

            $chargeMinor = money_div_round_half_up($principalAtMinor * $rateHundredths, 10000);
            $accruedMinor += $chargeMinor;
            $result['charges'][] = [
                'anniversary' => $anniversary->format('Y-m-d'),
                'principal' => money_from_minor($principalAtMinor),
                'interest' => money_from_minor($chargeMinor),
            ];
        }

        $result['periodsCharged'] = count($result['charges']);
        $result['amountAccrued'] = money_from_minor($accruedMinor);
        $result['amountPaid'] = money_from_minor($paidRolloverMinor);
        $result['amountOutstanding'] = money_from_minor(max(0, $accruedMinor - $paidRolloverMinor));

        return $result;
    }
}
