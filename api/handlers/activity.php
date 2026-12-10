<?php
/**
 * Activity (SIMPLIFY_PLAN C13, owner 2026-12-08 "just add the activity screen, really important").
 *
 * GET activity.list {groupId, uid?, type?, from?, to?, page?, perPage?}
 *
 * One newest-first feed built server-side as a UNION over the tables that already record what happened:
 * payments, loan_payments, loans (requested / approved / refused / paid out), members (joined / left / exit
 * payout), cycle_payouts (settled), group_expenses, money_reversals and audit_logs (rules.update and
 * groups.bankDetailsChanged, group-wide;
 * members.passwordResetSent, members.detailsChanged, members.loanLimitsChanged, members.emailChanged and
 * profile.emailChanged, penalty.waived: the target member's own row only).
 *
 * Access (enforced in SQL, never by the client):
 *  - admin / senior_admin / treasurer: the whole group.
 *  - member: rows ABOUT THEIR OWN uid (scope 'own' AND forUid = caller) plus group-wide rows (scope 'group':
 *    rules changed, share-out settled, group expenses, member joined / left; none of them carry another
 *    member's money). A member's uid param other than their own -> 403.
 *
 * Read-only. Amounts leave as money_from_minor strings (no SQL arithmetic on money).
 */

require_once __DIR__ . '/../lib/http.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/money.php';
require_once __DIR__ . '/../../config/database.php';

const ACTIVITY_ADMIN_ROLES = ['admin', 'senior_admin', 'treasurer'];
const ACTIVITY_TYPES = ['payment', 'repayment', 'loan', 'member', 'shareout', 'rules', 'expense', 'reversal'];
const ACTIVITY_PAGE_SIZES = [10, 25, 50];

