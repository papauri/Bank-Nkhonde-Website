<?php
/**
 * STORY_PLAN S1 (owner 2026-12-10): the "TOP BORROWER" / "TOP INTEREST"
 * highlight figures and the one ranking rule every screen uses. Read-only.
 *
 * The per-member figures come from cycle_collect_member_figures(), the SAME
 * function (and the same cycle window) the share-out uses, so "borrowed this
 * cycle" and "interest paid this cycle" can never disagree with the share-out:
 *   borrowedThisCycle     = SUM(loans.principalAmount), approved/disbursed/
 *                           completed loans approved inside the cycle window
 *   interestPaidThisCycle = SUM(loan_payments.interestPortion), approved
 *                           repayments paid inside the cycle window (the
 *                           stored split; rolloverInterestPortion is a subset
 *                           of interestPortion and is never added again)
 *
 * Admin-only data: callers must have passed an admin require_role() first.
 */

require_once __DIR__ . '/money.php';

if (!function_exists('bn_top_three')) {
    /**
     * The "top 3" rule, in one place: a member is top when their amount is
     * above zero and fewer than 3 members have a STRICTLY larger amount
     * (competition ranking). Members tied for third place are all marked, so
     * more than 3 can be marked only when there is a tie; nobody with 0 is.
     *
     * @param array<string,int> $minorByUid uid => amount in minor units
     * @return array<string,bool> uid => true for every top member
     */
    function bn_top_three(array $minorByUid): array
    {
        $top = [];
        foreach ($minorByUid as $uid => $amount) {
            if ((int) $amount <= 0) {
                continue;
            }
            $larger = 0;
            foreach ($minorByUid as $other) {
                if ((int) $other > (int) $amount) {
                    $larger++;
                }
            }
            if ($larger < 3) {
                $top[(string) $uid] = true;
            }
        }
        return $top;
    }
}

if (!function_exists('bn_cycle_member_highlights')) {
    /**
     * uid => [borrowedThisCycle, borrowedThisCycleMinor, interestPaidThisCycle,
     * interestPaidThisCycleMinor, topBorrower, topInterest] for every member
     * the share-out counts (active + terminated). A uid not in the map has 0
     * for both and no stamp.
     *
     * @return array<string,array>
     */
    function bn_cycle_member_highlights(PDO $pdo, string $groupId): array
    {
        require_once __DIR__ . '/../handlers/cycle.php';
        [$cycleStart, $cycleEnd] = cycle_window($pdo, $groupId);
        $figures = cycle_collect_member_figures($pdo, $groupId, $cycleStart, $cycleEnd);

        $borrowed = [];
        $interest = [];
        foreach ($figures as $f) {
            $borrowed[(string) $f['uid']] = (int) $f['borrowedMinor'];
            $interest[(string) $f['uid']] = (int) $f['interestPaidMinor'];
        }
        $topBorrower = bn_top_three($borrowed);
        $topInterest = bn_top_three($interest);

        $out = [];
        foreach ($borrowed as $uid => $borrowedMinor) {
            $out[$uid] = bn_highlight_fields($borrowedMinor, $interest[$uid],
                isset($topBorrower[$uid]), isset($topInterest[$uid]));
        }
        return $out;
    }
}

if (!function_exists('bn_highlight_fields')) {
    /** The highlight fields for one member (all zero / false by default). */
    function bn_highlight_fields(int $borrowedMinor = 0, int $interestMinor = 0, bool $topBorrower = false,
        bool $topInterest = false): array
    {
        return [
            'borrowedThisCycle' => money_from_minor($borrowedMinor),
            'borrowedThisCycleMinor' => $borrowedMinor,
            'interestPaidThisCycle' => money_from_minor($interestMinor),
            'interestPaidThisCycleMinor' => $interestMinor,
            'topBorrower' => $topBorrower,
            'topInterest' => $topInterest,
        ];
    }
}

if (!function_exists('bn_highlight_for')) {
    /** One member's highlight fields from a bn_cycle_member_highlights() map (zeros when absent). */
    function bn_highlight_for(array $map, string $uid): array
    {
        return $map[$uid] ?? bn_highlight_fields();
    }
}
