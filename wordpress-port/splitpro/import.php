<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Import a Splitwise JSON backup while preserving the original net debts.
 * People without a mapped WordPress account receive non-login participant IDs.
 *
 * @param array<string, mixed> $backup Splitwise JSON decoded as an associative array.
 * @param array<int|string, int> $wordpressUserMap Splitwise ID to WordPress user ID.
 * @return array<string, int>|WP_Error
 */
function splitpro_import_splitwise_backup(array $backup, int $actorId, array $wordpressUserMap = [], bool $createWordPressUsers = false, array $personDisplayNames = []): array|WP_Error
{
    global $wpdb;
    if (!get_user_by('id', $actorId)) {
        return new WP_Error('splitpro_import_actor_invalid', __('The importing WordPress user does not exist.', 'splitpro'), ['status' => 400]);
    }
    if (!user_can($actorId, 'manage_options')) {
        return new WP_Error('splitpro_import_forbidden', __('Only WordPress administrators can import Splitwise data.', 'splitpro'), ['status' => 403]);
    }
    if ($createWordPressUsers && !user_can($actorId, 'create_users')) {
        return new WP_Error('splitpro_import_create_users_forbidden', __('Du darfst keine WordPress-Konten erstellen.', 'splitpro'), ['status' => 403]);
    }
    if (!isset($backup['user']['id'], $backup['groups'], $backup['friends'], $backup['expenses']) || !is_array($backup['groups']) || !is_array($backup['friends']) || !is_array($backup['expenses'])) {
        return new WP_Error('splitpro_import_invalid_backup', __('The Splitwise backup is missing required data.', 'splitpro'), ['status' => 400]);
    }
    foreach ($wordpressUserMap as $externalId => $wordpressUserId) {
        if (!is_numeric($externalId) || !is_numeric($wordpressUserId) || (int) $wordpressUserId < 1 || !get_user_by('id', (int) $wordpressUserId)) {
            return new WP_Error('splitpro_import_invalid_mapping', __('A WordPress user mapping is invalid.', 'splitpro'), ['status' => 400]);
        }
    }
    $knownPeople = splitpro_collect_splitwise_people($backup);
    foreach ($personDisplayNames as $externalId => $displayName) {
        if (!isset($knownPeople[(string) $externalId]) || !is_string($displayName)) {
            return new WP_Error('splitpro_import_invalid_person_name', __('A selected Splitwise person name is invalid.', 'splitpro'), ['status' => 400]);
        }
        $personDisplayNames[(string) $externalId] = mb_substr(sanitize_text_field($displayName), 0, 191);
    }

    $savedMap = get_option('splitpro_splitwise_user_map_v1', []);
    $savedMap = is_array($savedMap) ? $savedMap : [];
    foreach ($savedMap as $externalId => $wordpressUserId) {
        if (!is_numeric($externalId) || !is_numeric($wordpressUserId) || !get_user_by('id', (int) $wordpressUserId)) {
            unset($savedMap[$externalId]);
        }
    }
    foreach ($wordpressUserMap as $externalId => $wordpressUserId) {
        $savedMap[(string) $externalId] = (int) $wordpressUserId;
    }
    $wordpressUserMap = $savedMap;
    $resolvedUserMap = $wordpressUserMap;
    $savedNames = get_option('splitpro_splitwise_person_names_v1', []);
    $savedNames = is_array($savedNames) ? $savedNames : [];
    foreach ($personDisplayNames as $externalId => $displayName) {
        if ('' === trim($displayName)) {
            unset($savedNames[(string) $externalId]);
        } else {
            $savedNames[(string) $externalId] = $displayName;
        }
    }

    $source = 'splitwise';
    $people = splitpro_collect_splitwise_people($backup);
    $personIds = [];
    $groups = $wpdb->prefix . 'splitpro_groups';
    $members = $wpdb->prefix . 'splitpro_group_members';
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $participants = $wpdb->prefix . 'splitpro_expense_participants';
    $importedPeople = $wpdb->prefix . 'splitpro_imported_people';
    $nameCharset = $wpdb->get_col_charset($expenses, 'name');
    if (is_wp_error($nameCharset) || false === $nameCharset) {
        $nameCharset = 'utf8mb3';
    }
    $nameColumnLength = $wpdb->get_col_length($expenses, 'name');
    $nameMaxLength = is_array($nameColumnLength) && isset($nameColumnLength['length'])
        ? max(1, (int) $nameColumnLength['length'])
        : 191;
    $now = current_time('mysql', true);
    $result = [
        'people' => 0,
        'wordpress_users_created' => 0,
        'people_without_email' => 0,
        'groups' => 0,
        'placeholder_groups' => 0,
        'memberships' => 0,
        'expenses' => 0,
        'multi_credit_expenses' => 0,
        'skipped_expenses' => 0,
        'recurring_expenses_pending' => 0,
        'balance_adjustments' => 0,
    ];

    $wpdb->query('START TRANSACTION');
    foreach ($people as $externalId => $person) {
        $mappedUserId = $wordpressUserMap[$externalId] ?? null;
        if (null === $mappedUserId && (string) $backup['user']['id'] === (string) $externalId) {
            $mappedUserId = $actorId;
        }
        if (null !== $mappedUserId) {
            $personIds[(string) $externalId] = (int) $mappedUserId;
            $resolvedUserMap[(string) $externalId] = (int) $mappedUserId;
            continue;
        }
        $email = sanitize_email((string) ($person['email'] ?? ''));
        $existingUserId = is_email($email) ? email_exists($email) : false;
        if ($existingUserId) {
            $personIds[(string) $externalId] = (int) $existingUserId;
            $resolvedUserMap[(string) $externalId] = (int) $existingUserId;
            continue;
        }
        if ($createWordPressUsers && is_email($email)) {
            $baseLogin = sanitize_user((string) strtok($email, '@'), true);
            if ('' === $baseLogin) {
                $baseLogin = 'splitpro-member';
            }
            $login = $baseLogin;
            while (username_exists($login)) {
                $login = $baseLogin . '-' . wp_generate_password(5, false, false);
            }
            $newUserId = wp_insert_user([
                'user_login' => $login,
                'user_pass' => wp_generate_password(64, true, true),
                'user_email' => $email,
                'display_name' => splitpro_splitwise_person_name($person, (string) $externalId),
                'role' => 'subscriber',
            ]);
            if (is_wp_error($newUserId)) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('splitpro_import_wp_user_failed', __('Could not create a minimally privileged WordPress account for an imported person.', 'splitpro'), ['status' => 500]);
            }
            $personIds[(string) $externalId] = (int) $newUserId;
            $resolvedUserMap[(string) $externalId] = (int) $newUserId;
            $result['wordpress_users_created']++;
            continue;
        }
        if (!is_email($email)) {
            $result['people_without_email']++;
        }
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$importedPeople} WHERE source_system = %s AND source_id = %s",
            $source,
            (string) $externalId
        ));
        if ($existing) {
            $displayName = $savedNames[(string) $externalId] ?? splitpro_splitwise_person_name($person, (string) $externalId);
            $updateCondition = isset($savedNames[(string) $externalId]) ? '' : " AND display_name = 'Imported participant'";
            $renamed = $wpdb->query($wpdb->prepare(
                "UPDATE {$importedPeople} SET display_name = %s WHERE id = %d{$updateCondition}",
                $displayName,
                (int) $existing
            ));
            if (false === $renamed) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('splitpro_import_person_failed', __('Could not update an imported participant label.', 'splitpro'), ['status' => 500]);
            }
            $personIds[(string) $externalId] = (int) $existing;
            continue;
        }
        $created = $wpdb->insert($importedPeople, [
            'source_system' => $source,
            'source_id' => (string) $externalId,
            'display_name' => $savedNames[(string) $externalId] ?? splitpro_splitwise_person_name($person, (string) $externalId),
            'created_at' => $now,
        ]);
        if (false === $created) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_import_person_failed', __('Could not save an imported participant.', 'splitpro'), ['status' => 500]);
        }
        $personIds[(string) $externalId] = (int) $wpdb->insert_id;
        $result['people']++;
    }

    // Apply mappings to people already imported in an earlier run. Expenses are
    // intentionally skipped below on repeat imports, so their references must be
    // migrated first to make a later user mapping take effect.
    foreach ($resolvedUserMap as $externalId => $wordpressUserId) {
        $placeholderId = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$importedPeople} WHERE source_system = %s AND source_id = %s",
            $source,
            (string) $externalId
        ));
        if ($placeholderId > 0 && $placeholderId !== (int) $wordpressUserId) {
            $relinked = splitpro_relink_imported_person($placeholderId, (int) $wordpressUserId);
            if (is_wp_error($relinked)) {
                $wpdb->query('ROLLBACK');
                return $relinked;
            }
            unset($personIds[(string) $externalId]);
            $personIds[(string) $externalId] = (int) $wordpressUserId;
        }
    }

    $groupIds = [];
    foreach ($backup['groups'] as $group) {
        if (!isset($group['id'])) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_import_group_invalid', __('A Splitwise group has no ID.', 'splitpro'), ['status' => 400]);
        }
        $externalId = (string) $group['id'];
        $groupId = splitpro_import_group($source, $externalId, sanitize_text_field((string) ($group['name'] ?? 'Imported Splitwise group')), $actorId, $now);
        if (is_wp_error($groupId)) {
            $wpdb->query('ROLLBACK');
            return $groupId;
        }
        $groupIds[$externalId] = $groupId;
        if (isset($group['members']) && is_array($group['members'])) {
            foreach ($group['members'] as $member) {
                $externalPersonId = (string) ($member['id'] ?? '');
                if (!isset($personIds[$externalPersonId])) {
                    continue;
                }
                $inserted = $wpdb->query($wpdb->prepare(
                    "INSERT IGNORE INTO {$members} (group_id, user_id, joined_at) VALUES (%d, %d, %s)",
                    $groupId,
                    $personIds[$externalPersonId],
                    $now
                ));
                if (false === $inserted) {
                    $wpdb->query('ROLLBACK');
                    return new WP_Error('splitpro_import_membership_failed', __('Could not save an imported group member.', 'splitpro'), ['status' => 500]);
                }
                $result['memberships'] += $inserted;
            }
        }
        $actorMember = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$members} (group_id, user_id, joined_at) VALUES (%d, %d, %s)",
            $groupId,
            $actorId,
            $now
        ));
        if (false === $actorMember) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_import_actor_membership_failed', __('Could not add the importing account to an imported group.', 'splitpro'), ['status' => 500]);
        }
        $result['memberships'] += $actorMember;
        $result['groups']++;
    }

    foreach ($backup['expenses'] as $expense) {
        if (!isset($expense['id'], $expense['cost'], $expense['currency_code'], $expense['repayments']) || !is_array($expense['repayments'])) {
            $result['skipped_expenses']++;
            continue;
        }
        $creditors = splitpro_splitwise_repayment_groups($expense['repayments'], $personIds);
        if (is_wp_error($creditors) || !$creditors) {
            $result['skipped_expenses']++;
            continue;
        }
        $externalGroupId = $expense['group_id'] ?? null;
        $groupId = null;
        if (null !== $externalGroupId && 0 !== (int) $externalGroupId) {
            $externalGroupId = (string) $externalGroupId;
            if (isset($groupIds[$externalGroupId])) {
                $groupId = $groupIds[$externalGroupId];
            } else {
                $groupId = splitpro_import_group($source, $externalGroupId, __('Imported group (details absent from backup)', 'splitpro'), $actorId, $now, true);
                if (is_wp_error($groupId)) {
                    $wpdb->query('ROLLBACK');
                    return $groupId;
                }
                $actorMember = $wpdb->query($wpdb->prepare(
                    "INSERT IGNORE INTO {$members} (group_id, user_id, joined_at) VALUES (%d, %d, %s)",
                    $groupId,
                    $actorId,
                    $now
                ));
                if (false === $actorMember) {
                    $wpdb->query('ROLLBACK');
                    return new WP_Error('splitpro_import_actor_membership_failed', __('Could not add the importing account to an incomplete imported group.', 'splitpro'), ['status' => 500]);
                }
                $result['memberships'] += $actorMember;
                $groupIds[$externalGroupId] = $groupId;
                $result['placeholder_groups']++;
            }
        }
        $date = splitpro_import_splitwise_date((string) ($expense['date'] ?? $now));
        $createdAt = splitpro_import_splitwise_date((string) ($expense['created_at'] ?? $expense['date'] ?? $now));
        $updatedAt = splitpro_import_splitwise_date((string) ($expense['updated_at'] ?? $expense['date'] ?? $now));
        $deletedAt = !empty($expense['deleted_at']) ? splitpro_import_splitwise_date((string) $expense['deleted_at']) : null;
        $currency = strtoupper((string) $expense['currency_code']);
        $cost = splitpro_import_splitwise_minor_units((string) $expense['cost']);
        if (is_wp_error($date) || is_wp_error($createdAt) || is_wp_error($updatedAt) || is_wp_error($deletedAt) || is_wp_error($cost) || !preg_match('/^[A-Z]{3}$/', $currency)) {
            $result['skipped_expenses']++;
            continue;
        }
        if (count($creditors) > 1) {
            $result['multi_credit_expenses']++;
        }
        foreach ($creditors as $creditorExternalId => $creditor) {
            $externalExpenseId = (string) $expense['id'];
            $sourceId = count($creditors) > 1 ? $externalExpenseId . ':credit:' . $creditorExternalId : $externalExpenseId;
            $existing = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$expenses} WHERE source_system = %s AND source_id = %s",
                $source,
                $sourceId
            ));
            if ($existing) {
                continue;
            }
            $expenseUuid = wp_generate_uuid4();
            $name = splitpro_import_normalize_expense_name(
                (string) ($expense['description'] ?? 'Imported Splitwise expense'),
                (string) $nameCharset,
                $nameMaxLength
            );
            if (count($creditors) > 1) {
                $name = splitpro_import_normalize_expense_name(
                    $name . ' · ' . __('balance portion', 'splitpro'),
                    (string) $nameCharset,
                    $nameMaxLength
                );
            }
            $inserted = $wpdb->insert($expenses, [
                'id' => $expenseUuid,
                'name' => '' === $name ? __('Imported Splitwise expense', 'splitpro') : $name,
                'category' => sanitize_key((string) ($expense['category']['name'] ?? 'general')) ?: 'general',
                'split_type' => !empty($expense['payment']) ? 'SETTLEMENT' : 'EXACT',
                'group_id' => $groupId,
                'paid_by' => $creditor['person_id'],
                'added_by' => $actorId,
                'source_system' => $source,
                'source_id' => $sourceId,
                'repeat_interval' => !empty($expense['repeats']) ? splitpro_splitwise_repeat_interval((string) ($expense['repeat_interval'] ?? '')) : null,
                'next_repeat' => !empty($expense['repeats']) && !empty($expense['next_repeat']) ? splitpro_import_splitwise_date((string) $expense['next_repeat']) : null,
                'currency' => $currency,
                'amount' => count($creditors) > 1 ? $creditor['amount'] : $cost,
                'expense_date' => $date,
                'deleted_at' => $deletedAt,
                'deleted_by' => !empty($expense['deleted_at']) ? $actorId : null,
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
            ]);
            if (false === $inserted) {
                $databaseError = trim((string) $wpdb->last_error);
                $wpdb->query('ROLLBACK');
                $message = __('Could not save an imported expense.', 'splitpro');
                if ('' !== $databaseError) {
                    $message .= ' ' . sprintf(__('Database error: %s', 'splitpro'), sanitize_text_field($databaseError));
                }
                return new WP_Error('splitpro_import_expense_failed', $message, ['status' => 500]);
            }
            $shares = [$creditor['person_id'] => $creditor['amount']];
            foreach ($creditor['debtors'] as $personId => $amount) {
                $shares[$personId] = -$amount;
            }
            foreach ($shares as $personId => $amount) {
                if (0 === $amount) {
                    continue;
                }
                if (false === $wpdb->insert($participants, [
                    'expense_id' => $expenseUuid,
                    'user_id' => (int) $personId,
                    'amount' => (int) $amount,
                ])) {
                    $wpdb->query('ROLLBACK');
                    return new WP_Error('splitpro_import_split_failed', __('Could not save an imported expense split.', 'splitpro'), ['status' => 500]);
                }
            }
            $result['expenses']++;
        }
        if (!empty($expense['repeats']) && !empty($expense['next_repeat']) && in_array(strtoupper((string) ($expense['repeat_interval'] ?? '')), ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)) {
            $result['recurring_expenses_pending']++;
        }
    }

    foreach ($backup['groups'] as $group) {
        if (!isset($group['id']) || !isset($group['original_debts']) || !is_array($group['original_debts'])) {
            continue;
        }
        $externalGroupId = (string) $group['id'];
        if (!isset($groupIds[$externalGroupId])) {
            continue;
        }
        $transfers = splitpro_calculate_splitwise_balance_transfers($group, $backup['expenses'], $personIds);
        if (is_wp_error($transfers)) {
            $wpdb->query('ROLLBACK');
            return $transfers;
        }

        // The current group snapshot can contain debt left over from expenses
        // that are absent from the backup. Replace our prior transparent
        // opening-balance rows on every incremental import so they never stack.
        $adjustmentPrefix = 'balance-adjustment:' . $externalGroupId . ':';
        $likePrefix = $wpdb->esc_like($adjustmentPrefix) . '%';
        $oldAdjustmentIds = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$expenses} WHERE source_system = %s AND group_id = %d AND source_id LIKE %s",
            $source,
            $groupIds[$externalGroupId],
            $likePrefix
        ));
        if ($oldAdjustmentIds) {
            $placeholders = implode(',', array_fill(0, count($oldAdjustmentIds), '%s'));
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$participants} WHERE expense_id IN ({$placeholders})",
                ...array_map('strval', $oldAdjustmentIds)
            ));
            $payers = $wpdb->prefix . 'splitpro_expense_payers';
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$payers} WHERE expense_id IN ({$placeholders})",
                ...array_map('strval', $oldAdjustmentIds)
            ));
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$expenses} WHERE id IN ({$placeholders})",
                ...array_map('strval', $oldAdjustmentIds)
            ));
        }
        if (!$transfers) {
            continue;
        }

        $oldestDate = null;
        foreach ($backup['expenses'] as $sourceExpense) {
            if ((string) ($sourceExpense['group_id'] ?? '') !== $externalGroupId || empty($sourceExpense['date'])) {
                continue;
            }
            $parsedDate = splitpro_import_splitwise_date((string) $sourceExpense['date']);
            if (!is_wp_error($parsedDate) && (null === $oldestDate || $parsedDate < $oldestDate)) {
                $oldestDate = $parsedDate;
            }
        }
        if (null === $oldestDate) {
            $oldestDate = splitpro_import_splitwise_date((string) ($group['created_at'] ?? $now));
        }
        $adjustmentDate = is_wp_error($oldestDate)
            ? $now
            : (new DateTimeImmutable($oldestDate, new DateTimeZone('UTC')))->modify('-1 second')->format('Y-m-d H:i:s.u');
        foreach ($transfers as $index => $transfer) {
            $amount = (int) $transfer['amount'];
            if ($amount < 1) {
                continue;
            }
            $expenseUuid = wp_generate_uuid4();
            $adjustmentName = splitpro_import_normalize_expense_name(
                __('Splitwise-Übertragssaldo (Altbestand)', 'splitpro'),
                (string) $nameCharset,
                $nameMaxLength
            );
            if (false === $wpdb->insert($expenses, [
                'id' => $expenseUuid,
                'name' => $adjustmentName,
                'category' => 'settlement',
                'split_type' => 'SETTLEMENT',
                'group_id' => $groupIds[$externalGroupId],
                'paid_by' => (int) $transfer['to'],
                'added_by' => $actorId,
                'source_system' => $source,
                'source_id' => $adjustmentPrefix . (string) ($index + 1),
                'currency' => (string) $transfer['currency'],
                'amount' => $amount,
                'expense_date' => $adjustmentDate,
                'created_at' => $now,
                'updated_at' => $now,
            ])) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('splitpro_import_balance_adjustment_failed', __('Could not save a Splitwise opening balance.', 'splitpro'), ['status' => 500]);
            }
            foreach ([[(int) $transfer['to'], $amount], [(int) $transfer['from'], -$amount]] as [$personId, $signedAmount]) {
                if (false === $wpdb->insert($participants, [
                    'expense_id' => $expenseUuid,
                    'user_id' => $personId,
                    'amount' => $signedAmount,
                ])) {
                    $wpdb->query('ROLLBACK');
                    return new WP_Error('splitpro_import_balance_adjustment_failed', __('Could not save a Splitwise opening balance split.', 'splitpro'), ['status' => 500]);
                }
            }
            $result['balance_adjustments']++;
        }
    }
    $wpdb->query('COMMIT');
    update_option('splitpro_splitwise_user_map_v1', $resolvedUserMap, false);
    update_option('splitpro_splitwise_person_names_v1', $savedNames, false);
    return $result;
}

