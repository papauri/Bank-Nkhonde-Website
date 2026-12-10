<?php
/**
 * Loan endpoints: list, get, request, approve, reject.
 *
 * Authorization is re-checked server-side on every call via require_role()
 * against the members table — a borrowerId or role in a request body is never an
 * authorization claim. A plain member can only ever see their OWN loans (the
 * restriction lives in the SQL, not in a UI filter) and can never approve or
 * reject one.
 *
 * Interest is NOT computed at request time. It is computed at approval, by
 * api/lib/money.php, exactly as the live Firebase code does. Loan repayments and
 * penalties are out of scope here.
 */

require_once __DIR__ . '/../lib/http.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/money.php';
require_once __DIR__ . '/../lib/validate.php';   // bn_phone_normalize (guarantor phones)
require_once __DIR__ . '/../../config/database.php';
// member_arrears_penalties_minor() — the loan eligibility gate/preview needs
// a member's contribution arrears/penalty standing, computed the same way
// payments.obligations shows it to that member.
require_once __DIR__ . '/payments.php';
// repayment_total_owed() — the all-in amount owed (schedule + penalty +
// rollover interest) shown on loan rows, from the helpers repayments caps with.
require_once __DIR__ . '/repayments.php';

// Fallbacks used only when a group has no group_rules row at all.
const LOAN_FALLBACK_MIN_MONTHS = 1;
const LOAN_FALLBACK_MAX_MONTHS = 3;
const LOAN_FALLBACK_MAX_ACTIVE_LOANS = 1;

// Statuses that count against a member's active-loan allowance.
const LOAN_ACTIVE_STATUSES = ['pending', 'approved', 'disbursed'];

/* THE GUARANTOR CAP. Owner's rule (2026-08-09): guarantors are OPTIONAL — not
   every group needs one — but a group that requires them is capped at 2.
   This is a HARD cap, not a default: `loans` carries exactly two guarantor
   slots, so a third could not be stored even if a rule allowed it. Defined here
   and read by rules.php so the settings screen cannot accept a number the loans
   table is unable to hold. */
const GUARANTOR_HARD_CAP = 2;

// What a loan is FOR. Stored on loans.loanType (VARCHAR(40) NOT NULL DEFAULT
// 'Other') so lending can be reported by purpose. Server-side allowlist: an
// unrecognised or absent value falls back to 'Other' rather than being trusted
// into the column, so this stays a closed set the reporting UI can rely on.
// This is the SAME set the member-facing loan-request form has always offered
// (user_dashboard.html's purpose select), promoted to the shared vocabulary so
// members and admins categorise loans identically.
const LOAN_TYPES = [
    'Business',
    'Education',
    'Medical',
    'Emergency',
    'Agriculture',
    'Home Improvement',
    'Other',
];

if (!function_exists('loan_type_or_other')) {
    /**
     * Normalise a client-supplied loan type against the allowlist.
     *
     * Accepts either the display form ("Home Improvement") or the slug the
     * member form posts ("home_improvement") — underscores/hyphens are treated
     * as spaces — so both clients can send their natural value. Anything
     * unrecognised becomes 'Other' rather than being trusted into the column.
     * @param mixed $raw
     */
    function loan_type_or_other($raw): string
    {
        $value = trim((string) ($raw ?? ''));
        $value = str_replace(['_', '-'], ' ', $value);
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;

        foreach (LOAN_TYPES as $type) {
            if (strcasecmp($value, $type) === 0) {
                return $type;
            }
        }
        return 'Other';
    }
}

if (!function_exists('loan_money_input_to_string')) {
    /**
     * Normalise a JSON-decoded money input into a decimal string for
     * money_to_minor(). Strings and ints pass through untouched. A JSON float is
     * formatted to 2dp here — that is a parse of a value we were handed, not
     * arithmetic; no float is ever used to compute money.
     */
    function loan_money_input_to_string($value): string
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

if (!function_exists('loan_fetch_row')) {
    /**
     * Load a loan row by id, or 404. The groupId on the ROW is the authority for
     * the role check that follows — never a groupId from the request body.
     */
    function loan_fetch_row(PDO $pdo, string $loanId): array
    {
        $stmt = $pdo->prepare(
            // borrowerName resolved live — see list_loans() for why the stored
            // column is not trusted.
            'SELECT l.loanId, l.groupId, l.loanNumber, l.borrowerId, '
            . 'COALESCE(m.fullName, u.fullName, l.borrowerName) AS borrowerName, '
            . 'l.borrowerEmail, '
            . 'l.principalAmount, l.approvedAmount, l.status, l.repaymentPeriod, '
            . 'l.interestRateMonth1, l.interestRateMonth2, l.interestRateMonth3, '
            . 'l.totalInterest, l.totalRepayment, l.monthlyPayment, l.disbursedAmount, l.disbursedAt, '
            . 'l.disbursedBy, l.disbursementMethod, l.requestedAt, l.approvedBy, l.approvedAt, l.rejectedBy, '
            . 'l.rejectedAt, l.rejectionReason, l.purpose, l.loanType, l.targetMonth, l.collateral, l.guarantorName, l.guarantorPhone, l.guarantor2Name, l.guarantor2Phone, l.guarantor2Relationship, '
            . 'l.guarantorRelationship, l.amountRepaid, l.remainingBalance, l.penaltiesCharged, '
            . 'l.createdAt, l.updatedAt, l.completedAt, '
            /* Same last-received-payment pair as list_loans(), so the detail
               panel and the list can never tell different stories. APPROVED
               only — a pending repayment is a claim, not money received. */
            . '(SELECT MAX(lp.paidAt) FROM loan_payments lp '
            . "  WHERE lp.loanId = l.loanId AND lp.status = 'approved') AS lastPaymentAt, "
            . '(SELECT lp2.amount FROM loan_payments lp2 '
            . "  WHERE lp2.loanId = l.loanId AND lp2.status = 'approved' "
            . '  ORDER BY lp2.paidAt DESC, lp2.paymentId DESC LIMIT 1) AS lastPaymentAmount, '
            /* WHEN THE NEXT INSTALMENT FALLS DUE — the earliest schedule row
               still carrying a balance. The list previously exposed no due date
               at all, so every caller wanting "when is this next payable" had
               either to fetch the schedule per loan or invent a date from
               approvedAt + term. Read from loan_repayment_schedule, which is
               the loan's own promise, so this cannot drift from what the
               repayment screens show. NULL on a settled loan, which is
               correct: nothing is next when nothing is owed. */
            . '(SELECT MIN(s.dueDate) FROM loan_repayment_schedule s '
            . '  WHERE s.loanId = l.loanId AND s.balance > 0) AS nextDueDate, '
            . '(SELECT s2.totalDue - s2.amountPaid FROM loan_repayment_schedule s2 '
            . '  WHERE s2.loanId = l.loanId AND s2.balance > 0 '
            . '  ORDER BY s2.dueDate ASC LIMIT 1) AS nextDueAmount '
            . 'FROM loans l '
            . 'LEFT JOIN members m ON m.groupId = l.groupId AND m.uid = l.borrowerId '
            . 'LEFT JOIN users u ON u.uid = l.borrowerId '
            . 'WHERE l.loanId = :loanId LIMIT 1'
        );
        $stmt->execute([':loanId' => $loanId]);
        $loan = $stmt->fetch();

        if ($loan === false) {
            json_error('Loan not found.', 404);
        }

        return $loan;
    }
}

if (!function_exists('loan_fetch_group_rules')) {
    /**
     * The group's loan rules, or null when the group has no rules row.
     */
    function loan_fetch_group_rules(PDO $pdo, string $groupId): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT loanInterestRateMonth1, loanInterestRateMonth2, loanInterestRateMonth3, '
            . 'loanInterestCalculationMethod, loanRulesMaxLoanAmount, '
            . 'loanRulesMaxActiveLoansByMember, loanRulesMinRepaymentMonths, '
            . 'loanRulesMaxRepaymentMonths, requireArrearsClearedBeforeLoan, '
            . 'requirePenaltiesClearedBeforeLoan, '
            // Amount-banded max repayment term (owner constitution, cycle
            // 2026-08-07) — see loan_term_bounds_for_principal(). Disabled by
            // default (loanTermBandEnabled = 0) so an unconfigured group's
            // behaviour is byte-identical to before this column existed.
            . 'loanTermBandEnabled, loanTermBandThreshold, '
            . 'loanTermBandLowerMaxMonths, loanTermBandUpperMaxMonths, '
            // The group's fixed repayment deadline (loan_schedule_due_date()).
            // Must be selected or it reads as absent, the schedule silently
            // falls back to approval-anchored dates, and the setting does
            // nothing — the same failure mode already hit twice on this project.
            . 'loanRepaymentDayOfMonth, monthlyContributionDayOfMonth, '
            // Per-group policy (P3-10, LAUNCH_PLAN 3C D1/D2): loansEnabled
            // gates request/force, loanMaxSavingsMultiple gates request/approve,
            // overdueLoanPolicy is copied onto the loan at approval.
            . 'exitPayoutPolicy, overdueLoanPolicy, loansEnabled, loanMaxSavingsMultiple, '
            // Loan bookings in advance (loan_booking_months()): the booking
            // deadline day and the cycle end that caps the month list.
            . 'loanBookingDay, cycleDurationEndDate '
            . 'FROM group_rules WHERE groupId = :groupId LIMIT 1'
        );
        $stmt->execute([':groupId' => $groupId]);
        $rules = $stmt->fetch();

        return $rules === false ? null : $rules;
    }
}

if (!function_exists('loan_term_bounds_for_principal')) {
    /**
     * The min/max repayment term (in months) allowed for a loan of
     * $principalMinor, under this group's rules — the SINGLE shared source
     * used by BOTH server-side enforcement sites (request_loan(),
     * force_loan()) AND the read-only loans.eligibility preview
     * (loan_eligibility_endpoint()), so a member's preview and the gate that
     * actually approves/rejects a request can never disagree.
     *
     * Owner constitution (2026-08-07): a loan's maximum term depends on the
     * amount borrowed — under a threshold gets the shorter band, at-or-above
     * it gets the longer band. Opt-in per group via loanTermBandEnabled
     * (group_rules, DEFAULT 0) — until an admin configures it, this returns
     * EXACTLY loanRulesMinRepaymentMonths/loanRulesMaxRepaymentMonths (with
     * the existing LOAN_FALLBACK_* fallbacks), unchanged from before this
     * function existed. Same for a group that enables the flag but leaves
     * the threshold/band columns NULL/invalid — treated as "not configured",
     * never as a zero-width or unbounded term.
     *
     * BOUNDARY: principal < threshold takes the LOWER (shorter) band;
     * principal >= threshold takes the UPPER (longer) band. The owner's
     * "500,000 and above gets the longer term" phrasing is read as
     * INCLUSIVE of the threshold itself — the more forgiving reading for the
     * borrower at exactly the boundary. Do not silently flip this without
     * an explicit owner decision; it changes what every borrower at the
     * threshold amount is allowed to do.
     *
     * Money is compared in INTEGER MINOR UNITS only — never a float
     * comparison of a money value.
     *
     * @param array|null $rules          group_rules row (must include the
     *                                   loanRulesMin/MaxRepaymentMonths and
     *                                   loanTermBand* columns — see
     *                                   loan_fetch_group_rules()), or null
     *                                   when the group has no rules row at
     *                                   all (falls back to LOAN_FALLBACK_*,
     *                                   same as every other reader of this
     *                                   nullable row in this file).
     * @param int        $principalMinor The loan principal, in minor units.
     * @return array{min:int,max:int,banded:bool,thresholdMinor:?int,appliedBand:?string}
     *              appliedBand is 'lower'|'upper' when banded is true, else null.
     */
    function loan_term_bounds_for_principal(?array $rules, int $principalMinor): array
    {
        $minMonths = (int) ($rules['loanRulesMinRepaymentMonths'] ?? LOAN_FALLBACK_MIN_MONTHS);
        $maxMonths = (int) ($rules['loanRulesMaxRepaymentMonths'] ?? LOAN_FALLBACK_MAX_MONTHS);

        $unbanded = [
            'min' => $minMonths,
            'max' => $maxMonths,
            'banded' => false,
            'thresholdMinor' => null,
            'appliedBand' => null,
        ];

        $bandEnabled = (int) ($rules['loanTermBandEnabled'] ?? 0) === 1;
        if (!$bandEnabled) {
            return $unbanded;
        }

        $thresholdRaw = $rules['loanTermBandThreshold'] ?? null;
        $lowerRaw = $rules['loanTermBandLowerMaxMonths'] ?? null;
        $upperRaw = $rules['loanTermBandUpperMaxMonths'] ?? null;

        if ($thresholdRaw === null || $thresholdRaw === ''
            || $lowerRaw === null || $lowerRaw === ''
            || $upperRaw === null || $upperRaw === ''
        ) {
            // Flag on but not fully configured — behave exactly as if it
            // were off, rather than guessing at a missing band.
            return $unbanded;
        }

        $lowerMonths = (int) $lowerRaw;
        $upperMonths = (int) $upperRaw;
        if ($lowerMonths < 1 || $upperMonths < 1) {
            return $unbanded;
        }

        try {
            $thresholdMinor = money_to_minor((string) $thresholdRaw);
        } catch (InvalidArgumentException $e) {
            return $unbanded;
        }
        if ($thresholdMinor < 0) {
            return $unbanded;
        }

        $appliedBand = $principalMinor < $thresholdMinor ? 'lower' : 'upper';
        $bandedMax = $appliedBand === 'lower' ? $lowerMonths : $upperMonths;

        return [
            'min' => $minMonths,
            'max' => $bandedMax,
            'banded' => true,
            'thresholdMinor' => $thresholdMinor,
            'appliedBand' => $appliedBand,
        ];
    }
}

