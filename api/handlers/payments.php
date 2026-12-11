<?php
/**
 * Contribution payment endpoints: list, obligations, record, approve, reject.
 *
 * THIS FILE MOVES REAL MONEY. Every currency value is handled as an integer
 * count of minor units via api/lib/money.php. No float ever touches an amount.
 *
 * THE APP IS A LEDGER, NOT A PAYMENT PROCESSOR. No money moves through it. A
 * member pays OFFLINE (cash / bank transfer / mobile money), uploads a photo of
 * the receipt, and an admin or the treasurer approves or rejects the claim.
 * `approvalStatus` is the real state machine:
 *
 *   record  -> a 'pending' claim. The member's standing does NOT move. A payment
 *              nobody has verified is an assertion, not a fact.
 *   approve -> an admin/treasurer confirms the cash landed. ONLY THEN are the
 *              member's derived flags (seedMoneyPaid, monthlyContributionsCurrent,
 *              eligibleForLoan) recomputed FROM THE LEDGER, in the same
 *              transaction. Those flags decide whether someone may borrow money,
 *              so they are never incremented — always re-derived from the rows.
 *   reject  -> the claim is refused with a recorded reason. Rejected money is
 *              never counted as paid anywhere in this file (see
 *              PAYMENT_SETTLED_STATUSES).
 *
 * Authorization is re-checked server-side on every call via require_role()
 * against the members table. A uid, a role, or an "amount due" in a request body
 * is never an authorization claim and never a source of truth: what a member
 * owes always comes from group_rules, never from the client.
 */

require_once __DIR__ . '/../lib/http.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/money.php';
require_once __DIR__ . '/../lib/penalty.php';
require_once __DIR__ . '/../../config/database.php';

const PAYMENT_TYPES = ['seed_money', 'monthly_contribution', 'service_fee'];

const PAYMENT_METHODS = ['cash', 'bank_transfer', 'mobile_money'];

// The month ENUM, in calendar order. The index IS the month number.
const PAYMENT_MONTHS = [
    'January', 'February', 'March', 'April', 'May', 'June',
    'July', 'August', 'September', 'October', 'November', 'December',
];

// Money that has been VERIFIED. Only these statuses count as paid, anywhere in
// this file — a 'pending' claim buys no standing and a 'rejected' one buys none
// either, whatever the row's amountPaid happens to read.
const PAYMENT_SETTLED_STATUSES = ['approved', 'completed'];

// Admin-equivalent gate. A treasurer takes the cash in person, so they approve.
const PAYMENT_ADMIN_ROLES = ['admin', 'senior_admin', 'treasurer'];
const PAYMENT_ANY_MEMBER_ROLES = ['member', 'admin', 'senior_admin', 'treasurer'];

// Flow figures group_accounting_summary() exposes a period drill-down for
// (J3 slice 1). outstandingLoanPrincipal / penaltiesOutstanding /
// penaltiesCharged / cashPosition / penaltiesCollected / penaltiesWaived are
// point-in-time or derived facts, not a sum-over-a-period flow, so they are
// deliberately NOT here — later slices, if ever.
const PAYMENT_ACCOUNTING_DRILL_FIGURES = [
    'totalContributed', 'totalDisbursed', 'loanRepaymentsReceived', 'interestEarned',
];

if (!function_exists('payment_money_input_to_string')) {
    /**
     * Normalise a JSON-decoded money input into a decimal string for
     * money_to_minor(). A JSON float is formatted to 2dp here — that is a parse
     * of a value we were handed, not arithmetic. No float is used to COMPUTE money.
     */
    function payment_money_input_to_string($value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            return sprintf('%.2f', $value);
        }
        if (is_string($value)) {
            return trim($value);
        }
        json_error('Invalid amount.', 422);
    }
}

if (!function_exists('payment_money_input_to_string_or_refuse')) {
    /**
     * payment_money_input_to_string() for a shared core: the same conversion,
     * but a non-scalar amount throws BnRefusal('Invalid amount.', 422) instead
     * of emitting a response.
     */
    function payment_money_input_to_string_or_refuse($value): string
    {
        if (!is_int($value) && !is_float($value) && !is_string($value)) {
            throw new BnRefusal('Invalid amount.', 422);
        }
        return payment_money_input_to_string($value);
    }
}

if (!function_exists('payment_day')) {
    /**
     * Normalise a datetime string to midnight of its calendar day.
     *
     * Whole-day arithmetic is the whole point: dueDate carries whatever time of
     * day the obligation was written, and "today" carries the time the member
     * happens to be looking. Neither should shift the number of days charged.
     *
     * @throws InvalidArgumentException on an unparseable date.
     */
    function payment_day(string $value): DateTimeImmutable
    {
        try {
            $date = new DateTimeImmutable($value);
        } catch (Exception $e) {
            throw new InvalidArgumentException('Invalid date value.');
        }

        return $date->setTime(0, 0, 0);
    }
}

if (!function_exists('payment_fetch_rules')) {
    /**
     * The group's contribution rules, or null when the group has no rules row.
     * This is the ONLY source of truth for what a member owes.
     */
    function payment_fetch_rules(PDO $pdo, string $groupId): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT seedMoneyAmount, seedMoneyDueDate, seedMoneyRequired, '
            . 'seedMoneyAllowPartialPayment, seedMoneyMustBeFullyPaid, '
            . 'monthlyContributionAmount, monthlyContributionDayOfMonth, '
            . 'monthlyContributionRequired, monthlyContributionAllowPartialPayment, '
            . 'serviceFeeAmount, serviceFeeRequired, serviceFeeDueDate, '
            . 'contributionPenaltyType, contributionPenaltyDailyAmount, '
            . 'contributionPenaltyGracePeriodDays, contributionPenaltyDailyRate, '
            . 'contributionPenaltyMonthlyRate, contributionPenaltyMonthlyAmount, '
            // The group's explicit "do we fine late contributions at all?" switch.
            // Must be selected or the toggle reads as absent and defaults to on.
            . 'contributionPenaltyPeriod, contributionPenaltyEnabled, '
            // The cycle window bounds the obligation clock
            // (payment_cycle_months_to_date): a month before the group's cycle
            // started was never owed. Omitting these columns does not fail
            // loudly — it silently bills the whole calendar year.
            . 'cycleDurationStartDate, cycleDurationEndDate, cycleDurationMonths '
            . 'FROM group_rules WHERE groupId = :groupId LIMIT 1'
        );
        $stmt->execute([':groupId' => $groupId]);
        $rules = $stmt->fetch();
        if ($rules === false) {
            return null;
        }

        // C2c (owner 2026-12-08): the group's SETTLED share-out windows ride
        // with the rules. They close nothing on their own: a reader narrows
        // them to ONE member with payment_rules_for_member() (a member who
        // joined after a window is not closed by it). Group rules that were
        // never narrowed close nothing - the safe, pre-C2c behaviour.
        $rules['settledWindowsGroup'] = payment_settled_windows($pdo, $groupId);
        // C2c: obligations part-paid in a shared-out cycle, uid => key => true
        // (narrowed to ONE member by payment_rules_for_member()).
        $rules['settledPaidGroup'] = payment_settled_paid_keys($pdo, $groupId, $rules);

        return $rules;
    }
}

if (!function_exists('payment_rules_for_member')) {
    /**
     * C2c: $rules narrowed to ONE member. A settled share-out closes this
     * member's obligations only if the member was in the group during that
     * window: joinedAt (day) <= the window's end day. A member who joined
     * after a share-out keeps owing what the group's fixed dates ask of them
     * (seed money / service fee due dates are group dates). A missing joinedAt
     * proves nothing, so nothing is closed for it. Idempotent: always derived
     * from 'settledWindowsGroup'.
     *
     * $uid also picks THIS member's obligations part-paid in a shared-out
     * cycle ('settledPaidKeys', see payment_settled_paid_keys). That branch
     * does not depend on joinedAt: the money paid proves the member was there,
     * and the top-up refusal it mirrors does not read joinedAt either.
     */
    function payment_rules_for_member(?array $rules, ?string $joinedAt, string $uid): ?array
    {
        if ($rules === null) {
            return null;
        }
        $rules['settledPaidKeys'] = $rules['settledPaidGroup'][$uid] ?? [];
        $joinedDay = $joinedAt === null ? '' : substr(trim($joinedAt), 0, 10);
        $windows = [];
        if ($joinedDay !== '') {
            foreach (($rules['settledWindowsGroup'] ?? []) as $w) {
                if ($joinedDay <= $w['end']) {
                    $windows[] = $w;
                }
            }
        }
        $rules['settledWindows'] = $windows;

        return $rules;
    }
}

if (!function_exists('payment_member_joined_map')) {
    /** C2c: uid => joinedAt for every member row of the group (any status). */
    function payment_member_joined_map(PDO $pdo, string $groupId): array
    {
        $stmt = $pdo->prepare('SELECT uid, joinedAt FROM members WHERE groupId = :groupId');
        $stmt->execute([':groupId' => $groupId]);
        $map = [];
        foreach ($stmt->fetchAll() as $row) {
            $map[(string) $row['uid']] = $row['joinedAt'] === null ? null : (string) $row['joinedAt'];
        }

        return $map;
    }
}

if (!function_exists('payment_member_rules')) {
    /** C2c: payment_rules_for_member() with this member's joinedAt read from members. */
    function payment_member_rules(PDO $pdo, ?array $rules, string $groupId, string $uid): ?array
    {
        if ($rules === null) {
            return null;
        }
        $stmt = $pdo->prepare('SELECT joinedAt FROM members WHERE groupId = :groupId AND uid = :uid LIMIT 1');
        $stmt->execute([':groupId' => $groupId, ':uid' => $uid]);
        $joinedAt = $stmt->fetchColumn();

        return payment_rules_for_member($rules, ($joinedAt === false || $joinedAt === null) ? null : (string) $joinedAt, $uid);
    }
}

if (!function_exists('payment_settled_windows')) {
    /**
     * Every SETTLED share-out window of the group as ['start' => 'Y-m-d',
     * 'end' => 'Y-m-d'] (both inclusive). cycle_payouts holds one row per
     * member, hence DISTINCT.
     *
     * @return array<int, array{start:string, end:string}>
     */
    function payment_settled_windows(PDO $pdo, string $groupId): array
    {
        $stmt = $pdo->prepare(
            'SELECT DISTINCT cycleStartDate, cycleEndDate FROM cycle_payouts '
            . "WHERE groupId = :groupId AND status = 'settled' "
            . 'AND cycleStartDate IS NOT NULL AND cycleEndDate IS NOT NULL'
        );
        $stmt->execute([':groupId' => $groupId]);

        $windows = [];
        foreach ($stmt->fetchAll() as $row) {
            $windows[] = [
                'start' => substr((string) $row['cycleStartDate'], 0, 10),
                'end' => substr((string) $row['cycleEndDate'], 0, 10),
                // Full DATETIMEs: the share-out counts money in [start, end) (cycle.php), so the
                // closed test uses the same half-open window (final review 2026-12-08).
                'startAt' => (string) $row['cycleStartDate'],
                'endAt' => (string) $row['cycleEndDate'],
            ];
        }

        return $windows;
    }
}

if (!defined('PAYMENT_CLOSED_LABEL')) {
    /** C2c: the status history shows for an obligation closed at share-out. */
    define('PAYMENT_CLOSED_LABEL', 'Not paid - cycle closed');
}

if (!function_exists('payment_obligation_key')) {
    /**
     * C2c: ONE obligation's identity, the same tuple payment_fetch_row() finds
     * its row by: type + year + month (month null for seed money / service fee).
     */
    function payment_obligation_key(string $paymentType, int $year, ?string $month): string
    {
        return $paymentType . '|' . $year . '|' . ($month === null ? '' : $month);
    }
}

if (!function_exists('payment_paid_in_settled_cycle')) {
    /**
     * C2c: was a verified payment row's money counted in an already settled
     * share-out? The share-out counts paidAt < its cycleEndDate; $settledEnd is
     * payment_last_settled_end(). A verified row with no paidAt is treated as
     * counted (the safe side). THE one predicate behind both the top-up
     * refusal (record step) and the "closed" rule (payment_settled_paid_keys),
     * so the two always agree.
     */
    function payment_paid_in_settled_cycle(?string $paidAt, ?string $settledEnd): bool
    {
        return $settledEnd !== null && ($paidAt === null || $paidAt < $settledEnd);
    }
}

if (!function_exists('payment_settled_paid_keys')) {
    /**
     * C2c (owner 2026-12-08, review blocker): obligations PART-paid in a cycle
     * that has been shared out, uid => [payment_obligation_key => true]. The
     * verified part was counted in that share-out and a top-up is refused
     * (payment_paid_in_settled_cycle), so the rest is closed: not owed, no
     * late fee, never blocks a loan - whatever its due day. A fully paid row
     * is left out (it keeps its own status). Read only, nothing is written.
     *
     * @return array<string, array<string, bool>>
     */
    function payment_settled_paid_keys(PDO $pdo, string $groupId, array $rules): array
    {
        $settledEnd = payment_last_settled_end($pdo, $groupId);
        if ($settledEnd === null) {
            return [];
        }
        $stmt = $pdo->prepare(
            'SELECT uid, paymentType, year, month, amountPaid, paidAt FROM payments '
            . "WHERE groupId = :groupId AND approvalStatus IN ('approved', 'completed')"
        );
        $stmt->execute([':groupId' => $groupId]);

        $keys = [];
        foreach ($stmt->fetchAll() as $row) {
            $paidAt = $row['paidAt'] === null ? null : (string) $row['paidAt'];
            if (!payment_paid_in_settled_cycle($paidAt, $settledEnd)) {
                continue;
            }
            $dueMinor = payment_rule_amount_minor($rules, (string) $row['paymentType']);
            if ($dueMinor === null || money_to_minor(trim((string) $row['amountPaid'])) >= $dueMinor) {
                continue;
            }
            $key = payment_obligation_key(
                (string) $row['paymentType'],
                (int) $row['year'],
                $row['month'] === null ? null : (string) $row['month']
            );
            $keys[(string) $row['uid']][$key] = true;
        }

        return $keys;
    }
}

