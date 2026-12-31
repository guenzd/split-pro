<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Replace a deleted WordPress identity with a non-login participant so shared history survives.
 */
function splitpro_anonymize_deleted_wordpress_user(int $userId): void
{
    global $wpdb;
    if ($userId < 1) {
        return;
    }

    $audit = $wpdb->prefix . 'splitpro_audit_log';
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $idPattern = splitpro_identity_metadata_pattern($userId);
    $hasHistory = $wpdb->get_var($wpdb->prepare(
        "SELECT EXISTS(SELECT 1 FROM {$wpdb->prefix}splitpro_groups WHERE created_by = %d) OR " .
        "EXISTS(SELECT 1 FROM {$wpdb->prefix}splitpro_group_members WHERE user_id = %d) OR " .
        "EXISTS(SELECT 1 FROM {$wpdb->prefix}splitpro_expenses WHERE paid_by = %d OR added_by = %d OR deleted_by = %d OR updated_by = %d) OR " .
        "EXISTS(SELECT 1 FROM {$wpdb->prefix}splitpro_expense_participants WHERE user_id = %d) OR " .
        "EXISTS(SELECT 1 FROM {$wpdb->prefix}splitpro_expense_notes WHERE user_id = %d) OR " .
        "EXISTS(SELECT 1 FROM {$wpdb->prefix}splitpro_expense_payers WHERE user_id = %d) OR " .
        "EXISTS(SELECT 1 FROM {$expenses} WHERE edit_lock_user_id = %d) OR " .
        "EXISTS(SELECT 1 FROM {$audit} WHERE actor_user_id = %d)",
        array_fill(0, 11, $userId)
    ));
    if (!$hasHistory) {
        $hasHistory = $wpdb->get_var($wpdb->prepare(
            "SELECT EXISTS(SELECT 1 FROM {$audit} WHERE details REGEXP %s)
                OR EXISTS(SELECT 1 FROM {$expenses} WHERE recurrence_template REGEXP %s)",
            $idPattern,
            $idPattern
        ));
    }
    if (!$hasHistory) {
        return;
    }

    $people = $wpdb->prefix . 'splitpro_imported_people';
    $personId = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$people} WHERE source_system = %s AND source_id = %s",
        'wordpress_deleted',
        (string) $userId
    ));
    if (null === $personId) {
        $created = $wpdb->insert($people, [
            'source_system' => 'wordpress_deleted',
            'source_id' => (string) $userId,
            'display_name' => __('Deleted member', 'splitpro'),
            'created_at' => current_time('mysql', true),
        ], ['%s', '%s', '%s', '%s']);
        if (false === $created) {
            error_log('SplitPro could not create an anonymized person before WordPress account deletion.');
            return;
        }
        $personId = (string) $wpdb->insert_id;
    }
    $personId = (int) $personId;
    if ($personId < 1) {
        error_log('SplitPro could not resolve the anonymized person before WordPress account deletion.');
        return;
    }

    if (false === $wpdb->query('START TRANSACTION')) {
        return;
    }
    $committed = false;
    try {
        $wpdb->get_col("SELECT id FROM {$wpdb->prefix}splitpro_groups ORDER BY id FOR UPDATE");
        if ($wpdb->last_error || !splitpro_anonymize_expense_metadata($userId, $personId, $idPattern)) {
            return;
        }
        $updates = [
            [$wpdb->prefix . 'splitpro_groups', 'created_by'],
            [$wpdb->prefix . 'splitpro_group_members', 'user_id'],
            [$wpdb->prefix . 'splitpro_expenses', 'paid_by'],
            [$wpdb->prefix . 'splitpro_expenses', 'added_by'],
            [$wpdb->prefix . 'splitpro_expenses', 'deleted_by'],
            [$wpdb->prefix . 'splitpro_expenses', 'updated_by'],
            [$wpdb->prefix . 'splitpro_expense_participants', 'user_id'],
        ];
        foreach ($updates as [$table, $column]) {
            $result = $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET {$column} = %d WHERE {$column} = %d",
                $personId,
                $userId
            ));
            if (false === $result) {
                error_log('SplitPro could not anonymize a WordPress account reference before deletion.');
                return;
            }
        }

        $payers = $wpdb->prefix . 'splitpro_expense_payers';
        $payerRows = $wpdb->get_results($wpdb->prepare(
            "SELECT expense_id, amount FROM {$payers} WHERE user_id = %d",
            $userId
        ), ARRAY_A);
        if (!is_array($payerRows)) {
            error_log('SplitPro could not read expense payer references before WordPress account deletion.');
            return;
        }
        foreach ($payerRows as $payerRow) {
            $existing = $wpdb->get_var($wpdb->prepare(
                "SELECT amount FROM {$payers} WHERE expense_id = %s AND user_id = %d",
                (string) $payerRow['expense_id'],
                $personId
            ));
            if (null === $existing) {
                $updated = $wpdb->update(
                    $payers,
                    ['user_id' => $personId],
                    ['expense_id' => (string) $payerRow['expense_id'], 'user_id' => $userId],
                    ['%d'],
                    ['%s', '%d']
                );
            } else {
                $updated = $wpdb->update(
                    $payers,
                    ['amount' => (int) $existing + (int) $payerRow['amount']],
                    ['expense_id' => (string) $payerRow['expense_id'], 'user_id' => $personId],
                    ['%d'],
                    ['%s', '%d']
                );
                if (false !== $updated) {
                    $updated = $wpdb->delete(
                        $payers,
                        ['expense_id' => (string) $payerRow['expense_id'], 'user_id' => $userId],
                        ['%s', '%d']
                    );
                }
            }
            if (false === $updated) {
                error_log('SplitPro could not anonymize an expense payer before WordPress account deletion.');
                return;
            }
        }

        $notes = $wpdb->prefix . 'splitpro_expense_notes';
        if (false === $wpdb->query($wpdb->prepare(
            "UPDATE {$notes} SET user_id = NULL, author_name = %s WHERE user_id = %d",
            __('Deleted member', 'splitpro'),
            $userId
        ))) {
            error_log('SplitPro could not anonymize payment comments before WordPress account deletion.');
            return;
        }

        $defaults = $wpdb->prefix . 'splitpro_group_default_splits';
        $rows = $wpdb->get_results("SELECT group_id, shares FROM {$defaults}", ARRAY_A);
        if (!is_array($rows)) {
            error_log('SplitPro could not read group defaults before WordPress account deletion.');
            return;
        }
        foreach ($rows as $row) {
            $shares = json_decode((string) $row['shares'], true);
            if (!is_array($shares) || !array_key_exists((string) $userId, $shares)) {
                continue;
            }
            $shares[(string) $personId] = $shares[(string) $userId];
            unset($shares[(string) $userId]);
            if (false === $wpdb->update(
                $defaults,
                ['shares' => wp_json_encode($shares), 'updated_at' => current_time('mysql', true)],
                ['group_id' => (int) $row['group_id']],
                ['%s', '%s'],
                ['%d']
            )) {
                error_log('SplitPro could not update a group default before WordPress account deletion.');
                return;
            }
        }
        $committed = false !== $wpdb->query('COMMIT');
    } finally {
        if (!$committed) {
            $wpdb->query('ROLLBACK');
        }
    }
}