if (!function_exists('loan_max_amount_minor')) {
    /**
     * The group's single-loan cap in minor units, or null for no cap.
     *
     * group_rules.loanRulesMaxLoanAmount is DECIMAL NOT NULL DEFAULT 0.00, so
     * "no cap" cannot be stored as NULL: 0 (and a missing/blank value) means
     * no cap. ONE reader for request, force, eligibility and the preview clamp.
     */
    function loan_max_amount_minor(?array $rules): ?int
    {
        $raw = trim((string) ($rules['loanRulesMaxLoanAmount'] ?? ''));
        if ($raw === '') {
            return null;
        }
        $minor = money_to_minor($raw);

        return $minor > 0 ? $minor : null;
    }
}

if (!function_exists('member_loan_limits')) {
    /**
     * LIMITS_PLAN (owner 2026-12-10): the limits that apply to ONE member, and
     * where each comes from. members.maxLoanAmount / maxActiveLoans set by an
     * admin win (higher or lower than the group); NULL = the group's rule.
     * ONE reader for request, approval and loans.eligibility. force_loan keeps
     * the group rule (S4).
     *
     * A stored member amount of 0 or less cannot be written (members.loanLimits
     * refuses it, S6); if one were ever there it is read as "not set".
     *
     * @return array{maxAmountMinor:?int, maxAmountSource:string, maxActive:int, maxActiveSource:string}
     *         maxAmountMinor null = no cap. Sources are 'member' or 'group'.
     */
    function member_loan_limits(PDO $pdo, string $groupId, string $uid, ?array $rules): array
    {
        $stmt = $pdo->prepare(
            'SELECT maxLoanAmount, maxActiveLoans FROM members WHERE groupId = :groupId AND uid = :uid LIMIT 1'
        );
        $stmt->execute([':groupId' => $groupId, ':uid' => $uid]);
        $row = $stmt->fetch() ?: [];

        $limits = [
            'maxAmountMinor' => loan_max_amount_minor($rules),
            'maxAmountSource' => 'group',
            'maxActive' => (int) ($rules['loanRulesMaxActiveLoansByMember'] ?? LOAN_FALLBACK_MAX_ACTIVE_LOANS),
            'maxActiveSource' => 'group',
        ];

        $rawAmount = $row['maxLoanAmount'] ?? null;
        if ($rawAmount !== null && trim((string) $rawAmount) !== '') {
            $memberMinor = money_to_minor(trim((string) $rawAmount));
            if ($memberMinor > 0) {
                $limits['maxAmountMinor'] = $memberMinor;
                $limits['maxAmountSource'] = 'member';
            }
        }

        $rawCount = $row['maxActiveLoans'] ?? null;
        if ($rawCount !== null && (int) $rawCount >= 1) {
            $limits['maxActive'] = (int) $rawCount;
            $limits['maxActiveSource'] = 'member';
        }

        return $limits;
    }
}

if (!function_exists('loan_guard_loans_enabled')) {
    /**
     * D1: a savings-only club (loansEnabled = 0) gives no new loans. A group
     * with no rules row keeps today's behaviour (loans on). Loans that already
     * exist are never touched by this.
     */
    function loan_guard_loans_enabled(?array $rules): void
    {
        if ((int) ($rules['loansEnabled'] ?? 1) !== 1) {
            json_error('This group does not give loans.', 422);
        }
    }
}

if (!function_exists('loan_format_mwk')) {
    /**
     * "MWK 30,000.00" from minor units, built from the exact decimal string
     * (no float, no number_format). For refusal messages only.
     */
    function loan_format_mwk(int $minor): string
    {
        $plain = money_from_minor($minor);
        $sign = '';
        if ($plain[0] === '-') {
            $sign = '-';
            $plain = substr($plain, 1);
        }
        [$units, $cents] = explode('.', $plain);
        $grouped = ltrim(strrev(implode(',', str_split(strrev($units), 3))), ',');

        return 'MWK ' . $sign . $grouped . '.' . $cents;
    }
}

if (!function_exists('loan_member_savings_minor')) {
    /**
     * D2: a member's approved savings in this group = seed money + monthly
     * contributions with approvalStatus approved/completed. The service fee
     * is NOT savings (non-refundable), so it is excluded. All-time, the same
     * window loan_member_standing() uses for contributedMinor.
     */
    function loan_member_savings_minor(PDO $pdo, string $groupId, string $uid): int
    {
        $stmt = $pdo->prepare(
            'SELECT amountPaid FROM payments WHERE groupId = :groupId AND uid = :uid '
            . "AND paymentType IN ('seed_money', 'monthly_contribution') "
            . "AND approvalStatus IN ('approved', 'completed')"
        );
        $stmt->execute([':groupId' => $groupId, ':uid' => $uid]);
        $minor = 0;
        foreach ($stmt->fetchAll() as $row) {
            $minor += money_to_minor(trim((string) $row['amountPaid']));
        }

        return $minor;
    }
}

