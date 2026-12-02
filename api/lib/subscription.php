<?php
/**
 * Per-group subscription state (LAUNCH_PLAN P3-3, corrections 3C-3).
 *
 * A group is read-only once its trial or paid period has ended. The check
 * order is fixed:
 *   1. subscriptionStatus 'suspended'  -> suspended (never writable)
 *   2. subscriptionStatus 'exempt'     -> exempt    (always writable)
 *   3. paidUntil   >= today            -> active
 *   4. trialEndsAt >= today            -> trial
 *   5. both dates NULL                 -> unmanaged (writable: groups that
 *                                         predate the subscription columns)
 *   6. otherwise                       -> lapsed    (read-only)
 *
 * Dates are compared as calendar days in the app time zone (config.php sets
 * Africa/Blantyre). The end date itself is still covered: on the day
 * trialEndsAt / paidUntil equals today the group is writable, with daysLeft 0.
 */

if (!function_exists('subscription_parse_date')) {
    /**
     * A Y-m-d (or Y-m-d H:i:s) value as a midnight DateTimeImmutable, or null
     * when it is not a real calendar date.
     */
    function subscription_parse_date($value): ?DateTimeImmutable
    {
        if (!is_string($value) || strlen($value) < 10) {
            return null;
        }
        $ymd = substr($value, 0, 10);
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);
        if ($d === false || $d->format('Y-m-d') !== $ymd) {
            return null;
        }
        return $d;
    }
}

if (!function_exists('group_subscription_state')) {
    /**
     * @param array  $groupRow  needs subscriptionStatus, trialEndsAt, paidUntil
     * @param string $todayYmd  today as Y-m-d (app time zone)
     * @return array{state:string, daysLeft:?int, writable:bool}
     */
    function group_subscription_state(array $groupRow, string $todayYmd): array
    {
        $today = subscription_parse_date($todayYmd);
        if ($today === null) {
            throw new InvalidArgumentException('todayYmd must be a Y-m-d date.');
        }

        $status = (string) ($groupRow['subscriptionStatus'] ?? 'auto');

        if ($status === 'suspended') {
            return ['state' => 'suspended', 'daysLeft' => null, 'writable' => false];
        }
        if ($status === 'exempt') {
            return ['state' => 'exempt', 'daysLeft' => null, 'writable' => true];
        }

        $rawPaid = $groupRow['paidUntil'] ?? null;
        $rawTrial = $groupRow['trialEndsAt'] ?? null;
        $rawPaid = $rawPaid === '' ? null : $rawPaid;
        $rawTrial = $rawTrial === '' ? null : $rawTrial;

        // A present but unparseable date never grants access (fail closed).
        $paid = subscription_parse_date($rawPaid);
        $trial = subscription_parse_date($rawTrial);

        if ($paid !== null && $paid >= $today) {
            return ['state' => 'active', 'daysLeft' => (int) $today->diff($paid)->days, 'writable' => true];
        }
        if ($trial !== null && $trial >= $today) {
            return ['state' => 'trial', 'daysLeft' => (int) $today->diff($trial)->days, 'writable' => true];
        }
        if ($rawPaid === null && $rawTrial === null) {
            return ['state' => 'unmanaged', 'daysLeft' => null, 'writable' => true];
        }
        return ['state' => 'lapsed', 'daysLeft' => 0, 'writable' => false];
    }
}

if (!function_exists('subscription_today')) {
    /** Today as Y-m-d in the app time zone. */
    function subscription_today(): string
    {
        return (new DateTimeImmutable('today'))->format('Y-m-d');
    }
}

if (!function_exists('group_is_writable')) {
    /**
     * Whether the group may be changed today. A missing group is not writable.
     */
    function group_is_writable(PDO $pdo, string $groupId): bool
    {
        $stmt = $pdo->prepare(
            'SELECT subscriptionStatus, trialEndsAt, paidUntil FROM `groups` WHERE groupId = :groupId LIMIT 1'
        );
        $stmt->execute([':groupId' => $groupId]);
        $row = $stmt->fetch();
        $stmt->closeCursor();

        if ($row === false) {
            return false;
        }
        return group_subscription_state($row, subscription_today())['writable'];
    }
}
