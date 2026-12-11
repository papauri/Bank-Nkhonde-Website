<?php
/**
 * Cycle endpoints: equity view, payout preview, cycle settlement.
 *
 * THIS FILE DECIDES WHAT REAL MEMBERS ARE PAID AT CYCLE END.
 *
 * THE PAYOUT RULE:
 *   payout(member) = capitalReturn(member)
 *                  + interestShare(member)
 *                  + penaltyShare(member)
 *
 *   capitalReturn(member) = the member's OWN contributed savings, handed back,
 *                           and ONLY when group_rules.shareOutReturnsCapital = 1.
 *                           A constitution of the Money Masters kind says
 *                           "contributions PLUS dividends will be shared" — the
 *                           member gets their savings back along with what those
 *                           savings earned. Their own money: never pooled, never
 *                           split, never redistributed.
 *   interestShare(member)  = their share of the interest pool, divided by
 *                            group_rules.shareOutInterestMethod:
 *                              refund_to_payer       (default) the interest THAT
 *                                                    MEMBER personally paid;
 *                              split_equally         1/N of the pool;
 *                              split_by_contribution pro rata to what they saved.
 *   penaltyShare(member)   = an EQUAL 1/N slice of the group's whole penalty pool,
 *                            and ONLY when group_rules.shareOutPenalties = 1.
 *                            Otherwise it is zero for everyone and the group simply
 *                            keeps the pot (which is still reported to the admin).
 *
 * All three switches default to the behaviour that existed before them, so no
 * group's payout changes until an admin opts in. Each decides what real people
 * are physically handed, which is why none of them is inherited silently.
 *
 * A PENALTY IS NEVER REFUNDED TO THE MEMBER WHO PAID IT. Handing a fine back to
 * the person fined would make the fine meaningless. The pot is split equally, so
 * the late payer really loses the money and receives only their 1/N share, the
 * same as every other member.
 *
 * The sum of all payouts is, by construction, exactly the interest pool plus the
 * penalties actually distributed plus the capital returned — it always balances.
 * That invariant is asserted in integer minor units before any share-out is shown
 * or written; a share-out that does not reconcile is never produced.
 *
 * Because a member who borrows little pays little interest and would be refunded
 * little, the group compensates with FORCED LOANS (see force_loan() in
 * loans.php). cycle_equity() is the view an admin uses to decide who needs one:
 * it ranks members by how far they are BEHIND the per-cycle borrowing target
 * (group_rules.loanRulesMinCycleLoanAmount).
 *
 * MONEY: no PHP float arithmetic anywhere. Amounts are summed in SQL over DECIMAL
 * columns, returned by PDO as strings, and combined here as integer minor units
 * via api/lib/money.php. Every figure returned to the client is a 2dp string.
 *
 * AUTHORIZATION: every endpoint re-checks the caller's group role server-side with
 * require_role() before touching data. A role or uid in a request is never a claim.
 */

require_once __DIR__ . '/../lib/http.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/money.php';
require_once __DIR__ . '/../lib/penalty.php';
require_once __DIR__ . '/../../config/database.php';
// D3: a resigned member's loan is offset against their exit payout through
// the same balance reader, allocator and ledger helper as a normal repayment.
require_once __DIR__ . '/repayments.php';

// Loans whose principal counts as "borrowed" this cycle. A pending or rejected
// loan is not money the member has taken.
const CYCLE_BORROWED_STATUSES = ['approved', 'disbursed', 'completed'];

// Contributions that count as money actually in the pool.
const CYCLE_PAID_PAYMENT_STATUSES = ['approved', 'completed'];

if (!function_exists('cycle_minor')) {
    /**
     * A SQL SUM() over a DECIMAL column arrives as a decimal string, or NULL when
     * the member has no rows. Convert to integer minor units. Never cast to float.
     */
    function cycle_minor($value): int
    {
        if ($value === null || $value === '' || !is_scalar($value)) {
            return 0;
        }

        $text = trim((string) $value);

        // MySQL renders a negative DECIMAL sum with a leading '-'; money_to_minor()
        // accepts non-negative values only, so handle the sign here.
        $negative = strncmp($text, '-', 1) === 0;
        if ($negative) {
            $text = substr($text, 1);
        }

        try {
            $minor = money_to_minor($text);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException('Unreadable money value from the database.');
        }

        return $negative ? -$minor : $minor;
    }
}

if (!function_exists('cycle_require_group_id')) {
    function cycle_require_group_id(string $groupId): string
    {
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }
        return $groupId;
    }
}

if (!function_exists('cycle_fetch_rules')) {
    /**
     * The group's cycle window and per-cycle borrowing target, or null.
     */
    /**
     * The [start, end) window of the group's CURRENT cycle, from group_rules.
     * Returns [null, null] when no cycle start is configured — meaning "all time",
     * which is only correct for a group that has never closed a cycle.
     *
     * @return array{0: ?string, 1: ?string}
     */
    function cycle_window(PDO $pdo, string $groupId): array
    {
        $rules = cycle_fetch_rules($pdo, $groupId);
        if ($rules === null || empty($rules['cycleDurationStartDate'])) {
            return [null, null];
        }
        $start = (string) $rules['cycleDurationStartDate'];
        $end = ($rules['cycleDurationEndDate'] !== null && $rules['cycleDurationEndDate'] !== '')
            ? (string) $rules['cycleDurationEndDate']
            : null;

        return [$start, $end];
    }

    function cycle_fetch_rules(PDO $pdo, string $groupId): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT loanRulesMinCycleLoanAmount, cycleDurationStartDate, cycleDurationEndDate, '
            . 'cycleDurationMonths, shareOutPenalties, shareOutInterestMethod, '
            // Must be selected, or the toggle reads as absent, defaults to off,
            // and switching it on silently does nothing.
            . 'shareOutReturnsCapital, showDividendPool, '
            . 'forcedLoansEnabled, forcedLoansMethod, forcedLoansPercentageOfHighest, '
            // Per-group policy (P3-10); read by the exit/rollover tasks.
            . 'exitPayoutPolicy, overdueLoanPolicy, loansEnabled, loanMaxSavingsMultiple '
            . 'FROM group_rules WHERE groupId = :groupId LIMIT 1'
        );
        $stmt->execute([':groupId' => $groupId]);
        $rules = $stmt->fetch();

        return $rules === false ? null : $rules;
    }
}

if (!function_exists('cycle_collect_member_figures')) {
    /**
     * The single source of every per-member money figure used by all three cycle
     * endpoints. Each aggregate is one grouped SQL SUM() over DECIMAL columns;
     * the results are merged here as integer minor units.
     *
     * Returns a list of rows keyed by uid, each holding MINOR-UNIT integers:
     *   uid, fullName, role,
     *   contributedMinor, borrowedMinor, interestCommittedMinor,
     *   interestPaidMinor, penaltiesPaidMinor
     *
     * @return array<int, array>
     */
    function cycle_collect_member_figures(
        PDO $pdo,
        string $groupId,
        ?string $cycleStart = null,
        ?string $cycleEnd = null,
        ?string $includeUid = null,
        bool $includeResigned = false
    ): array {
        // CYCLE WINDOW — load-bearing. Without it every aggregate would sum the
        // group's ENTIRE history, so on the second cycle a member would be
        // refunded the interest they already received for the first one. Real
        // money, paid twice.
        //
        // Authoritative timestamps: paidAt for cash that actually moved
        // (payments, loan_payments) and approvedAt for borrowing committed
        // (loans). A NULL window means "all time" — correct only for a group
        // whose first cycle is still open.
        $window = '';
        $windowParams = [];
        if ($cycleStart !== null) {
            $window = ' AND %s >= ?';
            $windowParams[] = $cycleStart;
            if ($cycleEnd !== null) {
                $window .= ' AND %s < ?';
                $windowParams[] = $cycleEnd;
            }
        }
        $win = static function (string $col) use ($window): string {
            if ($window === '') {
                return '';
            }
            return str_replace('%s', $col, $window);
        };

        /* WHO IS IN THE SHARE-OUT.
           'terminated' is included deliberately. The owner's rule is that a
           terminated member "gets paid at the end of the cycle" — so they must
           appear here, or their savings simply stay in the pot and are shared
           among everyone else, which is not termination, it is confiscation.
           The admin's discretion over the final figure is applied at settle
           time, not by dropping them from the calculation.

           'deceased' is excluded, and equally deliberately: a deceased member
           is settled IMMEDIATELY by lifecycle.settle and their money has
           already left the group. Including them here would pay the estate a
           second time.

           'inactive'/'suspended' keep their existing treatment (excluded) —
           neither is an exit, and this cycle changes nothing about them. */
        /* $includeUid pulls ONE member back in regardless of status.
           Needed to settle a deceased member's estate: the moment they are
           marked deceased they drop out of the query above, so asking "what are
           they owed" returned 0.00 and the settle refused to pay a family
           anything. They were in the cycle up to their death and their figures
           are real, so the estate is computed with them present. */
        $sql = 'SELECT uid, fullName, role, status, exitReason FROM members '
            . "WHERE groupId = :groupId AND (status IN ('active', 'terminated')";
        $params = [':groupId' => $groupId];
        /* RESIGNED members (P3-11): paid at cycle end under the group's
           exitPayoutPolicy, so the share-out (only) pulls them back in. They
           are identified by exitReason, never by status alone (members.php
           sets 'inactive' outside exits). Only a resignation inside the
           current cycle counts: one from an earlier cycle was paid then, and
           must not rejoin every later split. */
        if ($includeResigned) {
            $sql .= " OR (status = 'inactive' AND exitReason = 'resigned'";
            if ($cycleStart !== null) {
                $sql .= ' AND exitDate >= :resignedFrom';
                $params[':resignedFrom'] = $cycleStart;
            }
            $sql .= ')';
        }
        if ($includeUid !== null && $includeUid !== '') {
            $sql .= ' OR uid = :includeUid';
            $params[':includeUid'] = $includeUid;
        }
        $sql .= ') ORDER BY joinedAt ASC';

        $memberStmt = $pdo->prepare($sql);
        $memberStmt->execute($params);
        $members = $memberStmt->fetchAll();

        $figures = [];
        foreach ($members as $member) {
            $figures[(string) $member['uid']] = [
                'uid' => (string) $member['uid'],
                'fullName' => $member['fullName'],
                'role' => $member['role'],
                // Carried through so the share-out UI can mark a terminated
                // member as such — an admin setting their payout has to know
                // WHY that row is different from the others.
                'status' => (string) $member['status'],
                'isResigned' => (string) $member['status'] === 'inactive'
                    && (string) ($member['exitReason'] ?? '') === 'resigned',
                'contributedMinor' => 0,
                'borrowedMinor' => 0,
                'interestCommittedMinor' => 0,
                'interestPaidMinor' => 0,
                'penaltiesPaidMinor' => 0,
            ];
        }

        if ($figures === []) {
            return [];
        }

        // --- Contributions actually paid in ---
        // C7 (owner 2026-12-07): only SEED + MONTHLY contributions are the
        // member's savings (capital). Service fees are kept by the group and
        // are never handed back or used as a weight.
        $paidStatuses = CYCLE_PAID_PAYMENT_STATUSES;
        $paidPlaceholders = implode(', ', array_fill(0, count($paidStatuses), '?'));
        $contribStmt = $pdo->prepare(
            'SELECT uid, SUM(amountPaid) AS total FROM payments '
            . 'WHERE groupId = ? AND approvalStatus IN (' . $paidPlaceholders . ') '
            . "AND paymentType IN ('seed_money', 'monthly_contribution') "
            . $win('paidAt')
            . ' GROUP BY uid'
        );
        $contribStmt->execute(array_merge([$groupId], $paidStatuses, $windowParams));
        foreach ($contribStmt->fetchAll() as $row) {
            $uid = (string) $row['uid'];
            if (isset($figures[$uid])) {
                $figures[$uid]['contributedMinor'] = cycle_minor($row['total']);
            }
        }

        // --- Principal borrowed, and interest COMMITTED by those loans ---
        $loanStatuses = CYCLE_BORROWED_STATUSES;
        $loanPlaceholders = implode(', ', array_fill(0, count($loanStatuses), '?'));
        $loanStmt = $pdo->prepare(
            'SELECT borrowerId, SUM(principalAmount) AS borrowed, SUM(totalInterest) AS interest '
            . 'FROM loans WHERE groupId = ? AND status IN (' . $loanPlaceholders . ') '
            . $win('approvedAt')
            . ' GROUP BY borrowerId'
        );
        $loanStmt->execute(array_merge([$groupId], $loanStatuses, $windowParams));
        foreach ($loanStmt->fetchAll() as $row) {
            $uid = (string) $row['borrowerId'];
            if (isset($figures[$uid])) {
                $figures[$uid]['borrowedMinor'] = cycle_minor($row['borrowed']);
                $figures[$uid]['interestCommittedMinor'] = cycle_minor($row['interest']);
            }
        }

        // --- Interest and penalties ACTUALLY PAID. This is the payout basis. ---
        $repayStmt = $pdo->prepare(
            'SELECT uid, SUM(interestPortion) AS interestPaid, SUM(penaltyPortion) AS penaltiesPaid '
            . "FROM loan_payments WHERE groupId = ? AND status = 'approved' "
            . $win('paidAt')
            . ' GROUP BY uid'
        );
        $repayStmt->execute(array_merge([$groupId], $windowParams));
        foreach ($repayStmt->fetchAll() as $row) {
            $uid = (string) $row['uid'];
            if (isset($figures[$uid])) {
                $figures[$uid]['interestPaidMinor'] = cycle_minor($row['interestPaid']);
                $figures[$uid]['penaltiesPaidMinor'] = cycle_minor($row['penaltiesPaid']);
            }
        }

        return array_values($figures);
    }
}

if (!function_exists('cycle_split_interest')) {
    /**
     * How the interest pool is divided among members. Returns one integer minor
     * amount per member, in the same order as $figures.
     *
     * THE THREE METHODS (group_rules.shareOutInterestMethod):
     *   refund_to_payer       - each member gets back the interest THEY paid.
     *                           Borrowing is effectively free; a member who never
     *                           borrowed receives nothing. This is the DEFAULT and
     *                           the behaviour every existing group already has.
     *   split_equally         - the whole pool split 1/N, borrower or not.
     *   split_by_contribution - the pool split in proportion to what each member
     *                           contributed, so saving twice as much earns twice
     *                           as much.
     *
     * INVARIANT: the returned shares ALWAYS sum to exactly $poolMinor. Every
     * method is integer-only; the caller's reconciliation gate enforces it again.
     */
    function cycle_split_interest(array $figures, int $poolMinor, string $method): array
    {
        $n = count($figures);
        $shares = array_fill(0, max(0, $n), 0);

        if ($n === 0 || $poolMinor <= 0) {
            return $shares;
        }

        if ($method === 'split_by_contribution') {
            $totalContributedMinor = 0;
            foreach ($figures as $row) {
                $totalContributedMinor += (int) $row['contributedMinor'];
            }

            // Nobody has contributed anything, so a proportional split is
            // undefined. Fall back to an equal split rather than divide by zero
            // or hand everyone nothing while the pool sits undistributed.
            if ($totalContributedMinor > 0) {
                $remainders = [];
                $assignedMinor = 0;

                foreach ($figures as $i => $row) {
                    // Multiply BEFORE dividing so no precision is lost. Both are
                    // ints; PHP is 64-bit here, ample for realistic pools.
                    $weighted = $poolMinor * (int) $row['contributedMinor'];
                    $shares[$i] = intdiv($weighted, $totalContributedMinor);
                    $remainders[$i] = $weighted % $totalContributedMinor;
                    $assignedMinor += $shares[$i];
                }

                // Flooring leaves a few minor units unassigned. LARGEST REMAINDER
                // takes them, ties broken by earliest joiner, so identical figures
                // always produce an identical share-out.
                $leftoverMinor = $poolMinor - $assignedMinor;
                if ($leftoverMinor > 0) {
                    $order = array_keys($remainders);
                    usort($order, static function ($a, $b) use ($remainders) {
                        if ($remainders[$a] === $remainders[$b]) {
                            return $a <=> $b;
                        }
                        return $remainders[$b] <=> $remainders[$a];
                    });
                    for ($k = 0; $k < $leftoverMinor; $k++) {
                        $shares[$order[$k % $n]]++;
                    }
                }

                return $shares;
            }

            $method = 'split_equally';
        }

        if ($method === 'split_equally') {
            // Same remainder convention the penalty pot already uses: figures
            // arrive joinedAt ASC, so earliest joiners absorb the odd unit.
            $baseMinor = intdiv($poolMinor, $n);
            $remainderMinor = $poolMinor - ($baseMinor * $n);
            foreach ($figures as $i => $row) {
                $shares[$i] = $baseMinor + ($i < $remainderMinor ? 1 : 0);
            }
            return $shares;
        }

        // refund_to_payer, and ANY unrecognised value — an unknown method must
        // fail safe to today's behaviour, never to a zero or unbalanced payout.
        foreach ($figures as $i => $row) {
            $shares[$i] = (int) $row['interestPaidMinor'];
        }

        return $shares;
    }
}