if (!function_exists('loan_outstanding_principal_minor')) {
    /**
     * D2: the loan PRINCIPAL a member still owes in this group (interest and
     * penalties excluded), in minor units.
     *
     * Per approved/disbursed/defaulted loan: approvedAmount (else
     * principalAmount) minus the principalPortion of its approved repayments,
     * never below 0; a loan whose remainingBalance is 0 owes nothing (same
     * settled-loan rule as loan_member_standing()). A pending loan counts at
     * its requested principal only when $includePending (request time, so a
     * member cannot stack requests past the limit). $excludeLoanId leaves out
     * the loan being approved, which the caller adds as the new principal.
     */
    function loan_outstanding_principal_minor(
        PDO $pdo,
        string $groupId,
        string $uid,
        bool $includePending,
        ?string $excludeLoanId = null
    ): int {
        $statuses = $includePending
            ? "('pending', 'approved', 'disbursed', 'defaulted')"
            : "('approved', 'disbursed', 'defaulted')";
        $sql = 'SELECT l.loanId, l.status, l.principalAmount, l.approvedAmount, l.remainingBalance, '
            . '(SELECT COALESCE(SUM(lp.principalPortion), 0) FROM loan_payments lp '
            . "WHERE lp.loanId = l.loanId AND lp.status = 'approved') AS principalRepaid "
            . 'FROM loans l WHERE l.groupId = :groupId AND l.borrowerId = :uid '
            . 'AND l.status IN ' . $statuses;
        $params = [':groupId' => $groupId, ':uid' => $uid];
        if ($excludeLoanId !== null) {
            $sql .= ' AND l.loanId <> :excludeLoanId';
            $params[':excludeLoanId'] = $excludeLoanId;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $total = 0;
        foreach ($stmt->fetchAll() as $loan) {
            if ((string) $loan['status'] === 'pending') {
                $total += money_to_minor(trim((string) $loan['principalAmount']));
                continue;
            }
            if (money_to_minor(trim((string) $loan['remainingBalance'])) <= 0) {
                continue;
            }
            $lent = ($loan['approvedAmount'] !== null && trim((string) $loan['approvedAmount']) !== '')
                ? $loan['approvedAmount']
                : $loan['principalAmount'];
            $owed = money_to_minor(trim((string) $lent)) - money_to_minor(trim((string) $loan['principalRepaid']));
            $total += max(0, $owed);
        }

        return $total;
    }
}

if (!function_exists('loan_guard_savings_multiple')) {
    /**
     * D2: outstanding principal + the new principal must be <= the group's
     * loanMaxSavingsMultiple x the member's approved savings. NULL multiple =
     * off. Integer maths only: the limit is savings x multiple-in-hundredths
     * / 100, rounded half-up once (money_div_round_half_up). Enforced in
     * loans.request and loans.approve; force_loan is exempt (D2).
     *
     * @param string $who 'request' (the member is told "Your limit") or
     *                    'approve' (the admin is told "This member's limit").
     */
    function loan_guard_savings_multiple(
        PDO $pdo,
        ?array $rules,
        string $groupId,
        string $uid,
        int $newPrincipalMinor,
        string $who,
        ?string $excludeLoanId = null
    ): void {
        $multipleRaw = trim((string) ($rules['loanMaxSavingsMultiple'] ?? ''));
        if ($multipleRaw === '') {
            return;
        }
        $multipleHundredths = money_rate_to_hundredths($multipleRaw);
        if ($multipleHundredths <= 0) {
            return;
        }

        $savingsMinor = loan_member_savings_minor($pdo, $groupId, $uid);
        $limitMinor = money_div_round_half_up($savingsMinor * $multipleHundredths, 100);
        $outstandingMinor = loan_outstanding_principal_minor(
            $pdo,
            $groupId,
            $uid,
            $who === 'request',
            $excludeLoanId
        );
        $totalMinor = $outstandingMinor + $newPrincipalMinor;

        if ($totalMinor <= $limitMinor) {
            return;
        }

        $multipleText = rtrim(rtrim(money_from_minor($multipleHundredths), '0'), '.');
        $subject = $who === 'request' ? 'Your' : "This member's";
        $savingsOwner = $who === 'request' ? 'your' : 'their';
        $message = $subject . ' limit is ' . loan_format_mwk($limitMinor)
            . ' (' . $multipleText . ' x ' . $savingsOwner . ' savings of ' . loan_format_mwk($savingsMinor) . ').';
        if ($outstandingMinor > 0) {
            $message .= ' Loan principal already owed is ' . loan_format_mwk($outstandingMinor)
                . ', so this loan of ' . loan_format_mwk($newPrincipalMinor)
                . ' would make ' . loan_format_mwk($totalMinor) . '.';
        } else {
            $message .= ' This loan is ' . loan_format_mwk($newPrincipalMinor) . '.';
        }

        json_error($message, 422);
    }
}

if (!function_exists('loan_overdue_terms')) {
    /**
     * The overdue terms fixed onto a loan when it becomes approved (approve_loan
     * and force_loan): the group's overdueLoanPolicy and its month-1 interest
     * rate. Copied so a later rules change never re-prices an approved loan.
     *
     * @return array{0:string,1:?string} [overduePolicy, overdueRatePct]
     */
    function loan_overdue_terms(?array $rules): array
    {
        $policy = (string) ($rules['overdueLoanPolicy'] ?? 'keep_on_loan');
        if (!in_array($policy, ['keep_on_loan', 'rollover'], true)) {
            $policy = 'keep_on_loan';
        }
        $rate1 = trim((string) ($rules['loanInterestRateMonth1'] ?? ''));

        return [$policy, $rate1 === '' ? null : money_from_minor(money_rate_to_hundredths($rate1))];
    }
}

if (!function_exists('loan_repayment_period_error')) {
    /**
     * The 422 message for an out-of-range repaymentPeriod, built from the
     * ACTUAL bounds loan_term_bounds_for_principal() computed — so a member
     * refused a term is told the number they were actually held to, and
     * (when a band applied) WHY, rather than a bound they cannot explain.
     * Keeps the original flat wording shape when banding is off/unconfigured.
     */
    function loan_repayment_period_error(array $bounds): string
    {
        $message = 'repaymentPeriod must be between ' . $bounds['min'] . ' and ' . $bounds['max'] . ' months';

        if ($bounds['banded']) {
            $thresholdStr = money_from_minor((int) $bounds['thresholdMinor']);
            $message .= $bounds['appliedBand'] === 'lower'
                ? ' for a loan under ' . $thresholdStr . '.'
                : ' for a loan of ' . $thresholdStr . ' or more.';
        } else {
            $message .= '.';
        }

        return $message;
    }
}

if (!function_exists('loan_guard_calculation_method')) {
    /**
     * Both ENUM values are now implemented (J4): reduced_balance charges
     * interest on the reducing balance, flat_rate on the original principal for
     * the full term. Anything ELSE is still refused outright rather than guessed
     * at — inventing an interest formula invents charges against a real borrower.
     */
    function loan_guard_calculation_method(?array $rules): void
    {
        $method = loan_calculation_method($rules);
        if (!in_array($method, ['reduced_balance', 'flat_rate'], true)) {
            json_error(
                'This group\'s interest calculation method is not supported.',
                501
            );
        }
    }
}

if (!function_exists('loan_calculation_method')) {
    /**
     * The group's interest calculation method, defaulting to reduced_balance.
     * ONE reader for this rule so a loan can never be priced by one method and
     * gate-checked against another.
     */
    function loan_calculation_method(?array $rules): string
    {
        $method = trim((string) ($rules['loanInterestCalculationMethod'] ?? ''));
        return $method === '' ? 'reduced_balance' : $method;
    }
}

if (!function_exists('loan_resolve_rates')) {
    /**
     * Interest rates for a loan: the rates snapshotted on the loan row win (they
     * are the terms the borrower was quoted), then the group's current rules,
     * then the 10/7/5 declining defaults.
     */
    function loan_resolve_rates(array $loan, ?array $rules): array
    {
        $pick = static function (string $loanKey, string $ruleKey, string $default) use ($loan, $rules): string {
            if (isset($loan[$loanKey]) && $loan[$loanKey] !== null && $loan[$loanKey] !== '') {
                return (string) $loan[$loanKey];
            }
            if ($rules !== null && isset($rules[$ruleKey]) && $rules[$ruleKey] !== null && $rules[$ruleKey] !== '') {
                return (string) $rules[$ruleKey];
            }
            return $default;
        };

        return [
            'month1' => $pick('interestRateMonth1', 'loanInterestRateMonth1', LOAN_DEFAULT_RATE_MONTH1),
            'month2' => $pick('interestRateMonth2', 'loanInterestRateMonth2', LOAN_DEFAULT_RATE_MONTH2),
            'month3' => $pick('interestRateMonth3', 'loanInterestRateMonth3', LOAN_DEFAULT_RATE_MONTH3),
        ];
    }
}

if (!function_exists('list_loans')) {
    function list_loans(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        $caller = require_role($groupId, ['member', 'admin', 'senior_admin', 'treasurer']);

        $pdo = getDbConnection();

        // borrowerName is resolved LIVE from members/users, not read from the
        // loans row. That column is a denormalised snapshot written at request
        // time; it drifts the moment a member's name changes, and seeded/imported
        // rows can carry a placeholder — production rows here literally read
        // "Member", so every loan on the admin dashboard showed "Member". The
        // stored value is kept only as a last resort for a borrower whose member
        // and user rows are both gone.
        $sql = 'SELECT l.loanId, l.groupId, l.loanNumber, l.borrowerId, '
            . 'COALESCE(m.fullName, u.fullName, l.borrowerName) AS borrowerName, '
            . 'l.borrowerEmail, '
            . 'l.principalAmount, l.approvedAmount, l.status, l.repaymentPeriod, '
            . 'l.interestRateMonth1, l.interestRateMonth2, l.interestRateMonth3, '
            . 'l.totalInterest, l.totalRepayment, l.monthlyPayment, l.disbursedAmount, l.disbursedAt, '
            . 'l.requestedAt, l.approvedAt, l.rejectedAt, l.rejectionReason, l.purpose, l.loanType, l.targetMonth, '
            . 'l.amountRepaid, l.remainingBalance, l.penaltiesCharged, l.createdAt, l.updatedAt, l.completedAt, '
            /* Last payment actually RECEIVED against this loan. APPROVED only —
               a pending repayment is a claim, not money in the box, and showing
               it as "last paid" would tell an admin a loan is being serviced
               when nothing has cleared. Correlated subqueries rather than a
               JOIN + GROUP BY so the row count cannot change. */
            . '(SELECT MAX(lp.paidAt) FROM loan_payments lp '
            . "  WHERE lp.loanId = l.loanId AND lp.status = 'approved') AS lastPaymentAt, "
            . '(SELECT lp2.amount FROM loan_payments lp2 '
            . "  WHERE lp2.loanId = l.loanId AND lp2.status = 'approved' "
            . '  ORDER BY lp2.paidAt DESC, lp2.paymentId DESC LIMIT 1) AS lastPaymentAmount, '
            /* WHEN THE NEXT INSTALMENT FALLS DUE — the earliest schedule row
               still carrying a balance. The list previously exposed no due date
               at all, so every caller wanting "when is this next payable" had
               either to fetch the schedule per loan or invent a date from
               approvedAt + term. Read from loan_repayment_schedule, which is
               the loan's own promise, so this cannot drift from what the
               repayment screens show. NULL on a settled loan, which is
               correct: nothing is next when nothing is owed. */
            . '(SELECT MIN(s.dueDate) FROM loan_repayment_schedule s '
            . '  WHERE s.loanId = l.loanId AND s.balance > 0) AS nextDueDate, '
            . '(SELECT s2.totalDue - s2.amountPaid FROM loan_repayment_schedule s2 '
            . '  WHERE s2.loanId = l.loanId AND s2.balance > 0 '
            . '  ORDER BY s2.dueDate ASC LIMIT 1) AS nextDueAmount '
            . 'FROM loans l '
            . 'LEFT JOIN members m ON m.groupId = l.groupId AND m.uid = l.borrowerId '
            . 'LEFT JOIN users u ON u.uid = l.borrowerId '
            . 'WHERE l.groupId = :groupId';
        $params = [':groupId' => $groupId];

        // Authorization boundary, not a UI filter: a plain member's query can
        // only ever return their own rows.
        if ($caller['role'] === 'member') {
            $sql .= ' AND l.borrowerId = :uid';
            $params[':uid'] = $caller['uid'];
        }

        $sql .= ' ORDER BY l.requestedAt DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $totalPrincipalMinor = 0;
        $totalOutstandingMinor = 0;
        $totalInterestMinor = 0;
        $activePrincipalMinor = 0;
        // J5: sum of principal for loans that were actually issued (approved,
        // disbursed, completed, or defaulted) — uses the SAME server-computed
        // $principalMinor (approvedAmount ?? principalAmount) as every other
        // total in this loop.
        $issuedPrincipalMinor = 0;
        // J5: outstanding balance across the loans that are still being repaid —
        // the SAME ['approved','disbursed'] set as $activePrincipalMinor below, so
        // "Received" and "Balance" on the member dashboard are two columns of one
        // set of loans and can never be scoped differently.
        $activeBalanceMinor = 0;
        // P3-12: all-in owed today on the still-open loans (schedule + penalty +
        // rollover interest); activeBalance stays the stored schedule balance.
        $activeOwedMinor = 0;
        // A loan whose all-in figure cannot be worked out (set-up fault) is
        // left out of activeOwed, and the summary says so.
        $activeOwedIncomplete = false;
        $owedRules = penalty_fetch_rules($pdo, $groupId);
        // STORY_PLAN S1: admin-only highlight fields (this cycle's borrowing and
        // interest paid of the borrower, top-3 stamps). Never for a plain member.
        $highlights = null;
        if ($caller['role'] !== 'member') {
            require_once __DIR__ . '/../lib/highlights.php';
            $highlights = bn_cycle_member_highlights($pdo, $groupId);
        }
        $todayYmd = (new DateTimeImmutable('today'))->format('Y-m-d');
        foreach ($rows as $i => $row) {
            $owed = repayment_total_owed($pdo, $row, $owedRules);
            $rows[$i]['totalOwed'] = $owed['totalOwed'];
            $rows[$i]['rolloverInterestDue'] = $owed['rolloverInterestDue'];
            $rows[$i]['penaltyDue'] = $owed['penaltyDue'];
            // STORY_PLAN S1: the schedule part of totalOwed, split (null when unknown).
            $rows[$i]['principalDue'] = $owed['principalDue'];
            $rows[$i]['interestDue'] = $owed['interestDue'];
            $rows[$i]['totalOwedError'] = $owed['totalOwedError'];
            // STORY_PLAN S1: an open loan whose earliest unpaid instalment is past its due date.
            $rows[$i]['pastDue'] = in_array((string) $row['status'], ['approved', 'disbursed'], true)
                && !empty($row['nextDueDate']) && substr((string) $row['nextDueDate'], 0, 10) < $todayYmd;
            if ($highlights !== null) {
                $rows[$i]['borrowerHighlights'] = bn_highlight_for($highlights, (string) $row['borrowerId']);
            }
            $principalMinor = money_to_minor(
                trim((string) ($row['approvedAmount'] ?? $row['principalAmount']))
            );
            $totalPrincipalMinor += $principalMinor;
            $totalOutstandingMinor += money_to_minor(trim((string) $row['remainingBalance']));
            // C1c: interest CHARGED on loans actually issued — the same status
            // set as issuedPrincipal below; a pending/rejected loan charges nothing.
            if (in_array((string) $row['status'], ['approved', 'disbursed', 'completed', 'defaulted'], true)) {
                $totalInterestMinor += money_to_minor(trim((string) $row['totalInterest']));
            }
            if (in_array((string) $row['status'], ['approved', 'disbursed'], true)) {
                $activePrincipalMinor += $principalMinor;
                $activeBalanceMinor += money_to_minor(trim((string) $row['remainingBalance']));
                if ($owed['totalOwed'] === null) {
                    $activeOwedIncomplete = true;
                } else {
                    $activeOwedMinor += money_to_minor($owed['totalOwed']);
                }
            }
            if (in_array((string) $row['status'], ['approved', 'disbursed', 'completed', 'defaulted'], true)) {
                $issuedPrincipalMinor += $principalMinor;
            }
        }

        json_response([
            'loans' => $rows,
            'summary' => [
                'totalPrincipal' => money_from_minor($totalPrincipalMinor),
                'totalOutstanding' => money_from_minor($totalOutstandingMinor),
                'totalInterest' => money_from_minor($totalInterestMinor),
                'activePrincipal' => money_from_minor($activePrincipalMinor),
                'activeBalance' => money_from_minor($activeBalanceMinor),
                'activeOwed' => money_from_minor($activeOwedMinor),
                // True when activeOwed skips a loan whose all-in figure is unknown.
                'activeOwedIncomplete' => $activeOwedIncomplete,
                'issuedPrincipal' => money_from_minor($issuedPrincipalMinor),
                // D2: server time the figures were worked out (read-only).
                'asOf' => (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
            ],
        ]);
    }
}

if (!function_exists('get_loan')) {
    function get_loan(): void
    {
        $loanId = (string) ($_GET['loanId'] ?? '');
        if ($loanId === '') {
            json_error('loanId is required.', 422);
        }

        $pdo = getDbConnection();
        $loan = loan_fetch_row($pdo, $loanId);

        $caller = require_role((string) $loan['groupId'], ['member', 'admin', 'senior_admin', 'treasurer']);

        if ($caller['role'] === 'member' && $loan['borrowerId'] !== $caller['uid']) {
            json_error('You do not have permission to perform this action.', 403);
        }

        $scheduleStmt = $pdo->prepare(
            'SELECT scheduleId, loanId, month, dueDate, principalDue, interestDue, totalDue, '
            . 'amountPaid, balance, status, paidAt '
            . 'FROM loan_repayment_schedule WHERE loanId = :loanId ORDER BY month ASC'
        );
        $scheduleStmt->execute([':loanId' => $loanId]);

        // P3-12: all-in owed today (schedule + penalty + rollover interest).
        $owed = repayment_total_owed($pdo, $loan, penalty_fetch_rules($pdo, (string) $loan['groupId']));
        $loan['totalOwed'] = $owed['totalOwed'];
        $loan['rolloverInterestDue'] = $owed['rolloverInterestDue'];
        $loan['penaltyDue'] = $owed['penaltyDue'];
        $loan['totalOwedError'] = $owed['totalOwedError'];

        /* THE PAYMENT LOG — what was actually handed over, and when.
           The schedule says what SHOULD happen; this says what DID. A loan
           detail panel without it can show a balance but never answer "when did
           they last pay, and how much" without leaving the screen.
           Pending rows are included and labelled by their status: not yet money
           in the box, but omitting them invites recording the same payment twice.
           Same shape and ordering as repayments.balance's history, so the two
           surfaces can never tell different stories. */
        $historyStmt = $pdo->prepare(
            'SELECT paymentId, amount, principalPortion, interestPortion, penaltyPortion, '
            . 'status, paidAt, approvedAt, scheduledMonth, paymentMethod '
            . 'FROM loan_payments WHERE loanId = :loanId '
            . "AND status IN ('approved','pending') "
            . 'ORDER BY paidAt DESC, paymentId DESC'
        );
        $historyStmt->execute([':loanId' => $loanId]);

        json_response([
            'loan' => $loan,
            'schedule' => $scheduleStmt->fetchAll(),
            'history' => $historyStmt->fetchAll(),
        ]);
    }
}

if (!function_exists('group_loan_transparency')) {
    /**
     * GET loans.transparency — the group's lending position, visible to EVERY
     * member of that group.
     *
     * WHY THIS IS DELIBERATELY NOT MEMBER-SCOPED, when list_loans() is.
     * A savings club runs on mutual accountability: the money being lent is the
     * members' own, every member carries the risk of a default, and several of
     * this constitution's rules (guarantor liability, forced loans to those who
     * have borrowed least, "list of people who have not paid their loans" in the
     * treasurer's monthly report) only work if members can see who owes what.
     * The owner asked for this explicitly. It REVERSES the narrower posture of
     * member_group_stats() in payments.php, which was written to exclude exactly
     * this — that endpoint is left as it is; this one is the wider view, so the
     * two boundaries stay separately legible rather than one quietly widening.
     *
     * WHAT IT DOES NOT EXPOSE, deliberately: no contact details, no proof-of-
     * payment documents, no collateral or guarantor records, no penalty figures,
     * no per-instalment schedule, and for open loan bookings no purpose and no
     * loanId (owner 2026-12-09: every member sees who has booked how much, for
     * which month). Only what a member needs to judge the group's
     * lending: who borrowed, how much, and how much is still owed. "Still
     * owed" (totalOwed) is the all-in figure (P3-12), one total with no
     * penalty / rollover breakdown.
     *
     * Every figure is summed ROW-WISE in integer minor units — never SQL SUM()
     * on a DECIMAL, never a float.
     */
    function group_loan_transparency(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        // Any member of THIS group. The gate still runs server-side and the
        // groupId is still checked against the caller's membership — "public"
        // here means public to the group, not to the internet.
        require_role($groupId, ['member', 'admin', 'senior_admin', 'treasurer']);

        $pdo = getDbConnection();

        // --- Per-member lending standing. LEFT JOIN so a member who has never
        // borrowed still appears: "borrowed nothing" is information the group
        // needs (it is who the forced-loan rule targets), not a row to hide. ---
        $stmt = $pdo->prepare(
            'SELECT m.uid, COALESCE(m.fullName, u.fullName) AS fullName, '
            . 'l.loanId, l.status, l.approvedAmount, l.principalAmount, '
            . 'l.remainingBalance, l.approvedAt, '
            // DATES_PLAN D1: the same next-instalment date loans.list shows
            // (earliest schedule row still carrying a balance).
            . '(SELECT MIN(s.dueDate) FROM loan_repayment_schedule s '
            . '  WHERE s.loanId = l.loanId AND s.balance > 0) AS nextDueDate '
            . 'FROM members m '
            . 'LEFT JOIN users u ON u.uid = m.uid '
            . 'LEFT JOIN loans l ON l.groupId = m.groupId AND l.borrowerId = m.uid '
            . "  AND l.status IN ('approved', 'disbursed', 'completed') "
            . "WHERE m.groupId = :groupId AND m.status = 'active' "
            . 'ORDER BY m.joinedAt ASC'
        );
        $stmt->execute([':groupId' => $groupId]);

        $byMember = [];
        // P3-12: all-in owed today per open loan, from the same helper loans.list
        // and loans.get use (schedule + unpaid penalty + unpaid rollover).
        $owedRules = penalty_fetch_rules($pdo, $groupId);
        $monthStart = (new DateTimeImmutable('first day of this month'))->setTime(0, 0, 0);
        $approvedThisMonthMinor = 0;
        $approvedThisMonthCount = 0;

        foreach ($stmt->fetchAll() as $row) {
            $uid = (string) $row['uid'];
            if (!isset($byMember[$uid])) {
                $byMember[$uid] = [
                    'uid' => $uid,
                    'fullName' => $row['fullName'] ?? 'Unknown',
                    'borrowedMinor' => 0,
                    'outstandingMinor' => 0,
                    'owedMinor' => 0,
                    'owedError' => null,
                    'activeLoans' => 0,
                    'lastLoanAt' => null,
                    'nextDueOn' => null,
                ];
            }
            if ($row['loanId'] === null) {
                continue; // member with no loans — the LEFT JOIN's empty side
            }

            $principal = $row['approvedAmount'] !== null && $row['approvedAmount'] !== ''
                ? (string) $row['approvedAmount']
                : (string) ($row['principalAmount'] ?? '0.00');
            $principalMinor = money_to_minor(trim($principal));
            $outstandingMinor = money_to_minor(trim((string) ($row['remainingBalance'] ?? '0.00')));

            $byMember[$uid]['borrowedMinor'] += $principalMinor;
            $byMember[$uid]['outstandingMinor'] += $outstandingMinor;
            // Only an open loan owes anything; a completed one owes 0. The
            // active count follows the all-in figure, so a loan still owing
            // rollover interest is never shown as repaid.
            $owedMinor = 0;
            if (in_array((string) $row['status'], ['approved', 'disbursed'], true)) {
                $owed = repayment_total_owed($pdo, $row, $owedRules);
                if ($owed['totalOwed'] === null) {
                    // Set-up fault: all-in unknown. Left out of the sums and
                    // flagged; the stored balance decides whether it is active.
                    $byMember[$uid]['owedError'] = $owed['totalOwedError'];
                    $owedMinor = $outstandingMinor;
                } else {
                    $owedMinor = money_to_minor($owed['totalOwed']);
                    $byMember[$uid]['owedMinor'] += $owedMinor;
                }
            }
            if ($owedMinor > 0) {
                $byMember[$uid]['activeLoans']++;
                // DATES_PLAN D1: earliest next instalment over OPEN loans only
                // (the same test as activeLoans), so a repaid loan never shows a date.
                if (!empty($row['nextDueDate'])) {
                    $due = (new DateTimeImmutable((string) $row['nextDueDate']))->format('Y-m-d');
                    if ($byMember[$uid]['nextDueOn'] === null || $due < $byMember[$uid]['nextDueOn']) {
                        $byMember[$uid]['nextDueOn'] = $due;
                    }
                }
            }
            // DATES_PLAN D1: the most recent approval among this member's loans
            // (approved, disbursed or completed: every one was approved once).
            if (!empty($row['approvedAt'])) {
                $loanAt = new DateTimeImmutable((string) $row['approvedAt']);
                if ($byMember[$uid]['lastLoanAt'] === null || $loanAt > $byMember[$uid]['lastLoanAt']) {
                    $byMember[$uid]['lastLoanAt'] = $loanAt;
                }
            }

            // Approved THIS CALENDAR MONTH — what the group has committed since
            // the month turned, which is the figure a member needs to judge
            // whether there is room for their own request.
            if (!empty($row['approvedAt'])) {
                $approvedAt = new DateTimeImmutable((string) $row['approvedAt']);
                if ($approvedAt >= $monthStart) {
                    $approvedThisMonthMinor += $principalMinor;
                    $approvedThisMonthCount++;
                }
            }
        }

        $members = [];
        $totalBorrowedMinor = 0;
        $totalOutstandingMinor = 0;
        $totalOwedMinor = 0;
        $totalOwedIncomplete = false;
        // STORY_PLAN S1: "TOP BORROWER" (top 3 by totalBorrowed, the figure every
        // member already sees here) and "LATE" (an open loan's earliest unpaid
        // instalment is past due: nextDueOn, also already shown). Nothing new
        // about any member is revealed; no interest or contribution figures.
        require_once __DIR__ . '/../lib/highlights.php';
        $topBorrower = bn_top_three(array_map(static fn (array $m): int => $m['borrowedMinor'], $byMember));
        $todayYmd = (new DateTimeImmutable('today'))->format('Y-m-d');
        foreach ($byMember as $m) {
            $totalBorrowedMinor += $m['borrowedMinor'];
            $totalOutstandingMinor += $m['outstandingMinor'];
            // Known loans only; an unknown one is flagged, never guessed.
            $totalOwedMinor += $m['owedMinor'];
            if ($m['owedError'] !== null) {
                $totalOwedIncomplete = true;
            }
            $members[] = [
                'uid' => $m['uid'],
                'fullName' => $m['fullName'],
                'totalBorrowed' => money_from_minor($m['borrowedMinor']),
                // Stored schedule balance (kept for existing readers).
                'outstanding' => money_from_minor($m['outstandingMinor']),
                // All-in owed today: what a member is shown as "owed". Null when
                // one of their loans cannot be worked out (totalOwedError says why).
                'totalOwed' => $m['owedError'] === null ? money_from_minor($m['owedMinor']) : null,
                'totalOwedError' => $m['owedError'],
                'activeLoans' => $m['activeLoans'],
                // DATES_PLAN D1 (Y-m-d, null when none).
                'lastLoanOn' => $m['lastLoanAt'] === null ? null : $m['lastLoanAt']->format('Y-m-d'),
                'nextDueOn' => $m['nextDueOn'],
                'topBorrower' => isset($topBorrower[$m['uid']]),
                'isLate' => $m['nextDueOn'] !== null && $m['nextDueOn'] < $todayYmd,
            ];
        }

        // Ranked by what is still owed, all in (the stored balance where the
        // all-in figure is unknown) — the group's own risk, largest first.
        $rankMinor = static function (array $m): int {
            return money_to_minor($m['totalOwed'] ?? $m['outstanding']);
        };
        usort($members, static function (array $a, array $b) use ($rankMinor): int {
            return $rankMinor($b) <=> $rankMinor($a);
        });

        /* --- THE POT: what is actually available to lend right now. ---
           money in  = settled contributions + loan repayments received
           money out = principal disbursed
           The difference is cash the group is holding. Penalties are excluded
           on purpose: they are a charge, not capital the members subscribed,
           and treating a fine as lendable money would overstate the pot. */
        $stmt = $pdo->prepare(
            'SELECT amountPaid FROM payments WHERE groupId = :groupId '
            . "AND approvalStatus IN ('approved', 'completed')"
        );
        $stmt->execute([':groupId' => $groupId]);
        $contributedMinor = 0;
        foreach ($stmt->fetchAll() as $row) {
            $contributedMinor += money_to_minor(trim((string) $row['amountPaid']));
        }

        $stmt = $pdo->prepare(
            'SELECT lp.amount FROM loan_payments lp '
            . "WHERE lp.groupId = :groupId AND lp.status = 'approved'"
        );
        $stmt->execute([':groupId' => $groupId]);
        $repaidMinor = 0;
        foreach ($stmt->fetchAll() as $row) {
            $repaidMinor += money_to_minor(trim((string) $row['amount']));
        }

        $stmt = $pdo->prepare(
            'SELECT approvedAmount, principalAmount FROM loans '
            . "WHERE groupId = :groupId AND status IN ('approved', 'disbursed', 'completed')"
        );
        $stmt->execute([':groupId' => $groupId]);
        $disbursedMinor = 0;
        foreach ($stmt->fetchAll() as $row) {
            $amt = $row['approvedAmount'] !== null && $row['approvedAmount'] !== ''
                ? (string) $row['approvedAmount']
                : (string) ($row['principalAmount'] ?? '0.00');
            $disbursedMinor += money_to_minor(trim($amt));
        }

        // Can go negative only if the books are wrong; report it rather than
        // clamping to zero, because a negative pot is a real signal.
        $availableMinor = $contributedMinor + $repaidMinor - $disbursedMinor;

        /* --- LOAN BOOKINGS: requests still waiting (owner 2026-12-09, "all
           members can see other members' loan bookings"), so the group knows
           who has asked for how much and for which month before the meeting.
           Same privacy line as above: name, amount, term, month, when booked.
           NEVER the purpose (it can say "medical" and carry free text), never
           guarantors, never the loanId (the key loans.get takes). Active
           members only, like the list above. --- */
        $bookingRules = loan_fetch_group_rules($pdo, $groupId);
        $stmt = $pdo->prepare(
            'SELECT l.borrowerId, COALESCE(m.fullName, u.fullName, l.borrowerName) AS fullName, '
            . 'l.loanNumber, l.principalAmount, l.repaymentPeriod, l.targetMonth, l.requestedAt '
            . 'FROM loans l '
            . 'JOIN members m ON m.groupId = l.groupId AND m.uid = l.borrowerId '
            . 'LEFT JOIN users u ON u.uid = l.borrowerId '
            . "WHERE l.groupId = :groupId AND l.status = 'pending' AND m.status = 'active' "
            . 'ORDER BY (l.targetMonth IS NULL) ASC, l.targetMonth ASC, l.requestedAt ASC, l.loanNumber ASC'
        );
        $stmt->execute([':groupId' => $groupId]);
        $bookings = [];
        $bookedMinor = 0;
        foreach ($stmt->fetchAll() as $row) {
            $amountMinor = money_to_minor(trim((string) ($row['principalAmount'] ?? '0.00')));
            $bookedMinor += $amountMinor;
            $month = $row['targetMonth'] !== null && $row['targetMonth'] !== '' ? (string) $row['targetMonth'] : null;
            $deadline = $month !== null ? loan_booking_deadline($month, $bookingRules) : null;
            $bookedOn = $row['requestedAt'] !== null ? substr((string) $row['requestedAt'], 0, 10) : null;
            $bookings[] = [
                'uid' => (string) $row['borrowerId'],
                'fullName' => $row['fullName'] ?? 'Unknown',
                'loanNumber' => $row['loanNumber'],
                'amount' => money_from_minor($amountMinor),
                'repaymentPeriod' => (int) $row['repaymentPeriod'],
                'targetMonth' => $month,
                'targetMonthLabel' => $month !== null ? loan_month_label($month) : null,
                'requestedAt' => $row['requestedAt'],
                'deadline' => $deadline,
                // Booked after the group's booking deadline: shown, never refused.
                'late' => $deadline !== null && $bookedOn !== null && $bookedOn > $deadline,
            ];
        }

        // DATES_PLAN D1: when these figures were read (server time, the same
        // format as payments.groupMoney).
        $asOf = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');

        json_response([
            'groupId' => $groupId,
            'asOf' => $asOf,
            'members' => $members,
            'bookings' => $bookings,
            'summary' => [
                'memberCount' => count($members),
                'totalBorrowed' => money_from_minor($totalBorrowedMinor),
                'totalOutstanding' => money_from_minor($totalOutstandingMinor),
                'totalOwed' => money_from_minor($totalOwedMinor),
                'totalOwedIncomplete' => $totalOwedIncomplete,
                'approvedThisMonth' => money_from_minor($approvedThisMonthMinor),
                'approvedThisMonthCount' => $approvedThisMonthCount,
                'contributions' => money_from_minor($contributedMinor),
                'repaymentsReceived' => money_from_minor($repaidMinor),
                'disbursed' => money_from_minor($disbursedMinor),
                'availableToLend' => money_from_minor($availableMinor),
                'bookedCount' => count($bookings),
                'bookedTotal' => money_from_minor($bookedMinor),
                'month' => (new DateTimeImmutable('now'))->format('F Y'),
                'asOf' => $asOf,
            ],
        ]);
    }
}

if (!function_exists('loan_repayment_day')) {
    /**
     * The day of the month loan instalments fall due for this group.
     *
     * FALLS BACK TO THE CONTRIBUTION DAY. A savings group collects on one
     * payday: the Money Masters constitution puts contributions and loan
     * repayments both on the 5th, and treating them as two unrelated settings
     * meant an admin could configure contributions and still leave every loan
     * running to its own approval date. An explicit loanRepaymentDayOfMonth
     * still wins for a group that genuinely separates the two.
     *
     * @param array|null $rules group_rules row
     * @return int|null day 1-31, or null for no shared deadline at all
     */
    function loan_repayment_day(?array $rules): ?int
    {
        $explicit = $rules['loanRepaymentDayOfMonth'] ?? null;
        if ($explicit !== null && $explicit !== '') {
            return (int) $explicit;
        }
        $contribution = $rules['monthlyContributionDayOfMonth'] ?? null;
        if ($contribution !== null && $contribution !== '') {
            return (int) $contribution;
        }
        return null;
    }
}

if (!function_exists('loan_schedule_due_date')) {
    /**
     * When instalment $month falls due.
     *
     * TWO MODES, and which one a group is on decides whether its members share a
     * deadline:
     *
     *   $repaymentDay === null  -> ANCHORED TO THE LOAN. Month N is due N months
     *                              after approval. Every borrower has their own
     *                              private set of dates. This is the behaviour
     *                              every existing loan was written under, so it
     *                              stays the default.
     *
     *   $repaymentDay = 5       -> A GROUP-WIDE DEADLINE. Month N is due on the
     *                              5th of the Nth month after the approval month,
     *                              so the whole group pays on the same day —
     *                              which is what a constitution with a payments
     *                              table (e.g. "loan repayments: 5 Feb, 5 Mar,
     *                              5 Apr…") actually requires.
     *
     * This matters beyond tidiness: the daily late penalty is charged from the
     * due date, so an instalment dated to the borrower's own approval day starts
     * its penalty clock on the wrong day relative to the group's rules.
     *
     * SHORT MONTHS ARE CLAMPED, never rolled forward: day 31 in a 30-day month
     * becomes the 30th. PHP's native '+1 month' would turn 31 Jan into 3 Mar,
     * silently moving a deadline into the following month and giving the
     * borrower two extra days of grace that the rules never granted.
     *
     * @param DateTimeImmutable $anchor      approval moment
     * @param int               $month       1-based instalment number
     * @param int|null          $repaymentDay group's fixed day of month, or null
     */
    function loan_schedule_due_date(
        DateTimeImmutable $anchor,
        int $month,
        ?int $repaymentDay
    ): DateTimeImmutable {
        if ($repaymentDay === null) {
            // Unchanged legacy behaviour, comment preserved from the original:
            // PHP's '+N month' overflows a short month the same way JS
            // setMonth() does, which keeps us bug-compatible with the live
            // implementation for groups that have not set a deadline.
            return $anchor->modify('+' . $month . ' month');
        }

        // Step from the FIRST of the anchor's month so the arithmetic can never
        // overflow before the day is applied.
        $target = $anchor->modify('first day of this month')->modify('+' . $month . ' month');
        $daysInMonth = (int) $target->format('t');
        $day = max(1, min($repaymentDay, $daysInMonth));

        return $target->setDate(
            (int) $target->format('Y'),
            (int) $target->format('n'),
            $day
        )->setTime(0, 0, 0);
    }
}

if (!function_exists('loan_month_label')) {
    /** 'YYYY-MM' -> 'February 2027'. */
    function loan_month_label(string $ym): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m', $ym);

        return $d === false ? $ym : $d->format('F Y');
    }
}

if (!function_exists('loan_booking_deadline')) {
    /**
     * Booking deadline for a loan wanted in month $ym: the group's booking day
     * in the month BEFORE (the rule the members read in "Important dates":
     * "15th of the month before"), clamped to that month's length. Null when
     * the group sets no booking day. SHOWN ONLY, never refused (owner,
     * 2026-12-09: "Show only").
     */
    function loan_booking_deadline(string $ym, ?array $rules): ?string
    {
        $day = $rules['loanBookingDay'] ?? null;
        if ($day === null || $day === '' || (int) $day < 1) {
            return null;
        }
        $month = DateTimeImmutable::createFromFormat('!Y-m', $ym);
        if ($month === false) {
            return null;
        }
        $before = $month->modify('-1 month');
        $d = min((int) $day, (int) $before->format('t'));

        return $before->setDate((int) $before->format('Y'), (int) $before->format('n'), $d)->format('Y-m-d');
    }
}

if (!function_exists('loan_booking_months')) {
    /**
     * The months a member may book a loan for: this month and the next 11,
     * stopping at the cycle's last month when the group's cycle end is set and
     * not already past (an ended cycle with no new end date must not leave the
     * member with nothing to pick). ONE source for both the form's month list
     * (loans.eligibility) and the request gate (loan_validate_target_month).
     *
     * @return list<array{value:string,label:string,deadline:?string,late:bool}>
     */
    function loan_booking_months(?array $rules, ?DateTimeImmutable $now = null): array
    {
        $now = $now ?? new DateTimeImmutable('now');
        $first = $now->modify('first day of this month')->setTime(0, 0, 0);
        $today = $now->format('Y-m-d');

        $lastValue = $first->modify('+11 month')->format('Y-m');
        $end = trim((string) ($rules['cycleDurationEndDate'] ?? ''));
        if ($end !== '') {
            $endMonth = substr($end, 0, 7);
            if (preg_match('/^\d{4}-\d{2}$/', $endMonth) === 1
                && $endMonth >= $first->format('Y-m') && $endMonth < $lastValue) {
                $lastValue = $endMonth;
            }
        }

        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $value = $first->modify('+' . $i . ' month')->format('Y-m');
            if ($value > $lastValue) {
                break;
            }
            $deadline = loan_booking_deadline($value, $rules);
            $months[] = [
                'value' => $value,
                'label' => loan_month_label($value),
                'deadline' => $deadline,
                'late' => $deadline !== null && $today > $deadline,
            ];
        }

        return $months;
    }
}