function splitpro_assign_imported_person(int $placeholderId, int $wordpressUserId): bool
{
    global $wpdb;
    if (!current_user_can('manage_options') || !is_user_member_of_blog($wordpressUserId) ||
        false === $wpdb->query('START TRANSACTION')) {
        return false;
    }

    $groups = $wpdb->prefix . 'splitpro_groups';
    $members = $wpdb->prefix . 'splitpro_group_members';
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $participants = $wpdb->prefix . 'splitpro_expense_participants';
    $payers = $wpdb->prefix . 'splitpro_expense_payers';
    $defaults = $wpdb->prefix . 'splitpro_group_default_splits';
    $imported = $wpdb->prefix . 'splitpro_imported_people';
    $option = 'splitpro_splitwise_user_map_v1';
    $committed = false;
    try {
        // Match the group-first lock order used by writes and the recurrence runner.
        $wpdb->get_col("SELECT id FROM {$groups} ORDER BY id FOR UPDATE");
        if ($wpdb->last_error) {
            return false;
        }
        $person = $wpdb->get_row($wpdb->prepare(
            "SELECT source_id, display_name FROM {$imported} WHERE id = %d AND source_system = 'splitwise' FOR UPDATE",
            $placeholderId
        ), ARRAY_A);
        if (!$person) {
            return false;
        }
        $affected = $wpdb->get_col($wpdb->prepare(
            "SELECT group_id FROM {$members} WHERE user_id = %d UNION " .
            "SELECT e.group_id FROM {$expenses} e WHERE e.group_id IS NOT NULL AND " .
            "(e.paid_by = %d OR e.added_by = %d OR EXISTS (SELECT 1 FROM {$participants} p WHERE p.expense_id = e.id AND p.user_id = %d) " .
            "OR EXISTS (SELECT 1 FROM {$payers} p WHERE p.expense_id = e.id AND p.user_id = %d))",
            array_fill(0, 5, $placeholderId)
        ));
        if ($wpdb->last_error) {
            return false;
        }

        $possibleMatch = '%' . $wpdb->esc_like((string) $placeholderId) . '%';
        $defaultRows = $wpdb->get_results($wpdb->prepare(
            "SELECT group_id, split_type, shares FROM {$defaults} WHERE shares LIKE %s",
            $possibleMatch
        ), ARRAY_A);
        if (!is_array($defaultRows) || $wpdb->last_error) {
            return false;
        }
        foreach ($defaultRows as $row) {
            $shares = json_decode($row['shares'], true);
            if (!is_array($shares) || !isset($shares[$placeholderId])) {
                continue;
            }
            $existing = (int) ($shares[$wordpressUserId] ?? 0);
            $moved = (int) $shares[$placeholderId];
            $combined = 'EQUAL' === $row['split_type'] ? max($existing, $moved) : $existing + $moved;
            if (!is_int($combined)) {
                return false;
            }
            $shares[$wordpressUserId] = (string) $combined;
            unset($shares[$placeholderId]);
            $encoded = wp_json_encode($shares);
            if (false === $encoded || false === $wpdb->update($defaults, ['shares' => $encoded], ['group_id' => $row['group_id']])) {
                return false;
            }
            $affected[] = $row['group_id'];
        }

        $series = $wpdb->get_results($wpdb->prepare(
            "SELECT id, group_id, recurrence_template FROM {$expenses} WHERE recurrence_template LIKE %s",
            $possibleMatch
        ), ARRAY_A);
        if (!is_array($series) || $wpdb->last_error) {
            return false;
        }
        foreach ($series as $row) {
            $template = json_decode($row['recurrence_template'], true);
            if (!is_array($template)) {
                continue;
            }
            $original = $template;
            if ((int) ($template['paid_by'] ?? 0) === $placeholderId) {
                $template['paid_by'] = $wordpressUserId;
            }
            foreach (['participants', 'payers'] as $key) {
                if (!is_array($template[$key] ?? null) ||
                    !in_array($placeholderId, array_map('intval', array_column($template[$key], 'user_id')), true)) {
                    continue;
                }
                $merged = [];
                foreach ($template[$key] as $entry) {
                    $userId = (int) $entry['user_id'] === $placeholderId ? $wordpressUserId : (int) $entry['user_id'];
                    $amount = (int) ($merged[$userId]['amount'] ?? 0) + (int) $entry['amount'];
                    if (!is_int($amount)) {
                        return false;
                    }
                    $merged[$userId] = ['user_id' => $userId, 'amount' => (string) $amount];
                }
                $template[$key] = array_values($merged);
            }
            if ($template === $original) {
                continue;
            }
            $encoded = wp_json_encode($template);
            if (false === $encoded || false === $wpdb->update($expenses, ['recurrence_template' => $encoded], ['id' => $row['id']])) {
                return false;
            }
            if ($row['group_id']) {
                $affected[] = $row['group_id'];
            }
        }

        if (is_wp_error(splitpro_relink_imported_person($placeholderId, $wordpressUserId))) {
            return false;
        }
        foreach (array_unique($affected) as $groupId) {
            if (!splitpro_audit_record(
                (int) $groupId,
                null,
                'member_assigned',
                sprintf(__('WordPress-Konto zugeordnet: %s', 'splitpro'), $person['display_name']),
                ['imported_user_id' => $placeholderId, 'user_id' => $wordpressUserId]
            )) {
                return false;
            }
        }
        $map = get_option($option, []);
        $map = is_array($map) ? $map : [];
        if ((int) ($map[$person['source_id']] ?? 0) !== $wordpressUserId) {
            $map[$person['source_id']] = $wordpressUserId;
            if (!update_option($option, $map, false)) {
                return false;
            }
        }
        $committed = false !== $wpdb->query('COMMIT');
        return $committed;
    } finally {
        if (!$committed) {
            $wpdb->query('ROLLBACK');
            wp_cache_delete($option, 'options');
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete('notoptions', 'options');
        }
    }
}