if (!function_exists('cycle_compute_payout')) {
    /**
     * The share-out. Used by BOTH the preview and the settlement so the two can
     * never disagree — settlement re-derives every number here, server-side, and
     * trusts nothing from the client.
     *
     *   groupInterestPool     = SUM over members of interest actually paid
     *   interestRefund(member)= that member's own interest actually paid
     *
     *   groupPenaltyPool      = SUM over members of penalties actually paid
     *   penaltyShare(member)  = groupPenaltyPool / activeMemberCount, SPLIT EQUALLY,
     *                           and ONLY when group_rules.shareOutPenalties = 1.
     *
     *   payoutAmount(member)  = interestRefund(member) + penaltyShare(member)
     *
     * WHY PENALTIES ARE NOT REFUNDED TO WHOEVER PAID THEM: a fine refunded to the
     * person fined is not a fine. The pot is split equally across all active
     * members, so the late payer really loses the money and gets back only their
     * 1/N share, exactly like everyone else. This is the owner's rule — it is not
     * a pro-rata split and it is not a refund. Do not "improve" it.
     *
     * When shareOutPenalties = 0 (the default) the pool is still REPORTED, so an
     * admin can see what the group collected, but nothing is distributed and every
     * penaltyShare is zero — behaviour identical to before the toggle existed.
     *
     * REMAINDER: an equal split rarely divides exactly (1000 tambala over 3
     * members). Everyone takes intdiv(pool, n); the first `remainder` members in
     * joinedAt ASC order — the earliest joiners — take ONE extra minor unit each.
     * Deterministic, and the shares sum to the pool EXACTLY, with no stray tambala
     * created or lost.
     *
     * RECONCILIATION INVARIANT: SUM(payoutAmount) === groupInterestPool +
     * distributedPenalties, exactly, in integer minor units — no float, no epsilon.
     * A share-out that does not balance is never returned, previewed, or settled.
     *
     * @throws RuntimeException when the share-out does not balance.
     *
     * @return array{members:array,poolMinor:int,penaltyPoolMinor:int,shareOutPenalties:bool,
     *               distributedPenaltyMinor:int,payoutSumMinor:int}
     */
    /**
     * @param string|null $includeUid include this member even if their status
     *        would normally exclude them (a deceased member being settled).
     *        Never used by the ordinary share-out — see cycle_collect_member_figures().
     */
    function cycle_compute_payout(PDO $pdo, string $groupId, ?string $includeUid = null): array
    {
        // Derive the cycle window here rather than taking it from the caller, so
        // preview and settle can never disagree about which cycle they are paying.
        [$cycleStart, $cycleEnd] = cycle_window($pdo, $groupId);
        $figures = cycle_collect_member_figures($pdo, $groupId, $cycleStart, $cycleEnd, $includeUid, true);

        $rules = cycle_fetch_rules($pdo, $groupId);

        return cycle_payout_from_figures($figures, $rules);
    }
}

if (!function_exists('cycle_payout_from_figures')) {
    /**
     * THE ONE PAYOUT FORMULA. Pure: no database. cycle_compute_payout() (the
     * lifecycle exit/estate paths) and cycle_shareout_compute() (preview,
     * settle) both run their figures through it, so the split rules, the
     * rounding and the reconciliation gate exist exactly once.
     *
     * @param array<int,array> $figures cycle_collect_member_figures() rows
     *        (joinedAt ASC), possibly with interest/penalty added by the caller
     * @param array|null $rules cycle_fetch_rules() row
     * @param array{interestMinor?:int, penaltyMinor?:int} $poolAdjust added to
     *        the interest / penalty pool before the split. Only the cycle-end
     *        share-out passes it (estates paid this cycle, see
     *        cycle_shareout_compute); the lifecycle paths pass nothing (0).
     *
     * @throws RuntimeException when the share-out does not balance.
     */
    function cycle_payout_from_figures(array $figures, ?array $rules, array $poolAdjust = []): array
    {
        /* EXIT PAYOUT POLICY (P3-11), applied HERE ONLY so preview, settle and
           lifecycle can never disagree. For a member who resigned this cycle:
             principal_only       - their own savings back, no profit share
             principal_plus_share - savings back plus the normal profit share
             none                 - nothing
           Both principal policies ALWAYS return the savings, whatever
           shareOutReturnsCapital says: a leaver cannot roll savings into a
           next cycle, and paying them 0 is the error the owner flagged.
           principal_only and none take no part in the interest split or the
           penalty count; interest they paid that refund_to_payer would have
           handed back is kept by the group as withheld. */
        $exitPolicy = (string) ($rules['exitPayoutPolicy'] ?? 'principal_only');
        if (!in_array($exitPolicy, ['principal_only', 'principal_plus_share', 'none'], true)) {
            $exitPolicy = 'principal_only';
        }
        $sharerIndexes = [];
        foreach ($figures as $i => $row) {
            if (empty($row['isResigned']) || $exitPolicy === 'principal_plus_share') {
                $sharerIndexes[] = $i;
            }
        }
        // No rules row => the toggle is off. Never share out by default.
        $shareOut = $rules !== null && (int) ($rules['shareOutPenalties'] ?? 0) === 1;
        // How the INTEREST pool is divided. Defaults to today's rule.
        $interestMethod = (string) ($rules['shareOutInterestMethod'] ?? 'refund_to_payer');

        /* DOES THE SHARE-OUT HAND BACK THE CAPITAL TOO?
           A constitution of the Money Masters kind says "contributions PLUS
           dividends will be shared" — the member gets their own savings back
           along with what those savings earned. This app paid the earnings only,
           so a member who had put in 1,000,000 and earned 150,000 would have
           been shown 150,000 at cycle end.
           DEFAULT 0. Switching this on changes what real people are physically
           handed, so it is never inherited silently — an admin opts in. */
        $returnsCapital = (int) ($rules['shareOutReturnsCapital'] ?? 0) === 1;

        $poolMinor = 0;
        $penaltyPoolMinor = 0;
        foreach ($figures as $row) {
            $poolMinor += $row['interestPaidMinor'];
            $penaltyPoolMinor += $row['penaltiesPaidMinor'];
        }
        $interestAdjustMinor = (int) ($poolAdjust['interestMinor'] ?? 0);
        $penaltyPoolMinor += (int) ($poolAdjust['penaltyMinor'] ?? 0);
        // refund_to_payer hands each sharer exactly their own interest, so an
        // interest pool that is not the sum of the sharers' own payments has no
        // recipient. Refuse rather than guess.
        if ($interestAdjustMinor !== 0
            && !in_array($interestMethod, ['split_equally', 'split_by_contribution'], true)) {
            throw new RuntimeException(
                'An estate settled this cycle was paid an interest share different from the interest it paid, '
                . 'and this group refunds interest to the payer; the share-out cannot be computed.'
            );
        }
        $poolMinor += $interestAdjustMinor;
        if ($poolMinor < 0) {
            throw new RuntimeException(
                'Cycle payout failed reconciliation; the interest pool is negative.'
            );
        }

        // Members sharing the penalty pot: everyone except a resigned member
        // whose policy gives no profit share.
        $activeMemberCount = count($sharerIndexes);

        // A negative pool means corrupt penalty data. Splitting it would hand out
        // negative payouts; refuse rather than guess.
        if ($penaltyPoolMinor < 0) {
            throw new RuntimeException(
                'Cycle payout failed reconciliation; the penalty pool is negative.'
            );
        }

        $distribute = $shareOut && $activeMemberCount > 0;
        $baseShareMinor = 0;
        $remainderMinor = 0;
        if ($distribute) {
            $baseShareMinor = intdiv($penaltyPoolMinor, $activeMemberCount);
            $remainderMinor = $penaltyPoolMinor - ($baseShareMinor * $activeMemberCount);
        }

        // What actually leaves the group's hands. Zero when the toggle is off, even
        // though the pool itself is still reported.
        $distributedPenaltyMinor = $distribute ? $penaltyPoolMinor : 0;

        // The interest pool, divided by whichever method the group chose. Always
        // sums to exactly $poolMinor — see cycle_split_interest().
        // Only the sharers take part, so a resigned principal_only/none member
        // neither receives a slice nor dilutes anyone else's.
        $sharerFigures = [];
        foreach ($sharerIndexes as $i) {
            $sharerFigures[] = $figures[$i];
        }
        $sharerSharesMinor = cycle_split_interest($sharerFigures, $poolMinor, $interestMethod);
        $interestSharesMinor = [];
        $sharerPosition = [];
        foreach ($sharerIndexes as $pos => $i) {
            $interestSharesMinor[$i] = $sharerSharesMinor[$pos] ?? 0;
            $sharerPosition[$i] = $pos;
        }
        // refund_to_payer (and any unknown method, which fails safe to it)
        // hands each payer their own interest; under that rule an excluded
        // member's interest has no recipient and is withheld by the group.
        $refundsToPayer = !in_array($interestMethod, ['split_equally', 'split_by_contribution'], true);

        $members = [];
        $payoutSumMinor = 0;
        $capitalReturnedMinor = 0;
        $policyWithheldMinor = 0;
        foreach ($figures as $i => $row) {
            $isSharer = isset($sharerPosition[$i]);
            $isResigned = !empty($row['isResigned']);

            // Under refund_to_payer this is the member's own interest, exactly as
            // before. Under the split methods it is their slice of the pool.
            $interestRefundMinor = $isSharer ? $interestSharesMinor[$i] : 0;

            // ...plus, optionally, an EQUAL slice of the penalty pot. The figures
            // arrive ordered by joinedAt ASC, so the earliest joiners absorb the
            // one-minor-unit remainder. Deterministic run to run. The position
            // is within the sharers, so the remainder still sums exactly.
            $penaltyShareMinor = 0;
            if ($distribute && $isSharer) {
                $penaltyShareMinor = $baseShareMinor + ($sharerPosition[$i] < $remainderMinor ? 1 : 0);
            }

            // The member's own savings, handed back only when the group's rules
            // say the share-out returns capital. Their own money — never split,
            // never redistributed, so it needs no pooling. A resigned member
            // under a principal policy always gets theirs (see above).
            $capitalReturnMinor = $returnsCapital ? (int) $row['contributedMinor'] : 0;
            $withheldMinor = 0;
            if ($isResigned) {
                $capitalReturnMinor = $exitPolicy === 'none' ? 0 : (int) $row['contributedMinor'];
                if (!$isSharer && $refundsToPayer) {
                    $withheldMinor = (int) $row['interestPaidMinor'];
                }
            }

            $payoutMinor = $capitalReturnMinor + $interestRefundMinor + $penaltyShareMinor;
            $payoutSumMinor += $payoutMinor;

            $row['capitalReturnMinor'] = $capitalReturnMinor;
            $row['interestRefundMinor'] = $interestRefundMinor;
            $row['penaltyShareMinor'] = $penaltyShareMinor;
            $row['payoutMinor'] = $payoutMinor;
            // Kept by the group under the exit policy (never paid, never lost).
            $row['policyWithheldMinor'] = $withheldMinor;
            $row['exitPayoutPolicy'] = $isResigned ? $exitPolicy : null;
            $capitalReturnedMinor += $capitalReturnMinor;
            $policyWithheldMinor += $withheldMinor;
            $members[] = $row;
        }

        /* THE GATE. Integer comparison. Nothing unbalanced gets past this line.
           EXTENDED, NOT RELAXED: capital is added to BOTH sides. The expected
           total now includes every tambala of contributed savings being handed
           back, so the share-out still has to account for exactly the money it
           claims to distribute — a capital return that did not reconcile would
           throw here just as an unbalanced interest split always has.
           When the toggle is off, $capitalReturnedMinor is 0 and this is the
           identical assertion it has always been.
           Interest withheld under the exit policy is added to the PAID side:
           every tambala of the pool is either handed out or recorded as kept. */
        if ($payoutSumMinor + $policyWithheldMinor !== $poolMinor + $distributedPenaltyMinor + $capitalReturnedMinor) {
            throw new RuntimeException(
                'Cycle payout failed reconciliation; refusing to produce a share-out that does not balance.'
            );
        }

        return [
            'members' => $members,
            'poolMinor' => $poolMinor,
            'penaltyPoolMinor' => $penaltyPoolMinor,
            'shareOutPenalties' => $shareOut,
            'shareOutInterestMethod' => $interestMethod,
            'shareOutReturnsCapital' => $returnsCapital,
            'capitalReturnedMinor' => $capitalReturnedMinor,
            'distributedPenaltyMinor' => $distributedPenaltyMinor,
            'payoutSumMinor' => $payoutSumMinor,
            'policyWithheldMinor' => $policyWithheldMinor,
            'exitPayoutPolicy' => $exitPolicy,
        ];
    }
}

if (!function_exists('cycle_resigned_loan_offsets')) {
    /**
     * D3: what each RESIGNED member still owes on loans, and how much of their
     * gross exit payout is deducted to clear it. Shared by preview and settle so
     * the two can never disagree.
     *
     * The balance is read exactly as repayments.record caps a payment: the live
     * penalty outstanding (compute_loan_penalty, as of today) plus the unpaid
     * interest + principal on the schedule. The offset is min(balance, payout),
     * applied loan by loan, oldest first, and each loan's part is split
     * penalty -> interest -> principal by repayment_allocate(). Never below 0;
     * any shortfall stays on the loan.
     *
     * @param array<string,int> $grossByUid resigned member uid => gross payout (minor)
     * @param bool $forUpdate lock the loan rows (settle, inside its transaction)
     * @return array<string, array{balanceMinor:int, offsetMinor:int, pendingRepayment:bool,
     *               loans:array<int,array<string,mixed>>}>
     *
     * @throws RuntimeException when the group's penalty config cannot be honoured
     *         or an allocation does not reconcile.
     */
    function cycle_resigned_loan_offsets(PDO $pdo, string $groupId, array $grossByUid, bool $forUpdate = false): array
    {
        if ($grossByUid === []) {
            return [];
        }

        $rules = penalty_fetch_rules($pdo, $groupId);

        $loanStmt = $pdo->prepare(
            'SELECT loanId, groupId, loanNumber, borrowerId, borrowerName, status, '
            . 'principalAmount, approvedAmount, repaymentPeriod, totalInterest, totalRepayment, '
            . 'monthlyPayment, amountRepaid, remainingBalance, penaltiesCharged, completedAt '
            . 'FROM loans WHERE groupId = :groupId AND borrowerId = :uid '
            . "AND status IN ('approved', 'disbursed') "
            . 'ORDER BY requestedAt ASC, loanNumber ASC'
            . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $pendingStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM loan_payments WHERE loanId = :loanId AND status = 'pending'"
        );

        $result = [];
        foreach ($grossByUid as $uid => $grossMinor) {
            $payoutLeftMinor = max(0, (int) $grossMinor);
            $entry = ['balanceMinor' => 0, 'offsetMinor' => 0, 'pendingRepayment' => false, 'loans' => []];

            $loanStmt->execute([':groupId' => $groupId, ':uid' => (string) $uid]);
            foreach ($loanStmt->fetchAll() as $loan) {
                $penalty = compute_loan_penalty($loan, $rules);
                $penaltyOutstandingMinor = money_to_minor($penalty['amountOutstanding']);
                // P3-12: rollover interest past the term is part of what is owed.
                $rolloverOutstandingMinor = money_to_minor(
                    compute_loan_rollover($pdo, $loan)['amountOutstanding']
                );

                $schedule = repayment_fetch_schedule($pdo, (string) $loan['loanId']);
                $scheduleOutstandingMinor = 0;
                foreach ($schedule as $row) {
                    $split = repayment_split_instalment($row);
                    $scheduleOutstandingMinor += $split['interestOutstanding'] + $split['principalOutstanding'];
                }

                $balanceMinor = $penaltyOutstandingMinor + $rolloverOutstandingMinor + $scheduleOutstandingMinor;
                if ($balanceMinor <= 0) {
                    continue;
                }

                // A repayment awaiting approval was split against today's
                // schedule; offsetting as well would charge the member twice.
                $pendingStmt->execute([':loanId' => (string) $loan['loanId']]);
                if ((int) $pendingStmt->fetchColumn() > 0) {
                    $entry['pendingRepayment'] = true;
                }

                $offsetMinor = min($balanceMinor, $payoutLeftMinor);
                $payoutLeftMinor -= $offsetMinor;

                $entry['balanceMinor'] += $balanceMinor;
                $entry['offsetMinor'] += $offsetMinor;
                $entry['loans'][] = [
                    'loan' => $loan,
                    'penalty' => $penalty,
                    'balanceMinor' => $balanceMinor,
                    'offsetMinor' => $offsetMinor,
                    'split' => $offsetMinor > 0
                        ? repayment_allocate($offsetMinor, $penaltyOutstandingMinor, $schedule, $rolloverOutstandingMinor)
                        : null,
                ];
            }

            $result[(string) $uid] = $entry;
        }

        return $result;
    }
}