if (!function_exists('loan_validate_target_month')) {
    /**
     * The month a booking is for, or null when none was given (an older form;
     * the loan then behaves exactly as before). Anything else must be one of
     * loan_booking_months(), or the request is refused.
     */
    function loan_validate_target_month($raw, ?array $rules): ?string
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return null;
        }
        $value = is_string($raw) ? trim($raw) : '';
        $months = loan_booking_months($rules);
        if (!in_array($value, array_column($months, 'value'), true)) {
            json_error('Choose the month you need the money from the list: '
                . $months[0]['label'] . ' to ' . $months[count($months) - 1]['label'] . '.', 422);
        }

        return $value;
    }
}

if (!function_exists('request_loan')) {
    function request_loan(): void
    {
        $body = read_json_body();
        $groupId = (string) ($body['groupId'] ?? '');

        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        $caller = require_role($groupId, ['member', 'admin', 'senior_admin', 'treasurer']);

        $principal = loan_money_input_to_string($body['principalAmount'] ?? '');
        $period = (int) ($body['repaymentPeriod'] ?? 0);
        $purpose = trim((string) ($body['purpose'] ?? ''));
        $loanType = loan_type_or_other($body['loanType'] ?? null);

        try {
            $principalMinor = money_to_minor($principal);
        } catch (InvalidArgumentException $e) {
            json_error('principalAmount must be an amount with at most 2 decimals.', 422);
        }

        if ($principalMinor <= 0) {
            json_error('principalAmount must be greater than zero.', 422);
        }
        if ($purpose === '') {
            json_error('purpose is required.', 422);
        }

        $pdo = getDbConnection();
        $rules = loan_fetch_group_rules($pdo, $groupId);

        // D1: a savings-only club gives no loans; said plainly, before anything else.
        loan_guard_loans_enabled($rules);

        // Fail fast: refuse the request rather than accept a loan we could never
        // price at approval.
        loan_guard_calculation_method($rules);

        // Booking in advance (owner 2026-12-09): the month the member needs the
        // money. Null = not given (older form), the loan behaves as before.
        $targetMonth = loan_validate_target_month($body['targetMonth'] ?? null, $rules);

        // LIMITS_PLAN: this member's own limits (or the group's), the same
        // helper approval and loans.eligibility read.
        $limits = member_loan_limits($pdo, $groupId, (string) $caller['uid'], $rules);
        $maxAmountMinor = $limits['maxAmountMinor'];
        if ($maxAmountMinor !== null && $principalMinor > $maxAmountMinor) {
            json_error('Your limit is ' . loan_format_mwk($maxAmountMinor) . ' per loan.', 422);
        }

        // Amount-banded term bounds — the SAME helper used by force_loan() and
        // loans.eligibility, so this gate, the forced-loan path, and the
        // member's preview can never disagree on the allowed term.
        $termBounds = loan_term_bounds_for_principal($rules, $principalMinor);
        if ($period < $termBounds['min'] || $period > $termBounds['max']) {
            json_error(loan_repayment_period_error($termBounds), 422);
        }

        // Guarantors, if this group requires them. Validated before the loan is
        // written, never after.
        $guarantors = loan_validate_guarantors($rules, $body);

        // Single source of truth shared with loans.eligibility (loan_eligibility_endpoint)
        // — the modal preview and this server-side gate can never disagree.
        $standing = loan_member_standing($pdo, $groupId, (string) $caller['uid']);
        $eligibility = loan_eligibility_check($rules, $standing, $limits);
        if (!$eligibility['eligible']) {
            json_error(implode(' ', $eligibility['reasons']), 409);
        }

        // D2: principal owed (pending requests included) + this loan must fit
        // within the group's multiple of the member's savings.
        loan_guard_savings_multiple($pdo, $rules, $groupId, (string) $caller['uid'], $principalMinor, 'request');

        // Denormalised borrower identity comes from the users table, never from
        // the request body.
        $userStmt = $pdo->prepare('SELECT uid, fullName, email FROM users WHERE uid = :uid LIMIT 1');
        $userStmt->execute([':uid' => $caller['uid']]);
        $user = $userStmt->fetch();
        if ($user === false) {
            json_error('Borrower profile not found.', 404);
        }

        $rates = loan_resolve_rates([], $rules);

        $loanId = bin2hex(random_bytes(16));

        // Human-facing sequence number, per group (LN-0001 restarts in each
        // group). Unique PER GROUP via the uq_loans_group_loanNumber(groupId,
        // loanNumber) index applied to the DB (2026-07-22; the original schema
        // had a GLOBAL unique on loanNumber alone, which collided across groups
        // and 500'd the second group's first loan). A concurrent double-request
        // within one group could still collide on the display number; the
        // loanId PK stays unique regardless.
        $seqStmt = $pdo->prepare('SELECT COUNT(*) AS n FROM loans WHERE groupId = :groupId');
        $seqStmt->execute([':groupId' => $groupId]);
        $loanNumber = 'LN-' . str_pad((string) ((int) $seqStmt->fetch()['n'] + 1), 4, '0', STR_PAD_LEFT);

        $insertStmt = $pdo->prepare(
            'INSERT INTO loans '
            . '(loanId, groupId, loanNumber, borrowerId, borrowerName, borrowerEmail, '
            . 'principalAmount, status, repaymentPeriod, '
            . 'interestRateMonth1, interestRateMonth2, interestRateMonth3, '
            . 'totalInterest, totalRepayment, monthlyPayment, requestedAt, purpose, loanType, targetMonth, '
            . 'collateral, guarantorName, guarantorPhone, guarantorRelationship, '
            . 'guarantor2Name, guarantor2Phone, guarantor2Relationship, '
            . 'amountRepaid, remainingBalance, penaltiesCharged, createdAt, updatedAt) '
            . 'VALUES (:loanId, :groupId, :loanNumber, :borrowerId, :borrowerName, :borrowerEmail, '
            . ":principalAmount, 'pending', :repaymentPeriod, "
            . ':rate1, :rate2, :rate3, '
            . ":totalInterest, :totalRepayment, :monthlyPayment, NOW(), :purpose, :loanType, :targetMonth, "
            . ':collateral, :guarantorName, :guarantorPhone, :guarantorRelationship, '
            . ':guarantor2Name, :guarantor2Phone, :guarantor2Relationship, '
            . ":amountRepaid, :remainingBalance, :penaltiesCharged, NOW(), NOW())"
        );

        // Interest is NOT priced at request time — that happens at approval, as
        // in the live implementation. Zeroed, not guessed.
        $insertStmt->execute([
            ':loanId' => $loanId,
            ':groupId' => $groupId,
            ':loanNumber' => $loanNumber,
            ':borrowerId' => $user['uid'],
            ':borrowerName' => $user['fullName'],
            ':borrowerEmail' => $user['email'],
            ':principalAmount' => money_from_minor($principalMinor),
            ':repaymentPeriod' => $period,
            ':rate1' => $rates['month1'],
            ':rate2' => $rates['month2'],
            ':rate3' => $rates['month3'],
            ':totalInterest' => '0.00',
            ':totalRepayment' => '0.00',
            ':monthlyPayment' => '0.00',
            ':purpose' => $purpose,
            ':loanType' => $loanType,
            ':targetMonth' => $targetMonth,
            ':collateral' => loan_optional_text($body['collateral'] ?? null),
            // From loan_validate_guarantors(), which has already enforced the
            // group's policy and normalised the slots — NOT re-read from the
            // body, or a request could bypass the check by ordering its fields
            // differently.
            ':guarantorName' => $guarantors[0]['name'],
            ':guarantorPhone' => $guarantors[0]['phone'],
            ':guarantorRelationship' => $guarantors[0]['relationship'],
            ':guarantor2Name' => $guarantors[1]['name'],
            ':guarantor2Phone' => $guarantors[1]['phone'],
            ':guarantor2Relationship' => $guarantors[1]['relationship'],
            ':amountRepaid' => '0.00',
            ':remainingBalance' => '0.00',
            ':penaltiesCharged' => '0.00',
        ]);

        json_response(['loan' => loan_fetch_row($pdo, $loanId)], 201);
    }
}

