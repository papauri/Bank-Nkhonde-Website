<?php
/**
 * Member lifecycle: termination, death, and the money that follows.
 *
 * OWNER'S RULES (2026-08-09), which this file implements literally:
 *
 *   TERMINATION — "Terminated member gets paid at the end of the cycle however
 *   at admins discretion as they can also get paid only what they are entitled
 *   to based on terms."
 *     => Termination NEVER pays anyone. It marks the member, and they stay in
 *        the cycle-end share-out. The admin sets the final figure there, which
 *        may be less than the computed entitlement; whatever is withheld stays
 *        with the group and is recorded as withheld rather than vanishing.
 *
 *   DEATH — "death rule applies and users money is removed form the group."
 *     => Settled IMMEDIATELY, not at cycle end. Their savings and interest
 *        share leave the group pot, and their outstanding loan balance is
 *        WRITTEN OFF (the constitution's rule: forfeit the loan, pay principal
 *        + interest to next of kin). The write-off is recorded as a real,
 *        named loss to the group — a balance must never quietly become zero.
 *
 * MONEY RULES OBSERVED
 *   - Every figure is integer minor units, server-side (money.php). The client
 *     receives formatted strings and computes nothing.
 *   - Recording an exit and paying it out are SEPARATE actions. Marking a
 *     member deceased moves no money; a second, explicit settle does — and it
 *     states the exact amount and the loan being written off before it runs.
 *   - Settlement is once-only and transactional. A second attempt is refused
 *     rather than paying twice.
 *
 * AUTHORISATION
 *   Both actions are senior_admin ONLY — deliberately stricter than the rest of
 *   members.php (admin/treasurer). These are irreversible and they move money
 *   out of the group.
 */

require_once __DIR__ . '/../lib/http.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/money.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/cycle.php';

if (!function_exists('lifecycle_fetch_member')) {
    /**
     * One member row, or a 404. Scoped by group so a uid from another group can
     * never be reached through this endpoint.
     *
     * @return array<string,mixed>
     */
    function lifecycle_fetch_member(PDO $pdo, string $groupId, string $uid): array
    {
        $stmt = $pdo->prepare(
            'SELECT groupId, uid, fullName, role, status, joinedAt, exitReason, exitDate, '
            . 'exitSettledAmount, exitSettledAt, exitLoanWrittenOff, exitPaidTo, exitNotes '
            . 'FROM members WHERE groupId = :groupId AND uid = :uid'
        );
        $stmt->execute([':groupId' => $groupId, ':uid' => $uid]);
        $member = $stmt->fetch();
        if ($member === false) {
            json_error('That member is not in this group.', 404);
        }
        return $member;
    }
}

if (!function_exists('lifecycle_add_months_clamped')) {
    /**
     * 'Y-m-d' + $months calendar months, with the day clamped to the target
     * month's last day (2026-01-31 + 1 = 2026-02-28). DateTime::modify alone
     * would overflow into March.
     */
    function lifecycle_add_months_clamped(string $ymd, int $months): string
    {
        $start = new DateTimeImmutable($ymd);
        $monthIndex = (int) $start->format('Y') * 12 + ((int) $start->format('n') - 1) + $months;
        $year = intdiv($monthIndex, 12);
        $month = $monthIndex % 12 + 1;
        $first = $start->setDate($year, $month, 1);
        $day = min((int) $start->format('j'), (int) $first->format('t'));

        return $first->setDate($year, $month, $day)->format('Y-m-d');
    }
}