if (!function_exists('cycle_shareout_cash_held')) {
    /**
     * C1(b): the money the group holds NOW, all time, in minor units. The
     * share-out may never hand over more than this.
     *
     *   approved/completed contributions (seed, monthly AND service fees)
     * + approved loan repayments (incl. share-out offsets)
     * + contribution penalties paid (penalty_settlements, loanId IS NULL;
     *   a loan penalty is already inside loan_payments.amount)
     * - money lent: COALESCE(approvedAmount, principalAmount) of every loan
     *   that left the box (approved, disbursed, completed, defaulted - a
     *   defaulted/written-off loan's money left and never came back)
     * - settled cycle payouts (gross) - estates paid (members.exitSettledAmount)
     *
     * HOW IT DIFFERS FROM payments.accountingSummary cashPosition
     * (payments.php ~2840): cashPosition counts loans at principalAmount (what
     * was REQUESTED), this counts what was actually lent (approvedAmount when
     * the loan was approved for less); and it selects contribution penalties
     * as loanId IS NULL where cashPosition uses paymentId IS NOT NULL. Same
     * definition as the test money oracle (tests/lib/scenario.php).
     * DECIMAL SUMs are exact; combined here as integers.
     */
    function cycle_shareout_cash_held(PDO $pdo, string $groupId): int
    {
        $sum = static function (string $sql) use ($pdo, $groupId): int {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([':groupId' => $groupId]);
            return cycle_minor($stmt->fetchColumn());
        };

        $inMinor = $sum(
            'SELECT SUM(amountPaid) FROM payments WHERE groupId = :groupId '
            . "AND approvalStatus IN ('approved', 'completed')"
        )
            + $sum("SELECT SUM(amount) FROM loan_payments WHERE groupId = :groupId AND status = 'approved'")
            + $sum('SELECT SUM(amountPaid) FROM penalty_settlements WHERE groupId = :groupId AND loanId IS NULL');

        $outMinor = $sum(
            'SELECT SUM(COALESCE(approvedAmount, principalAmount)) FROM loans WHERE groupId = :groupId '
            . "AND status IN ('approved', 'disbursed', 'completed', 'defaulted')"
        )
            + $sum("SELECT SUM(payoutAmount) FROM cycle_payouts WHERE groupId = :groupId AND status = 'settled'")
            + $sum('SELECT SUM(exitSettledAmount) FROM members WHERE groupId = :groupId AND exitSettledAmount IS NOT NULL')
            // C3 (S2 item 5): every non-voided group expense, all time.
            + $sum('SELECT SUM(amount) FROM group_expenses WHERE groupId = :groupId AND voidedAt IS NULL');

        return $inMinor - $outMinor;
    }
}

if (!function_exists('cycle_shareout_pending_counts')) {
    /**
     * C8: contributions and loan repayments in the group still awaiting
     * approval. A pending top-up hides the verified savings on its row
     * (payments.php ~3204), so the share-out is not settled while any exist.
     *
     * @return array{payments:int, loanRepayments:int}
     */
    function cycle_shareout_pending_counts(PDO $pdo, string $groupId): array
    {
        $p = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE groupId = :groupId AND approvalStatus = 'pending'");
        $p->execute([':groupId' => $groupId]);
        $l = $pdo->prepare("SELECT COUNT(*) FROM loan_payments WHERE groupId = :groupId AND status = 'pending'");
        $l->execute([':groupId' => $groupId]);

        return ['payments' => (int) $p->fetchColumn(), 'loanRepayments' => (int) $l->fetchColumn()];
    }
}

if (!function_exists('cycle_settled_window')) {
    /**
     * The settle-once check (L7), shared by cycle.settle and cycle.pool: the
     * latest SETTLED window that ends after this cycle's start, or null when
     * the current cycle has not been settled. A null start (no cycle
     * configured) counts any settled window.
     *
     * @return array{cycleStartDate:string, cycleEndDate:string}|null
     */
    function cycle_settled_window(PDO $pdo, string $groupId, ?string $cycleStart): ?array
    {
        $sql = 'SELECT cycleStartDate, cycleEndDate FROM cycle_payouts '
            . "WHERE groupId = :groupId AND status = 'settled'";
        $params = [':groupId' => $groupId];
        if ($cycleStart !== null) {
            $sql .= ' AND cycleEndDate > :cycleStartDate';
            $params[':cycleStartDate'] = $cycleStart;
        }
        $stmt = $pdo->prepare($sql . ' ORDER BY cycleEndDate DESC LIMIT 1');
        $stmt->execute($params);
        $row = $stmt->fetch();

        return $row === false ? null : [
            'cycleStartDate' => (string) $row['cycleStartDate'],
            'cycleEndDate' => (string) $row['cycleEndDate'],
        ];
    }
}

if (!function_exists('cycle_unsettled_estates')) {
    /**
     * Deceased members whose death is dated inside this cycle and whose estate
     * has NOT been settled (decision 2026-12-07: the committee settles an
     * estate before the share-out). They are not in the share-out, so
     * settling the cycle first would share their profit among the survivors
     * and then price the estate on pools already paid out. Settle refuses
     * while any exist; preview and cycle.pool list them as blocking.
     *
     * @return array<int, array{uid:string, fullName:string}>
     */
    function cycle_unsettled_estates(PDO $pdo, string $groupId, ?string $cycleStart, ?string $cycleEnd): array
    {
        $sql = 'SELECT uid, fullName FROM members '
            . "WHERE groupId = ? AND status = 'deceased' AND exitSettledAt IS NULL";
        $params = [$groupId];
        if ($cycleStart !== null) {
            $sql .= ' AND exitDate >= ?';
            $params[] = $cycleStart;
            if ($cycleEnd !== null) {
                $sql .= ' AND exitDate < ?';
                $params[] = $cycleEnd;
            }
        }
        $stmt = $pdo->prepare($sql . ' ORDER BY exitDate ASC');
        $stmt->execute($params);

        return array_map(static function (array $r): array {
            return ['uid' => (string) $r['uid'], 'fullName' => (string) $r['fullName']];
        }, $stmt->fetchAll());
    }
}

if (!class_exists('CycleAdjustmentRefused')) {
    /**
     * D8: a manual payout adjustment that cannot be applied. The handlers
     * answer 422 with the message and change nothing. Deliberately NOT a
     * RuntimeException (engine/ledger faults) or an InvalidArgumentException
     * (money_to_minor on corrupt data), so neither is ever reported as a bad
     * adjustment.
     */
    class CycleAdjustmentRefused extends Exception
    {
    }
}

if (!function_exists('cycle_shareout_compute')) {
    /**
     * THE CYCLE-END SHARE-OUT (owner 2026-12-07, .claude/SHAREOUT_PLAN.md D3,
     * C1-C9, D4, D8). Used ONLY by cycle.payout.preview, cycle.payout.adjust,
     * cycle.settle and cycle.pool. cycle_compute_payout() is unchanged and
     * still serves the lifecycle exit/estate paths (C3).
     *
     * On top of cycle_compute_payout()'s figures:
     *  (a) every NON-resigned member's open loans are cleared in full at
     *      share-out. The balance is read by the same reader as a resigned
     *      member's offset (cycle_resigned_loan_offsets: live penalty +
     *      rollover + unpaid schedule; remaining scheduled interest is charged
     *      in full) and split penalty -> interest -> principal by
     *      repayment_allocate();
     *  (b) those interest parts join the interest pool and are credited to the
     *      borrower's interestPaidMinor (C5: under refund_to_payer the borrower
     *      gets them back); the penalty parts and the CONTRIBUTION penalties
     *      paid this cycle (penalty_settlements, C4) join the penalty pool;
     *  (c) the pools are split by THE one formula, cycle_payout_from_figures();
     *  (d-e) cycle_shareout_net(): gross, loan cleared, net, shortfall, cash.
     * Resigned members keep their exit policy and today's PARTIAL offset (C9);
     * their offset is not added to any pool (kept by the group, reported as
     * keptByGroup.exitOffsetCharges).
     *
     * @param bool $forUpdate lock the loan rows read (settle, in its transaction)
     * @param array $adjustments D8 manual gross adjustments [{uid, amount, reason}]
     *        (senior_admin, checked by the caller); [] = none
     * @throws RuntimeException when anything does not reconcile, or the
     *         penalty/rollover engine cannot price a loan.
     * @throws CycleAdjustmentRefused when an adjustment cannot be applied (422).
     */
    function cycle_shareout_compute(PDO $pdo, string $groupId, bool $forUpdate = false, array $adjustments = []): array
    {
        [$cycleStart, $cycleEnd] = cycle_window($pdo, $groupId);
        $figures = cycle_collect_member_figures($pdo, $groupId, $cycleStart, $cycleEnd, null, true);
        $rules = cycle_fetch_rules($pdo, $groupId);

        // (a) Full clear: an unlimited "payout" makes the reader offset each
        // loan's whole balance, so offsetMinor === balanceMinor per loan.
        $clearAll = [];
        foreach ($figures as $row) {
            if (empty($row['isResigned'])) {
                $clearAll[(string) $row['uid']] = PHP_INT_MAX;
            }
        }
        $clearing = cycle_resigned_loan_offsets($pdo, $groupId, $clearAll, $forUpdate);

        // C4: contribution penalties actually paid in this cycle's window.
        $penSql = 'SELECT uid, SUM(amountPaid) AS total FROM penalty_settlements '
            . 'WHERE groupId = ? AND loanId IS NULL';
        $penParams = [$groupId];
        if ($cycleStart !== null) {
            $penSql .= ' AND settledAt >= ?';
            $penParams[] = $cycleStart;
            if ($cycleEnd !== null) {
                $penSql .= ' AND settledAt < ?';
                $penParams[] = $cycleEnd;
            }
        }
        $penStmt = $pdo->prepare($penSql . ' GROUP BY uid');
        $penStmt->execute($penParams);
        $contribPenaltyByUid = [];
        foreach ($penStmt->fetchAll() as $penRow) {
            $contribPenaltyByUid[(string) $penRow['uid']] = cycle_minor($penRow['total']);
        }

        // (b) Add the cleared parts and contribution penalties to the figures.
        $paidInterestMinor = 0;
        $paidPenaltyMinor = 0;
        $contribPenaltyMinor = 0;
        $clearedInterestMinor = 0;
        $clearedPenaltyMinor = 0;
        foreach ($figures as $i => $row) {
            $uid = (string) $row['uid'];
            $paidInterestMinor += (int) $row['interestPaidMinor'];
            $paidPenaltyMinor += (int) $row['penaltiesPaidMinor'];

            $interestPart = 0;
            $penaltyPart = 0;
            $balanceMinor = 0;
            foreach ($clearing[$uid]['loans'] ?? [] as $part) {
                if ($part['split'] === null || $part['offsetMinor'] !== $part['balanceMinor']) {
                    throw new RuntimeException('A loan could not be read in full for the share-out.');
                }
                $interestPart += $part['split']['interest'];
                $penaltyPart += $part['split']['penalty'];
                $balanceMinor += $part['balanceMinor'];
            }
            $contrib = $contribPenaltyByUid[$uid] ?? 0;

            $figures[$i]['interestPaidInCycleMinor'] = (int) $row['interestPaidMinor'];
            $figures[$i]['clearedInterestMinor'] = $interestPart;
            $figures[$i]['clearedPenaltyMinor'] = $penaltyPart;
            $figures[$i]['contributionPenaltiesPaidMinor'] = $contrib;
            $figures[$i]['interestPaidMinor'] = (int) $row['interestPaidMinor'] + $interestPart;
            $figures[$i]['penaltiesPaidMinor'] = (int) $row['penaltiesPaidMinor'] + $penaltyPart + $contrib;

            $contribPenaltyMinor += $contrib;
            $clearedInterestMinor += $interestPart;
            $clearedPenaltyMinor += $penaltyPart;
        }

        /* ESTATES PAID THIS CYCLE (final review 2026-12-07, decision recorded
           by the main session). lifecycle.settle pays a deceased member's
           estate its profit share mid-cycle, from the pools as they stood
           then; the deceased then drops out of the figures above, so the
           interest and penalties THEY paid are missing from the pools while
           the share they were paid is still inside them. Survivors would
           split money already handed over. So the pools get back what the
           deceased paid in this window and lose the share already paid:
             pool = sharers' paid + cleared + leavers' paid - leavers' share.
           Total profit paid over the cycle = profit received. The estate's
           own payout is untouched. Shares are the ones stored at settle
           (members.exitInterestShare / exitPenaltyShare); an estate settled
           before they were stored is refused, never guessed. */
        $inFigures = [];
        foreach ($figures as $row) {
            $inFigures[(string) $row['uid']] = true;
        }
        $estSql = 'SELECT uid, fullName, exitInterestShare, exitPenaltyShare FROM members '
            . "WHERE groupId = ? AND status = 'deceased' AND exitSettledAt IS NOT NULL";
        $estParams = [$groupId];
        if ($cycleStart !== null) {
            $estSql .= ' AND exitSettledAt >= ?';
            $estParams[] = $cycleStart;
            if ($cycleEnd !== null) {
                $estSql .= ' AND exitSettledAt < ?';
                $estParams[] = $cycleEnd;
            }
        }
        $estStmt = $pdo->prepare($estSql);
        $estStmt->execute($estParams);
        $leaverUids = [];
        $leaverInterestShareMinor = 0;
        $leaverPenaltyShareMinor = 0;
        foreach ($estStmt->fetchAll() as $est) {
            $uid = (string) $est['uid'];
            if (isset($inFigures[$uid])) {
                throw new RuntimeException('A settled estate is also in the share-out; the share-out cannot be computed.');
            }
            if ($est['exitInterestShare'] === null || $est['exitPenaltyShare'] === null) {
                throw new RuntimeException(
                    'The estate of ' . $est['fullName'] . ' was settled this cycle before its interest and penalty '
                    . 'shares were recorded; the share-out cannot be computed.'
                );
            }
            $leaverUids[] = $uid;
            $leaverInterestShareMinor += cycle_minor($est['exitInterestShare']);
            $leaverPenaltyShareMinor += cycle_minor($est['exitPenaltyShare']);
        }
        $leaverInterestPaidMinor = 0;
        $leaverPenaltiesPaidMinor = 0;
        if ($leaverUids !== []) {
            $lpStmt = $pdo->prepare(
                'SELECT SUM(interestPortion) AS interestPaid, SUM(penaltyPortion) AS penaltiesPaid '
                . "FROM loan_payments WHERE groupId = ? AND status = 'approved' "
                . 'AND uid IN (' . implode(', ', array_fill(0, count($leaverUids), '?')) . ')'
                . ($cycleStart !== null ? ' AND paidAt >= ?' . ($cycleEnd !== null ? ' AND paidAt < ?' : '') : '')
            );
            $lpParams = array_merge([$groupId], $leaverUids);
            if ($cycleStart !== null) {
                $lpParams[] = $cycleStart;
                if ($cycleEnd !== null) {
                    $lpParams[] = $cycleEnd;
                }
            }
            $lpStmt->execute($lpParams);
            $lp = $lpStmt->fetch();
            $leaverInterestPaidMinor = cycle_minor($lp['interestPaid'] ?? null);
            $leaverPenaltiesPaidMinor = cycle_minor($lp['penaltiesPaid'] ?? null);
            foreach ($leaverUids as $uid) {
                $leaverPenaltiesPaidMinor += $contribPenaltyByUid[$uid] ?? 0;
            }
        }
        $leaverInterestAdjustMinor = $leaverInterestPaidMinor - $leaverInterestShareMinor;
        $leaverPenaltyAdjustMinor = $leaverPenaltiesPaidMinor - $leaverPenaltyShareMinor;

        // (c) The one formula (its own gate: paid + withheld = pools + capital).
        $payout = cycle_payout_from_figures($figures, $rules, [
            'interestMinor' => $leaverInterestAdjustMinor,
            'penaltyMinor' => $leaverPenaltyAdjustMinor,
        ]);

        // C1(a), the gate EXTENDED: the pools are exactly what was paid this
        // cycle plus what the share-out clears, less the share already paid to
        // estates this cycle - nothing more, nothing less.
        if ($payout['poolMinor'] !== $paidInterestMinor + $clearedInterestMinor
                + $leaverInterestPaidMinor - $leaverInterestShareMinor
            || $payout['penaltyPoolMinor'] !== $paidPenaltyMinor + $contribPenaltyMinor + $clearedPenaltyMinor
                + $leaverPenaltiesPaidMinor - $leaverPenaltyShareMinor) {
            throw new RuntimeException(
                'Cycle payout failed reconciliation; the pools do not match the money behind them.'
            );
        }

        // Service fees are kept by the group (D2/C7): reported, never shared.
        $feeSql = 'SELECT SUM(amountPaid) FROM payments WHERE groupId = ? '
            . "AND approvalStatus IN ('approved', 'completed') AND paymentType = 'service_fee'";
        $feeParams = [$groupId];
        if ($cycleStart !== null) {
            $feeSql .= ' AND paidAt >= ?';
            $feeParams[] = $cycleStart;
            if ($cycleEnd !== null) {
                $feeSql .= ' AND paidAt < ?';
                $feeParams[] = $cycleEnd;
            }
        }
        $feeStmt = $pdo->prepare($feeSql);
        $feeStmt->execute($feeParams);

        $payout['cycleStart'] = $cycleStart;
        $payout['cycleEnd'] = $cycleEnd;
        $payout['interestPaidInCycleMinor'] = $paidInterestMinor;
        $payout['clearedInterestMinor'] = $clearedInterestMinor;
        $payout['clearedPenaltyMinor'] = $clearedPenaltyMinor;
        $payout['contributionPenaltiesMinor'] = $contribPenaltyMinor;
        $payout['serviceFeesKeptMinor'] = cycle_minor($feeStmt->fetchColumn());
        // Estates settled this cycle: what they paid in, and the profit share
        // already handed to them (paid out, so not part of keptByGroup).
        $payout['leaverInterestPaidMinor'] = $leaverInterestPaidMinor;
        $payout['leaverPenaltiesPaidMinor'] = $leaverPenaltiesPaidMinor;
        $payout['leaverInterestShareMinor'] = $leaverInterestShareMinor;
        $payout['leaverPenaltyShareMinor'] = $leaverPenaltyShareMinor;
        // Blocking: estates dated in this cycle and not yet settled.
        $payout['unsettledEstates'] = cycle_unsettled_estates($pdo, $groupId, $cycleStart, $cycleEnd);

        return cycle_shareout_net($pdo, $groupId, $payout, $clearing, $forUpdate, $adjustments);
    }
}