if (!function_exists('loan_guarantor_policy')) {
    /**
     * The group's guarantor policy, resolved and clamped.
     *
     * Read by both the request gate and loans.eligibility, so the member's
     * preview and the server's refusal can never disagree about whether a
     * guarantor is needed.
     *
     * @return array{required:bool, min:int, max:int}
     */
    function loan_guarantor_policy(?array $rules): array
    {
        $required = (int) ($rules['guarantorsRequired'] ?? 0) === 1;
        $min = (int) ($rules['guarantorsMinCount'] ?? 1);
        $max = (int) ($rules['guarantorsMaxCount'] ?? GUARANTOR_HARD_CAP);

        // Clamp to what the table can actually hold, whatever the rules row says.
        $max = max(1, min($max, GUARANTOR_HARD_CAP));
        $min = max(1, min($min, $max));

        return [
            'required' => $required,
            // A group that does not require guarantors has no minimum — that is
            // the owner's rule: "no min or max as it's optional".
            'min' => $required ? $min : 0,
            'max' => $max,
        ];
    }
}

if (!function_exists('loan_validate_guarantors')) {
    /**
     * Read and check the guarantors on a loan request.
     *
     * OWNER'S RULE (2026-08-09): guarantors are OPTIONAL — "not all groups need
     * a guarantor" — so a group that has not opted in imposes no minimum and a
     * request without one is perfectly valid. A group that DOES require them
     * takes at least its configured minimum and at most 2.
     *
     * The cap of 2 is enforced even when guarantors are optional, because the
     * loans table has exactly two slots: accepting a third would silently
     * discard it, which is worse than refusing it.
     *
     * @param array $body the request body
     * @return array{0:array<string,?string>,1:array<string,?string>} the two slots
     */
    function loan_validate_guarantors(?array $rules, array $body): array
    {
        $policy = loan_guarantor_policy($rules);

        $slots = [];
        foreach ([['guarantorName', 'guarantorPhone', 'guarantorRelationship'],
                  ['guarantor2Name', 'guarantor2Phone', 'guarantor2Relationship']] as $keys) {
            [$nameKey, $phoneKey, $relKey] = $keys;
            $name = loan_optional_text($body[$nameKey] ?? null);
            try {
                $phone = bn_phone_normalize($body[$phoneKey] ?? null, BN_PHONE_FIELD_LABELS[$phoneKey]);
            } catch (BnRefusal $e) {
                json_error($e->publicMessage, $e->httpCode);
            }
            $slots[] = [
                'name' => $name,
                'phone' => $phone,
                'relationship' => loan_optional_text($body[$relKey] ?? null),
            ];
        }

        // A guarantor IS a name. Phone and relationship are detail about one.
        $supplied = 0;
        foreach ($slots as $s) {
            if ($s['name'] !== null && $s['name'] !== '') {
                $supplied++;
            }
        }

        if ($policy['required'] && $supplied < $policy['min']) {
            json_error(
                'This group requires ' . $policy['min'] . ' guarantor'
                . ($policy['min'] === 1 ? '' : 's') . ' on a loan request.',
                422
            );
        }
        if ($supplied > $policy['max']) {
            json_error(
                'A loan can have at most ' . $policy['max'] . ' guarantor'
                . ($policy['max'] === 1 ? '' : 's') . '.',
                422
            );
        }

        // A second guarantor without a first would be stored in slot 2 with an
        // empty slot 1, which reads as "no guarantor" everywhere else.
        if (($slots[0]['name'] === null || $slots[0]['name'] === '')
            && $slots[1]['name'] !== null && $slots[1]['name'] !== '') {
            $slots[0] = $slots[1];
            $slots[1] = ['name' => null, 'phone' => null, 'relationship' => null];
        }

        return $slots;
    }
}