function splitpro_relink_imported_person(int $placeholderId, int $wordpressUserId): true|WP_Error
{
    global $wpdb;
    if (!get_user_by('id', $wordpressUserId)) {
        return new WP_Error('splitpro_import_invalid_mapping', __('A WordPress user mapping is invalid.', 'splitpro'), ['status' => 400]);
    }
    $members = $wpdb->prefix . 'splitpro_group_members';
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    foreach (['expense_participants', 'expense_payers'] as $suffix) {
        $table = $wpdb->prefix . 'splitpro_' . $suffix;
        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (expense_id, user_id, amount)
             SELECT old.expense_id, %d, old.amount FROM {$table} old
             WHERE old.user_id = %d
             ON DUPLICATE KEY UPDATE amount = {$table}.amount + VALUES(amount)",
            $wordpressUserId,
            $placeholderId
        ));
        if (false === $result) {
            return new WP_Error('splitpro_import_relink_failed', __('Could not merge imported payment splits into the selected WordPress account.', 'splitpro'), ['status' => 500]);
        }
        if (false === $wpdb->delete($table, ['user_id' => $placeholderId], ['%d'])) {
            return new WP_Error('splitpro_import_relink_failed', __('Could not remove the old imported payment split.', 'splitpro'), ['status' => 500]);
        }
    }
    $groupIds = $wpdb->get_col($wpdb->prepare("SELECT group_id FROM {$members} WHERE user_id = %d", $placeholderId));
    foreach ($groupIds as $groupId) {
        if (false === $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$members} (group_id, user_id, joined_at) SELECT group_id, %d, joined_at FROM {$members} WHERE group_id = %d AND user_id = %d",
            $wordpressUserId,
            (int) $groupId,
            $placeholderId
        ))) {
            return new WP_Error('splitpro_import_relink_failed', __('Could not add the selected account to an imported group.', 'splitpro'), ['status' => 500]);
        }
    }
    foreach (['paid_by', 'added_by', 'deleted_by', 'updated_by'] as $column) {
        if (false === $wpdb->update($expenses, [$column => $wordpressUserId], [$column => $placeholderId], ['%d'], ['%d'])) {
            return new WP_Error('splitpro_import_relink_failed', __('Could not update imported payment ownership.', 'splitpro'), ['status' => 500]);
        }
    }
    foreach ([['expense_attachments', 'uploaded_by'], ['expense_notes', 'user_id']] as [$suffix, $column]) {
        $table = $wpdb->prefix . 'splitpro_' . $suffix;
        if (false === $wpdb->update($table, [$column => $wordpressUserId], [$column => $placeholderId], ['%d'], ['%d'])) {
            return new WP_Error('splitpro_import_relink_failed', __('Could not update imported payment notes or attachments.', 'splitpro'), ['status' => 500]);
        }
    }
    if (false === $wpdb->delete($members, ['user_id' => $placeholderId], ['%d'])) {
        return new WP_Error('splitpro_import_relink_failed', __('Could not remove the old imported group membership.', 'splitpro'), ['status' => 500]);
    }
    if (false === $wpdb->delete($wpdb->prefix . 'splitpro_imported_people', ['id' => $placeholderId], ['%d'])) {
        return new WP_Error('splitpro_import_relink_failed', __('Could not remove the old imported participant.', 'splitpro'), ['status' => 500]);
    }
    return true;
}

