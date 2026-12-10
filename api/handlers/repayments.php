<?php
/**
 * Loan repayment endpoints: balance, record, approve, waive.
 *
 * THIS FILE MOVES REAL MONEY. Every currency value is handled as an integer
 * count of minor units via api/lib/money.php. No float ever touches an amount.
 *
 * Authorization is re-checked server-side on every call via require_role()
 * against the members table. A loanId or borrowerId in a request body is never
 * an authorization claim: the groupId used for the gate always comes from the
 * loan ROW, never from the caller.
 *
 * The repayment flow mirrors the existing proof-of-payment approval flow:
 *   record  -> a 'pending' loan_payments row, with the split already computed.
 *              NOTHING in the ledger moves yet.
 *              (C2: an admin role recording for ANOTHER member's loan is
 *              approved at once, in the same transaction - see record_repayment.)
 *   approve -> an admin/treasurer confirms the cash landed; only THEN does the
 *              schedule, the loan and the penalty settlement move, in one
 *              transaction. A payment approved without the ledger moving is a
 *              corrupt record, so it is all-or-nothing.
 */

require_once __DIR__ . '/../lib/http.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/money.php';
require_once __DIR__ . '/../lib/penalty.php';
require_once __DIR__ . '/../lib/rollover.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/payments.php';       // PENALTY_WAIVER_ROLES, penalty_waiver_* (waive_penalty)

// A repayment may be recorded against a loan that is live. A pending loan has no
// schedule to pay into; a completed/rejected/defaulted one is closed.
const REPAYMENT_PAYABLE_STATUSES = ['approved', 'disbursed'];

const REPAYMENT_METHODS = ['cash', 'bank_transfer', 'mobile_money'];

// Admin-equivalent gate. A treasurer takes the cash in person, so they approve.
const REPAYMENT_ADMIN_ROLES = ['admin', 'senior_admin', 'treasurer'];
const REPAYMENT_ANY_MEMBER_ROLES = ['member', 'admin', 'senior_admin', 'treasurer'];