if (!function_exists('cycle_shareout_apply_adjustments')) {
    /**
     * D8 MANUAL PAYOUT ADJUSTMENT (owner 2026-12-07): the senior admin sets a
     * member's GROSS payout; the group total never changes. The difference
     * (computed - new, over the pinned members) is spread EQUALLY over the
     * sharers who were not pinned, by floor division so the remainder is
     * always a +1 tambala to the earliest joiners (D6; figures are joinedAt
     * ASC). Pure: no database.
     *
     * Only SHARERS (members in the profit split: everyone except a resigned
     * member under principal_only / none, who is paid by the exit policy) can
     * be pinned or take part of the spread. Recorded assumption.
     *
     * Every row gets payoutComputedMinor (the formula's gross); pinned rows get
     * adjustmentReason. The net/loan checks follow in cycle_shareout_net().
     *
     * @param array $adjustments [{uid, amount, reason}] as received
     * @throws CycleAdjustmentRefused (422, nothing changed)
     * @throws RuntimeException when the total moved (cannot happen by construction)
     */
    function cycle_shareout_apply_adjustments(array $payout, array $adjustments): array
    {
        if ($adjustments === []) {
            return $payout;
        }
        if (array_keys($adjustments) !== range(0, count($adjustments) - 1)) {
            throw new CycleAdjustmentRefused('adjustments must be a list of {uid, amount, reason}.');
        }

        $indexByUid = [];
        $isSharer = [];
        foreach ($payout['members'] as $i => $row) {
            $indexByUid[(string) $row['uid']] = $i;
            $isSharer[$i] = empty($row['isResigned']) || $payout['exitPayoutPolicy'] === 'principal_plus_share';
        }

        $pinned = [];
        foreach ($adjustments as $adj) {
            if (!is_array($adj) || !isset($adj['uid']) || !is_scalar($adj['uid'])) {
                throw new CycleAdjustmentRefused('Each adjustment needs a uid, an amount and a reason.');
            }
            $uid = (string) $adj['uid'];
            if (!isset($indexByUid[$uid])) {
                throw new CycleAdjustmentRefused('An adjustment names a member who is not in this share-out.');
            }
            $i = $indexByUid[$uid];
            $name = (string) $payout['members'][$i]['fullName'];
            if (isset($pinned[$i])) {
                throw new CycleAdjustmentRefused($name . ' is adjusted more than once.');
            }
            if (!$isSharer[$i]) {
                throw new CycleAdjustmentRefused($name . ' is paid by the exit policy and cannot be adjusted.');
            }
            $raw = is_scalar($adj['amount'] ?? null) ? trim((string) $adj['amount']) : '';
            if ($raw === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $raw)) {
                throw new CycleAdjustmentRefused(
                    'The adjusted amount for ' . $name . ' must be a positive amount with at most 2 decimals.'
                );
            }
            $reason = is_string($adj['reason'] ?? null) ? trim($adj['reason']) : '';
            if ($reason === '') {
                throw new CycleAdjustmentRefused('The adjustment for ' . $name . ' needs a reason.');
            }
            if (strlen($reason) > 255) {
                throw new CycleAdjustmentRefused('The reason for ' . $name . ' is longer than 255 characters.');
            }
            $pinned[$i] = ['amountMinor' => money_to_minor($raw), 'reason' => $reason];
        }

        if ($pinned === []) {
            return $payout;
        }

        $free = [];
        foreach ($payout['members'] as $i => $row) {
            if ($isSharer[$i] && !isset($pinned[$i])) {
                $free[] = $i;
            }
        }
        if ($free === []) {
            throw new CycleAdjustmentRefused(
                'Every member is adjusted, so the difference has nowhere to go. Leave at least one member unadjusted.'
            );
        }

        $totalBeforeMinor = 0;
        $differenceMinor = 0;
        foreach ($payout['members'] as $i => $row) {
            $computedMinor = (int) $row['payoutMinor'];
            $totalBeforeMinor += $computedMinor;
            $payout['members'][$i]['payoutComputedMinor'] = $computedMinor;
            $payout['members'][$i]['adjustmentReason'] = null;
            $payout['members'][$i]['adjusted'] = false;
            if (isset($pinned[$i])) {
                $differenceMinor += $computedMinor - $pinned[$i]['amountMinor'];
                $payout['members'][$i]['payoutMinor'] = $pinned[$i]['amountMinor'];
                $payout['members'][$i]['adjustmentReason'] = $pinned[$i]['reason'];
                $payout['members'][$i]['adjusted'] = true;
            }
        }

        // Floor division: base * k + remainder === difference, 0 <= remainder < k.
        $k = count($free);
        $baseMinor = intdiv($differenceMinor, $k);
        if ($differenceMinor % $k < 0) {
            $baseMinor--;
        }
        $remainderMinor = $differenceMinor - $baseMinor * $k;
        foreach ($free as $pos => $i) {
            $payout['members'][$i]['payoutMinor'] = (int) $payout['members'][$i]['payoutMinor']
                + $baseMinor + ($pos < $remainderMinor ? 1 : 0);
        }

        $totalAfterMinor = 0;
        foreach ($payout['members'] as $row) {
            if ((int) $row['payoutMinor'] < 0) {
                throw new CycleAdjustmentRefused(
                    'This adjustment would take ' . $row['fullName'] . '\'s payout below 0.'
                );
            }
            $totalAfterMinor += (int) $row['payoutMinor'];
        }
        // The group total never changes (by construction; asserted).
        if ($totalAfterMinor !== $totalBeforeMinor || $totalAfterMinor !== $payout['payoutSumMinor']) {
            throw new RuntimeException('Cycle payout failed reconciliation; an adjustment changed the total.');
        }
        $payout['adjusted'] = true;

        return $payout;
    }
}

if (!function_exists('cycle_shareout_net')) {
    /**
     * (d-e) From each member's GROSS payout (payoutMinor) to what is handed
     * over. D8 adjustments of the gross figures are applied first, here, so
     * preview and settle run exactly the same step.
     *
     *   non-resigned: loanCleared = the whole balance; net = gross - balance;
     *                 gross < balance is a SHORTFALL (settle refuses). With
     *                 adjustments, any net below 0 refuses the adjustment (422).
     *   resigned:     today's partial offset, min(balance, gross) (C9). The
     *                 interest and penalty it collects stay with the group and
     *                 are reported in keptByGroup (exitOffsetCharges).
     * Then the cash check (C1 b): held now - sum(net) must be >= 0.
     *
     * @param array $clearing cycle_resigned_loan_offsets() for the non-resigned
     * @throws CycleAdjustmentRefused
     */
    function cycle_shareout_net(
        PDO $pdo,
        string $groupId,
        array $payout,
        array $clearing,
        bool $forUpdate,
        array $adjustments = []
    ): array {
        $payout['adjusted'] = false;
        $payout = cycle_shareout_apply_adjustments($payout, $adjustments);

        $grossResigned = [];
        foreach ($payout['members'] as $row) {
            if (!empty($row['isResigned'])) {
                $grossResigned[(string) $row['uid']] = (int) $row['payoutMinor'];
            }
        }
        $resignedOffsets = cycle_resigned_loan_offsets($pdo, $groupId, $grossResigned, $forUpdate);

        $grossSumMinor = 0;
        $offsetSumMinor = 0;
        $netSumMinor = 0;
        $contributedSumMinor = 0;
        $exitOffsetChargesMinor = 0;
        $shortfalls = [];
        foreach ($payout['members'] as $i => $row) {
            $uid = (string) $row['uid'];
            $grossMinor = (int) $row['payoutMinor'];
            if (!empty($row['isResigned'])) {
                $entry = $resignedOffsets[$uid] ?? null;
                $offsetMinor = $entry !== null ? $entry['offsetMinor'] : 0;
                foreach ($entry['loans'] ?? [] as $part) {
                    if ($part['split'] !== null) {
                        $exitOffsetChargesMinor += $part['split']['interest'] + $part['split']['penalty'];
                    }
                }
            } else {
                // null when the member owes nothing (shown as "no loan").
                $entry = isset($clearing[$uid]) && $clearing[$uid]['balanceMinor'] > 0 ? $clearing[$uid] : null;
                $offsetMinor = $entry !== null ? $entry['balanceMinor'] : 0;
                if ($offsetMinor > $grossMinor) {
                    if ($payout['adjusted']) {
                        throw new CycleAdjustmentRefused(
                            'With these adjustments ' . $row['fullName'] . '\'s payout ('
                            . money_from_minor($grossMinor) . ') would be below the loan balance cleared from it ('
                            . money_from_minor($offsetMinor) . ').'
                        );
                    }
                    $shortfalls[] = [
                        'uid' => $uid,
                        'fullName' => $row['fullName'],
                        'owesMinor' => $offsetMinor,
                        'payoutMinor' => $grossMinor,
                        'shortByMinor' => $offsetMinor - $grossMinor,
                    ];
                }
            }

            $payout['members'][$i]['loanEntry'] = $entry;
            $payout['members'][$i]['loanBalanceMinor'] = $entry !== null ? $entry['balanceMinor'] : null;
            $payout['members'][$i]['loanOffsetMinor'] = $offsetMinor;
            $payout['members'][$i]['netMinor'] = $grossMinor - $offsetMinor;
            $payout['members'][$i]['loanRepaymentPending'] = $entry !== null && $entry['pendingRepayment'];
            if (!array_key_exists('payoutComputedMinor', $payout['members'][$i])) {
                $payout['members'][$i]['payoutComputedMinor'] = null;
                $payout['members'][$i]['adjustmentReason'] = null;
                $payout['members'][$i]['adjusted'] = false;
            }

            $grossSumMinor += $grossMinor;
            $offsetSumMinor += $offsetMinor;
            $netSumMinor += $grossMinor - $offsetMinor;
            $contributedSumMinor += (int) $row['contributedMinor'];
        }

        // Gross = net handed over + loans cleared, to the tambala.
        if ($grossSumMinor !== $payout['payoutSumMinor'] || $netSumMinor + $offsetSumMinor !== $grossSumMinor) {
            throw new RuntimeException('Cycle payout failed reconciliation; net and loans cleared do not make up the gross.');
        }

        $heldNowMinor = cycle_shareout_cash_held($pdo, $groupId);

        $payout['loanOffsetSumMinor'] = $offsetSumMinor;
        $payout['netSumMinor'] = $netSumMinor;
        $payout['shortfalls'] = $shortfalls;
        $payout['penaltiesNotSharedMinor'] = $payout['penaltyPoolMinor'] - $payout['distributedPenaltyMinor'];
        $payout['capitalNotReturnedMinor'] = $contributedSumMinor - $payout['capitalReturnedMinor'];
        // Interest + penalty a resigned member's exit offset collects: kept by
        // the group, not pooled (C9 keeps today's resigned offset unchanged).
        $payout['exitOffsetChargesMinor'] = $exitOffsetChargesMinor;
        $payout['heldNowMinor'] = $heldNowMinor;
        $payout['leftAfterMinor'] = $heldNowMinor - $netSumMinor;
        $payout['cashSufficient'] = $heldNowMinor - $netSumMinor >= 0;

        return $payout;
    }
}