if (!function_exists('payment_obligation_closed')) {
    /**
     * C2c, THE definition (owner 2026-12-08): an obligation is CLOSED when its
     * due DAY falls inside an already-settled share-out window (both ends
     * inclusive). A closed obligation is no longer owed, accrues no late fee
     * and never blocks a loan; the share-out already paid each member from
     * what they saved. Nothing is written: "closed" is derived on read, the
     * payment rows stay as they are.
     *
     * $dueDate is the obligation's due date (payment_due_date() or a row's
     * dueDate). A null/blank due date has no day, so it is never closed.
     * Reads 'settledWindows', which only payment_rules_for_member() sets (the
     * windows THIS member was in the group for). Rules not narrowed to a
     * member close nothing.
     *
     * ALSO closed, whatever its due day: an obligation PART-paid in a cycle
     * that has been shared out ($obligationKey in 'settledPaidKeys', see
     * payment_settled_paid_keys) - it belongs to that cycle, and its top-up is
     * refused by the same predicate.
     */
    function payment_obligation_closed(?array $rules, ?string $dueDate, string $obligationKey): bool
    {
        if (isset($rules['settledPaidKeys'][$obligationKey])) {
            return true;
        }
        if ($dueDate === null || trim($dueDate) === '') {
            return false;
        }
        $dayStart = substr(trim($dueDate), 0, 10) . ' 00:00:00';
        foreach (($rules['settledWindows'] ?? []) as $w) {
            // Half-open [start, end), the share-out's own window: a contribution due ON the
            // day a settled cycle ends at 00:00 (= the next cycle's first day) is NOT closed.
            $startAt = (string) ($w['startAt'] ?? ($w['start'] . ' 00:00:00'));
            $endAt = (string) ($w['endAt'] ?? ($w['end'] . ' 23:59:59'));
            if ($dayStart >= $startAt && $dayStart < $endAt) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('payment_one_off_closed')) {
    /** C2c: is the seed money / service fee obligation of $year closed? */
    function payment_one_off_closed(?array $rules, string $paymentType, int $year): bool
    {
        return payment_obligation_closed(
            $rules,
            payment_due_date($rules, $paymentType, null, $year),
            payment_obligation_key($paymentType, $year, null)
        );
    }
}

if (!function_exists('payment_month_closed')) {
    /** C2c: is the monthly contribution of $month/$year closed? */
    function payment_month_closed(?array $rules, string $month, int $year): bool
    {
        return payment_obligation_closed(
            $rules,
            payment_due_date($rules, 'monthly_contribution', $month, $year),
            payment_obligation_key('monthly_contribution', $year, $month)
        );
    }
}

if (!function_exists('compute_contribution_penalty')) {
    /**
     * Live penalty position for ONE contribution obligation.
     *
     * THE RULE — two configured modes, sharing one grace/accrual shape:
     *
     *   firstChargeable = dueDate + gracePeriodDays   (both modes)
     *
     *   'fixed'      A flat MWK amount per day late:
     *                  accrued = dailyAmount * MAX(0, daysCharged)
     *
     *   'percentage' A percentage OF THE FULL OBLIGATION per elapsed period:
     *                  accrued = obligation * rate% * periodsCharged
     *                DELIBERATE OWNER DECISION (BL-6(b)): the percentage basis is
     *                the obligation's FULL amount (what the payment type costs per
     *                group_rules), NOT the member's remaining arrears. Do not
     *                "simplify" this back to arrears — a member who has paid down
     *                most of an obligation still owes the same percentage charge
     *                on the full amount that was due, by design. Whether a
     *                penalty applies at all is unaffected: that gate is still
     *                "is anything still owed and late" ($arrearsMinor <= 0 below).
     *                The PERIOD is the group's explicit contributionPenaltyPeriod
     *                selector ('day' uses contributionPenaltyDailyRate +
     *                daysCharged; 'month' uses contributionPenaltyMonthlyRate +
     *                whole elapsed months) — no more inferring the period from
     *                which rate happens to be non-zero.
     *                The arithmetic is integer-only, using the same
     *                rate-in-hundredths / divide-by-10000 / round-half-up
     *                convention as compute_loan_schedule()'s interest.
     *
     *   Both modes:
     *   * Zero while inside the grace period.
     *   * Zero once the arrears are cleared: the charge accrues only while money
     *     is actually owed.
     *   * A mode configured with no amount/rate THROWS rather than charging
     *     zero — silently charging nothing is as wrong as charging wrongly.
     *
     * COMPUTED ON READ. It grows every night and there is no cron in this system,
     * so any persisted running total is stale by morning. Only SETTLED penalties
     * — paid or waived — are persisted (in penalty_settlements, paymentId-scoped),
     * because a settlement is a fact that has stopped accruing. This mirrors
     * compute_loan_penalty()'s loanId-scoped netting exactly.
     *
     * @param array|null  $rules          group_rules row, or null when the group has none.
     * @param string|null $dueDate        The obligation's due date; null when unscheduled.
     * @param int         $arrearsMinor   What is still owed, in minor units. Still
     *                                    the gate for WHETHER a penalty applies.
     * @param int         $obligationMinor The obligation's FULL amount (the payment
     *                                    type's rule cost), in minor units. THE
     *                                    PERCENTAGE BASIS (BL-6(b)) — required, no
     *                                    fallback, so a missed call site fails
     *                                    loudly rather than silently charging on
     *                                    arrears.
     * @param string|null $paymentId      The obligation's payments row id, when one
     *                                    exists, so already-settled amounts can be
     *                                    netted off. Null when no row exists yet
     *                                    (an obligation never claimed has nothing to
     *                                    net against, and amountOutstanding equals
     *                                    amountAccrued).
     * @param string|null $asOf           Defaults to today.
     *
     * @return array{
     *     dailyAmount:string, gracePeriodDays:int, firstChargeableDay:?string,
     *     daysCharged:int, amountAccrued:string, amountSettled:string,
     *     amountOutstanding:string, dueDate:?string, asOf:string
     * }
     *
     * @throws RuntimeException when the group's penalty config cannot be honoured.
     */
    function compute_contribution_penalty(
        ?array $rules,
        ?string $dueDate,
        int $arrearsMinor,
        int $obligationMinor,
        ?string $paymentId = null,
        ?string $asOf = null
    ): array {
        $asOfDay = payment_day($asOf ?? 'now');

        $zero = [
            'penaltyType' => null,
            'rate' => null,
            'ratePeriod' => null,
            'penaltyPeriod' => null,
            'periodsCharged' => 0,
            'dailyAmount' => '0.00',
            'gracePeriodDays' => 0,
            'firstChargeableDay' => null,
            'daysCharged' => 0,
            'amountAccrued' => '0.00',
            'amountSettled' => '0.00',
            'amountOutstanding' => '0.00',
            'dueDate' => null,
            'asOf' => $asOfDay->format('Y-m-d'),
        ];

        // A group with no rules row has no penalty policy, so there is nothing to
        // charge. Likewise, an obligation with nothing owed, or one that was never
        // given a due date, cannot be late. These are the only paths that return
        // zero WITHOUT consulting the config — every other zero below is an
        // explicitly configured zero.
        if ($rules === null || $arrearsMinor <= 0 || $dueDate === null || trim($dueDate) === '') {
            return $zero;
        }

        /* The group's explicit on/off switch — a group that does not fine late
           contributions can now say so, rather than having to leave every rate at
           zero and hope. DEFAULT 1, so existing groups are unaffected. */
        if ((int) ($rules['contributionPenaltyEnabled'] ?? 1) !== 1) {
            return $zero;
        }

        $type = (string) ($rules['contributionPenaltyType'] ?? '');

        if ($type !== 'fixed' && $type !== 'percentage') {
            throw new RuntimeException('Unknown contribution penalty type in this group\'s rules.');
        }

        // Grace + first chargeable day are identical for both modes.
        $graceDays = (int) ($rules['contributionPenaltyGracePeriodDays'] ?? 0);
        if ($graceDays < 0) {
            $graceDays = 0;
        }

        $dueDay = payment_day($dueDate);
        $firstChargeable = $dueDay->modify('+' . $graceDays . ' day');

        // Clamped at zero: inside the grace period nothing is owed. The day the
        // grace expires is day 0 — the first FULL day past it is day 1.
        $daysCharged = $firstChargeable < $asOfDay
            ? (int) $firstChargeable->diff($asOfDay)->days
            : 0;

        // WHOLE elapsed months only — a member is not charged a further month
        // until that month has actually passed. Computed unconditionally (not
        // just for percentage/month) so fixed/month and percentage/month share
        // the identical months-elapsed arithmetic.
        $monthsDiff = $firstChargeable->diff($asOfDay);
        $monthsElapsed = $firstChargeable < $asOfDay
            ? ($monthsDiff->y * 12) + $monthsDiff->m
            : 0;

        // THE EXPLICIT PERIOD SELECTOR. Which cadence applies is read straight
        // from the group's own contributionPenaltyPeriod choice — no more
        // inferring it from which rate/amount happens to be non-zero. Unset or
        // unrecognised values fall back to 'day', which is both the column's own
        // schema DEFAULT and the only cadence that existed before this column
        // was introduced, so a group that never touched this setting sees no
        // change in behaviour.
        $period = (string) ($rules['contributionPenaltyPeriod'] ?? 'day');
        if ($period !== 'day' && $period !== 'month') {
            $period = 'day';
        }
        $periodsCharged = $period === 'month' ? $monthsElapsed : $daysCharged;

        // Defaults for the fields that only one mode populates, so the return
        // contract below is identical in shape for both.
        $dailyMinor = 0;
        $rateUsed = null;
        $ratePeriod = null;

        if ($type === 'fixed') {
            if ($period === 'month') {
                // FIXED/MONTH. New sub-mode this slice — a flat MWK amount per
                // WHOLE elapsed month late, the month analogue of fixed/day.
                $monthlyRaw = $rules['contributionPenaltyMonthlyAmount'] ?? null;

                // Configured 'fixed' + period 'month' but with no monthly amount
                // set: the group intended to charge something and has not said
                // how much. Never quietly charge 0.
                if ($monthlyRaw === null || $monthlyRaw === '') {
                    throw new RuntimeException(
                        'This group charges a fixed monthly contribution penalty but '
                        . 'contributionPenaltyMonthlyAmount is not set.'
                    );
                }

                try {
                    $dailyMinor = money_to_minor((string) $monthlyRaw);
                } catch (InvalidArgumentException $e) {
                    throw new RuntimeException('contributionPenaltyMonthlyAmount is not a valid money value.');
                }

                $accruedMinor = $dailyMinor * $periodsCharged;
            } else {
                // FIXED/DAY. BYTE-IDENTICAL to this engine's behaviour before this
                // slice: a flat MWK amount per day late. Do not restructure.
                $dailyRaw = $rules['contributionPenaltyDailyAmount'] ?? null;

                // Configured 'fixed' but with no daily amount set: the group intended
                // to charge something and has not said how much. Never quietly
                // charge 0.
                if ($dailyRaw === null || $dailyRaw === '') {
                    throw new RuntimeException(
                        'This group charges a fixed daily contribution penalty but '
                        . 'contributionPenaltyDailyAmount is not set.'
                    );
                }

                try {
                    $dailyMinor = money_to_minor((string) $dailyRaw);
                } catch (InvalidArgumentException $e) {
                    throw new RuntimeException('contributionPenaltyDailyAmount is not a valid money value.');
                }

                $accruedMinor = $dailyMinor * $daysCharged;
            }
        } else {
            // PERCENTAGE MODE.
            //
            // DELIBERATE OWNER DECISION (BL-6(b)) — see the docblock above. The
            // basis is the obligation's FULL amount, not the member's remaining
            // arrears. Do not "simplify" this back to $arrearsMinor.
            //
            //     accrued = obligation x rate% x periodsCharged
            //
            // WHICH RATE: selected by the SAME explicit contributionPenaltyPeriod
            // choice used above — 'day' uses contributionPenaltyDailyRate,
            // 'month' uses contributionPenaltyMonthlyRate. They are never
            // combined — charging both would bill the same lateness twice.
            $rateColumn = $period === 'month' ? 'contributionPenaltyMonthlyRate' : 'contributionPenaltyDailyRate';
            $rateRaw = trim((string) ($rules[$rateColumn] ?? ''));

            // Configured 'percentage' with no usable rate for the configured
            // period: same reasoning as the fixed branch — the group meant to
            // charge and hasn't said how much, so refuse rather than silently
            // charge nothing.
            if ($rateRaw === '') {
                throw new RuntimeException(
                    "This group charges a percentage contribution penalty per {$period} but "
                    . "{$rateColumn} is not set."
                );
            }

            try {
                $rateHundredths = money_rate_to_hundredths($rateRaw);
            } catch (InvalidArgumentException $e) {
                throw new RuntimeException('The contribution penalty rate is not a valid percentage.');
            }

            if ($rateHundredths <= 0) {
                throw new RuntimeException(
                    "This group charges a percentage contribution penalty per {$period} but "
                    . "{$rateColumn} is not set."
                );
            }

            $rateUsed = $rateRaw;
            $ratePeriod = $period;

            // Integer-only, exactly the convention compute_loan_schedule() uses
            // for interest: rate carried in hundredths of a percent, so the
            // divisor is 100 (percent) x 100 (hundredths) = 10000, with one
            // half-up rounding at the very end. No float ever touches money.
            // BL-6(b): $obligationMinor, NOT $arrearsMinor, is the basis.
            $accruedMinor = money_div_round_half_up(
                $obligationMinor * $rateHundredths * $periodsCharged,
                10000
            );
        }

        // Penalties already settled against this payment — paid or waived — have
        // stopped accruing and are facts on the ledger. Netting them off is what
        // stops a member being charged twice for the same overdue days, and is
        // what makes a waiver actually stick on the next read.
        // Summed row-wise in integer minor units, same reasoning as
        // compute_loan_penalty(): an aggregate SQL SUM() comes back as a string of
        // uncertain scale, and coercing it would mean a float touching money.
        // There are only a handful of settlement rows per payment, so the
        // row-wise sum is exact and cheap. No settlement rows can exist without a
        // paymentId (the column doesn't exist until a claim is recorded), so a
        // null paymentId skips the query rather than running it for nothing.
        $settledMinor = 0;
        if ($paymentId !== null && $paymentId !== '') {
            $pdo = getDbConnection();
            $settledStmt = $pdo->prepare(
                'SELECT amountPaid, amountWaived FROM penalty_settlements WHERE paymentId = :paymentId'
            );
            $settledStmt->execute([':paymentId' => $paymentId]);
            foreach ($settledStmt->fetchAll() as $row) {
                $settledMinor += money_to_minor(trim((string) $row['amountPaid']));
                $settledMinor += money_to_minor(trim((string) $row['amountWaived']));
            }
        }

        $outstandingMinor = $accruedMinor - $settledMinor;
        if ($outstandingMinor < 0) {
            $outstandingMinor = 0;
        }

        return [
            // penaltyType/rate/ratePeriod/periodsCharged are ADDITIVE — every
            // pre-existing key keeps its meaning, so callers that only read the
            // fixed-mode fields continue to work unchanged.
            'penaltyType' => $type,
            'rate' => $rateUsed,
            // ratePeriod is the PERCENTAGE rate's period and stays null in
            // fixed mode — unchanged, existing consumers depend on it.
            'ratePeriod' => $ratePeriod,
            // penaltyPeriod is the cadence the engine ACTUALLY charged on, set
            // in BOTH modes. Added because `periodsCharged` is meaningless
            // without it: in fixed mode ratePeriod is null, so a reader had no
            // way to tell 3 days from 3 months and would caption a fixed/month
            // penalty as "3 days late". The loan engine already reports this;
            // the contribution engine did not. Matches compute_loan_penalty().
            'penaltyPeriod' => $period,
            'periodsCharged' => $periodsCharged,
            'dailyAmount' => money_from_minor($dailyMinor),
            'gracePeriodDays' => $graceDays,
            'firstChargeableDay' => $firstChargeable->format('Y-m-d'),
            'daysCharged' => $daysCharged,
            'amountAccrued' => money_from_minor($accruedMinor),
            'amountSettled' => money_from_minor($settledMinor),
            'amountOutstanding' => money_from_minor($outstandingMinor),
            'dueDate' => $dueDay->format('Y-m-d'),
            'asOf' => $asOfDay->format('Y-m-d'),
        ];
    }
}

if (!function_exists('payment_penalty_or_501')) {
    /**
     * Run the penalty engine, mapping its refusal to a 501. The engine throws
     * rather than guessing when a group's penalty config cannot be honoured
     * (percentage penalties, or 'fixed' with no daily amount) — a wrong charge
     * against a real member is worse than a failed request.
     */
    function payment_penalty_or_501(
        ?array $rules,
        ?string $dueDate,
        int $arrearsMinor,
        int $obligationMinor,
        ?string $paymentId = null
    ): array {
        try {
            return compute_contribution_penalty($rules, $dueDate, $arrearsMinor, $obligationMinor, $paymentId);
        } catch (RuntimeException $e) {
            json_error($e->getMessage(), 501);
        }
    }
}

if (!function_exists('payment_penalty_or_refuse')) {
    /**
     * payment_penalty_or_501() for a shared core: the engine's refusal becomes
     * BnRefusal(<same message>, 501) instead of an emitted response.
     */
    function payment_penalty_or_refuse(
        ?array $rules,
        ?string $dueDate,
        int $arrearsMinor,
        int $obligationMinor,
        ?string $paymentId = null
    ): array {
        try {
            return compute_contribution_penalty($rules, $dueDate, $arrearsMinor, $obligationMinor, $paymentId);
        } catch (PDOException $e) {
            // PDOException extends RuntimeException. A database error is a 500,
            // never a refusal, and its text must never reach the client.
            throw $e;
        } catch (RuntimeException $e) {
            throw new BnRefusal($e->getMessage(), 501);
        }
    }
}

// Owner 2026-12-11: every admin role may waive a late fee (loan or contribution), whole or part, with a reason.
const PENALTY_WAIVER_ROLES = ['admin', 'senior_admin', 'treasurer'];

if (!function_exists('penalty_waiver_reason_or_refuse')) {
    /** The waiver's reason from the body: trimmed, 3 to 255 characters, else BnRefusal 422. */
    function penalty_waiver_reason_or_refuse(array $body): string
    {
        $reason = trim(is_string($body['waivedReason'] ?? null) ? $body['waivedReason'] : '');
        $length = mb_strlen($reason, 'UTF-8');
        if ($length < 3 || $length > 255) {
            throw new BnRefusal('Give a reason for the waiver (3 to 255 characters).', 422);
        }
        return $reason;
    }
}

if (!function_exists('penalty_waiver_amount_or_refuse')) {
    /**
     * How much of the outstanding late fee to waive, in minor units. No `amount` (absent or null) = all of it.
     * A part amount must be above zero and at most the outstanding fee, else BnRefusal 422.
     */
    function penalty_waiver_amount_or_refuse(array $body, int $outstandingMinor): int
    {
        if (!array_key_exists('amount', $body) || $body['amount'] === null) {
            return $outstandingMinor;
        }
        try {
            $amountMinor = money_to_minor(payment_money_input_to_string_or_refuse($body['amount']));
        } catch (InvalidArgumentException $e) {
            throw new BnRefusal('Enter the amount to waive, above zero, with at most 2 decimals.', 422);
        }
        if ($amountMinor <= 0) {
            throw new BnRefusal('Enter the amount to waive, above zero, with at most 2 decimals.', 422);
        }
        if ($amountMinor > $outstandingMinor) {
            throw new BnRefusal('You can waive at most ' . money_from_minor($outstandingMinor) . '.', 422);
        }
        return $amountMinor;
    }
}

if (!function_exists('penalty_waiver_self_or_refuse')) {
    /**
     * ONE-ADMIN GROUPS (owner 2026-12-08), applied to waivers: an admin may not waive their OWN late fee while another
     * active admin, senior_admin or treasurer exists (BnRefusal 403). With no other admin it is allowed and the
     * waiver is marked selfWaived (returns true). Call under the group lock.
     */
    function penalty_waiver_self_or_refuse(PDO $pdo, array $caller, string $groupId, string $memberUid): bool
    {
        if ((string) $caller['uid'] !== $memberUid) {
            return false;
        }
        if (payment_other_admin_exists($pdo, $groupId, $memberUid)) {
            throw new BnRefusal('Another admin must waive your own late fee.', 403);
        }
        return true;
    }
}

if (!function_exists('penalty_waiver_audit')) {
    /**
     * The Activity line for one waiver (audit_logs action 'penalty.waived'). entityId is the member whose fee was
     * waived, so the Activity feed shows it on their own row; the loan/payment, amounts and reason are in the JSON.
     */
    function penalty_waiver_audit(
        PDO $pdo,
        array $caller,
        string $groupId,
        string $kind,
        string $memberUid,
        array $ref,
        int $outstandingBeforeMinor,
        int $waivedMinor,
        string $outstandingAfter,
        string $reason,
        bool $selfWaived
    ): void {
        payment_write_audit($pdo, $caller, $groupId, 'pen-waive:' . bin2hex(random_bytes(16)),
            'penalty.waived', 'user', $memberUid,
            ['amountOutstanding' => money_from_minor($outstandingBeforeMinor)],
            array_merge(['kind' => $kind], $ref, [
                'amount' => money_from_minor($waivedMinor),
                'outstandingBefore' => money_from_minor($outstandingBeforeMinor),
                'outstandingAfter' => $outstandingAfter,
                'reason' => $reason,
                'selfWaived' => $selfWaived,
            ]));
    }
}

if (!function_exists('waive_contribution_penalty')) {
    /**
     * POST payments.waivePenalty — forgive the outstanding penalty on a
     * contribution obligation (seed money / monthly contribution / service fee).
     *
     * Any admin role (PENALTY_WAIVER_ROLES, owner 2026-12-11), the whole
     * outstanding fee or a part (`amount`), always with a reason, and one
     * Activity line per waiver.
     *
     * A penalty is never silently zeroed. A waiver is a recorded decision with an
     * author and a reason, written to penalty_settlements (paymentId-scoped,
     * mirroring the loanId-scoped loan-penalty settlement) — which is also what
     * stops the waived days from being charged again on the next read.
     *
     * Scoped to an EXISTING payments row: an obligation that has never had a
     * payment claim recorded has no paymentId to attach a settlement to (the
     * column doesn't exist until a claim is recorded). That mirrors how loan
     * waivers work — a loan always exists once originated; here, a payments row
     * exists once a claim, even a rejected one, has been recorded.
     */
    function waive_contribution_penalty(): void
    {
        $body = read_json_body();
        $paymentId = (string) ($body['paymentId'] ?? '');

        if ($paymentId === '') {
            json_error('paymentId is required.', 422);
        }

        $pdo = getDbConnection();

        $stmt = $pdo->prepare('SELECT * FROM payments WHERE paymentId = :paymentId LIMIT 1');
        $stmt->execute([':paymentId' => $paymentId]);
        $payment = $stmt->fetch();

        if ($payment === false) {
            json_error('Payment not found.', 404);
        }

        $caller = require_role((string) $payment['groupId'], PENALTY_WAIVER_ROLES);

        // C2c: narrowed to the row's member (closed only for a window they were in).
        $rules = payment_member_rules(
            $pdo,
            payment_fetch_rules($pdo, (string) $payment['groupId']),
            (string) $payment['groupId'],
            (string) $payment['uid']
        );
        $dueDate = $payment['dueDate'] === null ? null : (string) $payment['dueDate'];
        // C2c: closed at share-out (owner 2026-12-08) - no late fee to waive.
        if (payment_obligation_closed($rules, $dueDate, payment_obligation_key(
            (string) $payment['paymentType'],
            (int) $payment['year'],
            $payment['month'] === null ? null : (string) $payment['month']
        ))) {
            $dueDate = null;
        }

        $groupId = (string) $payment['groupId'];
        $pdo->beginTransaction();
        try {
            // The group lock every penalty settlement takes; the fee is worked out under it, so two waivers at
            // once can never forgive more than is owed.
            $lockStmt = $pdo->prepare('SELECT groupId FROM `groups` WHERE groupId = :groupId FOR UPDATE');
            $lockStmt->execute([':groupId' => $groupId]);
            $selfWaived = penalty_waiver_self_or_refuse($pdo, $caller, $groupId, (string) $payment['uid']);
            // Re-read the row's arrears under the lock (an approval may have moved them since the read above).
            // BL-6(b): the percentage basis is this row's own FULL obligation (totalAmount), the same snapshot.
            $stmt = $pdo->prepare('SELECT arrears, totalAmount FROM payments WHERE paymentId = :paymentId LIMIT 1');
            $stmt->execute([':paymentId' => $paymentId]);
            $locked = $stmt->fetch();
            $arrearsMinor = money_to_minor(trim((string) $locked['arrears']));
            $obligationMinor = money_to_minor(trim((string) $locked['totalAmount']));

            $penalty = payment_penalty_or_refuse($rules, $dueDate, $arrearsMinor, $obligationMinor, $paymentId);
            $outstandingMinor = money_to_minor($penalty['amountOutstanding']);
            if ($outstandingMinor <= 0) {
                throw new BnRefusal('There is no outstanding penalty on this payment to waive.', 409);
            }
            $reason = penalty_waiver_reason_or_refuse($body);
            $waiveMinor = penalty_waiver_amount_or_refuse($body, $outstandingMinor);

            $settlement = $pdo->prepare(
                'INSERT INTO penalty_settlements '
                . '(groupId, uid, loanId, paymentId, accruedFrom, accruedTo, daysCharged, '
                . 'dailyAmount, amountAccrued, amountPaid, amountWaived, status, waivedReason, '
                . 'settledBy, settledAt, createdAt) '
                . 'VALUES (:groupId, :uid, NULL, :paymentId, :accruedFrom, :accruedTo, :daysCharged, '
                . ":dailyAmount, :amountAccrued, '0.00', :amountWaived, 'waived', :waivedReason, "
                . ':settledBy, NOW(), NOW())'
            );
            $settlement->execute([
                ':groupId' => $payment['groupId'],
                ':uid' => $payment['uid'],
                ':paymentId' => $paymentId,
                ':accruedFrom' => $penalty['firstChargeableDay'],
                ':accruedTo' => $penalty['asOf'],
                ':daysCharged' => $penalty['daysCharged'],
                ':dailyAmount' => $penalty['dailyAmount'],
                ':amountAccrued' => $penalty['amountAccrued'],
                ':amountWaived' => money_from_minor($waiveMinor),
                ':waivedReason' => $reason,
                ':settledBy' => $caller['uid'],
            ]);

            // The fee after the waiver, on the same connection before the commit (it nets the new row off).
            $penaltyAfter = payment_penalty_or_refuse($rules, $dueDate, $arrearsMinor, $obligationMinor, $paymentId);

            penalty_waiver_audit($pdo, $caller, $groupId, 'contribution', (string) $payment['uid'], [
                'paymentId' => $paymentId,
                'paymentType' => (string) $payment['paymentType'],
                'year' => (int) $payment['year'],
                'month' => $payment['month'] === null ? null : (string) $payment['month'],
            ], $outstandingMinor, $waiveMinor, (string) $penaltyAfter['amountOutstanding'], $reason, $selfWaived);

            $pdo->commit();
        } catch (BnRefusal $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            json_error($e->publicMessage, $e->httpCode);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        json_response([
            'paymentId' => $paymentId,
            'penalty' => $penaltyAfter,
        ]);
    }
}

if (!function_exists('payment_rule_amount_minor')) {
    /**
     * What a payment type COSTS, straight from group_rules — never from the
     * client. A client-supplied "what I owe" is not a fact.
     *
     * @return int|null Minor units, or null when the group has not configured it.
     */
    function payment_rule_amount_minor(?array $rules, string $paymentType): ?int
    {
        if ($rules === null) {
            return null;
        }

        $column = [
            'seed_money' => 'seedMoneyAmount',
            'monthly_contribution' => 'monthlyContributionAmount',
            'service_fee' => 'serviceFeeAmount',
        ][$paymentType] ?? null;

        if ($column === null) {
            return null;
        }

        $raw = $rules[$column] ?? null;
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }

        try {
            return money_to_minor(trim((string) $raw));
        } catch (InvalidArgumentException $e) {
            return null;
        }
    }
}

if (!function_exists('payment_due_date')) {
    /**
     * The due date for an obligation, derived from group_rules.
     *
     * The monthly contribution's date is built from monthlyContributionDayOfMonth,
     * clamped to the length of the month so a "day 31" rule does not overflow
     * February into March. When the group has NOT set a day, the obligation falls
     * due on the LAST day of the month — the most lenient reading. An unset rule
     * must never be turned into an earlier due date, because an earlier due date
     * means a bigger penalty for a member the group never actually charged.
     *
     * @return string|null 'Y-m-d H:i:s', or null when the group set no date.
     */
    function payment_due_date(?array $rules, string $paymentType, ?string $month, int $year): ?string
    {
        if ($rules === null) {
            return null;
        }

        if ($paymentType === 'seed_money') {
            $raw = $rules['seedMoneyDueDate'] ?? null;
            return $raw === null || trim((string) $raw) === '' ? null : (string) $raw;
        }

        if ($paymentType === 'service_fee') {
            $raw = $rules['serviceFeeDueDate'] ?? null;
            return $raw === null || trim((string) $raw) === '' ? null : (string) $raw;
        }

        $monthIndex = array_search((string) $month, PAYMENT_MONTHS, true);
        if ($monthIndex === false) {
            return null;
        }

        $firstOfMonth = payment_day(sprintf('%04d-%02d-01', $year, $monthIndex + 1));
        $daysInMonth = (int) $firstOfMonth->format('t');

        $configured = $rules['monthlyContributionDayOfMonth'] ?? null;
        $day = ($configured === null || trim((string) $configured) === '')
            ? $daysInMonth
            : (int) $configured;

        // Clamp into the month. min() before max() would let a 0 through.
        $day = max(1, min($day, $daysInMonth));

        return $firstOfMonth->setDate($year, $monthIndex + 1, $day)->format('Y-m-d H:i:s');
    }
}

if (!function_exists('payment_cycle_months_in_year')) {
    /**
     * The months of $year inside the group's cycle window, with NO today bound:
     * the window payment_cycle_months_to_date() applies, before it cuts the
     * months that have not begun. The sheet grid (SHEETS_PLAN task 5) uses it
     * for which monthly cells may take money at all (future months in the window
     * are advance payments); what is OWED stays payment_cycle_months_to_date().
     *
     * A group that has not set a cycle start date (or set an unparseable one)
     * gets all twelve months.
     *
     * @return string[] month names from PAYMENT_MONTHS, in calendar order
     */
    function payment_cycle_months_in_year(?array $rules, int $year): array
    {
        // The cycle window, as first-of-month boundaries: [start, end).
        $windowStart = null;
        $windowEnd = null;

        $rawStart = $rules['cycleDurationStartDate'] ?? null;
        if ($rawStart !== null && trim((string) $rawStart) !== '') {
            try {
                $windowStart = payment_day((string) $rawStart)->modify('first day of this month');

                $rawEnd = $rules['cycleDurationEndDate'] ?? null;
                $lengthMonths = (int) ($rules['cycleDurationMonths'] ?? 0);
                if ($rawEnd !== null && trim((string) $rawEnd) !== '') {
                    // Inclusive end date -> exclusive first-of-next-month bound.
                    $windowEnd = payment_day((string) $rawEnd)->modify('first day of next month');
                } elseif ($lengthMonths > 0) {
                    $windowEnd = $windowStart->modify('+' . $lengthMonths . ' months');
                }
            } catch (InvalidArgumentException $e) {
                // An unparseable cycle date must not silently narrow the window
                // to nothing — fall back to the unbounded (year-only) reading.
                $windowStart = null;
                $windowEnd = null;
            }
        }

        $months = [];
        foreach (PAYMENT_MONTHS as $index => $name) {
            $monthStart = payment_day(sprintf('%04d-%02d-01', $year, $index + 1));

            if ($windowStart !== null && $monthStart < $windowStart) {
                continue; // before the cycle started
            }
            if ($windowEnd !== null && $monthStart >= $windowEnd) {
                break; // after the cycle ended
            }

            $months[] = $name;
        }

        return $months;
    }
}

if (!function_exists('payment_cycle_months_to_date')) {
    /**
     * The months of $year the group's monthly contribution is ACTUALLY owed for,
     * up to today. THE OBLIGATION CLOCK — every "what is owed" figure hangs off
     * this list.
     *
     * Bounded at both ends, and both bounds invent or erase real debt:
     *
     *   - the CYCLE START. A group whose cycle began in July owes nothing for
     *     January-June: those months pre-date the group's own rules. Counting
     *     them fabricates arrears no rule ever created.
     *   - TODAY. A month that has not begun cannot be owed. The previous
     *     all-twelve-months loop charged members in July for the following
     *     December, which is how payments.groupArrears came to report 750,000
     *     against a group whose real position was 220,000.
     *   - the CYCLE END, when the group set one: obligations stop with the cycle.
     *   - a SETTLED SHARE-OUT (C2c, owner 2026-12-08): a month whose due day
     *     falls inside a settled window is closed (payment_obligation_closed).
     *
     * A group that has not set a cycle start date falls back to
     * January..current month — still bounded at today, never into the future.
     *
     * @return string[] month names from PAYMENT_MONTHS, in calendar order
     */
    function payment_cycle_months_to_date(?array $rules, int $year, bool $includeClosed = false): array
    {
        $today = payment_day(date('Y-m-d'));

        // The cycle window (payment_cycle_months_in_year), cut at today. The
        // window list is in calendar order, so the first month that has not
        // begun ends it — and neither has any later month.
        $months = [];
        foreach (payment_cycle_months_in_year($rules, $year) as $name) {
            $index = (int) array_search($name, PAYMENT_MONTHS, true);
            $monthStart = payment_day(sprintf('%04d-%02d-01', $year, $index + 1));

            if ($monthStart > $today) {
                break;
            }
            // C2c: closed at share-out (owner 2026-12-08) - not owed any more.
            // $includeClosed: a money-RECEIVED chart that must keep every month.
            if (!$includeClosed && payment_month_closed($rules, $name, $year)) {
                continue;
            }

            $months[] = $name;
        }

        return $months;
    }
}

if (!function_exists('payment_overdue_months')) {
    /**
     * The subset of payment_cycle_months_to_date() whose DUE DATE has passed —
     * i.e. genuinely late, not merely outstanding.
     *
     * The distinction is the whole point: on the 25th of a month whose
     * contribution falls due on the 31st, the money is owed but nobody is late.
     * Arrears means late. Calling a member "behind" for a month that has not
     * come due is an accusation the rules do not support.
     *
     * @return string[] month names, in calendar order
     */
    function payment_overdue_months(?array $rules, int $year): array
    {
        $today = payment_day(date('Y-m-d'));
        $overdue = [];

        foreach (payment_cycle_months_to_date($rules, $year) as $name) {
            $due = payment_due_date($rules, 'monthly_contribution', $name, $year);
            if ($due === null) {
                continue; // no deadline configured -> nothing can be late
            }
            try {
                if (payment_day($due) < $today) {
                    $overdue[] = $name;
                }
            } catch (InvalidArgumentException $e) {
                continue;
            }
        }

        return $overdue;
    }
}

if (!function_exists('payment_one_off_is_late')) {
    /**
     * Is a one-off obligation (seed money, service fee) LATE, given its due date?
     *
     * Same clock and the same comparison as payment_overdue_months(): late once
     * the due DAY is before today (due today = owed, not late). Unlike a month,
     * a one-off with NO due date is due from the moment the cycle opens, so null
     * means late (the long-standing behaviour). An unparseable date is treated
     * the same way (rules.update validates dates, so this cannot normally occur).
     */
    function payment_one_off_is_late(?string $dueDate): bool
    {
        if ($dueDate === null || trim($dueDate) === '') {
            return true;
        }
        try {
            return payment_day($dueDate) < payment_day(date('Y-m-d'));
        } catch (InvalidArgumentException $e) {
            return true;
        }
    }
}

if (!function_exists('payment_penalty_due_date')) {
    /**
     * The due date a PENALTY may be charged from for one obligation, or null when
     * no penalty can apply. The single source both record_payment() and
     * approve_payment() use, so the penalty an admin is quoted when recording is
     * the same penalty that gets settled when approving.
     *
     * Two ways it returns null, and both mean "nothing can be late":
     *
     *   - the group configured no due date for this type (seed money / service
     *     fee with a blank date). The engine already treats a null dueDate as
     *     unscheduled; this just makes that explicit at the call site.
     *   - the obligation is a monthly contribution for a month OUTSIDE the
     *     group's cycle (see payment_cycle_months_to_date). A month the cycle
     *     never raised was never owed, so it cannot be late — quoting a penalty
     *     on it would invent a charge no rule created.
     *   - the obligation is CLOSED at a settled share-out (C2c).
     */
    function payment_penalty_due_date(
        ?array $rules,
        string $paymentType,
        ?string $month,
        int $year
    ): ?string {
        if ($paymentType === 'monthly_contribution') {
            if ($month === null || !in_array($month, payment_cycle_months_to_date($rules, $year), true)) {
                return null;
            }
        } elseif (payment_one_off_closed($rules, $paymentType, $year)) {
            // C2c: closed at share-out (owner 2026-12-08) - no late fee.
            return null;
        }

        return payment_due_date($rules, $paymentType, $month, $year);
    }
}

if (!function_exists('payment_settled_minor')) {
    /**
     * How much VERIFIED money a member has put against one obligation.
     *
     * Only approved/completed rows count. A pending claim is an assertion and a
     * rejected one is a refusal; neither buys any standing.
     *
     * Summed row-wise in integer minor units rather than with SQL SUM(): an
     * aggregate comes back as a string of uncertain scale, and coercing it would
     * mean a float touching money.
     */
    function payment_settled_minor(
        PDO $pdo,
        string $groupId,
        string $uid,
        string $paymentType,
        ?int $year = null,
        ?string $month = null,
        bool $forUpdate = false
    ): int {
        $sql = 'SELECT amountPaid FROM payments '
            . 'WHERE groupId = :groupId AND uid = :uid AND paymentType = :paymentType '
            . "AND approvalStatus IN ('approved', 'completed')";
        $params = [
            ':groupId' => $groupId,
            ':uid' => $uid,
            ':paymentType' => $paymentType,
        ];

        if ($year !== null) {
            $sql .= ' AND year = :year';
            $params[':year'] = $year;
        }
        if ($month !== null) {
            $sql .= ' AND month = :month';
            $params[':month'] = $month;
        }
        // Locking read for a caller inside its own transaction (SHEETS_PLAN SC4).
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $settledMinor = 0;
        foreach ($stmt->fetchAll() as $row) {
            $settledMinor += money_to_minor(trim((string) $row['amountPaid']));
        }

        return $settledMinor;
    }
}

if (!function_exists('payment_fetch_row')) {
    /**
     * The existing obligation row for (group, member, type, year, month), or null.
     * month is NULL for everything except a monthly contribution, so the two cases
     * need different SQL — the difference is a literal in text we control, never
     * caller input.
     */
    function payment_fetch_row(
        PDO $pdo,
        string $groupId,
        string $uid,
        string $paymentType,
        int $year,
        ?string $month,
        bool $forUpdate = false
    ): ?array {
        $base = 'SELECT * FROM payments '
            . 'WHERE groupId = :groupId AND uid = :uid AND paymentType = :paymentType AND year = :year ';
        $params = [
            ':groupId' => $groupId,
            ':uid' => $uid,
            ':paymentType' => $paymentType,
            ':year' => $year,
        ];
        // Locking read for a caller inside its own transaction (SHEETS_PLAN SC4).
        $lock = $forUpdate ? ' FOR UPDATE' : '';

        if ($month === null) {
            $stmt = $pdo->prepare($base . 'AND month IS NULL LIMIT 1' . $lock);
        } else {
            $stmt = $pdo->prepare($base . 'AND month = :month LIMIT 1' . $lock);
            $params[':month'] = $month;
        }

        $stmt->execute($params);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }
}

if (!function_exists('payment_fetch_member')) {
    /**
     * A member row in a group, or null. The caller decides whether a missing or
     * inactive member is a 404 or a 409.
     */
    function payment_fetch_member(PDO $pdo, string $groupId, string $uid): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT groupId, uid, fullName, email, role, status, seedMoneyPaid, '
            . 'monthlyContributionsCurrent, eligibleForLoan '
            . 'FROM members WHERE groupId = :groupId AND uid = :uid LIMIT 1'
        );
        $stmt->execute([
            ':groupId' => $groupId,
            ':uid' => $uid,
        ]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }
}

if (!function_exists('payment_recompute_member_flags')) {
    /**
     * Re-derive a member's standing FROM THE LEDGER and write it back.
     *
     * These three flags decide whether someone may borrow the group's money, so
     * they are NEVER incremented and never inferred from the payment being
     * approved. Every one of them is re-derived here with a fresh query against
     * the rows that actually exist. A stale flag lends real cash to someone who
     * has not paid.
     *
     *   seedMoneyPaid  — verified seed money >= the group's seedMoneyAmount.
     *   monthlyContributionsCurrent — no monthly obligation in the current year is
     *                    both past its due date and still unsettled.
     *   eligibleForLoan — both of the above. Strict AND: a group that sets
     *                    seedMoneyMustBeFullyPaid is asking for exactly this, and
     *                    for a group that does not, the strict rule is the one that
     *                    cannot over-lend. Erring toward NOT lending is the only
     *                    safe direction to err in.
     *
     * @return array{seedMoneyPaid:int, monthlyContributionsCurrent:int, eligibleForLoan:int}
     */
    function payment_recompute_member_flags(
        PDO $pdo,
        string $groupId,
        string $uid,
        ?array $rules
    ): array {
        // C2c: closed only for a share-out window this member was in.
        $rules = payment_member_rules($pdo, $rules, $groupId, $uid);

        // --- seedMoneyPaid, from the seed_money rows. ---
        $seedRequired = (int) ($rules['seedMoneyRequired'] ?? 0) === 1;
        $seedDueMinor = payment_rule_amount_minor($rules, 'seed_money');

        // C2c: closed at share-out (owner 2026-12-08). A closed seed obligation
        // is not outstanding: seedMoneyPaid stays the truth about the money,
        // but it no longer blocks eligibility.
        $seedClosed = false;
        if (!$seedRequired || $seedDueMinor === null || $seedDueMinor <= 0) {
            // The group asks for no seed money, so there is none outstanding.
            $seedMoneyPaid = 1;
        } else {
            $seedPaidMinor = payment_settled_minor($pdo, $groupId, $uid, 'seed_money');
            $seedMoneyPaid = $seedPaidMinor >= $seedDueMinor ? 1 : 0;
            $seedClosed = payment_one_off_closed($rules, 'seed_money', (int) date('Y'));
        }

        // --- monthlyContributionsCurrent, from the monthly_contribution rows. ---
        // A row counts as BEHIND when its due date has passed and it is either
        // still in arrears or still awaiting approval. An unverified claim does not
        // make a member current: if a pending row could clear this flag, anyone
        // could unlock a loan by uploading a photo of nothing.
        // C2c: a row whose due day lies in a settled share-out window is closed
        // and never counts as behind (filtered below, on the row's own dueDate).
        $behindStmt = $pdo->prepare(
            'SELECT dueDate, year, month FROM payments '
            . "WHERE groupId = :groupId AND uid = :uid AND paymentType = 'monthly_contribution' "
            . 'AND year = :year AND dueDate < :today '
            . "AND (arrears > 0 OR approvalStatus IN ('unpaid', 'pending', 'rejected'))"
        );
        $behindStmt->execute([
            ':groupId' => $groupId,
            ':uid' => $uid,
            ':year' => (int) date('Y'),
            ':today' => payment_day('now')->format('Y-m-d H:i:s'),
        ]);
        $behind = 0;
        foreach ($behindStmt->fetchAll() as $behindRow) {
            if (!payment_obligation_closed($rules, (string) $behindRow['dueDate'], payment_obligation_key(
                'monthly_contribution',
                (int) $behindRow['year'],
                $behindRow['month'] === null ? null : (string) $behindRow['month']
            ))) {
                $behind++;
            }
        }
        $monthlyCurrent = $behind === 0 ? 1 : 0;

        $eligible = (($seedMoneyPaid === 1 || $seedClosed) && $monthlyCurrent === 1) ? 1 : 0;

        $update = $pdo->prepare(
            'UPDATE members SET seedMoneyPaid = :seedMoneyPaid, '
            . 'monthlyContributionsCurrent = :monthlyCurrent, eligibleForLoan = :eligible '
            . 'WHERE groupId = :groupId AND uid = :uid'
        );
        $update->execute([
            ':seedMoneyPaid' => $seedMoneyPaid,
            ':monthlyCurrent' => $monthlyCurrent,
            ':eligible' => $eligible,
            ':groupId' => $groupId,
            ':uid' => $uid,
        ]);

        return [
            'seedMoneyPaid' => $seedMoneyPaid,
            'monthlyContributionsCurrent' => $monthlyCurrent,
            'eligibleForLoan' => $eligible,
        ];
    }
}

if (!function_exists('list_payments')) {
    /**
     * GET payments.list — the group's payment rows, each with its LIVE penalty.
     *
     * A plain member sees ONLY their own rows, and the restriction is applied IN
     * THE SQL. That is an authorization boundary, not a display filter: rows a
     * member may not see are never loaded, so they cannot leak through a response
     * shape, an error, or a later refactor.
     */
    function list_payments(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        $caller = require_role($groupId, PAYMENT_ANY_MEMBER_ROLES);

        $sql = 'SELECT * FROM payments WHERE groupId = :groupId';
        $params = [':groupId' => $groupId];

        if (isset($_GET['year']) && $_GET['year'] !== '') {
            $year = (int) $_GET['year'];
            if ($year < 2000 || $year > 2100) {
                json_error('year is not a valid year.', 422);
            }
            $sql .= ' AND year = :year';
            $params[':year'] = $year;
        }

        // THE AUTHORIZATION BOUNDARY. Not a UI filter.
        if ($caller['role'] === 'member') {
            $sql .= ' AND uid = :uid';
            $params[':uid'] = $caller['uid'];
        }

        $sql .= ' ORDER BY year DESC, createdAt DESC';

        $pdo = getDbConnection();
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $rules = payment_fetch_rules($pdo, $groupId);
        // C2c: each row is judged with its own member's windows.
        $joinedByUid = payment_member_joined_map($pdo, $groupId);

        $payments = [];
        $collectedVerifiedMinor = 0;
        $arrearsTotalMinor = 0;
        $penaltyAccruedMinor = 0;
        // J5: pending is disjoint from verifiedCollected's ['approved','completed']
        // status set below — a row is counted in exactly one of the two.
        $pendingMinor = 0;
        foreach ($stmt->fetchAll() as $row) {
            // C2c: closed at share-out (owner 2026-12-08). Derived on read, the
            // row is not changed: nothing owed, no late fee, history label.
            // Only a row with money still unpaid is closed; a fully paid row
            // keeps its own status.
            $closed = money_to_minor(trim((string) $row['arrears'])) > 0
                && payment_obligation_closed(
                    payment_rules_for_member($rules, $joinedByUid[(string) $row['uid']] ?? null, (string) $row['uid']),
                    $row['dueDate'] === null ? null : (string) $row['dueDate'],
                    payment_obligation_key(
                        (string) $row['paymentType'],
                        (int) $row['year'],
                        $row['month'] === null ? null : (string) $row['month']
                    )
                );
            $row['closed'] = $closed;
            $row['statusLabel'] = $closed ? PAYMENT_CLOSED_LABEL : null;
            if ($closed) {
                $row['arrears'] = '0.00';
            }

            $arrearsMinor = money_to_minor(trim((string) $row['arrears']));
            // BL-6(b): this row's own FULL obligation (totalAmount) — the same
            // snapshot that produced this row's persisted arrears.
            $obligationMinor = money_to_minor(trim((string) $row['totalAmount']));

            // Computed on read — the charge grows every night and nothing stores it.
            $row['penalty'] = payment_penalty_or_501(
                $rules,
                $row['dueDate'] === null || $closed ? null : (string) $row['dueDate'],
                $arrearsMinor,
                $obligationMinor,
                (string) $row['paymentId']
            );

            if (in_array((string) $row['approvalStatus'], ['approved', 'completed'], true)) {
                $collectedVerifiedMinor += money_to_minor(trim((string) $row['amountPaid']));
            }
            if ((string) $row['approvalStatus'] === 'pending') {
                $pendingMinor += money_to_minor(trim((string) $row['amountPaid']));
            }
            $arrearsTotalMinor += $arrearsMinor;
            // amountOutstanding, not amountAccrued: a waived/paid penalty must not
            // keep inflating this summary once it has been settled — this is the
            // direct consequence of adding settlement netting above. The field
            // name (penaltyAccrued) is kept stable for existing API consumers;
            // only the VALUE now reflects what is actually still outstanding.
            $penaltyAccruedMinor += money_to_minor(trim((string) $row['penalty']['amountOutstanding']));

            $payments[] = $row;
        }

        json_response([
            'payments' => $payments,
            'summary' => [
                'verifiedCollected' => money_from_minor($collectedVerifiedMinor),
                'arrears' => money_from_minor($arrearsTotalMinor),
                'penaltyAccrued' => money_from_minor($penaltyAccruedMinor),
                'totalArrears' => money_from_minor($arrearsTotalMinor + $penaltyAccruedMinor),
                // J5: sum of this SAME loop's 'pending'-status rows only — lets the
                // member page read this total instead of summing pending amountPaid
                // client-side.
                'pending' => money_from_minor($pendingMinor),
            ],
        ]);
    }
}

if (!function_exists('payment_obligations_summary_minor')) {
    /**
     * Pure summation over already-computed obligation detail (seed money,
     * each month, service fee) into totals in integer minor units.
     *
     * Extracted out of my_obligations() so the same totals math can be reused
     * by member_arrears_penalties_minor() below (loans.php's eligibility
     * check needs the identical arrears/penalty totals a member sees on
     * payments.obligations) without duplicating the arithmetic in two places.
     *
     * Each detail row's 'amountPaid'/'arrears'/penalty 'amountOutstanding' is a
     * formatted decimal string (money_from_minor of an int already computed by
     * the caller); round-tripping it through money_to_minor here is an
     * identity operation, not new arithmetic.
     *
     * A month row may carry `counts => false` (see payment_cycle_months_to_date):
     * a month outside the group's cycle, or one that has not begun. MONEY PAID
     * ALWAYS COUNTS — it is real cash the member handed over, whatever month it
     * was labelled — but a month that was never owed contributes NO arrears and
     * NO penalty. Absent key means true, so callers passing only due months are
     * unaffected.
     */
    function payment_obligations_summary_minor(array $seed, array $months, ?array $serviceFee): array
    {
        $contributedMinor = money_to_minor(trim((string) $seed['amountPaid']));
        $penaltyAccruedMinor = money_to_minor(trim((string) $seed['penalty']['amountOutstanding']));
        $seedContributedMinor = money_to_minor(trim((string) $seed['amountPaid']));
        $monthlyContributedMinor = 0;
        $feeContributedMinor = 0;

        // Seed money is owed from the moment the cycle opens, but LATE only once
        // its due date has passed (payment_one_off_is_late). Absent key means
        // overdue, so a caller that does not say keeps the old behaviour.
        $seedArrearsMinor = money_to_minor(trim((string) $seed['arrears']));
        $arrearsMinor = $seedArrearsMinor;
        $overdueMinor = ($seed['overdue'] ?? true) === true ? $seedArrearsMinor : 0;

        foreach ($months as $monthRow) {
            $paidMinor = money_to_minor(trim((string) $monthRow['amountPaid']));
            $contributedMinor += $paidMinor;
            $monthlyContributedMinor += $paidMinor;

            // A month the cycle never raised owes nothing and can penalise
            // nothing — but the cash paid against it above still counts.
            if (($monthRow['counts'] ?? true) !== true) {
                continue;
            }

            $rowArrearsMinor = money_to_minor(trim((string) $monthRow['arrears']));
            $arrearsMinor += $rowArrearsMinor;
            $penaltyAccruedMinor += money_to_minor(trim((string) $monthRow['penalty']['amountOutstanding']));

            // Outstanding vs LATE. A month that has not passed its due date is
            // owed but not overdue — absent key means overdue, so callers that
            // pass only past-due months are unaffected.
            if (($monthRow['overdue'] ?? true) === true) {
                $overdueMinor += $rowArrearsMinor;
            }
        }

        if ($serviceFee !== null) {
            $feeArrearsMinor = money_to_minor(trim((string) $serviceFee['arrears']));
            $contributedMinor += money_to_minor(trim((string) $serviceFee['amountPaid']));
            $arrearsMinor += $feeArrearsMinor;
            // Same rule as seed money: owed always, overdue once its due date passed.
            if (($serviceFee['overdue'] ?? true) === true) {
                $overdueMinor += $feeArrearsMinor;
            }
            $penaltyAccruedMinor += money_to_minor(trim((string) $serviceFee['penalty']['amountOutstanding']));
            $feeContributedMinor = money_to_minor(trim((string) $serviceFee['amountPaid']));
        }

        return [
            'contributedMinor' => $contributedMinor,
            // OUTSTANDING — everything owed, whether or not it is late yet.
            'arrearsMinor' => $arrearsMinor,
            // LATE — the subset past its due date. This is the figure that
            // reconciles with payments.groupArrears and the one that should
            // ever gate anything.
            'overdueMinor' => $overdueMinor,
            'penaltyAccruedMinor' => $penaltyAccruedMinor,
            'seedContributedMinor' => $seedContributedMinor,
            'monthlyContributedMinor' => $monthlyContributedMinor,
            'feeContributedMinor' => $feeContributedMinor,
        ];
    }
}

if (!function_exists('member_arrears_penalties_minor')) {
    /**
     * A member's outstanding contribution arrears + accrued penalties, in
     * integer minor units, for the CURRENT year — the same figures
     * my_obligations() shows that member under payments.obligations, computed
     * from the same primitives (payment_rule_amount_minor, payment_settled_minor,
     * payment_due_date, payment_penalty_or_501) so the two can never disagree.
     *
     * Used by loans.php's loan eligibility gate/preview — a member's loan
     * standing depends on whether they are current on contributions.
     *
     * $refuse = true (payments.compliance follow-up table): the penalty engine's
     * refusal is thrown as BnRefusal instead of ending the request with a 501.
     * Default false keeps loans.php's behaviour exactly.
     *
     * @return array{arrearsMinor: int, penaltiesMinor: int}
     */
    function member_arrears_penalties_minor(string $groupId, string $uid, bool $refuse = false): array
    {
        $penaltyFn = $refuse ? 'payment_penalty_or_refuse' : 'payment_penalty_or_501';
        $pdo = getDbConnection();
        // C2c: closed only for a share-out window this member was in.
        $rules = payment_member_rules($pdo, payment_fetch_rules($pdo, $groupId), $groupId, $uid);
        $year = (int) date('Y');

        // --- Seed money. ---
        $seedDueMinor = payment_rule_amount_minor($rules, 'seed_money');
        $seedPaidMinor = payment_settled_minor($pdo, $groupId, $uid, 'seed_money');
        // C2c: closed at share-out (owner 2026-12-08) - nothing owed, no late fee.
        $seedClosed = payment_one_off_closed($rules, 'seed_money', $year);
        $seedArrearsMinor = ($seedDueMinor === null || $seedClosed) ? 0 : max(0, $seedDueMinor - $seedPaidMinor);
        $seedDueDate = payment_due_date($rules, 'seed_money', null, $year);
        $seedRow = payment_fetch_row($pdo, $groupId, $uid, 'seed_money', $year, null);

        $seed = [
            'overdue' => !$seedClosed && payment_one_off_is_late($seedDueDate),
            'amountPaid' => money_from_minor($seedPaidMinor),
            'arrears' => money_from_minor($seedArrearsMinor),
            // BL-6(b): the percentage basis is the payment type's rule cost —
            // the same $seedDueMinor that produced $seedArrearsMinor above, so
            // arrears and obligation basis are always the same snapshot.
            'penalty' => $penaltyFn(
                $rules,
                $seedDueDate,
                $seedArrearsMinor,
                $seedDueMinor ?? 0,
                $seedRow === null ? null : (string) $seedRow['paymentId']
            ),
        ];

        // --- Monthly contributions. ---
        $monthlyDueMinor = payment_rule_amount_minor($rules, 'monthly_contribution');
        $months = [];
        // Only the cycle's months so far are owed — see payment_cycle_months_to_date().
        $cycleMonths = payment_cycle_months_to_date($rules, $year);
        $overdueMonths = payment_overdue_months($rules, $year);

        foreach (PAYMENT_MONTHS as $month) {
            $paidMinor = payment_settled_minor($pdo, $groupId, $uid, 'monthly_contribution', $year, $month);
            $arrearsMinor = $monthlyDueMinor === null ? 0 : max(0, $monthlyDueMinor - $paidMinor);
            $dueDate = payment_due_date($rules, 'monthly_contribution', $month, $year);
            $row = payment_fetch_row($pdo, $groupId, $uid, 'monthly_contribution', $year, $month);

            $months[] = [
                'counts' => in_array($month, $cycleMonths, true),
                'overdue' => in_array($month, $overdueMonths, true),
                'amountPaid' => money_from_minor($paidMinor),
                'arrears' => money_from_minor($arrearsMinor),
                // BL-6(b): full obligation basis = $monthlyDueMinor, same source
                // as $arrearsMinor above.
                //
                // payment_penalty_due_date, NOT $dueDate: a month outside the
                // group's cycle was never owed, so it shows NO penalty here —
                // the same gate record_payment()/approve_payment() apply. Showing
                // a penalty the server would then refuse to collect is how the
                // admin modal ends up quoting a figure that cannot be paid.
                'penalty' => $penaltyFn(
                    $rules,
                    payment_penalty_due_date($rules, 'monthly_contribution', $month, $year),
                    $arrearsMinor,
                    $monthlyDueMinor ?? 0,
                    $row === null ? null : (string) $row['paymentId']
                ),
            ];
        }

        // --- Service fee. ---
        $serviceFee = null;
        if ((int) ($rules['serviceFeeRequired'] ?? 0) === 1) {
            $feeDueMinor = payment_rule_amount_minor($rules, 'service_fee');
            $feePaidMinor = payment_settled_minor($pdo, $groupId, $uid, 'service_fee', $year);
            $feeClosed = payment_one_off_closed($rules, 'service_fee', $year); // C2c
            $feeArrearsMinor = ($feeDueMinor === null || $feeClosed) ? 0 : max(0, $feeDueMinor - $feePaidMinor);
            $feeDueDate = payment_due_date($rules, 'service_fee', null, $year);
            $feeRow = payment_fetch_row($pdo, $groupId, $uid, 'service_fee', $year, null);

            $serviceFee = [
                'overdue' => !$feeClosed && payment_one_off_is_late($feeDueDate),
                'amountPaid' => money_from_minor($feePaidMinor),
                'arrears' => money_from_minor($feeArrearsMinor),
                // BL-6(b): full obligation basis = $feeDueMinor, same source as
                // $feeArrearsMinor above.
                'penalty' => $penaltyFn(
                    $rules,
                    $feeDueDate,
                    $feeArrearsMinor,
                    $feeDueMinor ?? 0,
                    $feeRow === null ? null : (string) $feeRow['paymentId']
                ),
            ];
        }

        $summary = payment_obligations_summary_minor($seed, $months, $serviceFee);

        // OVERDUE, not outstanding. This feeds loans.php's eligibility gate, and
        // a contribution that has not reached its due date is not a default —
        // refusing someone a loan on the 25th for money due on the 31st would be
        // the app inventing a rule the group never wrote.
        return [
            'arrearsMinor' => $summary['overdueMinor'],
            'penaltiesMinor' => $summary['penaltyAccruedMinor'],
        ];
    }
}

if (!function_exists('my_obligations')) {
    /**
     * GET payments.obligations — "what do I owe, right now".
     *
     * For the CALLER ONLY. Everything owed is derived from group_rules; the rows
     * only say what has been paid against it. An obligation with no row yet is
     * still an obligation — a member who has never paid owes the full amount, and
     * showing them nothing would be a lie.
     *
     * Paid figures count VERIFIED money only. A pending claim is shown separately
     * so the member can see it is awaiting approval, but it never reduces what
     * they owe until an admin says the cash arrived.
     */
    function my_obligations(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        $caller = require_role($groupId, PAYMENT_ANY_MEMBER_ROLES);

        $pdo = getDbConnection();
        $rules = payment_fetch_rules($pdo, $groupId);

        // Defaults to the CALLER's own obligations. An admin/treasurer recording a
        // payment on a member's behalf needs to see what THAT member owes, so an
        // explicit uid is honoured — but ONLY for an admin-equivalent role. A plain
        // member passing someone else's uid is refused, never silently ignored.
        // Same privilege rule as record_payment()'s targetUid.
        $uid = (string) $caller['uid'];
        $requested = $_GET['uid'] ?? null;
        if (is_string($requested) && trim($requested) !== '' && trim($requested) !== (string) $caller['uid']) {
            if (!in_array((string) $caller['role'], PAYMENT_ADMIN_ROLES, true)) {
                json_error('You may only view your own obligations.', 403);
            }
            $uid = trim($requested);
            // The uid must be a real member of THIS group — never an arbitrary uid.
            // payment_fetch_member() returns null (it does not throw), so check it.
            if (payment_fetch_member($pdo, $groupId, $uid) === null) {
                json_error('That member is not in this group.', 404);
            }
        }
        // C2c: closed only for a share-out window this member was in.
        $rules = payment_member_rules($pdo, $rules, $groupId, $uid);

        // Defaults to the current year. An explicit year lets an overview page ask
        // "what was outstanding in 2025?" — the obligation figures are derived from
        // the ledger for that year, so a past cycle can be reviewed rather than
        // being invisible. Bounded, like list_payments' year param.
        $year = (int) date('Y');
        if (isset($_GET['year']) && $_GET['year'] !== '') {
            $year = (int) $_GET['year'];
            if ($year < 2000 || $year > 2100) {
                json_error('Invalid year.', 422);
            }
        }

        // --- Seed money. ---
        $seedDueMinor = payment_rule_amount_minor($rules, 'seed_money');
        $seedPaidMinor = payment_settled_minor($pdo, $groupId, $uid, 'seed_money');
        // C2c: closed at share-out (owner 2026-12-08) - nothing owed, no late fee.
        $seedClosed = payment_one_off_closed($rules, 'seed_money', $year);
        $seedArrearsMinor = ($seedDueMinor === null || $seedClosed) ? 0 : max(0, $seedDueMinor - $seedPaidMinor);
        $seedDueDate = payment_due_date($rules, 'seed_money', null, $year);
        $seedRow = payment_fetch_row($pdo, $groupId, $uid, 'seed_money', $year, null);

        $seed = [
            'required' => (int) ($rules['seedMoneyRequired'] ?? 0) === 1,
            'configured' => $seedDueMinor !== null,
            'totalAmount' => money_from_minor($seedDueMinor ?? 0),
            'amountPaid' => money_from_minor($seedPaidMinor),
            'arrears' => money_from_minor($seedArrearsMinor),
            'dueDate' => $seedDueDate,
            'overdue' => !$seedClosed && payment_one_off_is_late($seedDueDate),
            // C2c: closed at share-out - not owed, no late fee. The label is
            // only for money NOT paid: a fully paid obligation stays "paid".
            'closed' => $seedClosed && $seedPaidMinor < ($seedDueMinor ?? 0),
            'statusLabel' => $seedClosed && $seedPaidMinor < ($seedDueMinor ?? 0) ? PAYMENT_CLOSED_LABEL : null,
            // BL-6(b): obligation basis = $seedDueMinor, same source as
            // $seedArrearsMinor above.
            'penalty' => payment_penalty_or_501(
                $rules,
                $seedDueDate,
                $seedArrearsMinor,
                $seedDueMinor ?? 0,
                $seedRow === null ? null : (string) $seedRow['paymentId']
            ),
        ];

        // --- Monthly contributions, month by month across the current year. ---
        // The full year is still RETURNED, so the member sees the whole
        // schedule, but only the cycle's months so far are OWED — each row
        // carries `counts` and the summary honours it.
        $monthlyDueMinor = payment_rule_amount_minor($rules, 'monthly_contribution');
        $months = [];
        $cycleMonths = payment_cycle_months_to_date($rules, $year);
        $overdueMonths = payment_overdue_months($rules, $year);
        // The cycle window with no today bound. `counts` alone cannot tell a
        // month the cycle never raised from one it raises later (both false),
        // and the screens need that for "next payment" and paying ahead.
        $windowMonths = payment_cycle_months_in_year($rules, $year);

        foreach (PAYMENT_MONTHS as $month) {
            $paidMinor = payment_settled_minor(
                $pdo,
                $groupId,
                $uid,
                'monthly_contribution',
                $year,
                $month
            );
            $dueDate = payment_due_date($rules, 'monthly_contribution', $month, $year);
            // C2c: a month closed at share-out owes nothing (owner 2026-12-08).
            $monthClosed = payment_obligation_closed(
                $rules,
                $dueDate,
                payment_obligation_key('monthly_contribution', $year, $month)
            );
            $arrearsMinor = ($monthlyDueMinor === null || $monthClosed) ? 0 : max(0, $monthlyDueMinor - $paidMinor);
            // The label / flags only for money NOT paid: a fully paid month of
            // a shared-out cycle stays an ordinary paid month.
            $monthClosedUnpaid = $monthClosed && $paidMinor < ($monthlyDueMinor ?? 0);

            $row = payment_fetch_row($pdo, $groupId, $uid, 'monthly_contribution', $year, $month);

            $months[] = [
                'month' => $month,
                // Whether this month is inside the group's cycle and has begun.
                // A false row is shown but owes nothing — see the summary.
                'counts' => in_array($month, $cycleMonths, true),
                // Whether the month is inside the cycle window at all, begun
                // or not. False = never owed ("Not in cycle"); true with
                // counts false = a later cycle month (may be paid ahead).
                // C2c: a closed month is not a cycle month any more (never
                // "next payment", never paid ahead).
                'inCycle' => !$monthClosedUnpaid && in_array($month, $windowMonths, true),
                'closed' => $monthClosedUnpaid,
                'statusLabel' => $monthClosedUnpaid ? PAYMENT_CLOSED_LABEL : null,
                // Whether it is also past its due date, i.e. genuinely late.
                'overdue' => in_array($month, $overdueMonths, true),
                'totalAmount' => money_from_minor($monthlyDueMinor ?? 0),
                'amountPaid' => money_from_minor($paidMinor),
                'arrears' => money_from_minor($arrearsMinor),
                'dueDate' => $dueDate,
                'approvalStatus' => $row === null ? 'unpaid' : (string) $row['approvalStatus'],
                // BL-6(b): obligation basis = $monthlyDueMinor, same source as
                // $arrearsMinor above.
                //
                // payment_penalty_due_date, NOT $dueDate: a month outside the
                // group's cycle was never owed, so it carries NO penalty — the
                // same gate record_payment()/approve_payment() apply. The record
                // modal reads this object to quote the penalty it will collect,
                // so a figure here that the server would refuse is a trap.
                'penalty' => payment_penalty_or_501(
                    $rules,
                    payment_penalty_due_date($rules, 'monthly_contribution', $month, $year),
                    $arrearsMinor,
                    $monthlyDueMinor ?? 0,
                    $row === null ? null : (string) $row['paymentId']
                ),
            ];
        }

        // --- Service fee. ---
        $feeRequired = (int) ($rules['serviceFeeRequired'] ?? 0) === 1;
        $serviceFee = null;

        if ($feeRequired) {
            $feeDueMinor = payment_rule_amount_minor($rules, 'service_fee');
            $feePaidMinor = payment_settled_minor($pdo, $groupId, $uid, 'service_fee', $year);
            $feeClosed = payment_one_off_closed($rules, 'service_fee', $year); // C2c
            $feeArrearsMinor = ($feeDueMinor === null || $feeClosed) ? 0 : max(0, $feeDueMinor - $feePaidMinor);
            $feeDueDate = payment_due_date($rules, 'service_fee', null, $year);
            $feeRow = payment_fetch_row($pdo, $groupId, $uid, 'service_fee', $year, null);

            $serviceFee = [
                'required' => true,
                'configured' => $feeDueMinor !== null,
                'totalAmount' => money_from_minor($feeDueMinor ?? 0),
                'amountPaid' => money_from_minor($feePaidMinor),
                'arrears' => money_from_minor($feeArrearsMinor),
                'dueDate' => $feeDueDate,
                'overdue' => !$feeClosed && payment_one_off_is_late($feeDueDate),
                // C2c: closed at share-out - not owed, no late fee (label only
                // for money NOT paid).
                'closed' => $feeClosed && $feePaidMinor < ($feeDueMinor ?? 0),
                'statusLabel' => $feeClosed && $feePaidMinor < ($feeDueMinor ?? 0) ? PAYMENT_CLOSED_LABEL : null,
                // BL-6(b): obligation basis = $feeDueMinor, same source as
                // $feeArrearsMinor above.
                'penalty' => payment_penalty_or_501(
                    $rules,
                    $feeDueDate,
                    $feeArrearsMinor,
                    $feeDueMinor ?? 0,
                    $feeRow === null ? null : (string) $feeRow['paymentId']
                ),
            ];
        }

        $member = payment_fetch_member($pdo, $groupId, $uid);

        // Summary — sums of the SAME per-item figures already computed above
        // (seed money, every month, service fee). No re-fetch, no new query.
        // amountOutstanding, not amountAccrued: a waived/paid penalty must not
        // keep inflating this summary once it has been settled (same reasoning
        // as list_payments' summary, above). Extracted into
        // payment_obligations_summary_minor() so member_arrears_penalties_minor()
        // can reuse the identical totals math.
        $obligationsSummary = payment_obligations_summary_minor($seed, $months, $serviceFee);
        $contributedMinor = $obligationsSummary['contributedMinor'];
        $arrearsMinor = $obligationsSummary['arrearsMinor'];
        $penaltyAccruedMinor = $obligationsSummary['penaltyAccruedMinor'];

        json_response([
            'year' => $year,
            // D2: server time the figures were worked out (read-only).
            'asOf' => (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
            'seedMoney' => $seed,
            'monthlyContributions' => [
                'totalAmount' => money_from_minor($monthlyDueMinor ?? 0),
                'configured' => $monthlyDueMinor !== null,
                'required' => (int) ($rules['monthlyContributionRequired'] ?? 0) === 1,
                'months' => $months,
            ],
            'serviceFee' => $serviceFee,
            'standing' => [
                'seedMoneyPaid' => (int) ($member['seedMoneyPaid'] ?? 0) === 1,
                'monthlyContributionsCurrent' => (int) ($member['monthlyContributionsCurrent'] ?? 0) === 1,
                'eligibleForLoan' => (int) ($member['eligibleForLoan'] ?? 0) === 1,
            ],
            'summary' => [
                'contributed' => money_from_minor($contributedMinor),
                // arrears = everything OUTSTANDING (what the member owes);
                // overdue = the LATE subset, which is what payments.groupArrears
                // totals and what any gate should ever look at.
                'arrears' => money_from_minor($arrearsMinor),
                'overdue' => money_from_minor($obligationsSummary['overdueMinor']),
                'notYetDue' => money_from_minor($arrearsMinor - $obligationsSummary['overdueMinor']),
                'penaltyAccrued' => money_from_minor($penaltyAccruedMinor),
                // J5: same arrears+penalty basis as group_arrears_summary's
                // 'totalArrears' tile, member-scoped here — lets the member page
                // read this total instead of summing arrears+penalty client-side.
                'totalOwed' => money_from_minor($arrearsMinor + $penaltyAccruedMinor),
            ],
            'contributionBreakdown' => [
                'seedMoney' => money_from_minor($obligationsSummary['seedContributedMinor']),
                'monthly' => money_from_minor($obligationsSummary['monthlyContributedMinor']),
                'serviceFee' => money_from_minor($obligationsSummary['feeContributedMinor']),
            ],
        ]);
    }
}

if (!function_exists('group_member_breakdown')) {
    /**
     * GET payments.memberBreakdown — WHO is behind a group money figure.
     *
     * The admin dashboard's Arrears and Collections stat cards each open a
     * per-member modal. Those per-member totals used to be added up in the
     * browser, which is the one thing A2 forbids: the group tile and the modal
     * rows were two independent additions of the same money and nothing forced
     * them to agree. This returns both the rows AND their total from one
     * server-side pass, so the modal can never contradict the card above it.
     *
     * Admin-gated: this exposes every member's position to the caller, which a
     * plain member must never see. Same gate as group_arrears_summary.
     *
     * figure=arrears     — what each member still owes (arrears + outstanding
     *                      penalty), using the SAME per-row penalty computation
     *                      list_payments performs, so the two always agree.
     * figure=collections — what each member has actually paid in (verified
     *                      approved/completed rows only).
     */
    function group_member_breakdown(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        require_role($groupId, PAYMENT_ADMIN_ROLES);

        $figure = (string) ($_GET['figure'] ?? '');
        if (!in_array($figure, ['arrears', 'collections'], true)) {
            json_error('figure must be one of: arrears, collections.', 422);
        }

        $pdo = getDbConnection();
        $rules = payment_fetch_rules($pdo, $groupId);

        $year = (int) date('Y');
        if (isset($_GET['year']) && $_GET['year'] !== '') {
            $year = (int) $_GET['year'];
            if ($year < 2000 || $year > 2100) {
                json_error('year is not a valid year.', 422);
            }
        }

        $byMember = [];
        $totalMinor = 0;

        // The optional $penalty carries the penalty engine's full read-out so the
        // client can explain WHY a penalty is what it is (rate, days, period) and
        // let an admin act on a single line. Omitted for non-penalty rows.
        // $paymentType + $month let the client build a per-line "Pay" link that
        // lands on the exact obligation (manage_payments.html?tab=record&...).
        $add = static function (
            array &$byMember,
            int &$totalMinor,
            string $uid,
            string $name,
            string $label,
            int $minor,
            ?array $penalty = null,
            ?string $paymentType = null,
            ?string $month = null,
            ?string $dueDate = null
        ): void {
            if ($minor <= 0) {
                return;
            }
            if (!isset($byMember[$uid])) {
                $byMember[$uid] = [
                    'uid' => $uid, 'memberName' => $name, 'minor' => 0,
                    'overdueMinor' => 0, 'lateFeeMinor' => 0, 'breakdown' => [],
                ];
            }
            // C1a: a line carrying the penalty read-out is a LATE FEE; every
            // other arrears line is overdue money. Split here so "Overdue" and
            // "Late fees" are two server figures, never one sum under one word.
            if ($penalty !== null) {
                $byMember[$uid]['lateFeeMinor'] += $minor;
            } else {
                $byMember[$uid]['overdueMinor'] += $minor;
            }
            $item = ['label' => $label, 'amount' => money_from_minor($minor)];
            /* WHEN it fell due, and how late that makes it.
               The breakdown carried the amount and nothing else, so an admin
               reading "Monthly - March 10,000" could not tell whether it was a
               week late or six months late — which is the difference between a
               reminder and a termination. Computed server-side; the client does
               no date arithmetic on money it is chasing. */
            if ($dueDate !== null) {
                $item['dueDate'] = $dueDate;
                $ts = strtotime($dueDate);
                if ($ts !== false) {
                    $days = (int) floor((time() - $ts) / 86400);
                    $item['daysLate'] = $days > 0 ? $days : 0;
                }
            }
            if ($penalty !== null) {
                $item['penalty'] = $penalty;
            }
            if ($paymentType !== null) {
                $item['paymentType'] = $paymentType;
            }
            if ($month !== null) {
                $item['month'] = $month;
            }
            $byMember[$uid]['minor'] += $minor;
            $byMember[$uid]['breakdown'][] = $item;
            $totalMinor += $minor;
        };

        if ($figure === 'collections') {
            // Money actually received: the persisted rows ARE the record of cash
            // handed over, so the ledger is the right source here.
            $stmt = $pdo->prepare(
                'SELECT p.uid, p.paymentType, p.month, p.amountPaid, p.approvalStatus, '
                . 'COALESCE(m.fullName, u.fullName) AS memberName '
                . 'FROM payments p '
                . 'LEFT JOIN members m ON m.groupId = p.groupId AND m.uid = p.uid '
                . 'LEFT JOIN users u ON u.uid = p.uid '
                . 'WHERE p.groupId = :groupId'
            );
            $stmt->execute([':groupId' => $groupId]);

            foreach ($stmt->fetchAll() as $row) {
                if (!in_array((string) $row['approvalStatus'], ['approved', 'completed'], true)) {
                    continue;
                }
                $name = trim((string) ($row['memberName'] ?? ''));
                $add(
                    $byMember,
                    $totalMinor,
                    (string) $row['uid'],
                    $name === '' ? 'Unknown Member' : $name,
                    payment_type_label((string) $row['paymentType'], $row['month']),
                    money_to_minor(trim((string) $row['amountPaid']))
                );
            }
        } else {
            // ARREARS IS NOT A LEDGER SUM. What a member owes is derived from
            // group_rules — an obligation with no payment row at all is still
            // owed, and is exactly the case the ledger cannot see. Reading
            // payments.arrears here returned 0.00 for a group whose live
            // position was 200,000.00, which is the same class of bug as the
            // arrears tile that once showed 0 against a true 1,379,000.
            //
            // This walks the SAME primitives, the same active-member set and the
            // same overdue-month rule as group_live_contribution_penalty_minor,
            // so these rows sum to the figure on the card above them.
            $memStmt = $pdo->prepare(
                "SELECT m.uid, m.joinedAt, COALESCE(m.fullName, u.fullName) AS memberName "
                . "FROM members m LEFT JOIN users u ON u.uid = m.uid "
                . "WHERE m.groupId = :groupId AND m.status = 'active'"
            );
            $memStmt->execute([':groupId' => $groupId]);

            $seedDueMinor = payment_rule_amount_minor($rules, 'seed_money');
            $monthlyDueMinor = payment_rule_amount_minor($rules, 'monthly_contribution');
            $feeRequired = (int) ($rules['serviceFeeRequired'] ?? 0) === 1;
            $feeDueMinor = $feeRequired ? payment_rule_amount_minor($rules, 'service_fee') : null;

            $seedDueDate = payment_due_date($rules, 'seed_money', null, $year);
            $feeDueDate = $feeRequired ? payment_due_date($rules, 'service_fee', null, $year) : null;
            // Seed / fee principal is arrears (late) only once its due date has
            // passed — the same rule as the card (group_live_contribution_penalty_minor).
            $seedLate = payment_one_off_is_late($seedDueDate);
            $feeLate = payment_one_off_is_late($feeDueDate);

            foreach ($memStmt->fetchAll() as $member) {
                $uid = (string) $member['uid'];
                // C2c: closed at share-out (owner 2026-12-08) - not owed, no
                // late fee - only for a window THIS member was in.
                $memberRules = payment_rules_for_member(
                    $rules,
                    $member['joinedAt'] === null ? null : (string) $member['joinedAt'],
                    $uid
                );
                $overdueMonths = payment_overdue_months($memberRules, $year);
                $seedClosed = payment_one_off_closed($memberRules, 'seed_money', $year);
                $feeClosed = payment_one_off_closed($memberRules, 'service_fee', $year);
                $nameRaw = trim((string) ($member['memberName'] ?? ''));
                $name = $nameRaw === '' ? 'Unknown Member' : $nameRaw;

                if ($seedDueMinor !== null) {
                    $paid = payment_settled_minor($pdo, $groupId, $uid, 'seed_money');
                    $a = $seedClosed ? 0 : max(0, $seedDueMinor - $paid); // C2c
                    $row = payment_fetch_row($pdo, $groupId, $uid, 'seed_money', $year, null);
                    $pen = payment_penalty_or_501(
                        $rules,
                        $seedDueDate,
                        $a,
                        $seedDueMinor,
                        $row === null ? null : (string) $row['paymentId']
                    );
                    $add($byMember, $totalMinor, $uid, $name, 'Seed Money', $seedLate ? $a : 0, null, 'seed_money', null, payment_due_date($rules, 'seed_money', null, $year));
                    $add($byMember, $totalMinor, $uid, $name, 'Seed Money penalty', money_to_minor($pen['amountOutstanding']), $pen, 'seed_money', null, payment_due_date($rules, 'seed_money', null, $year));
                }

                if ($monthlyDueMinor !== null) {
                    foreach ($overdueMonths as $month) {
                        $paid = payment_settled_minor($pdo, $groupId, $uid, 'monthly_contribution', $year, $month);
                        $a = max(0, $monthlyDueMinor - $paid);
                        $row = payment_fetch_row($pdo, $groupId, $uid, 'monthly_contribution', $year, $month);
                        $pen = payment_penalty_or_501(
                            $rules,
                            payment_due_date($rules, 'monthly_contribution', $month, $year),
                            $a,
                            $monthlyDueMinor,
                            $row === null ? null : (string) $row['paymentId']
                        );
                        $add($byMember, $totalMinor, $uid, $name, 'Monthly - ' . $month, $a, null, 'monthly_contribution', $month, payment_due_date($rules, 'monthly_contribution', $month, $year));
                        $add($byMember, $totalMinor, $uid, $name, 'Monthly - ' . $month . ' penalty', money_to_minor($pen['amountOutstanding']), $pen, 'monthly_contribution', $month, payment_due_date($rules, 'monthly_contribution', $month, $year));
                    }
                }

                if ($feeRequired && $feeDueMinor !== null) {
                    $paid = payment_settled_minor($pdo, $groupId, $uid, 'service_fee', $year);
                    $a = $feeClosed ? 0 : max(0, $feeDueMinor - $paid); // C2c
                    $row = payment_fetch_row($pdo, $groupId, $uid, 'service_fee', $year, null);
                    $pen = payment_penalty_or_501(
                        $rules,
                        $feeDueDate,
                        $a,
                        $feeDueMinor,
                        $row === null ? null : (string) $row['paymentId']
                    );
                    $add($byMember, $totalMinor, $uid, $name, 'Service Fee', $feeLate ? $a : 0, null, 'service_fee');
                    $add($byMember, $totalMinor, $uid, $name, 'Service Fee penalty', money_to_minor($pen['amountOutstanding']), $pen, 'service_fee');
                }
            }
        }

        // Biggest position first — the member an admin most needs to act on.
        // Arrears: by OVERDUE money first (C1a), late fees only break a tie.
        if ($figure === 'arrears') {
            usort($byMember, static fn ($a, $b) => [$b['overdueMinor'], $b['lateFeeMinor']]
                <=> [$a['overdueMinor'], $a['lateFeeMinor']]);
        } else {
            usort($byMember, static fn ($a, $b) => $b['minor'] <=> $a['minor']);
        }

        // STORY_PLAN S1: read-only highlight fields (this cycle's borrowing and
        // interest paid, top-3 stamps), ranked over the WHOLE group, not just
        // these rows. Admin-only: this endpoint is admin-gated above.
        require_once __DIR__ . '/../lib/highlights.php';
        $highlights = bn_cycle_member_highlights($pdo, $groupId);

        $overdueTotalMinor = 0;
        $lateFeeTotalMinor = 0;
        $members = [];
        foreach (array_values($byMember) as $m) {
            $row = [
                'uid' => $m['uid'],
                'memberName' => $m['memberName'],
                // Overdue + late fees for arrears (unchanged meaning).
                'amount' => money_from_minor($m['minor']),
                'breakdown' => $m['breakdown'],
            ];
            if ($figure === 'arrears') {
                $row['overdue'] = money_from_minor($m['overdueMinor']);
                $row['lateFees'] = money_from_minor($m['lateFeeMinor']);
                // "BEHIND": something past its due date (not late fees alone).
                $row['behind'] = $m['overdueMinor'] > 0;
                $overdueTotalMinor += $m['overdueMinor'];
                $lateFeeTotalMinor += $m['lateFeeMinor'];
            }
            $row = array_merge($row, bn_highlight_for($highlights, (string) $m['uid']));
            $members[] = $row;
        }

        $payload = [
            'figure' => $figure,
            // The sum of exactly the rows above, computed in the same pass — the
            // modal renders this instead of re-adding the rows it was handed.
            'total' => money_from_minor($totalMinor),
            'memberCount' => count($members),
            'members' => $members,
            // D2: server time the figures were worked out (read-only).
            'asOf' => (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
        ];
        if ($figure === 'arrears') {
            // overdue = payments.groupArrears `arrears`; lateFees = its
            // `penaltyAccrued`; overdue + lateFees = total.
            $payload['overdue'] = money_from_minor($overdueTotalMinor);
            $payload['lateFees'] = money_from_minor($lateFeeTotalMinor);
        }
        json_response($payload);
    }
}

if (!function_exists('payment_type_label')) {
    /**
     * Human label for a payment row, month-qualified for monthly contributions
     * so an admin can see WHICH month a figure came from.
     */
    function payment_type_label(string $type, $month = null): string
    {
        if ($type === 'monthly_contribution') {
            $m = trim((string) ($month ?? ''));
            return 'Monthly - ' . ($m === '' ? 'Unknown' : $m);
        }
        if ($type === 'seed_money') {
            return 'Seed Money';
        }
        if ($type === 'service_fee') {
            return 'Service Fee';
        }
        return ucwords(str_replace('_', ' ', $type));
    }
}

if (!function_exists('group_live_contribution_penalty_minor')) {
    /**
     * Shared live-contribution computation for ONE group's ACTIVE members,
     * scoped to $year: total ARREARS (unpaid seed money + OVERDUE monthly
     * contributions + service fee) and total outstanding penalty on those
     * obligations, both in integer minor units.
     *
     * "Arrears" here means LATE, not merely outstanding. The monthly leg walks
     * payment_overdue_months() — the cycle's months that have passed their due
     * date — not all twelve months of the calendar year. Seed money and the
     * service fee count once THEIR due date has passed (payment_one_off_is_late);
     * with no due date set they count from the moment the cycle opens.
     * Penalties are untouched: the penalty engine applies its own due-date rule.
     *
     * This is the EXACT per-obligation loop group_arrears_summary()'s
     * "Arrears" tile has always used (payment_settled_minor / payment_due_date
     * / payment_penalty_or_501) — extracted here so group_accounting_summary()
     * can reuse the IDENTICAL computation for its penaltiesOutstanding figure
     * instead of re-deriving it. Both totals come out of the SAME loop (same
     * $paid / $a per obligation), so the two callers can never drift against
     * each other the way a second, independently-written loop could.
     *
     * C15: pass $lines (an array) to also get one entry per obligation this
     * loop walked: type, month, dueDate, arrearsMinor, penaltyMinor - the same
     * numbers the two totals add up. The totals are unchanged by it.
     *
     * @return array{arrearsMinor:int, penaltyMinor:int, memberCount:int}
     */
    function group_live_contribution_penalty_minor(PDO $pdo, string $groupId, ?array $rules, int $year, ?array &$lines = null): array
    {
        // Active members only — a suspended/inactive member's obligations are not
        // the group's live receivable.
        $memStmt = $pdo->prepare(
            "SELECT uid, joinedAt FROM members WHERE groupId = :groupId AND status = 'active'"
        );
        $memStmt->execute([':groupId' => $groupId]);
        $memRows = $memStmt->fetchAll();
        $uids = array_column($memRows, 'uid');
        // C2c: each member's joinedAt, so a share-out closes only what it
        // closed for THAT member (payment_rules_for_member).
        $joinedByUid = array_column($memRows, 'joinedAt', 'uid');

        $seedDueMinor = payment_rule_amount_minor($rules, 'seed_money');
        $monthlyDueMinor = payment_rule_amount_minor($rules, 'monthly_contribution');
        $feeRequired = (int) ($rules['serviceFeeRequired'] ?? 0) === 1;
        $feeDueMinor = $feeRequired ? payment_rule_amount_minor($rules, 'service_fee') : null;

        $seedDueDate = payment_due_date($rules, 'seed_money', null, $year);
        $feeDueDate = $feeRequired ? payment_due_date($rules, 'service_fee', null, $year) : null;

        $seedLate = payment_one_off_is_late($seedDueDate);
        $feeLate = payment_one_off_is_late($feeDueDate);

        $arrearsMinor = 0;
        $penaltyMinor = 0;
        // How many members are ACTUALLY behind. Distinct from memberCount below,
        // which is every active member the loop considered — the admin arrears
        // card was labelling that total "members with an outstanding balance",
        // so a group where everyone was paid up still read "5 members behind".
        $membersInArrears = 0;

        foreach ($uids as $uid) {
            // Measured as a DELTA across this member's pass rather than by
            // touching the accumulation lines below — the arrears maths is the
            // figure the whole dashboard reconciles against and is left byte-identical.
            $memberStartArrearsMinor = $arrearsMinor;
            $memberStartPenaltyMinor = $penaltyMinor;

            // C2c: closed at share-out (owner 2026-12-08) - not owed, no late
            // fee - only for a window THIS member was in. Per member, since
            // joinedAt differs.
            $joined = $joinedByUid[$uid] ?? null;
            $memberRules = payment_rules_for_member($rules, $joined === null ? null : (string) $joined, $uid);
            $overdueMonths = payment_overdue_months($memberRules, $year);
            $seedClosed = payment_one_off_closed($memberRules, 'seed_money', $year);
            $feeClosed = payment_one_off_closed($memberRules, 'service_fee', $year);

            // Seed money.
            if ($seedDueMinor !== null) {
                $paid = payment_settled_minor($pdo, $groupId, $uid, 'seed_money');
                $a = $seedClosed ? 0 : max(0, $seedDueMinor - $paid); // C2c
                if ($seedLate) {
                    $arrearsMinor += $a;
                }
                $row = payment_fetch_row($pdo, $groupId, $uid, 'seed_money', $year, null);
                // BL-6(b): obligation basis = $seedDueMinor (guaranteed non-null
                // in this branch), same source as $a (arrears) above.
                $pen = payment_penalty_or_501(
                    $rules,
                    $seedDueDate,
                    $a,
                    $seedDueMinor,
                    $row === null ? null : (string) $row['paymentId']
                );
                $penaltyMinor += money_to_minor($pen['amountOutstanding']);
                if (is_array($lines)) {
                    $lines[] = ['type' => 'seed_money', 'month' => null, 'dueDate' => $seedDueDate,
                        'arrearsMinor' => $seedLate ? $a : 0, 'penaltyMinor' => money_to_minor($pen['amountOutstanding'])];
                }
            }

            // Monthly contributions, month by month — over the months that are
            // genuinely LATE, not all twelve of the calendar year. See
            // payment_overdue_months(): a month before the cycle started was
            // never owed, and a month that has not reached its due date is
            // outstanding but not arrears. Summing all twelve was reporting
            // 750,000 against a group whose real overdue position was 170,000.
            if ($monthlyDueMinor !== null) {
                foreach ($overdueMonths as $month) {
                    $paid = payment_settled_minor(
                        $pdo,
                        $groupId,
                        $uid,
                        'monthly_contribution',
                        $year,
                        $month
                    );
                    $a = max(0, $monthlyDueMinor - $paid);
                    $arrearsMinor += $a;
                    $dueDate = payment_due_date($rules, 'monthly_contribution', $month, $year);
                    $row = payment_fetch_row($pdo, $groupId, $uid, 'monthly_contribution', $year, $month);
                    // BL-6(b): obligation basis = $monthlyDueMinor (guaranteed
                    // non-null in this branch), same source as $a (arrears).
                    $pen = payment_penalty_or_501(
                        $rules,
                        $dueDate,
                        $a,
                        $monthlyDueMinor,
                        $row === null ? null : (string) $row['paymentId']
                    );
                    $penaltyMinor += money_to_minor($pen['amountOutstanding']);
                    if (is_array($lines)) {
                        $lines[] = ['type' => 'monthly_contribution', 'month' => $month, 'dueDate' => $dueDate,
                            'arrearsMinor' => $a, 'penaltyMinor' => money_to_minor($pen['amountOutstanding'])];
                    }
                }
            }

            // Service fee.
            if ($feeRequired && $feeDueMinor !== null) {
                $paid = payment_settled_minor($pdo, $groupId, $uid, 'service_fee', $year);
                $a = $feeClosed ? 0 : max(0, $feeDueMinor - $paid); // C2c
                if ($feeLate) {
                    $arrearsMinor += $a;
                }
                $row = payment_fetch_row($pdo, $groupId, $uid, 'service_fee', $year, null);
                // BL-6(b): obligation basis = $feeDueMinor (guaranteed non-null
                // in this branch), same source as $a (arrears) above.
                $pen = payment_penalty_or_501(
                    $rules,
                    $feeDueDate,
                    $a,
                    $feeDueMinor,
                    $row === null ? null : (string) $row['paymentId']
                );
                $penaltyMinor += money_to_minor($pen['amountOutstanding']);
                if (is_array($lines)) {
                    $lines[] = ['type' => 'service_fee', 'month' => null, 'dueDate' => $feeDueDate,
                        'arrearsMinor' => $feeLate ? $a : 0, 'penaltyMinor' => money_to_minor($pen['amountOutstanding'])];
                }
            }

            if (
                ($arrearsMinor - $memberStartArrearsMinor)
                + ($penaltyMinor - $memberStartPenaltyMinor) > 0
            ) {
                $membersInArrears++;
            }
        }

        return [
            'arrearsMinor' => $arrearsMinor,
            'penaltyMinor' => $penaltyMinor,
            // Every ACTIVE member considered — NOT the number who owe anything.
            // Kept unchanged because existing consumers read it.
            'memberCount' => count($uids),
            // The number who are actually behind. This is what an arrears
            // breakdown should report, and it matches the row count that
            // payments.memberBreakdown?figure=arrears returns.
            'membersInArrears' => $membersInArrears,
        ];
    }
}

if (!function_exists('group_arrears_summary')) {
    /**
     * GET payments.groupArrears — the WHOLE GROUP's outstanding obligations:
     * total contribution arrears (unpaid seed money + monthly contributions +
     * service fee) plus outstanding penalties, summed across every ACTIVE member.
     *
     * ADMIN-EQUIVALENT ONLY. Computed server-side in integer minor units, reusing
     * the exact same per-obligation math as my_obligations() (payment_rule_amount
     * / payment_settled / payment_due_date / payment_penalty_or_501), so the group
     * total reconciles with the sum of each member's own dashboard.
     *
     * WHY THIS EXISTS: the admin dashboard's "Arrears" tile previously summed only
     * the `arrears` column of RECORDED payment rows (payments.list summary). An
     * obligation a member simply never paid has no row, so it was invisible — the
     * tile wrongly showed ~0 while the group was genuinely owed large sums. This
     * derives arrears from the obligations (rules − verified paid), exactly like
     * the member view, so unrecorded unpaid months are counted.
     *
     * THE OTHER HALF OF THAT FIX: deriving from the rules over-corrected. The
     * monthly leg walked all twelve calendar months, so in July a group was
     * charged for the following December and for months before its own cycle
     * began — one live group read 750,000 against a real overdue position of
     * 170,000. It now walks payment_overdue_months() only: the cycle's months
     * that have actually passed their due date. Money that is outstanding but
     * not yet late belongs to payments.compliance's `toDate.notYetDue`, not to
     * an arrears tile.
     */
    function group_arrears_summary(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        require_role($groupId, PAYMENT_ADMIN_ROLES);

        $year = (int) date('Y');
        if (isset($_GET['year']) && $_GET['year'] !== '') {
            $year = (int) $_GET['year'];
            if ($year < 2000 || $year > 2100) {
                json_error('Invalid year.', 422);
            }
        }

        $pdo = getDbConnection();
        $rules = payment_fetch_rules($pdo, $groupId);

        // Extracted into a shared helper (also used by group_accounting_summary()'s
        // penaltiesOutstanding) so the two figures can never drift apart — same
        // loop, same $paid / $a per obligation, computed once.
        $live = group_live_contribution_penalty_minor($pdo, $groupId, $rules, $year);

        json_response([
            'arrears' => money_from_minor($live['arrearsMinor']),
            'penaltyAccrued' => money_from_minor($live['penaltyMinor']),
            'totalArrears' => money_from_minor($live['arrearsMinor'] + $live['penaltyMinor']),
            'memberCount' => $live['memberCount'],
            'membersInArrears' => $live['membersInArrears'],
            // D2: server time the figures were worked out (read-only).
            'asOf' => (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
        ]);
    }
}

if (!function_exists('group_compliance_summary')) {
    /**
     * GET payments.compliance — "who is keeping up, and who isn't".
     * ADMIN-EQUIVALENT ONLY.
     *
     * Answers the questions a treasurer actually asks:
     *   - what should THIS MONTH bring in, and has it?
     *   - what should the cycle have brought in SO FAR, and has it?
     *   - who specifically hasn't paid, which obligation are they missing, and
     *     is that money late or merely not yet due?
     *
     * TWO SCOPES, NEVER MIXED. The panel this feeds used to print a month-scoped
     * headline ("50,000 short this month") directly above a cycle-scoped
     * per-member list (60,000 each, summing to 220,000) as though they were one
     * statement. They answer different questions and could not reconcile, so
     * both are now returned explicitly and separately:
     *
     *   month.*   — the current month's contribution only. Carries its own due
     *               date and an isDue flag, because "0% collected" on the 25th
     *               of a month that falls due on the 31st is not a shortfall.
     *   toDate.*  — every obligation the cycle has actually raised so far: seed
     *               money plus the contributions for the cycle's months that
     *               have begun (payment_cycle_months_to_date). Months before the
     *               cycle started were never owed; months that have not begun
     *               cannot be.
     *
     * THE RECONCILIATION GUARANTEE: sum(behind[].owed) === toDate.outstanding,
     * and each member's `overdue` + `notYetDue` === their `owed`. The list under
     * a total must add up to that total.
     *
     * OUTSTANDING vs OVERDUE. Outstanding is money not yet received; overdue is
     * money that is also late. `membersOverdue` — not `membersOwing` — is the
     * follow-up count, and it matches group_arrears_summary()'s arrears basis
     * (seed / fee past their due date + overdue months), so the two endpoints agree.
     *
     * Expected figures come from the group's configured rule amounts and the
     * ACTIVE member count — the same scope group_arrears_summary() uses. Every
     * figure is computed here in integer minor units and emitted as a money
     * string; the client renders, it never calculates.
     */
    function group_compliance_summary(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        require_role($groupId, PAYMENT_ADMIN_ROLES);

        $year = (int) date('Y');
        if (isset($_GET['year']) && $_GET['year'] !== '') {
            $year = (int) $_GET['year'];
            if ($year < 2000 || $year > 2100) {
                json_error('Invalid year.', 422);
            }
        }

        // Which month to assess. Defaults to the current calendar month.
        $monthIndex = (int) date('n') - 1;
        if (isset($_GET['month']) && $_GET['month'] !== '') {
            $wanted = (string) $_GET['month'];
            $found = array_search($wanted, PAYMENT_MONTHS, true);
            if ($found === false) {
                json_error('Invalid month.', 422);
            }
            $monthIndex = (int) $found;
        }

        $pdo = getDbConnection();
        $payload = payment_compliance_data($pdo, $groupId, $year, $monthIndex)['payload'];
        // D2: server time the figures were worked out (read-only). Added here, not in
        // payment_compliance_data(), so payments.byType's input is unchanged.
        $payload['asOf'] = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');

        // Follow-up table (owner 2026-12-10): per behind[] member, read-only.
        // Added here, not in payment_compliance_data(), so payments.byType's input
        // is unchanged. lateFees = the member's unpaid late fees, the SAME figure
        // as their payments.obligations penaltyAccrued (current year), via
        // member_arrears_penalties_minor(). lastPaidAt = their most recent
        // approved payments row in this group (same status set and date as
        // payment_received_by_period_minor()), or null.
        $lastStmt = $pdo->prepare(
            'SELECT uid, MAX(COALESCE(paidAt, createdAt)) AS lastPaidAt FROM payments '
            . "WHERE groupId = :groupId AND approvalStatus IN ('approved', 'completed') GROUP BY uid"
        );
        $lastStmt->execute([':groupId' => $groupId]);
        $lastPaid = array_column($lastStmt->fetchAll(), 'lastPaidAt', 'uid');
        // A penalty set-up the engine refuses must not fail the whole response:
        // that member's lateFees is null with the engine's plain reason.
        foreach ($payload['behind'] as &$row) {
            $uid = (string) $row['uid'];
            try {
                $row['lateFees'] = money_from_minor(member_arrears_penalties_minor($groupId, $uid, true)['penaltiesMinor']);
            } catch (BnRefusal $e) {
                $row['lateFees'] = null;
                $row['lateFeesError'] = $e->publicMessage;
            }
            $row['lastPaidAt'] = isset($lastPaid[$uid]) ? (string) $lastPaid[$uid] : null;
        }
        unset($row);

        json_response($payload);
    }
}

if (!function_exists('payment_compliance_data')) {
    /**
     * The body of payments.compliance (unchanged), callable without emitting:
     * 'payload' is exactly the payments.compliance JSON. 'lines' (C15) is one
     * entry per member obligation the same loop walked, in integer minor units:
     * type, month, dueDate, closed, dueMinor, paidMinor, owedMinor, overdueMinor.
     * payments.byType sums these lines, so its figures and this payload are
     * the same numbers by construction (sum(owedMinor) === toDate.outstanding).
     * Caller has already gated the group with require_role().
     *
     * @return array{payload: array, lines: array<int, array>}
     */
    function payment_compliance_data(PDO $pdo, string $groupId, int $year, int $monthIndex): array
    {
        $month = PAYMENT_MONTHS[$monthIndex];
        $rules = payment_fetch_rules($pdo, $groupId);
        $lines = [];

        // Active members only, with their names for the follow-up list.
        $memStmt = $pdo->prepare(
            "SELECT m.uid, m.joinedAt, u.fullName FROM members m "
            . "LEFT JOIN users u ON u.uid = m.uid "
            . "WHERE m.groupId = :groupId AND m.status = 'active'"
        );
        $memStmt->execute([':groupId' => $groupId]);
        $members = $memStmt->fetchAll();

        $seedDueMinor = payment_rule_amount_minor($rules, 'seed_money');
        $monthlyDueMinor = payment_rule_amount_minor($rules, 'monthly_contribution');
        $feeRequired = (int) ($rules['serviceFeeRequired'] ?? 0) === 1;
        $feeDueMinor = $feeRequired ? payment_rule_amount_minor($rules, 'service_fee') : null;

        // The obligation clock. Everything in the toDate scope is bounded by
        // these two lists, so a month outside the cycle can never become debt.
        // C2c: the group-level month LISTS (monthsCounted / overdueMonths /
        // monthIsOverdue labels) leave out every month closed at a settled
        // share-out; what each MEMBER owes is judged per member in the loop
        // (a member who joined after a share-out is not closed by it).
        $rulesAllClosed = $rules;
        if ($rulesAllClosed !== null) {
            $rulesAllClosed['settledWindows'] = $rules['settledWindowsGroup'] ?? [];
        }
        $cycleMonths = payment_cycle_months_to_date($rulesAllClosed, $year);
        $overdueMonths = payment_overdue_months($rulesAllClosed, $year);
        $monthIsDue = in_array($month, $overdueMonths, true);
        $monthDueDate = payment_due_date($rules, 'monthly_contribution', $month, $year);
        // Seed / fee: owed from the cycle's start, LATE once their due date passed.
        $seedLate = payment_one_off_is_late(payment_due_date($rules, 'seed_money', null, $year));
        $feeLate = payment_one_off_is_late($feeRequired ? payment_due_date($rules, 'service_fee', null, $year) : null);
        // C2c: member-months the cycle has raised so far (per member, below).
        $monthlyMonthsToDate = 0;

        // The selected month, on its own.
        $monthCollectedMinor = 0;
        // Cycle-to-date: every obligation raised so far, and what came in
        // against it. These are the figures the per-member list reconciles to.
        $seedCollectedMinor = 0;
        $feeCollectedMinor = 0;
        $cycleMonthlyCollectedMinor = 0;
        $behind = [];

        foreach ($members as $m) {
            $uid = (string) $m['uid'];
            // C2c: closed at share-out (owner 2026-12-08) - not owed, no late
            // fee - only for a window THIS member was in.
            $memberRules = payment_rules_for_member(
                $rules,
                $m['joinedAt'] === null ? null : (string) $m['joinedAt'],
                $uid
            );
            $memberCycleMonths = payment_cycle_months_to_date($memberRules, $year);
            $memberOverdueMonths = payment_overdue_months($memberRules, $year);
            $monthlyMonthsToDate += count($memberCycleMonths);
            $seedClosed = payment_one_off_closed($memberRules, 'seed_money', $year);
            $feeClosed = payment_one_off_closed($memberRules, 'service_fee', $year);
            $missing = [];
            $overdueLabels = [];
            $owedMinor = 0;          // outstanding, whether late or not
            $overdueMinor = 0;       // the late part of $owedMinor
            // Itemised debt: one row per unpaid obligation, each with its OWN
            // amount and due date. The card previously had only a list of labels
            // and one lump total, so an admin could see that someone owed 40,000
            // but not which months it was, what fell due when, or how late any of
            // it was — which is exactly what a treasurer needs to chase it.
            $items = [];

            // Seed money — a once-per-cycle entry obligation, not per-month. It
            // is owed from the moment the cycle opens, and overdue once its due
            // date has passed (no due date = due at once). Same basis as
            // group_arrears_summary()'s seed leg, so the totals agree.
            if ($seedDueMinor !== null) {
                $paid = payment_settled_minor($pdo, $groupId, $uid, 'seed_money');
                $seedCollectedMinor += $paid;
                $short = $seedClosed ? 0 : max(0, $seedDueMinor - $paid); // C2c
                $lines[] = [
                    'type' => 'seed_money', 'month' => null,
                    'dueDate' => payment_due_date($rules, 'seed_money', null, $year), 'closed' => $seedClosed,
                    'dueMinor' => $seedClosed ? 0 : $seedDueMinor, 'paidMinor' => $paid,
                    'owedMinor' => $short, 'overdueMinor' => $seedLate ? $short : 0,
                ];
                if ($short > 0) {
                    $missing[] = 'Seed money';
                    $owedMinor += $short;
                    if ($seedLate) {
                        $overdueLabels[] = 'Seed money';
                        $overdueMinor += $short;
                    }
                    $items[] = payment_debt_item(
                        'seed_money',
                        'Seed money',
                        null,
                        $short,
                        payment_due_date($rules, 'seed_money', null, $year),
                        $seedLate
                    );
                }
            }

            // Monthly contributions across the cycle's months so far — NOT just
            // the selected month. A member who skipped May still owes for May in
            // July, and the old single-month loop could not see it.
            if ($monthlyDueMinor !== null) {
                foreach ($memberCycleMonths as $cycleMonth) {
                    $paid = payment_settled_minor(
                        $pdo,
                        $groupId,
                        $uid,
                        'monthly_contribution',
                        $year,
                        $cycleMonth
                    );
                    $cycleMonthlyCollectedMinor += $paid;

                    $short = max(0, $monthlyDueMinor - $paid);
                    $lines[] = [
                        'type' => 'monthly_contribution', 'month' => $cycleMonth,
                        'dueDate' => payment_due_date($rules, 'monthly_contribution', $cycleMonth, $year),
                        'closed' => false, // C2c: closed months are not in $memberCycleMonths
                        'dueMinor' => $monthlyDueMinor, 'paidMinor' => $paid, 'owedMinor' => $short,
                        'overdueMinor' => in_array($cycleMonth, $memberOverdueMonths, true) ? $short : 0,
                    ];
                    if ($short > 0) {
                        $missing[] = $cycleMonth . ' contribution';
                        $owedMinor += $short;
                        $late = in_array($cycleMonth, $memberOverdueMonths, true);
                        if ($late) {
                            $overdueLabels[] = $cycleMonth . ' contribution';
                            $overdueMinor += $short;
                        }
                        $items[] = payment_debt_item(
                            'monthly_contribution',
                            $cycleMonth . ' contribution',
                            $cycleMonth,
                            $short,
                            payment_due_date($rules, 'monthly_contribution', $cycleMonth, $year),
                            $late
                        );
                    }
                }
            }

            // The selected month in isolation, for the month-scoped row. Read
            // separately because $month is not necessarily inside $cycleMonths
            // (an explicit ?month= may ask about any month of the year).
            if ($monthlyDueMinor !== null) {
                $monthCollectedMinor += payment_settled_minor(
                    $pdo,
                    $groupId,
                    $uid,
                    'monthly_contribution',
                    $year,
                    $month
                );
            }

            // Service fee — like seed money, a cycle-entry obligation.
            if ($feeRequired && $feeDueMinor !== null) {
                $paid = payment_settled_minor($pdo, $groupId, $uid, 'service_fee', $year);
                $feeCollectedMinor += $paid;
                $short = $feeClosed ? 0 : max(0, $feeDueMinor - $paid); // C2c
                $lines[] = [
                    'type' => 'service_fee', 'month' => null,
                    'dueDate' => payment_due_date($rules, 'service_fee', null, $year), 'closed' => $feeClosed,
                    'dueMinor' => $feeClosed ? 0 : $feeDueMinor, 'paidMinor' => $paid,
                    'owedMinor' => $short, 'overdueMinor' => $feeLate ? $short : 0,
                ];
                if ($short > 0) {
                    $missing[] = 'Service fee';
                    $owedMinor += $short;
                    if ($feeLate) {
                        $overdueLabels[] = 'Service fee';
                        $overdueMinor += $short;
                    }
                    $items[] = payment_debt_item(
                        'service_fee',
                        'Service fee',
                        null,
                        $short,
                        payment_due_date($rules, 'service_fee', null, $year),
                        $feeLate
                    );
                }
            }

            if ($owedMinor > 0) {
                $items = payment_sort_debt_items($items);
                $behind[] = [
                    'uid' => $uid,
                    'name' => $m['fullName'] !== null ? (string) $m['fullName'] : 'Unknown',
                    'missing' => $missing,
                    'overdueMissing' => $overdueLabels,
                    'owed' => money_from_minor($owedMinor),
                    // owed === overdue + notYetDue, always.
                    'overdue' => money_from_minor($overdueMinor),
                    'notYetDue' => money_from_minor($owedMinor - $overdueMinor),
                    'isOverdue' => $overdueMinor > 0,
                    // Oldest debt first: the one that has been outstanding
                    // longest is the one a treasurer chases first.
                    'items' => $items,
                    // The earliest unpaid due date — "what should I chase, and
                    // how late is it" in a single field the list can sort on.
                    'oldestDueDate' => $items === [] ? null : $items[0]['dueDate'],
                    'owedMinor' => $owedMinor,
                    'overdueMinor' => $overdueMinor,
                ];
            }
        }

        // Most-owing first — the order a treasurer works the list in.
        usort($behind, static fn($a, $b) => $b['owedMinor'] <=> $a['owedMinor']);

        $memberCount = count($members);

        // Cycle-to-date expectation: the entry obligations once each, plus one
        // contribution per member per month the cycle has actually raised.
        $expectedToDateMinor = 0;
        if ($seedDueMinor !== null) {
            $expectedToDateMinor += $seedDueMinor * $memberCount;
        }
        if ($feeRequired && $feeDueMinor !== null) {
            $expectedToDateMinor += $feeDueMinor * $memberCount;
        }
        if ($monthlyDueMinor !== null) {
            // C2c: summed per member (each member's own closed months left out).
            $expectedToDateMinor += $monthlyDueMinor * $monthlyMonthsToDate;
        }

        $collectedToDateMinor = $seedCollectedMinor + $feeCollectedMinor + $cycleMonthlyCollectedMinor;

        // Derived from the per-member rows, not computed a second way — this is
        // what makes sum(behind[].owed) === toDate.outstanding a guarantee
        // rather than a coincidence.
        $outstandingToDateMinor = 0;
        $overdueToDateMinor = 0;
        $membersOverdue = 0;
        foreach ($behind as $row) {
            $outstandingToDateMinor += $row['owedMinor'];
            $overdueToDateMinor += $row['overdueMinor'];
            if ($row['overdueMinor'] > 0) {
                $membersOverdue++;
            }
        }

        foreach ($behind as &$row) {
            unset($row['owedMinor'], $row['overdueMinor']);
        }
        unset($row);

        $expectedMonthMinor = $monthlyDueMinor === null ? 0 : $monthlyDueMinor * $memberCount;
        $shortfallMinor = max(0, $expectedMonthMinor - $monthCollectedMinor);

        $received = payment_received_by_period_minor($pdo, $groupId);

        return ['lines' => $lines, 'payload' => [
            'month' => $month,
            'year' => $year,
            'memberCount' => $memberCount,
            'monthlyDuePerMember' => $monthlyDueMinor === null ? null : money_from_minor($monthlyDueMinor),

            // ── Scope 1: the selected month, on its own ──────────────────────
            'expectedThisMonth' => money_from_minor($expectedMonthMinor),
            'collectedThisMonth' => money_from_minor($monthCollectedMinor),
            'shortfallThisMonth' => money_from_minor($shortfallMinor),
            // Percent complete, integer 0-100, computed server-side so the
            // client never divides money.
            'percentCollected' => $expectedMonthMinor > 0
                ? (int) min(100, intdiv($monthCollectedMinor * 100, $expectedMonthMinor))
                : 100,
            // Whether this month's money is LATE or simply not collected yet.
            // Without this the UI cannot tell a genuine shortfall from a month
            // that has not reached its due date.
            'monthDueDate' => $monthDueDate,
            'monthIsOverdue' => $monthIsDue,

            // ── Scope 2: cycle-to-date — what the per-member list adds up to ──
            'toDate' => [
                'monthsCounted' => $cycleMonths,
                'overdueMonths' => $overdueMonths,
                'expected' => money_from_minor($expectedToDateMinor),
                'collected' => money_from_minor($collectedToDateMinor),
                'outstanding' => money_from_minor($outstandingToDateMinor),
                'overdue' => money_from_minor($overdueToDateMinor),
                'notYetDue' => money_from_minor($outstandingToDateMinor - $overdueToDateMinor),
                'percentCollected' => $expectedToDateMinor > 0
                    ? (int) min(100, intdiv($collectedToDateMinor * 100, $expectedToDateMinor))
                    : 100,
            ],

            'seedCollected' => money_from_minor($seedCollectedMinor),
            'serviceFeeCollected' => money_from_minor($feeCollectedMinor),
            'serviceFeeRequired' => $feeRequired,

            // membersBehind counts members who are LATE — the follow-up list.
            // membersOwing counts anyone with an outstanding balance, late or
            // not. Conflating the two is what produced "5 of 5 members behind"
            // for a month that had not yet fallen due.
            'membersBehind' => $membersOverdue,
            'membersOwing' => count($behind),
            'membersOnTrack' => $memberCount - count($behind),
            'behind' => $behind,

            // ── Scope 3 (C1b): money RECEIVED, by the date it was paid ───────
            // Different question from collectedThisMonth (which is "paid toward
            // this month's contribution"). Keyed by the Payments period picker.
            'receivedInPeriod' => array_map('money_from_minor', $received),
        ]];
    }
}

if (!function_exists('payment_received_by_period_minor')) {
    /**
     * C1b: money received (approved/completed payments rows: seed money,
     * contributions, service fee, whatever month they were owed for), bucketed
     * by the date it was paid — COALESCE(paidAt, createdAt) — against TODAY on
     * the server clock. Late fees (penalty_settlements) and loan repayments
     * (loan_payments) are not payments rows and are not included.
     *
     * Keys match the Payments period picker: all, month, quarter, year, q1-q4
     * (quarters of the current year).
     *
     * C15: pass $byType (an array) to also get the SAME rows split by
     * paymentType => ['month', 'year', 'cycle'] minor units; 'cycle' counts
     * rows received at or after $cycleSinceAt (null = all time). The returned
     * totals are unchanged by it.
     *
     * @return array<string,int> period key => minor units
     */
    function payment_received_by_period_minor(PDO $pdo, string $groupId, ?array &$byType = null, ?string $cycleSinceAt = null): array
    {
        $out = ['all' => 0, 'month' => 0, 'quarter' => 0, 'year' => 0, 'q1' => 0, 'q2' => 0, 'q3' => 0, 'q4' => 0];

        $stmt = $pdo->prepare(
            'SELECT paymentType, amountPaid, COALESCE(paidAt, createdAt) AS receivedAt FROM payments '
            . "WHERE groupId = :groupId AND approvalStatus IN ('approved', 'completed')"
        );
        $stmt->execute([':groupId' => $groupId]);

        $nowYear = (int) date('Y');
        $nowMonth = (int) date('n');
        $nowQuarter = intdiv($nowMonth - 1, 3) + 1;

        foreach ($stmt->fetchAll() as $row) {
            $minor = money_to_minor(trim((string) $row['amountPaid']));
            $out['all'] += $minor;
            $at = (string) ($row['receivedAt'] ?? '');
            $typeKey = null;
            if (is_array($byType)) {
                $typeKey = (string) $row['paymentType'];
                $byType[$typeKey] ??= ['month' => 0, 'year' => 0, 'cycle' => 0];
                if ($cycleSinceAt === null || $at >= $cycleSinceAt) {
                    $byType[$typeKey]['cycle'] += $minor;
                }
            }
            if (!preg_match('/^(\d{4})-(\d{2})/', $at, $mm)) {
                continue;
            }
            if ((int) $mm[1] !== $nowYear) {
                continue;
            }
            $m = (int) $mm[2];
            $q = intdiv($m - 1, 3) + 1;
            $out['year'] += $minor;
            $out['q' . $q] += $minor;
            if ($q === $nowQuarter) {
                $out['quarter'] += $minor;
            }
            if ($m === $nowMonth) {
                $out['month'] += $minor;
            }
            if ($typeKey !== null) {
                $byType[$typeKey]['year'] += $minor;
                if ($m === $nowMonth) {
                    $byType[$typeKey]['month'] += $minor;
                }
            }
        }

        return $out;
    }
}

if (!function_exists('group_payments_by_type')) {
    /**
     * GET payments.byType {groupId, period: month|year|cycle} (C15, owner
     * 2026-12-08) - the Payments page "Money by type" table. ADMIN-EQUIVALENT
     * ONLY, read-only. One row per type (seed_money, monthly_contribution,
     * service_fee, late_fees) and an 'all' row = their exact sum.
     *
     * NO SECOND FORMULA. Every figure is a sum of lines the existing readers
     * already produce:
     *   - seed / monthly / fee: payment_compliance_data() lines (the
     *     payments.compliance loop): dueSoFar, paid, stillOwed, overdue.
     *     Closed obligations (C2c) are left out (due 0, owed 0, paid not counted).
     *   - late fees owed: group_live_contribution_penalty_minor() lines (the
     *     payments.groupArrears penaltyAccrued loop); overdue = owed (a late
     *     fee is payable at once); paid = contribution penalty_settlements
     *     (paymentId set, as accountingSummary); dueSoFar = paid + owed.
     *     Loan late fees are not here (they are paid with loan repayments).
     *   - receivedInPeriod: payment_received_by_period_minor() by pay date
     *     (any month owed); late fees by settledAt.
     *
     * period: which obligations count - month = this month's contribution and
     * any seed money / service fee due this month; year and cycle = every
     * obligation the year-scoped clock has raised so far (the same set, the
     * whole app is scoped to the calendar year). Received: month / year by
     * pay date; cycle = since the last settled share-out ended (all time if
     * there was none).
     *
     * Checked here, refused (500) if broken: all = sum of the type rows; the
     * three contribution types' stillOwed = compliance toDate.outstanding and
     * their overdue = groupArrears arrears (unscoped).
     */
    function group_payments_by_type(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        require_role($groupId, PAYMENT_ADMIN_ROLES);

        $period = (string) ($_GET['period'] ?? 'month');
        if (!in_array($period, ['month', 'year', 'cycle'], true)) {
            json_error('period must be one of: month, year, cycle.', 422);
        }

        $pdo = getDbConnection();
        $year = (int) date('Y');
        $monthIndex = (int) date('n') - 1;
        $monthName = PAYMENT_MONTHS[$monthIndex];
        $nowYm = date('Y-m');

        $comp = payment_compliance_data($pdo, $groupId, $year, $monthIndex);
        $rules = payment_fetch_rules($pdo, $groupId);
        $penLines = [];
        $live = group_live_contribution_penalty_minor($pdo, $groupId, $rules, $year, $penLines);

        // "Whole cycle" for money received: since the last settled share-out
        // ended (its window is half-open [start, end), cycle.php).
        $cycleSinceAt = null;
        foreach (($rules['settledWindowsGroup'] ?? []) as $w) {
            $endAt = (string) ($w['endAt'] ?? '');
            if ($endAt !== '' && ($cycleSinceAt === null || $endAt > $cycleSinceAt)) {
                $cycleSinceAt = $endAt;
            }
        }
        $receivedByType = [];
        payment_received_by_period_minor($pdo, $groupId, $receivedByType, $cycleSinceAt);

        $inPeriod = static function (string $type, ?string $month, ?string $dueDate) use ($period, $monthName, $nowYm): bool {
            if ($period !== 'month') {
                return true;
            }
            if ($type === 'monthly_contribution') {
                return $month === $monthName;
            }
            return $dueDate !== null && substr($dueDate, 0, 7) === $nowYm;
        };

        $labels = [
            'seed_money' => 'Seed money',
            'monthly_contribution' => 'Monthly contributions',
            'service_fee' => 'Service fee',
            'late_fees' => 'Late fees',
        ];
        $acc = [];
        foreach ($labels as $type => $label) {
            $acc[$type] = ['due' => 0, 'paid' => 0, 'owed' => 0, 'overdue' => 0, 'received' => 0];
        }

        // Seed / monthly / fee, and the unscoped totals the checks below use.
        $allOwedMinor = 0;
        $allOverdueMinor = 0;
        foreach ($comp['lines'] as $line) {
            $allOwedMinor += $line['owedMinor'];
            $allOverdueMinor += $line['overdueMinor'];
            if ($line['closed'] || !$inPeriod($line['type'], $line['month'], $line['dueDate'])) {
                continue;
            }
            $acc[$line['type']]['due'] += $line['dueMinor'];
            $acc[$line['type']]['paid'] += $line['paidMinor'];
            $acc[$line['type']]['owed'] += $line['owedMinor'];
            $acc[$line['type']]['overdue'] += $line['overdueMinor'];
        }
        foreach (['seed_money', 'monthly_contribution', 'service_fee'] as $type) {
            $acc[$type]['received'] = (int) ($receivedByType[$type][$period] ?? 0);
        }

        // Late fees still owed, per obligation in the period.
        foreach ($penLines as $line) {
            if ($inPeriod($line['type'], $line['month'], $line['dueDate'])) {
                $acc['late_fees']['owed'] += $line['penaltyMinor'];
            }
        }
        $acc['late_fees']['overdue'] = $acc['late_fees']['owed'];

        // Late fees paid: contribution settlements of ACTIVE members on an
        // obligation of this year that is not closed and falls in the period.
        $activeStmt = $pdo->prepare("SELECT uid, joinedAt FROM members WHERE groupId = :groupId AND status = 'active'");
        $activeStmt->execute([':groupId' => $groupId]);
        $joinedByUid = [];
        foreach ($activeStmt->fetchAll() as $m) {
            $joinedByUid[(string) $m['uid']] = $m['joinedAt'] === null ? null : (string) $m['joinedAt'];
        }
        $memberRules = [];
        $paidStmt = $pdo->prepare(
            'SELECT ps.amountPaid, p.uid, p.paymentType, p.year, p.month FROM penalty_settlements ps '
            . 'JOIN payments p ON p.paymentId = ps.paymentId AND p.groupId = ps.groupId '
            . 'WHERE ps.groupId = :groupId AND ps.paymentId IS NOT NULL'
        );
        $paidStmt->execute([':groupId' => $groupId]);
        foreach ($paidStmt->fetchAll() as $row) {
            $uid = (string) $row['uid'];
            $type = (string) $row['paymentType'];
            if (!array_key_exists($uid, $joinedByUid) || (int) $row['year'] !== $year || !isset($labels[$type])) {
                continue;
            }
            $memberRules[$uid] ??= payment_rules_for_member($rules, $joinedByUid[$uid], $uid);
            $month = $row['month'] === null ? null : (string) $row['month'];
            if ($type === 'monthly_contribution') {
                $closed = $month === null || payment_month_closed($memberRules[$uid], $month, $year);
                $dueDate = $month === null ? null : payment_due_date($rules, $type, $month, $year);
            } else {
                $closed = payment_one_off_closed($memberRules[$uid], $type, $year);
                $dueDate = payment_due_date($rules, $type, null, $year);
            }
            if ($closed || !$inPeriod($type, $month, $dueDate)) {
                continue;
            }
            $acc['late_fees']['paid'] += money_to_minor(trim((string) $row['amountPaid']));
        }
        $acc['late_fees']['due'] = $acc['late_fees']['paid'] + $acc['late_fees']['owed'];

        // Late fees received, by the date they were paid.
        $recvStmt = $pdo->prepare(
            'SELECT amountPaid, COALESCE(settledAt, createdAt) AS receivedAt FROM penalty_settlements '
            . 'WHERE groupId = :groupId AND paymentId IS NOT NULL'
        );
        $recvStmt->execute([':groupId' => $groupId]);
        foreach ($recvStmt->fetchAll() as $row) {
            $at = (string) ($row['receivedAt'] ?? '');
            $hit = $period === 'cycle'
                ? ($cycleSinceAt === null || $at >= $cycleSinceAt)
                : substr($at, 0, $period === 'month' ? 7 : 4) === ($period === 'month' ? $nowYm : (string) $year);
            if ($hit) {
                $acc['late_fees']['received'] += money_to_minor(trim((string) $row['amountPaid']));
            }
        }

        // All = the exact sum of the four type rows.
        $all = ['due' => 0, 'paid' => 0, 'owed' => 0, 'overdue' => 0, 'received' => 0];
        foreach ($acc as $figures) {
            foreach ($all as $k => $_) {
                $all[$k] += $figures[$k];
            }
        }

        // The checks. A table that does not add up is not shown.
        $problems = [];
        foreach ($all as $k => $v) {
            if ($v !== array_sum(array_column($acc, $k))) {
                $problems[] = "all.{$k} is not the sum of the types";
            }
        }
        if ($allOwedMinor !== money_to_minor($comp['payload']['toDate']['outstanding'])) {
            $problems[] = 'still owed differs from payments.compliance toDate.outstanding';
        }
        if ($allOverdueMinor !== $live['arrearsMinor']) {
            $problems[] = 'overdue differs from payments.groupArrears arrears';
        }
        if ($problems !== []) {
            error_log('payments.byType ' . $groupId . ': ' . implode('; ', $problems));
            json_error('These money figures do not add up, so they are not shown. Please report this.', 500);
        }

        $rows = [];
        foreach ($labels + ['all' => 'All types'] as $type => $label) {
            $f = $type === 'all' ? $all : $acc[$type];
            $rows[] = [
                'type' => $type,
                'label' => $label,
                'dueSoFar' => money_from_minor($f['due']),
                'paid' => money_from_minor($f['paid']),
                'stillOwed' => money_from_minor($f['owed']),
                'overdue' => money_from_minor($f['overdue']),
                'receivedInPeriod' => money_from_minor($f['received']),
            ];
        }

        json_response([
            'period' => $period,
            'year' => $year,
            'month' => $monthName,
            // Start of "Whole cycle" for money received; null = no share-out yet (all time).
            'cycleSince' => $cycleSinceAt,
            'serviceFeeRequired' => (bool) ($comp['payload']['serviceFeeRequired'] ?? false),
            // D2: server time the figures were worked out (read-only). The windows are
            // period/year/month (owed) and period/cycleSince (received) above.
            'asOf' => (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
            'rows' => $rows,
        ]);
    }
}

if (!function_exists('group_accounting_summary_period_drill')) {
    /**
     * Period drill-down behind payments.accountingSummary's opt-in `figure`
     * param (J3 slice 1). Called AFTER require_role() has already gated the
     * caller — no second auth check here, deliberately.
     *
     * For each figure this reuses the EXACT column + status filter the
     * cumulative block in group_accounting_summary() below sums, adding only
     * a date WHERE — so periodTotal is a subset of the cumulative figure by
     * construction and the two can never drift apart. Row-wise
     * money_to_minor(), never SQL SUM(), never a float.
     *
     * payments carries its own INT year + ENUM month, so those columns drive
     * the WHERE directly. loans and loan_payments have no such columns — only
     * approvedAt — so period scoping there uses YEAR(approvedAt) /
     * MONTH(approvedAt). A loan or loan_payments row whose approvedAt is NULL
     * (should not happen for anything in an approved/disbursed/completed
     * status, but the schema does not forbid it) is invisible to EVERY period
     * drill while still counting toward the cumulative total — a
     * reconciliation leak, not a bug in this function; report it if seen.
     *
     * loans.borrowerName and loan_payments.userName are already stored
     * verbatim on those rows (loans has no `uid` column at all — it is keyed
     * by `borrowerId`), so no JOIN to users is needed for those two figures.
     * Only totalContributed needs it, via payments.uid = users.uid.
     */
    function group_accounting_summary_period_drill(
        string $groupId,
        string $figure,
        int $year,
        ?string $month,
        ?int $monthNumber
    ): void {
        $pdo = getDbConnection();
        $totalMinor = 0;
        $rows = [];
        $unmonthed = null;

        switch ($figure) {
            case 'totalContributed':
                $sql = 'SELECT p.amountPaid AS amountPaid, p.paymentType AS type, '
                    . 'p.month AS month, p.approvedAt AS approvedAt, u.fullName AS memberName '
                    . 'FROM payments p LEFT JOIN users u ON u.uid = p.uid '
                    . "WHERE p.groupId = :groupId AND p.approvalStatus IN ('approved', 'completed') "
                    . 'AND p.year = :year';
                $params = [':groupId' => $groupId, ':year' => $year];
                if ($month !== null) {
                    $sql .= ' AND p.month = :month';
                    $params[':month'] = $month;
                }
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                foreach ($stmt->fetchAll() as $row) {
                    $amountMinor = money_to_minor(trim((string) $row['amountPaid']));
                    $totalMinor += $amountMinor;
                    $rows[] = [
                        'memberName' => $row['memberName'],
                        'type' => $row['type'],
                        'month' => $row['month'],
                        'amountPaid' => money_from_minor($amountMinor),
                        'approvedAt' => $row['approvedAt'],
                    ];
                }

                /* D4 — the one-time, no-month portion of the year (owner
                 * decision: show it as a separate labelled line, never hide it
                 * and never misattribute it to a month).
                 *
                 * Seed money is a cycle-entry joining stake, not a monthly
                 * obligation, so those rows carry `month = NULL`. A
                 * month-scoped drill therefore legitimately excludes them, and
                 * twelve months would not add up to the year without this
                 * line. Computed by its own query against the SAME year and
                 * status filter so it holds whether or not a month is
                 * selected: when no month is chosen it is a subset already
                 * inside periodTotal; when one is chosen it sits outside it.
                 * `includedInPeriodTotal` tells the client which, so the
                 * client never has to work it out — or add anything up.
                 *
                 * Broken down BY TYPE rather than labelled "seed money" here:
                 * seed money is the only no-month type today, but the label
                 * belongs to whatever the data actually says, not to an
                 * assumption this query cannot verify. */
                $unmonthedSql = 'SELECT p.paymentType AS type, p.amountPaid AS amountPaid '
                    . 'FROM payments p '
                    . "WHERE p.groupId = :groupId AND p.approvalStatus IN ('approved', 'completed') "
                    . 'AND p.year = :year AND p.month IS NULL';
                $unmonthedStmt = $pdo->prepare($unmonthedSql);
                $unmonthedStmt->execute([':groupId' => $groupId, ':year' => $year]);
                $unmonthedMinor = 0;
                $byTypeMinor = [];
                foreach ($unmonthedStmt->fetchAll() as $row) {
                    $amountMinor = money_to_minor(trim((string) $row['amountPaid']));
                    $unmonthedMinor += $amountMinor;
                    $type = (string) $row['type'];
                    $byTypeMinor[$type] = ($byTypeMinor[$type] ?? 0) + $amountMinor;
                }
                $byType = [];
                foreach ($byTypeMinor as $type => $minor) {
                    $byType[] = ['type' => $type, 'amount' => money_from_minor($minor)];
                }
                $unmonthed = [
                    'total' => money_from_minor($unmonthedMinor),
                    'includedInPeriodTotal' => $month === null,
                    'byType' => $byType,
                ];
                break;

            case 'totalDisbursed':
                $sql = 'SELECT borrowerName, principalAmount, status, approvedAt FROM loans '
                    . "WHERE groupId = :groupId AND status IN ('approved', 'disbursed', 'completed', 'defaulted') "
                    . 'AND YEAR(approvedAt) = :year';
                $params = [':groupId' => $groupId, ':year' => $year];
                if ($monthNumber !== null) {
                    $sql .= ' AND MONTH(approvedAt) = :month';
                    $params[':month'] = $monthNumber;
                }
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                foreach ($stmt->fetchAll() as $row) {
                    $amountMinor = money_to_minor(trim((string) $row['principalAmount']));
                    $totalMinor += $amountMinor;
                    $rows[] = [
                        'borrowerName' => $row['borrowerName'],
                        'principalAmount' => money_from_minor($amountMinor),
                        'status' => $row['status'],
                        'approvedAt' => $row['approvedAt'],
                    ];
                }
                break;

            case 'loanRepaymentsReceived':
                $sql = 'SELECT userName AS borrowerName, amount, approvedAt FROM loan_payments '
                    . "WHERE groupId = :groupId AND status = 'approved' AND YEAR(approvedAt) = :year";
                $params = [':groupId' => $groupId, ':year' => $year];
                if ($monthNumber !== null) {
                    $sql .= ' AND MONTH(approvedAt) = :month';
                    $params[':month'] = $monthNumber;
                }
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                foreach ($stmt->fetchAll() as $row) {
                    $amountMinor = money_to_minor(trim((string) $row['amount']));
                    $totalMinor += $amountMinor;
                    $rows[] = [
                        'borrowerName' => $row['borrowerName'],
                        'amount' => money_from_minor($amountMinor),
                        'approvedAt' => $row['approvedAt'],
                    ];
                }
                break;

            case 'interestEarned':
                $sql = 'SELECT userName AS borrowerName, interestPortion, amount, approvedAt FROM loan_payments '
                    . "WHERE groupId = :groupId AND status = 'approved' AND YEAR(approvedAt) = :year";
                $params = [':groupId' => $groupId, ':year' => $year];
                if ($monthNumber !== null) {
                    $sql .= ' AND MONTH(approvedAt) = :month';
                    $params[':month'] = $monthNumber;
                }
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                foreach ($stmt->fetchAll() as $row) {
                    $interestMinor = money_to_minor(trim((string) $row['interestPortion']));
                    $totalMinor += $interestMinor;
                    $rows[] = [
                        'borrowerName' => $row['borrowerName'],
                        'interestPortion' => money_from_minor($interestMinor),
                        'amount' => money_from_minor(money_to_minor(trim((string) $row['amount']))),
                        'approvedAt' => $row['approvedAt'],
                    ];
                }
                break;
        }

        $payload = [
            'figure' => $figure,
            'year' => $year,
            'month' => $month,
            'periodTotal' => money_from_minor($totalMinor),
            'rows' => $rows,
        ];
        // Additive and figure-specific: only totalContributed has a no-month
        // portion (loans and loan_payments are dated by approvedAt, so every
        // row belongs to a month). Absent for the other three figures.
        if ($unmonthed !== null) {
            $payload['unmonthed'] = $unmonthed;
        }
        json_response($payload);
    }
}

if (!function_exists('payment_group_cash_position')) {
    /**
     * The group's cash position and its inputs, in integer minor units: the ONE
     * place the "cash the group holds" figure is computed. Shared by
     * payments.accountingSummary (admin "Cash left") and payments.groupMoney
     * (every member, SIMPLIFY_PLAN C12), so the two can never disagree.
     *
     *   cash = settled contributions + approved loan repayments
     *        + contribution penalties collected (penalty_settlements with a
     *          paymentId; a loan penalty is already inside loan_payments.amount)
     *        - loans lent (principalAmount, approved/disbursed/completed/defaulted)
     *        - money paid out to members (settled cycle_payouts.payoutAmount +
     *          members.exitSettledAmount)
     *
     * outstandingLoanPrincipalMinor = remainingBalance summed over the same loan
     * status set. Every column is summed ROW-WISE via money_to_minor(), never SQL
     * SUM() on a DECIMAL and never a float. Group totals only: nothing per member
     * is returned. Read-only; no penalty engine runs here (it can refuse on a
     * set-up fault, and the cash figure must not).
     *
     * @return array<string,int>
     */
    function payment_group_cash_position(PDO $pdo, string $groupId): array
    {
        // --- Settled contributions (total + per-type breakdown). ---
        $stmt = $pdo->prepare(
            "SELECT amountPaid, paymentType FROM payments WHERE groupId = :groupId "
            . "AND approvalStatus IN ('approved', 'completed')"
        );
        $stmt->execute([':groupId' => $groupId]);
        $totalContributedMinor = 0;
        $seedMoneyContributedMinor = 0;
        $monthlyContributionContributedMinor = 0;
        $serviceFeeContributedMinor = 0;
        foreach ($stmt->fetchAll() as $row) {
            $minor = money_to_minor(trim((string) $row['amountPaid']));
            $totalContributedMinor += $minor;
            switch ($row['paymentType']) {
                case 'seed_money':
                    $seedMoneyContributedMinor += $minor;
                    break;
                case 'monthly_contribution':
                    $monthlyContributionContributedMinor += $minor;
                    break;
                case 'service_fee':
                    $serviceFeeContributedMinor += $minor;
                    break;
            }
        }

        // --- Disbursed loans. ---
        $stmt = $pdo->prepare(
            "SELECT principalAmount, remainingBalance FROM loans WHERE groupId = :groupId "
            . "AND status IN ('approved', 'disbursed', 'completed', 'defaulted')"
        );
        $stmt->execute([':groupId' => $groupId]);
        $totalDisbursedMinor = 0;
        $outstandingLoanPrincipalMinor = 0;
        foreach ($stmt->fetchAll() as $row) {
            $totalDisbursedMinor += money_to_minor(trim((string) $row['principalAmount']));
            $outstandingLoanPrincipalMinor += money_to_minor(trim((string) $row['remainingBalance']));
        }

        // --- Loan repayments. ---
        $stmt = $pdo->prepare(
            "SELECT amount, interestPortion FROM loan_payments WHERE groupId = :groupId "
            . "AND status = 'approved'"
        );
        $stmt->execute([':groupId' => $groupId]);
        $loanRepaymentsReceivedMinor = 0;
        $interestEarnedMinor = 0;
        foreach ($stmt->fetchAll() as $row) {
            $loanRepaymentsReceivedMinor += money_to_minor(trim((string) $row['amount']));
            $interestEarnedMinor += money_to_minor(trim((string) $row['interestPortion']));
        }

        // --- Penalty settlements: SETTLED facts only (collected / waived). ---
        $stmt = $pdo->prepare(
            'SELECT amountPaid, amountWaived, paymentId '
            . 'FROM penalty_settlements WHERE groupId = :groupId'
        );
        $stmt->execute([':groupId' => $groupId]);
        $penaltiesCollectedMinor = 0;
        $penaltiesWaivedMinor = 0;
        $contributionPenaltiesCollectedMinor = 0;
        foreach ($stmt->fetchAll() as $row) {
            $paid = money_to_minor(trim((string) $row['amountPaid']));
            $waived = money_to_minor(trim((string) $row['amountWaived']));

            $penaltiesCollectedMinor += $paid;
            $penaltiesWaivedMinor += $waived;

            if ($row['paymentId'] !== null) {
                $contributionPenaltiesCollectedMinor += $paid;
            }
        }

        // --- Money paid OUT to members other than loans: the settled cycle
        // share-out (payoutAmount is what was actually handed over; anything
        // withheld stays with the group) and deceased members' estate
        // settlements. ---
        $stmt = $pdo->prepare(
            "SELECT payoutAmount FROM cycle_payouts WHERE groupId = :groupId AND status = 'settled'"
        );
        $stmt->execute([':groupId' => $groupId]);
        $memberPayoutsMinor = 0;
        foreach ($stmt->fetchAll() as $row) {
            $memberPayoutsMinor += money_to_minor(trim((string) $row['payoutAmount']));
        }
        $stmt = $pdo->prepare(
            'SELECT exitSettledAmount FROM members WHERE groupId = :groupId AND exitSettledAmount IS NOT NULL'
        );
        $stmt->execute([':groupId' => $groupId]);
        foreach ($stmt->fetchAll() as $row) {
            $memberPayoutsMinor += money_to_minor(trim((string) $row['exitSettledAmount']));
        }

        // --- Group expenses (C3): bank charges, transfer fees, other costs the
        // group paid. Non-voided rows, all time, row by row. Screens never
        // subtract them again: cashPosition already excludes them. ---
        $stmt = $pdo->prepare('SELECT amount FROM group_expenses WHERE groupId = :groupId AND voidedAt IS NULL');
        $stmt->execute([':groupId' => $groupId]);
        $groupExpensesMinor = 0;
        foreach ($stmt->fetchAll() as $row) {
            $groupExpensesMinor += money_to_minor(trim((string) $row['amount']));
        }

        $cashPositionMinor = $totalContributedMinor
            + $loanRepaymentsReceivedMinor
            + $contributionPenaltiesCollectedMinor
            - $totalDisbursedMinor
            - $memberPayoutsMinor
            - $groupExpensesMinor;

        return [
            'totalContributedMinor' => $totalContributedMinor,
            'seedMoneyContributedMinor' => $seedMoneyContributedMinor,
            'monthlyContributionContributedMinor' => $monthlyContributionContributedMinor,
            'serviceFeeContributedMinor' => $serviceFeeContributedMinor,
            'totalDisbursedMinor' => $totalDisbursedMinor,
            'outstandingLoanPrincipalMinor' => $outstandingLoanPrincipalMinor,
            'loanRepaymentsReceivedMinor' => $loanRepaymentsReceivedMinor,
            'interestEarnedMinor' => $interestEarnedMinor,
            'penaltiesCollectedMinor' => $penaltiesCollectedMinor,
            'penaltiesWaivedMinor' => $penaltiesWaivedMinor,
            'contributionPenaltiesCollectedMinor' => $contributionPenaltiesCollectedMinor,
            'memberPayoutsMinor' => $memberPayoutsMinor,
            'groupExpensesMinor' => $groupExpensesMinor,
            'cashPositionMinor' => $cashPositionMinor,
        ];
    }
}

if (!function_exists('group_money_now')) {
    /**
     * GET payments.groupMoney (SIMPLIFY_PLAN C12, owner 2026-12-08: "money
     * available in the group should be transparent to all members"). ANY role
     * in the group; a non-member gets 403 from require_role. Group totals only,
     * never a uid, a name or another member's figure.
     *
     *   moneyInGroupNow = cashPosition (the admin "Cash left"), the real value,
     *                     negative when the books are short
     *   lentOutNow      = outstandingLoanPrincipal (loan balances still owed)
     *   availableToLend = max(0, cash): what the group can lend now
     *   asOf            = server time of the figure
     */
    function group_money_now(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        require_role($groupId, PAYMENT_ANY_MEMBER_ROLES);

        $cash = payment_group_cash_position(getDbConnection(), $groupId);

        json_response([
            'moneyInGroupNow' => money_from_minor($cash['cashPositionMinor']),
            'lentOutNow' => money_from_minor($cash['outstandingLoanPrincipalMinor']),
            'availableToLend' => money_from_minor(max(0, $cash['cashPositionMinor'])),
            'asOf' => (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
        ]);
    }
}

if (!function_exists('group_accounting_summary')) {
    /**
     * GET payments.accountingSummary — the group's FULL financial position,
     * server-side, in integer minor units. ADMIN-EQUIVALENT ONLY.
     *
     * Every money column is fetched raw and summed ROW-WISE via money_to_minor()
     * — never SQL SUM() on a DECIMAL column, never a float — same convention as
     * payment_settled_minor() above.
     *
     * cashPosition intentionally uses ONLY contributionPenaltiesCollected (the
     * paymentId-scoped half of penalty_settlements): loan-penalty collections are
     * already folded into loan_payments.amount, so adding penalty_settlements'
     * loanId-scoped rows on top would double-count them. cashPosition's inputs
     * are UNCHANGED by the live-penalty work below (real cash only).
     * cashPosition also subtracts money paid out to members: settled
     * cycle_payouts.payoutAmount and members.exitSettledAmount (estates).
     *
     * penaltiesCollected / penaltiesWaived are SETTLED facts from
     * penalty_settlements (unchanged). penaltiesOutstanding is the group's LIVE
     * outstanding penalty — contributions + loans, net of settlements — computed
     * by reusing the same live engines group_arrears_summary() and the
     * repayment schedule already use (group_live_contribution_penalty_minor(),
     * compute_loan_penalty()), never by summing penalty_settlements alone
     * (a settlement row only exists once a penalty has been paid or waived, so
     * that sum excludes every unsettled, still-accruing penalty). penaltiesCharged
     * is then the derived identity: collected + waived + outstanding.
     */
    function group_accounting_summary(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        require_role($groupId, PAYMENT_ADMIN_ROLES);

        // --- Opt-in period drill-down (J3 slice 1). Present ONLY when the
        // caller passes `figure` — the cumulative path below is completely
        // untouched otherwise. group_accounting_summary_period_drill() always
        // ends in json_response()/json_error(), both of which exit(), so this
        // branch can never fall through into the cumulative code below. ---
        $figureParam = isset($_GET['figure']) ? trim((string) $_GET['figure']) : '';
        if ($figureParam !== '') {
            if (!in_array($figureParam, PAYMENT_ACCOUNTING_DRILL_FIGURES, true)) {
                json_error('figure not available for period drill-down', 422);
            }

            $yearParam = $_GET['year'] ?? null;
            if ($yearParam === null || $yearParam === '' || !ctype_digit((string) $yearParam)) {
                json_error('year is required', 422);
            }
            $yearInt = (int) $yearParam;
            if ($yearInt < 2000 || $yearInt > 2100) {
                json_error('year is required', 422);
            }

            $monthParam = null;
            $monthNumber = null;
            if (isset($_GET['month']) && trim((string) $_GET['month']) !== '') {
                $monthParam = trim((string) $_GET['month']);
                $monthIndex = array_search($monthParam, PAYMENT_MONTHS, true);
                if ($monthIndex === false) {
                    json_error('Invalid month', 422);
                }
                // PAYMENT_MONTHS index is 0-based (January = 0); the calendar
                // month number MYSQL's MONTH() returns is 1-based.
                $monthNumber = $monthIndex + 1;
            }

            group_accounting_summary_period_drill($groupId, $figureParam, $yearInt, $monthParam, $monthNumber);
        }

        $pdo = getDbConnection();

        // --- Contributions, loans, repayments, settled penalties, payouts and
        // the cash position: ONE shared helper, the same one payments.groupMoney
        // (every member) uses, so the two figures can never disagree. ---
        $cash = payment_group_cash_position($pdo, $groupId);
        $totalContributedMinor = $cash['totalContributedMinor'];
        $seedMoneyContributedMinor = $cash['seedMoneyContributedMinor'];
        $monthlyContributionContributedMinor = $cash['monthlyContributionContributedMinor'];
        $serviceFeeContributedMinor = $cash['serviceFeeContributedMinor'];
        $totalDisbursedMinor = $cash['totalDisbursedMinor'];
        $outstandingLoanPrincipalMinor = $cash['outstandingLoanPrincipalMinor'];
        $loanRepaymentsReceivedMinor = $cash['loanRepaymentsReceivedMinor'];
        $interestEarnedMinor = $cash['interestEarnedMinor'];
        $penaltiesCollectedMinor = $cash['penaltiesCollectedMinor'];
        $penaltiesWaivedMinor = $cash['penaltiesWaivedMinor'];

        // --- Live outstanding penalty (contributions + loans, NET of
        // settlements) — the group's TRUE current penalty receivable, not just
        // what has already been settled against penalty_settlements. Reuses
        // the exact same live engines the "Arrears" tile
        // (group_live_contribution_penalty_minor(), shared with
        // group_arrears_summary()) and the loan repayment schedule
        // (compute_loan_penalty(), which already nets its loan's own
        // settlements) already use, so this figure can never drift from those.
        //
        // Contribution penalty is CURRENT-YEAR-SCOPED (date('Y')) — same
        // scope as the year-scoped live engine and the arrears tile; this is
        // deliberately NOT an all-time summation.
        $contributionRules = payment_fetch_rules($pdo, $groupId);
        $loanPenaltyRules = penalty_fetch_rules($pdo, $groupId);
        $year = (int) date('Y');

        $liveContribution = group_live_contribution_penalty_minor($pdo, $groupId, $contributionRules, $year);
        $liveContributionPenaltyMinor = $liveContribution['penaltyMinor'];

        // Loans that can carry a live penalty: an approved-but-undisbursed loan
        // has no repayment schedule yet and a completed loan short-circuits to
        // zero inside compute_loan_penalty() itself, so including them here is
        // harmless — this is the same status set the disbursed-loans query
        // above uses, for consistency.
        $loanStmt = $pdo->prepare(
            "SELECT loanId, status FROM loans WHERE groupId = :groupId "
            . "AND status IN ('approved', 'disbursed', 'completed', 'defaulted')"
        );
        $loanStmt->execute([':groupId' => $groupId]);
        $liveLoanPenaltyMinor = 0;
        foreach ($loanStmt->fetchAll() as $loanRow) {
            // Mirrors repayments.php's repayment_penalty_or_501(): the engine
            // throws rather than guessing when a group's penalty config cannot
            // be honoured (e.g. a percentage mode with no rate configured) — a
            // silently dropped penalty is worse than a failed request.
            try {
                $loanPenalty = compute_loan_penalty($loanRow, $loanPenaltyRules);
            } catch (RuntimeException $e) {
                json_error($e->getMessage(), 501);
            }
            $liveLoanPenaltyMinor += money_to_minor($loanPenalty['amountOutstanding']);
        }

        $penaltiesOutstandingMinor = $liveContributionPenaltyMinor + $liveLoanPenaltyMinor;
        $penaltiesChargedMinor = $penaltiesCollectedMinor + $penaltiesWaivedMinor + $penaltiesOutstandingMinor;

        $cashPositionMinor = $cash['cashPositionMinor'];

        json_response([
            'totalContributed' => money_from_minor($totalContributedMinor),
            'seedMoneyContributed' => money_from_minor($seedMoneyContributedMinor),
            'monthlyContributionContributed' => money_from_minor($monthlyContributionContributedMinor),
            'serviceFeeContributed' => money_from_minor($serviceFeeContributedMinor),
            'totalDisbursed' => money_from_minor($totalDisbursedMinor),
            'outstandingLoanPrincipal' => money_from_minor($outstandingLoanPrincipalMinor),
            'interestEarned' => money_from_minor($interestEarnedMinor),
            'loanRepaymentsReceived' => money_from_minor($loanRepaymentsReceivedMinor),
            'penaltiesCharged' => money_from_minor($penaltiesChargedMinor),
            'penaltiesCollected' => money_from_minor($penaltiesCollectedMinor),
            'penaltiesWaived' => money_from_minor($penaltiesWaivedMinor),
            'penaltiesOutstanding' => money_from_minor($penaltiesOutstandingMinor),
            'cashPosition' => money_from_minor($cashPositionMinor),
            // C3: non-voided group expenses, all time (already taken off cashPosition).
            'groupExpenses' => money_from_minor($cash['groupExpensesMinor']),
            // D2: server time the figures were worked out (read-only); all-time figures.
            'asOf' => (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
        ]);
    }
}

if (!function_exists('member_group_stats')) {
    /**
     * GET payments.groupStats — the small, member-safe transparency subset of
     * the group's financial position: memberCount, groupTotalContributed,
     * activeLoanCount. MEMBER-GATED (any role in the group may call this) —
     * unlike group_accounting_summary() above, this deliberately excludes
     * cashPosition, penalties, disbursement totals, and any per-member
     * breakdown. Scoped strictly to the caller's own group.
     */
    function member_group_stats(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        require_role($groupId, PAYMENT_ANY_MEMBER_ROLES);

        $pdo = getDbConnection();

        // --- Active member count. ---
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) AS n FROM members WHERE groupId = :groupId AND status = 'active'"
        );
        $stmt->execute([':groupId' => $groupId]);
        $memberCount = (int) $stmt->fetch()['n'];

        // --- Settled contributions, summed ROW-WISE via money_to_minor()
        // — never SQL SUM() on a DECIMAL column, never a float. ---
        $stmt = $pdo->prepare(
            "SELECT amountPaid FROM payments WHERE groupId = :groupId "
            . "AND approvalStatus IN ('approved', 'completed')"
        );
        $stmt->execute([':groupId' => $groupId]);
        $totalContributedMinor = 0;
        foreach ($stmt->fetchAll() as $row) {
            $totalContributedMinor += money_to_minor(trim((string) $row['amountPaid']));
        }

        // --- Active loan count. ---
        $stmt = $pdo->prepare(
            // Matches loan_member_standing() in loans.php: a disbursed loan is
            // only "active" while a balance remains, so a fully repaid loan left
            // at status 'approved' no longer inflates this count. 'pending' is
            // exempt from the balance test — not yet priced, so its balance is
            // legitimately 0 while the request is still open.
            "SELECT COUNT(*) AS n FROM loans WHERE groupId = :groupId "
            . "AND (status = 'pending' "
            . "     OR (status IN ('approved', 'disbursed') AND remainingBalance > 0))"
        );
        $stmt->execute([':groupId' => $groupId]);
        $activeLoanCount = (int) $stmt->fetch()['n'];

        json_response([
            'memberCount' => $memberCount,
            'groupTotalContributed' => money_from_minor($totalContributedMinor),
            'activeLoanCount' => $activeLoanCount,
        ]);
    }
}

if (!function_exists('payment_other_admin_exists')) {
    /**
     * Q2 (owner 2026-12-07) + ONE-ADMIN GROUPS (owner 2026-12-08): is there an
     * ACTIVE admin, senior_admin or treasurer in the group other than $uid?
     * When there is, an admin's own payment waits for them. When there is not,
     * nobody else could ever approve it, so it counts at once, flagged
     * selfApproved. Shared with repayments.php (same roles).
     */
    function payment_other_admin_exists(PDO $pdo, string $groupId, string $uid): bool
    {
        $in = implode(', ', array_fill(0, count(PAYMENT_ADMIN_ROLES), '?'));
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) AS n FROM members WHERE groupId = ? AND uid <> ? '
            . "AND status = 'active' AND role IN ({$in})"
        );
        $stmt->execute(array_merge([$groupId, $uid], PAYMENT_ADMIN_ROLES));

        return (int) $stmt->fetch()['n'] > 0;
    }
}

if (!function_exists('payment_write_audit')) {
    /**
     * One audit_logs row. performedByName and groupName are NOT NULL, so both
     * are read here. A duplicate logId raises PDOException 1062 to the caller
     * (the idempotency claim relies on that).
     */
    function payment_write_audit(
        PDO $pdo,
        array $caller,
        string $groupId,
        string $logId,
        string $action,
        string $entityType,
        string $entityId,
        ?array $before,
        ?array $after
    ): void {
        $stmt = $pdo->prepare('SELECT fullName FROM users WHERE uid = :uid LIMIT 1');
        $stmt->execute([':uid' => (string) $caller['uid']]);
        $performedByName = (string) ($stmt->fetchColumn() ?: '');
        $stmt = $pdo->prepare('SELECT groupName FROM `groups` WHERE groupId = :groupId LIMIT 1');
        $stmt->execute([':groupId' => $groupId]);
        $groupName = (string) ($stmt->fetchColumn() ?: '');

        $flags = JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE;
        $insert = $pdo->prepare(
            'INSERT INTO audit_logs (logId, action, entityType, entityId, performedBy, performedByName, '
            . 'performedByRole, groupId, groupName, changesBeforeJson, changesAfterJson, ipAddress, '
            . 'userAgent, timestamp) VALUES (:logId, :action, :entityType, :entityId, :performedBy, '
            . ':performedByName, :performedByRole, :groupId, :groupName, :before, :after, :ip, :ua, NOW())'
        );
        $insert->execute([
            ':logId' => $logId,
            ':action' => $action,
            ':entityType' => $entityType,
            ':entityId' => $entityId,
            ':performedBy' => (string) $caller['uid'],
            ':performedByName' => $performedByName,
            ':performedByRole' => (string) $caller['role'],
            ':groupId' => $groupId,
            ':groupName' => $groupName,
            ':before' => $before === null ? null : json_encode($before, $flags),
            ':after' => $after === null ? null : json_encode($after, $flags),
            ':ip' => isset($_SERVER['REMOTE_ADDR']) ? substr((string) $_SERVER['REMOTE_ADDR'], 0, 45) : null,
            ':ua' => isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : null,
        ]);
    }
}

if (!function_exists('payment_write_entry')) {
    /**
     * S1 rule 6: the ONE audit row an approval writes (payments.approve, a
     * record that counts at once, a sheet row that counts at once, and the
     * repayment twins). It is the "entry" a later reversal (C2b) targets and
     * keeps who recorded the money across top-ups.
     *
     * action 'payment.entry' / 'repayment.entry'; entityType 'payment' /
     * 'loan_payment'; entityId the row id; after = {added, penaltySettled,
     * recordedBy, approvedBy, paidAt, selfApproved, ...}.
     *
     * @return string the logId
     */
    function payment_write_entry(
        PDO $pdo,
        array $caller,
        string $groupId,
        string $action,
        string $entityType,
        string $entityId,
        ?array $before,
        array $after
    ): string {
        $logId = 'entry:' . bin2hex(random_bytes(16));
        payment_write_audit($pdo, $caller, $groupId, $logId, $action, $entityType, $entityId, $before, $after);

        return $logId;
    }
}

if (!function_exists('payment_recent_entry_exists')) {
    /**
     * S1 rule 4, the 120-second repeat guard (no idempotencyKey sent): did
     * THIS caller record-and-approve the same amount against the same target
     * (a payments row, or a loan) in the last 120 seconds? Read from the entry
     * rows; the window is the DATABASE clock, the same NOW() the rows carry.
     * Amounts compare as integer minor units, never as floats.
     *
     * @param string $matchKey 'entityId' (a payments row) or 'loanId'
     */
    function payment_recent_entry_exists(
        PDO $pdo,
        string $groupId,
        string $callerUid,
        string $action,
        string $matchKey,
        string $matchValue,
        int $amountMinor
    ): bool {
        $stmt = $pdo->prepare(
            'SELECT entityId, changesAfterJson FROM audit_logs '
            . 'WHERE groupId = :groupId AND action = :action AND performedBy = :uid '
            . 'AND timestamp >= NOW() - INTERVAL 120 SECOND '
            // C2b: a reversed entry is no longer money recorded; re-recording it is not a double click.
            . 'AND logId NOT IN (SELECT entryLogId FROM money_reversals WHERE groupId = :groupId2)'
        );
        $stmt->execute([':groupId' => $groupId, ':action' => $action, ':uid' => $callerUid, ':groupId2' => $groupId]);
        foreach ($stmt->fetchAll() as $row) {
            $after = json_decode((string) $row['changesAfterJson'], true);
            if (!is_array($after) || (string) ($after['recordedBy'] ?? '') !== $callerUid) {
                continue;
            }
            $value = $matchKey === 'entityId' ? (string) $row['entityId'] : (string) ($after[$matchKey] ?? '');
            if ($value !== $matchValue) {
                continue;
            }
            try {
                if (money_to_minor((string) ($after['added'] ?? '')) === $amountMinor) {
                    return true;
                }
            } catch (InvalidArgumentException $e) {
                continue;
            }
        }

        return false;
    }
}

if (!function_exists('payment_idempotency_key')) {
    /**
     * The optional idempotencyKey of payments.record / repayments.record (S1
     * rule 4): null when absent, the lower-cased UUID when valid, else 422.
     * Called before require_role (a shape check, as the handlers' others).
     */
    function payment_idempotency_key(array $body): ?string
    {
        $key = $body['idempotencyKey'] ?? null;
        if ($key === null || $key === '') {
            return null;
        }
        if (!is_string($key)
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $key) !== 1) {
            json_error('idempotencyKey must be a UUID.', 422);
        }

        return strtolower($key);
    }
}

if (!function_exists('payment_idempotency_claim')) {
    /**
     * Claim an idempotencyKey inside the caller's transaction (after the
     * `groups` lock), the sheet.php pattern: the audit row's primary key IS
     * the key, so a replay collides (1062). An exact replay returns the stored
     * envelope (the caller rolls back: nothing is written twice); the same key
     * with a different request is a 409.
     *
     * @return array{logId: string, replay: ?array}
     * @throws BnRefusal
     */
    function payment_idempotency_claim(
        PDO $pdo,
        array $caller,
        string $groupId,
        string $action,
        string $key,
        string $payloadHash
    ): array {
        $logId = 'idem:' . hash('sha256', implode('|', [$action, $groupId, (string) $caller['uid'], $key]));
        try {
            payment_write_audit($pdo, $caller, $groupId, $logId, $action, 'idempotency', $groupId,
                ['payloadHash' => $payloadHash], null);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1062) {
                throw $e;
            }
            $stmt = $pdo->prepare(
                'SELECT changesBeforeJson, changesAfterJson FROM audit_logs WHERE logId = :logId LIMIT 1'
            );
            $stmt->execute([':logId' => $logId]);
            $stored = $stmt->fetch();
            $before = $stored === false ? null : json_decode((string) $stored['changesBeforeJson'], true);
            if (!is_array($before) || !hash_equals((string) ($before['payloadHash'] ?? ''), $payloadHash)) {
                throw new BnRefusal('This idempotencyKey was already used for a different payment.', 409);
            }
            $after = json_decode((string) $stored['changesAfterJson'], true);
            if (!is_array($after)) {
                throw new RuntimeException('Stored payment result is unreadable.');
            }

            return ['logId' => $logId, 'replay' => $after];
        }

        return ['logId' => $logId, 'replay' => null];
    }
}

if (!function_exists('payment_idempotency_store')) {
    /** Store the envelope a replay of this key returns (same transaction as the write). */
    function payment_idempotency_store(PDO $pdo, string $logId, array $envelope): void
    {
        $stmt = $pdo->prepare('UPDATE audit_logs SET changesAfterJson = :after WHERE logId = :logId');
        $stmt->execute([
            ':after' => json_encode($envelope, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            ':logId' => $logId,
        ]);
    }
}

if (!function_exists('payment_money_canonical')) {
    /** A money input as a canonical string for a payload hash (never throws). */
    function payment_money_canonical($value): string
    {
        try {
            return money_from_minor(money_to_minor(payment_money_input_to_string_or_refuse($value)));
        } catch (BnRefusal $e) {
        } catch (InvalidArgumentException $e) {
        }

        return json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE) ?: '';
    }
}

if (!function_exists('payment_last_settled_end')) {
    /**
     * The end of the latest SETTLED share-out of the group, or null. Money
     * with a paidAt before it was already counted (and shared out) there.
     */
    function payment_last_settled_end(PDO $pdo, string $groupId): ?string
    {
        $stmt = $pdo->prepare(
            "SELECT MAX(cycleEndDate) FROM cycle_payouts WHERE groupId = :groupId AND status = 'settled'"
        );
        $stmt->execute([':groupId' => $groupId]);
        $end = $stmt->fetchColumn();

        return $end === false || $end === null ? null : (string) $end;
    }
}

if (!function_exists('payment_approve_core_in_tx')) {
    /**
     * The approval of ONE pending payments row (S1 rule 1): the body of
     * payments.approve, also run by payment_record_core_in_tx when an admin's
     * record counts at once. Runs ONLY inside an open transaction whose owner
     * already holds the group's `groups` row FOR UPDATE; never begins, commits
     * or rolls back, never emits a response (every refusal is a BnRefusal).
     *
     * The row is re-read FOR UPDATE. Q2: the payer approving their own payment
     * is refused (403) while another active admin exists; in a one-admin group
     * it is allowed and flagged selfApproved (owner 2026-12-08).
     *
     * THE PENALTY HALF. A claimed penalty portion is re-priced against the
     * engine and settled in the same transaction (penalty_settlements 'paid'
     * or 'partial'), clamped to what is still owed. The arrears it accrued on
     * are the ones BEFORE this claim: $opts['priorVerifiedMinor'] when the
     * record step passes its own figure (so the quoted penalty IS the settled
     * one), else the row's priorVerifiedAmount (a top-up), else the verified
     * total of the obligation (S1 rule 2).
     *
     * @param array $opts priorVerifiedMinor ?int; recordedBy ?string (who
     *                    recorded the money; derived when absent)
     * @return array{payment: array, member: array, penaltySettled: string, selfApproved: bool, entryLogId: string}
     * @throws BnRefusal
     */
    function payment_approve_core_in_tx(PDO $pdo, array $caller, array $payment, array $opts = []): array
    {
        if (!in_array((string) $caller['role'], PAYMENT_ADMIN_ROLES, true)) {
            throw new BnRefusal('You do not have permission to perform this action.', 403);
        }

        $paymentId = (string) $payment['paymentId'];
        $rowStmt = $pdo->prepare('SELECT * FROM payments WHERE paymentId = :paymentId LIMIT 1 FOR UPDATE');
        $rowStmt->execute([':paymentId' => $paymentId]);
        $payment = $rowStmt->fetch();
        if ($payment === false || (string) $payment['approvalStatus'] !== 'pending') {
            throw new BnRefusal('Only a pending payment can be approved.', 409);
        }
        $groupId = (string) $payment['groupId'];
        $uid = (string) $payment['uid'];

        $selfApproved = false;
        if ((string) $caller['uid'] === $uid) {
            if (payment_other_admin_exists($pdo, $groupId, $uid)) {
                throw new BnRefusal('Another admin must approve your own payment.', 403);
            }
            $selfApproved = true;
        }

        $arrearsMinor = money_to_minor(trim((string) $payment['arrears']));
        $cleared = $arrearsMinor <= 0;
        $paidMinor = money_to_minor(trim((string) $payment['amountPaid']));
        $totalMinor = money_to_minor(trim((string) $payment['totalAmount']));
        $priorVerifiedCol = $payment['priorVerifiedAmount'] === null
            ? null
            : money_to_minor(trim((string) $payment['priorVerifiedAmount']));
        $priorVerifiedOpt = isset($opts['priorVerifiedMinor']) ? (int) $opts['priorVerifiedMinor'] : null;

        // S1 rule 6: what THIS approval adds, read before priorVerifiedAmount
        // is cleared below.
        $addedMinor = $paidMinor - ($priorVerifiedOpt ?? $priorVerifiedCol ?? 0);
        $verifiedBeforeMinor = $priorVerifiedOpt ?? $priorVerifiedCol ?? 0;

        // C2c: closed only for a share-out window this member was in.
        $rules = payment_member_rules($pdo, payment_fetch_rules($pdo, $groupId), $groupId, $uid);

        $penaltyClaimMinor = money_to_minor(trim((string) ($payment['penaltyAmountClaimed'] ?? '0.00')));
        $penaltySettlement = null;

        if ($penaltyClaimMinor > 0) {
            if ($priorVerifiedOpt !== null) {
                $basisMinor = $priorVerifiedOpt;
            } elseif ($priorVerifiedCol !== null) {
                $basisMinor = $priorVerifiedCol;
            } else {
                $basisMinor = payment_settled_minor(
                    $pdo,
                    $groupId,
                    $uid,
                    (string) $payment['paymentType'],
                    (int) $payment['year'],
                    $payment['month'] === null ? null : (string) $payment['month']
                );
            }
            $priorArrearsMinor = max(0, $totalMinor - $basisMinor);

            // The SAME due-date source record validated the claim against.
            $livePenalty = payment_penalty_or_refuse(
                $rules,
                payment_penalty_due_date(
                    $rules,
                    (string) $payment['paymentType'],
                    $payment['month'] === null ? null : (string) $payment['month'],
                    (int) $payment['year']
                ),
                $priorArrearsMinor,
                $totalMinor,
                $paymentId
            );
            $outstandingMinor = money_to_minor($livePenalty['amountOutstanding']);

            // Clamp rather than refuse: the contribution itself is good money,
            // and a penalty that shrank since recording must not strand it.
            $collectMinor = min($penaltyClaimMinor, $outstandingMinor);
            if ($collectMinor > 0) {
                $penaltySettlement = [
                    'penalty' => $livePenalty,
                    'collectMinor' => $collectMinor,
                    'status' => $collectMinor >= $outstandingMinor ? 'paid' : 'partial',
                ];
            }
        }

        $claim = $pdo->prepare(
            'UPDATE payments SET approvalStatus = :approvalStatus, paymentStatus = :paymentStatus, '
            . 'approvedBy = :approvedBy, approvedAt = NOW(), '
            . 'proofOfPaymentVerifiedBy = :verifiedBy, proofOfPaymentVerifiedAt = NOW(), '
            // The whole amountPaid is now verified; nothing left to restore.
            . 'priorVerifiedAmount = NULL, '
            . 'rejectedBy = NULL, rejectedAt = NULL, rejectionReason = NULL, updatedAt = NOW() '
            . "WHERE paymentId = :paymentId AND approvalStatus = 'pending'"
        );
        $claim->execute([
            ':approvalStatus' => $cleared ? 'completed' : 'approved',
            ':paymentStatus' => $cleared ? 'Completed' : 'Pending',
            ':approvedBy' => $caller['uid'],
            ':verifiedBy' => $caller['uid'],
            ':paymentId' => $paymentId,
        ]);
        if ($claim->rowCount() !== 1) {
            throw new BnRefusal('Only a pending payment can be approved.', 409);
        }

        // The penalty becomes a settled fact in the SAME transaction as the
        // contribution it arrived with (amountWaived 0: nothing was forgiven).
        if ($penaltySettlement !== null) {
            $settlement = $pdo->prepare(
                'INSERT INTO penalty_settlements '
                . '(groupId, uid, loanId, paymentId, accruedFrom, accruedTo, daysCharged, '
                . 'dailyAmount, amountAccrued, amountPaid, amountWaived, status, waivedReason, '
                . 'settledBy, settledAt, createdAt) '
                . 'VALUES (:groupId, :uid, NULL, :paymentId, :accruedFrom, :accruedTo, :daysCharged, '
                . ":dailyAmount, :amountAccrued, :amountPaid, '0.00', :status, NULL, "
                . ':settledBy, NOW(), NOW())'
            );
            $settlement->execute([
                ':groupId' => $groupId,
                ':uid' => $uid,
                ':paymentId' => $paymentId,
                ':accruedFrom' => $penaltySettlement['penalty']['firstChargeableDay'],
                ':accruedTo' => $penaltySettlement['penalty']['asOf'],
                ':daysCharged' => $penaltySettlement['penalty']['daysCharged'],
                ':dailyAmount' => $penaltySettlement['penalty']['dailyAmount'],
                ':amountAccrued' => $penaltySettlement['penalty']['amountAccrued'],
                ':amountPaid' => money_from_minor($penaltySettlement['collectMinor']),
                ':status' => $penaltySettlement['status'],
                ':settledBy' => $caller['uid'],
            ]);

            // The claim has been converted into a settlement. Zeroing it stops
            // any later read from banking the same penalty a second time.
            $clearClaim = $pdo->prepare(
                "UPDATE payments SET penaltyAmountClaimed = '0.00' WHERE paymentId = :paymentId"
            );
            $clearClaim->execute([':paymentId' => $paymentId]);
        }

        // Derived, never incremented. Fresh queries, inside the transaction.
        $flags = payment_recompute_member_flags($pdo, $groupId, $uid, $rules);

        $rowStmt = $pdo->prepare('SELECT * FROM payments WHERE paymentId = :paymentId LIMIT 1');
        $rowStmt->execute([':paymentId' => $paymentId]);
        $approved = $rowStmt->fetch();

        $penaltySettled = $penaltySettlement === null ? '0.00' : money_from_minor($penaltySettlement['collectMinor']);

        // Who recorded the money: given by the record step; else the member
        // themselves (an upload); null for an old on-behalf row (not stored).
        $recordedBy = array_key_exists('recordedBy', $opts)
            ? $opts['recordedBy']
            : ((int) ($payment['recordedManually'] ?? 0) === 1 ? null : $uid);

        $entryLogId = payment_write_entry($pdo, $caller, $groupId, 'payment.entry', 'payment', $paymentId,
            ['verifiedBefore' => money_from_minor($verifiedBeforeMinor)],
            [
                'added' => money_from_minor($addedMinor),
                'penaltySettled' => $penaltySettled,
                'recordedBy' => $recordedBy,
                'approvedBy' => (string) $caller['uid'],
                'paidAt' => $approved['paidAt'] ?? null,
                'selfApproved' => $selfApproved,
                'uid' => $uid,
            ]
        );

        return [
            'payment' => $approved,
            'member' => $flags,
            'penaltySettled' => $penaltySettled,
            'selfApproved' => $selfApproved,
            'entryLogId' => $entryLogId,
        ];
    }
}

if (!function_exists('payment_record_core_in_tx')) {
    /**
     * The body of payment_record_core(). Runs ONLY inside an open transaction
     * whose owner already holds the group's `groups` row FOR UPDATE; it never
     * begins, commits or rolls back. The obligation row and the verified total
     * are locking reads, so two writers cannot both pass the ceiling check.
     *
     * RECORD AND APPROVE (C2, owner 2026-12-07/08). An admin role recording
     * for ANOTHER member: the row is approved at once by
     * payment_approve_core_in_tx in this same transaction (approvedBy = the
     * recorder, the penalty settled as on approve). An admin's OWN payment
     * stays pending for a different admin, unless the group has no other
     * active admin (then it counts at once, selfApproved). A member's upload
     * always stays pending.
     *
     * @param array $opts repeatGuard bool: refuse (409) the same approved
     *                    record by this caller within 120 s (payments.record
     *                    without an idempotencyKey or confirmRepeat)
     * @return array{payment: array|false, penalty: array, status: string, awaitingApproval: bool,
     *     selfApproved: bool, penaltySettled: string, member: ?array, entryLogId: ?string,
     *     effect: array{verifiedBefore: string, adding: string, newPendingTotal: string, due: string}}
     * @throws BnRefusal
     */
    function payment_record_core_in_tx(PDO $pdo, array $caller, string $groupId, array $input, array $opts = []): array
    {
        if ($groupId === '') {
            throw new BnRefusal('groupId is required.', 422);
        }

        $paymentType = (string) ($input['paymentType'] ?? '');
        if (!in_array($paymentType, PAYMENT_TYPES, true)) {
            throw new BnRefusal('paymentType must be one of: seed_money, monthly_contribution, service_fee.', 422);
        }

        $method = (string) ($input['paymentMethod'] ?? '');
        if (!in_array($method, PAYMENT_METHODS, true)) {
            throw new BnRefusal('paymentMethod must be one of: cash, bank_transfer, mobile_money.', 422);
        }

        // month is set ONLY for a monthly contribution, and must be a real month.
        $month = null;
        if ($paymentType === 'monthly_contribution') {
            $month = (string) ($input['month'] ?? '');
            if (!in_array($month, PAYMENT_MONTHS, true)) {
                throw new BnRefusal('month is required for a monthly contribution and must be a calendar month.', 422);
            }
        }

        $year = isset($input['year']) && $input['year'] !== '' ? (int) $input['year'] : (int) date('Y');
        if ($year < 2000 || $year > 2100) {
            throw new BnRefusal('year is not a valid year.', 422);
        }

        // WHO IS THIS PAYMENT FOR? A member may only ever pay for themselves. An
        // admin or treasurer may record one on behalf of a member who handed over
        // cash in person — that, and only that, is what targetUid is for.
        $targetUid = (string) $caller['uid'];
        $requested = $input['targetUid'] ?? null;
        if (is_string($requested) && trim($requested) !== '') {
            $targetUid = trim($requested);
            // A plain member asking for anyone else is refused before any lookup.
            if (strcasecmp($targetUid, (string) $caller['uid']) !== 0
                && !in_array((string) $caller['role'], PAYMENT_ADMIN_ROLES, true)) {
                throw new BnRefusal('You do not have permission to record a payment for another member.', 403);
            }
        }

        $member = payment_fetch_member($pdo, $groupId, $targetUid);
        if ($member === null) {
            throw new BnRefusal('That member is not in this group.', 404);
        }
        /* "For another member" is decided on the STORED uid (review 2026-12-08): the
           uid columns are utf8mb4_unicode_ci (case-insensitive), so a targetUid that
           differs from the caller's only in letter case finds the caller's own row.
           Comparing the raw input would treat that as "on behalf" and let an admin
           approve their own payment. */
        $targetUid = (string) $member['uid'];
        $onBehalf = $targetUid !== (string) $caller['uid'];
        if ($onBehalf && !in_array((string) $caller['role'], PAYMENT_ADMIN_ROLES, true)) {
            throw new BnRefusal('You do not have permission to record a payment for another member.', 403);
        }
        if ((string) $member['status'] !== 'active') {
            throw new BnRefusal('That member is not active in this group.', 409);
        }

        try {
            $amountMinor = money_to_minor(payment_money_input_to_string_or_refuse($input['amount'] ?? ''));
        } catch (InvalidArgumentException $e) {
            throw new BnRefusal('amount must be an amount with at most 2 decimals.', 422);
        }

        if ($amountMinor <= 0) {
            throw new BnRefusal('amount must be greater than zero.', 422);
        }

        // WHAT IS OWED COMES FROM THE GROUP'S RULES. A client-supplied "what I owe"
        // is not a fact — it is a number a member typed.
        // C2c: closed only for a share-out window this member was in.
        $rules = payment_member_rules($pdo, payment_fetch_rules($pdo, $groupId), $groupId, $targetUid);
        $totalMinor = payment_rule_amount_minor($rules, $paymentType);
        if ($totalMinor === null || $totalMinor <= 0) {
            throw new BnRefusal('This group has not configured an amount for this payment type.', 409);
        }

        $dueDate = payment_due_date($rules, $paymentType, $month, $year);

        $existing = payment_fetch_row($pdo, $groupId, $targetUid, $paymentType, $year, $month, true);

        // ONE un-adjudicated claim at a time per obligation. A second pending claim
        // would aggregate into the same amountPaid as the first, and neither could
        // then be rejected without guessing which money to take back out.
        if ($existing !== null && (string) $existing['approvalStatus'] === 'pending') {
            throw new BnRefusal(
                'A payment for this obligation is already awaiting approval; '
                . 'it must be approved or rejected first.',
                409
            );
        }

        $priorPaidMinor = $existing === null
            ? 0
            : money_to_minor(trim((string) $existing['amountPaid']));

        // A rejected claim was never money. Its amountPaid is inert (nothing in this
        // file counts a rejected row), so a re-submission starts from the VERIFIED
        // position, not from the refused one.
        if ($existing !== null && (string) $existing['approvalStatus'] === 'rejected') {
            $priorPaidMinor = payment_settled_minor(
                $pdo,
                $groupId,
                $targetUid,
                $paymentType,
                $year,
                $month,
                true
            );
        }

        // A TOP-UP ACROSS A SETTLED SHARE-OUT IS REFUSED (Spec-check risk,
        // option b). The row has ONE paidAt and the share-out counts the WHOLE
        // amountPaid by it, so a top-up (which moves paidAt to now) would count
        // the verified part again in this cycle; keeping the old paidAt
        // instead would push the new money into the settled cycle, where it is
        // never shared. Refusing leaves every figure true.
        if ($existing !== null && in_array((string) $existing['approvalStatus'], PAYMENT_SETTLED_STATUSES, true)) {
            $settledEnd = payment_last_settled_end($pdo, $groupId);
            $existingPaidAt = $existing['paidAt'] === null ? null : (string) $existing['paidAt'];
            if (payment_paid_in_settled_cycle($existingPaidAt, $settledEnd)) {
                throw new BnRefusal(
                    'Part of this obligation was paid in a cycle that has already been shared out, '
                    . 'so it cannot be topped up.',
                    409
                );
            }
        }

        $newPaidMinor = $priorPaidMinor + $amountMinor;

        // An overpayment is REFUSED, never silently credited: this system has no
        // concept of a credit balance, and inventing one here would put money on the
        // ledger that no rule knows how to pay back.
        //
        // ADVANCE means EARLY, NOT EXTRA. An advance payment is a member settling a
        // month before its due date — a real thing members do, and the group's rules
        // allow it. It is NOT permission to put more money into a month than that
        // month costs. The flag previously skipped the ceiling entirely, so ticking
        // "advance payment" let any amount at all be recorded against an obligation
        // that was already fully settled. The ceiling now applies to every payment;
        // the flag only records that the money arrived early.
        $isAdvance = !empty($input['isAdvancedPayment']) && $paymentType === 'monthly_contribution';

        // A payment cannot be simultaneously OVERDUE and "in advance". Advance is
        // only true when the period has a known due date that is strictly in the
        // future — a null due date (unscheduled) or a due date that is today or
        // already past is not advance-eligible, no matter what the client claims.
        if ($isAdvance) {
            $isAdvance = $dueDate !== null && payment_day($dueDate) > payment_day(date('Y-m-d'));
        }

        if ($priorPaidMinor >= $totalMinor) {
            throw new BnRefusal('This obligation is already fully paid.', 409);
        }
        if ($newPaidMinor > $totalMinor) {
            throw new BnRefusal(
                'Payment exceeds the amount due. Outstanding on this obligation: '
                . money_from_minor($totalMinor - $priorPaidMinor) . '.',
                422
            );
        }

        $arrearsMinor = max(0, $totalMinor - $newPaidMinor);

        // --- The penalty portion, if the admin chose to collect it. ---
        //
        // EXPLICIT SPLIT, NOT AN ALLOCATION ORDER. The caller states exactly how
        // much of the cash received is settling the late-payment penalty; the
        // `amount` above is the contribution portion only, so payments.amountPaid
        // keeps its existing meaning (money against THIS obligation) and every
        // figure derived from it is untouched. Deciding "penalty first" or
        // "contribution first" would be inventing an allocation rule the group
        // never wrote — this asks instead.
        //
        // The claim is recorded here but NOT settled: like the contribution, a
        // penalty payment is an assertion until an admin approves it. The
        // penalty_settlements row is written by payment_approve_core_in_tx()
        // (payments.approve, or below when this record counts at once).
        $penaltyClaimMinor = 0;
        if (isset($input['penaltyAmount']) && $input['penaltyAmount'] !== '' && $input['penaltyAmount'] !== null) {
            try {
                $penaltyClaimMinor = money_to_minor(payment_money_input_to_string_or_refuse($input['penaltyAmount']));
            } catch (InvalidArgumentException $e) {
                throw new BnRefusal('penaltyAmount must be an amount with at most 2 decimals.', 422);
            }
            if ($penaltyClaimMinor < 0) {
                throw new BnRefusal('penaltyAmount cannot be negative.', 422);
            }
        }

        if ($penaltyClaimMinor > 0) {
            // What is owed in penalty comes from the ENGINE, never from the client
            // — the same rule as the contribution amount itself. Computed against
            // the position BEFORE this claim (the arrears the penalty accrued on),
            // and net of anything already paid or waived.
            $priorArrearsMinor = max(0, $totalMinor - $priorPaidMinor);
            $existingPaymentId = $existing === null ? null : (string) $existing['paymentId'];
            $livePenalty = payment_penalty_or_refuse(
                $rules,
                // payment_penalty_due_date, NOT the plain $dueDate above: a month
                // outside the cycle was never owed and so cannot be late. Same
                // helper approve_payment() uses, so the figure quoted here is the
                // figure settled there.
                payment_penalty_due_date($rules, $paymentType, $month, $year),
                $priorArrearsMinor,
                $totalMinor,
                $existingPaymentId
            );
            $penaltyOutstandingMinor = money_to_minor($livePenalty['amountOutstanding']);

            if ($penaltyOutstandingMinor <= 0) {
                throw new BnRefusal('There is no outstanding penalty on this obligation to collect.', 409);
            }
            if ($penaltyClaimMinor > $penaltyOutstandingMinor) {
                throw new BnRefusal(
                    'The penalty payment exceeds the outstanding penalty of '
                    . money_from_minor($penaltyOutstandingMinor) . '.',
                    422
                );
            }
        }

        // DOES THIS RECORD COUNT AT ONCE? Only an admin role's, and only for
        // another member, or for themselves when nobody else could approve it.
        $approveNow = in_array((string) $caller['role'], PAYMENT_ADMIN_ROLES, true)
            && ($onBehalf || !payment_other_admin_exists($pdo, $groupId, (string) $caller['uid']));

        // Instant approval removes the "approve it twice" pause, so a double
        // click must not bank the money twice (S1 rule 4).
        if ($approveNow && !empty($opts['repeatGuard']) && $existing !== null
            && payment_recent_entry_exists($pdo, $groupId, (string) $caller['uid'], 'payment.entry',
                'entityId', (string) $existing['paymentId'], $amountMinor)) {
            throw new BnRefusal(
                'The same payment was recorded for this member less than 2 minutes ago. '
                . 'Confirm to record it again.',
                409
            );
        }

        $proofUrl = $input['proofOfPaymentImageUrl'] ?? null;
        $proofUrl = is_string($proofUrl) && trim($proofUrl) !== '' ? trim($proofUrl) : null;
        $proofName = $input['proofOfPaymentFileName'] ?? null;
        $proofName = is_string($proofName) && trim($proofName) !== '' ? trim($proofName) : null;
        $proofSize = isset($input['proofOfPaymentFileSize']) && is_numeric($input['proofOfPaymentFileSize'])
            ? (int) $input['proofOfPaymentFileSize']
            : null;
        $notes = $input['notes'] ?? null;
        $notes = is_string($notes) && trim($notes) !== '' ? trim($notes) : null;

        $now = payment_day('now');
        $proofUploadedAt = $proofUrl === null ? null : date('Y-m-d H:i:s');

        // dueDate is NOT NULL on the row. When the group configured no date for this
        // type, the obligation falls due the day it is recorded — it cannot be late
        // before it exists, and the penalty engine treats an unconfigured obligation
        // as unscheduled anyway.
        $rowDueDate = $dueDate ?? $now->format('Y-m-d H:i:s');

        // Resolve paymentId and derive the penalty response BEFORE the write.
        // payment_penalty_or_refuse() refuses (501) on a bad group penalty
        // config; if that happened after commit(), a real DB write
        // would have already landed with no successful response reaching the
        // client — the client can't tell "nothing happened" from "it worked
        // but the receipt failed", risking a double-submit retry. Doing it
        // here means a 501 now means nothing was written, which is honest.
        $paymentId = $existing === null ? bin2hex(random_bytes(16)) : (string) $existing['paymentId'];
        $responsePenalty = payment_penalty_or_refuse($rules, $rowDueDate, $arrearsMinor, $totalMinor, $paymentId);

        if ($existing === null) {
            $insert = $pdo->prepare(
                'INSERT INTO payments '
                . '(paymentId, groupId, uid, year, paymentType, month, totalAmount, amountPaid, '
                . 'arrears, penaltyAmountClaimed, approvalStatus, paymentStatus, proofOfPaymentImageUrl, '
                . 'proofOfPaymentFileName, proofOfPaymentFileSize, proofOfPaymentUploadedBy, '
                . 'proofOfPaymentUploadedAt, dueDate, paidAt, createdAt, updatedAt, paymentMethod, '
                . 'notes, recordedManually, isAdvancedPayment) '
                . 'VALUES (:paymentId, :groupId, :uid, :year, :paymentType, :month, :totalAmount, '
                . ":amountPaid, :arrears, :penaltyClaim, 'pending', 'Pending', :proofUrl, :proofName, :proofSize, "
                . ':proofBy, :proofAt, :dueDate, NOW(), NOW(), NOW(), :paymentMethod, :notes, '
                . ':recordedManually, :isAdvance)'
            );
            $insert->execute([
                ':paymentId' => $paymentId,
                ':groupId' => $groupId,
                ':uid' => $targetUid,
                ':year' => $year,
                ':paymentType' => $paymentType,
                ':month' => $month,
                ':totalAmount' => money_from_minor($totalMinor),
                ':amountPaid' => money_from_minor($newPaidMinor),
                ':arrears' => money_from_minor($arrearsMinor),
                ':penaltyClaim' => money_from_minor($penaltyClaimMinor),
                ':proofUrl' => $proofUrl,
                ':proofName' => $proofName,
                ':proofSize' => $proofSize,
                ':proofBy' => $proofUrl === null ? null : $caller['uid'],
                ':proofAt' => $proofUploadedAt,
                ':dueDate' => $rowDueDate,
                ':paymentMethod' => $method,
                ':notes' => $notes,
                ':recordedManually' => $onBehalf ? 1 : 0,
                ':isAdvance' => $isAdvance ? 1 : 0,
            ]);
        } else {
            // A top-up on a VERIFIED row turns the whole row pending. The
            // verified amount it held is kept in priorVerifiedAmount so that
            // reject_payment() can restore exactly it — without it a refused
            // top-up would wipe money an admin already approved.
            $existingStatus = (string) $existing['approvalStatus'];
            $priorVerified = in_array($existingStatus, ['approved', 'completed'], true)
                ? money_from_minor($priorPaidMinor)
                : null;

            // totalAmount is re-read from the rules every time. If the group
            // changed the contribution amount, the obligation changes with it.
            $update = $pdo->prepare(
                'UPDATE payments SET totalAmount = :totalAmount, amountPaid = :amountPaid, '
                . 'priorVerifiedAmount = :priorVerified, '
                . 'arrears = :arrears, penaltyAmountClaimed = :penaltyClaim, '
                . "approvalStatus = 'pending', paymentStatus = 'Pending', "
                . 'proofOfPaymentImageUrl = COALESCE(:proofUrl, proofOfPaymentImageUrl), '
                . 'proofOfPaymentFileName = COALESCE(:proofName, proofOfPaymentFileName), '
                . 'proofOfPaymentFileSize = COALESCE(:proofSize, proofOfPaymentFileSize), '
                . 'proofOfPaymentUploadedBy = COALESCE(:proofBy, proofOfPaymentUploadedBy), '
                . 'proofOfPaymentUploadedAt = COALESCE(:proofAt, proofOfPaymentUploadedAt), '
                . 'dueDate = :dueDate, paidAt = NOW(), updatedAt = NOW(), '
                . 'paymentMethod = :paymentMethod, notes = :notes, '
                . 'recordedManually = :recordedManually, isAdvancedPayment = :isAdvance, '
                . 'rejectionReason = NULL, rejectedBy = NULL, rejectedAt = NULL '
                . 'WHERE paymentId = :paymentId'
            );
            $update->execute([
                ':totalAmount' => money_from_minor($totalMinor),
                ':amountPaid' => money_from_minor($newPaidMinor),
                ':priorVerified' => $priorVerified,
                ':arrears' => money_from_minor($arrearsMinor),
                ':penaltyClaim' => money_from_minor($penaltyClaimMinor),
                ':proofUrl' => $proofUrl,
                ':proofName' => $proofName,
                ':proofSize' => $proofSize,
                ':proofBy' => $proofUrl === null ? null : $caller['uid'],
                ':proofAt' => $proofUploadedAt,
                ':dueDate' => $rowDueDate,
                ':paymentMethod' => $method,
                ':notes' => $notes,
                ':recordedManually' => $onBehalf ? 1 : 0,
                ':isAdvance' => $isAdvance ? 1 : 0,
                ':paymentId' => $paymentId,
            ]);
        }

        $stmt = $pdo->prepare('SELECT * FROM payments WHERE paymentId = :paymentId LIMIT 1');
        $stmt->execute([':paymentId' => $paymentId]);
        $payment = $stmt->fetch();

        // The same transaction approves it: approvedBy = the recorder, the
        // penalty settled against the SAME prior position the claim was
        // priced on above (quoted penalty == settled penalty, S1 rule 2).
        $approval = null;
        if ($approveNow) {
            $approval = payment_approve_core_in_tx($pdo, $caller, $payment, [
                'priorVerifiedMinor' => $priorPaidMinor,
                'recordedBy' => (string) $caller['uid'],
            ]);
            $payment = $approval['payment'];
        }
        $status = (string) $payment['approvalStatus'];

        return [
            'payment' => $payment,
            'status' => $status,
            // S1 rule 7: the real status, never assumed.
            'awaitingApproval' => $status === 'pending',
            'selfApproved' => $approval !== null && $approval['selfApproved'],
            'penaltySettled' => $approval === null ? '0.00' : $approval['penaltySettled'],
            'member' => $approval === null ? null : $approval['member'],
            'entryLogId' => $approval === null ? null : $approval['entryLogId'],
            // BL-6(b): obligation basis = $totalMinor, the same full-obligation
            // value (from payment_rule_amount_minor) that produced $arrearsMinor
            // above (max(0, $totalMinor - $newPaidMinor)).
            'penalty' => $responsePenalty,
            // For the sheet's review: verified X + adding Y = Z of due D.
            // $priorPaidMinor is the verified position (a pending row is refused
            // above; a rejected one was re-based on its verified total).
            'effect' => [
                'verifiedBefore' => money_from_minor($priorPaidMinor),
                'adding' => money_from_minor($amountMinor),
                'newPendingTotal' => money_from_minor($newPaidMinor),
                'due' => money_from_minor($totalMinor),
            ],
        ];
    }
}

if (!function_exists('payment_record_core')) {
    /**
     * The one money path behind payments.record (and the bulk sheet save): log
     * an offline payment. A member's upload (and an admin's own payment while
     * another admin exists) is a PENDING claim; an admin role's record for
     * another member counts at once (see payment_record_core_in_tx).
     *
     * Every refusal is a BnRefusal carrying the exact public message and HTTP
     * code the handler has always sent; nothing here emits a response. The shape
     * checks repeat the handler's, because a bulk caller does not pass through
     * it. require_role stays with the caller: $caller is its result.
     *
     * Transactions:
     * - Inside a caller's transaction (the bulk save) the caller already holds
     *   the `groups` row FOR UPDATE; this runs in it and never commits or rolls
     *   back (the caller decides).
     * - Otherwise (a single hand entry) it owns the transaction and locks the
     *   `groups` row FIRST (the same order as cycle.php), so hand entries and
     *   bulk saves on one group serialise. Any refusal or error rolls back, so
     *   a refusal (501 included) means nothing was written.
     *
     * @return array see payment_record_core_in_tx()
     * @throws BnRefusal
     */
    function payment_record_core(PDO $pdo, array $caller, string $groupId, array $input, array $opts = []): array
    {
        if ($pdo->inTransaction()) {
            return payment_record_core_in_tx($pdo, $caller, $groupId, $input, $opts);
        }

        $pdo->beginTransaction();
        try {
            $lockStmt = $pdo->prepare('SELECT groupId FROM `groups` WHERE groupId = :groupId FOR UPDATE');
            $lockStmt->execute([':groupId' => $groupId]);

            $result = payment_record_core_in_tx($pdo, $caller, $groupId, $input, $opts);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $result;
    }
}

if (!function_exists('record_payment')) {
    /**
     * POST payments.record — log an offline payment.
     *
     * A member's own upload is a PENDING claim: nothing about their standing
     * moves until an admin decides whether it is true. An admin role recording
     * for another member (cash handed over in person) counts at once, in the
     * same transaction (C2). The money logic is payment_record_core_in_tx();
     * this handler keeps the request shape checks (before require_role, so a
     * malformed request is a 422 before any 403), the gate, and the two
     * double-submit guards of S1 rule 4: an optional idempotencyKey (a replay
     * returns the first result and writes nothing) and, without one, a 409 on
     * the same approved record by the same admin within 120 s unless
     * confirmRepeat is true.
     */
    function record_payment(): void
    {
        $body = read_json_body();

        $groupId = (string) ($body['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        $paymentType = (string) ($body['paymentType'] ?? '');
        if (!in_array($paymentType, PAYMENT_TYPES, true)) {
            json_error('paymentType must be one of: seed_money, monthly_contribution, service_fee.', 422);
        }

        $method = (string) ($body['paymentMethod'] ?? '');
        if (!in_array($method, PAYMENT_METHODS, true)) {
            json_error('paymentMethod must be one of: cash, bank_transfer, mobile_money.', 422);
        }

        // month is set ONLY for a monthly contribution, and must be a real month.
        $month = null;
        if ($paymentType === 'monthly_contribution') {
            $month = (string) ($body['month'] ?? '');
            if (!in_array($month, PAYMENT_MONTHS, true)) {
                json_error('month is required for a monthly contribution and must be a calendar month.', 422);
            }
        }

        $year = isset($body['year']) && $body['year'] !== '' ? (int) $body['year'] : (int) date('Y');
        if ($year < 2000 || $year > 2100) {
            json_error('year is not a valid year.', 422);
        }

        $key = payment_idempotency_key($body);
        $confirmRepeat = ($body['confirmRepeat'] ?? false) === true;

        $caller = require_role($groupId, PAYMENT_ANY_MEMBER_ROLES);

        $pdo = getDbConnection();

        $envelope = null;
        $replayed = false;
        $pdo->beginTransaction();
        try {
            // The groups row FIRST, as every hand entry and bulk save.
            $lockStmt = $pdo->prepare('SELECT groupId FROM `groups` WHERE groupId = :groupId FOR UPDATE');
            $lockStmt->execute([':groupId' => $groupId]);

            $claim = null;
            if ($key !== null) {
                $target = $body['targetUid'] ?? null;
                $payloadHash = hash('sha256', json_encode([
                    'targetUid' => is_string($target) ? trim($target) : '',
                    'paymentType' => $paymentType,
                    'month' => $month,
                    'year' => $year,
                    'amount' => payment_money_canonical($body['amount'] ?? ''),
                    'penaltyAmount' => isset($body['penaltyAmount']) && $body['penaltyAmount'] !== ''
                        ? payment_money_canonical($body['penaltyAmount']) : '',
                    'paymentMethod' => $method,
                ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
                $claim = payment_idempotency_claim($pdo, $caller, $groupId, 'payments.record', $key, $payloadHash);
                if ($claim['replay'] !== null) {
                    $envelope = $claim['replay'];
                    $envelope['replayed'] = true;
                    $replayed = true;
                }
            }

            if (!$replayed) {
                $result = payment_record_core_in_tx($pdo, $caller, $groupId, $body, [
                    'repeatGuard' => $key === null && !$confirmRepeat,
                ]);
                $envelope = [
                    'payment' => $result['payment'],
                    // S1 rule 7: from the row's real status.
                    'awaitingApproval' => $result['awaitingApproval'],
                    'selfApproved' => $result['selfApproved'],
                    'penaltySettled' => $result['penaltySettled'],
                    'penalty' => $result['penalty'],
                    'replayed' => false,
                ];
                if ($claim !== null) {
                    payment_idempotency_store($pdo, $claim['logId'], $envelope);
                }
            }

            // A replay wrote nothing: roll the (colliding) claim attempt back.
            if ($replayed) {
                $pdo->rollBack();
            } else {
                $pdo->commit();
            }
        } catch (BnRefusal $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            json_error($e->publicMessage, $e->httpCode);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        json_response($envelope, 201);
    }
}

if (!function_exists('approve_payment')) {
    /**
     * POST payments.approve — an admin/treasurer confirms the cash landed.
     *
     * This is the moment a claim becomes money. The member's standing is recomputed
     * FROM THE LEDGER in the same transaction, because an approved payment that
     * does not move the member's standing is a corrupt record — they would have
     * paid and still be locked out of a loan.
     *
     * THE PENALTY HALF. When the claim carried a penalty portion
     * (payments.penaltyAmountClaimed, set by record_payment), this is also the
     * moment that penalty becomes settled: a penalty_settlements row is written
     * in the SAME transaction, status 'paid' or 'partial'. The engine nets
     * settlements off on every subsequent read, so the member stops being charged
     * for days they have now paid for — the exact mechanism
     * waive_contribution_penalty() already uses for forgiveness. Approving the
     * contribution but not its penalty would leave the member paying the same
     * late fee forever.
     *
     * The body is payment_approve_core_in_tx() (shared with a record that
     * counts at once). Here: lookup, gate, the 409 pre-check, then ONE
     * transaction that locks `groups` FIRST (the order cycle settle uses), then
     * the payment row. Q2: an admin cannot approve their own payment while
     * another active admin exists (403).
     */
    function approve_payment(): void
    {
        $body = read_json_body();
        $paymentId = (string) ($body['paymentId'] ?? '');
        if ($paymentId === '') {
            json_error('paymentId is required.', 422);
        }

        $pdo = getDbConnection();

        $stmt = $pdo->prepare('SELECT * FROM payments WHERE paymentId = :paymentId LIMIT 1');
        $stmt->execute([':paymentId' => $paymentId]);
        $payment = $stmt->fetch();

        if ($payment === false) {
            json_error('Payment not found.', 404);
        }

        // The groupId for the gate comes from the ROW, never from the caller.
        $groupId = (string) $payment['groupId'];
        $caller = require_role($groupId, PAYMENT_ADMIN_ROLES);

        if ((string) $payment['approvalStatus'] !== 'pending') {
            json_error('Only a pending payment can be approved.', 409);
        }

        $pdo->beginTransaction();
        try {
            $lockStmt = $pdo->prepare('SELECT groupId FROM `groups` WHERE groupId = :groupId FOR UPDATE');
            $lockStmt->execute([':groupId' => $groupId]);

            $approval = payment_approve_core_in_tx($pdo, $caller, $payment);

            $pdo->commit();
        } catch (BnRefusal $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            json_error($e->publicMessage, $e->httpCode);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        json_response([
            'payment' => $approval['payment'],
            'member' => $approval['member'],
            // What was actually banked against the penalty, so the UI can say so
            // rather than leaving the admin to guess.
            'penaltySettled' => $approval['penaltySettled'],
            'selfApproved' => $approval['selfApproved'],
        ]);
    }
}

/*
 * C2b REVERSE ENTRY (SIMPLIFY_PLAN S1 items 9-14, owner Q4 2026-12-07, owner 2026-12-11 "reverse wrong
 * entries" only). A chair (senior_admin) or treasurer undoes ONE counted entry (the audit row S1 rule 6
 * writes at every approval) with a reason. Nothing is deleted: a payments row goes back to what it held
 * before the entry, a loan repayment row becomes 'reversed', a late fee settled with it becomes
 * 'reversed' at 0.00, and money_reversals + audit_logs record who, whom, how much and why.
 */
const MONEY_REVERSE_ROLES = ['senior_admin', 'treasurer'];

if (!function_exists('money_reversal_reason_or_refuse')) {
    /** The required reason, trimmed: 3-255 characters, else 422. */
    function money_reversal_reason_or_refuse(array $body): string
    {
        $reason = $body['reason'] ?? null;
        $reason = is_string($reason) ? trim($reason) : '';
        $len = mb_strlen($reason, 'UTF-8');
        if ($len < 3 || $len > 255) {
            throw new BnRefusal('Give a reason for the reversal (3 to 255 characters).', 422);
        }

        return $reason;
    }
}

if (!function_exists('money_reversal_self_check')) {
    /**
     * Nobody reverses an entry they paid, recorded or approved themselves (S1 item 9). The owner's
     * one-admin rule (2026-12-08 "Allow, mark it") applies the same way C2 does: when no OTHER active
     * admin, senior_admin or treasurer exists in the group, it is allowed and marked selfReversed.
     *
     * @param array<int, ?string> $involved the payer, the recorder and the approver
     * @return bool selfReversed
     * @throws BnRefusal 403
     */
    function money_reversal_self_check(PDO $pdo, array $caller, string $groupId, array $involved): bool
    {
        $me = (string) $caller['uid'];
        $own = false;
        foreach ($involved as $uid) {
            if (is_string($uid) && $uid !== '' && strcasecmp($uid, $me) === 0) {
                $own = true;
            }
        }
        if (!$own) {
            return false;
        }
        if (payment_other_admin_exists($pdo, $groupId, $me)) {
            throw new BnRefusal(
                'Another chair or treasurer must reverse an entry you paid, recorded or approved yourself.',
                403
            );
        }

        return true;
    }
}

if (!function_exists('money_reversal_window_check')) {
    /**
     * S1 item 13: money already counted in a SETTLED share-out, or a member whose exit payout is
     * settled, is never reversed (409, nothing written).
     *
     * @param array<int, ?string> $dates the entry's paidAt and its late fee's settledAt
     * @throws BnRefusal 409
     */
    function money_reversal_window_check(PDO $pdo, string $groupId, string $uid, array $dates): void
    {
        $settledEnd = payment_last_settled_end($pdo, $groupId);
        foreach ($dates as $at) {
            if ($settledEnd !== null && ($at === null || (string) $at < $settledEnd)) {
                throw new BnRefusal(
                    'This entry belongs to a cycle that has already been shared out, so it cannot be reversed.',
                    409
                );
            }
        }
        $stmt = $pdo->prepare('SELECT exitSettledAt FROM members WHERE groupId = :g AND uid = :u LIMIT 1');
        $stmt->execute([':g' => $groupId, ':u' => $uid]);
        $exit = $stmt->fetchColumn();
        if ($exit !== false && $exit !== null) {
            throw new BnRefusal(
                "This member's exit payout has been settled, so their entries cannot be reversed.",
                409
            );
        }
    }
}

if (!function_exists('money_reversal_penalty_undo')) {
    /**
     * S1 item 12, as built: the late fee settled with a reversed entry is no longer paid. The spec's
     * negative counter-row cannot be read (money_to_minor() accepts no sign, so every settlement reader
     * would fail), so the ORIGINAL settlement row is flipped in place to status 'reversed', amountPaid
     * 0.00 (every reader sums amountPaid, so the fee is owed again). Its accrual facts stay on the row;
     * what it held is returned for beforeJson + the audit row, and money_reversals.penaltyAmount keeps
     * the amount. Conditional UPDATE + rowCount guard.
     *
     * @return array{settlementId: int, amountPaid: string, status: string, settledAt: string, settledBy: string}
     * @throws BnRefusal 409
     */
    function money_reversal_penalty_undo(PDO $pdo, array $orig): array
    {
        $stmt = $pdo->prepare(
            "UPDATE penalty_settlements SET status = 'reversed', amountPaid = '0.00' "
            . "WHERE settlementId = :id AND status IN ('paid', 'partial') AND amountPaid = :amt"
        );
        $stmt->execute([':id' => (int) $orig['settlementId'], ':amt' => (string) $orig['amountPaid']]);
        if ($stmt->rowCount() !== 1) {
            throw new BnRefusal('The late fee paid with this entry changed; reload and try again.', 409);
        }

        return [
            'settlementId' => (int) $orig['settlementId'],
            'amountPaid' => (string) $orig['amountPaid'],
            'status' => (string) $orig['status'],
            'settledAt' => (string) $orig['settledAt'],
            'settledBy' => (string) $orig['settledBy'],
        ];
    }
}

if (!function_exists('money_reversal_record')) {
    /**
     * The money_reversals row + the audit row, in the caller's transaction. UNIQUE(entryLogId) makes
     * a second reversal of the same entry a 409 even if two requests race past the status checks.
     *
     * @return string reversalId
     * @throws BnRefusal 409
     */
    function money_reversal_record(PDO $pdo, array $caller, array $r): string
    {
        $reversalId = bin2hex(random_bytes(16));
        $flags = JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE;
        try {
            $pdo->prepare(
                'INSERT INTO money_reversals (reversalId, groupId, kind, paymentId, loanPaymentId, entryLogId, uid, '
                . 'amount, penaltyAmount, reason, reversedBy, reversedAt, batchLogId, beforeJson) VALUES '
                . '(:reversalId, :groupId, :kind, :paymentId, :loanPaymentId, :entryLogId, :uid, :amount, '
                . ':penaltyAmount, :reason, :reversedBy, NOW(), :batchLogId, :beforeJson)'
            )->execute([
                ':reversalId' => $reversalId,
                ':groupId' => $r['groupId'],
                ':kind' => $r['kind'],
                ':paymentId' => $r['paymentId'],
                ':loanPaymentId' => $r['loanPaymentId'],
                ':entryLogId' => $r['entryLogId'],
                ':uid' => $r['uid'],
                ':amount' => $r['amount'],
                ':penaltyAmount' => $r['penaltyAmount'],
                ':reason' => $r['reason'],
                ':reversedBy' => (string) $caller['uid'],
                ':batchLogId' => $r['batchLogId'],
                ':beforeJson' => json_encode($r['before'], $flags),
            ]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw new BnRefusal('This entry has already been reversed.', 409);
            }
            throw $e;
        }

        payment_write_audit($pdo, $caller, (string) $r['groupId'], 'rev:' . $reversalId,
            $r['kind'] === 'payment' ? 'payment.reversed' : 'repayment.reversed',
            $r['kind'] === 'payment' ? 'payment' : 'loan_payment',
            (string) ($r['kind'] === 'payment' ? $r['paymentId'] : $r['loanPaymentId']),
            $r['before'],
            [
                'reversalId' => $reversalId,
                'entryLogId' => $r['entryLogId'],
                'uid' => $r['uid'],
                'amount' => $r['amount'],
                'penaltyAmount' => $r['penaltyAmount'],
                'reason' => $r['reason'],
                'batchLogId' => $r['batchLogId'],
                'selfReversed' => $r['before']['selfReversed'],
            ]);

        return $reversalId;
    }
}

if (!function_exists('payment_reverse_core_in_tx')) {
    /**
     * Reverse the LATEST counted entry on one payments row (S1 item 10). Runs ONLY inside an open
     * transaction whose owner already holds the group's `groups` row FOR UPDATE; never commits, never
     * answers (every refusal is a BnRefusal, nothing written).
     *
     * "Latest" = the un-reversed payment.entry whose verifiedBefore + added equals the row's amountPaid
     * now (the row has not moved since) and that no other un-reversed entry follows. With $entryLogId
     * set, any other entry is a 409 ("reverse the later one first"). No 'reversed' status and no
     * negative row: amountPaid -= added, arrears and status recomputed (0 -> 'unpaid'), paidAt back to
     * the previous entry's, standing flags recomputed, the late fee settled with it undone.
     *
     * @return array{reversalId: string, kind: string, paymentId: string, uid: string, amount: string,
     *     penaltyAmount: string, paidAt: ?string, selfReversed: bool, entryLogId: string, payment: array, member: array}
     * @throws BnRefusal
     */
    function payment_reverse_core_in_tx(
        PDO $pdo,
        array $caller,
        string $groupId,
        string $paymentId,
        ?string $entryLogId,
        string $reason,
        ?string $batchLogId = null
    ): array {
        if (!in_array((string) $caller['role'], MONEY_REVERSE_ROLES, true)) {
            throw new BnRefusal('Only the chair or the treasurer can reverse an entry.', 403);
        }

        $stmt = $pdo->prepare('SELECT * FROM payments WHERE paymentId = :p AND groupId = :g LIMIT 1 FOR UPDATE');
        $stmt->execute([':p' => $paymentId, ':g' => $groupId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new BnRefusal('Payment not found.', 404);
        }
        if (!in_array((string) $row['approvalStatus'], PAYMENT_SETTLED_STATUSES, true)) {
            throw new BnRefusal(
                (string) $row['approvalStatus'] === 'pending'
                    ? 'This payment is awaiting approval; approve or reject it instead.'
                    : 'Only a counted payment can be reversed.',
                409
            );
        }
        $uid = (string) $row['uid'];
        $paidMinor = money_to_minor(trim((string) $row['amountPaid']));

        $stmt = $pdo->prepare(
            'SELECT logId, timestamp, changesBeforeJson, changesAfterJson FROM audit_logs '
            . "WHERE groupId = :g AND action = 'payment.entry' AND entityType = 'payment' AND entityId = :p "
            . 'AND logId NOT IN (SELECT entryLogId FROM money_reversals WHERE groupId = :g2) '
            . 'ORDER BY timestamp DESC'
        );
        $stmt->execute([':g' => $groupId, ':p' => $paymentId, ':g2' => $groupId]);
        $entries = [];
        foreach ($stmt->fetchAll() as $e) {
            $before = json_decode((string) $e['changesBeforeJson'], true);
            $after = json_decode((string) $e['changesAfterJson'], true);
            if (!is_array($after)) {
                continue;
            }
            try {
                $vb = money_to_minor((string) (is_array($before) ? ($before['verifiedBefore'] ?? '0.00') : '0.00'));
                $added = money_to_minor((string) ($after['added'] ?? ''));
            } catch (InvalidArgumentException $ex) {
                continue;
            }
            $entries[] = ['logId' => (string) $e['logId'], 'at' => (string) $e['timestamp'],
                'vb' => $vb, 'added' => $added, 'after' => $after];
        }

        $latest = null;
        foreach ($entries as $e) {
            if ($e['added'] > 0 && $e['vb'] + $e['added'] === $paidMinor) {
                $latest = $e;
                break;
            }
        }
        if ($latest === null || $entries[0]['at'] > $latest['at']) {
            throw new BnRefusal(
                'This payment has no counted entry that can be reversed: it was counted before reversals '
                . 'existed, or it has changed since.',
                409
            );
        }
        if ($entryLogId !== null && $entryLogId !== $latest['logId']) {
            $known = false;
            foreach ($entries as $e) {
                $known = $known || $e['logId'] === $entryLogId;
            }
            $check = $pdo->prepare('SELECT COUNT(*) FROM money_reversals WHERE entryLogId = :e');
            $check->execute([':e' => $entryLogId]);
            if ((int) $check->fetchColumn() > 0) {
                throw new BnRefusal('This entry has already been reversed.', 409);
            }
            throw new BnRefusal(
                $known
                    ? 'Only the latest entry on this payment can be reversed; reverse the later one first.'
                    : 'That entry is not on this payment.',
                $known ? 409 : 404
            );
        }

        $after = $latest['after'];
        $addedMinor = $latest['added'];
        $penaltyMinor = money_to_minor((string) ($after['penaltySettled'] ?? '0.00'));
        $entryPaidAt = isset($after['paidAt']) ? (string) $after['paidAt'] : null;

        $selfReversed = money_reversal_self_check($pdo, $caller, $groupId,
            [$uid, $after['recordedBy'] ?? null, $after['approvedBy'] ?? null]);

        $settlement = null;
        if ($penaltyMinor > 0) {
            $s = $pdo->prepare(
                "SELECT * FROM penalty_settlements WHERE paymentId = :p AND status IN ('paid', 'partial') "
                . 'AND amountPaid = :amt ORDER BY settledAt DESC, settlementId DESC LIMIT 1 FOR UPDATE'
            );
            $s->execute([':p' => $paymentId, ':amt' => money_from_minor($penaltyMinor)]);
            $settlement = $s->fetch();
            if ($settlement === false) {
                throw new BnRefusal('The late fee paid with this entry cannot be found, so it cannot be reversed.', 409);
            }
        }
        money_reversal_window_check($pdo, $groupId, $uid,
            [$entryPaidAt, $settlement === null ? $entryPaidAt : (string) $settlement['settledAt']]);

        $newPaidMinor = $paidMinor - $addedMinor;
        if ($newPaidMinor < 0) {
            throw new RuntimeException('Reversal would make amountPaid negative.');
        }
        $totalMinor = money_to_minor(trim((string) $row['totalAmount']));
        $arrearsMinor = max(0, $totalMinor - $newPaidMinor);
        if ($newPaidMinor === 0) {
            [$approvalStatus, $paymentStatus] = ['unpaid', 'Pending'];
        } elseif ($newPaidMinor >= $totalMinor) {
            [$approvalStatus, $paymentStatus] = ['completed', 'Completed'];
        } else {
            [$approvalStatus, $paymentStatus] = ['approved', 'Pending'];
        }

        // The money left on the row was paid when the previous entry was (a top-up moved paidAt).
        $paidAt = $row['paidAt'];
        foreach ($entries as $e) {
            if ($e['logId'] !== $latest['logId'] && $newPaidMinor > 0 && $e['vb'] + $e['added'] === $newPaidMinor
                && isset($e['after']['paidAt'])) {
                $paidAt = (string) $e['after']['paidAt'];
                break;
            }
        }

        $upd = $pdo->prepare(
            'UPDATE payments SET amountPaid = :paid, arrears = :arrears, approvalStatus = :st, '
            . 'paymentStatus = :ps, paidAt = :paidAt, updatedAt = NOW() '
            . "WHERE paymentId = :p AND approvalStatus IN ('approved', 'completed') AND amountPaid = :old"
        );
        $upd->execute([
            ':paid' => money_from_minor($newPaidMinor),
            ':arrears' => money_from_minor($arrearsMinor),
            ':st' => $approvalStatus,
            ':ps' => $paymentStatus,
            ':paidAt' => $paidAt,
            ':p' => $paymentId,
            ':old' => money_from_minor($paidMinor),
        ]);
        if ($upd->rowCount() !== 1) {
            throw new BnRefusal('This payment changed while it was being reversed; reload and try again.', 409);
        }

        $penaltyBefore = $settlement === null ? null : money_reversal_penalty_undo($pdo, $settlement);

        $rules = payment_member_rules($pdo, payment_fetch_rules($pdo, $groupId), $groupId, $uid);
        $flags = payment_recompute_member_flags($pdo, $groupId, $uid, $rules);

        $before = [
            'amountPaid' => money_from_minor($paidMinor),
            'arrears' => (string) $row['arrears'],
            'approvalStatus' => (string) $row['approvalStatus'],
            'paymentStatus' => (string) $row['paymentStatus'],
            'paidAt' => $row['paidAt'],
            'lateFee' => $penaltyBefore,
            'selfReversed' => $selfReversed,
        ];
        $reversalId = money_reversal_record($pdo, $caller, [
            'groupId' => $groupId,
            'kind' => 'payment',
            'paymentId' => $paymentId,
            'loanPaymentId' => null,
            'entryLogId' => $latest['logId'],
            'uid' => $uid,
            'amount' => money_from_minor($addedMinor),
            'penaltyAmount' => money_from_minor($penaltyMinor),
            'reason' => $reason,
            'batchLogId' => $batchLogId,
            'before' => $before,
        ]);

        $stmt = $pdo->prepare('SELECT * FROM payments WHERE paymentId = :p LIMIT 1');
        $stmt->execute([':p' => $paymentId]);

        return [
            'reversalId' => $reversalId,
            'kind' => 'payment',
            'paymentId' => $paymentId,
            'uid' => $uid,
            'amount' => money_from_minor($addedMinor),
            'penaltyAmount' => money_from_minor($penaltyMinor),
            'paidAt' => $entryPaidAt,
            'selfReversed' => $selfReversed,
            'entryLogId' => $latest['logId'],
            'payment' => $stmt->fetch(),
            'member' => $flags,
        ];
    }
}

if (!function_exists('money_reversal_run')) {
    /**
     * The transaction around a reversal core: `groups` FOR UPDATE first, then the core. preview=true
     * runs every check and every write, then rolls back (the modal shows exactly what would be undone,
     * or the refusal). Any refusal or error rolls back: a 409 means nothing was written.
     */
    function money_reversal_run(PDO $pdo, string $groupId, bool $preview, callable $core): array
    {
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT groupId FROM `groups` WHERE groupId = :g FOR UPDATE');
            $lock->execute([':g' => $groupId]);
            $result = $core();
            if ($preview) {
                $pdo->rollBack();
            } else {
                $pdo->commit();
            }
        } catch (BnRefusal $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            json_error($e->publicMessage, $e->httpCode);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $result;
    }
}

if (!function_exists('reverse_payment')) {
    /**
     * POST payments.reverse {paymentId, reason, entryLogId?, preview?} - chair / treasurer only.
     * preview: the checks and the figures, nothing kept (reason not needed).
     */
    function reverse_payment(): void
    {
        $body = read_json_body();
        $paymentId = (string) ($body['paymentId'] ?? '');
        if ($paymentId === '') {
            json_error('paymentId is required.', 422);
        }
        $entryLogId = isset($body['entryLogId']) && is_string($body['entryLogId']) && $body['entryLogId'] !== ''
            ? $body['entryLogId'] : null;
        $preview = ($body['preview'] ?? false) === true;

        $pdo = getDbConnection();
        $stmt = $pdo->prepare('SELECT groupId FROM payments WHERE paymentId = :p LIMIT 1');
        $stmt->execute([':p' => $paymentId]);
        $groupId = $stmt->fetchColumn();
        if ($groupId === false) {
            json_error('Payment not found.', 404);
        }
        $groupId = (string) $groupId;
        $caller = require_role($groupId, MONEY_REVERSE_ROLES);

        try {
            $reason = $preview ? 'preview' : money_reversal_reason_or_refuse($body);
        } catch (BnRefusal $e) {
            json_error($e->publicMessage, $e->httpCode);
        }

        $result = money_reversal_run($pdo, $groupId, $preview,
            fn () => payment_reverse_core_in_tx($pdo, $caller, $groupId, $paymentId, $entryLogId, $reason));

        json_response([
            'preview' => $preview,
            'reversal' => [
                'reversalId' => $preview ? null : $result['reversalId'],
                'kind' => 'payment',
                'paymentId' => $paymentId,
                'uid' => $result['uid'],
                'amount' => $result['amount'],
                'penaltyAmount' => $result['penaltyAmount'],
                'paidAt' => $result['paidAt'],
                'selfReversed' => $result['selfReversed'],
                'entryLogId' => $result['entryLogId'],
            ],
            'payment' => $preview ? null : $result['payment'],
            'member' => $preview ? null : $result['member'],
        ]);
    }
}

if (!function_exists('reject_payment')) {
    /**
     * POST payments.reject — an admin/treasurer refuses a claim, with a reason.
     *
     * ROLLING THE CLAIM BACK OUT
     * --------------------------
     * The payments table stores ONE row per obligation, and record_payment adds a
     * new submission into that row's amountPaid. The row therefore has no record of
     * how much any single submission contributed — only the running total.
     *
     * Two things make the rollback safe anyway:
     *
     *   1. record_payment refuses a second claim while one is still pending, so a
     *      pending row carries at most ONE un-adjudicated submission.
     *   2. The delta is recoverable: the VERIFIED position is re-derived from the
     *      approved/completed rows, and amountPaid is reset to exactly that. The
     *      rejected claim is subtracted by reconstruction, not by guesswork.
     *      A top-up on an already-verified row restores priorVerifiedAmount
     *      (kept by record_payment) and the row's approved/completed status.
     *
     * And the belt-and-braces: nothing in this file ever counts a rejected row as
     * money. Standing, eligibility and obligations are all computed from
     * approved/completed rows only, so even if amountPaid on a rejected row were
     * wrong, it could not lend anyone a tambala.
     */
    function reject_payment(): void
    {
        $body = read_json_body();
        $paymentId = (string) ($body['paymentId'] ?? '');
        $reason = trim((string) ($body['rejectionReason'] ?? ''));

        if ($paymentId === '') {
            json_error('paymentId is required.', 422);
        }
        if ($reason === '') {
            json_error('rejectionReason is required.', 422);
        }

        $pdo = getDbConnection();

        $stmt = $pdo->prepare('SELECT * FROM payments WHERE paymentId = :paymentId LIMIT 1');
        $stmt->execute([':paymentId' => $paymentId]);
        $payment = $stmt->fetch();

        if ($payment === false) {
            json_error('Payment not found.', 404);
        }

        // The groupId for the gate comes from the ROW, never from the caller.
        $groupId = (string) $payment['groupId'];
        $caller = require_role($groupId, PAYMENT_ADMIN_ROLES);

        if ((string) $payment['approvalStatus'] !== 'pending') {
            json_error('Only a pending payment can be rejected.', 409);
        }

        $uid = (string) $payment['uid'];
        $paymentType = (string) $payment['paymentType'];
        $year = (int) $payment['year'];
        $month = $payment['month'] === null ? null : (string) $payment['month'];

        $totalMinor = money_to_minor(trim((string) $payment['totalAmount']));

        // The VERIFIED position, re-derived from the ledger. This row is pending, so
        // it contributes nothing to it — which is precisely what makes it the
        // amountPaid the row must fall back to.
        $settledMinor = payment_settled_minor($pdo, $groupId, $uid, $paymentType, $year, $month);

        // A TOP-UP on a row that was already verified: the row itself held the
        // verified money before the claim turned it pending (record_payment kept
        // it in priorVerifiedAmount). Rejecting the top-up takes back ONLY the
        // top-up — the verified amount and its approved/completed status return,
        // derived the same way approve_payment() decides them. The rejection is
        // still recorded in rejectedBy/rejectedAt/rejectionReason as the audit
        // of the refused claim.
        $approvalStatus = 'rejected';
        $paymentStatus = 'Pending';
        $priorVerifiedRaw = $payment['priorVerifiedAmount'] ?? null;
        if ($priorVerifiedRaw !== null && trim((string) $priorVerifiedRaw) !== '') {
            $settledMinor += money_to_minor(trim((string) $priorVerifiedRaw));
            $cleared = $settledMinor >= $totalMinor;
            $approvalStatus = $cleared ? 'completed' : 'approved';
            $paymentStatus = $cleared ? 'Completed' : 'Pending';
        }
        $arrearsMinor = max(0, $totalMinor - $settledMinor);

        $rules = payment_fetch_rules($pdo, $groupId);

        $pdo->beginTransaction();
        try {
            $claim = $pdo->prepare(
                'UPDATE payments SET approvalStatus = :approvalStatus, paymentStatus = :paymentStatus, '
                . 'amountPaid = :amountPaid, arrears = :arrears, priorVerifiedAmount = NULL, '
                // The penalty half of a refused claim is refused with it. No
                // settlement row was ever written (approve does that), so
                // clearing the column is the whole rollback — and leaving it set
                // would let a later re-approval bank a penalty the admin rejected.
                . "penaltyAmountClaimed = '0.00', "
                . 'rejectedBy = :rejectedBy, rejectedAt = NOW(), rejectionReason = :reason, '
                . 'updatedAt = NOW() '
                . "WHERE paymentId = :paymentId AND approvalStatus = 'pending'"
            );
            $claim->execute([
                ':approvalStatus' => $approvalStatus,
                ':paymentStatus' => $paymentStatus,
                ':amountPaid' => money_from_minor($settledMinor),
                ':arrears' => money_from_minor($arrearsMinor),
                ':rejectedBy' => $caller['uid'],
                ':reason' => $reason,
                ':paymentId' => $paymentId,
            ]);

            // Same guard as approve: a concurrent adjudication loses safely rather
            // than rolling the claim out twice.
            if ($claim->rowCount() !== 1) {
                $pdo->rollBack();
                json_error('Only a pending payment can be rejected.', 409);
            }

            // The claim is gone, so the member's standing may have changed — a
            // rejected contribution can put them back into arrears, and back out of
            // loan eligibility.
            $flags = payment_recompute_member_flags($pdo, $groupId, $uid, $rules);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $stmt->execute([':paymentId' => $paymentId]);

        json_response([
            'payment' => $stmt->fetch(),
            'member' => $flags,
        ]);
    }
}

if (!function_exists('payment_debt_item')) {
    /**
     * One unpaid obligation, itemised for the follow-up list: what it is, how
     * much of it is left, when it fell due, and how late that makes it.
     *
     * daysLate is computed here, server-side, from the due date — the client
     * never does date arithmetic on money it is chasing.
     *
     * @param string      $type    payments.paymentType, so the UI can deep-link
     *                             straight into recording THAT obligation
     * @param int         $amountMinor outstanding, not the original amount
     * @return array<string,mixed>
     */
    function payment_debt_item(
        string $type,
        string $label,
        ?string $month,
        int $amountMinor,
        ?string $dueDate,
        bool $isOverdue
    ): array {
        $daysLate = null;
        if ($dueDate !== null) {
            $ts = strtotime($dueDate);
            if ($ts !== false) {
                $days = (int) floor((time() - $ts) / 86400);
                $daysLate = $days > 0 ? $days : 0;
            }
        }

        return [
            'type' => $type,
            'label' => $label,
            'month' => $month,
            'amount' => money_from_minor($amountMinor),
            'dueDate' => $dueDate,
            'isOverdue' => $isOverdue,
            'daysLate' => $daysLate,
        ];
    }
}

if (!function_exists('payment_sort_debt_items')) {
    /**
     * Oldest debt first — the order a treasurer works a member's arrears in.
     * Items with no due date sort last: they cannot be "more overdue" than a
     * dated one, and guessing a date for them would invent lateness.
     *
     * @param array<int,array<string,mixed>> $items
     * @return array<int,array<string,mixed>>
     */
    function payment_sort_debt_items(array $items): array
    {
        usort($items, static function (array $a, array $b): int {
            $ad = $a['dueDate'] ?? null;
            $bd = $b['dueDate'] ?? null;
            if ($ad === null && $bd === null) {
                return 0;
            }
            if ($ad === null) {
                return 1;
            }
            if ($bd === null) {
                return -1;
            }
            return strcmp($ad, $bd);
        });

        return $items;
    }
}

if (!function_exists('payment_stream_row')) {
    /**
     * One collection stream as the client consumes it: money as formatted
     * strings, the percentage already worked out server-side.
     *
     * percentCollected is floored EXCEPT that any nonzero collection against a
     * nonzero target reports at least 1. Flooring alone printed "0% collected"
     * over a group that had banked real money — MWK 100 against a MWK 50,000
     * target is 0.2% — which reads as "nothing came in" and is simply wrong.
     * `hasCollected` lets the UI say "under 1%" instead of implying either
     * extreme.
     *
     * @return array<string,mixed>
     */
    function payment_stream_row(string $key, string $label, int $collectedMinor, int $targetMinor): array
    {
        $pct = $targetMinor > 0
            ? (int) min(100, intdiv($collectedMinor * 100, $targetMinor))
            : ($collectedMinor > 0 ? 100 : 0);
        if ($pct === 0 && $collectedMinor > 0 && $targetMinor > 0) {
            $pct = 1;
        }

        return [
            'key' => $key,
            'label' => $label,
            'collected' => money_from_minor($collectedMinor),
            'target' => money_from_minor($targetMinor),
            'outstanding' => money_from_minor(max(0, $targetMinor - $collectedMinor)),
            'percentCollected' => $pct,
            'hasCollected' => $collectedMinor > 0,
        ];
    }
}

if (!function_exists('group_collections_breakdown')) {
    /**
     * Collections split BY MONEY STREAM, per month, each against its own target.
     *
     * Why this exists: the dashboard's only collection figure lumped seed money,
     * monthly contributions and loan repayments into one "collected" number and
     * compared it against the monthly-contribution target alone. Those are three
     * different obligations, on three different clocks, sharing one bar — an
     * admin could not tell whether the group was behind on entry money, on
     * monthly savings, or on loan recovery.
     *
     * Each stream keeps its own target:
     *   - seed money       one-off per member, due on seedMoneyDueDate
     *   - monthly          monthlyContributionAmount x active members, per month
     *   - loan repayments  the SCHEDULED instalments falling due that month, read
     *                      from loan_repayment_schedule (the loans' own promise)
     *                      rather than re-derived here
     *
     * All arithmetic is integer minor units; the client receives formatted
     * strings plus ready-made percentages and divides nothing.
     */
    function group_collections_breakdown(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        require_role($groupId, PAYMENT_ADMIN_ROLES);

        $year = (int) date('Y');
        if (isset($_GET['year']) && $_GET['year'] !== '') {
            $year = (int) $_GET['year'];
            if ($year < 2000 || $year > 2100) {
                json_error('Invalid year.', 422);
            }
        }

        $pdo = getDbConnection();
        $rules = payment_fetch_rules($pdo, $groupId);

        $memStmt = $pdo->prepare(
            "SELECT COUNT(*) AS n FROM members WHERE groupId = :groupId AND status = 'active'"
        );
        $memStmt->execute([':groupId' => $groupId]);
        $memberCount = (int) $memStmt->fetch()['n'];

        $seedDueMinor = payment_rule_amount_minor($rules, 'seed_money');
        $monthlyDueMinor = payment_rule_amount_minor($rules, 'monthly_contribution');
        $feeRequired = (int) ($rules['serviceFeeRequired'] ?? 0) === 1;
        $feeDueMinor = $feeRequired ? payment_rule_amount_minor($rules, 'service_fee') : null;

        // The SAME obligation clock as group_compliance_summary(), so the two
        // cards cannot disagree about which months the group owes for.
        // C2c: the collections chart shows money received, so a month closed
        // at share-out keeps its column (and its target, as before).
        $cycleMonths = payment_cycle_months_to_date($rules, $year, true);

        // ── Collected, per month, per stream ─────────────────────────────────
        // Contribution money is bucketed by the obligation it SETTLES (its own
        // year/month columns), not by the date the cash arrived: a member paying
        // March's contribution in May has settled March.
        $rows = $pdo->prepare(
            "SELECT paymentType, month, SUM(amountPaid) AS paid FROM payments "
            . "WHERE groupId = :groupId AND year = :year "
            . "AND approvalStatus IN ('approved', 'completed') "
            . "GROUP BY paymentType, month"
        );
        $rows->execute([':groupId' => $groupId, ':year' => $year]);

        $monthlyCollected = [];
        $seedCollectedMinor = 0;
        $feeCollectedMinor = 0;
        foreach ($rows->fetchAll() as $r) {
            $minor = money_to_minor(trim((string) $r['paid']));
            $type = (string) $r['paymentType'];
            if ($type === 'monthly_contribution') {
                $m = (string) $r['month'];
                $monthlyCollected[$m] = ($monthlyCollected[$m] ?? 0) + $minor;
            } elseif ($type === 'seed_money') {
                $seedCollectedMinor += $minor;
            } elseif ($type === 'service_fee') {
                $feeCollectedMinor += $minor;
            }
        }

        // Seed money and the service fee are ONE-OFF, per-cycle obligations, and
        // a cycle straddles two calendar years. Deriving their target as
        // amount x memberCount would charge the whole obligation to BOTH years
        // this view can be asked for — reporting 300,000 of seed owed by a group
        // that was only ever billed 150,000. So the target for these two comes
        // from the obligation rows actually RAISED in the year: totalAmount is
        // what the group billed, which is the only figure that stays truthful
        // across a cycle boundary or a mid-cycle joiner.
        // Monthly contributions keep the computed target (rate x members x
        // months) because that is group_compliance_summary()'s basis, and a
        // month with no row yet is still owed.
        $billed = $pdo->prepare(
            "SELECT paymentType, SUM(totalAmount) AS due FROM payments "
            . "WHERE groupId = :groupId AND year = :year "
            . "AND paymentType IN ('seed_money', 'service_fee') GROUP BY paymentType"
        );
        $billed->execute([':groupId' => $groupId, ':year' => $year]);
        $seedTargetTotalMinor = 0;
        $feeTargetTotalMinor = 0;
        foreach ($billed->fetchAll() as $r) {
            $minor = money_to_minor(trim((string) $r['due']));
            if ((string) $r['paymentType'] === 'seed_money') {
                $seedTargetTotalMinor = $minor;
            } else {
                $feeTargetTotalMinor = $minor;
            }
        }

        // Seed money has no month column — it is a cycle-entry obligation. It is
        // spread across the chart by the month it was BANKED, but only ever
        // within the obligations belonging to THIS year (`year = :year`, the
        // same scope as the stream tile above).
        //
        // Bucketing purely by payment date instead put 61,500 of seed into
        // August 2026 while the tile above it read 31,500 for the whole year:
        // the L17 settlement banked 2025's seed rows in 2026, so the two views
        // were counting different obligations. The chart under a total has to
        // add up to that total or the card is worse than no card.
        $seedRows = $pdo->prepare(
            "SELECT MONTH(COALESCE(paidAt, approvedAt)) AS mi, "
            . "YEAR(COALESCE(paidAt, approvedAt)) AS yr, SUM(amountPaid) AS paid FROM payments "
            . "WHERE groupId = :groupId AND paymentType = 'seed_money' AND year = :year "
            . "AND approvalStatus IN ('approved', 'completed') GROUP BY mi, yr"
        );
        $seedRows->execute([':groupId' => $groupId, ':year' => $year]);
        $seedByMonth = [];
        $seedFallbackMonth = $cycleMonths === [] ? null : $cycleMonths[0];
        foreach ($seedRows->fetchAll() as $r) {
            $minor = money_to_minor(trim((string) $r['paid']));
            // Settled in another calendar year (or with no date at all): still
            // this year's money, so it lands on the first month on show rather
            // than disappearing from a chart that must reconcile to the tile.
            $m = ($r['mi'] === null || (int) $r['yr'] !== $year)
                ? $seedFallbackMonth
                : PAYMENT_MONTHS[(int) $r['mi'] - 1];
            if ($m !== null) {
                $seedByMonth[$m] = ($seedByMonth[$m] ?? 0) + $minor;
            }
        }

        // ── Loan repayments: banked, and scheduled, per month ────────────────
        $lpRows = $pdo->prepare(
            "SELECT MONTH(lp.paidAt) AS mi, SUM(lp.amount) AS paid FROM loan_payments lp "
            . "WHERE lp.groupId = :groupId AND lp.status = 'approved' "
            . "AND YEAR(lp.paidAt) = :year GROUP BY mi"
        );
        $lpRows->execute([':groupId' => $groupId, ':year' => $year]);
        $loanCollected = [];
        foreach ($lpRows->fetchAll() as $r) {
            if ($r['mi'] !== null) {
                $loanCollected[PAYMENT_MONTHS[(int) $r['mi'] - 1]] = money_to_minor(trim((string) $r['paid']));
            }
        }

        $schedRows = $pdo->prepare(
            "SELECT MONTH(s.dueDate) AS mi, SUM(s.totalDue) AS due FROM loan_repayment_schedule s "
            . "JOIN loans l ON l.loanId = s.loanId "
            . "WHERE l.groupId = :groupId AND YEAR(s.dueDate) = :year GROUP BY mi"
        );
        $schedRows->execute([':groupId' => $groupId, ':year' => $year]);
        $loanTarget = [];
        foreach ($schedRows->fetchAll() as $r) {
            if ($r['mi'] !== null) {
                $loanTarget[PAYMENT_MONTHS[(int) $r['mi'] - 1]] = money_to_minor(trim((string) $r['due']));
            }
        }

        // Which month carries the seed target: the one seedMoneyDueDate falls in.
        // When that date sits in a different calendar year (a cycle that opened
        // last year), the target is shown against the first cycle month visible
        // here rather than dropped — otherwise the year would display seed money
        // collected against a target of zero.
        $seedTargetMonth = $cycleMonths === [] ? null : $cycleMonths[0];
        $seedDueRaw = payment_due_date($rules, 'seed_money', null, $year);
        if ($seedDueRaw !== null) {
            $ts = strtotime($seedDueRaw);
            if ($ts !== false && (int) date('Y', $ts) === $year) {
                $seedTargetMonth = PAYMENT_MONTHS[(int) date('n', $ts) - 1];
            }
        }

        $monthlyTargetMinor = $monthlyDueMinor === null ? 0 : $monthlyDueMinor * $memberCount;
        // Kept for the no-rows case: a group whose seed obligations have not been
        // raised yet still has a target implied by its rules.
        if ($seedTargetTotalMinor === 0 && $seedDueMinor !== null) {
            $seedTargetTotalMinor = $seedDueMinor * $memberCount;
        }

        $months = [];
        foreach ($cycleMonths as $m) {
            $months[] = [
                'month' => $m,
                'label' => substr($m, 0, 3),
                'seed' => [
                    'collected' => money_from_minor($seedByMonth[$m] ?? 0),
                    'target' => money_from_minor($m === $seedTargetMonth ? $seedTargetTotalMinor : 0),
                ],
                'monthly' => [
                    'collected' => money_from_minor($monthlyCollected[$m] ?? 0),
                    'target' => money_from_minor($monthlyTargetMinor),
                ],
                'loans' => [
                    'collected' => money_from_minor($loanCollected[$m] ?? 0),
                    'target' => money_from_minor($loanTarget[$m] ?? 0),
                ],
            ];
        }

        // ── Stream totals across the cycle to date ───────────────────────────
        $monthlyCollectedCycleMinor = 0;
        $loanCollectedCycleMinor = 0;
        $loanTargetCycleMinor = 0;
        foreach ($cycleMonths as $m) {
            $monthlyCollectedCycleMinor += $monthlyCollected[$m] ?? 0;
            $loanCollectedCycleMinor += $loanCollected[$m] ?? 0;
            $loanTargetCycleMinor += $loanTarget[$m] ?? 0;
        }

        $streams = [
            payment_stream_row('seed_money', 'Seed Money', $seedCollectedMinor, $seedTargetTotalMinor),
            payment_stream_row(
                'monthly_contribution',
                'Monthly Contributions',
                $monthlyCollectedCycleMinor,
                $monthlyTargetMinor * count($cycleMonths)
            ),
            payment_stream_row('loan_repayments', 'Loan Repayments', $loanCollectedCycleMinor, $loanTargetCycleMinor),
        ];
        if ($feeRequired && $feeDueMinor !== null) {
            $streams[] = payment_stream_row(
                'service_fee',
                'Service Fee',
                $feeCollectedMinor,
                $feeTargetTotalMinor > 0 ? $feeTargetTotalMinor : $feeDueMinor * $memberCount
            );
        }

        json_response([
            'year' => $year,
            'memberCount' => $memberCount,
            'months' => $months,
            'streams' => $streams,
        ]);
    }
}