if (!function_exists('lifecycle_outstanding_loan_minor')) {
    /**
     * What this member still owes on loans, in minor units, with the loan rows
     * behind it.
     *
     * Balance-aware, not status-only: a loan can sit at status 'approved' with a
     * zero balance, and treating that as outstanding debt would write off a debt
     * that does not exist and overstate the group's loss.
     *
     * @return array{minor:int, loans:array<int,array<string,mixed>>}
     */
    function lifecycle_outstanding_loan_minor(PDO $pdo, string $groupId, string $uid): array
    {
        $stmt = $pdo->prepare(
            'SELECT loanId, loanNumber, status, remainingBalance FROM loans '
            . 'WHERE groupId = :groupId AND borrowerId = :uid '
            . "AND status IN ('approved', 'disbursed', 'defaulted') "
            . 'ORDER BY loanNumber'
        );
        $stmt->execute([':groupId' => $groupId, ':uid' => $uid]);

        $minor = 0;
        $loans = [];
        foreach ($stmt->fetchAll() as $row) {
            // P3-12: rollover interest past the term is owed on top of the
            // schedule balance (zero for keep_on_loan and for defaulted loans).
            $rolloverMinor = money_to_minor(compute_loan_rollover($pdo, $row)['amountOutstanding']);
            $bal = money_to_minor(trim((string) $row['remainingBalance'])) + $rolloverMinor;
            if ($bal <= 0) {
                continue;
            }
            $minor += $bal;
            $loans[] = [
                'loanId' => (string) $row['loanId'],
                'loanNumber' => (string) $row['loanNumber'],
                'status' => (string) $row['status'],
                'remainingBalance' => money_from_minor($bal),
                'rolloverInterest' => money_from_minor($rolloverMinor),
            ];
        }

        return ['minor' => $minor, 'loans' => $loans];
    }
}

if (!function_exists('lifecycle_entitlement')) {
    /**
     * What one member would be paid if the cycle were shared out right now.
     *
     * Reuses cycle_compute_payout() rather than re-deriving anything: the exit
     * payout and the cycle share-out MUST agree, and the only way to guarantee
     * that is to ask the same function. It also means the group's own rules
     * (does the share-out return capital, how is interest split) apply here
     * automatically instead of being re-implemented and drifting.
     *
     * @param bool $alwaysReturnCapital force the member's own savings into the
     *        total even when the group's share-out rule leaves capital in the
     *        pot. Used for DEATH — see below.
     * @return array{found:bool, row:array<string,mixed>|null, context:array<string,mixed>,
     *               entitledMinor:int, capitalMinor:int}
     */
    function lifecycle_entitlement(
        PDO $pdo,
        string $groupId,
        string $uid,
        bool $alwaysReturnCapital = false
    ): array {
        // $uid is passed as the include, so a member already marked deceased is
        // still costed. Without it their entitlement computed as 0.00 the moment
        // the death was recorded, and the settle refused to pay the family.
        $payout = cycle_compute_payout($pdo, $groupId, $uid);

        foreach ($payout['members'] as $row) {
            if ((string) $row['uid'] !== $uid) {
                continue;
            }

            $capitalMinor = (int) $row['capitalReturnMinor'];
            $entitledMinor = (int) $row['payoutMinor'];

            /* ON DEATH, THE SAVINGS ALWAYS GO BACK.
               `shareOutReturnsCapital` governs whether the CYCLE-END share-out
               hands savings back — a group may legitimately roll them into the
               next cycle instead. A death is not a cycle end: the member's
               contributions are their own money, and the constitution's rule is
               to pay "principal + interest to next of kin". With the toggle off,
               computing the estate the ordinary way paid the family 0.00 while
               the group kept every tambala the deceased had saved. That is the
               opposite of the owner's rule that their money leaves the group.
               So capital is added here when the share-out did not already
               include it. It is never added twice: when the toggle is ON,
               capitalReturnMinor is already inside payoutMinor. */
            if ($alwaysReturnCapital && !$payout['shareOutReturnsCapital']) {
                $capitalMinor = (int) $row['contributedMinor'];
                $entitledMinor += $capitalMinor;
            }

            return [
                'found' => true,
                'row' => $row,
                'context' => $payout,
                'entitledMinor' => $entitledMinor,
                'capitalMinor' => $capitalMinor,
            ];
        }

        return [
            'found' => false, 'row' => null, 'context' => $payout,
            'entitledMinor' => 0, 'capitalMinor' => 0,
        ];
    }
}