if (!function_exists('cycle_equity')) {
    /**
     * GET action=cycle.equity — the borrowing-equity view.
     *
     * This is what an admin reads to decide WHO NEEDS A FORCED LOAN, so members are
     * sorted by shortfall against the per-cycle borrowing target, largest shortfall
     * first: the people most behind are at the top, which is the entire point of
     * the view.
     */
    function cycle_equity(): void
    {
        $groupId = cycle_require_group_id((string) ($_GET['groupId'] ?? ''));

        require_role($groupId, ['admin', 'senior_admin', 'treasurer']);

        $pdo = getDbConnection();
        $rules = cycle_fetch_rules($pdo, $groupId);

        $rawTarget = $rules['loanRulesMinCycleLoanAmount'] ?? null;
        $targetMinor = cycle_minor($rawTarget);
        $hasTarget = $rawTarget !== null && $rawTarget !== '';

        [$cycleStart, $cycleEnd] = cycle_window($pdo, $groupId);
        $figures = cycle_collect_member_figures($pdo, $groupId, $cycleStart, $cycleEnd);

        $poolMinor = 0;
        $penaltyPoolMinor = 0;
        $borrowedTotalMinor = 0;
        $members = [];

        foreach ($figures as $row) {
            $poolMinor += $row['interestPaidMinor'];
            $penaltyPoolMinor += $row['penaltiesPaidMinor'];
            $borrowedTotalMinor += $row['borrowedMinor'];

            // Interest committed by the member's loans but not yet handed over.
            $owedMinor = $row['interestCommittedMinor'] - $row['interestPaidMinor'];

            // Shortfall against the group's per-cycle borrowing target. No target
            // configured => no shortfall; the group has not set one to measure against.
            $shortfallMinor = 0;
            if ($hasTarget) {
                $shortfallMinor = max(0, $targetMinor - $row['borrowedMinor']);
            }

            $members[] = [
                'uid' => $row['uid'],
                'fullName' => $row['fullName'],
                'role' => $row['role'],
                'totalContributed' => money_from_minor($row['contributedMinor']),
                'totalBorrowed' => money_from_minor($row['borrowedMinor']),
                'totalInterestPaid' => money_from_minor($row['interestPaidMinor']),
                'interestOwed' => money_from_minor($owedMinor),
                'shortfallVsTarget' => money_from_minor($shortfallMinor),
                'needsForcedLoan' => $shortfallMinor > 0,
                // Sort key only; not part of the money contract.
                '_shortfallMinor' => $shortfallMinor,
            ];
        }

        // Most-behind first — the whole purpose of this view.
        usort($members, static function (array $a, array $b): int {
            return $b['_shortfallMinor'] <=> $a['_shortfallMinor'];
        });

        foreach ($members as $i => $row) {
            unset($members[$i]['_shortfallMinor']);
        }

        $memberCount = count($members);
        $averageBorrowedMinor = $memberCount > 0
            ? money_div_round_half_up($borrowedTotalMinor, $memberCount)
            : 0;
        $averageInterestPaidMinor = $memberCount > 0
            ? money_div_round_half_up($poolMinor, $memberCount)
            : 0;

        json_response([
            'groupId' => $groupId,
            'members' => $members,
            'summary' => [
                'memberCount' => $memberCount,
                'groupInterestPool' => money_from_minor($poolMinor),
                // Reported here for visibility only; the equity view distributes nothing.
                'groupPenaltyPool' => money_from_minor($penaltyPoolMinor),
                'totalBorrowed' => money_from_minor($borrowedTotalMinor),
                'averageBorrowed' => money_from_minor($averageBorrowedMinor),
                'averageInterestPaid' => money_from_minor($averageInterestPaidMinor),
                'minCycleLoanAmount' => $hasTarget ? money_from_minor($targetMinor) : null,
            ],
        ]);
    }
}

if (!function_exists('forced_loans_preview')) {
    /**
     * GET action=cycle.forced.preview — the tentative compulsory-loan list.
     *
     * THIS IS A PREVIEW ONLY. It computes who is behind the group's forced-loan
     * target and by how much; it originates NOTHING. An admin who wants to act
     * on this list still goes through the existing loans.force endpoint by hand.
     *
     * forcedLoansEnabled is a per-group opt-in (migration 009). When it is off,
     * the feature does not exist for this group and no target is computed at
     * all — this mirrors cycle_equity()'s "no target => no shortfall" posture,
     * just gated one level higher by the toggle.
     *
     * TARGET, by method:
     *   fixed_amount           -> group_rules.loanRulesMinCycleLoanAmount
     *   percentage_of_highest  -> the highest single active member's cycle
     *                             borrowing * forcedLoansPercentageOfHighest / 100,
     *                             rounded half-up in integer minor units.
     *
     * Either method can have no target configured (null column) — the response
     * then reports enabled:true with target:null and an empty member list, same
     * shape cycle_equity() uses when loanRulesMinCycleLoanAmount is unset.
     */
    function forced_loans_preview(): void
    {
        $groupId = cycle_require_group_id((string) ($_GET['groupId'] ?? ''));

        require_role($groupId, ['admin', 'senior_admin', 'treasurer']);

        $pdo = getDbConnection();
        $rules = cycle_fetch_rules($pdo, $groupId);

        $enabled = $rules !== null && (int) ($rules['forcedLoansEnabled'] ?? 0) === 1;
        if (!$enabled) {
            json_response([
                'groupId' => $groupId,
                'enabled' => false,
                'members' => [],
            ]);
            return;
        }

        $method = (string) ($rules['forcedLoansMethod'] ?? 'fixed_amount');

        [$cycleStart, $cycleEnd] = cycle_window($pdo, $groupId);
        $figures = cycle_collect_member_figures($pdo, $groupId, $cycleStart, $cycleEnd);

        $targetMinor = null;

        if ($method === 'fixed_amount') {
            $rawTarget = $rules['loanRulesMinCycleLoanAmount'] ?? null;
            if ($rawTarget !== null && $rawTarget !== '') {
                $targetMinor = cycle_minor($rawTarget);
            }
        } else {
            // percentage_of_highest
            $rawPercentage = $rules['forcedLoansPercentageOfHighest'] ?? null;
            if ($rawPercentage !== null && $rawPercentage !== '') {
                $maxBorrowedMinor = 0;
                foreach ($figures as $row) {
                    $maxBorrowedMinor = max($maxBorrowedMinor, $row['borrowedMinor']);
                }

                $percentageHundredths = money_rate_to_hundredths((string) $rawPercentage);
                $targetMinor = money_div_round_half_up(
                    $maxBorrowedMinor * $percentageHundredths,
                    10000
                );
            }
        }

        if ($targetMinor === null) {
            json_response([
                'groupId' => $groupId,
                'enabled' => true,
                'method' => $method,
                'target' => null,
                'note' => 'No forced-loan target is configured for this method; nothing to preview.',
                'members' => [],
            ]);
            return;
        }

        $members = [];
        $totalShortfallMinor = 0;
        foreach ($figures as $row) {
            $shortfallMinor = max(0, $targetMinor - $row['borrowedMinor']);
            $totalShortfallMinor += $shortfallMinor;
            $members[] = [
                'uid' => $row['uid'],
                'fullName' => $row['fullName'],
                'borrowed' => money_from_minor($row['borrowedMinor']),
                'shortfall' => money_from_minor($shortfallMinor),
                // Sort key only; not part of the money contract.
                '_shortfallMinor' => $shortfallMinor,
            ];
        }

        usort($members, static function (array $a, array $b): int {
            return $b['_shortfallMinor'] <=> $a['_shortfallMinor'];
        });

        foreach ($members as $i => $row) {
            unset($members[$i]['_shortfallMinor']);
        }

        json_response([
            'groupId' => $groupId,
            'enabled' => true,
            'method' => $method,
            'target' => money_from_minor($targetMinor),
            'members' => $members,
            'totalShortfall' => money_from_minor($totalShortfallMinor),
        ]);
    }
}

if (!function_exists('cycle_payout_preview')) {
    /**
     * GET action=cycle.payout.preview — computes the share-out and WRITES NOTHING.
     *
     * The response carries both totals and a `balances` flag so the admin can see
     * with their own eyes that the payouts reconcile to the interest pool before
     * anyone signs off on settling.
     */
    function cycle_payout_preview(): void
    {
        $groupId = cycle_require_group_id((string) ($_GET['groupId'] ?? ''));

        require_role($groupId, ['admin', 'senior_admin', 'treasurer']);

        cycle_payout_preview_respond($groupId, []);
    }
}

if (!function_exists('cycle_payout_adjust_preview')) {
    /**
     * POST action=cycle.payout.adjust — D8: the same preview with the senior
     * admin's manual gross adjustments applied ({groupId, adjustments:
     * [{uid, amount, reason}]}). WRITES NOTHING; cycle.settle takes the same
     * adjustments and runs the same function. A separate POST action because
     * the router has one method per action and the page reads
     * cycle.payout.preview with GET.
     */
    function cycle_payout_adjust_preview(): void
    {
        $body = read_json_body();
        $groupId = cycle_require_group_id((string) ($body['groupId'] ?? ''));

        require_role($groupId, ['senior_admin']);

        $adjustments = $body['adjustments'] ?? [];
        if (!is_array($adjustments)) {
            json_error('adjustments must be a list of {uid, amount, reason}.', 422);
        }

        cycle_payout_preview_respond($groupId, $adjustments);
    }
}

if (!function_exists('cycle_shareout_compute_or_fail')) {
    /**
     * cycle_shareout_compute() for the read endpoints. A pool that does not
     * reconcile is rethrown (masked as a 500 by the front controller; an
     * unbalanced share-out is never shown); a loan the penalty/rollover engine
     * cannot price is a 501, as before; a refused adjustment is a 422.
     */
    function cycle_shareout_compute_or_fail(PDO $pdo, string $groupId, array $adjustments = []): array
    {
        try {
            return cycle_shareout_compute($pdo, $groupId, false, $adjustments);
        } catch (CycleAdjustmentRefused $e) {
            json_error($e->getMessage(), 422);
        } catch (RuntimeException $e) {
            if (strpos($e->getMessage(), 'Cycle payout failed reconciliation') === 0) {
                throw $e;
            }
            json_error($e->getMessage(), 501);
        }
    }
}

if (!function_exists('cycle_payout_preview_respond')) {
    /**
     * The preview response (GET cycle.payout.preview and POST
     * cycle.payout.adjust): the share-out settle will write (SHAREOUT_PLAN
     * D3/C1-C9, D8): every non-resigned member's loan cleared from their payout.
     * The caller has already checked the role.
     */
    function cycle_payout_preview_respond(string $groupId, array $adjustments): void
    {
        $pdo = getDbConnection();
        $computed = cycle_shareout_compute_or_fail($pdo, $groupId, $adjustments);
        $pending = cycle_shareout_pending_counts($pdo, $groupId);

        $members = [];
        foreach ($computed['members'] as $row) {
            $offset = $row['loanEntry'];
            $offsetMinor = (int) $row['loanOffsetMinor'];
            $members[] = [
                'uid' => $row['uid'],
                'fullName' => $row['fullName'],
                // A terminated member is still paid at cycle end, but the admin
                // may pay less than the computed figure. Flagged so the row is
                // visibly different from an ordinary member's.
                'status' => $row['status'] ?? 'active',
                'isTerminated' => ($row['status'] ?? 'active') === 'terminated',
                'totalContributed' => money_from_minor($row['contributedMinor']),
                'totalBorrowed' => money_from_minor($row['borrowedMinor']),
                'totalInterestPaid' => money_from_minor($row['interestPaidMinor']),
                'totalPenaltiesPaid' => money_from_minor($row['penaltiesPaidMinor']),
                // The components of the payout, shown separately so a member can
                // see exactly why they are owed what they are owed. Capital is
                // their own savings coming back, not something they earned —
                // conflating it with the dividend would misdescribe both.
                'capitalReturn' => money_from_minor($row['capitalReturnMinor']),
                'interestRefund' => money_from_minor($row['interestRefundMinor']),
                'penaltyShare' => money_from_minor($row['penaltyShareMinor']),
                'payoutAmount' => money_from_minor($row['payoutMinor']),
                // A member who resigned this cycle is paid by the group's exit
                // policy; anything the policy keeps back is shown, not hidden.
                'isResigned' => !empty($row['isResigned']),
                'exitPayoutPolicy' => $row['exitPayoutPolicy'],
                'payoutWithheld' => money_from_minor($row['policyWithheldMinor']),
                // D3: payoutAmount stays GROSS; the loan balance (principal +
                // interest + penalty, as of today) is deducted from it and
                // netPayout is the cash handed over. Non-resigned members'
                // loans are cleared in full (a gross below the balance is a
                // shortfall, listed in summary.shortfalls, and netPayout is
                // then negative); a resigned member's offset is capped at
                // their payout. loanBalance is null when there is nothing to
                // clear (a resigned member always has an entry).
                'loanBalance' => $offset !== null ? money_from_minor($offset['balanceMinor']) : null,
                'loanOffset' => money_from_minor($offsetMinor),
                'netPayout' => money_from_minor((int) $row['netMinor']),
                // Settle refuses while a repayment on that loan awaits approval.
                'loanRepaymentPending' => (bool) $row['loanRepaymentPending'],
                // Where this member's pool figures came from (C4/C5).
                'interestPaidInCycle' => money_from_minor((int) $row['interestPaidInCycleMinor']),
                'interestClearedAtShareOut' => money_from_minor((int) $row['clearedInterestMinor']),
                'penaltyClearedAtShareOut' => money_from_minor((int) $row['clearedPenaltyMinor']),
                'contributionPenaltiesPaid' => money_from_minor((int) $row['contributionPenaltiesPaidMinor']),
                // D8: the formula's gross before the owner's adjustment (null
                // when nothing was adjusted) and the reason on pinned rows.
                'payoutComputed' => $row['payoutComputedMinor'] === null
                    ? null : money_from_minor((int) $row['payoutComputedMinor']),
                'adjusted' => (bool) $row['adjusted'],
                'adjustmentReason' => $row['adjustmentReason'],
            ];
        }

        // Capital handed back counts toward what the share-out must account for.
        $expectedMinor = $computed['poolMinor'] + $computed['distributedPenaltyMinor']
            + $computed['capitalReturnedMinor'];

        json_response([
            'groupId' => $groupId,
            'members' => $members,
            'summary' => [
                'memberCount' => count($members),
                'groupInterestPool' => money_from_minor($computed['poolMinor']),
                // Always reported, even when it is not distributed.
                'groupPenaltyPool' => money_from_minor($computed['penaltyPoolMinor']),
                'shareOutPenalties' => $computed['shareOutPenalties'],
                // Which interest rule produced these figures, so the page can
                // label the column honestly instead of always saying "refund".
                'shareOutInterestMethod' => $computed['shareOutInterestMethod'],
                'shareOutReturnsCapital' => $computed['shareOutReturnsCapital'],
                'capitalReturned' => money_from_minor($computed['capitalReturnedMinor']),
                'distributedPenalties' => money_from_minor($computed['distributedPenaltyMinor']),
                'totalPayout' => money_from_minor($computed['payoutSumMinor']),
                'exitPayoutPolicy' => $computed['exitPayoutPolicy'],
                'totalWithheld' => money_from_minor($computed['policyWithheldMinor']),
                // Loans cleared out of payouts (D3), and the cash actually
                // handed over (totalPayout - totalLoanOffset).
                'totalLoanOffset' => money_from_minor($computed['loanOffsetSumMinor']),
                'totalNetPayout' => money_from_minor($computed['netSumMinor']),
                'balances' => $computed['payoutSumMinor'] + $computed['policyWithheldMinor'] === $expectedMinor,
                // What the pools are made of (C4/C5).
                'interestPaidInCycle' => money_from_minor($computed['interestPaidInCycleMinor']),
                'interestClearedAtShareOut' => money_from_minor($computed['clearedInterestMinor']),
                'penaltiesClearedAtShareOut' => money_from_minor($computed['clearedPenaltyMinor']),
                'contributionPenaltiesPaid' => money_from_minor($computed['contributionPenaltiesMinor']),
                // Estates settled this cycle: the interest/penalties they paid
                // join the pools, the share already paid to them leaves them.
                'estatesPaidThisCycle' => [
                    'interestTheyPaid' => money_from_minor($computed['leaverInterestPaidMinor']),
                    'penaltiesTheyPaid' => money_from_minor($computed['leaverPenaltiesPaidMinor']),
                    'interestShareAlreadyPaid' => money_from_minor($computed['leaverInterestShareMinor']),
                    'penaltyShareAlreadyPaid' => money_from_minor($computed['leaverPenaltyShareMinor']),
                ],
                // C1(b) cash: held now (all time), to pay out (net), kept by
                // the group, and left after the share-out (held - net).
                'heldNow' => money_from_minor($computed['heldNowMinor']),
                'toPayOut' => money_from_minor($computed['netSumMinor']),
                'keptByGroup' => [
                    'serviceFees' => money_from_minor($computed['serviceFeesKeptMinor']),
                    'penaltiesNotShared' => money_from_minor($computed['penaltiesNotSharedMinor']),
                    'capitalNotReturned' => money_from_minor($computed['capitalNotReturnedMinor']),
                    'withheld' => money_from_minor($computed['policyWithheldMinor']),
                    // Interest + penalty collected by resigned members' exit
                    // offsets: not pooled (C9), kept by the group.
                    'exitOffsetCharges' => money_from_minor($computed['exitOffsetChargesMinor']),
                ],
                'leftAfter' => money_from_minor($computed['leftAfterMinor']),
                'cashSufficient' => $computed['cashSufficient'],
                // D3: members whose payout does not cover their loan; settle
                // is refused until the member or guarantor pays the rest.
                'shortfalls' => array_map(static function (array $s): array {
                    return [
                        'uid' => $s['uid'],
                        'fullName' => $s['fullName'],
                        'owes' => money_from_minor($s['owesMinor']),
                        'payout' => money_from_minor($s['payoutMinor']),
                        'shortBy' => money_from_minor($s['shortByMinor']),
                    ];
                }, $computed['shortfalls']),
                // C8: settle is refused while any of these await approval.
                'pendingPayments' => $pending['payments'],
                'pendingLoanRepayments' => $pending['loanRepayments'],
                'adjusted' => $computed['adjusted'],
                // Deceased members of this cycle whose estate is not settled:
                // settle is refused until each estate is settled.
                'unsettledEstates' => $computed['unsettledEstates'],
                'canSettle' => $computed['shortfalls'] === [] && $computed['cashSufficient']
                    && $pending['payments'] === 0 && $pending['loanRepayments'] === 0
                    && $computed['unsettledEstates'] === [],
            ],
        ]);
    }
}

