<?php
/**
 * The group's bank details: where members send money (SECURITY_PLAN B, owner 2026-12-09).
 *
 *   groups.bankDetails          GET  {groupId}                      all four roles (members need the full
 *                                                                   numbers to pay). details = null when never set.
 *   groups.bankDetails.request  POST {groupId, details, password}   ACTIVE senior admin only. Password re-entered
 *                                                                   (5 wrong in 15 min -> 429); a 6-digit code is
 *                                                                   emailed to the caller's STORED users.email.
 *                                                                   Nothing is applied yet.
 *   groups.bankDetails.confirm  POST {groupId, changeId, code}      the same active senior admin, within 15 minutes,
 *                                                                   at most 5 tries. Applies the change, writes the
 *                                                                   audit row (Activity, group-wide), then emails
 *                                                                   every active member old vs new, masked to the
 *                                                                   last 4 digits.
 *
 * Both POSTs are normal writes: a read-only group refuses them (require_role 402).
 * Copies email_change.php: only the sha256 of the code is stored, limits count rows,
 * single use through guarded UPDATEs. A send failure is an error, never "sent".
 */

require_once __DIR__ . '/../lib/http.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/password.php';
require_once __DIR__ . '/../lib/mailer.php';
require_once __DIR__ . '/../lib/email_template.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/payments.php';        // payment_write_audit
require_once __DIR__ . '/password_reset.php';  // password_reset_mask_email

/** Field => max length (characters). */
const BANK_DETAIL_FIELDS = [
    'bankName' => 100,
    'accountName' => 100,
    'accountNumber' => 40,
    'branch' => 100,
    'mobileMoneyProvider' => 50,
    'mobileMoneyName' => 100,
    'mobileMoneyNumber' => 20,
    'notes' => 200,
];
const BANK_DETAIL_MAX_ATTEMPTS = 5;
const BANK_DETAIL_MAX_PW_FAILURES = 5;

if (!function_exists('bank_details_validate')) {
    /**
     * Trim and check the submitted fields.
     * @return array{0: ?array, 1: ?string} [field => string|null, error]
     */
    function bank_details_validate($raw): array
    {
        if (!is_array($raw)) {
            return [null, 'The bank details are required.'];
        }
        $out = [];
        foreach (BANK_DETAIL_FIELDS as $field => $max) {
            $v = $raw[$field] ?? '';
            if (!is_string($v) && !is_int($v)) {
                return [null, 'The bank details are not valid.'];
            }
            $v = trim((string) $v);
            if ($v !== '' && (preg_match('/^[^\x00-\x1F\x7F]*$/u', $v) !== 1)) {
                return [null, 'The bank details contain characters that are not allowed.'];
            }
            if (mb_strlen($v, 'UTF-8') > $max) {
                return [null, 'One of the bank details is too long (at most ' . $max . ' characters).'];
            }
            $out[$field] = $v === '' ? null : $v;
        }

        foreach (['accountNumber' => '/^[0-9][0-9 \-]*$/', 'mobileMoneyNumber' => '/^\+?[0-9][0-9 \-]*$/'] as $f => $re) {
            if ($out[$f] !== null
                && (preg_match($re, $out[$f]) !== 1 || strlen(preg_replace('/\D/', '', $out[$f])) < 6)) {
                return [null, ($f === 'accountNumber' ? 'The account number' : 'The mobile money number')
                    . ' must be at least 6 digits (spaces and dashes are allowed).'];
            }
        }

        $bankUsed = $out['bankName'] !== null || $out['accountName'] !== null || $out['accountNumber'] !== null
            || $out['branch'] !== null;
        $mobileUsed = $out['mobileMoneyProvider'] !== null || $out['mobileMoneyName'] !== null
            || $out['mobileMoneyNumber'] !== null;
        if ($bankUsed && ($out['bankName'] === null || $out['accountName'] === null || $out['accountNumber'] === null)) {
            return [null, 'Fill in the bank name, the account name and the account number.'];
        }
        if ($mobileUsed && ($out['mobileMoneyProvider'] === null || $out['mobileMoneyNumber'] === null)) {
            return [null, 'Fill in the mobile money provider and number.'];
        }
        if (!$bankUsed && !$mobileUsed) {
            return [null, 'Enter a bank account or a mobile money number.'];
        }
        return [$out, null];
    }
}