function splitpro_identity_metadata_pattern(int $userId): string
{
    return '"(user_id|paid_by|added_by|updated_by|deleted_by)"[[:space:]]*:[[:space:]]*"?' . $userId . '"?[[:space:]]*[,}]';
}

/** Repair metadata left behind by earlier versions of the account deletion hook. */
function splitpro_backfill_deleted_identities(): bool
{
    global $wpdb;
    $deleted = $wpdb->get_results(
        "SELECT id, source_id FROM {$wpdb->prefix}splitpro_imported_people WHERE source_system = 'wordpress_deleted'",
        ARRAY_A
    );
    if (!is_array($deleted)) {
        return false;
    }
    foreach ($deleted as $person) {
        $oldId = (int) $person['source_id'];
        if ($oldId > 0 && !get_userdata($oldId) && !splitpro_anonymize_expense_metadata(
            $oldId, (int) $person['id'], splitpro_identity_metadata_pattern($oldId)
        )) {
            return false;
        }
    }
    return false !== $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->prefix}splitpro_audit_log a LEFT JOIN {$wpdb->users} u ON u.ID = a.actor_user_id
         SET a.actor_name = %s, a.actor_user_id = NULL WHERE a.actor_user_id IS NOT NULL AND u.ID IS NULL",
        __('Deleted member', 'splitpro')
    ));
}