if (!function_exists('loan_member_standing')) {
    /**
     * A member's current loan standing within a group: active loans, how much
     * of them remains outstanding, and outstanding contribution
     * arrears/penalties (via member_arrears_penalties_minor(), the same figures
     * payments.obligations shows that member).
     *
     * Used by both request_loan() (the server-side gate) and
     * loan_eligibility_endpoint() (loans.eligibility, the read-only preview) so
     * the two can never disagree.
     */
    function loan_member_standing(PDO $pdo, string $groupId, string $uid): array
    {
        $stmt = $pdo->prepare(
            'SELECT loanId, loanNumber, status, remainingBalance FROM loans '
            . 'WHERE groupId = :groupId AND borrowerId = :uid '
            // A loan only counts against the allowance while money is still owed
            // on it. Status alone over-counts: a balance can reach zero without
            // approve_repayment() running its completion branch (direct
            // settlement, correcting adjustment), and that settled loan then
            // blocked the member from requesting a new one.
            // 'pending' is exempt from the balance test — it has not been priced
            // yet, so its remainingBalance is legitimately 0 while it still
            // occupies the allowance.
            . "AND (status = 'pending' "
            . "     OR (status IN ('approved', 'disbursed') AND remainingBalance > 0)) "
            . 'ORDER BY requestedAt DESC'
        );
        $stmt->execute([':groupId' => $groupId, ':uid' => $uid]);
        $activeLoans = $stmt->fetchAll();

        $totalRemainingMinor = 0;
        foreach ($activeLoans as $loan) {
            $totalRemainingMinor += money_to_minor(trim((string) $loan['remainingBalance']));
        }

        $arrearsPenalties = member_arrears_penalties_minor($groupId, $uid);

        // J6: what this member has actually PAID IN — the other half of their
        // position. Lending is a judgement about exposure relative to what
        // someone has put in, so the two figures belong together and are read
        // in the same pass rather than by a second caller.
        $paidStmt = $pdo->prepare(
            'SELECT amountPaid FROM payments WHERE groupId = :groupId AND uid = :uid '
            . "AND approvalStatus IN ('approved', 'completed')"
        );
        $paidStmt->execute([':groupId' => $groupId, ':uid' => $uid]);
        $contributedMinor = 0;
        foreach ($paidStmt->fetchAll() as $paid) {
            $contributedMinor += money_to_minor(trim((string) $paid['amountPaid']));
        }

        return [
            'activeLoans' => $activeLoans,
            'activeLoanCount' => count($activeLoans),
            'totalRemainingMinor' => $totalRemainingMinor,
            'arrearsMinor' => $arrearsPenalties['arrearsMinor'],
            'penaltiesMinor' => $arrearsPenalties['penaltiesMinor'],
            'contributedMinor' => $contributedMinor,
        ];
    }
}

if (!function_exists('loan_exposure_assessment')) {
    /**
     * J6 — the lending-risk read on a borrower, for an admin about to approve or
     * disburse. Advisory ONLY: it never blocks anything. The blocking gate is
     * loan_eligibility_check(), and conflating the two would let a soft warning
     * silently start refusing loans the group's rules actually permit.
     *
     * debtToContributionPercent = outstanding loan balance / total contributed.
     * Integer percent, computed in minor units — no float, no client maths.
     *
     * A member who has borrowed but contributed NOTHING has no meaningful ratio
     * (the divisor is zero). That is reported as `null` plus its own warning,
     * never as a fabricated 0% or a made-up ceiling — a missing number must not
     * read as a safe one.
     *
     * @param array $standing loan_member_standing() output.
     * @return array{debtToContributionPercent:?int, flagged:bool, warnings:string[]}
     */
    function loan_exposure_assessment(array $standing): array
    {
        $outstandingMinor = (int) $standing['totalRemainingMinor'];
        $contributedMinor = (int) ($standing['contributedMinor'] ?? 0);
        $arrearsMinor = (int) $standing['arrearsMinor'];
        $penaltiesMinor = (int) $standing['penaltiesMinor'];

        $percent = null;
        if ($contributedMinor > 0) {
            $percent = (int) money_div_round_half_up($outstandingMinor * 100, $contributedMinor);
        }

        // The warnings deliberately carry NO money amounts. money_from_minor()
        // returns a bare "40000.00" with no currency, and only the client's
        // formatCurrency() knows how to render money for display — embedding the
        // raw string here put an unformatted number next to a formatted one in
        // the same modal. Every figure referenced below is already shown, fully
        // formatted, in the rows directly above these warnings.
        $warnings = [];
        if ($contributedMinor <= 0 && $outstandingMinor > 0) {
            $warnings[] = 'This member has an outstanding loan balance but has never made a verified contribution.';
        }
        if ($percent !== null && $percent > 200) {
            $warnings[] = 'Outstanding debt is ' . $percent . '% of everything this member has contributed.';
        }
        if ($arrearsMinor > 0) {
            $warnings[] = 'This member has overdue contributions that are still unpaid.';
        }
        if ($penaltiesMinor > 0) {
            $warnings[] = 'This member has outstanding penalties that have not been settled.';
        }

        return [
            'debtToContributionPercent' => $percent,
            'flagged' => !empty($warnings),
            'warnings' => $warnings,
        ];
    }
}

if (!function_exists('loan_eligibility_check')) {
    /**
     * The eligibility verdict for a NEW loan request — the single source of
     * truth enforced server-side by request_loan() AND surfaced read-only by
     * loan_eligibility_endpoint() (loans.eligibility), so a member's preview can
     * never promise something the gate then refuses.
     *
     * NOT applied to force_loan(): a forced loan is an admin override by
     * design (see force_loan()'s docblock) and intentionally bypasses these
     * member-standing gates.
     *
     * @param array|null $rules   group_rules row (or null — group_rules absent
     *                            falls back to LOAN_FALLBACK_MAX_ACTIVE_LOANS
     *                            and no arrears/penalty requirement).
     * @param array      $standing loan_member_standing() output.
     * @param array|null $limits  member_loan_limits() output (LIMITS_PLAN); null =
     *                            the group's rule, as before.
     * @return array{eligible: bool, reasons: string[]}
     */
    function loan_eligibility_check(?array $rules, array $standing, ?array $limits = null): array
    {
        $reasons = [];

        $maxActive = $limits !== null
            ? (int) $limits['maxActive']
            : (int) ($rules['loanRulesMaxActiveLoansByMember'] ?? LOAN_FALLBACK_MAX_ACTIVE_LOANS);
        if ((int) $standing['activeLoanCount'] >= $maxActive) {
            $reasons[] = 'You may have at most ' . $maxActive . ($maxActive === 1 ? ' loan' : ' loans') . ' at once.';
        }

        $requireArrearsCleared = (int) ($rules['requireArrearsClearedBeforeLoan'] ?? 0) === 1;
        if ($requireArrearsCleared && (int) $standing['arrearsMinor'] > 0) {
            $reasons[] = 'Outstanding arrears of '
                . money_from_minor((int) $standing['arrearsMinor']) . ' must be cleared before requesting a loan.';
        }

        $requirePenaltiesCleared = (int) ($rules['requirePenaltiesClearedBeforeLoan'] ?? 0) === 1;
        if ($requirePenaltiesCleared && (int) $standing['penaltiesMinor'] > 0) {
            $reasons[] = 'Outstanding penalties of '
                . money_from_minor((int) $standing['penaltiesMinor']) . ' must be cleared before requesting a loan.';
        }

        return [
            'eligible' => empty($reasons),
            'reasons' => $reasons,
        ];
    }
}