if (!function_exists('bank_details_mask_number')) {
    /** "1001 2345 678" -> "****5678"; empty -> "not set". Only the last 4 digits ever leave in an alert. */
    function bank_details_mask_number(?string $number): string
    {
        $digits = preg_replace('/\D/', '', (string) $number);
        if ($digits === '') {
            return 'not set';
        }
        return '****' . substr($digits, -4);
    }
}

if (!function_exists('bank_details_masked')) {
    /** The details with both numbers masked and any digit run in the note masked too; null stays null. */
    function bank_details_masked(?array $d): ?array
    {
        if ($d === null) {
            return null;
        }
        $m = [];
        foreach (array_keys(BANK_DETAIL_FIELDS) as $f) {
            $m[$f] = isset($d[$f]) && $d[$f] !== '' ? (string) $d[$f] : null;
        }
        $m['accountNumber'] = $m['accountNumber'] === null ? null : bank_details_mask_number($m['accountNumber']);
        $m['mobileMoneyNumber'] = $m['mobileMoneyNumber'] === null ? null : bank_details_mask_number($m['mobileMoneyNumber']);
        if ($m['notes'] !== null) {
            $m['notes'] = preg_replace_callback('/\d[\d \-]{2,}\d/', fn ($x) => bank_details_mask_number($x[0]), $m['notes']);
        }
        return $m;
    }
}

if (!function_exists('bank_details_describe')) {
    /** One plain line of MASKED details for an email. */
    function bank_details_describe(?array $masked): string
    {
        if ($masked === null) {
            return 'none set';
        }
        $parts = [];
        if ($masked['bankName'] !== null) {
            $parts[] = 'Bank: ' . $masked['bankName']
                . ($masked['branch'] !== null ? ' (' . $masked['branch'] . ')' : '')
                . ', account name ' . (string) $masked['accountName']
                . ', account number ' . (string) $masked['accountNumber'];
        }
        if ($masked['mobileMoneyProvider'] !== null) {
            $parts[] = 'Mobile money: ' . $masked['mobileMoneyProvider']
                . ($masked['mobileMoneyName'] !== null ? ', name ' . $masked['mobileMoneyName'] : '')
                . ', number ' . (string) $masked['mobileMoneyNumber'];
        }
        if ($masked['notes'] !== null) {
            $parts[] = 'Note: ' . $masked['notes'];
        }
        return $parts === [] ? 'none set' : implode('. ', $parts) . '.';
    }
}

