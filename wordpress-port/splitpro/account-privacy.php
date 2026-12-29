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

    $hasHistory = $wpdb->get_var($wpdb->prepare(
        "SELECT EXISTS(SELECT 1 FROM {$wpdb->prefix}splitpro_groups WHERE created_by = %d) OR " .
        "EXISTS(SELECT 1 FROM {$wpdb->prefix}splitpro_group_members WHERE user_id = %d) OR " .
        "EXISTS(SELECT 1 FROM {$wpdb->prefix}splitpro_expenses WHERE paid_by = %d OR added_by = %d OR deleted_by = %d OR updated_by = %d) OR " .
        "EXISTS(SELECT 1 FROM {$wpdb->prefix}splitpro_expense_participants WHERE user_id = %d) OR " .
        "EXISTS(SELECT 1 FROM {$wpdb->prefix}splitpro_expense_notes WHERE user_id = %d)",
        array_fill(0, 8, $userId)
    ));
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

    $wpdb->query('START TRANSACTION');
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
            $wpdb->query('ROLLBACK');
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
        $wpdb->query('ROLLBACK');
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
            $wpdb->query('ROLLBACK');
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
        $wpdb->query('ROLLBACK');
        error_log('SplitPro could not anonymize payment comments before WordPress account deletion.');
        return;
    }

    $defaults = $wpdb->prefix . 'splitpro_group_default_splits';
    $rows = $wpdb->get_results("SELECT group_id, shares FROM {$defaults}", ARRAY_A);
    if (!is_array($rows)) {
        $wpdb->query('ROLLBACK');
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
            $wpdb->query('ROLLBACK');
            error_log('SplitPro could not update a group default before WordPress account deletion.');
            return;
        }
    }
    $wpdb->query('COMMIT');
}