if (!function_exists('loan_eligibility_endpoint')) {
    /**
     * GET loans.eligibility — a member's own loan standing and eligibility
     * verdict, computed via the SAME loan_eligibility_check() request_loan()
     * enforces, so this preview can never promise a loan the gate then refuses.
     *
     * Member-scoped: a caller only ever sees their OWN standing — mirrors how
     * request_loan() derives the requester from the session, never the body.
     */
    function loan_eligibility_endpoint(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        $caller = require_role($groupId, ['member', 'admin', 'senior_admin', 'treasurer']);

        $pdo = getDbConnection();
        $rules = loan_fetch_group_rules($pdo, $groupId);

        // Defaults to the CALLER's own standing. An admin/senior_admin/treasurer
        // reviewing a member's loan standing needs to see THAT member's figures,
        // so an explicit uid is honoured — but ONLY for an admin-equivalent role.
        // A plain member passing someone else's uid is silently ignored (never
        // error-leaked) and simply gets their own standing back.
        $requestedUid = trim((string) ($_GET['uid'] ?? ''));
        $isAdmin = in_array((string) $caller['role'], ['admin', 'senior_admin', 'treasurer'], true);
        $targetUid = ($requestedUid !== '' && $isAdmin) ? $requestedUid : (string) $caller['uid'];

        if ($requestedUid !== '' && $isAdmin) {
            // The uid must be a real member of THIS group — never an arbitrary uid.
            $memberStmt = $pdo->prepare('SELECT uid FROM members WHERE groupId = :groupId AND uid = :uid LIMIT 1');
            $memberStmt->execute([':groupId' => $groupId, ':uid' => $targetUid]);
            if ($memberStmt->fetch() === false) {
                json_error('That member is not in this group.', 404);
            }
        }

        $standing = loan_member_standing($pdo, $groupId, $targetUid);
        // LIMITS_PLAN: the TARGET member's limits (the uid-override for admins).
        $limits = member_loan_limits($pdo, $groupId, $targetUid, $rules);
        $eligibility = loan_eligibility_check($rules, $standing, $limits);

        // P3-12: each loan's all-in owed today, from the same read-safe helper
        // loans.list/get use (null + totalOwedError on a set-up fault).
        $owedRules = penalty_fetch_rules($pdo, $groupId);
        $activeLoans = [];
        foreach ($standing['activeLoans'] as $loan) {
            $owed = repayment_total_owed($pdo, $loan, $owedRules);
            $activeLoans[] = [
                'loanNumber' => $loan['loanNumber'],
                'status' => $loan['status'],
                'remainingBalance' => money_from_minor(money_to_minor(trim((string) $loan['remainingBalance']))),
                'totalOwed' => $owed['totalOwed'],
                'totalOwedError' => $owed['totalOwedError'],
            ];
        }

        $response = [
            'activeLoans' => $activeLoans,
            'activeLoanCount' => $standing['activeLoanCount'],
            'totalRemaining' => money_from_minor((int) $standing['totalRemainingMinor']),
            'arrears' => money_from_minor((int) $standing['arrearsMinor']),
            'penalties' => money_from_minor((int) $standing['penaltiesMinor']),
            'maxActiveLoans' => $limits['maxActive'],
            // J7 — the ceiling on a single request, so a member can see what they
            // may ask for before they ask. NULL when there is no cap: an
            // absent limit is not a limit of zero, and must not render as one.
            // 0.00 is the stored group "no cap" (loan_max_amount_minor()).
            // LIMITS_PLAN: this member's own limit when an admin set one.
            'maxLoanAmount' => $limits['maxAmountMinor'] === null
                ? null
                : money_from_minor((int) $limits['maxAmountMinor']),
            // 'member' = an admin set this member's own limit; 'group' = the group's rule.
            'maxLoanAmountSource' => $limits['maxAmountSource'],
            'maxActiveLoansSource' => $limits['maxActiveSource'],
            'requireArrearsCleared' => (int) ($rules['requireArrearsClearedBeforeLoan'] ?? 0) === 1,
            'requirePenaltiesCleared' => (int) ($rules['requirePenaltiesClearedBeforeLoan'] ?? 0) === 1,
            // The guarantor policy, from the SAME helper the request gate uses,
            // so the form can show the right number of guarantor fields and
            // never let a member fill in a request the server will refuse.
            'guarantors' => loan_guarantor_policy($rules),
            'eligible' => $eligibility['eligible'],
            'reasons' => $eligibility['reasons'],
            // J6 — the borrower's full position, so an admin approving a loan is
            // never looking at the request in isolation. Advisory; the gate above
            // is what actually decides.
            'contributed' => money_from_minor((int) ($standing['contributedMinor'] ?? 0)),
            'exposure' => loan_exposure_assessment($standing),
            // Booking in advance: the months the form offers are exactly the
            // months request_loan() accepts (same helper). Deadlines are shown,
            // never enforced.
            'bookingMonths' => loan_booking_months($rules),
            'bookingDay' => isset($rules['loanBookingDay']) && $rules['loanBookingDay'] !== ''
                ? (int) $rules['loanBookingDay'] : null,
        ];

        // DATES_PLAN D1: what the member can ask for right now = the smaller of
        // the member's limit per loan (null = no cap) and what the group can lend, from the
        // SAME helper as payments.groupMoney (max(0, cash)). Advisory only; it
        // never changes eligible/reasons. A cash figure that cannot be worked
        // out gives null here, never a failed eligibility read.
        $groupCanLendMinor = null;
        try {
            $groupCanLendMinor = max(0, (int) payment_group_cash_position($pdo, $groupId)['cashPositionMinor']);
        } catch (Throwable $e) {
            $groupCanLendMinor = null;
        }
        $askCapMinor = $limits['maxAmountMinor'];
        $response['groupCanLend'] = $groupCanLendMinor === null ? null : money_from_minor($groupCanLendMinor);
        $response['canAskUpTo'] = $groupCanLendMinor === null
            ? null
            : money_from_minor($askCapMinor === null ? $groupCanLendMinor : min($askCapMinor, $groupCanLendMinor));
        $response['asOf'] = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');

        // Optional schedule preview: never let a bad/absent principal or
        // repaymentPeriod 500 — validated the same way request_loan() validates
        // them, just tolerant of absence since this is a read-only preview.
        $principalRaw = $_GET['principal'] ?? null;
        $periodRaw = $_GET['repaymentPeriod'] ?? null;
        if ($principalRaw !== null && $principalRaw !== '' && $periodRaw !== null && $periodRaw !== '') {
            try {
                $previewPrincipalMinor = money_to_minor(trim((string) $principalRaw));
                $previewPeriod = (int) $periodRaw;

                // Same principal cap request_loan() enforces (loans.php
                // ~278-281) — a preview principal can't exceed the group
                // max either. Clamped BEFORE the term bounds below, since the
                // amount band (loan_term_bounds_for_principal()) reads the
                // principal that will actually be requested.
                $previewMaxMinor = $limits['maxAmountMinor'];
                if ($previewMaxMinor !== null && $previewPrincipalMinor > $previewMaxMinor) {
                    $previewPrincipalMinor = $previewMaxMinor;
                }

                // Same amount-banded bounds request_loan()/force_loan()
                // enforce (loan_term_bounds_for_principal()) — clamp the
                // preview into range rather than let an out-of-range
                // repaymentPeriod reach compute_loan_schedule(), which loops
                // 1..$period with no internal cap (money.php:159) — an
                // unbounded period is an unbounded loop/payload. Using the
                // SAME helper as the enforcement gate is what keeps this
                // preview and that gate from ever disagreeing.
                $previewBounds = loan_term_bounds_for_principal($rules, $previewPrincipalMinor);
                $previewMinMonths = $previewBounds['min'];
                $previewMaxMonths = $previewBounds['max'];
                if ($previewPeriod > $previewMaxMonths) {
                    $previewPeriod = $previewMaxMonths;
                } elseif ($previewPeriod > 0 && $previewPeriod < $previewMinMonths) {
                    $previewPeriod = $previewMinMonths;
                }

                if ($previewPrincipalMinor > 0 && $previewPeriod > 0) {
                    loan_guard_calculation_method($rules);
                    $rates = loan_resolve_rates([], $rules);
                    $computed = compute_loan_schedule(
                        money_from_minor($previewPrincipalMinor),
                        $previewPeriod,
                        $rates,
                        loan_calculation_method($rules)
                    );

                    $response['preview'] = [
                        'totalInterest' => $computed['totalInterest'],
                        'totalRepayment' => $computed['totalRepayment'],
                        'monthlyPayment' => $computed['monthlyPayment'],
                        'schedule' => $computed['schedule'],
                    ];
                }
            } catch (InvalidArgumentException $e) {
                // Bad preview input — omit the preview rather than fail the
                // whole eligibility read.
            }
        }

        json_response($response);
    }
}

