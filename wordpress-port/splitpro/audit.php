<?php

if (!defined('ABSPATH')) {
    exit;
}

/** @param array<string, mixed> $details */
function splitpro_audit_record(
    int $groupId,
    ?string $expenseId,
    string $action,
    string $summary,
    array $details = [],
    ?string $comment = null,
    ?int $actorUserId = null,
    ?string $createdAt = null
): bool {
    global $wpdb;
    $actorUserId ??= get_current_user_id();
    $user = $actorUserId > 0 ? get_userdata($actorUserId) : false;
    $actorName = $user instanceof WP_User
        ? splitpro_wordpress_name($user->ID, trim((string) $user->display_name) ?: (string) $user->user_login)
        : __('SplitPro', 'splitpro');
    $encodedDetails = wp_json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($encodedDetails)) {
        return false;
    }
    return false !== $wpdb->insert($wpdb->prefix . 'splitpro_audit_log', [
        'group_id' => $groupId,
        'expense_id' => $expenseId,
        'actor_user_id' => $actorUserId > 0 ? $actorUserId : null,
        'actor_name' => sanitize_text_field($actorName),
        'action' => sanitize_key($action),
        'summary' => sanitize_text_field(mb_substr($summary, 0, 191)),
        'details' => $encodedDetails,
        'comment' => null === $comment ? null : sanitize_textarea_field($comment),
        'created_at' => $createdAt ?? current_time('mysql', true),
    ]);
}

function splitpro_list_group_audit_log(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $groupId = (int) $request['id'];
    $expenseId = trim((string) $request->get_param('expense_id'));
    $table = $wpdb->prefix . 'splitpro_audit_log';
    if ('' !== $expenseId) {
        $recurringId = $wpdb->get_var($wpdb->prepare(
            "SELECT recurring_id FROM {$wpdb->prefix}splitpro_expenses WHERE id = %s AND group_id = %d",
            $expenseId,
            $groupId
        ));
        $seriesRootId = null === $recurringId || '' === (string) $recurringId ? $expenseId : (string) $recurringId;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, expense_id, actor_name, action, summary, details, comment, created_at FROM {$table} " .
            "WHERE group_id = %d AND (expense_id = %s OR expense_id = %s OR expense_id IN (" .
            "SELECT id FROM {$wpdb->prefix}splitpro_expenses WHERE group_id = %d AND recurring_id = %s)) " .
            'ORDER BY created_at DESC, id DESC LIMIT 200',
            $groupId,
            $expenseId,
            $seriesRootId,
            $groupId,
            $seriesRootId
        ), ARRAY_A);
    } else {
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, expense_id, actor_name, action, summary, details, comment, created_at FROM {$table} " .
            'WHERE group_id = %d ORDER BY created_at DESC, id DESC LIMIT 100',
            $groupId
        ), ARRAY_A);
    }
    if (!is_array($rows)) {
        return new WP_Error('splitpro_audit_log_failed', __('Could not load the group activity log.', 'splitpro'), ['status' => 500]);
    }
    return array_map('splitpro_audit_event', $rows);
}

function splitpro_audit_event(array $row): array
{
    $details = json_decode((string) $row['details'], true);
    return [
        'id' => (int) $row['id'],
        'expense_id' => null === $row['expense_id'] ? null : (string) $row['expense_id'],
        'actor_name' => (string) $row['actor_name'],
        'action' => (string) $row['action'],
        'summary' => (string) $row['summary'],
        'details' => is_array($details) ? $details : [],
        'comment' => null === $row['comment'] ? null : (string) $row['comment'],
        'created_at' => (string) $row['created_at'],
    ];
}

function splitpro_list_global_activity(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $personId = splitpro_current_person_id();
    if (is_wp_error($personId)) {
        return $personId;
    }
    $offset = absint($request->get_param('offset'));
    $members = $wpdb->prefix . 'splitpro_group_members';
    $pageSize = 25;
    $isLog = 'log' === $request->get_param('view');
    if ($isLog) {
        $table = $wpdb->prefix . 'splitpro_audit_log';
        $query = $wpdb->prepare(
            "SELECT a.id, a.group_id, a.expense_id, a.actor_name, a.action, a.summary, a.details, a.comment, a.created_at " .
            "FROM {$table} a INNER JOIN {$members} m ON m.group_id = a.group_id AND m.user_id = %d " .
            "ORDER BY a.created_at DESC, a.id DESC LIMIT %d OFFSET %d",
            $personId,
            $pageSize + 1,
            $offset
        );
    } else {
        $table = $wpdb->prefix . 'splitpro_expenses';
        // All legs of a transfer have the same timestamp and share one operation ID.
        $query = $wpdb->prepare(
            "SELECT CASE WHEN e.source_system = 'balance_transfer' THEN LEFT(e.source_id, 36) ELSE e.id END AS activity_id, " .
            "e.created_at, MIN(e.expense_date) AS expense_date, MAX(e.name) AS name, MAX(e.amount) AS amount, " .
            "MAX(e.currency) AS currency, MAX(e.split_type) AS split_type, MAX(CASE WHEN e.source_system = 'balance_transfer' THEN 1 ELSE 0 END) AS is_transfer, " .
            "MAX(EXISTS (SELECT 1 FROM {$wpdb->prefix}splitpro_expense_attachments r WHERE r.expense_id = e.id)) AS has_receipt, " .
            "GROUP_CONCAT(DISTINCT e.group_id ORDER BY e.group_id) AS group_ids, " .
            "MIN(CASE WHEN e.source_system = 'balance_transfer' AND SUBSTRING(e.source_id, 38, 1) = '0' THEN e.group_id END) AS source_group_id " .
            "FROM {$table} e INNER JOIN {$members} m ON m.group_id = e.group_id AND m.user_id = %d " .
            "WHERE e.deleted_at IS NULL GROUP BY e.created_at, activity_id " .
            "ORDER BY e.created_at DESC, activity_id DESC LIMIT %d OFFSET %d",
            $personId,
            $pageSize + 1,
            $offset
        );
    }
    $rows = $wpdb->get_results($query, ARRAY_A);
    if (!is_array($rows)) {
        return new WP_Error('splitpro_global_activity_failed', __('Could not load activity.', 'splitpro'), ['status' => 500]);
    }
    $items = array_map(static function (array $row) use ($isLog): array {
        if ($isLog) {
            return splitpro_audit_event($row) + ['group_id' => (int) $row['group_id']];
        }
        $groupIds = array_map('intval', explode(',', (string) $row['group_ids']));
        if (null !== $row['source_group_id']) {
            $sourceId = (int) $row['source_group_id'];
            $groupIds = [$sourceId, ...array_values(array_diff($groupIds, [$sourceId]))];
        }
        $isTransfer = (bool) $row['is_transfer'];
        return [
            'id' => (string) $row['activity_id'],
            'group_ids' => $groupIds,
            'created_at' => (string) $row['created_at'],
            'expense_date' => (string) $row['expense_date'],
            'name' => $isTransfer ? 'Umschuldung' : (string) $row['name'],
            'amount' => $isTransfer ? null : (string) $row['amount'],
            'currency' => (string) $row['currency'],
            'is_transfer' => $isTransfer,
            'has_receipt' => (bool) $row['has_receipt'],
            'split_type' => (string) $row['split_type'],
        ];
    }, array_slice($rows, 0, $pageSize));
    return ['items' => $items, 'next_offset' => count($rows) > $pageSize ? $offset + $pageSize : null];
}