function splitpro_import_normalize_expense_name(string $name, string $charset, int $maxLength): string
{
    $name = sanitize_text_field($name);
    if (in_array(strtolower($charset), ['utf8', 'utf8mb3'], true)) {
        $withoutUnsupportedCharacters = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $name);
        if (is_string($withoutUnsupportedCharacters)) {
            $name = $withoutUnsupportedCharacters;
        }
    }
    return mb_substr($name, 0, max(1, $maxLength), 'UTF-8');
}

/** @param array<string, mixed> $backup @return array<string, array<string, mixed>> */
function splitpro_import_splitwise_rest(WP_REST_Request $request): array|WP_Error
{
    $backup = splitpro_read_splitwise_backup_from_request($request);
    if (is_wp_error($backup)) {
        return $backup;
    }
    $rawMap = $request->get_param('wordpress_user_map');
    $submittedMap = [];
    if (is_string($rawMap) && '' !== $rawMap) {
        $decodedMap = json_decode($rawMap, true);
        if (!is_array($decodedMap)) {
            return new WP_Error('splitpro_import_invalid_mapping', __('The user mapping data is invalid.', 'splitpro'), ['status' => 400]);
        }
        $knownPeople = splitpro_collect_splitwise_people($backup);
        foreach ($decodedMap as $externalId => $wordpressUserId) {
            if (!isset($knownPeople[(string) $externalId]) || !is_numeric($wordpressUserId)) {
                return new WP_Error('splitpro_import_invalid_mapping', __('A selected Splitwise person or WordPress account is invalid.', 'splitpro'), ['status' => 400]);
            }
            if ((int) $wordpressUserId > 0) {
                $submittedMap[(string) $externalId] = (int) $wordpressUserId;
            } else {
                $saved = get_option('splitpro_splitwise_user_map_v1', []);
                if (is_array($saved)) {
                    unset($saved[(string) $externalId]);
                    update_option('splitpro_splitwise_user_map_v1', $saved, false);
                }
            }
        }
    }
    $rawGroupIds = $request->get_param('selected_group_ids');
    if (is_string($rawGroupIds)) {
        $selectedGroupIds = json_decode($rawGroupIds, true);
        if (!is_array($selectedGroupIds)) {
            return new WP_Error('splitpro_import_invalid_groups', __('The selected groups are invalid.', 'splitpro'), ['status' => 400]);
        }
        $availableGroupIds = array_map(static fn (array $group): string => (string) ($group['id'] ?? ''), $backup['groups']);
        $selectedGroupIds = array_values(array_unique(array_map('strval', $selectedGroupIds)));
        if (array_diff($selectedGroupIds, $availableGroupIds)) {
            return new WP_Error('splitpro_import_invalid_groups', __('A selected group is not part of this backup.', 'splitpro'), ['status' => 400]);
        }
        $backup = splitpro_filter_splitwise_backup_groups($backup, $selectedGroupIds);
    }
    $repaymentPersonMap = splitpro_parse_splitwise_repayment_person_map($backup, $request->get_param('repayment_person_map'));
    if (is_wp_error($repaymentPersonMap)) {
        return $repaymentPersonMap;
    }
    $backup = splitpro_apply_splitwise_repayment_person_map($backup, $repaymentPersonMap);
    $allowBalanceMismatch = rest_sanitize_boolean($request->get_param('allow_balance_mismatch'));
    if (!$allowBalanceMismatch) {
        foreach ($backup['groups'] as $group) {
            if (splitpro_is_splitwise_fallback_group($group)) {
                continue;
            }
            $audit = splitpro_preview_splitwise_group_balance($group, $backup['expenses'], splitpro_collect_splitwise_people($backup));
            if (true !== ($audit['matches'] ?? null)) {
                return new WP_Error(
                    'splitpro_import_balance_mismatch',
                    __('Group balances differ from the source or could not be verified. Review the import preview and explicitly accept the difference to continue.', 'splitpro'),
                    ['status' => 409]
                );
            }
        }
    }
    $rawPersonNames = $request->get_param('person_display_names');
    $personNames = [];
    if (is_string($rawPersonNames) && '' !== $rawPersonNames) {
        $decodedNames = json_decode($rawPersonNames, true);
        if (!is_array($decodedNames)) {
            return new WP_Error('splitpro_import_invalid_person_name', __('The person name data is invalid.', 'splitpro'), ['status' => 400]);
        }
        foreach ($decodedNames as $externalId => $displayName) {
            if (!is_numeric($externalId) || !is_string($displayName)) {
                return new WP_Error('splitpro_import_invalid_person_name', __('A selected Splitwise person name is invalid.', 'splitpro'), ['status' => 400]);
            }
            if ('' !== trim($displayName)) {
                $personNames[(string) $externalId] = sanitize_text_field($displayName);
            }
        }
    }
    return splitpro_import_splitwise_backup(
        $backup,
        get_current_user_id(),
        $submittedMap,
        rest_sanitize_boolean($request->get_param('create_wordpress_users')),
        $personNames
    );
}