if (!function_exists('loan_optional_text')) {
    /**
     * An absent/blank optional field is stored as NULL, not as an empty string.
     */
    function loan_optional_text($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}

if (!function_exists('approve_loan')) {
    function approve_loan(): void
    {
        $body = read_json_body();
        $loanId = (string) ($body['loanId'] ?? '');
        if ($loanId === '') {
            json_error('loanId is required.', 422);
        }

        $pdo = getDbConnection();
        $loan = loan_fetch_row($pdo, $loanId);

        // groupId comes from the loan row; a member can never reach this.
        $caller = require_role((string) $loan['groupId'], ['admin', 'senior_admin', 'treasurer']);

        if ($loan['status'] !== 'pending') {
            json_error('Only a pending loan can be approved.', 409);
        }

        // A loan booked for a later month is approved when that month starts
        // (owner 2026-12-09): repayments are dated from approval, so an early
        // approval would start them before the money is handed out.
        $bookedFor = (string) ($loan['targetMonth'] ?? '');
        if ($bookedFor !== '' && $bookedFor > (new DateTimeImmutable('now'))->format('Y-m')) {
            json_error('This loan is booked for ' . loan_month_label($bookedFor)
                . '. It can be approved from 1 ' . loan_month_label($bookedFor) . ', when the money is given out.', 409);
        }

        $approvedRaw = $body['approvedAmount'] ?? null;
        $approved = $approvedRaw === null || $approvedRaw === ''
            ? (string) $loan['principalAmount']
            : loan_money_input_to_string($approvedRaw);

        try {
            $approvedMinor = money_to_minor($approved);
        } catch (InvalidArgumentException $e) {
            json_error('approvedAmount must be an amount with at most 2 decimals.', 422);
        }

        if ($approvedMinor <= 0) {
            json_error('approvedAmount must be greater than zero.', 422);
        }
        if ($approvedMinor > money_to_minor((string) $loan['principalAmount'])) {
            json_error('approvedAmount cannot exceed the requested principal.', 422);
        }

        $rules = loan_fetch_group_rules($pdo, (string) $loan['groupId']);
        loan_guard_calculation_method($rules);

        // LIMITS_PLAN S1 + S2 (new at approval): the BORROWER's limits, never
        // the approver's, with the amount actually being lent. This loan is
        // pending, so loan_member_standing() counts it; it is left out here,
        // or a member allowed 1 loan could never have their own loan approved.
        $borrowerId = (string) $loan['borrowerId'];
        $limits = member_loan_limits($pdo, (string) $loan['groupId'], $borrowerId, $rules);
        if ($limits['maxAmountMinor'] !== null && $approvedMinor > $limits['maxAmountMinor']) {
            json_error("The borrower's limit is " . loan_format_mwk($limits['maxAmountMinor'])
                . ' per loan. Approve a smaller amount or change their limit.', 422);
        }
        $otherActive = 0;
        foreach (loan_member_standing($pdo, (string) $loan['groupId'], $borrowerId)['activeLoans'] as $active) {
            if ((string) $active['loanId'] !== $loanId) {
                $otherActive++;
            }
        }
        if ($otherActive >= $limits['maxActive']) {
            json_error('The borrower may have at most ' . $limits['maxActive']
                . ($limits['maxActive'] === 1 ? ' loan' : ' loans') . ' at once.', 409);
        }

        // D2 re-checked at approval with the amount actually being lent; this
        // loan is excluded from "already owed" and counted once as the new one.
        loan_guard_savings_multiple(
            $pdo,
            $rules,
            (string) $loan['groupId'],
            (string) $loan['borrowerId'],
            $approvedMinor,
            'approve',
            $loanId
        );

        // The group's overdue-loan policy and month-1 rate are fixed onto the
        // loan now (read by the rollover task, P3-12).
        [$overduePolicy, $overdueRatePct] = loan_overdue_terms($rules);

        $period = (int) $loan['repaymentPeriod'];
        $rates = loan_resolve_rates($loan, $rules);

        try {
            $computed = compute_loan_schedule(
                money_from_minor($approvedMinor),
                $period,
                $rates,
                loan_calculation_method($rules)
            );
        } catch (InvalidArgumentException $e) {
            json_error('This loan cannot be priced: ' . $e->getMessage(), 422);
        }

        // Due dates run from approval; disbursement has not happened yet.
        // WHERE they land is decided by loan_schedule_due_date(): a group with
        // loanRepaymentDayOfMonth set gets one shared deadline for every member,
        // otherwise each loan keeps its own approval-anchored dates.
        $anchor = new DateTimeImmutable('now');
        $repaymentDay = loan_repayment_day($rules);

        // The loan row and its schedule are one financial record. An approved
        // loan with no schedule is corrupt — both writes land, or neither does.
        $pdo->beginTransaction();
        try {
            $updateStmt = $pdo->prepare(
                "UPDATE loans SET status = 'approved', approvedAmount = :approvedAmount, "
                . 'approvedBy = :approvedBy, approvedAt = NOW(), totalInterest = :totalInterest, '
                . 'totalRepayment = :totalRepayment, monthlyPayment = :monthlyPayment, '
                . 'remainingBalance = :remainingBalance, '
                . 'overduePolicy = :overduePolicy, overdueRatePct = :overdueRatePct, updatedAt = NOW() '
                . "WHERE loanId = :loanId AND status = 'pending'"
            );
            $updateStmt->execute([
                ':approvedAmount' => money_from_minor($approvedMinor),
                ':approvedBy' => $caller['uid'],
                ':totalInterest' => $computed['totalInterest'],
                ':totalRepayment' => $computed['totalRepayment'],
                ':monthlyPayment' => $computed['monthlyPayment'],
                ':remainingBalance' => $computed['totalRepayment'],
                ':overduePolicy' => $overduePolicy,
                ':overdueRatePct' => $overdueRatePct,
                ':loanId' => $loanId,
            ]);

            // Guards against a concurrent approval that won the race.
            if ($updateStmt->rowCount() !== 1) {
                $pdo->rollBack();
                json_error('Only a pending loan can be approved.', 409);
            }

            // C13: who approved what, in the same transaction as the approval.
            payment_write_audit($pdo, $caller, (string) $loan['groupId'], 'loan-approve:' . bin2hex(random_bytes(16)),
                'loans.approve', 'loan', $loanId, ['status' => 'pending'],
                ['status' => 'approved', 'approvedAmount' => money_from_minor($approvedMinor)]);

            $scheduleStmt = $pdo->prepare(
                'INSERT INTO loan_repayment_schedule '
                . '(loanId, month, dueDate, principalDue, interestDue, totalDue, '
                . 'amountPaid, balance, status) '
                . "VALUES (:loanId, :month, :dueDate, :principalDue, :interestDue, :totalDue, "
                . ":amountPaid, :balance, 'pending')"
            );

            foreach ($computed['schedule'] as $row) {
                $dueDate = loan_schedule_due_date($anchor, (int) $row['month'], $repaymentDay);
                $scheduleStmt->execute([
                    ':loanId' => $loanId,
                    ':month' => (int) $row['month'],
                    ':dueDate' => $dueDate->format('Y-m-d H:i:s'),
                    ':principalDue' => $row['principalDue'],
                    ':interestDue' => $row['interestDue'],
                    ':totalDue' => $row['totalDue'],
                    ':amountPaid' => '0.00',
                    ':balance' => $row['totalDue'],
                ]);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $scheduleSelect = $pdo->prepare(
            'SELECT scheduleId, loanId, month, dueDate, principalDue, interestDue, totalDue, '
            . 'amountPaid, balance, status, paidAt '
            . 'FROM loan_repayment_schedule WHERE loanId = :loanId ORDER BY month ASC'
        );
        $scheduleSelect->execute([':loanId' => $loanId]);

        json_response([
            'loan' => loan_fetch_row($pdo, $loanId),
            'schedule' => $scheduleSelect->fetchAll(),
        ]);
    }
}

if (!function_exists('reject_loan')) {
    function reject_loan(): void
    {
        $body = read_json_body();
        $loanId = (string) ($body['loanId'] ?? '');
        $reason = trim((string) ($body['rejectionReason'] ?? ''));

        if ($loanId === '') {
            json_error('loanId is required.', 422);
        }
        if ($reason === '') {
            json_error('rejectionReason is required.', 422);
        }

        $pdo = getDbConnection();
        $loan = loan_fetch_row($pdo, $loanId);

        $caller = require_role((string) $loan['groupId'], ['admin', 'senior_admin', 'treasurer']);

        if ($loan['status'] !== 'pending') {
            json_error('Only a pending loan can be rejected.', 409);
        }

        // C13: the refusal and its audit row land together, or neither does.
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "UPDATE loans SET status = 'rejected', rejectedBy = :rejectedBy, rejectedAt = NOW(), "
                . 'rejectionReason = :rejectionReason, updatedAt = NOW() '
                . "WHERE loanId = :loanId AND status = 'pending'"
            );
            $stmt->execute([
                ':rejectedBy' => $caller['uid'],
                ':rejectionReason' => $reason,
                ':loanId' => $loanId,
            ]);

            if ($stmt->rowCount() !== 1) {
                $pdo->rollBack();
                json_error('Only a pending loan can be rejected.', 409);
            }

            payment_write_audit($pdo, $caller, (string) $loan['groupId'], 'loan-reject:' . bin2hex(random_bytes(16)),
                'loans.reject', 'loan', $loanId, ['status' => 'pending'],
                ['status' => 'rejected', 'rejectionReason' => $reason]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        json_response(['loan' => loan_fetch_row($pdo, $loanId)]);
    }
}

if (!function_exists('force_loan')) {
    /**
     * Forced loan — an admin/senior_admin/treasurer originates a loan ON BEHALF OF
     * a member who is behind the group's per-cycle borrowing target
     * (group_rules.loanRulesMinCycleLoanAmount).
     *
     * WHY THIS EXISTS: at cycle end each member is refunded the interest THEY
     * personally paid. A member who never borrows pays no interest and so takes
     * almost nothing out of the share-out. The group therefore pushes loans onto
     * under-borrowers so that everyone borrows, pays, and is refunded roughly
     * equally.
     *
     * A forced loan is an ORDINARY loan: same interest engine, same schedule, same
     * repayment obligation. The only difference is who originated it — hence it is
     * created already 'approved', with isForced/forcedBy/forcedReason recorded as
     * the audit trail for a decision the borrower did not make.
     */
    function force_loan(): void
    {
        $body = read_json_body();
        $groupId = (string) ($body['groupId'] ?? '');
        $borrowerId = (string) ($body['borrowerId'] ?? '');
        $forcedReason = trim((string) ($body['forcedReason'] ?? ''));

        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }
        if ($borrowerId === '') {
            json_error('borrowerId is required.', 422);
        }
        if ($forcedReason === '') {
            json_error('forcedReason is required.', 422);
        }

        $caller = require_role($groupId, ['admin', 'senior_admin', 'treasurer']);

        // Self-dealing guard. Forcing a loan creates an interest obligation that
        // converts into a cycle-end payout, so no one may originate one against
        // their own account unilaterally.
        if ($borrowerId === $caller['uid']) {
            json_error('An admin cannot force a loan onto themselves.', 403);
        }

        $principal = loan_money_input_to_string($body['principalAmount'] ?? '');
        $period = (int) ($body['repaymentPeriod'] ?? 0);

        try {
            $principalMinor = money_to_minor($principal);
        } catch (InvalidArgumentException $e) {
            json_error('principalAmount must be an amount with at most 2 decimals.', 422);
        }

        if ($principalMinor <= 0) {
            json_error('principalAmount must be greater than zero.', 422);
        }

        $pdo = getDbConnection();

        // The borrower must be a member of THIS group, and active.
        $memberStmt = $pdo->prepare(
            'SELECT uid, status FROM members WHERE groupId = :groupId AND uid = :uid LIMIT 1'
        );
        $memberStmt->execute([':groupId' => $groupId, ':uid' => $borrowerId]);
        $member = $memberStmt->fetch();

        if ($member === false) {
            json_error('Borrower is not a member of this group.', 404);
        }
        if ($member['status'] !== 'active') {
            json_error('Borrower is not an active member of this group.', 409);
        }

        $rules = loan_fetch_group_rules($pdo, $groupId);
        // D1 applies to forced loans too; D2 (savings multiple) does not.
        loan_guard_loans_enabled($rules);
        loan_guard_calculation_method($rules);

        $maxAmountMinor = loan_max_amount_minor($rules);
        if ($maxAmountMinor !== null && $principalMinor > $maxAmountMinor) {
            json_error('principalAmount exceeds the maximum loan amount for this group.', 422);
        }

        // Amount-banded term bounds — the SAME helper request_loan() and
        // loans.eligibility use, so a forced loan is never held to a
        // different term rule than a self-requested one.
        $termBounds = loan_term_bounds_for_principal($rules, $principalMinor);
        if ($period < $termBounds['min'] || $period > $termBounds['max']) {
            json_error(loan_repayment_period_error($termBounds), 422);
        }

        // loanRulesMaxActiveLoansByMember is deliberately NOT enforced here. That
        // cap governs how much a member may borrow of their own volition; a forced
        // loan is precisely the case where the group overrides the member's own
        // borrowing behaviour, so the cap does not apply.

        // Denormalised borrower identity comes from the users table, never the body.
        $userStmt = $pdo->prepare('SELECT uid, fullName, email FROM users WHERE uid = :uid LIMIT 1');
        $userStmt->execute([':uid' => $borrowerId]);
        $user = $userStmt->fetch();
        if ($user === false) {
            json_error('Borrower profile not found.', 404);
        }

        $rates = loan_resolve_rates([], $rules);

        try {
            $computed = compute_loan_schedule(
                money_from_minor($principalMinor),
                $period,
                $rates,
                loan_calculation_method($rules)
            );
        } catch (InvalidArgumentException $e) {
            json_error('This loan cannot be priced: ' . $e->getMessage(), 422);
        }

        $loanId = bin2hex(random_bytes(16));

        $seqStmt = $pdo->prepare('SELECT COUNT(*) AS n FROM loans WHERE groupId = :groupId');
        $seqStmt->execute([':groupId' => $groupId]);
        $loanNumber = 'LN-' . str_pad((string) ((int) $seqStmt->fetch()['n'] + 1), 4, '0', STR_PAD_LEFT);

        // Due dates run from origination, exactly as approve_loan() anchors them
        // — including the group-wide repayment deadline, via the same helper.
        $anchor = new DateTimeImmutable('now');
        $repaymentDay = loan_repayment_day($rules);

        // The loan row and its schedule are ONE financial record. A forced loan
        // with no schedule is a corrupt record: both land, or neither does.
        $pdo->beginTransaction();
        try {
            $insertStmt = $pdo->prepare(
                'INSERT INTO loans '
                . '(loanId, groupId, loanNumber, borrowerId, borrowerName, borrowerEmail, '
                . 'principalAmount, approvedAmount, status, repaymentPeriod, '
                . 'interestRateMonth1, interestRateMonth2, interestRateMonth3, '
                . 'totalInterest, totalRepayment, monthlyPayment, '
                . 'isForced, forcedBy, forcedReason, '
                . 'requestedAt, approvedBy, approvedAt, purpose, loanType, '
                . 'amountRepaid, remainingBalance, penaltiesCharged, '
                . 'overduePolicy, overdueRatePct, createdAt, updatedAt) '
                . 'VALUES (:loanId, :groupId, :loanNumber, :borrowerId, :borrowerName, :borrowerEmail, '
                . ":principalAmount, :approvedAmount, 'approved', :repaymentPeriod, "
                . ':rate1, :rate2, :rate3, '
                . ':totalInterest, :totalRepayment, :monthlyPayment, '
                . '1, :forcedBy, :forcedReason, '
                . 'NOW(), :approvedBy, NOW(), :purpose, :loanType, '
                . ':amountRepaid, :remainingBalance, :penaltiesCharged, '
                . ':overduePolicy, :overdueRatePct, NOW(), NOW())'
            );
            // Born approved, so it gets the same overdue terms approve_loan() fixes.
            [$overduePolicy, $overdueRatePct] = loan_overdue_terms($rules);
            $insertStmt->execute([
                ':loanId' => $loanId,
                ':groupId' => $groupId,
                ':loanNumber' => $loanNumber,
                ':borrowerId' => $user['uid'],
                ':borrowerName' => $user['fullName'],
                ':borrowerEmail' => $user['email'],
                ':principalAmount' => money_from_minor($principalMinor),
                ':approvedAmount' => money_from_minor($principalMinor),
                ':repaymentPeriod' => $period,
                ':rate1' => $rates['month1'],
                ':rate2' => $rates['month2'],
                ':rate3' => $rates['month3'],
                ':totalInterest' => $computed['totalInterest'],
                ':totalRepayment' => $computed['totalRepayment'],
                ':monthlyPayment' => $computed['monthlyPayment'],
                ':forcedBy' => $caller['uid'],
                ':forcedReason' => $forcedReason,
                ':approvedBy' => $caller['uid'],
                ':purpose' => 'Forced loan: ' . $forcedReason,
                ':loanType' => loan_type_or_other($body['loanType'] ?? null),
                ':amountRepaid' => '0.00',
                ':remainingBalance' => $computed['totalRepayment'],
                ':penaltiesCharged' => '0.00',
                ':overduePolicy' => $overduePolicy,
                ':overdueRatePct' => $overdueRatePct,
            ]);

            $scheduleStmt = $pdo->prepare(
                'INSERT INTO loan_repayment_schedule '
                . '(loanId, month, dueDate, principalDue, interestDue, totalDue, '
                . 'amountPaid, balance, status) '
                . 'VALUES (:loanId, :month, :dueDate, :principalDue, :interestDue, :totalDue, '
                . ":amountPaid, :balance, 'pending')"
            );

            foreach ($computed['schedule'] as $row) {
                $dueDate = loan_schedule_due_date($anchor, (int) $row['month'], $repaymentDay);
                $scheduleStmt->execute([
                    ':loanId' => $loanId,
                    ':month' => (int) $row['month'],
                    ':dueDate' => $dueDate->format('Y-m-d H:i:s'),
                    ':principalDue' => $row['principalDue'],
                    ':interestDue' => $row['interestDue'],
                    ':totalDue' => $row['totalDue'],
                    ':amountPaid' => '0.00',
                    ':balance' => $row['totalDue'],
                ]);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $scheduleSelect = $pdo->prepare(
            'SELECT scheduleId, loanId, month, dueDate, principalDue, interestDue, totalDue, '
            . 'amountPaid, balance, status, paidAt '
            . 'FROM loan_repayment_schedule WHERE loanId = :loanId ORDER BY month ASC'
        );
        $scheduleSelect->execute([':loanId' => $loanId]);

        json_response([
            'loan' => loan_fetch_row($pdo, $loanId),
            'schedule' => $scheduleSelect->fetchAll(),
        ], 201);
    }
}