if (!function_exists('cycle_settle')) {
    /**
     * POST action=cycle.settle — records the final share-out.
     *
     * SENIOR ADMIN ONLY. Not admin, not treasurer. Settling pays out real money and
     * is not reversible through this API, so it sits at the highest privilege and
     * additionally demands an explicit confirm:true acknowledgement.
     *
     * WHAT THIS DOES AND DOES NOT DO: it records WHAT IS OWED to each member. The
     * treasurer hands over the cash physically. The app never moves money.
     */
    function cycle_settle(): void
    {
        $body = read_json_body();
        $groupId = cycle_require_group_id((string) ($body['groupId'] ?? ''));
        $confirm = $body['confirm'] ?? null;

        // Deliberately strict: a truthy string or 1 is not an acknowledgement.
        if ($confirm !== true) {
            json_error('confirm must be true to settle a cycle.', 422);
        }

        /* DISCRETIONARY OVERRIDES on TERMINATED members only.
           Owner's rule: a terminated member is paid at cycle end "at admins
           discretion as they can also get paid only what they are entitled to
           based on terms". So the admin may pay less than the computed figure.

           Shape: overrides = [{uid, amount, reason}, …]. Anything withheld
           STAYS WITH THE GROUP (owner's decision, 2026-08-09) and is written to
           cycle_payouts.payoutWithheld — money that is withheld but not recorded
           is money that cannot be accounted for afterwards.

           Restricted to terminated members deliberately: this is not a general
           power to alter what an ordinary member is owed. */
        $overrides = [];
        if (isset($body['overrides'])) {
            if (!is_array($body['overrides'])) {
                json_error('overrides must be a list.', 422);
            }
            foreach ($body['overrides'] as $o) {
                if (!is_array($o) || !isset($o['uid'])) {
                    json_error('Each override needs a uid and an amount.', 422);
                }
                $overrides[(string) $o['uid']] = [
                    'amount' => trim((string) ($o['amount'] ?? '')),
                    'reason' => trim((string) ($o['reason'] ?? '')),
                ];
            }
        }

        // D8: the owner's manual gross adjustments, validated by the same
        // function the preview runs (cycle_shareout_apply_adjustments).
        $adjustments = $body['adjustments'] ?? [];
        if (!is_array($adjustments)) {
            json_error('adjustments must be a list of {uid, amount, reason}.', 422);
        }

        $caller = require_role($groupId, ['senior_admin']);

        $pdo = getDbConnection();

        // Every refusal below happens inside the transaction: roll it back
        // (releasing the group lock) before answering.
        $fail = static function (string $message, int $code) use ($pdo): void {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            json_error($message, $code);
        };

        /* D6: ONE settle at a time per group. The groups row is locked FOR
           UPDATE before the "already settled" check, so a second, concurrent
           settle waits here and then sees the first one's rows. Check, compute
           and insert are one transaction. */
        $pdo->beginTransaction();
        try {
            $lockStmt = $pdo->prepare('SELECT groupId FROM `groups` WHERE groupId = :groupId FOR UPDATE');
            $lockStmt->execute([':groupId' => $groupId]);
            if ($lockStmt->fetch() === false) {
                $fail('Group not found.', 404);
            }

            $rules = cycle_fetch_rules($pdo, $groupId);
            if ($rules === null || empty($rules['cycleDurationStartDate'])) {
                $fail('This group has no cycle configured; a cycle cannot be settled.', 409);
            }

            $cycleStartDate = (string) $rules['cycleDurationStartDate'];
            $cycleEndDate = $rules['cycleDurationEndDate'] !== null && $rules['cycleDurationEndDate'] !== ''
                ? (string) $rules['cycleDurationEndDate']
                : null;

            // A cycle set by months has no end date (the column defaults to NULL).
            // cycle_compute_payout() then sums the open window up to now, so the
            // cycle is settled AS OF NOW, and that moment is what gets recorded as
            // its end. The DB clock is used so it matches settledAt (NOW() below)
            // and every paidAt (also NOW(); the session zone is Malawi time,
            // config/database.php), so a repayment lands on exactly one side.
            if ($cycleEndDate === null) {
                $cycleEndDate = (string) $pdo->query('SELECT NOW()')->fetchColumn();
            }

            /* A cycle must never be settled twice — the second settlement would pay
               the interest pool out a second time. L7: keyed on what was actually
               settled, not on today's cycleDurationStartDate. Moving the start
               date (back, or to anywhere inside a settled window) must not open a
               second settle of money already paid out, so ANY settled window that
               ends after this cycle's start blocks it. A next cycle starts at or
               after the previous settled end (windows are end-exclusive). */
            if (cycle_settled_window($pdo, $groupId, $cycleStartDate) !== null) {
                $fail('This cycle has already been settled.', 409);
            }

            // C8: nothing awaiting approval. A pending top-up hides savings
            // already verified on its row, and a pending loan repayment was
            // split against today's schedule (clearing too would charge twice).
            $pending = cycle_shareout_pending_counts($pdo, $groupId);
            if ($pending['payments'] > 0 || $pending['loanRepayments'] > 0) {
                $fail(
                    'Payments are awaiting approval (' . $pending['payments'] . ' contribution(s), '
                    . $pending['loanRepayments'] . ' loan repayment(s)). Approve or reject them before settling.',
                    409
                );
            }

            // A death in this cycle is settled before the share-out (decision
            // 2026-12-07): otherwise the survivors share the deceased's profit
            // and the estate is later priced on pools already paid out.
            $unsettled = cycle_unsettled_estates($pdo, $groupId, $cycleStartDate, $cycleEndDate);
            if ($unsettled !== []) {
                $names = array_column($unsettled, 'fullName');
                $fail('Settle ' . implode('\'s, ', $names) . '\'s estate first.', 409);
            }

            // C3 interlock: C4 replaces this. Until the share-out takes expenses
            // into account, a cycle with a non-voided expense dated inside it
            // (>= start, < the configured end if set) is not settled.
            $expenseSql = 'SELECT COUNT(*) FROM group_expenses WHERE groupId = :groupId AND voidedAt IS NULL '
                . 'AND CAST(expenseDate AS DATETIME) >= :cycleStart';
            $expenseParams = [':groupId' => $groupId, ':cycleStart' => $cycleStartDate];
            if ($rules['cycleDurationEndDate'] !== null && $rules['cycleDurationEndDate'] !== '') {
                $expenseSql .= ' AND CAST(expenseDate AS DATETIME) < :cycleEnd';
                $expenseParams[':cycleEnd'] = (string) $rules['cycleDurationEndDate'];
            }
            $expenseStmt = $pdo->prepare($expenseSql);
            $expenseStmt->execute($expenseParams);
            if ((int) $expenseStmt->fetchColumn() > 0) {
                $fail('This cycle has group expenses; settling a share-out with expenses is not ready yet.', 409);
            }

            // C6: lock the group's open loans and their schedules before any
            // balance is read, so nothing moves between the read and the write.
            foreach ([
                'SELECT loanId FROM loans WHERE groupId = :groupId '
                    . "AND status IN ('approved', 'disbursed') FOR UPDATE",
                'SELECT s.scheduleId FROM loan_repayment_schedule s JOIN loans l ON l.loanId = s.loanId '
                    . "WHERE l.groupId = :groupId AND l.status IN ('approved', 'disbursed') FOR UPDATE",
            ] as $lockSql) {
                $lockOpen = $pdo->prepare($lockSql);
                $lockOpen->execute([':groupId' => $groupId]);
                $lockOpen->fetchAll();
            }

            // Every figure is re-derived server-side. Nothing the client sent about
            // money is read, and the preview's numbers are not trusted either.
            try {
                $computed = cycle_shareout_compute($pdo, $groupId, true, $adjustments);
            } catch (CycleAdjustmentRefused $e) {
                $fail($e->getMessage(), 422);
            } catch (RuntimeException $e) {
                if (strpos($e->getMessage(), 'Cycle payout failed reconciliation') === 0) {
                    $fail('The share-out does not balance; the cycle cannot be settled.', 500);
                }
                $fail($e->getMessage(), 501);
            }

            if ($computed['members'] === []) {
                $fail('This group has no active members to settle.', 409);
            }

            // D3: every non-resigned member's loan is cleared from their
            // payout. Where the payout does not cover it, nothing is settled.
            if ($computed['shortfalls'] !== []) {
                $parts = [];
                foreach ($computed['shortfalls'] as $s) {
                    $parts[] = $s['fullName'] . ' owes ' . money_from_minor($s['owesMinor'])
                        . ', payout ' . money_from_minor($s['payoutMinor'])
                        . ', short by ' . money_from_minor($s['shortByMinor']);
                }
                $fail(
                    'Loans not cleared: ' . implode('; ', $parts)
                    . '. The rest must be paid by the member or guarantor first.',
                    409
                );
            }

            // Belt and braces: refuse rather than write an unbalanced settlement. The
            // total handed out must equal the interest pool plus whatever share of the
            // penalty pot the group actually chose to distribute — nothing conjured,
            // nothing left stranded.
            // Capital handed back counts toward what the share-out must account for.
            $expectedMinor = $computed['poolMinor'] + $computed['distributedPenaltyMinor']
                + $computed['capitalReturnedMinor'];
            // Interest the exit policy keeps back is accounted for, not lost.
            if ($computed['payoutSumMinor'] + $computed['policyWithheldMinor'] !== $expectedMinor) {
                $fail('The share-out does not balance; the cycle cannot be settled.', 500);
            }

            /* APPLY THE OVERRIDES, and validate every one before writing anything.
               Each is checked against the member it names: only a TERMINATED member
               may be overridden, the amount must be real money, it may not exceed
               what they are owed (an override is discretion to pay LESS, never a
               way to invent a larger payout), and it may not be negative. */
            $paidSumMinor = 0;
            $withheldSumMinor = 0;
            foreach ($computed['members'] as $i => $row) {
                // payoutEntitled = payoutAmount + payoutWithheld on every row. The
                // exit policy's withheld interest (resigned members) starts it off;
                // an override (terminated members only) adds to it.
                $payoutMinor = (int) $row['payoutMinor'];
                $entitledMinor = $payoutMinor + (int) ($row['policyWithheldMinor'] ?? 0);
                $uid = (string) $row['uid'];

                $paidMinor = $payoutMinor;
                $overridden = false;
                $reason = null;

                if (isset($overrides[$uid])) {
                    if (($row['status'] ?? 'active') !== 'terminated') {
                        $fail(
                            'Only a terminated member\'s payout may be adjusted. '
                            . $row['fullName'] . ' is not terminated.',
                            422
                        );
                    }
                    $raw = $overrides[$uid]['amount'];
                    if ($raw === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $raw)) {
                        $fail('The adjusted amount for ' . $row['fullName'] . ' is not a valid amount.', 422);
                    }
                    $paidMinor = money_to_minor($raw);
                    if ($paidMinor > $payoutMinor) {
                        $fail(
                            'The adjusted amount for ' . $row['fullName'] . ' (' . $raw . ') is more than they are '
                            . 'owed (' . money_from_minor($payoutMinor) . '). An adjustment can only pay less.',
                            422
                        );
                    }
                    $overridden = true;
                    $reason = $overrides[$uid]['reason'] === '' ? null : $overrides[$uid]['reason'];
                }

                // D3: a non-resigned member's loan is cleared from what they
                // are handed; an adjustment below that balance would leave a
                // negative cash payout.
                if (empty($row['isResigned']) && $paidMinor < (int) $row['loanOffsetMinor']) {
                    $fail(
                        'The adjusted amount for ' . $row['fullName'] . ' is less than the loan balance being '
                        . 'cleared from it (' . money_from_minor((int) $row['loanOffsetMinor']) . ').',
                        422
                    );
                }

                $withheldMinor = $entitledMinor - $paidMinor;

                $computed['members'][$i]['entitledMinor'] = $entitledMinor;
                $computed['members'][$i]['paidMinor'] = $paidMinor;
                $computed['members'][$i]['withheldMinor'] = $withheldMinor;
                $computed['members'][$i]['overridden'] = $overridden;
                $computed['members'][$i]['overrideReason'] = $reason;

                $paidSumMinor += $paidMinor;
                $withheldSumMinor += $withheldMinor;
            }

            /* THE GATE, EXTENDED — NOT RELAXED.
               What is actually handed out plus what the group keeps back must still
               equal every tambala the share-out set out to distribute. With no
               overrides, withheld is 0 and this is the identical assertion it has
               always been. An override that did not reconcile fails here, exactly as
               an unbalanced interest split always has. */
            if ($paidSumMinor + $withheldSumMinor !== $expectedMinor) {
                $fail('The share-out does not balance after adjustments; the cycle cannot be settled.', 500);
            }

            $poolAmount = money_from_minor($computed['poolMinor']);
            $penaltyPoolAmount = money_from_minor($computed['penaltyPoolMinor']);

            /* D3: EVERY MEMBER'S LOAN IS DEDUCTED FROM THEIR PAYOUT.
               The outstanding balance (penalty + unpaid interest + principal,
               as of today) is offset against the GROSS payout, recorded as an
               APPROVED loan repayment and applied through the same ledger
               helper as repayments.approve. payoutAmount stays gross: the
               oracle counts the offset as money in (loan repayment) and the
               gross payout as money out, so cash moves by the net handed over.
               Non-resigned members' loans are cleared in full (shortfalls were
               refused above); a resigned member's offset is capped at their
               payout and any rest stays on the loan (C9). The loan rows were
               read FOR UPDATE inside this transaction. */
            $loanOffsets = [];
            $netPaidSumMinor = 0;
            foreach ($computed['members'] as $row) {
                $loanOffsets[(string) $row['uid']] = [
                    'offsetMinor' => (int) $row['loanOffsetMinor'],
                    'loans' => $row['loanEntry']['loans'] ?? [],
                    'pendingRepayment' => (bool) $row['loanRepaymentPending'],
                ];
                $netPaidSumMinor += (int) $row['paidMinor'] - (int) $row['loanOffsetMinor'];
            }

            // C1(b): the group must hold the cash it is about to hand over.
            if ($computed['heldNowMinor'] - $netPaidSumMinor < 0) {
                $fail(
                    'The group holds ' . money_from_minor($computed['heldNowMinor']) . ' but the share-out would pay out '
                    . money_from_minor($netPaidSumMinor) . '; the cycle cannot be settled.',
                    409
                );
            }

            foreach ($computed['members'] as $row) {
                if (!empty($loanOffsets[(string) $row['uid']]['pendingRepayment'])) {
                    $fail(
                        $row['fullName'] . ' has a loan repayment awaiting approval. Approve or reject it '
                        . 'before settling, so their loan is not deducted from their payout twice.',
                        409
                    );
                }
            }
            $offsetInsert = $pdo->prepare(
                'INSERT INTO loan_payments '
                . '(paymentId, loanId, groupId, uid, userName, amount, principalPortion, '
                . 'interestPortion, rolloverInterestPortion, penaltyPortion, scheduledAmount, scheduledMonth, status, '
                . 'approvedBy, approvedAt, paidAt, createdAt, paymentMethod, notes) '
                . 'VALUES (:paymentId, :loanId, :groupId, :uid, :userName, :amount, :principalPortion, '
                . ":interestPortion, :rolloverInterestPortion, :penaltyPortion, :scheduledAmount, :scheduledMonth, 'approved', "
                // C2: paidAt inside the settled window (end-exclusive), so the
                // interest cleared here can never be counted again by the
                // next cycle's window.
                . ':approvedBy, NOW(), LEAST(NOW(), CAST(:paidBefore AS DATETIME) - INTERVAL 1 SECOND), NOW(), NULL, :notes)'
            );
            $loanOffsetSumMinor = 0;

            // One member's payout row missing would leave a member unpaid on a
            // cycle that reads as settled. All rows land, or none do (same
            // transaction as the lock and the settled check above).
            $insertStmt = $pdo->prepare(
                'INSERT INTO cycle_payouts '
                . '(groupId, uid, cycleStartDate, cycleEndDate, totalContributed, totalBorrowed, '
                . 'totalInterestPaid, totalPenaltiesPaid, groupInterestPool, groupPenaltyPool, '
                . 'interestRefund, penaltyShare, capitalReturn, payoutAmount, '
                . 'payoutEntitled, payoutWithheld, payoutOverridden, payoutOverrideReason, memberStatus, '
                . 'loanOffsetAmount, payoutComputed, adjustmentReason, status, settledBy, settledAt, createdAt, updatedAt) '
                . 'VALUES (:groupId, :uid, :cycleStartDate, :cycleEndDate, :totalContributed, '
                . ':totalBorrowed, :totalInterestPaid, :totalPenaltiesPaid, :groupInterestPool, '
                . ':groupPenaltyPool, :interestRefund, :penaltyShare, :capitalReturn, '
                . ':payoutAmount, :payoutEntitled, :payoutWithheld, :payoutOverridden, '
                . ":payoutOverrideReason, :memberStatus, :loanOffsetAmount, :payoutComputed, :adjustmentReason, 'settled', :settledBy, "
                . 'NOW(), NOW(), NOW())'
            );

            foreach ($computed['members'] as $row) {
                // D3: the loan offset applied below, recorded on the row. NULL
                // when this member had no loan to offset.
                $rowOffsetMinor = (int) ($loanOffsets[(string) $row['uid']]['offsetMinor'] ?? 0);
                $insertStmt->execute([
                    ':loanOffsetAmount' => $rowOffsetMinor > 0 ? money_from_minor($rowOffsetMinor) : null,
                    // D8: NULL on every row unless the owner adjusted payouts.
                    ':payoutComputed' => $row['payoutComputedMinor'] === null
                        ? null : money_from_minor((int) $row['payoutComputedMinor']),
                    ':adjustmentReason' => $row['adjustmentReason'],
                    ':groupId' => $groupId,
                    ':uid' => $row['uid'],
                    ':cycleStartDate' => $cycleStartDate,
                    ':cycleEndDate' => $cycleEndDate,
                    ':totalContributed' => money_from_minor($row['contributedMinor']),
                    ':totalBorrowed' => money_from_minor($row['borrowedMinor']),
                    ':totalInterestPaid' => money_from_minor($row['interestPaidMinor']),
                    ':totalPenaltiesPaid' => money_from_minor($row['penaltiesPaidMinor']),
                    ':groupInterestPool' => $poolAmount,
                    ':groupPenaltyPool' => $penaltyPoolAmount,
                    ':interestRefund' => money_from_minor($row['interestRefundMinor']),
                    ':penaltyShare' => money_from_minor($row['penaltyShareMinor']),
                    ':capitalReturn' => money_from_minor($row['capitalReturnMinor']),
                    // payoutAmount is what the member is ACTUALLY handed — the
                    // adjusted figure where one was set. payoutEntitled keeps
                    // what they were owed before the adjustment, so the record
                    // shows both and the difference is never guesswork.
                    ':payoutAmount' => money_from_minor($row['paidMinor']),
                    ':payoutEntitled' => money_from_minor($row['entitledMinor']),
                    ':payoutWithheld' => money_from_minor($row['withheldMinor']),
                    ':payoutOverridden' => $row['overridden'] ? 1 : 0,
                    ':payoutOverrideReason' => $row['overrideReason'],
                    // 'resigned' rather than the bare 'inactive' status, so the
                    // record says why this row was paid by the exit policy.
                    ':memberStatus' => !empty($row['isResigned']) ? 'resigned' : ($row['status'] ?? 'active'),
                    ':settledBy' => $caller['uid'],
                ]);

                // D3 offset for this member, keyed to the payout row just written.
                $payoutRowId = (string) $pdo->lastInsertId();
                $rowAppliedMinor = 0;
                foreach ($loanOffsets[(string) $row['uid']]['loans'] ?? [] as $part) {
                    if ($part['offsetMinor'] <= 0 || $part['split'] === null) {
                        continue;
                    }
                    $loan = $part['loan'];
                    $split = $part['split'];
                    $offsetPaymentId = bin2hex(random_bytes(16));
                    $offsetInsert->execute([
                        ':paymentId' => $offsetPaymentId,
                        ':loanId' => $loan['loanId'],
                        ':groupId' => $groupId,
                        ':uid' => $loan['borrowerId'],
                        ':userName' => $loan['borrowerName'],
                        ':amount' => money_from_minor($part['offsetMinor']),
                        ':principalPortion' => money_from_minor($split['principal']),
                        ':interestPortion' => money_from_minor($split['interest']),
                        ':rolloverInterestPortion' => money_from_minor($split['rollover']),
                        ':penaltyPortion' => money_from_minor($split['penalty']),
                        ':scheduledAmount' => (string) $loan['monthlyPayment'],
                        ':scheduledMonth' => $split['scheduledMonth'] ?? 0,
                        ':approvedBy' => $caller['uid'],
                        ':paidBefore' => $cycleEndDate,
                        ':notes' => (!empty($row['isResigned'])
                                ? 'Offset from exit payout at cycle settle'
                                : 'Cleared from share-out payout at cycle settle')
                            . ' (cycle_payouts #' . $payoutRowId . ', cycle from ' . $cycleStartDate . ')',
                    ]);
                    repayment_apply_approved(
                        $pdo,
                        $loan,
                        $split['penalty'],
                        $split['interest'],
                        $split['principal'],
                        $part['penalty'],
                        (string) $caller['uid'],
                        $split['rollover'],
                        $offsetPaymentId
                    );
                    $loanOffsetSumMinor += $part['offsetMinor'];
                    $rowAppliedMinor += $part['offsetMinor'];
                }
                // The column and the repayments behind it must agree exactly.
                if ($rowAppliedMinor !== $rowOffsetMinor) {
                    throw new RuntimeException('Loan offset applied does not match the offset recorded.');
                }
            }

            // D8: who adjusted what, when - one audit row, same transaction.
            if ($computed['adjusted']) {
                $auditLines = [];
                foreach ($computed['members'] as $row) {
                    if ($row['adjusted']) {
                        $auditLines[] = [
                            'uid' => $row['uid'],
                            'computed' => money_from_minor((int) $row['payoutComputedMinor']),
                            'adjusted' => money_from_minor((int) $row['payoutMinor']),
                            'reason' => $row['adjustmentReason'],
                        ];
                    }
                }
                $nameStmt = $pdo->prepare(
                    'SELECT u.fullName, g.groupName FROM users u JOIN `groups` g ON g.groupId = :groupId '
                    . 'WHERE u.uid = :uid LIMIT 1'
                );
                $nameStmt->execute([':groupId' => $groupId, ':uid' => (string) $caller['uid']]);
                $names = $nameStmt->fetch() ?: ['fullName' => '', 'groupName' => ''];
                $pdo->prepare(
                    'INSERT INTO audit_logs (logId, action, entityType, entityId, performedBy, performedByName, '
                    . 'performedByRole, groupId, groupName, changesBeforeJson, changesAfterJson, ipAddress, '
                    . 'userAgent, timestamp) VALUES (:logId, :action, :entityType, :entityId, :performedBy, '
                    . ':performedByName, :performedByRole, :groupId, :groupName, :before, :after, :ip, :ua, NOW())'
                )->execute([
                    ':logId' => 'cycle-adjust:' . bin2hex(random_bytes(16)),
                    ':action' => 'cycle.payout.adjust',
                    ':entityType' => 'group',
                    ':entityId' => $groupId,
                    ':performedBy' => (string) $caller['uid'],
                    ':performedByName' => (string) $names['fullName'],
                    ':performedByRole' => (string) $caller['role'],
                    ':groupId' => $groupId,
                    ':groupName' => (string) $names['groupName'],
                    ':before' => json_encode(['cycleStartDate' => $cycleStartDate,
                        'totalPayout' => money_from_minor($computed['payoutSumMinor'])]),
                    ':after' => json_encode(['adjustments' => $auditLines]),
                    ':ip' => isset($_SERVER['REMOTE_ADDR']) ? substr((string) $_SERVER['REMOTE_ADDR'], 0, 45) : null,
                    ':ua' => isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : null,
                ]);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $rowsStmt = $pdo->prepare(
            'SELECT cp.payoutId, cp.groupId, cp.uid, cp.cycleStartDate, cp.cycleEndDate, '
            . 'cp.totalContributed, cp.totalBorrowed, cp.totalInterestPaid, cp.totalPenaltiesPaid, '
            . 'cp.groupInterestPool, cp.groupPenaltyPool, cp.interestRefund, cp.penaltyShare, '
            . 'cp.capitalReturn, cp.payoutAmount, cp.payoutEntitled, cp.payoutWithheld, '
            . 'cp.payoutOverridden, cp.payoutOverrideReason, cp.memberStatus, cp.loanOffsetAmount, '
            . 'cp.status, cp.settledBy, cp.settledAt, cp.createdAt, cp.updatedAt, '
            . 'm.fullName '
            . 'FROM cycle_payouts cp '
            . 'LEFT JOIN members m ON m.groupId = cp.groupId AND m.uid = cp.uid '
            . 'WHERE cp.groupId = :groupId AND cp.cycleStartDate = :cycleStartDate '
            . 'ORDER BY cp.payoutAmount DESC'
        );
        $rowsStmt->execute([':groupId' => $groupId, ':cycleStartDate' => $cycleStartDate]);

        json_response([
            'groupId' => $groupId,
            'cycleStartDate' => $cycleStartDate,
            'cycleEndDate' => $cycleEndDate,
            'groupInterestPool' => $poolAmount,
            'groupPenaltyPool' => $penaltyPoolAmount,
            'shareOutPenalties' => $computed['shareOutPenalties'],
            'distributedPenalties' => money_from_minor($computed['distributedPenaltyMinor']),
            // What was ACTUALLY handed out, not the pre-adjustment figure —
            // reporting the latter would overstate the money that left the group
            // by exactly the amount withheld.
            'totalPayout' => money_from_minor($paidSumMinor),
            'totalEntitled' => money_from_minor($expectedMinor),
            // Withheld from terminated members (override) or resigned members
            // (exit policy); stays with the group.
            'totalWithheld' => money_from_minor($withheldSumMinor),
            // D3: resigned members' loans repaid out of their payouts; the cash
            // handed over is totalPayout - totalLoanOffset.
            'totalLoanOffset' => money_from_minor($loanOffsetSumMinor),
            'totalNetPayout' => money_from_minor($paidSumMinor - $loanOffsetSumMinor),
            'balances' => true,
            'payouts' => $rowsStmt->fetchAll(),
        ], 201);
    }
}

if (!function_exists('cycle_pool_line_from_settled')) {
    /**
     * ONE member's "if the cycle ended today" line from their STORED
     * cycle_payouts row (the cycle is already settled). Shared by cycle.pool
     * and statement.get so the two can never disagree (SIMPLIFY_PLAN C14).
     * takeHome = what was handed over (gross - loan cleared). A settled row can
     * carry a D8 adjustment, so its parts need not add up to the gross.
     */
    function cycle_pool_line_from_settled(array $row): array
    {
        $grossMinor = cycle_minor($row['payoutAmount']);
        $offsetMinor = cycle_minor($row['loanOffsetAmount']);
        $interestMinor = cycle_minor($row['interestRefund']);
        $penaltyMinor = cycle_minor($row['penaltyShare']);
        return [
            'settled' => true,
            'savings' => null,
            'savingsBack' => money_from_minor(cycle_minor($row['capitalReturn'])),
            'interestShare' => money_from_minor($interestMinor),
            'penaltyShare' => money_from_minor($penaltyMinor),
            'profitShare' => money_from_minor($interestMinor + $penaltyMinor),
            'grossPayout' => money_from_minor($grossMinor),
            'loanCleared' => money_from_minor($offsetMinor),
            'takeHome' => money_from_minor($grossMinor - $offsetMinor),
            'outstandingLoan' => null,
            'loanShortfall' => null,
            // STORY_PLAN S1: when the share-out was paid (cycle_payouts.settledAt).
            'paidOutOn' => isset($row['settledAt']) ? (string) $row['settledAt'] : null,
        ];
    }
}

if (!function_exists('cycle_pool_line_from_computed')) {
    /**
     * ONE member's "if the cycle ended today" line from their row of
     * cycle_shareout_compute()['members'] (live, not settled). takeHome is the
     * member's net (gross - loan cleared); it is negative when the loan is
     * bigger than the gross, and loanShortfall then says by how much.
     */
    function cycle_pool_line_from_computed(array $mine): array
    {
        $loanMinor = $mine['loanBalanceMinor'] === null ? 0 : (int) $mine['loanBalanceMinor'];
        $interestMinor = (int) $mine['interestRefundMinor'];
        $penaltyMinor = (int) $mine['penaltyShareMinor'];
        $netMinor = (int) $mine['netMinor'];
        return [
            'settled' => false,
            'savings' => money_from_minor((int) $mine['contributedMinor']),
            'savingsBack' => money_from_minor((int) $mine['capitalReturnMinor']),
            'interestShare' => money_from_minor($interestMinor),
            'penaltyShare' => money_from_minor($penaltyMinor),
            'profitShare' => money_from_minor($interestMinor + $penaltyMinor),
            'grossPayout' => money_from_minor((int) $mine['payoutMinor']),
            'loanCleared' => money_from_minor((int) $mine['loanOffsetMinor']),
            'takeHome' => money_from_minor($netMinor),
            'outstandingLoan' => money_from_minor($loanMinor),
            'loanShortfall' => money_from_minor(max(0, -$netMinor)),
            'paidOutOn' => null,
        ];
    }
}

if (!function_exists('cycle_pool_member_line')) {
    /**
     * ONE member's own share-out line, "if the cycle ended today", for
     * statement.get: the stored row once the cycle is settled, otherwise the
     * live cycle_shareout_compute() row. Same settle-once check and the same
     * line builders as cycle.pool. Writes nothing. Never returns pool totals
     * or another member's figures.
     *
     * Unlike cycle.pool (which reads a group with no cycle start as "all
     * time"), a group with no cycle start set throws here: there is no cycle
     * to end.
     *
     * @return array|null the line (cycle_pool_line_from_*), or null when the
     *         member is not in this share-out
     * @throws RuntimeException no cycle set, or the share-out cannot be
     *         computed (reconciliation failure, a loan that cannot be priced)
     */
    function cycle_pool_member_line(PDO $pdo, string $groupId, string $uid): ?array
    {
        [$cycleStart] = cycle_window($pdo, $groupId);
        // cycleDurationStartDate is NOT NULL: an unset one reads back as MySQL's zero date.
        if ($cycleStart === null || strpos($cycleStart, '0000-00-00') === 0) {
            throw new CycleNotSet('Your group has not set its cycle dates yet, so there is no cycle end to work out.');
        }

        $settledWindow = cycle_settled_window($pdo, $groupId, $cycleStart);
        if ($settledWindow !== null) {
            $stmt = $pdo->prepare(
                'SELECT capitalReturn, interestRefund, penaltyShare, payoutAmount, loanOffsetAmount, settledAt '
                . 'FROM cycle_payouts '
                . "WHERE groupId = :groupId AND status = 'settled' AND cycleStartDate = :start AND cycleEndDate = :end "
                . 'AND uid = :uid LIMIT 1'
            );
            $stmt->execute([':groupId' => $groupId, ':start' => $settledWindow['cycleStartDate'],
                ':end' => $settledWindow['cycleEndDate'], ':uid' => $uid]);
            $row = $stmt->fetch();
            return $row === false ? null : cycle_pool_line_from_settled($row);
        }

        $computed = cycle_shareout_compute($pdo, $groupId);
        foreach ($computed['members'] as $row) {
            if ((string) $row['uid'] === $uid) {
                return cycle_pool_line_from_computed($row);
            }
        }
        return null;
    }
}

if (!class_exists('CycleNotSet')) {
    /** No cycle start is configured (cycle_pool_member_line). */
    class CycleNotSet extends RuntimeException
    {
    }
}

if (!function_exists('cycle_pool')) {
    /**
     * GET action=cycle.pool — D4: the live dividend pool, "if the cycle ended
     * today". WRITES NOTHING. Every figure comes from cycle_shareout_compute(),
     * the function the preview and the settle use: there is no second formula.
     *
     * All four roles. The response holds group totals and the CALLER's own
     * line only - never another member's uid or figures. When the group's
     * showDividendPool switch is 0, a plain member gets 403; admins (admin,
     * senior_admin, treasurer) always see it.
     */
    function cycle_pool(): void
    {
        $groupId = cycle_require_group_id((string) ($_GET['groupId'] ?? ''));

        $caller = require_role($groupId, ['member', 'admin', 'senior_admin', 'treasurer']);

        $pdo = getDbConnection();
        $rules = cycle_fetch_rules($pdo, $groupId);
        $show = $rules === null || (int) ($rules['showDividendPool'] ?? 1) === 1;
        $isAdmin = in_array((string) $caller['role'], ['admin', 'senior_admin', 'treasurer'], true);
        if (!$show && !$isAdmin) {
            json_error('The dividend pool is hidden by your group admin.', 403);
        }

        /* ALREADY SETTLED (final review 2026-12-07): after settle the loans are
           completed and the window has not moved, so a fresh computation
           would show a borrower the full gross for money already handed
           over. Same settle-once check as cycle.settle; answer with the
           STORED figures (group totals + the caller's own row), never a new
           "would receive". */
        [$cycleStart] = cycle_window($pdo, $groupId);
        $settledWindow = cycle_settled_window($pdo, $groupId, $cycleStart);
        if ($settledWindow !== null) {
            $rowsStmt = $pdo->prepare(
                'SELECT uid, groupInterestPool, groupPenaltyPool, capitalReturn, interestRefund, penaltyShare, '
                . 'payoutAmount, loanOffsetAmount, settledAt FROM cycle_payouts '
                . "WHERE groupId = :groupId AND status = 'settled' AND cycleStartDate = :start AND cycleEndDate = :end"
            );
            $rowsStmt->execute([':groupId' => $groupId, ':start' => $settledWindow['cycleStartDate'],
                ':end' => $settledWindow['cycleEndDate']]);
            $grossMinor = 0;
            $offsetMinor = 0;
            $penaltiesSharedMinor = 0;
            $interestPool = null;
            $penaltyPool = null;
            $mineSettled = null;
            $rows = $rowsStmt->fetchAll();
            foreach ($rows as $row) {
                $grossMinor += cycle_minor($row['payoutAmount']);
                $offsetMinor += cycle_minor($row['loanOffsetAmount']);
                $penaltiesSharedMinor += cycle_minor($row['penaltyShare']);
                $interestPool = money_from_minor(cycle_minor($row['groupInterestPool']));
                $penaltyPool = money_from_minor(cycle_minor($row['groupPenaltyPool']));
                if ((string) $row['uid'] === (string) $caller['uid']) {
                    $mineSettled = $row;
                }
            }
            $meSettled = null;
            if ($mineSettled !== null) {
                $line = cycle_pool_line_from_settled($mineSettled);
                $meSettled = [
                    'savingsBack' => $line['savingsBack'],
                    'interestShare' => $line['interestShare'],
                    'penaltyShare' => $line['penaltyShare'],
                    'grossPayout' => $line['grossPayout'],
                    'loanCleared' => $line['loanCleared'],
                    // What was handed over at settle (gross - loan cleared).
                    'netPaid' => $line['takeHome'],
                    'paidOutOn' => $line['paidOutOn'],
                ];
            }
            json_response([
                'groupId' => $groupId,
                'showDividendPool' => $show,
                'settled' => true,
                'cycleStartDate' => $settledWindow['cycleStartDate'],
                'cycleEndDate' => $settledWindow['cycleEndDate'],
                'pool' => [
                    'interestPool' => $interestPool,
                    'penaltyPool' => $penaltyPool,
                    'penaltiesShared' => money_from_minor($penaltiesSharedMinor),
                    'totalPayout' => money_from_minor($grossMinor),
                    'totalLoanCleared' => money_from_minor($offsetMinor),
                    'totalNetPaid' => money_from_minor($grossMinor - $offsetMinor),
                    'sharers' => count($rows),
                    'equalShare' => null,
                ],
                'me' => $meSettled,
                // STORY_PLAN S1: server time this answer was read (read-only).
                'asOf' => (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
            ]);
        }

        $computed = cycle_shareout_compute_or_fail($pdo, $groupId);

        $sharers = 0;
        $mine = null;
        foreach ($computed['members'] as $row) {
            if (empty($row['isResigned']) || $computed['exitPayoutPolicy'] === 'principal_plus_share') {
                $sharers++;
            }
            if ((string) $row['uid'] === (string) $caller['uid']) {
                $mine = $row;
            }
        }

        // The money shared on top of savings: the interest pool plus the
        // penalties the group distributes (0 when shareOutPenalties is off).
        $dividendPoolMinor = $computed['poolMinor'] + $computed['distributedPenaltyMinor'];
        $sharePenalties = (bool) $computed['shareOutPenalties'];

        $me = null;
        if ($mine !== null) {
            $line = cycle_pool_line_from_computed($mine);
            $me = [
                'savings' => $line['savings'],
                'savingsBack' => $line['savingsBack'],
                'interestShare' => $line['interestShare'],
                'penaltyShare' => $line['penaltyShare'],
                'grossPayout' => $line['grossPayout'],
                'outstandingLoan' => $line['outstandingLoan'],
                'loanCleared' => $line['loanCleared'],
                // "If the cycle ended today you would receive N".
                'wouldReceive' => $line['takeHome'],
                'loanShortfall' => $line['loanShortfall'],
            ];
        }

        json_response([
            'groupId' => $groupId,
            'showDividendPool' => $show,
            'settled' => false,
            'pool' => [
                'interestReceived' => money_from_minor($computed['interestPaidInCycleMinor']),
                'interestOnOpenLoans' => money_from_minor($computed['clearedInterestMinor']),
                'interestPool' => money_from_minor($computed['poolMinor']),
                // Only when the group shares penalties (D4).
                'penaltiesCollected' => $sharePenalties
                    ? money_from_minor($computed['penaltyPoolMinor'] - $computed['clearedPenaltyMinor']) : null,
                'penaltiesOnOpenLoans' => $sharePenalties ? money_from_minor($computed['clearedPenaltyMinor']) : null,
                'penaltyPool' => $sharePenalties ? money_from_minor($computed['penaltyPoolMinor']) : null,
                'dividendPool' => money_from_minor($dividendPoolMinor),
                'sharers' => $sharers,
                // The equal slice; the earliest joiners take the odd tambala (D6).
                // Only meaningful when interest is split equally: under
                // refund_to_payer / split_by_contribution there is no equal share.
                'equalShare' => $computed['shareOutInterestMethod'] === 'split_equally'
                    ? money_from_minor($sharers > 0 ? intdiv($dividendPoolMinor, $sharers) : 0) : null,
                'shareOutInterestMethod' => $computed['shareOutInterestMethod'],
                'shareOutPenalties' => $sharePenalties,
                'shareOutReturnsCapital' => (bool) $computed['shareOutReturnsCapital'],
                // Kept by the group, never shared (D2).
                'serviceFeesKept' => money_from_minor($computed['serviceFeesKeptMinor']),
                // Blocking the share-out: estates to settle first (names only).
                'unsettledEstates' => array_column($computed['unsettledEstates'], 'fullName'),
            ],
            'me' => $me,
            // STORY_PLAN S1: server time the estimate was worked out (read-only).
            'asOf' => (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
        ]);
    }
}

if (!function_exists('cycle_payouts_list')) {
    /**
     * GET action=cycle.payouts.list — the SETTLED share-out record for a group's
     * CURRENT cycle, plus a settled/not-settled flag.
     *
     * READ-ONLY. This never computes a preview and never writes anything; it only
     * reads back what cycle_settle() already recorded, using the byte-identical
     * SELECT (plus a status filter and a display-name join) so the settled record
     * a member sees can never drift from what settlement actually wrote.
     *
     * A group with no cycle configured, or a configured cycle that has not yet
     * been settled, is NOT an error: it is a normal 200 with settled:false so the
     * caller can fall back to the live preview.
     */
    function cycle_payouts_list(): void
    {
        $groupId = cycle_require_group_id((string) ($_GET['groupId'] ?? ''));
        require_role($groupId, ['admin', 'senior_admin', 'treasurer']);

        $pdo = getDbConnection();

        $rules = cycle_fetch_rules($pdo, $groupId);
        if ($rules === null || empty($rules['cycleDurationStartDate'])) {
            json_response([
                'groupId' => $groupId,
                'settled' => false,
                'cycleStartDate' => null,
                'cycleEndDate' => null,
                'settledAt' => null,
                'settledBy' => null,
                'summary' => [
                    'memberCount' => 0,
                    'groupInterestPool' => '0.00',
                    'groupPenaltyPool' => '0.00',
                    'distributedPenalties' => '0.00',
                    'totalPayout' => '0.00',
                    'balances' => false,
                ],
                'payouts' => [],
            ]);
        }

        $cycleStartDate = (string) $rules['cycleDurationStartDate'];

        $rowsStmt = $pdo->prepare(
            'SELECT cp.payoutId, cp.groupId, cp.uid, cp.cycleStartDate, cp.cycleEndDate, '
            . 'cp.totalContributed, cp.totalBorrowed, cp.totalInterestPaid, cp.totalPenaltiesPaid, '
            . 'cp.groupInterestPool, cp.groupPenaltyPool, cp.interestRefund, cp.penaltyShare, '
            . 'cp.capitalReturn, cp.payoutAmount, cp.payoutEntitled, cp.payoutWithheld, '
            . 'cp.payoutOverridden, cp.payoutOverrideReason, cp.memberStatus, cp.loanOffsetAmount, '
            . 'cp.status, cp.settledBy, cp.settledAt, cp.createdAt, cp.updatedAt, '
            . 'm.fullName '
            . 'FROM cycle_payouts cp '
            . 'LEFT JOIN members m ON m.groupId = cp.groupId AND m.uid = cp.uid '
            . "WHERE cp.groupId = :groupId AND cp.cycleStartDate = :cycleStartDate AND cp.status = 'settled' "
            . 'ORDER BY cp.payoutAmount DESC'
        );
        $rowsStmt->execute([':groupId' => $groupId, ':cycleStartDate' => $cycleStartDate]);
        $rows = $rowsStmt->fetchAll();

        if ($rows === []) {
            json_response([
                'groupId' => $groupId,
                'settled' => false,
                'cycleStartDate' => null,
                'cycleEndDate' => null,
                'settledAt' => null,
                'settledBy' => null,
                'summary' => [
                    'memberCount' => 0,
                    'groupInterestPool' => '0.00',
                    'groupPenaltyPool' => '0.00',
                    'distributedPenalties' => '0.00',
                    'totalPayout' => '0.00',
                    'balances' => false,
                ],
                'payouts' => [],
            ]);
        }

        $first = $rows[0];

        $distributedPenaltiesMinor = 0;
        $totalPayoutMinor = 0;
        $capitalReturnedMinor = 0;
        $withheldMinor = 0;
        $loanOffsetMinor = 0;
        $settledAtMax = null;
        foreach ($rows as $row) {
            $loanOffsetMinor += cycle_minor($row['loanOffsetAmount']);
            $distributedPenaltiesMinor += cycle_minor($row['penaltyShare']);
            $totalPayoutMinor += cycle_minor($row['payoutAmount']);
            $capitalReturnedMinor += cycle_minor($row['capitalReturn']);
            $withheldMinor += cycle_minor($row['payoutWithheld']);
            if ($row['settledAt'] !== null && ($settledAtMax === null || $row['settledAt'] > $settledAtMax)) {
                $settledAtMax = $row['settledAt'];
            }
        }

        $interestPoolMinor = cycle_minor($first['groupInterestPool']);
        $penaltyPoolMinor = cycle_minor($first['groupPenaltyPool']);

        $payouts = array_map(static function (array $row): array {
            return [
                'payoutId' => (int) $row['payoutId'],
                'uid' => $row['uid'],
                'fullName' => $row['fullName'],
                'cycleStartDate' => $row['cycleStartDate'],
                'cycleEndDate' => $row['cycleEndDate'],
                'totalContributed' => money_from_minor(cycle_minor($row['totalContributed'])),
                'totalBorrowed' => money_from_minor(cycle_minor($row['totalBorrowed'])),
                'totalInterestPaid' => money_from_minor(cycle_minor($row['totalInterestPaid'])),
                'totalPenaltiesPaid' => money_from_minor(cycle_minor($row['totalPenaltiesPaid'])),
                'groupInterestPool' => money_from_minor(cycle_minor($row['groupInterestPool'])),
                'groupPenaltyPool' => money_from_minor(cycle_minor($row['groupPenaltyPool'])),
                'interestRefund' => money_from_minor(cycle_minor($row['interestRefund'])),
                'penaltyShare' => money_from_minor(cycle_minor($row['penaltyShare'])),
                'payoutAmount' => money_from_minor(cycle_minor($row['payoutAmount'])),
                // D3: payoutAmount is GROSS. A resigned member's loan offset is
                // repaid out of it; netPayout is the cash actually handed over.
                // loanOffset is null when nothing was offset.
                'loanOffset' => $row['loanOffsetAmount'] === null
                    ? null
                    : money_from_minor(cycle_minor($row['loanOffsetAmount'])),
                'netPayout' => money_from_minor(
                    cycle_minor($row['payoutAmount']) - cycle_minor($row['loanOffsetAmount'])
                ),
                'status' => $row['status'],
                'settledBy' => $row['settledBy'],
                'settledAt' => $row['settledAt'],
            ];
        }, $rows);

        json_response([
            'groupId' => $groupId,
            'settled' => true,
            'cycleStartDate' => $first['cycleStartDate'],
            'cycleEndDate' => $first['cycleEndDate'],
            'settledAt' => $settledAtMax,
            'settledBy' => $first['settledBy'],
            'summary' => [
                'memberCount' => count($rows),
                'groupInterestPool' => money_from_minor($interestPoolMinor),
                'groupPenaltyPool' => money_from_minor($penaltyPoolMinor),
                'distributedPenalties' => money_from_minor($distributedPenaltiesMinor),
                'totalPayout' => money_from_minor($totalPayoutMinor),
                'totalWithheld' => money_from_minor($withheldMinor),
                // D3: loans repaid out of resigned members' payouts, and the cash
                // handed over (totalPayout - totalLoanOffset).
                'totalLoanOffset' => money_from_minor($loanOffsetMinor),
                'totalNetPayout' => money_from_minor($totalPayoutMinor - $loanOffsetMinor),
                // Same identity cycle_settle() enforced when it wrote these rows:
                // handed out + kept back = interest pool + distributed penalties
                // + savings returned.
                'balances' => $totalPayoutMinor + $withheldMinor
                    === ($interestPoolMinor + $distributedPenaltiesMinor + $capitalReturnedMinor),
            ],
            'payouts' => $payouts,
        ]);
    }
}