function splitpro_preview_splitwise_import_rest(WP_REST_Request $request): array|WP_Error
{
    $backup = splitpro_read_splitwise_backup_from_request($request);
    if (is_wp_error($backup)) {
        return $backup;
    }
    $repaymentPersonMap = splitpro_parse_splitwise_repayment_person_map($backup, $request->get_param('repayment_person_map'));
    if (is_wp_error($repaymentPersonMap)) {
        return $repaymentPersonMap;
    }
    $savedMap = get_option('splitpro_splitwise_user_map_v1', []);
    $savedMap = is_array($savedMap) ? $savedMap : [];
    $savedNames = get_option('splitpro_splitwise_person_names_v1', []);
    $savedNames = is_array($savedNames) ? $savedNames : [];
    $users = get_users(['fields' => ['ID', 'user_login', 'user_email', 'display_name'], 'number' => 2000, 'orderby' => 'display_name', 'order' => 'ASC']);
    update_meta_cache('user', array_map(static fn ($user): int => (int) $user->ID, $users));
    $byEmail = [];
    $userRows = [];
    foreach ($users as $user) {
        $userRows[] = ['id' => (int) $user->ID, 'login' => (string) $user->user_login, 'email' => (string) $user->user_email, 'display_name' => splitpro_wordpress_name((int) $user->ID, (string) $user->display_name)];
        if (is_email((string) $user->user_email)) {
            $byEmail[strtolower((string) $user->user_email)] = (int) $user->ID;
        }
    }
    $ownerId = (string) $backup['user']['id'];
    $people = [];
    foreach (splitpro_collect_splitwise_people($backup) as $externalId => $person) {
        $email = sanitize_email((string) ($person['email'] ?? ''));
        $mapping = isset($savedMap[$externalId]) && get_user_by('id', (int) $savedMap[$externalId]) ? (int) $savedMap[$externalId] : null;
        $source = null === $mapping ? 'none' : 'saved';
        if (null === $mapping && $ownerId === (string) $externalId) {
            $mapping = get_current_user_id();
            $source = 'owner';
        } elseif (null === $mapping && is_email($email) && isset($byEmail[strtolower($email)])) {
            $mapping = $byEmail[strtolower($email)];
            $source = 'email';
        }
        $rawName = trim((string) ($person['first_name'] ?? '') . ' ' . (string) ($person['last_name'] ?? ''));
        $people[] = [
            'id' => (string) $externalId,
            'name' => $savedNames[(string) $externalId] ?? splitpro_splitwise_person_name($person, (string) $externalId),
            'name_missing' => '' === $rawName,
            'email' => $email,
            'wordpress_user_id' => $mapping,
            'mapping_source' => $source,
            'group_ids' => [],
        ];
    }
    $expenseCounts = [];
    foreach ($backup['expenses'] as $expense) {
        $groupId = (string) ($expense['group_id'] ?? '0');
        if ('0' !== $groupId && '' !== $groupId) {
            $expenseCounts[$groupId] = ($expenseCounts[$groupId] ?? 0) + 1;
        }
    }
    $groups = [];
    foreach ($backup['groups'] as $group) {
        if (isset($group['id']) && !splitpro_is_splitwise_fallback_group($group)) {
            $id = (string) $group['id'];
            $groups[] = [
                'id' => $id,
                'name' => sanitize_text_field((string) ($group['name'] ?? 'Imported Splitwise group')),
                'expense_count' => $expenseCounts[$id] ?? 0,
                'settlement_status' => splitpro_splitwise_group_settlement_status($group),
                'balance_audit' => splitpro_preview_splitwise_group_balance($group, $backup['expenses'], $people, $repaymentPersonMap[$id] ?? []),
            ];
        }
    }
    $groupPersonIds = [];
    foreach ($backup['groups'] as $group) {
        $groupId = (string) ($group['id'] ?? '');
        if ('' === $groupId) {
            continue;
        }
        foreach (($group['members'] ?? []) as $member) {
            if (isset($member['id'])) {
                $groupPersonIds[(string) $member['id']][$groupId] = true;
            }
        }
    }
    foreach ($backup['expenses'] as $expense) {
        $groupId = (string) ($expense['group_id'] ?? '');
        if ('' === $groupId || '0' === $groupId) {
            continue;
        }
        foreach (($expense['repayments'] ?? []) as $repayment) {
            foreach (['from', 'to'] as $side) {
                if (isset($repayment[$side])) {
                    $groupPersonIds[(string) $repayment[$side]][$groupId] = true;
                }
            }
        }
    }
    foreach ($people as &$person) {
        $person['group_ids'] = array_map('strval', array_keys($groupPersonIds[$person['id']] ?? []));
    }
    unset($person);
    return ['people' => $people, 'wordpress_users' => $userRows, 'groups' => $groups];
}