/** Remove generated identity metadata while keeping shared user-written text. */
function splitpro_anonymize_expense_metadata(int $userId, int $personId, string $pattern): bool
{
    global $wpdb;
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $audit = $wpdb->prefix . 'splitpro_audit_log';
    $label = __('Deleted member', 'splitpro');
    if (false === $wpdb->update($expenses, [
        'edit_lock_token' => null,
        'edit_lock_user_id' => null,
        'edit_lock_until' => null,
    ], ['edit_lock_user_id' => $userId])) {
        return false;
    }

    $series = $wpdb->get_results($wpdb->prepare(
        "SELECT id, recurrence_template FROM {$expenses} WHERE recurrence_template REGEXP %s",
        $pattern
    ), ARRAY_A);
    if (!is_array($series)) {
        return false;
    }
    foreach ($series as $row) {
        $template = json_decode($row['recurrence_template'], true);
        if (!is_array($template)) {
            continue;
        }
        $original = $template;
        splitpro_replace_identity_in_metadata($template, $userId, $personId);
        if ($template !== $original) {
            $encoded = wp_json_encode($template);
            if (!is_string($encoded) || false === $wpdb->update(
                $expenses, ['recurrence_template' => $encoded], ['id' => $row['id']]
            )) {
                return false;
            }
        }
    }

    $events = $wpdb->get_results($wpdb->prepare(
        "SELECT id, actor_user_id, action, summary, details FROM {$audit} WHERE actor_user_id = %d OR details REGEXP %s",
        $userId,
        $pattern
    ), ARRAY_A);
    if (!is_array($events)) {
        return false;
    }
    foreach ($events as $row) {
        $updates = [];
        if ((int) $row['actor_user_id'] === $userId) {
            $updates = ['actor_user_id' => null, 'actor_name' => $label];
        }
        $details = json_decode($row['details'], true);
        if (is_array($details)) {
            $original = $details;
            if ((int) ($details['user_id'] ?? 0) === $userId &&
                in_array($row['action'], ['member_added', 'member_removed', 'member_assigned'], true)) {
                if (isset($details['member_name'])) {
                    $details['member_name'] = $label;
                }
                $updates['summary'] = explode(':', $row['summary'], 2)[0] . ': ' . $label;
            }
            splitpro_replace_identity_in_metadata($details, $userId, $personId);
            if ($details !== $original) {
                $encoded = wp_json_encode($details);
                if (!is_string($encoded)) {
                    return false;
                }
                $updates['details'] = $encoded;
            }
        }
        if ($updates && false === $wpdb->update($audit, $updates, ['id' => $row['id']])) {
            return false;
        }
    }
    return true;
}

function splitpro_replace_identity_in_metadata(array &$data, int $userId, int $personId): void
{
    foreach ($data as $key => &$value) {
        if (is_array($value)) {
            splitpro_replace_identity_in_metadata($value, $userId, $personId);
        } elseif (in_array($key, ['user_id', 'paid_by', 'added_by', 'updated_by', 'deleted_by'], true)
            && (is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value === $userId) {
            $value = is_string($value) ? (string) $personId : $personId;
        }
    }
    unset($value);
}