if (!function_exists('activity_branches')) {
    /**
     * The UNION branches. Every branch selects the same columns:
     * at, type, what, byUid, forUid, amount, status, scope ('own' | 'group'), refId (stable tiebreak).
     * Each branch takes exactly one positional parameter: the groupId.
     * @return string[]
     */
    function activity_branches(): array
    {
        return [
            // Contribution payments. 'unpaid' rows are auto-created obligations, not activity. payments has no
            // recordedBy column: "by" is who approved / refused it, else who uploaded the proof, else the member.
            "SELECT COALESCE(p.approvedAt, p.rejectedAt, p.paidAt, p.createdAt) AS at, 'payment' AS type, "
            . "CONCAT_WS(' ', CASE p.paymentType WHEN 'seed_money' THEN 'Seed money' "
            . "WHEN 'monthly_contribution' THEN 'Monthly contribution' ELSE 'Service fee' END, "
            . "CASE WHEN p.paymentType = 'monthly_contribution' THEN p.month END, "
            . "CASE WHEN p.paymentType = 'monthly_contribution' THEN p.year END) AS what, "
            . 'COALESCE(p.approvedBy, p.rejectedBy, p.proofOfPaymentUploadedBy, p.uid) AS byUid, '
            . 'p.uid AS forUid, p.amountPaid AS amount, '
            . "CASE p.approvalStatus WHEN 'pending' THEN 'waiting' WHEN 'rejected' THEN 'refused' "
            . "ELSE 'counted' END AS status, 'own' AS scope, CONCAT('p:', p.paymentId) AS refId "
            . "FROM payments p WHERE p.groupId = ? AND p.approvalStatus <> 'unpaid'",

            // Loan repayments.
            "SELECT COALESCE(lp.approvedAt, lp.rejectedAt, lp.paidAt), 'repayment', "
            . "CONCAT_WS(' ', 'Loan repayment', l.loanNumber), COALESCE(lp.approvedBy, lp.rejectedBy, lp.uid), "
            . "lp.uid, lp.amount, CASE lp.status WHEN 'pending' THEN 'waiting' WHEN 'rejected' THEN 'refused' "
            . "WHEN 'reversed' THEN 'reversed' ELSE 'counted' END, 'own', CONCAT('lp:', lp.paymentId) "
            . 'FROM loan_payments lp LEFT JOIN loans l ON l.loanId = lp.loanId WHERE lp.groupId = ?',

            // Loan requested (a forced loan is given by the admin who forced it).
            "SELECT l.requestedAt, 'loan', CONCAT_WS(' ', CASE WHEN l.isForced = 1 THEN 'Loan given by the group' "
            . "ELSE 'Loan requested' END, l.loanNumber), "
            . 'CASE WHEN l.isForced = 1 THEN COALESCE(l.forcedBy, l.borrowerId) ELSE l.borrowerId END, '
            . "l.borrowerId, l.principalAmount, CASE l.status WHEN 'pending' THEN 'waiting' "
            . "WHEN 'rejected' THEN 'refused' ELSE 'done' END, 'own', CONCAT('lr:', l.loanId) "
            . 'FROM loans l WHERE l.groupId = ?',

            "SELECT l.approvedAt, 'loan', CONCAT_WS(' ', 'Loan approved', l.loanNumber), l.approvedBy, "
            . "l.borrowerId, COALESCE(l.approvedAmount, l.principalAmount), 'done', 'own', CONCAT('la:', l.loanId) "
            . 'FROM loans l WHERE l.groupId = ? AND l.approvedAt IS NOT NULL',

            "SELECT l.rejectedAt, 'loan', CONCAT_WS(' ', 'Loan refused', l.loanNumber), l.rejectedBy, "
            . "l.borrowerId, l.principalAmount, 'refused', 'own', CONCAT('lx:', l.loanId) "
            . 'FROM loans l WHERE l.groupId = ? AND l.rejectedAt IS NOT NULL',

            "SELECT l.disbursedAt, 'loan', CONCAT_WS(' ', 'Loan paid out', l.loanNumber), l.disbursedBy, "
            . "l.borrowerId, l.disbursedAmount, 'done', 'own', CONCAT('ld:', l.loanId) "
            . 'FROM loans l WHERE l.groupId = ? AND l.disbursedAt IS NOT NULL',

            // Members joined / left: group-wide, never with an amount.
            "SELECT m.joinedAt, 'member', 'Joined the group', m.invitedBy, m.uid, NULL, 'done', 'group', "
            . "CONCAT('mj:', m.uid) FROM members m WHERE m.groupId = ?",

            "SELECT COALESCE(m.exitRecordedAt, m.exitDate), 'member', CASE m.exitReason "
            . "WHEN 'deceased' THEN 'Passed away' WHEN 'terminated' THEN 'Removed from the group' "
            . "ELSE 'Left the group' END, m.exitRecordedBy, m.uid, NULL, 'done', 'group', CONCAT('mx:', m.uid) "
            . 'FROM members m WHERE m.groupId = ? AND m.exitReason IS NOT NULL',

            // The exit payout is that member's own money.
            "SELECT m.exitSettledAt, 'member', 'Exit payout', m.exitSettledBy, m.uid, m.exitSettledAmount, "
            . "'done', 'own', CONCAT('ms:', m.uid) "
            . 'FROM members m WHERE m.groupId = ? AND m.exitSettledAt IS NOT NULL',

            // Share-out: each member's own payout, plus one group-wide "settled" line per cycle (no amount).
            "SELECT cp.settledAt, 'shareout', 'Share-out payout', cp.settledBy, cp.uid, cp.payoutAmount, "
            . "'done', 'own', CONCAT('cp:', cp.payoutId) FROM cycle_payouts cp "
            . "WHERE cp.groupId = ? AND cp.status = 'settled' AND cp.settledAt IS NOT NULL",

            "SELECT MAX(cp.settledAt), 'shareout', 'Share-out settled', MAX(cp.settledBy), NULL, NULL, "
            . "'done', 'group', CONCAT('cs:', DATE_FORMAT(cp.cycleStartDate, '%Y%m%d%H%i%s')) FROM cycle_payouts cp "
            . "WHERE cp.groupId = ? AND cp.status = 'settled' AND cp.settledAt IS NOT NULL "
            . 'GROUP BY cp.cycleStartDate',

            // Group expenses: group money, group-wide.
            "SELECT ge.createdAt, 'expense', CASE ge.category WHEN 'bank_charge' THEN 'Group expense: bank charge' "
            . "WHEN 'transfer_fee' THEN 'Group expense: transfer fee' ELSE 'Group expense' END, ge.recordedBy, "
            . "NULL, ge.amount, CASE WHEN ge.voidedAt IS NULL THEN 'done' ELSE 'reversed' END, 'group', "
            . "CONCAT('ge:', ge.expenseId) FROM group_expenses ge WHERE ge.groupId = ?",

            // Reversals of a member's payment or repayment (C2b): who (reversedBy), whom (uid), the amount
            // and the reason in plain words; a late fee undone with it, and the one-admin mark (selfReversed).
            "SELECT mr.reversedAt, 'reversal', CONCAT(CASE mr.kind WHEN 'payment' THEN 'Payment reversed: ' "
            . "ELSE 'Loan repayment reversed: ' END, mr.reason, CASE WHEN mr.kind = 'payment' AND mr.penaltyAmount > 0 "
            . "THEN CONCAT(' (late fee ', mr.penaltyAmount, ' also undone)') ELSE '' END, "
            . "CASE WHEN JSON_UNQUOTE(JSON_EXTRACT(mr.beforeJson, '$.selfReversed')) = 'true' "
            . "THEN ' (own entry, only admin)' ELSE '' END), mr.reversedBy, mr.uid, mr.amount, 'reversed', 'own', "
            . "CONCAT('mr:', mr.reversalId) FROM money_reversals mr WHERE mr.groupId = ?",

            // Rules changes: ONLY action 'rules.update' (other audit rows carry no member scope).
            "SELECT al.timestamp, 'rules', 'Group rules changed', al.performedBy, NULL, NULL, 'done', 'group', "
            . "CONCAT('al:', al.logId) FROM audit_logs al WHERE al.groupId = ? AND al.action = 'rules.update'",

            // SECURITY_PLAN B4 + S4: the group's bank details changed. Group-wide (everyone pays there); the
            // numbers stay in the audit JSON (masked) and are never shown here.
            "SELECT al.timestamp, 'rules', 'Group bank details changed', al.performedBy, NULL, NULL, 'done', 'group', "
            . "CONCAT('al:', al.logId) FROM audit_logs al WHERE al.groupId = ? AND al.action = 'groups.bankDetailsChanged'",

            // An admin sent a password reset email (owner 2026-12-09): the target's OWN row (forUid = entityId),
            // so no other member sees it. No amount, no address.
            "SELECT al.timestamp, 'member', 'Password reset email sent', al.performedBy, al.entityId, NULL, 'done', "
            . "'own', CONCAT('al:', al.logId) FROM audit_logs al "
            . "WHERE al.groupId = ? AND al.action = 'members.passwordResetSent'",

            // MEMBER_EDIT_PLAN E3: an admin changed a member's details. The member's OWN row; the field NAMES
            // only (fieldsText), never the values.
            "SELECT al.timestamp, 'member', CONCAT('Details changed: ', COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT("
            . "al.changesAfterJson, '$.fieldsText')) AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci, '')), "
            . "al.performedBy, al.entityId, NULL, 'done', 'own', CONCAT('al:', al.logId) FROM audit_logs al "
            . "WHERE al.groupId = ? AND al.action = 'members.detailsChanged'",

            // LIMITS_PLAN S8: an admin set a member's own loan limits. The member's OWN row, with the old and new
            // limits as text (limitsText). No amount column: a limit is not money moved.
            "SELECT al.timestamp, 'member', CONCAT('Loan limits changed: ', COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT("
            . "al.changesAfterJson, '$.limitsText')) AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci, '')), "
            . "al.performedBy, al.entityId, NULL, 'done', 'own', CONCAT('al:', al.logId) FROM audit_logs al "
            . "WHERE al.groupId = ? AND al.action = 'members.loanLimitsChanged'",

            // E1 / E2: the sign-in email was changed (by an admin, or by the member through the confirm link).
            "SELECT al.timestamp, 'member', CASE al.action WHEN 'members.emailChanged' THEN 'Email changed by an admin' "
            . "ELSE 'Email changed' END, al.performedBy, al.entityId, NULL, 'done', 'own', CONCAT('al:', al.logId) "
            . "FROM audit_logs al WHERE al.groupId = ? AND al.action IN ('members.emailChanged', 'profile.emailChanged')",

            // Owner 2026-12-11: a late fee waived by an admin (whole or part). The member's OWN row (entityId = the
            // member), with the amount waived and the admin's reason; a loan fee files under loans, a contribution
            // fee under payments. An admin's own fee waived in a one-admin group is marked (selfWaived).
            "SELECT al.timestamp, CASE JSON_UNQUOTE(JSON_EXTRACT(al.changesAfterJson, '$.kind')) WHEN 'loan' "
            . "THEN 'loan' ELSE 'payment' END, CONCAT(CASE JSON_UNQUOTE(JSON_EXTRACT(al.changesAfterJson, '$.kind')) "
            . "WHEN 'loan' THEN 'Loan late fee waived: ' ELSE 'Contribution late fee waived: ' END, "
            . "COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(al.changesAfterJson, '$.reason')) AS CHAR CHARACTER SET utf8mb4) "
            . "COLLATE utf8mb4_unicode_ci, ''), CASE WHEN JSON_UNQUOTE(JSON_EXTRACT(al.changesAfterJson, '$.selfWaived')) "
            . "= 'true' THEN ' (own fee, only admin)' ELSE '' END), al.performedBy, al.entityId, "
            . "CAST(JSON_UNQUOTE(JSON_EXTRACT(al.changesAfterJson, '$.amount')) AS DECIMAL(15,2)), 'done', 'own', "
            . "CONCAT('al:', al.logId) FROM audit_logs al WHERE al.groupId = ? AND al.action = 'penalty.waived'",
        ];
    }
}