/** @param array<string, mixed> $group @param list<array<string, mixed>> $expenses @param list<array<string, mixed>> $people @return array<string, mixed> */
function splitpro_preview_splitwise_group_balance(array $group, array $expenses, array $people, array $repaymentPersonMap = []): array
{
    $memberIds = [];
    $memberNames = [];
    foreach (($group['members'] ?? []) as $member) {
        if (!is_array($member) || !isset($member['id'])) {
            continue;
        }
        $id = (string) $member['id'];
        $memberIds[$id] = true;
        $memberNames[$id] = splitpro_splitwise_person_name($member, $id);
    }
    foreach ($people as $person) {
        if (isset($person['id'], $memberIds[(string) $person['id']])) {
            $memberNames[(string) $person['id']] = $person['name'];
        }
    }
    $source = [];
    $sourceKnown = true;
    foreach (($group['members'] ?? []) as $member) {
        $id = (string) ($member['id'] ?? '');
        if (!isset($member['balance']) || !is_array($member['balance'])) {
            $sourceKnown = false;
            continue;
        }
        foreach ($member['balance'] as $balance) {
            if (!is_array($balance) || !isset($balance['amount'], $balance['currency_code']) || !is_numeric($balance['amount'])) {
                $sourceKnown = false;
                continue;
            }
            $currency = strtoupper((string) $balance['currency_code']);
            if (!preg_match('/^[A-Z]{3}$/', $currency)) {
                $sourceKnown = false;
                continue;
            }
            $source[$id][$currency] = (int) round((float) $balance['amount'] * 100);
        }
    }
    $imported = [];
    $unknownIds = [];
    $unmappedIds = [];
    $skippedExpenses = 0;
    foreach ($expenses as $expense) {
        if ((string) ($expense['group_id'] ?? '') !== (string) ($group['id'] ?? '') || !empty($expense['deleted_at'])) {
            continue;
        }
        $currency = strtoupper((string) ($expense['currency_code'] ?? ''));
        $repayments = $expense['repayments'] ?? null;
        if (!preg_match('/^[A-Z]{3}$/', $currency) || !is_array($repayments) || !$repayments) {
            $skippedExpenses++;
            continue;
        }
        $expenseRepayments = [];
        $invalid = false;
        foreach ($repayments as $repayment) {
            $rawFrom = (string) ($repayment['from'] ?? '');
            $rawTo = (string) ($repayment['to'] ?? '');
            $from = (string) ($repaymentPersonMap[$rawFrom] ?? $rawFrom);
            $to = (string) ($repaymentPersonMap[$rawTo] ?? $rawTo);
            if (!isset($memberIds[$rawFrom])) {
                $unknownIds[$rawFrom] = true;
            }
            if (!isset($memberIds[$rawTo])) {
                $unknownIds[$rawTo] = true;
            }
            $amount = splitpro_import_splitwise_minor_units((string) ($repayment['amount'] ?? ''));
            if ('' === $from || '' === $to || $from === $to || is_wp_error($amount)) {
                if (!isset($memberIds[$rawFrom]) && !isset($memberIds[$from])) {
                    $unmappedIds[$rawFrom] = true;
                }
                if (!isset($memberIds[$rawTo]) && !isset($memberIds[$to])) {
                    $unmappedIds[$rawTo] = true;
                }
                $invalid = true;
                continue;
            }
            $expenseRepayments[] = [$from, $to, $amount];
        }
        if ($invalid) {
            $skippedExpenses++;
            continue;
        }
        foreach ($expenseRepayments as [$from, $to, $amount]) {
            $imported[$from][$currency] = ($imported[$from][$currency] ?? 0) - $amount;
            $imported[$to][$currency] = ($imported[$to][$currency] ?? 0) + $amount;
        }
    }
    $openingBalanceTransferCount = 0;
    $openingBalanceTransferTotals = [];
    $openingBalanceSnapshotValid = true;
    if (isset($group['original_debts']) && is_array($group['original_debts'])) {
        $balancePersonIds = [];
        foreach (array_keys($memberIds) as $id) {
            $balancePersonIds[(string) $id] = (int) $id;
        }
        foreach ($expenses as $expense) {
            if ((string) ($expense['group_id'] ?? '') !== (string) ($group['id'] ?? '')) {
                continue;
            }
            foreach (($expense['repayments'] ?? []) as $repayment) {
                foreach (['from', 'to'] as $side) {
                    if (isset($repayment[$side])) {
                        $mappedId = (string) (($repaymentPersonMap[(string) ($group['id'] ?? '')][(string) $repayment[$side]]) ?? (string) $repayment[$side]);
                        $balancePersonIds[$mappedId] = (int) $mappedId;
                    }
                }
            }
        }
        foreach ($group['original_debts'] as $debt) {
            if (is_array($debt)) {
                foreach (['from', 'to'] as $side) {
                    if (isset($debt[$side])) {
                        $mappedId = (string) (($repaymentPersonMap[(string) ($group['id'] ?? '')][(string) $debt[$side]]) ?? (string) $debt[$side]);
                        $balancePersonIds[$mappedId] = (int) $mappedId;
                    }
                }
            }
        }
        $balanceTransfers = splitpro_calculate_splitwise_balance_transfers($group, $expenses, $balancePersonIds, $repaymentPersonMap);
        if (is_wp_error($balanceTransfers)) {
            $openingBalanceSnapshotValid = false;
        } else {
            foreach ($balanceTransfers as $transfer) {
                $from = (string) $transfer['from'];
                $to = (string) $transfer['to'];
                $currency = $transfer['currency'];
                $amount = $transfer['amount'];
                $imported[$from][$currency] = ($imported[$from][$currency] ?? 0) - $amount;
                $imported[$to][$currency] = ($imported[$to][$currency] ?? 0) + $amount;
                $openingBalanceTransferTotals[$currency] = ($openingBalanceTransferTotals[$currency] ?? 0) + $amount;
            }
            $openingBalanceTransferCount = count($balanceTransfers);
        }
    }
    $matches = $sourceKnown;
    $memberBalances = [];
    foreach (array_keys($memberIds) as $id) {
        $currencies = array_unique(array_merge(array_keys($source[$id] ?? []), array_keys($imported[$id] ?? [])));
        $sourceBalances = [];
        $importBalances = [];
        foreach ($currencies as $currency) {
            $sourceAmount = (int) ($source[$id][$currency] ?? 0);
            $importAmount = (int) ($imported[$id][$currency] ?? 0);
            $sourceBalances[] = ['currency' => $currency, 'amount' => (string) $sourceAmount];
            $importBalances[] = ['currency' => $currency, 'amount' => (string) $importAmount];
            if ($sourceAmount !== $importAmount) {
                $matches = false;
            }
        }
        $memberBalances[] = [
            'id' => $id,
            'name' => $memberNames[$id] ?? sprintf(__('Imported participant %s', 'splitpro'), $id),
            'source_balances' => $sourceBalances,
            'import_balances' => $importBalances,
        ];
    }
    if (!$openingBalanceSnapshotValid) {
        $matches = false;
    }
    return [
        'source_known' => $sourceKnown,
        'matches' => $sourceKnown ? $matches : null,
        'members' => $memberBalances,
        'unknown_participant_ids' => array_keys($unknownIds),
        'unmapped_participant_ids' => array_keys($unmappedIds),
        'skipped_expenses' => $skippedExpenses,
        'opening_balance_transfer_count' => $openingBalanceTransferCount,
        'opening_balance_transfer_totals' => array_map('strval', $openingBalanceTransferTotals),
        'opening_balance_snapshot_valid' => $openingBalanceSnapshotValid,
    ];
}

/** @param array<string, mixed> $backup @return array<string, array<string, string>>|WP_Error */
function splitpro_parse_splitwise_repayment_person_map(array $backup, mixed $rawMap): array|WP_Error
{
    if (null === $rawMap || '' === $rawMap) {
        return [];
    }
    $decoded = is_string($rawMap) ? json_decode($rawMap, true) : $rawMap;
    if (!is_array($decoded)) {
        return new WP_Error('splitpro_import_repayment_map_invalid', __('The repayment participant mapping is invalid.', 'splitpro'), ['status' => 400]);
    }
    $groups = [];
    foreach ($backup['groups'] as $group) {
        if (isset($group['id']) && !splitpro_is_splitwise_fallback_group($group)) {
            $groups[(string) $group['id']] = $group;
        }
    }
    $normalized = [];
    foreach ($decoded as $groupId => $mapping) {
        $groupId = (string) $groupId;
        if (!isset($groups[$groupId]) || !is_array($mapping)) {
            return new WP_Error('splitpro_import_repayment_map_invalid', __('A repayment mapping references a group that is not selected.', 'splitpro'), ['status' => 400]);
        }
        $memberIds = [];
        foreach (($groups[$groupId]['members'] ?? []) as $member) {
            if (isset($member['id'])) {
                $memberIds[(string) $member['id']] = true;
            }
        }
        $knownExpenseIds = [];
        foreach ($backup['expenses'] as $expense) {
            if ((string) ($expense['group_id'] ?? '') !== $groupId) {
                continue;
            }
            foreach (($expense['repayments'] ?? []) as $repayment) {
                foreach (['from', 'to'] as $side) {
                    if (isset($repayment[$side])) {
                        $knownExpenseIds[(string) $repayment[$side]] = true;
                    }
                }
            }
        }
        foreach ($mapping as $sourceId => $targetId) {
            $sourceId = (string) $sourceId;
            $targetId = (string) $targetId;
            if (!is_numeric($sourceId) || !isset($knownExpenseIds[$sourceId]) || isset($memberIds[$sourceId]) || !isset($memberIds[$targetId])) {
                return new WP_Error('splitpro_import_repayment_map_invalid', __('A repayment participant can only be mapped to an existing member of the same selected group.', 'splitpro'), ['status' => 400]);
            }
            $normalized[$groupId][$sourceId] = $targetId;
        }
    }
    return $normalized;
}

/** @param array<string, mixed> $backup @param array<string, array<string, string>> $mapping @return array<string, mixed> */
function splitpro_apply_splitwise_repayment_person_map(array $backup, array $mapping): array
{
    foreach ($backup['groups'] as &$group) {
        $groupId = (string) ($group['id'] ?? '');
        foreach (($group['original_debts'] ?? []) as $index => $debt) {
            foreach (['from', 'to'] as $side) {
                $sourceId = (string) ($debt[$side] ?? '');
                if (isset($mapping[$groupId][$sourceId])) {
                    $group['original_debts'][$index][$side] = $mapping[$groupId][$sourceId];
                }
            }
        }
    }
    unset($group);
    foreach ($backup['expenses'] as &$expense) {
        $groupId = (string) ($expense['group_id'] ?? '');
        foreach (($expense['repayments'] ?? []) as $index => $repayment) {
            foreach (['from', 'to'] as $side) {
                $sourceId = (string) ($repayment[$side] ?? '');
                if (isset($mapping[$groupId][$sourceId])) {
                    $expense['repayments'][$index][$side] = $mapping[$groupId][$sourceId];
                }
            }
        }
    }
    unset($expense);
    return $backup;
}

/**
 * Return the directed opening-balance transfers needed to bring the included
 * expense ledger to Splitwise's authoritative current group debt snapshot.
 *
 * @param array<string, mixed> $group
 * @param list<array<string, mixed>> $expenses
 * @param array<string, int> $personIds External Splitwise ID to local participant ID.
 * @return list<array{from:int,to:int,amount:int,currency:string}>|WP_Error
 */
