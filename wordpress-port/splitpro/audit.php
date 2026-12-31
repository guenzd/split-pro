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
        $personId = splitpro_current_person_id();
        if (is_wp_error($personId)) {
            return $personId;
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT a.id, a.expense_id, a.actor_name, a.action, a.summary, a.details, a.comment, a.created_at,
                m.group_id AS expense_group_id
             FROM {$table} a
             LEFT JOIN {$wpdb->prefix}splitpro_expenses e ON e.id = a.expense_id AND e.deleted_at IS NULL
             LEFT JOIN {$wpdb->prefix}splitpro_group_members m ON m.group_id = e.group_id AND m.user_id = %d
             WHERE a.group_id = %d ORDER BY a.created_at DESC, a.id DESC LIMIT 100",
            $personId,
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
        'expense_group_id' => isset($row['expense_group_id']) ? (int) $row['expense_group_id'] : null,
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
        // Find one visible representative per transfer before loading its legs.
        $query = $wpdb->prepare(
            "SELECT e.id AS activity_id, e.group_id, e.created_at, e.expense_date, e.name, e.amount, e.currency, e.split_type, " .
            "CASE WHEN e.source_system = 'balance_transfer' THEN LEFT(e.source_id, 36) END AS transfer_id, " .
            "EXISTS (SELECT 1 FROM {$wpdb->prefix}splitpro_expense_attachments r WHERE r.expense_id = e.id) AS has_receipt " .
            "FROM {$table} e INNER JOIN {$members} m ON m.group_id = e.group_id AND m.user_id = %d " .
            "WHERE e.deleted_at IS NULL AND (COALESCE(e.source_system, '') <> 'balance_transfer' OR NOT EXISTS (" .
            "SELECT 1 FROM {$table} peer INNER JOIN {$members} pm ON pm.group_id = peer.group_id AND pm.user_id = m.user_id " .
            "WHERE peer.deleted_at IS NULL AND peer.source_system = 'balance_transfer' " .
            "AND peer.source_id >= CONCAT(LEFT(e.source_id, 36), ':0:') AND peer.source_id < e.source_id)) " .
            "ORDER BY e.created_at DESC, e.id DESC LIMIT %d OFFSET %d",
            $personId,
            $pageSize + 1,
            $offset
        );
    }
    $rows = $wpdb->get_results($query, ARRAY_A);
    if (!is_array($rows)) {
        return new WP_Error('splitpro_global_activity_failed', __('Could not load activity.', 'splitpro'), ['status' => 500]);
    }
    $page = array_slice($rows, 0, $pageSize);
    $transferGroups = [];
    if (!$isLog) {
        $transfers = array_filter(array_column($page, 'transfer_id'));
        if ($transfers) {
            $ranges = implode(' OR ', array_fill(0, count($transfers), '(e.source_id >= %s AND e.source_id < %s)'));
            $params = [$personId];
            foreach ($transfers as $transfer) {
                $params[] = $transfer . ':0:';
                $params[] = $transfer . ':2:';
            }
            $legs = $wpdb->get_results($wpdb->prepare(
                "SELECT LEFT(e.source_id, 36) AS transfer_id, e.group_id, SUBSTRING(e.source_id, 38, 1) AS leg, " .
                "MAX(EXISTS (SELECT 1 FROM {$wpdb->prefix}splitpro_expense_attachments r WHERE r.expense_id = e.id)) AS has_receipt " .
                "FROM {$table} e INNER JOIN {$members} m ON m.group_id = e.group_id AND m.user_id = %d " .
                "WHERE e.deleted_at IS NULL AND e.source_system = 'balance_transfer' AND ({$ranges}) " .
                "GROUP BY transfer_id, e.group_id, leg ORDER BY leg, e.group_id",
                $params
            ), ARRAY_A);
            if (!is_array($legs)) {
                return new WP_Error('splitpro_global_activity_failed', __('Could not load activity.', 'splitpro'), ['status' => 500]);
            }
            foreach ($legs as $leg) {
                $transferGroups[$leg['transfer_id']][] = $leg;
            }
        }
    }
    $items = array_map(static function (array $row) use ($isLog, $transferGroups): array {
        if ($isLog) {
            return splitpro_audit_event($row) + ['group_id' => (int) $row['group_id']];
        }
        $isTransfer = null !== $row['transfer_id'];
        $legs = $isTransfer ? ($transferGroups[$row['transfer_id']] ?? []) : [];
        $groupIds = $legs ? array_values(array_unique(array_map('intval', array_column($legs, 'group_id')))) : [(int) $row['group_id']];
        return [
            'id' => (string) ($row['transfer_id'] ?? $row['activity_id']),
            'group_ids' => $groupIds,
            'created_at' => (string) $row['created_at'],
            'expense_date' => (string) $row['expense_date'],
            'name' => $isTransfer ? 'Umschuldung' : (string) $row['name'],
            'amount' => $isTransfer ? null : (string) $row['amount'],
            'currency' => (string) $row['currency'],
            'is_transfer' => $isTransfer,
            'has_receipt' => (bool) $row['has_receipt'] || in_array('1', array_map('strval', array_column($legs, 'has_receipt')), true),
            'split_type' => (string) $row['split_type'],
        ];
    }, $page);
    return ['items' => $items, 'next_offset' => count($rows) > $pageSize ? $offset + $pageSize : null];
}
