<?php
/**
 * Member endpoints: list roster, add member, change role, change status.
 * Every group-scoped action re-checks the caller's role server-side via
 * require_role() against the members table — a client-supplied role is never
 * trusted. All queries are prepared statements.
 */

require_once __DIR__ . '/../lib/http.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/membership.php';
require_once __DIR__ . '/../lib/mailer.php';
require_once __DIR__ . '/../lib/validate.php';   // bn_normalize_phone_fields
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/payments.php';        // payment_write_audit
require_once __DIR__ . '/password_reset.php';  // password_reset_issue, password_reset_mask_email
require_once __DIR__ . '/loans.php';           // loan_format_mwk (members.loanLimits audit text)

if (!function_exists('list_members')) {
    function list_members(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        $caller = require_role($groupId, ['member', 'admin', 'senior_admin', 'treasurer']);
        $canViewKyc = in_array($caller['role'], ['admin', 'senior_admin', 'treasurer'], true);

        $pdo = getDbConnection();
        if ($canViewKyc) {
            // Try with KYC columns first; if migration 011 hasn't run, fall back.
            try {
                $stmt = $pdo->prepare(
                    'SELECT members.groupId, members.uid, members.fullName, members.email, members.phone, '
                    . 'members.whatsappNumber, members.profileImageUrl, members.role, members.status, '
                    . 'members.joinedAt, members.invitedBy, members.seedMoneyPaid, '
                    . 'members.monthlyContributionsCurrent, members.eligibleForLoan, members.createdAt, '
                    . 'members.updatedAt, members.exitReason, members.exitDate, members.exitSettledAt, '
                    . 'members.exitSettledAmount, members.exitLoanWrittenOff, members.exitPaidTo, '
                    . 'members.maxLoanAmount, members.maxActiveLoans, '
                    . 'users.address, users.nationality, users.occupation, users.dateOfBirth, '
                    . 'users.guarantorName, users.guarantorPhone, '
                    . 'users.guarantorRelationship, users.guarantorAddress, users.collateralDescription, '
                    . 'users.idType, users.idNumber, users.nextOfKinName, users.nextOfKinPhone, '
                    . 'users.nextOfKinRelationship '
                    . 'FROM members JOIN users ON members.uid = users.uid '
                    . 'WHERE members.groupId = :groupId ORDER BY members.joinedAt ASC'
                );
                $stmt->execute([':groupId' => $groupId]);
                $members = $stmt->fetchAll();
            } catch (PDOException $e) {
                if (stripos($e->getMessage(), 'Unknown column') !== false) {
                    // KYC migration not applied — retry without KYC columns
                    $stmt = $pdo->prepare(
                        'SELECT members.groupId, members.uid, members.fullName, members.email, members.phone, '
                        . 'members.whatsappNumber, members.profileImageUrl, members.role, members.status, '
                        . 'members.joinedAt, members.invitedBy, members.seedMoneyPaid, '
                        . 'members.monthlyContributionsCurrent, members.eligibleForLoan, members.createdAt, '
                        . 'members.updatedAt, members.exitReason, members.exitDate, members.exitSettledAt, '
                        . 'members.exitSettledAmount, members.exitLoanWrittenOff, members.exitPaidTo, '
                    . 'members.maxLoanAmount, members.maxActiveLoans, '
                        . 'users.address, users.nationality, users.occupation, users.dateOfBirth '
                        . 'FROM members JOIN users ON members.uid = users.uid '
                        . 'WHERE members.groupId = :groupId ORDER BY members.joinedAt ASC'
                    );
                    $stmt->execute([':groupId' => $groupId]);
                    $members = $stmt->fetchAll();
                } else {
                    throw $e;
                }
            }
        } else {
            $stmt = $pdo->prepare(
                'SELECT groupId, uid, fullName, email, phone, whatsappNumber, profileImageUrl, '
                . 'role, status, joinedAt, invitedBy, seedMoneyPaid, monthlyContributionsCurrent, '
                . 'eligibleForLoan, createdAt, updatedAt '
                . 'FROM members WHERE groupId = :groupId ORDER BY joinedAt ASC'
            );
            $stmt->execute([':groupId' => $groupId]);
            $members = $stmt->fetchAll();
        }

        json_response(['members' => $members]);
    }
}