function splitpro_calculate_splitwise_balance_transfers(array $group, array $expenses, array $personIds, array $repaymentPersonMap = []): array|WP_Error
{
    if (!isset($group['original_debts']) || !is_array($group['original_debts'])) {
        return [];
    }
    $target = [];
    $ledger = [];
    foreach ($group['original_debts'] as $debt) {
        if (!is_array($debt) || !isset($debt['from'], $debt['to'], $debt['amount'], $debt['currency_code'])) {
            return new WP_Error('splitpro_import_balance_snapshot_invalid', __('The Splitwise group balance snapshot is incomplete.', 'splitpro'), ['status' => 400]);
        }
        $fromExternal = (string) $debt['from'];
        $toExternal = (string) $debt['to'];
        $groupMapping = $repaymentPersonMap[(string) ($group['id'] ?? '')] ?? [];
        $fromExternal = (string) ($groupMapping[$fromExternal] ?? $fromExternal);
        $toExternal = (string) ($groupMapping[$toExternal] ?? $toExternal);
        $currency = strtoupper((string) $debt['currency_code']);
        $amount = splitpro_import_splitwise_minor_units((string) $debt['amount']);
        if (!preg_match('/^[A-Z]{3}$/', $currency) || is_wp_error($amount) || $amount < 0 || !isset($personIds[$fromExternal], $personIds[$toExternal])) {
            return new WP_Error('splitpro_import_balance_snapshot_invalid', __('A Splitwise group balance snapshot references invalid people or amounts.', 'splitpro'), ['status' => 400]);
        }
        $from = (int) $personIds[$fromExternal];
        $to = (int) $personIds[$toExternal];
        if ($from === $to || 0 === $amount) {
            continue;
        }
        $target[$currency][$from] = ($target[$currency][$from] ?? 0) - $amount;
        $target[$currency][$to] = ($target[$currency][$to] ?? 0) + $amount;
    }
    foreach ($expenses as $expense) {
        if ((string) ($expense['group_id'] ?? '') !== (string) ($group['id'] ?? '') || !empty($expense['deleted_at'])) {
            continue;
        }
        $repayments = $expense['repayments'] ?? null;
        $currency = strtoupper((string) ($expense['currency_code'] ?? ''));
        if (!preg_match('/^[A-Z]{3}$/', $currency) || !is_array($repayments) || !$repayments) {
            continue;
        }
        $rows = [];
        foreach ($repayments as $repayment) {
            if (!is_array($repayment) || !isset($repayment['from'], $repayment['to'], $repayment['amount'])) {
                $rows = [];
                break;
            }
            $fromExternal = (string) $repayment['from'];
            $toExternal = (string) $repayment['to'];
            $groupMapping = $repaymentPersonMap[(string) ($group['id'] ?? '')] ?? [];
            $fromExternal = (string) ($groupMapping[$fromExternal] ?? $fromExternal);
            $toExternal = (string) ($groupMapping[$toExternal] ?? $toExternal);
            $amount = splitpro_import_splitwise_minor_units((string) $repayment['amount']);
            if (is_wp_error($amount) || !isset($personIds[$fromExternal], $personIds[$toExternal])) {
                $rows = [];
                break;
            }
            $rows[] = [(int) $personIds[$fromExternal], (int) $personIds[$toExternal], $amount];
        }
        foreach ($rows as [$from, $to, $amount]) {
            if ($from === $to || 0 === $amount) {
                continue;
            }
            $ledger[$currency][$from] = ($ledger[$currency][$from] ?? 0) - $amount;
            $ledger[$currency][$to] = ($ledger[$currency][$to] ?? 0) + $amount;
        }
    }

    $transfers = [];
    $currencies = array_unique(array_merge(array_keys($target), array_keys($ledger)));
    sort($currencies, SORT_STRING);
    foreach ($currencies as $currency) {
        $deltas = [];
        $memberIds = array_unique(array_merge(array_keys($target[$currency] ?? []), array_keys($ledger[$currency] ?? [])));
        foreach ($memberIds as $personId) {
            $delta = ($target[$currency][$personId] ?? 0) - ($ledger[$currency][$personId] ?? 0);
            if (0 !== $delta) {
                $deltas[(int) $personId] = $delta;
            }
        }
        ksort($deltas, SORT_NUMERIC);
        $debtors = [];
        $creditors = [];
        foreach ($deltas as $personId => $delta) {
            if ($delta < 0) {
                $debtors[$personId] = -$delta;
            } elseif ($delta > 0) {
                $creditors[$personId] = $delta;
            }
        }
        while ($debtors && $creditors) {
            $debtorId = (int) array_key_first($debtors);
            $creditorId = (int) array_key_first($creditors);
            $amount = min($debtors[$debtorId], $creditors[$creditorId]);
            $transfers[] = ['from' => $debtorId, 'to' => $creditorId, 'amount' => $amount, 'currency' => $currency];
            $debtors[$debtorId] -= $amount;
            $creditors[$creditorId] -= $amount;
            if (0 === $debtors[$debtorId]) {
                unset($debtors[$debtorId]);
            }
            if (0 === $creditors[$creditorId]) {
                unset($creditors[$creditorId]);
            }
        }
        if ($debtors || $creditors) {
            return new WP_Error('splitpro_import_balance_snapshot_unbalanced', __('The Splitwise group balance snapshot does not add up to zero.', 'splitpro'), ['status' => 400]);
        }
    }
    return $transfers;
}

/** @param array<string, mixed> $backup @param list<string> $selectedGroupIds @return array<string, mixed> */
function splitpro_filter_splitwise_backup_groups(array $backup, array $selectedGroupIds): array
{
    $selected = array_fill_keys($selectedGroupIds, true);
    $backup['groups'] = array_values(array_filter(
        $backup['groups'],
        static fn (array $group): bool => !splitpro_is_splitwise_fallback_group($group) && isset($selected[(string) ($group['id'] ?? '')])
    ));
    $backup['expenses'] = array_values(array_filter(
        $backup['expenses'],
        static function (array $expense) use ($selected): bool {
            $groupId = (string) ($expense['group_id'] ?? '0');
            return '0' === $groupId || '' === $groupId || isset($selected[$groupId]);
        }
    ));
    $neededPeople = [(string) ($backup['user']['id'] ?? '') => true];
    foreach ($backup['groups'] as $group) {
        foreach (($group['members'] ?? []) as $member) {
            if (isset($member['id'])) {
                $neededPeople[(string) $member['id']] = true;
            }
        }
    }
    foreach ($backup['expenses'] as $expense) {
        foreach (['created_by', 'updated_by'] as $key) {
            if (isset($expense[$key]['id'])) {
                $neededPeople[(string) $expense[$key]['id']] = true;
            }
        }
        foreach (($expense['repayments'] ?? []) as $repayment) {
            foreach (['from', 'to'] as $key) {
                if (isset($repayment[$key])) {
                    $neededPeople[(string) $repayment[$key]] = true;
                }
            }
        }
    }
    $backup['friends'] = array_values(array_filter(
        $backup['friends'],
        static fn (array $person): bool => isset($neededPeople[(string) ($person['id'] ?? '')])
    ));
    return $backup;
}

/** @param array<string, mixed> $group */
function splitpro_is_splitwise_fallback_group(array $group): bool
{
    return '0' === (string) ($group['id'] ?? '')
        || 'ausgabe ohne gruppe' === mb_strtolower(trim((string) ($group['name'] ?? '')));
}

/** @param array<string, mixed> $group @return 'settled'|'open'|'unknown' */
function splitpro_splitwise_group_settlement_status(array $group): string
{
    $members = $group['members'] ?? null;
    if (!is_array($members) || !$members) {
        return 'unknown';
    }
    foreach ($members as $member) {
        if (!is_array($member) || !isset($member['balance']) || !is_array($member['balance'])) {
            return 'unknown';
        }
        foreach ($member['balance'] as $balance) {
            if (!is_array($balance) || !isset($balance['amount']) || !is_numeric($balance['amount'])) {
                return 'unknown';
            }
            if (abs((float) $balance['amount']) >= 0.005) {
                return 'open';
            }
        }
    }
    return 'settled';
}