if (!function_exists('repayment_money_input_to_string')) {
    /**
     * Normalise a JSON-decoded money input into a decimal string for
     * money_to_minor(). A JSON float is formatted to 2dp here — that is a parse
     * of a value we were handed, not arithmetic. No float is used to COMPUTE money.
     */
    function repayment_money_input_to_string($value): string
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

if (!function_exists('repayment_fetch_loan')) {
    /**
     * Load a loan row by id, or 404. The groupId on the ROW is the authority for
     * the role check that follows.
     */
    function repayment_fetch_loan(PDO $pdo, string $loanId): array
    {
        $stmt = $pdo->prepare(
            'SELECT loanId, groupId, loanNumber, borrowerId, borrowerName, status, '
            . 'principalAmount, approvedAmount, repaymentPeriod, totalInterest, totalRepayment, '
            . 'monthlyPayment, amountRepaid, remainingBalance, penaltiesCharged, completedAt '
            . 'FROM loans WHERE loanId = :loanId LIMIT 1'
        );
        $stmt->execute([':loanId' => $loanId]);
        $loan = $stmt->fetch();

        if ($loan === false) {
            json_error('Loan not found.', 404);
        }

        return $loan;
    }
}

if (!function_exists('repayment_fetch_schedule')) {
    /**
     * The loan's instalments, oldest first. This ordering IS the allocation order.
     */
    function repayment_fetch_schedule(PDO $pdo, string $loanId): array
    {
        $stmt = $pdo->prepare(
            'SELECT scheduleId, loanId, month, dueDate, principalDue, interestDue, totalDue, '
            . 'amountPaid, balance, status, paidAt '
            . 'FROM loan_repayment_schedule WHERE loanId = :loanId ORDER BY month ASC'
        );
        $stmt->execute([':loanId' => $loanId]);

        return $stmt->fetchAll();
    }
}

if (!function_exists('repayment_penalty_or_501')) {
    /**
     * Run the penalty engine, mapping its refusal to a 501. The engine throws
     * rather than guessing when a group's penalty config cannot be honoured
     * (percentage penalties, or 'fixed' with no daily amount) — a wrong charge
     * against a real member is worse than a failed request.
     */
    function repayment_penalty_or_501(array $loan, ?array $rules, ?string $asOf = null): array
    {
        try {
            return compute_loan_penalty($loan, $rules, $asOf);
        } catch (RuntimeException $e) {
            json_error($e->getMessage(), 501);
        }
    }
}

if (!function_exists('repayment_rollover_or_501')) {
    /**
     * Run the rollover engine (P3-12), mapping its refusal (a rollover loan with
     * no usable rate) to a 501, exactly like repayment_penalty_or_501().
     */
    function repayment_rollover_or_501(PDO $pdo, array $loan, ?string $asOf = null): array
    {
        try {
            return compute_loan_rollover($pdo, $loan, $asOf);
        } catch (RuntimeException $e) {
            json_error($e->getMessage(), 501);
        }
    }
}

if (!function_exists('repayment_penalty_or_refuse')) {
    /**
     * repayment_penalty_or_501() for use INSIDE a transaction: the engine's
     * refusal becomes BnRefusal(<same message>, 501) so the caller rolls back
     * before answering. A database error is never a refusal.
     */
    function repayment_penalty_or_refuse(array $loan, ?array $rules, ?string $asOf = null): array
    {
        try {
            return compute_loan_penalty($loan, $rules, $asOf);
        } catch (PDOException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new BnRefusal($e->getMessage(), 501);
        }
    }
}

if (!function_exists('repayment_rollover_or_refuse')) {
    /** repayment_rollover_or_501() for use inside a transaction (BnRefusal 501). */
    function repayment_rollover_or_refuse(PDO $pdo, array $loan, ?string $asOf = null): array
    {
        try {
            return compute_loan_rollover($pdo, $loan, $asOf);
        } catch (PDOException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new BnRefusal($e->getMessage(), 501);
        }
    }
}

if (!function_exists('repayment_split_instalment')) {
    /**
     * Split an instalment's settled amountPaid back into its interest and
     * principal parts.
     *
     * The schedule stores only an aggregate amountPaid, so the split has to be
     * re-derived. It is derived under the SAME order the allocator applies
     * (interest before principal), which is what keeps the two consistent: money
     * already paid into an instalment is treated as having cleared its interest
     * first.
     *
     * @return array{interestOutstanding:int, principalOutstanding:int}
     */
    function repayment_split_instalment(array $row): array
    {
        $interestDue = money_to_minor(trim((string) $row['interestDue']));
        $principalDue = money_to_minor(trim((string) $row['principalDue']));
        $paid = money_to_minor(trim((string) $row['amountPaid']));

        $interestPaid = min($paid, $interestDue);
        $principalPaid = $paid - $interestPaid;

        return [
            'interestOutstanding' => max(0, $interestDue - $interestPaid),
            'principalOutstanding' => max(0, $principalDue - $principalPaid),
        ];
    }
}

if (!function_exists('repayment_allocate')) {
    /**
     * Split a payment across penalty, interest and principal.
     *
     * ALLOCATION ORDER — 1) PENALTY  2) INTEREST  3) PRINCIPAL.
     *
     * Rationale: penalties and interest are the COST of the debt; principal is
     * the debt itself. If principal were cleared first, the penalty would keep
     * accruing on a loan the member is actively paying down — they would pay and
     * pay and still fall further behind. Cost first, then the debt.
     *
     * Interest and principal are filled instalment by instalment, oldest first:
     * the oldest instalment's interest, then its principal, then the next one's.
     * Paying the oldest instalment down is what eventually clears the overdue
     * balance and stops the daily penalty.
     *
     * ROLLOVER (P3-12): rollover interest owed past the term sits between the
     * penalty and the schedule (penalty, rollover, then interest/principal).
     * It is returned inside 'interest' (it IS interest, and flows into the
     * cycle interest pool) and separately as 'rollover', the part of
     * 'interest' that must NOT be applied to the schedule.
     *
     * @return array{penalty:int, interest:int, principal:int, rollover:int, scheduledMonth:?int}
     *
     * @throws RuntimeException if the portions do not reconcile to the payment.
     */
    function repayment_allocate(
        int $amountMinor,
        int $penaltyOutstandingMinor,
        array $schedule,
        int $rolloverOutstandingMinor = 0
    ): array {
        $remaining = $amountMinor;

        // 1) PENALTY — the cost of being late, settled before anything else.
        $penaltyMinor = min($remaining, max(0, $penaltyOutstandingMinor));
        $remaining -= $penaltyMinor;

        // 1b) ROLLOVER INTEREST — charged on the balance carried past the term.
        $rolloverMinor = min($remaining, max(0, $rolloverOutstandingMinor));
        $remaining -= $rolloverMinor;

        $interestMinor = $rolloverMinor;
        $principalMinor = 0;
        $scheduledMonth = null;

        foreach ($schedule as $row) {
            if ($remaining <= 0) {
                break;
            }

            $outstanding = repayment_split_instalment($row);
            if ($outstanding['interestOutstanding'] === 0 && $outstanding['principalOutstanding'] === 0) {
                continue;
            }

            if ($scheduledMonth === null) {
                $scheduledMonth = (int) $row['month'];
            }

            // 2) INTEREST on this instalment.
            $payInterest = min($remaining, $outstanding['interestOutstanding']);
            $interestMinor += $payInterest;
            $remaining -= $payInterest;

            if ($remaining <= 0) {
                break;
            }

            // 3) PRINCIPAL on this instalment.
            $payPrincipal = min($remaining, $outstanding['principalOutstanding']);
            $principalMinor += $payPrincipal;
            $remaining -= $payPrincipal;
        }

        // The caller has already rejected any payment larger than the outstanding
        // total, so the allocator must always consume the payment in full. A
        // leftover here means the cap and the schedule disagree — that is a
        // corrupt ledger, not something to paper over with a credit balance.
        if ($remaining !== 0) {
            throw new RuntimeException('Repayment allocation did not consume the payment in full.');
        }

        // THE RECONCILIATION ASSERT: the three portions must sum EXACTLY to the
        // amount paid. A payment whose parts do not add up to the whole is a
        // corrupt financial record; refuse to produce it.
        if ($penaltyMinor + $interestMinor + $principalMinor !== $amountMinor
            || $rolloverMinor < 0 || $rolloverMinor > $interestMinor) {
            throw new RuntimeException('Repayment portions do not sum to the amount paid.');
        }

        return [
            'penalty' => $penaltyMinor,
            'interest' => $interestMinor,
            'principal' => $principalMinor,
            'rollover' => $rolloverMinor,
            'scheduledMonth' => $scheduledMonth,
        ];
    }
}

if (!function_exists('repayment_quick_amounts')) {
    /**
     * The preset amounts a borrower can pay, computed SERVER-SIDE.
     *
     * These exist so nobody has to work out what to type. The browser must never
     * derive them: "the next instalment" is penalty + that instalment's
     * outstanding, and getting it wrong hands someone a figure that under- or
     * over-pays what they think they are settling.
     *
     * PENALTY IS INCLUDED IN EVERY OPTION, and that is deliberate.
     * repayment_allocate() applies a payment to penalty FIRST, then interest,
     * then principal. So an option worth exactly one instalment would have its
     * penalty skimmed off the top and would NOT actually clear that instalment.
     * Each preset is therefore what must be paid for the described outcome to
     * genuinely happen.
     *
     * Every figure is capped by the same $totalOutstandingMinor that
     * record_repayment() enforces, so a preset can never be rejected as an
     * overpayment by the very endpoint it was built for.
     *
     * @param array $schedule loan_repayment_schedule rows, month ASC
     * @param int   $penaltyOutstandingMinor live penalty still owed
     * @param int   $rolloverOutstandingMinor live rollover interest still owed
     *              (P3-12). Allocated right after the penalty, so it is added
     *              to every loan preset for the same reason; it is loan
     *              interest, so it sits in the 'loan' part of the breakdown.
     * @return array<int, array{key:string,label:string,description:string,amount:string}>
     */
    function repayment_quick_amounts(
        array $schedule,
        int $penaltyOutstandingMinor,
        int $rolloverOutstandingMinor = 0
    ): array {
        $rolloverOutstandingMinor = max(0, $rolloverOutstandingMinor);
        $today = new DateTimeImmutable('today');

        $scheduleOutstandingMinor = 0;
        $overdueOutstandingMinor = 0;
        $nextInstalmentMinor = 0;
        $nextInstalmentFound = false;
        $nextDueDate = null;
        $lastDueDate = null;
        $overdueCount = 0;

        foreach ($schedule as $row) {
            $split = repayment_split_instalment($row);
            $rowOutstanding = $split['interestOutstanding'] + $split['principalOutstanding'];
            if ($rowOutstanding <= 0) {
                continue;
            }

            $scheduleOutstandingMinor += $rowOutstanding;
            $lastDueDate = $row['dueDate'] ?? $lastDueDate;

            // The earliest unsettled instalment is the "next" one to pay.
            if (!$nextInstalmentFound) {
                $nextInstalmentMinor = $rowOutstanding;
                $nextInstalmentFound = true;
                $nextDueDate = $row['dueDate'] ?? null;
            }

            $due = $row['dueDate'] === null ? null : (string) $row['dueDate'];
            if ($due !== null && $due !== '') {
                try {
                    if (new DateTimeImmutable($due) < $today) {
                        $overdueOutstandingMinor += $rowOutstanding;
                        $overdueCount++;
                    }
                } catch (Exception $e) {
                    // An unparseable due date is not treated as overdue — never
                    // demand money early on the strength of a bad date.
                }
            }
        }

        $totalOutstandingMinor = $penaltyOutstandingMinor + $rolloverOutstandingMinor + $scheduleOutstandingMinor;
        if ($totalOutstandingMinor <= 0) {
            return [];
        }

        $options = [];
        $seen = [];

        $add = static function (
            string $key,
            string $label,
            string $description,
            int $minor,
            ?string $dueDate = null,
            int $penaltyPartMinor = 0
        ) use (&$options, &$seen, $totalOutstandingMinor): void {
            if ($minor <= 0) {
                return;
            }
            $minor = min($minor, $totalOutstandingMinor);
            // Two presets worth the same money are one preset — offering "next
            // instalment" and "pay off in full" as separate buttons for an
            // identical figure just makes the choice look meaningful when it is not.
            if (isset($seen[$minor])) {
                return;
            }
            $seen[$minor] = true;
            /* WHAT THE MONEY IS ACTUALLY FOR.
               A preset labelled "Next instalment — MWK 237,000.01" reads as a
               237,000 instalment. It is really a 0.01 instalment plus 237,000 of
               accrued penalty. The figure was right and the label hid it, which
               is worse than either alone. Sent as components so the UI can
               itemise instead of presenting one opaque total.
               `penalty` is capped at the (possibly clamped) preset so the two
               parts always sum to `amount` exactly. */
            $penaltyShown = min($penaltyPartMinor, $minor);
            $options[] = [
                'key' => $key,
                'label' => $label,
                'description' => $description,
                'amount' => money_from_minor($minor),
                'breakdown' => [
                    'loan' => money_from_minor($minor - $penaltyShown),
                    'penalty' => money_from_minor($penaltyShown),
                ],
                // When this preset is due. Null where the concept does not apply
                // (a penalty is owed now; a full settlement has no single date).
                'dueDate' => $dueDate,
            ];
        };

        if ($penaltyOutstandingMinor > 0) {
            $add(
                'penalty_only',
                'Penalty only',
                'Clears the penalty that has built up, leaving the loan itself unchanged.',
                $penaltyOutstandingMinor,
                null,
                $penaltyOutstandingMinor
            );
        }

        $add(
            'next_instalment',
            'Next instalment',
            $penaltyOutstandingMinor > 0
                ? 'The next instalment plus the outstanding penalty, which is what it takes to actually clear it.'
                : 'The next instalment due on this loan.',
            $penaltyOutstandingMinor + $rolloverOutstandingMinor + $nextInstalmentMinor,
            $nextDueDate,
            $penaltyOutstandingMinor
        );

        $add(
            'overdue',
            'Everything overdue',
            $overdueCount === 1
                ? 'The one instalment already past its due date, plus the penalty.'
                : $overdueCount . ' instalments already past their due date, plus the penalty.',
            $penaltyOutstandingMinor + $rolloverOutstandingMinor + $overdueOutstandingMinor,
            null,
            $penaltyOutstandingMinor
        );

        $add(
            'settle_full',
            'Pay off in full',
            'Settles the loan completely — nothing further would be owed on it. Last instalment would otherwise fall due '
                . ($lastDueDate === null ? 'later' : substr((string) $lastDueDate, 0, 10)) . '.',
            $totalOutstandingMinor,
            null,
            $penaltyOutstandingMinor
        );

        return $options;
    }
}

if (!function_exists('repayment_upcoming_instalments')) {
    /**
     * The instalments still to pay, each with its date and whether it is late.
     *
     * "What do I owe next, and what comes after it" is a question a borrower
     * asks constantly and the app could not previously answer — the form showed
     * one figure and no dates at all.
     *
     * @param array $schedule loan_repayment_schedule rows, month ASC
     * @return array<int, array{month:int,dueDate:?string,amount:string,overdue:bool}>
     */
    function repayment_upcoming_instalments(array $schedule): array
    {
        $today = new DateTimeImmutable('today');
        $out = [];

        foreach ($schedule as $row) {
            $split = repayment_split_instalment($row);
            $outstanding = $split['interestOutstanding'] + $split['principalOutstanding'];
            if ($outstanding <= 0) {
                continue;
            }

            $due = $row['dueDate'] ?? null;
            $overdue = false;
            if ($due !== null && $due !== '') {
                try {
                    $overdue = new DateTimeImmutable((string) $due) < $today;
                } catch (Exception $e) {
                    $overdue = false;
                }
            }

            $out[] = [
                'month' => (int) $row['month'],
                'dueDate' => $due,
                'amount' => money_from_minor($outstanding),
                'overdue' => $overdue,
            ];
        }

        return $out;
    }
}

if (!function_exists('repayment_total_owed')) {
    /**
     * What a loan owes right now, all in: the unpaid schedule (interest +
     * principal) + the live penalty + the live rollover interest (P3-12), as of
     * today. Built from the very helpers record_repayment() caps a payment
     * with, so a screen showing this figure can never offer more or less than
     * the server will accept. A loan not open for repayment owes its stored
     * remainingBalance (unchanged behaviour for those screens).
     *
     * READ PATHS ONLY (loans.list / loans.get / loans.transparency /
     * loans.eligibility). A penalty or rollover set-up fault does NOT fail the
     * whole read: that loan gets totalOwed/penaltyDue/rolloverInterestDue null
     * and totalOwedError, a plain sentence, so screens fall back to the stored
     * balance and say why. Write paths (record/approve/settle) still refuse
     * loudly through repayment_penalty_or_501 / repayment_rollover_or_501.
     *
     * @return array{totalOwed:?string, penaltyDue:?string, rolloverInterestDue:?string, totalOwedError:?string}
     */
    function repayment_total_owed(PDO $pdo, array $loan, ?array $rules): array
    {
        if (!in_array((string) ($loan['status'] ?? ''), REPAYMENT_PAYABLE_STATUSES, true)) {
            return [
                'totalOwed' => money_from_minor(money_to_minor(trim((string) ($loan['remainingBalance'] ?? '0.00')))),
                'penaltyDue' => '0.00',
                'rolloverInterestDue' => '0.00',
                // STORY_PLAN S1: no live schedule split for a loan that is not payable.
                'principalDue' => null,
                'interestDue' => null,
                'totalOwedError' => null,
            ];
        }

        $unknown = static function (string $why): array {
            return [
                'totalOwed' => null,
                'penaltyDue' => null,
                'rolloverInterestDue' => null,
                'principalDue' => null,
                'interestDue' => null,
                'totalOwedError' => $why,
            ];
        };
        try {
            $penaltyMinor = money_to_minor(compute_loan_penalty($loan, $rules)['amountOutstanding']);
        } catch (RuntimeException $e) {
            return $unknown('The group\'s late-payment penalty is not fully set up, so the full amount owed '
                . 'cannot be worked out yet.');
        }
        try {
            $rolloverMinor = money_to_minor(compute_loan_rollover($pdo, $loan)['amountOutstanding']);
        } catch (RuntimeException $e) {
            return $unknown('This loan\'s overdue interest rate is not set up, so the full amount owed '
                . 'cannot be worked out yet.');
        }
        $principalOutMinor = 0;
        $interestOutMinor = 0;
        foreach (repayment_fetch_schedule($pdo, (string) $loan['loanId']) as $row) {
            $split = repayment_split_instalment($row);
            $principalOutMinor += $split['principalOutstanding'];
            $interestOutMinor += $split['interestOutstanding'];
        }
        $scheduleMinor = $principalOutMinor + $interestOutMinor;

        return [
            'totalOwed' => money_from_minor($scheduleMinor + $penaltyMinor + $rolloverMinor),
            'penaltyDue' => money_from_minor($penaltyMinor),
            'rolloverInterestDue' => money_from_minor($rolloverMinor),
            // STORY_PLAN S1: the schedule part of totalOwed, split. principalDue
            // + interestDue + rolloverInterestDue + penaltyDue = totalOwed.
            'principalDue' => money_from_minor($principalOutMinor),
            'interestDue' => money_from_minor($interestOutMinor),
            'totalOwedError' => null,
        ];
    }
}

if (!function_exists('loan_balance')) {
    /**
     * GET repayments.balance — the loan, its schedule, and its LIVE penalty
     * position. The penalty is computed on read, never read from a stored total:
     * it grows every night and there is no cron to grow it with.
     */
    function loan_balance(): void
    {
        $loanId = (string) ($_GET['loanId'] ?? '');
        if ($loanId === '') {
            json_error('loanId is required.', 422);
        }

        $pdo = getDbConnection();
        $loan = repayment_fetch_loan($pdo, $loanId);

        $caller = require_role((string) $loan['groupId'], REPAYMENT_ANY_MEMBER_ROLES);

        // Authorization boundary: a plain member sees only their OWN loan.
        if ($caller['role'] === 'member' && $loan['borrowerId'] !== $caller['uid']) {
            json_error('You do not have permission to perform this action.', 403);
        }

        $rules = penalty_fetch_rules($pdo, (string) $loan['groupId']);
        $penalty = repayment_penalty_or_501($loan, $rules);
        $rollover = repayment_rollover_or_501($pdo, $loan);

        $schedule = repayment_fetch_schedule($pdo, $loanId);

        /* WHAT HAS ACTUALLY BEEN PAID, AND WHEN.
           The record-payment form previously showed only what was still owed —
           an admin taking cash could not see whether the borrower paid last
           month or a year ago, or whether a repayment was already sitting
           unapproved. Every row carries its date so the money has a trace.
           PENDING rows are included and labelled: they are not yet money in the
           box, but hiding them invites a second payment being taken for one
           that is merely awaiting approval. */
        $historyStmt = $pdo->prepare(
            'SELECT paymentId, amount, principalPortion, interestPortion, penaltyPortion, '
            . 'status, paidAt, approvedAt, scheduledMonth, paymentMethod, proofOfPaymentImageUrl '
            . 'FROM loan_payments WHERE loanId = :loanId '
            . "AND status IN ('approved','pending') "
            . 'ORDER BY paidAt DESC, paymentId DESC'
        );
        $historyStmt->execute([':loanId' => $loanId]);
        $history = [];
        foreach ($historyStmt->fetchAll() as $h) {
            $history[] = [
                'paymentId' => $h['paymentId'],
                'amount' => money_from_minor(money_to_minor((string) $h['amount'])),
                'principalPortion' => money_from_minor(money_to_minor((string) ($h['principalPortion'] ?? '0.00'))),
                'interestPortion' => money_from_minor(money_to_minor((string) ($h['interestPortion'] ?? '0.00'))),
                'penaltyPortion' => money_from_minor(money_to_minor((string) ($h['penaltyPortion'] ?? '0.00'))),
                'status' => $h['status'],
                'paidAt' => $h['paidAt'],
                'approvedAt' => $h['approvedAt'],
                'scheduledMonth' => $h['scheduledMonth'] !== null ? (int) $h['scheduledMonth'] : null,
                'paymentMethod' => $h['paymentMethod'],
                'hasProof' => !empty($h['proofOfPaymentImageUrl']),
            ];
        }

        json_response([
            'loan' => $loan,
            'schedule' => $schedule,
            'penalty' => $penalty,
            // Rollover interest past the term (P3-12), derived on read like the
            // penalty. Zero figures for a keep_on_loan loan.
            'rollover' => $rollover,
            'history' => $history,
            // Server-computed preset amounts for the record-payment form, so the
            // borrower picks an outcome ("pay it off") rather than typing a figure.
            'quickAmounts' => repayment_quick_amounts(
                $schedule,
                money_to_minor($penalty['amountOutstanding']),
                money_to_minor($rollover['amountOutstanding'])
            ),
            // Every instalment still to pay, with its date — so a borrower can see
            // not just what is due next but what follows it and when.
            'upcoming' => repayment_upcoming_instalments($schedule),
        ]);
    }
}

if (!function_exists('record_repayment')) {
    /**
     * POST repayments.record — log a repayment with its split already computed.
     *
     * A borrower's own claim is PENDING: nothing in the ledger moves until an
     * admin approves it. An admin role recording for ANOTHER member's loan
     * (cash taken in person) counts at once (C2): the row is inserted approved
     * (approvedBy = the recorder) and the ledger moves in the same
     * transaction. An admin's own repayment waits for a different admin,
     * unless the group has no other active admin (then it counts at once,
     * selfApproved).
     *
     * ONE transaction (S1 rule 5): `groups` FOR UPDATE, then the loan FOR
     * UPDATE and re-read, the pending check, the schedule and the allocation,
     * so two writers cannot both allocate against the same schedule. Double
     * submit guards (S1 rule 4): an optional idempotencyKey, and without one a
     * 409 on the same approved record by the same admin within 120 s unless
     * confirmRepeat is true.
     */
    function record_repayment(): void
    {
        $body = read_json_body();
        $loanId = (string) ($body['loanId'] ?? '');
        if ($loanId === '') {
            json_error('loanId is required.', 422);
        }

        $method = (string) ($body['paymentMethod'] ?? '');
        if (!in_array($method, REPAYMENT_METHODS, true)) {
            json_error('paymentMethod must be one of: cash, bank_transfer, mobile_money.', 422);
        }

        $key = payment_idempotency_key($body);
        $confirmRepeat = ($body['confirmRepeat'] ?? false) === true;

        $pdo = getDbConnection();
        $loan = repayment_fetch_loan($pdo, $loanId);
        $groupId = (string) $loan['groupId'];

        $caller = require_role($groupId, REPAYMENT_ANY_MEMBER_ROLES);

        // A member may only pay THEIR OWN loan. An admin/treasurer may record one
        // against any member's loan — they are the ones taking the cash in person.
        if ($caller['role'] === 'member' && $loan['borrowerId'] !== $caller['uid']) {
            json_error('You do not have permission to perform this action.', 403);
        }

        // With an idempotencyKey the status is checked AFTER the key claim: a
        // keyed repayment that completed the loan must replay, not 409.
        if ($key === null && !in_array((string) $loan['status'], REPAYMENT_PAYABLE_STATUSES, true)) {
            json_error('This loan is not open for repayment.', 409);
        }

        try {
            $amountMinor = money_to_minor(repayment_money_input_to_string($body['amount'] ?? ''));
        } catch (InvalidArgumentException $e) {
            json_error('amount must be an amount with at most 2 decimals.', 422);
        }

        if ($amountMinor <= 0) {
            json_error('amount must be greater than zero.', 422);
        }

        $proofUrl = $body['proofOfPaymentImageUrl'] ?? null;
        $proofUrl = is_string($proofUrl) && trim($proofUrl) !== '' ? trim($proofUrl) : null;
        $notes = $body['notes'] ?? null;
        $notes = is_string($notes) && trim($notes) !== '' ? trim($notes) : null;

        $envelope = null;
        $replayed = false;
        $pdo->beginTransaction();
        try {
            $lockStmt = $pdo->prepare('SELECT groupId FROM `groups` WHERE groupId = :groupId FOR UPDATE');
            $lockStmt->execute([':groupId' => $groupId]);

            // Re-read the loan under its lock: everything below is priced on it.
            $loanStmt = $pdo->prepare(
                'SELECT loanId, groupId, loanNumber, borrowerId, borrowerName, status, '
                . 'principalAmount, approvedAmount, repaymentPeriod, totalInterest, totalRepayment, '
                . 'monthlyPayment, amountRepaid, remainingBalance, penaltiesCharged, completedAt '
                . 'FROM loans WHERE loanId = :loanId LIMIT 1 FOR UPDATE'
            );
            $loanStmt->execute([':loanId' => $loanId]);
            $loan = $loanStmt->fetch();
            if ($loan === false) {
                throw new BnRefusal('Loan not found.', 404);
            }

            $claim = null;
            if ($key !== null) {
                $payloadHash = hash('sha256', json_encode([
                    'loanId' => $loanId,
                    'amount' => money_from_minor($amountMinor),
                    'paymentMethod' => $method,
                ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
                $claim = payment_idempotency_claim($pdo, $caller, $groupId, 'repayments.record', $key, $payloadHash);
                if ($claim['replay'] !== null) {
                    $envelope = $claim['replay'];
                    $envelope['replayed'] = true;
                    $replayed = true;
                }
            }

            if (!$replayed) {
                if (!in_array((string) $loan['status'], REPAYMENT_PAYABLE_STATUSES, true)) {
                    throw new BnRefusal('This loan is not open for repayment.', 409);
                }

                // Only ONE pending repayment at a time per loan. The split stored on
                // a pending payment is computed against the CURRENT schedule; a
                // second one would be split against a schedule the first is about
                // to change, and the two would double-allocate the same interest.
                $pendingStmt = $pdo->prepare(
                    "SELECT COUNT(*) AS n FROM loan_payments WHERE loanId = :loanId AND status = 'pending'"
                );
                $pendingStmt->execute([':loanId' => $loanId]);
                if ((int) $pendingStmt->fetch()['n'] > 0) {
                    throw new BnRefusal(
                        'A repayment on this loan is already awaiting approval; it must be approved first.',
                        409
                    );
                }

                $rules = penalty_fetch_rules($pdo, $groupId);
                $penalty = repayment_penalty_or_refuse($loan, $rules);
                $penaltyOutstandingMinor = money_to_minor($penalty['amountOutstanding']);
                $rollover = repayment_rollover_or_refuse($pdo, $loan);
                $rolloverOutstandingMinor = money_to_minor($rollover['amountOutstanding']);

                $schedule = repayment_fetch_schedule($pdo, $loanId);

                // The cap is derived from the very rows the payment is allocated
                // against, so the allocator can never be handed more than it can place.
                $scheduleOutstandingMinor = 0;
                foreach ($schedule as $row) {
                    $split = repayment_split_instalment($row);
                    $scheduleOutstandingMinor += $split['interestOutstanding'] + $split['principalOutstanding'];
                }

                $totalOutstandingMinor = $penaltyOutstandingMinor + $rolloverOutstandingMinor + $scheduleOutstandingMinor;

                if ($totalOutstandingMinor <= 0) {
                    throw new BnRefusal('This loan has nothing outstanding to repay.', 409);
                }

                // An overpayment is REJECTED, never silently credited: this system
                // has no concept of a credit balance.
                if ($amountMinor > $totalOutstandingMinor) {
                    throw new BnRefusal('Payment exceeds the outstanding balance.', 422);
                }

                $split = repayment_allocate($amountMinor, $penaltyOutstandingMinor, $schedule, $rolloverOutstandingMinor);

                // DOES THIS RECORD COUNT AT ONCE? Only an admin role's, and only
                // for another member's loan, or their own when nobody else
                // could approve it (Q2 + owner 2026-12-08).
                $own = (string) $loan['borrowerId'] === (string) $caller['uid'];
                $approveNow = in_array((string) $caller['role'], REPAYMENT_ADMIN_ROLES, true)
                    && (!$own || !payment_other_admin_exists($pdo, $groupId, (string) $caller['uid']));
                $selfApproved = $approveNow && $own;

                if ($approveNow && $key === null && !$confirmRepeat
                    && payment_recent_entry_exists($pdo, $groupId, (string) $caller['uid'], 'repayment.entry',
                        'loanId', $loanId, $amountMinor)) {
                    throw new BnRefusal(
                        'The same repayment was recorded on this loan less than 2 minutes ago. '
                        . 'Confirm to record it again.',
                        409
                    );
                }

                $paymentId = bin2hex(random_bytes(16));

                // Denormalised payer identity comes from the loan row, not the body.
                // An approved row is written BEFORE the ledger moves: the rollover
                // read in repayment_apply_approved nets this row's own portion.
                $insert = $pdo->prepare(
                    'INSERT INTO loan_payments '
                    . '(paymentId, loanId, groupId, uid, userName, amount, principalPortion, '
                    . 'interestPortion, rolloverInterestPortion, penaltyPortion, scheduledAmount, scheduledMonth, status, '
                    . 'approvedBy, approvedAt, '
                    . 'proofOfPaymentImageUrl, proofOfPaymentUploadedAt, paidAt, createdAt, '
                    . 'paymentMethod, notes) '
                    . 'VALUES (:paymentId, :loanId, :groupId, :uid, :userName, :amount, :principalPortion, '
                    . ':interestPortion, :rolloverInterestPortion, :penaltyPortion, :scheduledAmount, :scheduledMonth, '
                    . ':status, :approvedBy, ' . ($approveNow ? 'NOW()' : 'NULL') . ', '
                    . ':proofUrl, :proofUploadedAt, NOW(), NOW(), :paymentMethod, :notes)'
                );
                $insert->execute([
                    ':paymentId' => $paymentId,
                    ':loanId' => $loanId,
                    ':groupId' => $groupId,
                    ':uid' => $loan['borrowerId'],
                    ':userName' => $loan['borrowerName'],
                    ':amount' => money_from_minor($amountMinor),
                    ':principalPortion' => money_from_minor($split['principal']),
                    ':interestPortion' => money_from_minor($split['interest']),
                    ':rolloverInterestPortion' => money_from_minor($split['rollover']),
                    ':penaltyPortion' => money_from_minor($split['penalty']),
                    ':scheduledAmount' => (string) $loan['monthlyPayment'],
                    ':scheduledMonth' => $split['scheduledMonth'] ?? 0,
                    ':status' => $approveNow ? 'approved' : 'pending',
                    ':approvedBy' => $approveNow ? (string) $caller['uid'] : null,
                    ':proofUrl' => $proofUrl,
                    ':proofUploadedAt' => $proofUrl === null ? null : date('Y-m-d H:i:s'),
                    ':paymentMethod' => $method,
                    ':notes' => $notes,
                ]);

                if ($approveNow) {
                    repayment_apply_approved(
                        $pdo,
                        $loan,
                        $split['penalty'],
                        $split['interest'],
                        $split['principal'],
                        $split['penalty'] > 0 ? $penalty : null,
                        (string) $caller['uid'],
                        $split['rollover'],
                        $paymentId
                    );
                }

                $paymentStmt = $pdo->prepare('SELECT * FROM loan_payments WHERE paymentId = :paymentId LIMIT 1');
                $paymentStmt->execute([':paymentId' => $paymentId]);
                $paymentRow = $paymentStmt->fetch();

                if ($approveNow) {
                    repayment_write_entry($pdo, $caller, $paymentRow, (string) $caller['uid'], $selfApproved);
                }

                $envelope = [
                    'payment' => $paymentRow,
                    // S1 rule 7: from the row's real status.
                    'awaitingApproval' => (string) $paymentRow['status'] === 'pending',
                    'selfApproved' => $selfApproved,
                    'allocation' => [
                        'penaltyPortion' => money_from_minor($split['penalty']),
                        'interestPortion' => money_from_minor($split['interest']),
                        // The part of interestPortion that is rollover interest (P3-12).
                        'rolloverInterestPortion' => money_from_minor($split['rollover']),
                        'principalPortion' => money_from_minor($split['principal']),
                        'amount' => money_from_minor($amountMinor),
                    ],
                    'penalty' => $penalty,
                    'rollover' => $rollover,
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

if (!function_exists('repayment_write_entry')) {
    /**
     * S1 rule 6 for a repayment: the ONE audit "entry" row an approval writes
     * (a record that counts at once, or repayments.approve). The target a
     * later reversal (C2b) uses; loanId is kept for the 120 s repeat guard.
     */
    function repayment_write_entry(
        PDO $pdo,
        array $caller,
        array $paymentRow,
        ?string $recordedBy,
        bool $selfApproved
    ): string {
        return payment_write_entry($pdo, $caller, (string) $paymentRow['groupId'], 'repayment.entry', 'loan_payment',
            (string) $paymentRow['paymentId'], null, [
                'added' => money_from_minor(money_to_minor(trim((string) $paymentRow['amount']))),
                'penaltySettled' => money_from_minor(money_to_minor(trim((string) $paymentRow['penaltyPortion']))),
                'recordedBy' => $recordedBy,
                'approvedBy' => (string) $caller['uid'],
                'paidAt' => $paymentRow['paidAt'] ?? null,
                'selfApproved' => $selfApproved,
                'uid' => (string) $paymentRow['uid'],
                'loanId' => (string) $paymentRow['loanId'],
            ]);
    }
}

if (!function_exists('repayment_apply_approved')) {
    /**
     * Move the ledger for ONE approved repayment: interest + principal across the
     * schedule (oldest first), the loan totals/status, and the settled penalty.
     *
     * Shared by repayments.approve and the cycle settle's exit-payout offset (D3),
     * so a repayment moves the ledger the same way whoever records it.
     *
     * The CALLER owns the transaction and has already written the approved
     * loan_payments row. Never answers the client: any inconsistency throws, and
     * the caller's transaction rolls the whole thing back.
     *
     * @param array      $loan    loans row (repayment_fetch_loan() columns), read
     *                            before this payment was applied
     * @param array|null $penalty compute_loan_penalty() figures; needed when
     *                            $penaltyMinor > 0 (recorded on the settlement)
     * @param int        $rolloverMinor the part of $interestMinor that is
     *                            rollover interest (P3-12). It was never part of
     *                            the schedule or totalRepayment, so it is not
     *                            applied to them; it is a fact on the payment row
     *                            (loan_payments.rolloverInterestPortion) only.
     * @return array{remainingBalanceMinor:int, completed:bool}
     *
     * @throws RuntimeException when the payment cannot be applied in full.
     */
    function repayment_apply_approved(
        PDO $pdo,
        array $loan,
        int $penaltyMinor,
        int $interestMinor,
        int $principalMinor,
        ?array $penalty,
        string $approvedByUid,
        int $rolloverMinor = 0,
        ?string $loanPaymentId = null
    ): array {
        if ($rolloverMinor < 0 || $rolloverMinor > $interestMinor) {
            throw new RuntimeException('Rollover interest portion is not part of the interest paid.');
        }

        // Only interest and principal repay the LOAN. The penalty is a separate
        // charge that was never part of totalRepayment, so it must not reduce the
        // outstanding balance — it is recorded against penaltiesCharged instead.
        // Rollover interest likewise sits outside the schedule.
        $ledgerMinor = ($interestMinor - $rolloverMinor) + $principalMinor;

        // Apply interest + principal across the schedule, oldest first — the
        // same order the split was computed in.
        $remaining = $ledgerMinor;
        $updateRow = $pdo->prepare(
            'UPDATE loan_repayment_schedule '
            . 'SET amountPaid = :amountPaid, balance = :balance, status = :status, paidAt = :paidAt '
            . 'WHERE scheduleId = :scheduleId'
        );

        $now = new DateTimeImmutable('now');

        foreach (repayment_fetch_schedule($pdo, (string) $loan['loanId']) as $row) {
            if ($remaining <= 0) {
                break;
            }

            $totalDue = money_to_minor(trim((string) $row['totalDue']));
            $paid = money_to_minor(trim((string) $row['amountPaid']));
            $balance = $totalDue - $paid;

            if ($balance <= 0) {
                continue;
            }

            $apply = min($remaining, $balance);
            $remaining -= $apply;

            $newPaid = $paid + $apply;
            $newBalance = $totalDue - $newPaid;

            // Cleared, else overdue once its due date has passed, else pending.
            if ($newBalance <= 0) {
                $status = 'paid';
            } else {
                $due = new DateTimeImmutable((string) $row['dueDate']);
                $status = $due < $now ? 'overdue' : 'pending';
            }

            $updateRow->execute([
                ':amountPaid' => money_from_minor($newPaid),
                ':balance' => money_from_minor($newBalance),
                ':status' => $status,
                ':paidAt' => $newBalance <= 0 ? $now->format('Y-m-d H:i:s') : $row['paidAt'],
                ':scheduleId' => $row['scheduleId'],
            ]);
        }

        if ($remaining !== 0) {
            throw new RuntimeException('Approved payment could not be applied to the schedule in full.');
        }

        // The loan totals. amountRepaid tracks money repaid AGAINST THE LOAN
        // (interest + principal); the penalty is tracked separately in
        // penaltiesCharged. This keeps the invariant
        //   remainingBalance == SUM(schedule.balance)
        // true — crediting the penalty against amountRepaid would forgive
        // principal equal to the penalty paid, and undercharge the borrower.
        $totalRepaymentMinor = money_to_minor(trim((string) $loan['totalRepayment']));
        $amountRepaidMinor = money_to_minor(trim((string) $loan['amountRepaid'])) + $ledgerMinor;
        $penaltiesChargedMinor = money_to_minor(trim((string) $loan['penaltiesCharged'])) + $penaltyMinor;

        $remainingBalanceMinor = $totalRepaymentMinor - $amountRepaidMinor;
        if ($remainingBalanceMinor < 0) {
            throw new RuntimeException('Approving this payment would overpay the loan.');
        }

        $completed = $remainingBalanceMinor === 0;

        // P3-12: a loan still owing rollover interest is not settled. Read after
        // the schedule update above and with this payment's row already approved
        // by the caller (same connection, same transaction), so it nets this
        // payment's own rollover portion.
        if ($completed) {
            $rollover = compute_loan_rollover($pdo, $loan);
            if (money_to_minor($rollover['amountOutstanding']) > 0) {
                $completed = false;
            }
        }

        // Fully bound — the completion state is passed as a parameter, never
        // spliced into the SQL text.
        $loanUpdate = $pdo->prepare(
            'UPDATE loans SET amountRepaid = :amountRepaid, remainingBalance = :remainingBalance, '
            . 'penaltiesCharged = :penaltiesCharged, status = :status, '
            . 'completedAt = :completedAt, updatedAt = NOW() '
            . 'WHERE loanId = :loanId'
        );
        $loanUpdate->execute([
            ':amountRepaid' => money_from_minor($amountRepaidMinor),
            ':remainingBalance' => money_from_minor($remainingBalanceMinor),
            ':penaltiesCharged' => money_from_minor($penaltiesChargedMinor),
            ':status' => $completed ? 'completed' : (string) $loan['status'],
            ':completedAt' => $completed
                ? $now->format('Y-m-d H:i:s')
                : $loan['completedAt'],
            ':loanId' => $loan['loanId'],
        ]);

        // A settled penalty is a FACT — it has stopped accruing, so it is the
        // one part of the penalty that gets persisted. The engine's own
        // figures are recorded so the charge can be audited later.
        if ($penaltyMinor > 0 && $penalty !== null) {
            $accruedMinor = money_to_minor($penalty['amountAccrued']);
            $outstandingMinor = money_to_minor($penalty['amountOutstanding']);

            $settlement = $pdo->prepare(
                'INSERT INTO penalty_settlements '
                . '(groupId, uid, loanId, paymentId, accruedFrom, accruedTo, daysCharged, '
                . 'dailyAmount, amountAccrued, amountPaid, amountWaived, status, settledBy, '
                . 'settledAt, createdAt, loanPaymentId) '
                // paymentId is NULL: that column is an FK to payments (contributions),
                // not loan_payments. A loan penalty settlement is keyed by loanId;
                // it lines up with this repayment by loanId + settledAt/settledBy.
                // Readers rely on this: the accounting summary counts only
                // paymentId-scoped rows as extra cash (a loan penalty is already
                // inside loan_payments.amount).
                . 'VALUES (:groupId, :uid, :loanId, NULL, :accruedFrom, :accruedTo, '
                . ':daysCharged, :dailyAmount, :amountAccrued, :amountPaid, :amountWaived, '
                . ':status, :settledBy, NOW(), NOW(), :loanPaymentId)'
            );
            $settlement->execute([
                ':groupId' => $loan['groupId'],
                ':uid' => $loan['borrowerId'],
                ':loanId' => $loan['loanId'],
                ':accruedFrom' => $penalty['firstChargeableDay'],
                ':accruedTo' => $penalty['asOf'],
                ':daysCharged' => $penalty['daysCharged'],
                ':dailyAmount' => $penalty['dailyAmount'],
                ':amountAccrued' => $penalty['amountAccrued'],
                ':amountPaid' => money_from_minor($penaltyMinor),
                ':amountWaived' => '0.00',
                // 'partial' when the payment clears only part of what is
                // outstanding — the remainder keeps accruing and is not lost.
                ':status' => $penaltyMinor >= $outstandingMinor ? 'paid' : 'partial',
                ':settledBy' => $approvedByUid,
                // S1 item 12: the repayment this fee was paid through (a reversal undoes it).
                ':loanPaymentId' => $loanPaymentId,
            ]);
        }

        return ['remainingBalanceMinor' => $remainingBalanceMinor, 'completed' => $completed];
    }
}

if (!function_exists('approve_repayment')) {
    /**
     * POST repayments.approve — an admin/treasurer confirms the cash landed.
     *
     * This is where the ledger actually moves: the schedule, the loan totals and
     * the penalty settlement all update inside ONE transaction. Any failure rolls
     * the whole thing back — an approved payment whose ledger did not move is a
     * corrupt record, and a member would have paid for nothing.
     */
    function approve_repayment(): void
    {
        $body = read_json_body();
        $paymentId = (string) ($body['paymentId'] ?? '');
        if ($paymentId === '') {
            json_error('paymentId is required.', 422);
        }

        $pdo = getDbConnection();

        $paymentStmt = $pdo->prepare(
            'SELECT paymentId, loanId, groupId, uid, amount, principalPortion, interestPortion, '
            . 'rolloverInterestPortion, penaltyPortion, status FROM loan_payments '
            . 'WHERE paymentId = :paymentId LIMIT 1'
        );
        $paymentStmt->execute([':paymentId' => $paymentId]);
        $payment = $paymentStmt->fetch();

        if ($payment === false) {
            json_error('Payment not found.', 404);
        }

        $loan = repayment_fetch_loan($pdo, (string) $payment['loanId']);

        // groupId comes from the loan row. A member can never reach this.
        $caller = require_role((string) $loan['groupId'], REPAYMENT_ADMIN_ROLES);

        if ((string) $payment['status'] !== 'pending') {
            json_error('Only a pending payment can be approved.', 409);
        }

        // Q2 (owner 2026-12-07): the borrower cannot approve their own
        // repayment while another active admin exists. In a one-admin group
        // nobody else could, so it is allowed and flagged selfApproved.
        $selfApproved = false;
        if ((string) $loan['borrowerId'] === (string) $caller['uid']) {
            if (payment_other_admin_exists($pdo, (string) $loan['groupId'], (string) $caller['uid'])) {
                json_error('Another admin must approve your own payment.', 403);
            }
            $selfApproved = true;
        }

        $amountMinor = money_to_minor(trim((string) $payment['amount']));
        $penaltyMinor = money_to_minor(trim((string) $payment['penaltyPortion']));
        $interestMinor = money_to_minor(trim((string) $payment['interestPortion']));
        $principalMinor = money_to_minor(trim((string) $payment['principalPortion']));
        // NULL on rows recorded before P3-12 = no rollover interest in them.
        $rolloverMinor = money_to_minor(trim((string) ($payment['rolloverInterestPortion'] ?? '0.00')));

        // Re-assert the reconciliation at the point the money actually moves. A
        // stored payment whose parts do not sum to its whole never gets applied.
        if ($penaltyMinor + $interestMinor + $principalMinor !== $amountMinor) {
            throw new RuntimeException('Stored payment portions do not sum to the amount paid.');
        }

        $rules = penalty_fetch_rules($pdo, (string) $loan['groupId']);
        $penalty = $penaltyMinor > 0 ? repayment_penalty_or_501($loan, $rules) : null;

        $pdo->beginTransaction();
        try {
            $claim = $pdo->prepare(
                "UPDATE loan_payments SET status = 'approved', approvedBy = :approvedBy, "
                . 'approvedAt = NOW() '
                . "WHERE paymentId = :paymentId AND status = 'pending'"
            );
            $claim->execute([
                ':approvedBy' => $caller['uid'],
                ':paymentId' => $paymentId,
            ]);

            // Guards a concurrent double-approval: only one caller can win the
            // row, and the loser applies nothing.
            if ($claim->rowCount() !== 1) {
                $pdo->rollBack();
                json_error('Only a pending payment can be approved.', 409);
            }

            repayment_apply_approved(
                $pdo,
                $loan,
                $penaltyMinor,
                $interestMinor,
                $principalMinor,
                $penalty,
                (string) $caller['uid'],
                $rolloverMinor,
                $paymentId
            );

            // S1 rule 6: the entry row. A pending repayment is the borrower's
            // own claim (an admin's record for another counts at once).
            $rowStmt = $pdo->prepare('SELECT * FROM loan_payments WHERE paymentId = :paymentId LIMIT 1');
            $rowStmt->execute([':paymentId' => $paymentId]);
            repayment_write_entry($pdo, $caller, $rowStmt->fetch(), (string) $payment['uid'], $selfApproved);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $updatedLoan = repayment_fetch_loan($pdo, (string) $loan['loanId']);

        json_response([
            'loan' => $updatedLoan,
            'schedule' => repayment_fetch_schedule($pdo, (string) $loan['loanId']),
            'selfApproved' => $selfApproved,
        ]);
    }
}

if (!function_exists('repayment_reverse_core_in_tx')) {
    /**
     * C2b (S1 item 11): reverse ONE counted loan repayment. Runs ONLY inside an open transaction whose
     * owner holds the group's `groups` row FOR UPDATE; locks the loan, then the repayment row. Never
     * commits, never answers (every refusal is a BnRefusal, nothing written).
     *
     * Only the LATEST approved repayment of the loan, only with nothing pending on it. The row becomes
     * 'reversed' (every reader counts status = 'approved' only). Interest + principal (rollover is not
     * on the schedule) are taken back off the schedule newest instalment first; amountRepaid and
     * penaltiesCharged go back; a completed loan reopens; remainingBalance = SUM(schedule.balance) is
     * asserted. A late fee paid with it is undone (money_reversal_penalty_undo).
     *
     * @throws BnRefusal
     */
    function repayment_reverse_core_in_tx(
        PDO $pdo,
        array $caller,
        string $groupId,
        string $paymentId,
        string $reason,
        ?string $batchLogId = null
    ): array {
        if (!in_array((string) $caller['role'], MONEY_REVERSE_ROLES, true)) {
            throw new BnRefusal('Only the chair or the treasurer can reverse an entry.', 403);
        }

        $stmt = $pdo->prepare('SELECT loanId FROM loan_payments WHERE paymentId = :p AND groupId = :g LIMIT 1');
        $stmt->execute([':p' => $paymentId, ':g' => $groupId]);
        $loanId = $stmt->fetchColumn();
        if ($loanId === false) {
            throw new BnRefusal('Payment not found.', 404);
        }

        $stmt = $pdo->prepare(
            'SELECT loanId, groupId, loanNumber, borrowerId, borrowerName, status, principalAmount, approvedAmount, '
            . 'repaymentPeriod, totalInterest, totalRepayment, monthlyPayment, amountRepaid, remainingBalance, '
            . 'penaltiesCharged, completedAt, disbursedAt FROM loans WHERE loanId = :l LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([':l' => (string) $loanId]);
        $loan = $stmt->fetch();
        if ($loan === false || (string) $loan['groupId'] !== $groupId) {
            throw new BnRefusal('Loan not found.', 404);
        }

        $stmt = $pdo->prepare('SELECT * FROM loan_payments WHERE paymentId = :p LIMIT 1 FOR UPDATE');
        $stmt->execute([':p' => $paymentId]);
        $lp = $stmt->fetch();
        $status = (string) $lp['status'];
        if ($status === 'reversed') {
            throw new BnRefusal('This entry has already been reversed.', 409);
        }
        if ($status !== 'approved') {
            throw new BnRefusal(
                $status === 'pending'
                    ? 'This repayment is awaiting approval; approve or reject it instead.'
                    : 'Only a counted repayment can be reversed.',
                409
            );
        }

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM loan_payments WHERE loanId = :l AND status = 'pending'");
        $stmt->execute([':l' => (string) $loanId]);
        if ((int) $stmt->fetchColumn() > 0) {
            throw new BnRefusal(
                'A repayment on this loan is awaiting approval; approve or reject it first, then reverse.',
                409
            );
        }

        // Latest only: no other approved repayment counted after it (same second: created after it).
        $myAt = (string) ($lp['approvedAt'] ?? $lp['paidAt']);
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM loan_payments WHERE loanId = :l AND status = 'approved' AND paymentId <> :p "
            . 'AND (COALESCE(approvedAt, paidAt) > :at OR (COALESCE(approvedAt, paidAt) = :at2 AND createdAt >= :created))'
        );
        $stmt->execute([':l' => (string) $loanId, ':p' => $paymentId, ':at' => $myAt, ':at2' => $myAt,
            ':created' => (string) $lp['createdAt']]);
        if ((int) $stmt->fetchColumn() > 0) {
            throw new BnRefusal(
                'Only the latest repayment on a loan can be reversed; reverse the later one first.',
                409
            );
        }

        $stmt = $pdo->prepare(
            'SELECT logId, changesAfterJson FROM audit_logs WHERE groupId = :g AND action = \'repayment.entry\' '
            . "AND entityType = 'loan_payment' AND entityId = :p ORDER BY timestamp DESC LIMIT 1"
        );
        $stmt->execute([':g' => $groupId, ':p' => $paymentId]);
        $entry = $stmt->fetch();
        if ($entry === false) {
            throw new BnRefusal(
                'This repayment was counted before reversals existed, so it cannot be reversed here.',
                409
            );
        }
        $after = json_decode((string) $entry['changesAfterJson'], true);
        $after = is_array($after) ? $after : [];
        $borrower = (string) $lp['uid'];

        $selfReversed = money_reversal_self_check($pdo, $caller, $groupId,
            [$borrower, $after['recordedBy'] ?? null, $after['approvedBy'] ?? null, $lp['approvedBy'] ?? null]);

        $amountMinor = money_to_minor(trim((string) $lp['amount']));
        $penaltyMinor = money_to_minor(trim((string) $lp['penaltyPortion']));
        $interestMinor = money_to_minor(trim((string) $lp['interestPortion']));
        $principalMinor = money_to_minor(trim((string) $lp['principalPortion']));
        $rolloverMinor = money_to_minor(trim((string) ($lp['rolloverInterestPortion'] ?? '0.00')));
        if ($penaltyMinor + $interestMinor + $principalMinor !== $amountMinor
            || $rolloverMinor < 0 || $rolloverMinor > $interestMinor) {
            throw new RuntimeException('Stored payment portions do not sum to the amount paid.');
        }

        $settlement = null;
        if ($penaltyMinor > 0) {
            $s = $pdo->prepare(
                "SELECT * FROM penalty_settlements WHERE loanPaymentId = :p AND status IN ('paid', 'partial') "
                . 'ORDER BY settlementId DESC LIMIT 1 FOR UPDATE'
            );
            $s->execute([':p' => $paymentId]);
            $settlement = $s->fetch();
            if ($settlement === false) {
                throw new BnRefusal(
                    "This repayment's late fee was settled before it was linked to the repayment, "
                    . 'so it cannot be reversed here.',
                    409
                );
            }
            if (money_to_minor(trim((string) $settlement['amountPaid'])) !== $penaltyMinor) {
                throw new RuntimeException('Linked late fee does not match the repayment penalty portion.');
            }
        }
        money_reversal_window_check($pdo, $groupId, $borrower,
            [(string) $lp['paidAt'], $settlement === null ? (string) $lp['paidAt'] : (string) $settlement['settledAt']]);

        $claim = $pdo->prepare(
            "UPDATE loan_payments SET status = 'reversed' WHERE paymentId = :p AND status = 'approved'"
        );
        $claim->execute([':p' => $paymentId]);
        if ($claim->rowCount() !== 1) {
            throw new BnRefusal('This entry has already been reversed.', 409);
        }

        // Unwind interest + principal, newest instalment first (apply filled oldest first).
        $ledgerMinor = ($interestMinor - $rolloverMinor) + $principalMinor;
        $remaining = $ledgerMinor;
        $now = new DateTimeImmutable('now');
        $updateRow = $pdo->prepare(
            'UPDATE loan_repayment_schedule SET amountPaid = :amountPaid, balance = :balance, status = :status, '
            . 'paidAt = :paidAt WHERE scheduleId = :scheduleId'
        );
        foreach (array_reverse(repayment_fetch_schedule($pdo, (string) $loanId)) as $row) {
            if ($remaining <= 0) {
                break;
            }
            $totalDue = money_to_minor(trim((string) $row['totalDue']));
            $paid = money_to_minor(trim((string) $row['amountPaid']));
            if ($paid <= 0) {
                continue;
            }
            $take = min($remaining, $paid);
            $remaining -= $take;
            $newPaid = $paid - $take;
            $newBalance = $totalDue - $newPaid;
            if ($newBalance <= 0) {
                $rowStatus = 'paid';
            } else {
                $rowStatus = new DateTimeImmutable((string) $row['dueDate']) < $now ? 'overdue' : 'pending';
            }
            $updateRow->execute([
                ':amountPaid' => money_from_minor($newPaid),
                ':balance' => money_from_minor($newBalance),
                ':status' => $rowStatus,
                ':paidAt' => $newBalance <= 0 ? $row['paidAt'] : null,
                ':scheduleId' => $row['scheduleId'],
            ]);
        }
        if ($remaining !== 0) {
            throw new RuntimeException('Reversed repayment could not be taken back off the schedule in full.');
        }

        $oldRepaidMinor = money_to_minor(trim((string) $loan['amountRepaid']));
        $amountRepaidMinor = $oldRepaidMinor - $ledgerMinor;
        $penaltiesChargedMinor = money_to_minor(trim((string) $loan['penaltiesCharged'])) - $penaltyMinor;
        if ($amountRepaidMinor < 0 || $penaltiesChargedMinor < 0) {
            throw new RuntimeException('Reversal would make the loan totals negative.');
        }
        $remainingBalanceMinor = money_to_minor(trim((string) $loan['totalRepayment'])) - $amountRepaidMinor;

        $reopen = (string) $loan['status'] === 'completed';
        $loanUpdate = $pdo->prepare(
            'UPDATE loans SET amountRepaid = :amountRepaid, remainingBalance = :remainingBalance, '
            . 'penaltiesCharged = :penaltiesCharged, status = :status, completedAt = :completedAt, updatedAt = NOW() '
            . 'WHERE loanId = :loanId AND amountRepaid = :old'
        );
        $loanUpdate->execute([
            ':amountRepaid' => money_from_minor($amountRepaidMinor),
            ':remainingBalance' => money_from_minor($remainingBalanceMinor),
            ':penaltiesCharged' => money_from_minor($penaltiesChargedMinor),
            ':status' => $reopen ? ($loan['disbursedAt'] !== null ? 'disbursed' : 'approved') : (string) $loan['status'],
            ':completedAt' => $reopen ? null : $loan['completedAt'],
            ':loanId' => (string) $loanId,
            ':old' => money_from_minor($oldRepaidMinor),
        ]);
        if ($loanUpdate->rowCount() !== 1) {
            throw new BnRefusal('This loan changed while it was being reversed; reload and try again.', 409);
        }

        // The invariant every repayment keeps: what the loan says it is owed = what its schedule owes.
        $scheduleMinor = 0;
        foreach (repayment_fetch_schedule($pdo, (string) $loanId) as $row) {
            $scheduleMinor += money_to_minor(trim((string) $row['balance']));
        }
        if ($scheduleMinor !== $remainingBalanceMinor) {
            throw new RuntimeException('remainingBalance does not equal the schedule balance after the reversal.');
        }

        $penaltyBefore = $settlement === null ? null : money_reversal_penalty_undo($pdo, $settlement);

        $reversalId = money_reversal_record($pdo, $caller, [
            'groupId' => $groupId,
            'kind' => 'repayment',
            'paymentId' => null,
            'loanPaymentId' => $paymentId,
            'entryLogId' => (string) $entry['logId'],
            'uid' => $borrower,
            'amount' => money_from_minor($amountMinor),
            'penaltyAmount' => money_from_minor($penaltyMinor),
            'reason' => $reason,
            'batchLogId' => $batchLogId,
            'before' => [
                'loanId' => (string) $loanId,
                'amountRepaid' => (string) $loan['amountRepaid'],
                'remainingBalance' => (string) $loan['remainingBalance'],
                'penaltiesCharged' => (string) $loan['penaltiesCharged'],
                'status' => (string) $loan['status'],
                'completedAt' => $loan['completedAt'],
                'lateFee' => $penaltyBefore,
                'selfReversed' => $selfReversed,
            ],
        ]);

        return [
            'reversalId' => $reversalId,
            'kind' => 'repayment',
            'paymentId' => $paymentId,
            'loanId' => (string) $loanId,
            'uid' => $borrower,
            'amount' => money_from_minor($amountMinor),
            'penaltyAmount' => money_from_minor($penaltyMinor),
            'paidAt' => $lp['paidAt'],
            'selfReversed' => $selfReversed,
            'entryLogId' => (string) $entry['logId'],
            'reopened' => $reopen,
        ];
    }
}

if (!function_exists('reverse_repayment')) {
    /**
     * POST repayments.reverse {paymentId, reason, preview?} - chair / treasurer only. preview runs every
     * check and write, then rolls back (reason not needed).
     */
    function reverse_repayment(): void
    {
        $body = read_json_body();
        $paymentId = (string) ($body['paymentId'] ?? '');
        if ($paymentId === '') {
            json_error('paymentId is required.', 422);
        }
        $preview = ($body['preview'] ?? false) === true;

        $pdo = getDbConnection();
        $stmt = $pdo->prepare('SELECT groupId FROM loan_payments WHERE paymentId = :p LIMIT 1');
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
            fn () => repayment_reverse_core_in_tx($pdo, $caller, $groupId, $paymentId, $reason));
        if ($preview) {
            $result['reversalId'] = null;
        }

        json_response([
            'preview' => $preview,
            'reversal' => $result,
            'loan' => $preview ? null : repayment_fetch_loan($pdo, (string) $result['loanId']),
        ]);
    }
}

if (!function_exists('reject_repayment')) {
    /**
     * POST repayments.reject — an admin/treasurer declines a pending repayment
     * claim (e.g. the receipt didn't match). Enabled by migration 008, which
     * added the 'rejected' status value + the rejectedBy/rejectedAt/rejectionReason
     * audit trio to loan_payments (the payments and loans tables already had them).
     *
     * NO LEDGER MOVEMENT: a pending payment was never applied to the schedule or
     * the loan totals, so rejecting it only latches the row. The groupId is taken
     * from the loan, never from the body, and the caller's role is re-checked
     * there — a member can never reach this.
     */
    function reject_repayment(): void
    {
        $body = read_json_body();
        $paymentId = (string) ($body['paymentId'] ?? '');
        $reason = trim((string) ($body['rejectionReason'] ?? ''));

        if ($paymentId === '') {
            json_error('paymentId is required.', 422);
        }

        $pdo = getDbConnection();

        $paymentStmt = $pdo->prepare(
            'SELECT paymentId, loanId, status FROM loan_payments WHERE paymentId = :paymentId LIMIT 1'
        );
        $paymentStmt->execute([':paymentId' => $paymentId]);
        $payment = $paymentStmt->fetch();

        if ($payment === false) {
            json_error('Payment not found.', 404);
        }

        $loan = repayment_fetch_loan($pdo, (string) $payment['loanId']);
        $caller = require_role((string) $loan['groupId'], REPAYMENT_ADMIN_ROLES);

        if ((string) $payment['status'] !== 'pending') {
            json_error('Only a pending payment can be rejected.', 409);
        }

        // Latch to rejected, guarded so a concurrent approve/reject can't both
        // win the row — the loser gets the 409 and changes nothing.
        $claim = $pdo->prepare(
            "UPDATE loan_payments SET status = 'rejected', rejectedBy = :rejectedBy, "
            . 'rejectedAt = NOW(), rejectionReason = :reason '
            . "WHERE paymentId = :paymentId AND status = 'pending'"
        );
        $claim->execute([
            ':rejectedBy' => $caller['uid'],
            ':reason' => $reason === '' ? null : $reason,
            ':paymentId' => $paymentId,
        ]);

        if ($claim->rowCount() !== 1) {
            json_error('Only a pending payment can be rejected.', 409);
        }

        $selectStmt = $pdo->prepare(
            'SELECT paymentId, loanId, groupId, uid, userName, amount, status, '
            . 'rejectedBy, rejectedAt, rejectionReason FROM loan_payments WHERE paymentId = :paymentId LIMIT 1'
        );
        $selectStmt->execute([':paymentId' => $paymentId]);

        json_response($selectStmt->fetch());
    }
}

if (!function_exists('pending_repayments')) {
    /**
     * GET repayments.pending — every PENDING repayment across the group's
     * loans, for the admin review queue. Ordered newest first.
     */
    function pending_repayments(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        require_role($groupId, REPAYMENT_ADMIN_ROLES);

        $pdo = getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT lp.paymentId, lp.loanId, lp.groupId, lp.uid, lp.userName, lp.amount, '
            . 'lp.principalPortion, lp.interestPortion, lp.penaltyPortion, lp.scheduledMonth, '
            . 'lp.scheduledAmount, lp.status, lp.proofOfPaymentImageUrl, lp.proofOfPaymentUploadedAt, '
            . 'lp.paidAt, lp.createdAt, lp.paymentMethod, lp.notes, l.loanNumber '
            . 'FROM loan_payments lp '
            . 'JOIN loans l ON l.loanId = lp.loanId '
            . "WHERE l.groupId = :groupId AND lp.status = 'pending' "
            . 'ORDER BY lp.createdAt DESC'
        );
        $stmt->execute([':groupId' => $groupId]);

        json_response(['payments' => $stmt->fetchAll()]);
    }
}

if (!function_exists('my_repayments')) {
    /**
     * GET repayments.mine — the CALLER's OWN loan repayments across all their
     * loans in a group, every status, for the member loan-payments page to
     * render both the pending queue and the history from one call.
     *
     * The uid filter is the SERVER-resolved caller uid from require_role() —
     * never from the query string — so a member can only ever see their own
     * rows.
     */
    function my_repayments(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        $caller = require_role($groupId, REPAYMENT_ANY_MEMBER_ROLES);

        $pdo = getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT lp.paymentId, lp.loanId, lp.groupId, lp.uid, lp.userName, lp.amount, '
            . 'lp.principalPortion, lp.interestPortion, lp.penaltyPortion, lp.scheduledMonth, '
            . 'lp.scheduledAmount, lp.status, lp.proofOfPaymentImageUrl, lp.proofOfPaymentUploadedAt, '
            . 'lp.paidAt, lp.createdAt, lp.paymentMethod, lp.notes, lp.approvedAt, lp.rejectedAt, '
            . 'lp.rejectionReason, l.loanNumber '
            . 'FROM loan_payments lp '
            . 'JOIN loans l ON l.loanId = lp.loanId '
            . 'WHERE l.groupId = :groupId AND lp.uid = :uid '
            . 'ORDER BY lp.createdAt DESC'
        );
        $stmt->execute([':groupId' => $groupId, ':uid' => $caller['uid']]);

        json_response(['payments' => $stmt->fetchAll()]);
    }
}

if (!function_exists('waive_penalty')) {
    /**
     * POST repayments.waive — forgive the outstanding penalty on a loan.
     *
     * Any admin role (PENALTY_WAIVER_ROLES, owner 2026-12-11), the whole
     * outstanding fee or a part (`amount`), always with a reason, and one
     * Activity line per waiver.
     *
     * A penalty is never silently zeroed. A waiver is a recorded decision with an
     * author and a reason, written to penalty_settlements — which is also what
     * stops the waived days from being charged again on the next read.
     */
    function waive_penalty(): void
    {
        $body = read_json_body();
        $loanId = (string) ($body['loanId'] ?? '');

        if ($loanId === '') {
            json_error('loanId is required.', 422);
        }

        $pdo = getDbConnection();
        $loan = repayment_fetch_loan($pdo, $loanId);
        $groupId = (string) $loan['groupId'];

        $caller = require_role($groupId, PENALTY_WAIVER_ROLES);

        $rules = penalty_fetch_rules($pdo, $groupId);

        $pdo->beginTransaction();
        try {
            // The group lock every penalty settlement takes; the loan is re-read and its fee worked out under it,
            // so two waivers at once can never forgive more than is owed.
            $lockStmt = $pdo->prepare('SELECT groupId FROM `groups` WHERE groupId = :groupId FOR UPDATE');
            $lockStmt->execute([':groupId' => $groupId]);
            $loan = repayment_fetch_loan($pdo, $loanId);
            $selfWaived = penalty_waiver_self_or_refuse($pdo, $caller, $groupId, (string) $loan['borrowerId']);

            // A repayment still waiting for approval may already carry part of this fee; approving it later
            // would then collect a fee that was also waived. Settle that repayment first.
            $pendingFee = $pdo->prepare(
                "SELECT COUNT(*) FROM loan_payments WHERE loanId = :loanId AND status = 'pending' AND penaltyPortion > 0"
            );
            $pendingFee->execute([':loanId' => $loanId]);
            if ((int) $pendingFee->fetchColumn() > 0) {
                throw new BnRefusal(
                    'A repayment on this loan that includes the late fee is waiting for approval. Approve or reject it first.',
                    409
                );
            }

            $penalty = repayment_penalty_or_refuse($loan, $rules);
            $outstandingMinor = money_to_minor($penalty['amountOutstanding']);
            if ($outstandingMinor <= 0) {
                throw new BnRefusal('There is no outstanding penalty on this loan to waive.', 409);
            }
            $reason = penalty_waiver_reason_or_refuse($body);
            $waiveMinor = penalty_waiver_amount_or_refuse($body, $outstandingMinor);

            $settlement = $pdo->prepare(
                'INSERT INTO penalty_settlements '
                . '(groupId, uid, loanId, paymentId, accruedFrom, accruedTo, daysCharged, '
                . 'dailyAmount, amountAccrued, amountPaid, amountWaived, status, waivedReason, '
                . 'settledBy, settledAt, createdAt) '
                . 'VALUES (:groupId, :uid, :loanId, NULL, :accruedFrom, :accruedTo, :daysCharged, '
                . ":dailyAmount, :amountAccrued, '0.00', :amountWaived, 'waived', :waivedReason, "
                . ':settledBy, NOW(), NOW())'
            );
            $settlement->execute([
                ':groupId' => $loan['groupId'],
                ':uid' => $loan['borrowerId'],
                ':loanId' => $loanId,
                ':accruedFrom' => $penalty['firstChargeableDay'],
                ':accruedTo' => $penalty['asOf'],
                ':daysCharged' => $penalty['daysCharged'],
                ':dailyAmount' => $penalty['dailyAmount'],
                ':amountAccrued' => $penalty['amountAccrued'],
                ':amountWaived' => money_from_minor($waiveMinor),
                ':waivedReason' => $reason,
                ':settledBy' => $caller['uid'],
            ]);

            // The penalty after the waiver, worked out BEFORE the commit on the same
            // connection (so it already nets the waiver row off). If it cannot be
            // worked out, nothing is committed: never a written waiver behind an error.
            $penaltyAfter = repayment_penalty_or_refuse($loan, $rules);

            penalty_waiver_audit($pdo, $caller, $groupId, 'loan', (string) $loan['borrowerId'], [
                'loanId' => $loanId,
                'loanNumber' => $loan['loanNumber'] ?? null,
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
            'loan' => repayment_fetch_loan($pdo, $loanId),
            'penalty' => $penaltyAfter,
        ]);
    }
}
