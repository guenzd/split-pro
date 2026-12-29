<?php

if (!defined('ABSPATH')) {
    exit;
}

function splitpro_export_data(): WP_REST_Response|WP_Error
{
    global $wpdb;
    $userId = splitpro_current_person_id();
    if (is_wp_error($userId)) {
        return $userId;
    }
    $groupsTable = $wpdb->prefix . 'splitpro_groups';
    $membersTable = $wpdb->prefix . 'splitpro_group_members';
    $expensesTable = $wpdb->prefix . 'splitpro_expenses';
    $participantsTable = $wpdb->prefix . 'splitpro_expense_participants';
    $payersTable = $wpdb->prefix . 'splitpro_expense_payers';
    $commentsTable = $wpdb->prefix . 'splitpro_expense_notes';
    $attachmentsTable = $wpdb->prefix . 'splitpro_expense_attachments';
    $auditTable = $wpdb->prefix . 'splitpro_audit_log';
    $groups = $wpdb->get_results($wpdb->prepare(
        "SELECT g.id, g.name, g.default_currency, g.avatar_text, g.archived_at, g.created_at, " .
        'd.split_type AS default_split_type, d.shares AS default_split_shares ' .
        "FROM {$groupsTable} g INNER JOIN {$membersTable} m ON m.group_id = g.id " .
        "LEFT JOIN {$wpdb->prefix}splitpro_group_default_splits d ON d.group_id = g.id " .
        'WHERE m.user_id = %d ORDER BY g.id',
        $userId
    ), ARRAY_A);
    if (!is_array($groups)) {
        return new WP_Error('splitpro_export_groups_failed', __('Could not prepare your group export.', 'splitpro'), ['status' => 500]);
    }
    $groups = array_map(static function (array $group): array {
        $splitType = $group['default_split_type'] ?? null;
        $shares = null === $group['default_split_shares'] ? null : json_decode((string) $group['default_split_shares'], true);
        unset($group['default_split_type'], $group['default_split_shares']);
        $group['default_split'] = is_array($shares) && is_string($splitType)
            ? ['split_type' => $splitType, 'shares' => $shares]
            : null;
        return $group;
    }, $groups);
    $groupIds = array_map(static fn (array $group): int => (int) $group['id'], $groups);
    $groupMembers = [];
    if ($groupIds) {
        $marks = implode(',', array_fill(0, count($groupIds), '%d'));
        $groupMembers = $wpdb->get_results($wpdb->prepare(
            "SELECT group_id, user_id, joined_at FROM {$membersTable} WHERE group_id IN ({$marks}) ORDER BY group_id, user_id",
            $groupIds
        ), ARRAY_A);
    }
    $groupFilter = $groupIds ? 'e.group_id IN (' . implode(',', array_fill(0, count($groupIds), '%d')) . ') OR ' : '';
    $expenseSql = "SELECT e.id, e.name, e.category, e.split_type, e.group_id, e.paid_by, e.added_by, " .
        "e.source_system, e.source_id, e.repeat_interval, e.next_repeat, e.recurring_id, e.recurrence_at, e.recurrence_template, e.currency, e.amount, " .
        "e.original_currency, e.original_amount, e.exchange_rate, e.exchange_rate_date, " .
        "e.expense_date, e.deleted_at, e.created_at, e.updated_at FROM {$expensesTable} e " .
        "WHERE ({$groupFilter}(e.group_id IS NULL AND (e.paid_by = %d OR EXISTS (" .
        "SELECT 1 FROM {$participantsTable} p WHERE p.expense_id = e.id AND p.user_id = %d)))) " .
        'ORDER BY e.expense_date, e.id';
    $expenses = $wpdb->get_results($wpdb->prepare($expenseSql, array_merge($groupIds, [$userId, $userId])), ARRAY_A);
    if (!is_array($expenses)) {
        return new WP_Error('splitpro_export_expenses_failed', __('Could not prepare your payment export.', 'splitpro'), ['status' => 500]);
    }
    $expenseIds = array_map(static fn (array $expense): string => (string) $expense['id'], $expenses);
    $participants = [];
    $payers = [];
    $comments = [];
    $attachments = [];
    $auditLog = [];
    if ($expenseIds) {
        $marks = implode(',', array_fill(0, count($expenseIds), '%s'));
        $participants = $wpdb->get_results($wpdb->prepare(
            "SELECT expense_id, user_id, amount FROM {$participantsTable} WHERE expense_id IN ({$marks}) ORDER BY expense_id, user_id",
            $expenseIds
        ), ARRAY_A);
        $payers = $wpdb->get_results($wpdb->prepare(
            "SELECT expense_id, user_id, amount FROM {$payersTable} WHERE expense_id IN ({$marks}) ORDER BY expense_id, user_id",
            $expenseIds
        ), ARRAY_A);
        $comments = $wpdb->get_results($wpdb->prepare(
            "SELECT id, expense_id, author_name, body, created_at FROM {$commentsTable} WHERE expense_id IN ({$marks}) ORDER BY expense_id, id",
            $expenseIds
        ), ARRAY_A);
        $attachments = $wpdb->get_results($wpdb->prepare(
            "SELECT id, expense_id, original_name, mime_type, file_size, created_at FROM {$attachmentsTable} WHERE expense_id IN ({$marks}) ORDER BY expense_id, id",
            $expenseIds
        ), ARRAY_A);
    }
    if ($groupIds) {
        $marks = implode(',', array_fill(0, count($groupIds), '%d'));
        $auditLog = $wpdb->get_results($wpdb->prepare(
            "SELECT id, group_id, expense_id, actor_user_id, actor_name, action, summary, details, comment, created_at " .
            "FROM {$auditTable} WHERE group_id IN ({$marks}) ORDER BY group_id, id",
            $groupIds
        ), ARRAY_A);
    }
    $personIds = array_unique(array_map(
        static fn (array $row): int => (int) $row['user_id'],
        array_merge(is_array($groupMembers) ? $groupMembers : [], is_array($participants) ? $participants : [], is_array($payers) ? $payers : [])
    ));
    $people = [];
    if ($personIds) {
        $marks = implode(',', array_fill(0, count($personIds), '%d'));
        $wpPeople = $wpdb->get_results($wpdb->prepare(
            "SELECT ID AS id, display_name FROM {$wpdb->users} WHERE ID IN ({$marks})",
            $personIds
        ), ARRAY_A);
        foreach (is_array($wpPeople) ? $wpPeople : [] as $person) {
            $people[(string) $person['id']] = (string) $person['display_name'];
        }
        $importedTable = $wpdb->prefix . 'splitpro_imported_people';
        $importedPeople = $wpdb->get_results($wpdb->prepare(
            "SELECT id, display_name FROM {$importedTable} WHERE id IN ({$marks})",
            $personIds
        ), ARRAY_A);
        foreach (is_array($importedPeople) ? $importedPeople : [] as $person) {
            $people[(string) $person['id']] = (string) $person['display_name'];
        }
    }
    $attachmentData = array_map(static function (array $row): array {
        return [
            'id' => (int) $row['id'],
            'expense_id' => (string) $row['expense_id'],
            'original_name' => (string) $row['original_name'],
            'mime_type' => (string) $row['mime_type'],
            'file_size' => (int) $row['file_size'],
            'created_at' => (string) $row['created_at'],
            'download_url' => rest_url('splitpro/v1/attachments/' . (int) $row['id'] . '/download'),
            'web_download_url' => add_query_arg([
                'action' => 'splitpro_download_receipt',
                'attachment_id' => (int) $row['id'],
            ], admin_url('admin-post.php')),
        ];
    }, is_array($attachments) ? $attachments : []);
    $export = new WP_REST_Response([
        'format' => 'splitpro-export-v1',
        'exported_at' => current_time('mysql', true),
        'owner' => ['wordpress_user_id' => $userId],
        'groups' => $groups,
        'group_members' => $groupMembers,
        'people' => $people,
        'expenses' => $expenses,
        'participants' => $participants,
        'payers' => $payers,
        'comments' => $comments,
        'attachments' => $attachmentData,
        'audit_log' => $auditLog,
    ]);
    $export->header('Content-Disposition', 'attachment; filename="splitpro-export-' . gmdate('Y-m-d') . '.json"');
    return $export;
}