if (!function_exists('lifecycle_exit_preview')) {
    /**
     * GET action=lifecycle.preview — what recording this exit would mean, in
     * money, BEFORE anything is written.
     *
     * Exists so an admin never has to trigger an irreversible action to find out
     * what it will do. Reads only.
     */
    function lifecycle_exit_preview(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        $uid = (string) ($_GET['uid'] ?? '');
        if ($groupId === '' || $uid === '') {
            json_error('groupId and uid are required.', 422);
        }

        require_role($groupId, ['senior_admin']);

        $pdo = getDbConnection();
        $member = lifecycle_fetch_member($pdo, $groupId, $uid);

        $loan = lifecycle_outstanding_loan_minor($pdo, $groupId, $uid);

        // Two different questions, so two different figures — shown side by side
        // rather than one number the admin has to interpret:
        //   terminated => exactly what the cycle share-out would pay
        //   deceased   => that, plus their own savings, which always go back
        $asCycle = lifecycle_entitlement($pdo, $groupId, $uid, false);
        $asDeath = lifecycle_entitlement($pdo, $groupId, $uid, true);

        $entitledMinor = $asCycle['entitledMinor'];
        $capitalMinor = $asCycle['found'] ? (int) $asCycle['row']['capitalReturnMinor'] : 0;
        $interestMinor = $asCycle['found'] ? (int) $asCycle['row']['interestRefundMinor'] : 0;
        $penaltyMinor = $asCycle['found'] ? (int) $asCycle['row']['penaltyShareMinor'] : 0;
        $ent = $asCycle;

        json_response([
            'member' => [
                'uid' => (string) $member['uid'],
                'fullName' => $member['fullName'],
                'status' => (string) $member['status'],
                'alreadySettled' => $member['exitSettledAt'] !== null,
            ],
            // What the share-out would pay them today, itemised the same way the
            // share-out itemises it.
            'entitlement' => [
                'capitalReturn' => money_from_minor($capitalMinor),
                'interestRefund' => money_from_minor($interestMinor),
                'penaltyShare' => money_from_minor($penaltyMinor),
                'total' => money_from_minor($entitledMinor),
                // False when the group's rules leave capital in the pot, so the
                // UI can say WHY a long-standing member's figure looks small.
                'returnsCapital' => $ent['context']['shareOutReturnsCapital'],
                'inCurrentCycle' => $ent['found'],
            ],
            'outstandingLoan' => [
                'total' => money_from_minor($loan['minor']),
                'loans' => $loan['loans'],
            ],
            // What each route would actually do, so the UI states consequences
            // rather than inventing its own wording.
            'ifTerminated' => [
                'paysNow' => false,
                'note' => 'Paid at the end of the cycle. You set the final amount then, '
                    . 'and may pay less than the figure above if the group\'s terms say so.',
                'loanStillOwed' => money_from_minor($loan['minor']),
            ],
            'ifDeceased' => [
                'paysNow' => true,
                'payout' => money_from_minor($asDeath['entitledMinor']),
                // Itemised, because on death this can differ from the cycle
                // figure above and the admin must see exactly why.
                'savingsReturned' => money_from_minor($asDeath['capitalMinor']),
                'interestRefund' => money_from_minor($interestMinor),
                'penaltyShare' => money_from_minor($penaltyMinor),
                'loanWrittenOff' => money_from_minor($loan['minor']),
                'note' => 'Paid out immediately and removed from the group. Their own savings are '
                    . 'always returned on death, even when this group does not return capital at '
                    . 'cycle end. The outstanding loan balance is written off as a loss to the '
                    . 'group and is not chased.',
            ],
        ]);
    }
}