if (!function_exists('add_member')) {
    function add_member(): void
    {
        $body = read_json_body();
        $groupId = (string) ($body['groupId'] ?? '');
        $email = trim((string) ($body['email'] ?? ''));

        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }
        if ($email === '') {
            json_error('email is required.', 422);
        }

        $caller = require_role($groupId, ['admin', 'senior_admin', 'treasurer']);

        $pdo = getDbConnection();

        // Look up the invited user's profile — never trust client-supplied
        // fullName/email for the denormalised member fields.
        $userStmt = $pdo->prepare('SELECT uid, email, fullName FROM users WHERE email = :email LIMIT 1');
        $userStmt->execute([':email' => $email]);
        $userRow = $userStmt->fetch();

        if ($userRow === false) {
            json_error('No user with that email.', 404);
        }

        $existsStmt = $pdo->prepare(
            'SELECT 1 FROM members WHERE groupId = :groupId AND uid = :uid LIMIT 1'
        );
        $existsStmt->execute([':groupId' => $groupId, ':uid' => $userRow['uid']]);
        if ($existsStmt->fetch() !== false) {
            json_error('This user is already a member of the group.', 409);
        }

        // Money Masters rulebook: a group is capped at 30 members. Checked after
        // the duplicate guard so re-adding an existing member reports "already a
        // member", not "group full".
        assert_group_has_capacity($pdo, $groupId);

        try {
            $insertStmt = $pdo->prepare(
                'INSERT INTO members '
                . '(groupId, uid, fullName, email, role, status, joinedAt, invitedBy, '
                . 'seedMoneyPaid, monthlyContributionsCurrent, eligibleForLoan, createdAt, updatedAt) '
                . 'VALUES (:groupId, :uid, :fullName, :email, :role, :status, NOW(), :invitedBy, '
                . ':seedMoneyPaid, :monthlyContributionsCurrent, :eligibleForLoan, NOW(), NOW())'
            );
            $insertStmt->execute([
                ':groupId' => $groupId,
                ':uid' => $userRow['uid'],
                ':fullName' => $userRow['fullName'],
                ':email' => $userRow['email'],
                ':role' => 'member',
                ':status' => 'active',
                ':invitedBy' => $caller['uid'],
                ':seedMoneyPaid' => 0,
                ':monthlyContributionsCurrent' => 0,
                ':eligibleForLoan' => 0,
            ]);
        } catch (PDOException $e) {
            // 1062 = ER_DUP_ENTRY. The (groupId, uid) PK is the authority — the
            // earlier existence check is best-effort under concurrency.
            if ((int) $e->errorInfo[1] === 1062) {
                json_error('This user is already a member of the group.', 409);
            }
            throw $e;
        }

        $selectStmt = $pdo->prepare(
            'SELECT groupId, uid, fullName, email, phone, whatsappNumber, profileImageUrl, '
            . 'role, status, joinedAt, invitedBy, seedMoneyPaid, monthlyContributionsCurrent, '
            . 'eligibleForLoan, createdAt, updatedAt '
            . 'FROM members WHERE groupId = :groupId AND uid = :uid LIMIT 1'
        );
        $selectStmt->execute([':groupId' => $groupId, ':uid' => $userRow['uid']]);
        $member = $selectStmt->fetch();

        json_response($member, 201);
    }
}