if (!function_exists('bank_details_current')) {
    /** The stored details (fields only), or null. $forUpdate locks the row (inside a transaction). */
    function bank_details_current(PDO $pdo, string $groupId, bool $forUpdate = false): ?array
    {
        $stmt = $pdo->prepare('SELECT ' . implode(', ', array_keys(BANK_DETAIL_FIELDS))
            . ' FROM group_bank_details WHERE groupId = :groupId LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->execute([':groupId' => $groupId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }
}

if (!function_exists('bank_details_caller_active')) {
    /** S1: require_role checks the role only; an exited or suspended chair keeps 'senior_admin'. */
    function bank_details_caller_active(PDO $pdo, string $groupId, string $uid, bool $forUpdate = false): bool
    {
        $stmt = $pdo->prepare('SELECT role, status FROM members WHERE groupId = :groupId AND uid = :uid LIMIT 1'
            . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->execute([':groupId' => $groupId, ':uid' => $uid]);
        $row = $stmt->fetch();
        return $row !== false && $row['role'] === 'senior_admin' && $row['status'] === 'active';
    }
}

if (!function_exists('get_group_bank_details')) {
    /** GET groups.bankDetails {groupId}. */
    function get_group_bank_details(): void
    {
        $groupId = trim((string) ($_GET['groupId'] ?? ''));
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }
        $caller = require_role($groupId, ['member', 'admin', 'senior_admin', 'treasurer']);
        $pdo = getDbConnection();

        $stmt = $pdo->prepare(
            'SELECT ' . implode(', ', array_map(fn ($f) => 'b.' . $f, array_keys(BANK_DETAIL_FIELDS)))
            . ", DATE_FORMAT(b.updatedAt, '%Y-%m-%d %H:%i:%s') AS updatedAt, u.fullName AS updatedByName "
            . 'FROM group_bank_details b LEFT JOIN users u ON u.uid = b.updatedBy WHERE b.groupId = :groupId LIMIT 1'
        );
        $stmt->execute([':groupId' => $groupId]);
        $row = $stmt->fetch();

        $details = null;
        if ($row !== false) {
            $details = [];
            foreach (array_keys(BANK_DETAIL_FIELDS) as $f) {
                $details[$f] = $row[$f] === null ? null : (string) $row[$f];
            }
        }

        json_response([
            'details' => $details,
            'updatedAt' => $row === false ? null : (string) $row['updatedAt'],
            'updatedByName' => $row === false || $row['updatedByName'] === null ? null : (string) $row['updatedByName'],
            'canChange' => bank_details_caller_active($pdo, $groupId, (string) $caller['uid']),
        ]);
    }
}

if (!function_exists('request_group_bank_details_change')) {
    /** POST groups.bankDetails.request {groupId, details, password} (B3). */
    function request_group_bank_details_change(): void
    {
        $body = read_json_body();
        $groupId = trim((string) ($body['groupId'] ?? ''));
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }
        $caller = require_role($groupId, ['senior_admin']);
        $uid = (string) $caller['uid'];
        $pdo = getDbConnection();

        if (!bank_details_caller_active($pdo, $groupId, $uid)) {
            json_error('Only an active chair can change the bank details.', 403);
        }

        $recent = $pdo->prepare(
            'SELECT COUNT(*) FROM bank_detail_pw_failures WHERE uid = :uid AND createdAt > (NOW() - INTERVAL 15 MINUTE)'
        );
        $recent->execute([':uid' => $uid]);
        if ((int) $recent->fetchColumn() >= BANK_DETAIL_MAX_PW_FAILURES) {
            json_error('Too many wrong passwords. Try again in 15 minutes.', 429);
        }

        $password = (string) ($body['password'] ?? '');
        if ($password === '') {
            json_error('Enter your password.', 422);
        }
        [$details, $problem] = bank_details_validate($body['details'] ?? null);
        if ($problem !== null) {
            json_error($problem, 422);
        }

        $stmt = $pdo->prepare('SELECT email, fullName, passwordHash FROM users WHERE uid = :uid LIMIT 1');
        $stmt->execute([':uid' => $uid]);
        $user = $stmt->fetch();
        $hash = $user !== false && is_string($user['passwordHash']) ? $user['passwordHash'] : '';
        if ($hash === '' || !verify_password($password, $hash)) {
            // Autocommit on purpose: a rolled-back transaction would erase the count.
            $pdo->prepare('INSERT INTO bank_detail_pw_failures (groupId, uid, createdAt) VALUES (:g, :u, NOW())')
                ->execute([':g' => $groupId, ':u' => $uid]);
            json_error('Your password is incorrect.', 403);
        }

        $current = bank_details_current($pdo, $groupId);
        // Strict: a loose == would call "0123" and "123" equal.
        if ($current !== null && $current === $details) {
            json_error("These are already the group's bank details.", 422);
        }
        if (!mail_is_configured()) {
            json_error('Email is not set up, so the code could not be sent. Nothing was changed.', 503);
        }

        // random_int ONLY; leading zeros kept. Only the sha256 is stored.
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE;

        $pdo->beginTransaction();
        try {
            // One pending change per group: an older code stops working.
            $pdo->prepare('UPDATE bank_detail_changes SET cancelledAt = NOW() '
                . 'WHERE groupId = :g AND confirmedAt IS NULL AND cancelledAt IS NULL')
                ->execute([':g' => $groupId]);
            $pdo->prepare(
                'INSERT INTO bank_detail_changes (groupId, requestedBy, oldJson, newJson, codeHash, attempts, expiresAt, createdAt) '
                . 'VALUES (:g, :u, :old, :new, :h, 0, (NOW() + INTERVAL 15 MINUTE), NOW())'
            )->execute([
                ':g' => $groupId,
                ':u' => $uid,
                ':old' => $current === null ? null : json_encode($current, $flags),
                ':new' => json_encode($details, $flags),
                ':h' => hash('sha256', $code),
            ]);
            $changeId = (int) $pdo->lastInsertId();
            $exp = $pdo->prepare("SELECT DATE_FORMAT(expiresAt, '%Y-%m-%d %H:%i:%s') FROM bank_detail_changes WHERE changeId = :id");
            $exp->execute([':id' => $changeId]);
            $expiresAt = (string) $exp->fetchColumn();
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $g = $pdo->prepare('SELECT groupName FROM `groups` WHERE groupId = :g LIMIT 1');
        $g->execute([':g' => $groupId]);
        $groupName = (string) ($g->fetchColumn() ?: '');
        $name = (string) $user['fullName'];
        try {
            $mail = bn_email_render([
                'heading' => 'Your code to change the bank details',
                'greetingName' => $name,
                'paragraphs' => [
                    'You asked to change the bank details of ' . $groupName . '.',
                    'Your code is ' . $code . '. It expires in 15 minutes. Nothing changes until you enter it.',
                    'If this was not you, do not share this code. Change your password now and tell your group.',
                ],
            ]);
            send_mail((string) $user['email'], $name, "Your code to change the group's bank details",
                $mail['text'], $mail['html']);
        } catch (Throwable $e) {
            error_log('[groups.bankDetails.request] send failed: ' . $e->getMessage());
            $pdo->prepare('UPDATE bank_detail_changes SET cancelledAt = NOW() '
                . 'WHERE changeId = :id AND confirmedAt IS NULL AND cancelledAt IS NULL')
                ->execute([':id' => $changeId]);
            json_error('The code could not be sent. Try again later. Nothing was changed.', 502);
        }

        json_response([
            'changeId' => $changeId,
            'sentTo' => password_reset_mask_email((string) $user['email']),
            'expiresAt' => $expiresAt,
        ]);
    }
}

if (!function_exists('confirm_group_bank_details_change')) {
    /** POST groups.bankDetails.confirm {groupId, changeId, code} (B4 + S3). */
    function confirm_group_bank_details_change(): void
    {
        $body = read_json_body();
        $groupId = trim((string) ($body['groupId'] ?? ''));
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }
        $caller = require_role($groupId, ['senior_admin']);
        $uid = (string) $caller['uid'];
        $pdo = getDbConnection();

        if (!bank_details_caller_active($pdo, $groupId, $uid)) {
            json_error('Only an active chair can change the bank details.', 403);
        }

        $changeId = (int) ($body['changeId'] ?? 0);
        $code = trim((string) ($body['code'] ?? ''));
        if ($changeId <= 0) {
            json_error('changeId is required.', 422);
        }
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            json_error('Enter the 6-digit code from the email.', 422);
        }

        $stmt = $pdo->prepare('SELECT requestedBy, newJson, codeHash FROM bank_detail_changes '
            . 'WHERE changeId = :id AND groupId = :g LIMIT 1');
        $stmt->execute([':id' => $changeId, ':g' => $groupId]);
        $change = $stmt->fetch();
        if ($change === false) {
            json_error('This change was not found. Start again.', 404);
        }
        // Checked before any try is spent, so another person cannot use up the tries.
        if ((string) $change['requestedBy'] !== $uid) {
            json_error('Only the person who asked for this change can confirm it.', 403);
        }

        $gone = 'This code has expired or was already used. Start the change again.';

        // S3: one guarded try, in autocommit (a rollback must not give the try back).
        $try = $pdo->prepare('UPDATE bank_detail_changes SET attempts = attempts + 1 WHERE changeId = :id '
            . 'AND attempts < ' . BANK_DETAIL_MAX_ATTEMPTS . ' AND confirmedAt IS NULL AND cancelledAt IS NULL '
            . 'AND expiresAt > NOW()');
        $try->execute([':id' => $changeId]);
        if ($try->rowCount() !== 1) {
            json_error($gone, 400);
        }

        if (!hash_equals((string) $change['codeHash'], hash('sha256', $code))) {
            $a = $pdo->prepare('SELECT attempts FROM bank_detail_changes WHERE changeId = :id');
            $a->execute([':id' => $changeId]);
            $left = BANK_DETAIL_MAX_ATTEMPTS - (int) $a->fetchColumn();
            if ($left <= 0) {
                $pdo->prepare('UPDATE bank_detail_changes SET cancelledAt = NOW() '
                    . 'WHERE changeId = :id AND confirmedAt IS NULL AND cancelledAt IS NULL')
                    ->execute([':id' => $changeId]);
                json_error('Wrong code. That was the last try, so the change was cancelled. Start again.', 400);
            }
            json_error('Wrong code. ' . $left . ($left === 1 ? ' try' : ' tries') . ' left.', 400);
        }

        $new = json_decode((string) $change['newJson'], true);
        [$new, $problem] = bank_details_validate($new);
        if ($problem !== null) {
            json_error($gone, 400);
        }

        $pdo->beginTransaction();
        try {
            // S1: re-checked under a lock at the moment of the change.
            if (!bank_details_caller_active($pdo, $groupId, $uid, true)) {
                $pdo->rollBack();
                json_error('Only an active chair can change the bank details.', 403);
            }
            // S3: "old" is what is stored NOW, not the request's snapshot.
            $old = bank_details_current($pdo, $groupId, true);

            $done = $pdo->prepare('UPDATE bank_detail_changes SET confirmedAt = NOW() WHERE changeId = :id '
                . 'AND confirmedAt IS NULL AND cancelledAt IS NULL AND expiresAt > NOW()');
            $done->execute([':id' => $changeId]);
            if ($done->rowCount() !== 1) {
                $pdo->rollBack();
                json_error($gone, 400);
            }

            $cols = array_keys(BANK_DETAIL_FIELDS);
            $params = [':groupId' => $groupId, ':updatedBy' => $uid];
            foreach ($cols as $f) {
                $params[':' . $f] = $new[$f];
            }
            $pdo->prepare(
                'INSERT INTO group_bank_details (groupId, ' . implode(', ', $cols) . ', updatedBy, updatedAt) VALUES '
                . '(:groupId, ' . implode(', ', array_map(fn ($f) => ':' . $f, $cols)) . ', :updatedBy, NOW()) '
                . 'ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(fn ($f) => $f . ' = VALUES(' . $f . ')', $cols))
                . ', updatedBy = VALUES(updatedBy), updatedAt = VALUES(updatedAt)'
            )->execute($params);

            payment_write_audit($pdo, $caller, $groupId, 'bank-chg:' . bin2hex(random_bytes(16)),
                'groups.bankDetailsChanged', 'group', $groupId, bank_details_masked($old), bank_details_masked($new));

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        // After commit: every active member (admins included) is told. Failures are logged only.
        $info = $pdo->prepare("SELECT g.groupName, u.fullName, DATE_FORMAT(b.updatedAt, '%e %b %Y, %H:%i') AS at "
            . 'FROM group_bank_details b JOIN `groups` g ON g.groupId = b.groupId JOIN users u ON u.uid = b.updatedBy '
            . 'WHERE b.groupId = :g LIMIT 1');
        $info->execute([':g' => $groupId]);
        $i = $info->fetch() ?: ['groupName' => '', 'fullName' => '', 'at' => ''];
        $before = bank_details_describe(bank_details_masked($old));
        $after = bank_details_describe(bank_details_masked($new));

        $to = $pdo->prepare("SELECT DISTINCT u.uid, u.email, u.fullName FROM members m JOIN users u ON u.uid = m.uid "
            . "WHERE m.groupId = :g AND m.status = 'active'");
        $to->execute([':g' => $groupId]);
        $recipients = $to->fetchAll();

        $sent = 0;
        $failed = 0;
        $configured = mail_is_configured();
        foreach ($recipients as $r) {
            $email = trim((string) $r['email']);
            if (!$configured || $email === '') {
                $failed++;
                continue;
            }
            try {
                $mail = bn_email_render([
                    'heading' => "The group's bank details changed",
                    'greetingName' => (string) $r['fullName'],
                    'paragraphs' => [
                        (string) $i['fullName'] . ' changed the bank details of ' . (string) $i['groupName']
                            . ' on ' . (string) $i['at'] . '.',
                        'Before: ' . $before,
                        'Now: ' . $after,
                        'Only the last 4 digits of each number are shown. The full details are on the pay screen.',
                        'If you did not expect this, contact your chair before you pay anything.',
                    ],
                ]);
                send_mail($email, (string) $r['fullName'], "The group's bank details changed", $mail['text'], $mail['html']);
                $sent++;
            } catch (Throwable $e) {
                $failed++;
                error_log('[groups.bankDetails.confirm] alert failed: ' . $e->getMessage());
            }
        }
        if (!$configured) {
            error_log('[groups.bankDetails.confirm] mail not configured: no alerts sent');
        }

        json_response(['saved' => true, 'alertsSent' => $sent, 'alertsFailed' => $failed]);
    }
}
