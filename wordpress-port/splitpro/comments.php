<?php

if (!defined('ABSPATH')) {
    exit;
}

function splitpro_require_group_comment_reader(WP_REST_Request $request): bool|WP_Error
{
    $login = splitpro_require_login();
    if (is_wp_error($login)) {
        return $login;
    }
    return splitpro_require_group_member($request);
}

function splitpro_require_active_group_commenter(WP_REST_Request $request): bool|WP_Error
{
    $login = splitpro_require_login();
    if (is_wp_error($login)) {
        return $login;
    }
    return splitpro_require_active_group_member($request);
}

function splitpro_list_group_comments(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $notes = $wpdb->prefix . 'splitpro_expense_notes';
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $expenseId = (string) $request['expense_id'];
    $where = 'WHERE e.group_id = %d AND e.deleted_at IS NULL';
    $params = [(int) $request['id']];
    if ('' !== $expenseId) {
        $where .= ' AND e.id = %s';
        $params[] = $expenseId;
    }
    $params[] = absint($request->get_param('offset'));
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT n.id, n.expense_id, n.author_name, n.body, n.created_at " .
        "FROM {$notes} n INNER JOIN {$expenses} e ON e.id = n.expense_id " .
        "{$where} ORDER BY n.created_at ASC, n.id ASC LIMIT 30 OFFSET %d",
        $params
    ), ARRAY_A);
    if (!is_array($rows)) {
        return new WP_Error('splitpro_comment_list_failed', __('Could not list payment comments.', 'splitpro'), ['status' => 500]);
    }
    return array_map(static fn (array $row): array => [
        'id' => (int) $row['id'],
        'expense_id' => (string) $row['expense_id'],
        'author_name' => (string) $row['author_name'],
        'body' => (string) $row['body'],
        'created_at' => (string) $row['created_at'],
    ], $rows);
}

function splitpro_create_expense_comment(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $groupId = (int) $request['id'];
    $expenseId = (string) $request['expense_id'];
    $body = trim(sanitize_textarea_field((string) $request->get_param('body')));
    if ('' === $body || strlen($body) > 4000) {
        return new WP_Error('splitpro_comment_invalid', __('Comments must contain between 1 and 4,000 UTF-8 bytes.', 'splitpro'), ['status' => 400]);
    }
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $exists = $wpdb->get_var($wpdb->prepare(
        "SELECT 1 FROM {$expenses} WHERE id = %s AND group_id = %d AND deleted_at IS NULL",
        $expenseId,
        $groupId
    ));
    if (!$exists) {
        return new WP_Error('splitpro_expense_not_found', __('Payment not found.', 'splitpro'), ['status' => 404]);
    }
    $userId = splitpro_current_person_id();
    if (is_wp_error($userId)) {
        return $userId;
    }
    $user = wp_get_current_user();
    $author = splitpro_wordpress_name($user->ID, trim((string) $user->display_name) ?: (string) $user->user_login);
    $table = $wpdb->prefix . 'splitpro_expense_notes';
    $createdAt = current_time('mysql', true);
    $inserted = $wpdb->insert($table, [
        'expense_id' => $expenseId,
        'user_id' => $userId,
        'author_name' => sanitize_text_field($author),
        'body' => $body,
        'created_at' => $createdAt,
    ]);
    if (false === $inserted) {
        return new WP_Error('splitpro_comment_create_failed', __('Could not save this comment.', 'splitpro'), ['status' => 500]);
    }
    if (!splitpro_audit_record(
        $groupId,
        $expenseId,
        'comment_added',
        sprintf(__('Kommentar hinzugefügt: %s', 'splitpro'), (string) $wpdb->get_var($wpdb->prepare("SELECT name FROM {$expenses} WHERE id = %s", $expenseId))),
        [],
        $body,
        $userId
    )) {
        $wpdb->delete($table, ['id' => (int) $wpdb->insert_id], ['%d']);
        return new WP_Error('splitpro_audit_log_write_failed', __('Could not record this comment.', 'splitpro'), ['status' => 500]);
    }
    return [
        'id' => (int) $wpdb->insert_id,
        'expense_id' => $expenseId,
        'author_name' => sanitize_text_field($author),
        'body' => $body,
        'created_at' => $createdAt,
    ];
}