function splitpro_read_splitwise_backup_from_request(WP_REST_Request $request): array|WP_Error
{
    $files = $request->get_file_params();
    $file = $files['file'] ?? null;
    if (!is_array($file) || UPLOAD_ERR_OK !== (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE)) {
        return new WP_Error('splitpro_import_file_missing', __('Choose a Splitwise JSON backup file.', 'splitpro'), ['status' => 400]);
    }
    $name = (string) ($file['name'] ?? '');
    $path = (string) ($file['tmp_name'] ?? '');
    $size = (int) ($file['size'] ?? 0);
    if (!preg_match('/\.json$/i', $name) || !is_uploaded_file($path) || $size < 2 || $size > 20 * MB_IN_BYTES) {
        return new WP_Error('splitpro_import_file_invalid', __('The backup must be a JSON file smaller than 20 MB.', 'splitpro'), ['status' => 400]);
    }
    $contents = file_get_contents($path);
    if (!is_string($contents)) {
        return new WP_Error('splitpro_import_file_unreadable', __('The backup file could not be read.', 'splitpro'), ['status' => 400]);
    }
    try {
        $backup = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        return new WP_Error('splitpro_import_json_invalid', __('The selected file is not valid JSON.', 'splitpro'), ['status' => 400]);
    }
    if (!is_array($backup) || !isset($backup['user']['id'], $backup['groups'], $backup['friends'], $backup['expenses']) || !is_array($backup['groups']) || !is_array($backup['friends']) || !is_array($backup['expenses'])) {
        return new WP_Error('splitpro_import_json_invalid', __('The selected file is not a valid Splitwise backup.', 'splitpro'), ['status' => 400]);
    }
    return $backup;
}

function splitpro_collect_splitwise_people(array $backup): array
{
    $people = [];
    $memberIds = [];
    $relevantIds = [];
    $groupIds = [];
    foreach ($backup['groups'] as $group) {
        if (isset($group['id']) && !splitpro_is_splitwise_fallback_group($group)) {
            $groupIds[(string) $group['id']] = true;
        }
        foreach (($group['members'] ?? []) as $member) {
            if (is_array($member) && isset($member['id'])) {
                $memberIds[(string) $member['id']] = true;
                $relevantIds[(string) $member['id']] = true;
            }
        }
    }
    foreach ($backup['expenses'] as $expense) {
        if (!isset($groupIds[(string) ($expense['group_id'] ?? '')])) {
            continue;
        }
        foreach (['created_by', 'updated_by'] as $key) {
            if (isset($expense[$key]['id'])) {
                $relevantIds[(string) $expense[$key]['id']] = true;
            }
        }
        foreach (($expense['repayments'] ?? []) as $repayment) {
            foreach (['from', 'to'] as $side) {
                if (isset($repayment[$side])) {
                    $relevantIds[(string) $repayment[$side]] = true;
                }
            }
        }
    }
    $add = static function (array $person) use (&$people): void {
        if (!isset($person['id'])) {
            return;
        }
        $personId = (string) $person['id'];
        $details = array_filter(
            $person,
            static fn (mixed $value): bool => null !== $value && '' !== $value
        );
        $people[$personId] = array_merge($people[$personId] ?? [], $details);
    };
    if (isset($backup['user']['id'], $relevantIds[(string) $backup['user']['id']])) {
        $add($backup['user']);
    }
    foreach ($backup['friends'] as $person) {
        if (is_array($person) && isset($person['id'], $relevantIds[(string) $person['id']])) {
            $add($person);
        }
    }
    foreach ($backup['groups'] as $group) {
        foreach (($group['members'] ?? []) as $person) {
            if (is_array($person)) {
                $add($person);
            }
        }
    }
    foreach ($backup['expenses'] as $expense) {
        if (isset($expense['created_by']['id'], $relevantIds[(string) $expense['created_by']['id']]) && is_array($expense['created_by'])) {
            $add($expense['created_by']);
        }
        if (isset($expense['updated_by']['id'], $relevantIds[(string) $expense['updated_by']['id']]) && is_array($expense['updated_by'])) {
            $add($expense['updated_by']);
        }
    }
    foreach (array_keys($relevantIds) as $externalId) {
        if (!isset($people[(string) $externalId])) {
            $people[(string) $externalId] = ['id' => (int) $externalId];
        }
    }
    ksort($people, SORT_NATURAL);
    return $people;
}

/** @param array<string, mixed> $person */
function splitpro_splitwise_person_name(array $person, string $externalId): string
{
    $name = trim(sanitize_text_field((string) ($person['first_name'] ?? '') . ' ' . (string) ($person['last_name'] ?? '')));
    return '' === $name ? sprintf(__('Imported participant %s', 'splitpro'), $externalId) : mb_substr($name, 0, 191);
}

function splitpro_import_group(string $source, string $externalId, string $name, int $actorId, string $now, bool $placeholder = false): int|WP_Error
{
    global $wpdb;
    $groups = $wpdb->prefix . 'splitpro_groups';
    $existing = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$groups} WHERE source_system = %s AND source_id = %s",
        $source,
        $externalId
    ));
    if ($existing) {
        $defaulted = $wpdb->query($wpdb->prepare(
            "UPDATE {$groups} SET default_currency = 'EUR' WHERE id = %d AND BINARY TRIM(name) <> 'Ausgabe ohne Gruppe' AND (default_currency IS NULL OR default_currency = '')",
            (int) $existing
        ));
        if (false === $defaulted) {
            return new WP_Error('splitpro_import_group_failed', __('Could not set a default currency for an imported group.', 'splitpro'), ['status' => 500]);
        }
        return (int) $existing;
    }
    $inserted = $wpdb->insert($groups, [
        'name' => mb_substr('' === $name ? __('Imported Splitwise group', 'splitpro') : $name, 0, 191),
        'default_currency' => splitpro_is_fallback_group_name($name) ? null : 'EUR',
        'created_by' => $actorId,
        'source_system' => $source,
        'source_id' => $externalId,
        'archived_at' => $placeholder && !splitpro_is_fallback_group_name($name) ? $now : null,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    return false === $inserted
        ? new WP_Error('splitpro_import_group_failed', __('Could not save an imported group.', 'splitpro'), ['status' => 500])
        : (int) $wpdb->insert_id;
}

/** @param array<int, array<string, mixed>> $repayments @param array<string, int> $personIds @return array<string, array{person_id:int,amount:int,debtors:array<int,int>}>|WP_Error */
function splitpro_splitwise_repayment_groups(array $repayments, array $personIds): array|WP_Error
{
    $groups = [];
    foreach ($repayments as $repayment) {
        $from = (string) ($repayment['from'] ?? '');
        $to = (string) ($repayment['to'] ?? '');
        if (!isset($personIds[$from], $personIds[$to]) || $from === $to) {
            return new WP_Error('splitpro_import_repayment_invalid', __('A Splitwise repayment has an unknown participant.', 'splitpro'), ['status' => 400]);
        }
        $amount = splitpro_import_splitwise_minor_units((string) ($repayment['amount'] ?? ''));
        if (is_wp_error($amount) || $amount < 0) {
            return new WP_Error('splitpro_import_repayment_invalid', __('A Splitwise repayment amount is invalid.', 'splitpro'), ['status' => 400]);
        }
        $groups[$to] ??= ['person_id' => $personIds[$to], 'amount' => 0, 'debtors' => []];
        $groups[$to]['amount'] += $amount;
        $groups[$to]['debtors'][$personIds[$from]] = ($groups[$to]['debtors'][$personIds[$from]] ?? 0) + $amount;
    }
    return $groups;
}

function splitpro_import_splitwise_minor_units(string $amount): int|WP_Error
{
    if (!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', trim($amount), $matches)) {
        return new WP_Error('splitpro_import_amount_invalid', __('A Splitwise amount is invalid.', 'splitpro'), ['status' => 400]);
    }
    $whole = filter_var($matches[1], FILTER_VALIDATE_INT);
    if (false === $whole || $whole > intdiv(PHP_INT_MAX, 100)) {
        return new WP_Error('splitpro_import_amount_invalid', __('A Splitwise amount is outside the supported range.', 'splitpro'), ['status' => 400]);
    }
    $fraction = (int) str_pad($matches[2] ?? '', 2, '0');
    return ($whole * 100) + $fraction;
}

function splitpro_import_splitwise_date(string $value): string|WP_Error
{
    try {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    } catch (Exception) {
        return new WP_Error('splitpro_import_date_invalid', __('A Splitwise date is invalid.', 'splitpro'), ['status' => 400]);
    }
}

function splitpro_splitwise_repeat_interval(string $value): ?string
{
    return match (strtolower(trim($value))) {
        'daily' => 'DAILY',
        'weekly' => 'WEEKLY',
        'monthly' => 'MONTHLY',
        'yearly', 'annually' => 'YEARLY',
        default => null,
    };
}