if (!function_exists('lifecycle_record_exit')) {
    /**
     * POST action=lifecycle.exit — mark a member terminated, deceased or
     * resigned. MOVES NO MONEY.
     *
     * Separate from settlement on purpose: recording that someone has died and
     * paying their family are different decisions, taken at different moments,
     * and collapsing them into one call would make the first irreversible on
     * behalf of the second.
     */
    function lifecycle_record_exit(): void
    {
        $body = read_json_body();
        $groupId = (string) ($body['groupId'] ?? '');
        $uid = (string) ($body['uid'] ?? '');
        $reason = (string) ($body['reason'] ?? '');
        $exitDate = trim((string) ($body['exitDate'] ?? ''));
        $notes = trim((string) ($body['notes'] ?? ''));
        $paidTo = trim((string) ($body['paidTo'] ?? ''));

        if ($groupId === '' || $uid === '') {
            json_error('groupId and uid are required.', 422);
        }
        if (!in_array($reason, ['terminated', 'deceased', 'resigned'], true)) {
            json_error('reason must be terminated, deceased or resigned.', 422);
        }

        $caller = require_role($groupId, ['senior_admin']);

        // An admin cannot exit themselves: it would strip the group of the only
        // role able to reverse the mistake.
        if ((string) $caller['uid'] === $uid) {
            json_error('You cannot record your own exit from the group.', 422);
        }

        $pdo = getDbConnection();
        $member = lifecycle_fetch_member($pdo, $groupId, $uid);

        if (in_array((string) $member['status'], ['terminated', 'deceased'], true)) {
            json_error('That member has already been recorded as having left the group.', 409);
        }
        // Correction 8: a resignation is recorded once. Identified by
        // exitReason, never by status ('inactive' is also set outside exits).
        if ($reason === 'resigned' && (string) ($member['exitReason'] ?? '') === 'resigned') {
            json_error('That member has already been recorded as having resigned.', 409);
        }

        // The date the exit took effect. Defaults to today; a past date is
        // legitimate (a death recorded days later) but a FUTURE one is not —
        // it would let a member be paid out for a cycle they were still in.
        $effective = $exitDate === '' ? date('Y-m-d H:i:s') : $exitDate;
        $ts = strtotime($effective);
        if ($ts === false) {
            json_error('exitDate is not a valid date.', 422);
        }
        if ($ts > time()) {
            json_error('exitDate cannot be in the future.', 422);
        }
        $effective = date('Y-m-d H:i:s', $ts);

        /* MINIMUM MEMBERSHIP (P3-11), resignations only: a member may resign
           no earlier than joinedAt + minMembershipMonths calendar months.
           0 or a missing joinedAt = no lock. Calendar dates are compared, and
           the target day is clamped to the month's end (31 Jan + 1 month =
           28/29 Feb), never overflowed into the next month. */
        if ($reason === 'resigned') {
            $minStmt = $pdo->prepare('SELECT minMembershipMonths FROM group_rules WHERE groupId = :groupId LIMIT 1');
            $minStmt->execute([':groupId' => $groupId]);
            $minMonths = (int) ($minStmt->fetchColumn() ?: 0);
            $joinedRaw = trim((string) ($member['joinedAt'] ?? ''));
            if ($minMonths > 0 && $joinedRaw !== '') {
                $earliest = lifecycle_add_months_clamped(substr($joinedRaw, 0, 10), $minMonths);
                if (substr($effective, 0, 10) < $earliest) {
                    json_error(
                        'This member joined on ' . substr($joinedRaw, 0, 10) . ' and the group\'s minimum '
                        . 'membership is ' . $minMonths . ' month' . ($minMonths === 1 ? '' : 's')
                        . ', so the earliest resignation date is ' . $earliest . '.',
                        422
                    );
                }
            }
        }

        $status = $reason === 'deceased' ? 'deceased' : ($reason === 'terminated' ? 'terminated' : 'inactive');

        $stmt = $pdo->prepare(
            'UPDATE members SET status = :status, exitReason = :reason, exitDate = :exitDate, '
            . 'exitRecordedBy = :by, exitRecordedAt = NOW(), exitNotes = :notes, '
            . 'exitPaidTo = :paidTo, updatedAt = NOW() '
            . 'WHERE groupId = :groupId AND uid = :uid'
        );
        $stmt->execute([
            ':status' => $status,
            ':reason' => $reason,
            ':exitDate' => $effective,
            ':by' => (string) $caller['uid'],
            ':notes' => $notes === '' ? null : $notes,
            ':paidTo' => $paidTo === '' ? null : $paidTo,
            ':groupId' => $groupId,
            ':uid' => $uid,
        ]);

        json_response([
            'member' => lifecycle_fetch_member($pdo, $groupId, $uid),
            'settlementRequired' => $reason === 'deceased',
            'message' => $reason === 'deceased'
                ? 'Recorded. Their money has NOT moved yet — settle the estate to pay it out.'
                : 'Recorded. They stay in the cycle-end share-out, where you set the final amount.',
        ]);
    }
}