if (!function_exists('activity_date_param')) {
    /** 'YYYY-MM-DD' or '' (absent); anything else -> 422. */
    function activity_date_param(string $name): string
    {
        $raw = trim((string) ($_GET[$name] ?? ''));
        if ($raw === '') {
            return '';
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) !== 1
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            json_error($name . ' must be a date (YYYY-MM-DD).', 422);
        }
        return $raw;
    }
}

if (!function_exists('activity_list')) {
    function activity_list(): void
    {
        $groupId = trim((string) ($_GET['groupId'] ?? ''));
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        $caller = require_role($groupId, ['member', 'admin', 'senior_admin', 'treasurer']);
        $callerUid = (string) $caller['uid'];
        $isAdmin = in_array((string) $caller['role'], ACTIVITY_ADMIN_ROLES, true);

        $uid = trim((string) ($_GET['uid'] ?? ''));
        if ($uid !== '' && !$isAdmin && $uid !== $callerUid) {
            json_error('You do not have permission to perform this action.', 403);
        }

        $type = trim((string) ($_GET['type'] ?? ''));
        if ($type !== '' && !in_array($type, ACTIVITY_TYPES, true)) {
            json_error('type must be one of: ' . implode(', ', ACTIVITY_TYPES) . '.', 422);
        }

        $from = activity_date_param('from');
        $to = activity_date_param('to');

        $page = (int) ($_GET['page'] ?? 1);
        if ($page < 1) {
            $page = 1;
        }
        $perPageRaw = strtolower(trim((string) ($_GET['perPage'] ?? '10')));
        $perPage = 0; // 0 = All
        if ($perPageRaw !== 'all' && $perPageRaw !== '0') {
            $perPage = (int) $perPageRaw;
            if (!in_array($perPage, ACTIVITY_PAGE_SIZES, true)) {
                json_error('perPage must be 10, 25, 50 or all.', 422);
            }
        }

        $branches = activity_branches();
        $params = array_fill(0, count($branches), $groupId);
        $union = '(' . implode(') UNION ALL (', $branches) . ')';

        $where = ['a.at IS NOT NULL'];
        if (!$isAdmin) {
            // A member: their own rows plus group-wide rows, never another member's individual rows.
            $where[] = "(a.scope = 'group' OR (a.scope = 'own' AND a.forUid = ?))";
            $params[] = $callerUid;
        }
        if ($uid !== '') {
            $where[] = 'a.forUid = ?';
            $params[] = $uid;
        }
        if ($type !== '') {
            $where[] = 'a.type = ?';
            $params[] = $type;
        }
        if ($from !== '') {
            $where[] = 'a.at >= ?';
            $params[] = $from . ' 00:00:00';
        }
        if ($to !== '') {
            // Inclusive end date: everything before the start of the next day.
            $where[] = 'a.at < DATE_ADD(?, INTERVAL 1 DAY)';
            $params[] = $to . ' 00:00:00';
        }
        $whereSql = implode(' AND ', $where);

        $pdo = getDbConnection();

        $count = $pdo->prepare('SELECT COUNT(*) FROM (' . $union . ') a WHERE ' . $whereSql);
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $sql = "SELECT DATE_FORMAT(a.at, '%Y-%m-%d %H:%i:%s') AS at, a.type, a.what, a.amount, a.status, "
            . 'ub.fullName AS byName, uf.fullName AS forName '
            . 'FROM (' . $union . ') a '
            . 'LEFT JOIN users ub ON ub.uid = a.byUid '
            . 'LEFT JOIN users uf ON uf.uid = a.forUid '
            . 'WHERE ' . $whereSql . ' ORDER BY a.at DESC, a.refId DESC';
        if ($perPage > 0) {
            // Both are validated integers, so they are safe to inline (native prepares reject bound LIMIT strings).
            $sql .= ' LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage);
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $rows = [];
        foreach ($stmt->fetchAll() as $r) {
            $amount = null;
            if ($r['amount'] !== null) {
                $amount = money_from_minor(money_to_minor((string) $r['amount']));
            }
            $rows[] = [
                'at' => (string) $r['at'],
                'type' => (string) $r['type'],
                'what' => (string) $r['what'],
                'byName' => $r['byName'] === null ? null : (string) $r['byName'],
                'forName' => $r['forName'] === null ? null : (string) $r['forName'],
                'amount' => $amount,
                'status' => (string) $r['status'],
            ];
        }

        json_response([
            'rows' => $rows,
            'total' => $total,
            'page' => $perPage > 0 ? $page : 1,
            'perPage' => $perPage > 0 ? $perPage : 'all',
            'isAdmin' => $isAdmin,
        ]);
    }
}