if (!function_exists('change_member_role')) {
    function change_member_role(): void
    {
        $body = read_json_body();
        $groupId = (string) ($body['groupId'] ?? '');
        $uid = (string) ($body['uid'] ?? '');
        $role = (string) ($body['role'] ?? '');

        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }
        if ($uid === '') {
            json_error('uid is required.', 422);
        }

        // The set of roles that may be ASSIGNED, not a caller gate. 'treasurer'
        // is assignable (otherwise no group could ever have one); the caller gate
        // below is unchanged.
        $allowedRoles = ['member', 'admin', 'senior_admin', 'treasurer'];
        if (!in_array($role, $allowedRoles, true)) {
            json_error('Invalid role value.', 422);
        }

        // Senior-admin ONLY — deliberately excludes admin AND treasurer. Changing
        // roles is how privilege is granted, so it stays at the top privilege.
        require_role($groupId, ['senior_admin']);

        $pdo = getDbConnection();

        $pdo->beginTransaction();
        try {
            $currentStmt = $pdo->prepare(
                'SELECT role FROM members WHERE groupId = :groupId AND uid = :uid LIMIT 1 FOR UPDATE'
            );
            $currentStmt->execute([':groupId' => $groupId, ':uid' => $uid]);
            $currentRow = $currentStmt->fetch();

            if ($currentRow === false) {
                $pdo->rollBack();
                json_error('Member not found.', 404);
            }

            if ($currentRow['role'] === 'senior_admin' && $role !== 'senior_admin') {
                $countStmt = $pdo->prepare(
                    "SELECT COUNT(*) AS n FROM members WHERE groupId = :groupId AND role = 'senior_admin'"
                );
                $countStmt->execute([':groupId' => $groupId]);
                $count = (int) $countStmt->fetch()['n'];

                if ($count <= 1) {
                    $pdo->rollBack();
                    json_error('A group must retain at least one senior admin.', 409);
                }
            }

            $updateStmt = $pdo->prepare(
                'UPDATE members SET role = :role, updatedAt = NOW() '
                . 'WHERE groupId = :groupId AND uid = :uid'
            );
            $updateStmt->execute([
                ':role' => $role,
                ':groupId' => $groupId,
                ':uid' => $uid,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $selectStmt = $pdo->prepare(
            'SELECT groupId, uid, fullName, email, phone, whatsappNumber, profileImageUrl, '
            . 'role, status, joinedAt, invitedBy, seedMoneyPaid, monthlyContributionsCurrent, '
            . 'eligibleForLoan, createdAt, updatedAt '
            . 'FROM members WHERE groupId = :groupId AND uid = :uid LIMIT 1'
        );
        $selectStmt->execute([':groupId' => $groupId, ':uid' => $uid]);
        $member = $selectStmt->fetch();

        json_response($member);
    }
}

if (!function_exists('member_select_row')) {
    /**
     * The canonical member row shape, shared by every endpoint in this file
     * that returns a member.
     */
    function member_select_row(PDO $pdo, string $groupId, string $uid): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT groupId, uid, fullName, email, phone, whatsappNumber, profileImageUrl, '
            . 'role, status, joinedAt, invitedBy, seedMoneyPaid, monthlyContributionsCurrent, '
            . 'eligibleForLoan, createdAt, updatedAt '
            . 'FROM members WHERE groupId = :groupId AND uid = :uid LIMIT 1'
        );
        $stmt->execute([':groupId' => $groupId, ':uid' => $uid]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }
}

// Column widths (characters, utf8mb4) from database/schema.sql: members.phone
// and members.whatsappNumber varchar(20); users.nextOfKinName varchar(255),
// nextOfKinPhone varchar(20), nextOfKinRelationship varchar(100). SHEETS_PLAN D9.
const MEMBER_CONTACT_MAX_LENGTHS = [
    'phone' => 20,
    'whatsappNumber' => 20,
    'nextOfKinName' => 255,
    'nextOfKinPhone' => 20,
    'nextOfKinRelationship' => 100,
];

const MEMBER_SHARED_USERS_REFUSAL = 'This person is also in another group, so only they can change their personal '
    . 'details. You can still change their name, phone and WhatsApp for this group.';

if (!function_exists('member_users_row_is_shared')) {
    /**
     * True when the person's `users` row is not this group's alone: they are a
     * member of any other group, or a platform admin. One group's admin must
     * not then change the shared row (reviewer-critical 2026-12-09).
     */
    function member_users_row_is_shared(PDO $pdo, string $groupId, string $uid): bool
    {
        $stmt = $pdo->prepare(
            'SELECT (SELECT COUNT(*) FROM members WHERE uid = :uid AND groupId <> :groupId) AS other, '
            . '(SELECT isPlatformAdmin FROM users WHERE uid = :uid2) AS platform'
        );
        $stmt->execute([':uid' => $uid, ':groupId' => $groupId, ':uid2' => $uid]);
        $r = $stmt->fetch();
        return $r !== false && ((int) $r['other'] > 0 || (int) $r['platform'] === 1);
    }
}

// The KYC keys member_update_contacts_core writes to `users` (same list as its $kycFields).
const MEMBER_KYC_FIELDS = [
    'guarantorName', 'guarantorPhone', 'guarantorRelationship', 'guarantorAddress',
    'collateralDescription', 'idType', 'idNumber',
    'nextOfKinName', 'nextOfKinPhone', 'nextOfKinRelationship',
];

// MEMBER_EDIT_PLAN E3: every personal field an admin may edit through
// members.update, with the plain name shown in Activity and in the member's
// notice. Email is deliberately absent (S3: members.changeEmail).
const MEMBER_EDIT_LABELS = [
    'fullName' => 'Name',
    'phone' => 'Phone',
    'whatsappNumber' => 'WhatsApp',
    'profileImageUrl' => 'Photo',
    'address' => 'Address',
    'nationality' => 'Nationality',
    'occupation' => 'Occupation',
    'dateOfBirth' => 'Date of birth',
    'idType' => 'ID type',
    'idNumber' => 'ID number',
    'nextOfKinName' => 'Next of kin name',
    'nextOfKinPhone' => 'Next of kin phone',
    'nextOfKinRelationship' => 'Next of kin relationship',
    'guarantorName' => 'Guarantor name',
    'guarantorPhone' => 'Guarantor phone',
    'guarantorRelationship' => 'Guarantor relationship',
    'guarantorAddress' => 'Guarantor address',
    'collateralDescription' => 'Collateral',
];

if (!function_exists('member_update_contacts_core')) {
    /**
     * The shared write behind members.update and sheet.saveMembers.
     *
     * Explicit whitelist of literal column fragments — never build the SET
     * clause from raw client keys. role, status, groupId, uid and every
     * money/eligibility column are NEVER reachable here. Keys of $fields that
     * are not on the whitelist are ignored (as members.update always did).
     * The members fields are phone, whatsappNumber, profileImageUrl, fullName;
     * the KYC fields live on `users` (per person, so shared across that
     * person's groups). Either set may be empty, not both.
     *
     * Never emits a response and never begins, commits or rolls back: safe
     * inside a caller's transaction.
     *
     * @return array|null the members row after the update
     * @throws BnRefusal 422 empty fullName / nothing to update / too long; 404 not a member
     */
    function member_update_contacts_core(PDO $pdo, string $groupId, string $uid, array $fields): ?array
    {
        // Phone fields must be phone numbers (9-15 digits); stored compact.
        $fields = bn_normalize_phone_fields($fields);

        $updates = [];
        $params = [':groupId' => $groupId, ':uid' => $uid];

        if (array_key_exists('phone', $fields)) {
            $updates[] = 'phone = :phone';
            $params[':phone'] = member_optional_text($fields['phone']);
        }
        if (array_key_exists('whatsappNumber', $fields)) {
            $updates[] = 'whatsappNumber = :whatsappNumber';
            $params[':whatsappNumber'] = member_optional_text($fields['whatsappNumber']);
        }
        if (array_key_exists('profileImageUrl', $fields)) {
            $updates[] = 'profileImageUrl = :profileImageUrl';
            $params[':profileImageUrl'] = member_optional_text($fields['profileImageUrl']);
        }
        if (array_key_exists('fullName', $fields)) {
            $fullName = trim((string) $fields['fullName']);
            if ($fullName === '') {
                throw new BnRefusal('fullName cannot be empty.', 422);
            }
            $updates[] = 'fullName = :fullName';
            $params[':fullName'] = $fullName;
        }

        // Optional KYC fields (guarantor, collateral, ID, next-of-kin) live on
        // `users`, not `members` — a per-person attribute, not per-membership.
        $kycFields = [
            'guarantorName', 'guarantorPhone', 'guarantorRelationship', 'guarantorAddress',
            'collateralDescription', 'idType', 'idNumber',
            'nextOfKinName', 'nextOfKinPhone', 'nextOfKinRelationship',
        ];

        $userUpdates = [];
        $userParams = [':uid' => $uid];
        foreach ($kycFields as $field) {
            if (array_key_exists($field, $fields)) {
                // Literal fragments only — $field comes from THIS hardcoded
                // list, never from the client's key set.
                $userUpdates[] = "{$field} = :{$field}";
                $userParams[":{$field}"] = member_optional_text($fields[$field]);
            }
        }

        if (empty($updates) && empty($userUpdates)) {
            throw new BnRefusal('No updatable fields provided.', 422);
        }

        $exists = member_select_row($pdo, $groupId, $uid);
        if ($exists === null) {
            throw new BnRefusal('Member not found.', 404);
        }

        // The `users` row is shared by every group the person is in: one
        // group's admin (members.update or the Sheet) may not change it then.
        if (!empty($userUpdates) && member_users_row_is_shared($pdo, $groupId, $uid)) {
            throw new BnRefusal(MEMBER_SHARED_USERS_REFUSAL, 409);
        }

        // D9: the stored (trimmed) value must fit its column; an over-long
        // value is a 422 here, never a database error.
        foreach (MEMBER_CONTACT_MAX_LENGTHS as $field => $max) {
            if (!array_key_exists($field, $fields)) {
                continue;
            }
            $value = member_optional_text($fields[$field]);
            if ($value !== null && mb_strlen($value, 'UTF-8') > $max) {
                throw new BnRefusal("{$field} is too long (at most {$max} characters).", 422);
            }
        }

        if (!empty($updates)) {
            $updates[] = 'updatedAt = NOW()';
            $sql = 'UPDATE members SET ' . implode(', ', $updates) . ' WHERE groupId = :groupId AND uid = :uid';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        }

        // $uid is already confirmed above to be a member of this groupId; no
        // additional auth check is added here.
        if (!empty($userUpdates)) {
            $userUpdates[] = 'updatedAt = NOW()';
            $userSql = 'UPDATE users SET ' . implode(', ', $userUpdates) . ' WHERE uid = :uid';
            try {
                $pdo->prepare($userSql)->execute($userParams);
            } catch (PDOException $e) {
                // If KYC columns don't exist yet (migration 011 not applied),
                // silently skip the KYC update — the member row was still saved.
                if (stripos($e->getMessage(), 'Unknown column') === false) {
                    throw $e;
                }
            }
        }

        return member_select_row($pdo, $groupId, $uid);
    }
}

if (!function_exists('update_member')) {
    /**
     * POST members.update — an admin edits a member's personal details
     * (MEMBER_EDIT_PLAN E3): the members-table fields and KYC keys through
     * member_update_contacts_core, plus address, nationality, occupation and
     * dateOfBirth on `users`, in one transaction with one audit row (field
     * names only) and a short notice to the member. Only a senior admin may
     * edit a senior admin. Email is never reachable here (members.changeEmail).
     *
     * role, status, groupId, uid and every money/eligibility column are NEVER
     * reachable through this endpoint; they have their own dedicated, more
     * tightly gated endpoints.
     */
    function update_member(): void
    {
        $body = read_json_body();
        $groupId = (string) ($body['groupId'] ?? '');
        $uid = (string) ($body['uid'] ?? '');

        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }
        if ($uid === '') {
            json_error('uid is required.', 422);
        }

        $caller = require_role($groupId, ['admin', 'senior_admin', 'treasurer']);

        // MEMBER_EDIT_PLAN E3 / S10: any whitelisted personal field is enough
        // (a body with only users-table fields is accepted). An empty fullName
        // is reported first, as before. Email is NOT here (S3): members.changeEmail.
        $changed = [];
        foreach (array_keys(MEMBER_EDIT_LABELS) as $field) {
            if (array_key_exists($field, $body)) {
                $changed[] = $field;
            }
        }
        if (array_key_exists('fullName', $body) && trim((string) $body['fullName']) === '') {
            json_error('fullName cannot be empty.', 422);
        }
        if ($changed === []) {
            json_error('No updatable fields provided.', 422);
        }

        // Phone fields must be phone numbers; the normalised values are what
        // both the members row and the users copy below receive.
        try {
            $body = bn_normalize_phone_fields($body);
        } catch (BnRefusal $e) {
            json_error($e->publicMessage, $e->httpCode);
        }

        // users-only personal fields (S1), validated before any write.
        $userOnly = [];
        foreach (['address', 'nationality', 'occupation'] as $field) {
            if (array_key_exists($field, $body)) {
                $userOnly[$field] = member_optional_text($body[$field]);
            }
        }
        foreach (['nationality' => 100, 'occupation' => 255] as $field => $max) {
            if (isset($userOnly[$field]) && mb_strlen($userOnly[$field], 'UTF-8') > $max) {
                json_error("{$field} is too long (at most {$max} characters).", 422);
            }
        }
        if (array_key_exists('dateOfBirth', $body)) {
            $dob = member_optional_text($body['dateOfBirth']);
            if ($dob !== null) {
                $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $dob);
                if ($parsed === false || $parsed->format('Y-m-d') !== $dob) {
                    json_error('Date of birth must be a valid date (YYYY-MM-DD).', 422);
                }
                $dob = $parsed->format('Y-m-d H:i:s');
            }
            $userOnly['dateOfBirth'] = $dob;
        }

        $pdo = getDbConnection();

        $target = member_select_row($pdo, $groupId, $uid);
        if ($target === null) {
            json_error('Member not found.', 404);
        }
        // Same rule as members.role: only a senior admin acts on a senior admin.
        if ($target['role'] === 'senior_admin' && $caller['role'] !== 'senior_admin') {
            json_error("Only the chair can change a chair's details.", 403);
        }

        // users-table fields of a person who is also in another group (or a
        // platform admin) are refused before anything is written (all-or-nothing).
        $shared = member_users_row_is_shared($pdo, $groupId, $uid);
        if ($shared && ($userOnly !== [] || array_intersect(MEMBER_KYC_FIELDS, $changed) !== [])) {
            json_error(MEMBER_SHARED_USERS_REFUSAL, 409);
        }

        $coreKeys = array_merge(['phone', 'whatsappNumber', 'profileImageUrl', 'fullName'], MEMBER_KYC_FIELDS);
        $hasCoreField = array_intersect($coreKeys, $changed) !== [];

        $pdo->beginTransaction();
        try {
            if ($hasCoreField) {
                member_update_contacts_core($pdo, $groupId, $uid, $body);
            }

            // fullName / phone / whatsappNumber live on BOTH tables (S1). For a
            // person in this group only, the users copy follows the admin's edit
            // (their Settings form reads users.* and writes it back to every
            // members row). For a shared person, only this group's members row.
            $userSet = [];
            $userParams = [':uid' => $uid];
            if (!$shared && array_key_exists('fullName', $body)) {
                $userSet[] = 'fullName = :fullName';
                $userParams[':fullName'] = trim((string) $body['fullName']);
            }
            foreach (['phone', 'whatsappNumber'] as $field) {
                if (!$shared && array_key_exists($field, $body)) {
                    $userSet[] = "{$field} = :{$field}";
                    $userParams[":{$field}"] = member_optional_text($body[$field]);
                }
            }
            foreach ($userOnly as $field => $value) {
                // $field comes from the literal lists above, never from the client's key set.
                $userSet[] = "{$field} = :{$field}";
                $userParams[":{$field}"] = $value;
            }
            if ($userSet !== []) {
                $userSet[] = 'updatedAt = NOW()';
                $pdo->prepare('UPDATE users SET ' . implode(', ', $userSet) . ' WHERE uid = :uid')
                    ->execute($userParams);
            }

            // Activity: the changed field NAMES only, never the values.
            $labels = [];
            foreach ($changed as $field) {
                $labels[] = MEMBER_EDIT_LABELS[$field];
            }
            payment_write_audit($pdo, $caller, $groupId, 'mem-edit:' . bin2hex(random_bytes(16)),
                'members.detailsChanged', 'user', $uid, null,
                ['fields' => $changed, 'fieldsText' => implode(', ', $labels)]);

            $pdo->commit();
        } catch (BnRefusal $e) {
            $pdo->rollBack();
            json_error($e->publicMessage, $e->httpCode);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        member_details_changed_notice($pdo, $groupId, $uid, $labels);

        json_response(member_select_row($pdo, $groupId, $uid));
    }
}