if (!function_exists('lifecycle_settle_estate')) {
    /**
     * POST action=lifecycle.settle — pay out a DECEASED member and remove their
     * money from the group.
     *
     * Deceased only. A terminated member is paid by the cycle share-out, which
     * is where the admin's discretion over the amount lives; routing them
     * through here would pay them twice.
     *
     * The caller must send `confirmAmount` matching the server's own figure to
     * the tambala. That is not ceremony: it proves the admin is authorising the
     * number they were actually shown, and it makes a stale preview fail loudly
     * instead of silently paying a figure nobody approved.
     */
    function lifecycle_settle_estate(): void
    {
        $body = read_json_body();
        $groupId = (string) ($body['groupId'] ?? '');
        $uid = (string) ($body['uid'] ?? '');
        $confirmAmount = trim((string) ($body['confirmAmount'] ?? ''));
        $paidTo = trim((string) ($body['paidTo'] ?? ''));

        if ($groupId === '' || $uid === '') {
            json_error('groupId and uid are required.', 422);
        }
        if ($confirmAmount === '') {
            json_error('confirmAmount is required — it must match the amount you were shown.', 422);
        }

        $caller = require_role($groupId, ['senior_admin']);

        $pdo = getDbConnection();
        $pdo->beginTransaction();
        try {
            $member = lifecycle_fetch_member($pdo, $groupId, $uid);

            if ((string) $member['status'] !== 'deceased') {
                json_error('Only a member recorded as deceased is settled here. '
                    . 'A terminated member is paid by the end-of-cycle share-out.', 409);
            }
            if ($member['exitSettledAt'] !== null) {
                json_error('This estate has already been settled.', 409);
            }

            /* THE ESTATE'S CYCLE IS ALREADY SHARED OUT (decision 2026-12-07).
               Two ways that pays twice: (1) the current window is settled (the
               window only moves when the admin sets the next cycle), so the
               estate would be priced on pools the share-out already paid; (2)
               the death is dated inside a settled window, so the member was
               either paid in that share-out (death recorded later) or their
               profit was shared among the survivors. Refuse; nothing is paid. */
            [$cycleStart] = cycle_window($pdo, $groupId);
            $covered = $pdo->prepare(
                'SELECT COUNT(*) FROM cycle_payouts '
                . "WHERE groupId = :groupId AND status = 'settled' AND cycleStartDate <= :d1 AND cycleEndDate > :d2"
            );
            $exitDate = (string) ($member['exitDate'] ?? '');
            $covered->execute([':groupId' => $groupId, ':d1' => $exitDate, ':d2' => $exitDate]);
            if (cycle_settled_window($pdo, $groupId, $cycleStart) !== null
                || ($exitDate !== '' && (int) $covered->fetchColumn() > 0)) {
                json_error('The cycle this member died in has already been shared out. Paying the estate now '
                    . 'would pay money that was already shared. Nothing was paid.', 409);
            }

            /* NOTHING OF THEIRS MAY BE WAITING FOR APPROVAL (final review 2026-12-08).
               A contribution approved after the estate is paid would sit in no one's
               capital (the family's money silently kept); a loan repayment approved
               after it changes the interest the deceased paid, so the stored profit
               share no longer matches and the share-out can no longer be priced.
               Approve or reject them first; nothing is paid. */
            $pendPay = $pdo->prepare(
                "SELECT COUNT(*) FROM payments WHERE groupId = :groupId AND uid = :uid AND approvalStatus = 'pending'"
            );
            $pendPay->execute([':groupId' => $groupId, ':uid' => $uid]);
            $pendRep = $pdo->prepare(
                "SELECT COUNT(*) FROM loan_payments WHERE groupId = :groupId AND uid = :uid AND status = 'pending'"
            );
            $pendRep->execute([':groupId' => $groupId, ':uid' => $uid]);
            if ((int) $pendPay->fetchColumn() > 0 || (int) $pendRep->fetchColumn() > 0) {
                json_error('This member still has a payment or loan repayment waiting for approval. '
                    . 'Approve or reject it first, then settle the estate. Nothing was paid.', 409);
            }

            $loan = lifecycle_outstanding_loan_minor($pdo, $groupId, $uid);
            // TRUE: a deceased member's own savings always go back to their
            // family, whatever the group's cycle-end capital rule says.
            $ent = lifecycle_entitlement($pdo, $groupId, $uid, true);
            $entitledMinor = $ent['entitledMinor'];

            // The authorisation check. Integer comparison, never a float one.
            if (money_to_minor($confirmAmount) !== $entitledMinor) {
                json_error(
                    'The amount you confirmed (' . $confirmAmount . ') no longer matches what is owed ('
                    . money_from_minor($entitledMinor) . '). Nothing was paid. Reload and check the figures.',
                    409
                );
            }

            /* WRITE OFF THE LOAN.
               The constitution forfeits a deceased member's loan balance. The
               balance is zeroed, but the status becomes 'defaulted' and the
               amount is recorded on the member row — the group's books must
               show a loss it absorbed, not a debt that silently disappeared. */
            if ($loan['minor'] > 0) {
                // Exactly the loans counted in $loan['minor'] (a balance or, P3-12,
                // rollover interest still owed), one by one.
                $writeOff = $pdo->prepare(
                    "UPDATE loans SET remainingBalance = 0, status = 'defaulted', "
                    . 'completedAt = COALESCE(completedAt, NOW()), updatedAt = NOW() '
                    . 'WHERE loanId = :loanId AND groupId = :groupId AND borrowerId = :uid '
                    . "AND status IN ('approved', 'disbursed', 'defaulted')"
                );
                foreach ($loan['loans'] as $owed) {
                    $writeOff->execute([':loanId' => $owed['loanId'], ':groupId' => $groupId, ':uid' => $uid]);
                }
            }

            /* The PROFIT part of the estate payout, stored so the cycle-end
               share-out can take it off the pools (it was paid from them now;
               cycle_shareout_compute). The payout itself is unchanged:
               capital + interest share + penalty share = what is paid. */
            $interestShareMinor = $ent['found'] ? (int) $ent['row']['interestRefundMinor'] : 0;
            $penaltyShareMinor = $ent['found'] ? (int) $ent['row']['penaltyShareMinor'] : 0;
            if ($ent['capitalMinor'] + $interestShareMinor + $penaltyShareMinor !== $entitledMinor) {
                throw new RuntimeException('Estate payout does not reconcile; nothing was paid.');
            }

            $settle = $pdo->prepare(
                'UPDATE members SET exitSettledAmount = :amount, exitSettledAt = NOW(), '
                . 'exitInterestShare = :interestShare, exitPenaltyShare = :penaltyShare, '
                . 'exitSettledBy = :by, exitLoanWrittenOff = :writtenOff, '
                . 'exitPaidTo = COALESCE(:paidTo, exitPaidTo), updatedAt = NOW() '
                . 'WHERE groupId = :groupId AND uid = :uid AND exitSettledAt IS NULL'
            );
            $settle->execute([
                ':amount' => money_from_minor($entitledMinor),
                ':interestShare' => money_from_minor($interestShareMinor),
                ':penaltyShare' => money_from_minor($penaltyShareMinor),
                ':by' => (string) $caller['uid'],
                ':writtenOff' => money_from_minor($loan['minor']),
                ':paidTo' => $paidTo === '' ? null : $paidTo,
                ':groupId' => $groupId,
                ':uid' => $uid,
            ]);

            // The WHERE carries `exitSettledAt IS NULL`, so a concurrent second
            // settle updates nothing rather than paying twice.
            if ($settle->rowCount() !== 1) {
                throw new RuntimeException('Settlement did not apply cleanly; nothing was paid.');
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        json_response([
            'member' => lifecycle_fetch_member($pdo, $groupId, $uid),
            'paidOut' => money_from_minor($entitledMinor),
            'loanWrittenOff' => money_from_minor($loan['minor']),
            'message' => 'Estate settled. The payout has left the group and any loan balance is written off.',
        ]);
    }
}