if (!function_exists('set_member_loan_limits')) {
    /**
     * POST members.loanLimits {groupId, uid, maxLoanAmount?, maxActiveLoans?}
     * (LIMITS_PLAN, owner 2026-12-10). An admin or the chair sets ONE member's
     * own loan limits, higher or lower than the group's rule. A key left out is
     * not changed; null or "" clears it back to the group's rule. 0 is refused
     * (S6), so a member value never means "no cap".
     *
     * Admin / senior_admin only (S7: never a treasurer, never a member). Writes
     * only this group's members row, plus one audit row with the old and new
     * values (S8), shown in Activity to the admins and that member.
     */
    function set_member_loan_limits(): void
    {
        $body = read_json_body();
        $groupId = (string) ($body['groupId'] ?? '');
        $uid = (string) ($body['uid'] ?? '');

        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }
        if ($uid === '') {
            json_error('uid is required.', 422);
        }

        $caller = require_role($groupId, ['admin', 'senior_admin']);

        // Governance (main session 2026-12-10): nobody sets their own limits.
        if ($uid === (string) $caller['uid']) {
            json_error('Another admin must change your own loan limits.', 403);
        }

        $hasAmount = array_key_exists('maxLoanAmount', $body);
        $hasCount = array_key_exists('maxActiveLoans', $body);
        if (!$hasAmount && !$hasCount) {
            json_error('No loan limit given.', 422);
        }

        // Amount: a positive amount with at most 2 decimals, kept in minor units.
        $newAmountMinor = null;
        if ($hasAmount) {
            $raw = $body['maxLoanAmount'];
            if ($raw !== null && !(is_string($raw) && trim($raw) === '')) {
                if (!is_int($raw) && !is_string($raw)) {
                    json_error('The limit per loan must be an amount, for example 50000.', 422);
                }
                try {
                    $newAmountMinor = money_to_minor(trim((string) $raw));
                } catch (InvalidArgumentException $e) {
                    json_error('The limit per loan must be a positive amount with at most 2 decimals.', 422);
                }
                if ($newAmountMinor <= 0) {
                    json_error('The limit per loan must be more than 0. Leave it blank to use the group rule.', 422);
                }
                // DECIMAL(15,2) holds at most 9,999,999,999,999.99.
                if ($newAmountMinor > 999999999999999) {
                    json_error('The limit per loan is too large.', 422);
                }
            }
        }

        // Count: a whole number of at least 1.
        $newCount = null;
        if ($hasCount) {
            $raw = $body['maxActiveLoans'];
            if ($raw !== null && !(is_string($raw) && trim($raw) === '')) {
                $parsed = is_int($raw) || is_string($raw)
                    ? filter_var(trim((string) $raw), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]])
                    : false;
                if ($parsed === false) {
                    json_error('Loans at once must be a whole number of at least 1. Leave it blank to use the group rule.', 422);
                }
                $newCount = (int) $parsed;
            }
        }

        $pdo = getDbConnection();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'SELECT role, maxLoanAmount, maxActiveLoans FROM members WHERE groupId = :groupId AND uid = :uid FOR UPDATE'
            );
            $stmt->execute([':groupId' => $groupId, ':uid' => $uid]);
            $old = $stmt->fetch();
            if ($old === false) {
                $pdo->rollBack();
                json_error('Member not found.', 404);
            }
            // Same rule as members.role / members.update: only a senior admin acts on a senior admin.
            if ($old['role'] === 'senior_admin' && $caller['role'] !== 'senior_admin') {
                $pdo->rollBack();
                json_error("Only the chair can change a chair's loan limits.", 403);
            }

            $oldAmountMinor = $old['maxLoanAmount'] === null ? null : money_to_minor(trim((string) $old['maxLoanAmount']));
            $oldCount = $old['maxActiveLoans'] === null ? null : (int) $old['maxActiveLoans'];
            $finalAmountMinor = $hasAmount ? $newAmountMinor : $oldAmountMinor;
            $finalCount = $hasCount ? $newCount : $oldCount;

            $parts = [];
            if ($finalAmountMinor !== $oldAmountMinor) {
                $parts[] = 'Per loan: ' . ($oldAmountMinor === null ? 'group rule' : loan_format_mwk($oldAmountMinor))
                    . ' -> ' . ($finalAmountMinor === null ? 'group rule' : loan_format_mwk($finalAmountMinor));
            }
            if ($finalCount !== $oldCount) {
                $parts[] = 'Loans at once: ' . ($oldCount === null ? 'group rule' : (string) $oldCount)
                    . ' -> ' . ($finalCount === null ? 'group rule' : (string) $finalCount);
            }

            if ($parts !== []) {
                $pdo->prepare(
                    'UPDATE members SET maxLoanAmount = :amount, maxActiveLoans = :count, updatedAt = NOW() '
                    . 'WHERE groupId = :groupId AND uid = :uid'
                )->execute([
                    ':amount' => $finalAmountMinor === null ? null : money_from_minor($finalAmountMinor),
                    ':count' => $finalCount,
                    ':groupId' => $groupId,
                    ':uid' => $uid,
                ]);

                payment_write_audit($pdo, $caller, $groupId, 'mem-limits:' . bin2hex(random_bytes(16)),
                    'members.loanLimitsChanged', 'user', $uid,
                    [
                        'maxLoanAmount' => $oldAmountMinor === null ? null : money_from_minor($oldAmountMinor),
                        'maxActiveLoans' => $oldCount,
                    ],
                    [
                        'maxLoanAmount' => $finalAmountMinor === null ? null : money_from_minor($finalAmountMinor),
                        'maxActiveLoans' => $finalCount,
                        'limitsText' => implode('; ', $parts),
                    ]);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        json_response([
            'uid' => $uid,
            'maxLoanAmount' => $finalAmountMinor === null ? null : money_from_minor($finalAmountMinor),
            'maxActiveLoans' => $finalCount,
            'changed' => $parts !== [],
        ]);
    }
}

if (!function_exists('member_details_changed_notice')) {
    /**
     * "An admin changed your details" to the member's STORED users.email: the
     * field names only, never the values. A failure is logged only; the edit
     * already happened and is never reverted or hidden by it.
     */
    function member_details_changed_notice(PDO $pdo, string $groupId, string $uid, array $labels): void
    {
        try {
            if (!mail_is_configured()) {
                return;
            }
            $stmt = $pdo->prepare(
                'SELECT u.email, u.fullName, g.groupName FROM users u JOIN `groups` g ON g.groupId = :groupId '
                . 'WHERE u.uid = :uid LIMIT 1'
            );
            $stmt->execute([':groupId' => $groupId, ':uid' => $uid]);
            $row = $stmt->fetch();
            if ($row === false || trim((string) $row['email']) === '') {
                return;
            }
            $name = (string) $row['fullName'];
            $mail = bn_email_render([
                'heading' => 'Your details were changed',
                'greetingName' => $name,
                'paragraphs' => [
                    'An admin of ' . (string) $row['groupName'] . ' changed these details on your account: '
                        . implode(', ', $labels) . '.',
                    'If something is wrong, speak to your group admin.',
                ],
            ]);
            send_mail((string) $row['email'], $name, 'Your Bank Nkhonde details were changed', $mail['text'], $mail['html']);
        } catch (Throwable $e) {
            error_log('[members.update] notice failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('member_optional_text')) {
    /**
     * An absent/blank optional field is stored as NULL, not as an empty string.
     */
    function member_optional_text($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}

if (!function_exists('remove_member')) {
    /**
     * POST members.remove — permanently delete a membership row.
     *
     * SENIOR ADMIN ONLY. A member with ANY financial history (a loan, a
     * contribution payment, or a loan repayment) in this group must be
     * DEACTIVATED via members.status, never deleted — deleting them would
     * either be blocked by the ledger's ON DELETE RESTRICT on members.uid, or
     * (worse) silently orphan the audit trail if it were not. This endpoint
     * therefore refuses outright rather than let that ever be attempted.
     */
    function remove_member(): void
    {
        $body = read_json_body();
        $groupId = (string) ($body['groupId'] ?? '');
        $uid = (string) ($body['uid'] ?? '');

        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }
        if ($uid === '') {
            json_error('uid is required.', 422);
        }

        $caller = require_role($groupId, ['senior_admin']);

        if ($uid === $caller['uid']) {
            json_error('You cannot remove yourself.', 409);
        }

        $pdo = getDbConnection();

        $pdo->beginTransaction();
        try {
            $currentStmt = $pdo->prepare(
                'SELECT role FROM members WHERE groupId = :groupId AND uid = :uid LIMIT 1 FOR UPDATE'
            );
            $currentStmt->execute([':groupId' => $groupId, ':uid' => $uid]);
            $currentRow = $currentStmt->fetch();

            if ($currentRow === false) {
                $pdo->rollBack();
                json_error('Member not found.', 404);
            }

            if ($currentRow['role'] === 'senior_admin') {
                $countStmt = $pdo->prepare(
                    "SELECT COUNT(*) AS n FROM members "
                    . "WHERE groupId = :groupId AND role = 'senior_admin' AND status = 'active'"
                );
                $countStmt->execute([':groupId' => $groupId]);
                $count = (int) $countStmt->fetch()['n'];

                if ($count <= 1) {
                    $pdo->rollBack();
                    json_error('A group must retain at least one senior admin.', 409);
                }
            }

            // A member with ANY financial history must be deactivated, never
            // deleted. Checked across every ledger table this member could
            // appear in for this group.
            $loanStmt = $pdo->prepare(
                'SELECT 1 FROM loans WHERE groupId = :groupId AND borrowerId = :uid LIMIT 1'
            );
            $loanStmt->execute([':groupId' => $groupId, ':uid' => $uid]);
            if ($loanStmt->fetch() !== false) {
                $pdo->rollBack();
                json_error(
                    'This member has loan history in this group; deactivate them instead of removing them.',
                    409
                );
            }

            $paymentStmt = $pdo->prepare(
                'SELECT 1 FROM payments WHERE groupId = :groupId AND uid = :uid LIMIT 1'
            );
            $paymentStmt->execute([':groupId' => $groupId, ':uid' => $uid]);
            if ($paymentStmt->fetch() !== false) {
                $pdo->rollBack();
                json_error(
                    'This member has payment history in this group; deactivate them instead of removing them.',
                    409
                );
            }

            $repaymentStmt = $pdo->prepare(
                'SELECT 1 FROM loan_payments WHERE groupId = :groupId AND uid = :uid LIMIT 1'
            );
            $repaymentStmt->execute([':groupId' => $groupId, ':uid' => $uid]);
            if ($repaymentStmt->fetch() !== false) {
                $pdo->rollBack();
                json_error(
                    'This member has loan repayment history in this group; '
                    . 'deactivate them instead of removing them.',
                    409
                );
            }

            $deleteStmt = $pdo->prepare(
                'DELETE FROM members WHERE groupId = :groupId AND uid = :uid'
            );
            $deleteStmt->execute([':groupId' => $groupId, ':uid' => $uid]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        json_response(['removed' => true]);
    }
}

if (!function_exists('create_member')) {
    /**
     * POST members.create — create a brand new user account AND its
     * membership in ONE transaction. A user with no membership, or a
     * membership with no user, must be impossible.
     *
     * The caller's requested role is a REQUEST, not a grant: assigning
     * admin/senior_admin requires the CALLER to already be senior_admin,
     * mirroring change_member_role's privilege rule exactly.
     */
    function create_member(): void
    {
        $body = read_json_body();
        $groupId = (string) ($body['groupId'] ?? '');
        $email = trim((string) ($body['email'] ?? ''));
        $fullName = trim((string) ($body['fullName'] ?? ''));
        $role = (string) ($body['role'] ?? 'member');

        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            json_error('A valid email is required.', 422);
        }
        if ($fullName === '') {
            json_error('fullName is required.', 422);
        }

        $allowedRoles = ['member', 'admin', 'senior_admin', 'treasurer'];
        if (!in_array($role, $allowedRoles, true)) {
            json_error('Invalid role value.', 422);
        }

        $caller = require_role($groupId, ['admin', 'senior_admin', 'treasurer']);

        // The phone is checked only after the caller is known to be a group admin.
        try {
            $phone = bn_phone_normalize($body['phone'] ?? null, 'Phone');
        } catch (BnRefusal $e) {
            json_error($e->publicMessage, $e->httpCode);
        }

        // Granting admin/senior_admin requires the caller to already be
        // senior_admin — same privilege rule as change_member_role.
        if (in_array($role, ['admin', 'senior_admin'], true) && $caller['role'] !== 'senior_admin') {
            json_error('Only a senior admin may assign that role.', 403);
        }

        $uid = bin2hex(random_bytes(16));
        $temporaryPassword = bin2hex(random_bytes(8));
        $passwordHash = hash_password($temporaryPassword);

        $pdo = getDbConnection();

        // Money Masters rulebook: a group is capped at 30 members. Checked before
        // the transaction so a full group never even creates the new user row.
        assert_group_has_capacity($pdo, $groupId);

        $pdo->beginTransaction();
        try {
            $insertUser = $pdo->prepare(
                'INSERT INTO users (uid, email, fullName, phone, passwordHash, emailVerified, createdAt, updatedAt) '
                . 'VALUES (:uid, :email, :fullName, :phone, :passwordHash, 0, NOW(), NOW())'
            );
            $insertUser->execute([
                ':uid' => $uid,
                ':email' => $email,
                ':fullName' => $fullName,
                ':phone' => $phone,
                ':passwordHash' => $passwordHash,
            ]);

            $insertMember = $pdo->prepare(
                'INSERT INTO members '
                . '(groupId, uid, fullName, email, phone, role, status, joinedAt, invitedBy, '
                . 'seedMoneyPaid, monthlyContributionsCurrent, eligibleForLoan, createdAt, updatedAt) '
                . 'VALUES (:groupId, :uid, :fullName, :email, :phone, :role, :status, NOW(), :invitedBy, '
                . '0, 0, 0, NOW(), NOW())'
            );
            $insertMember->execute([
                ':groupId' => $groupId,
                ':uid' => $uid,
                ':fullName' => $fullName,
                ':email' => $email,
                ':phone' => $phone,
                ':role' => $role,
                ':status' => 'active',
                ':invitedBy' => $caller['uid'],
            ]);

            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // 1062 = ER_DUP_ENTRY, on users.email (the only unique key this
            // insert can collide on).
            if ((int) $e->errorInfo[1] === 1062) {
                json_error('A user with that email already exists.', 409);
            }
            throw $e;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $member = member_select_row($pdo, $groupId, $uid);
        $member['temporaryPassword'] = $temporaryPassword;

        json_response($member, 201);
    }
}

if (!function_exists('update_member_status')) {
    function update_member_status(): void
    {
        $body = read_json_body();
        $groupId = (string) ($body['groupId'] ?? '');
        $uid = (string) ($body['uid'] ?? '');
        $status = (string) ($body['status'] ?? '');

        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }
        if ($uid === '') {
            json_error('uid is required.', 422);
        }

        $allowedStatuses = ['active', 'inactive', 'suspended'];
        if (!in_array($status, $allowedStatuses, true)) {
            json_error('Invalid status value.', 422);
        }

        require_role($groupId, ['admin', 'senior_admin', 'treasurer']);

        $pdo = getDbConnection();

        $pdo->beginTransaction();
        try {
            $currentStmt = $pdo->prepare(
                'SELECT role, status FROM members WHERE groupId = :groupId AND uid = :uid LIMIT 1 FOR UPDATE'
            );
            $currentStmt->execute([':groupId' => $groupId, ':uid' => $uid]);
            $currentRow = $currentStmt->fetch();

            if ($currentRow === false) {
                $pdo->rollBack();
                json_error('Member not found.', 404);
            }

            if ($currentRow['role'] === 'senior_admin' && $status !== 'active') {
                $countStmt = $pdo->prepare(
                    "SELECT COUNT(*) AS n FROM members "
                    . "WHERE groupId = :groupId AND role = 'senior_admin' AND status = 'active'"
                );
                $countStmt->execute([':groupId' => $groupId]);
                $count = (int) $countStmt->fetch()['n'];

                if ($count <= 1) {
                    $pdo->rollBack();
                    json_error('A group must retain at least one senior admin.', 409);
                }
            }

            $updateStmt = $pdo->prepare(
                'UPDATE members SET status = :status, updatedAt = NOW() '
                . 'WHERE groupId = :groupId AND uid = :uid'
            );
            $updateStmt->execute([
                ':status' => $status,
                ':groupId' => $groupId,
                ':uid' => $uid,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $selectStmt = $pdo->prepare(
            'SELECT groupId, uid, fullName, email, phone, whatsappNumber, profileImageUrl, '
            . 'role, status, joinedAt, invitedBy, seedMoneyPaid, monthlyContributionsCurrent, '
            . 'eligibleForLoan, createdAt, updatedAt '
            . 'FROM members WHERE groupId = :groupId AND uid = :uid LIMIT 1'
        );
        $selectStmt->execute([':groupId' => $groupId, ':uid' => $uid]);
        $member = $selectStmt->fetch();

        json_response($member);
    }
}

if (!function_exists('send_member_password_reset')) {
    /**
     * POST members.sendPasswordReset {groupId, uid} — owner 2026-12-09: an admin
     * emails a member the SAME reset link as "Forgot password"; the member sets
     * their own password, the admin never sees or sets it.
     *
     * Admin roles only (re-checked here); the target must be a member of THIS
     * group (else 404). The mail goes to the target's STORED users.email. The
     * shared 3-per-15-minutes limit applies (429). sent:true only when the mail
     * actually went out. Never returns or logs the token.
     */
    function send_member_password_reset(): void
    {
        $body = read_json_body();
        $groupId = (string) ($body['groupId'] ?? '');
        $uid = (string) ($body['uid'] ?? '');

        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }
        if ($uid === '') {
            json_error('uid is required.', 422);
        }

        $caller = require_role($groupId, ['admin', 'senior_admin', 'treasurer']);

        $pdo = getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT u.uid, u.email, u.fullName FROM members m JOIN users u ON u.uid = m.uid '
            . 'WHERE m.groupId = :groupId AND m.uid = :uid LIMIT 1'
        );
        $stmt->execute([':groupId' => $groupId, ':uid' => $uid]);
        $target = $stmt->fetch();

        if ($target === false) {
            json_error('Member not found.', 404);
        }
        $email = trim((string) $target['email']);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            json_error('This member has no email address on their account.', 422);
        }
        if (!mail_is_configured()) {
            json_error('Email is not set up, so the reset email could not be sent.', 503);
        }

        $status = password_reset_issue($pdo, $target);
        if ($status === 'rate_limited') {
            json_error('A reset email was already sent to this member 3 times in the last 15 minutes. Try again later.', 429);
        }
        if ($status !== 'sent') {
            json_error('The reset email could not be sent. Try again later.', 502);
        }

        $sentTo = password_reset_mask_email($email);

        // Who sent a reset to whom (Activity: the target's own row only). Written
        // after the send: a failed audit is logged, never turned into "not sent".
        try {
            payment_write_audit($pdo, $caller, $groupId, 'pw-reset:' . bin2hex(random_bytes(16)),
                'members.passwordResetSent', 'user', (string) $target['uid'], null, ['sentTo' => $sentTo]);
        } catch (Throwable $e) {
            error_log('[members.sendPasswordReset] audit failed: ' . $e->getMessage());
        }

        json_response(['sent' => true, 'sentTo' => $sentTo]);
    }
}
