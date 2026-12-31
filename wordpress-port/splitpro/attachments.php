<?php

if (!defined('ABSPATH')) {
    exit;
}

const SPLITPRO_ATTACHMENT_MAX_BYTES = 10485760;
const SPLITPRO_ATTACHMENT_MIME_TYPES = [
    'application/pdf' => 'pdf',
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
];

function splitpro_attachment_metadata(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'expense_id' => (string) $row['expense_id'],
        'original_name' => (string) $row['original_name'],
        'mime_type' => (string) $row['mime_type'],
        'file_size' => (int) $row['file_size'],
        'created_at' => (string) $row['created_at'],
        'download_url' => rest_url('splitpro/v1/attachments/' . (int) $row['id'] . '/download'),
    ];
}

function splitpro_require_expense_attachment_writer(WP_REST_Request $request): bool|WP_Error
{
    $login = splitpro_require_login();
    if (is_wp_error($login)) {
        return $login;
    }
    return splitpro_require_expense_writer($request);
}

function splitpro_sanitize_attachment_name(string $name): string
{
    $safeName = sanitize_file_name($name);
    if (1 === preg_match('/^.{0,191}/u', $safeName, $matches)) {
        return $matches[0];
    }
    return substr($safeName, 0, 191);
}

function splitpro_list_group_attachments(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $table = $wpdb->prefix . 'splitpro_expense_attachments';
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
        "SELECT a.id, a.expense_id, a.original_name, a.mime_type, a.file_size, a.created_at " .
        "FROM {$table} a INNER JOIN {$expenses} e ON e.id = a.expense_id " .
        "{$where} ORDER BY a.created_at DESC, a.id DESC LIMIT 30 OFFSET %d",
        $params
    ), ARRAY_A);
    if (!is_array($rows)) {
        return new WP_Error('splitpro_attachment_list_failed', __('Could not list payment attachments.', 'splitpro'), ['status' => 500]);
    }
    return array_map('splitpro_attachment_metadata', $rows);
}

function splitpro_upload_expense_attachment(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $groupId = (int) $request['id'];
    $expenseId = (string) $request['expense_id'];
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $expense = $wpdb->get_row($wpdb->prepare(
        "SELECT e.id, e.group_id FROM {$expenses} e INNER JOIN {$wpdb->prefix}splitpro_groups g ON g.id = e.group_id " .
        'WHERE e.id = %s AND e.group_id = %d AND e.deleted_at IS NULL AND g.archived_at IS NULL',
        $expenseId,
        $groupId
    ), ARRAY_A);
    if (!$expense) {
        return new WP_Error('splitpro_attachment_expense_unavailable', __('Attachments can only be added to active payments.', 'splitpro'), ['status' => 404]);
    }

    $files = $request->get_file_params();
    $file = $files['file'] ?? null;
    if (!is_array($file) || !isset($file['error'], $file['tmp_name'], $file['name'], $file['size'])) {
        return new WP_Error('splitpro_attachment_missing', __('Choose a receipt file to upload.', 'splitpro'), ['status' => 400]);
    }
    if (UPLOAD_ERR_OK !== (int) $file['error'] || !is_uploaded_file((string) $file['tmp_name'])) {
        return new WP_Error('splitpro_attachment_upload_failed', __('The receipt upload did not complete.', 'splitpro'), ['status' => 400]);
    }
    $size = (int) $file['size'];
    if ($size < 1 || $size > SPLITPRO_ATTACHMENT_MAX_BYTES) {
        return new WP_Error('splitpro_attachment_size_invalid', __('Receipts must be between 1 byte and 10 MB.', 'splitpro'), ['status' => 413]);
    }
    if (!class_exists('finfo')) {
        return new WP_Error('splitpro_attachment_inspection_unavailable', __('The server cannot inspect uploaded file types.', 'splitpro'), ['status' => 500]);
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);
    if (!is_string($mime) || !isset(SPLITPRO_ATTACHMENT_MIME_TYPES[$mime])) {
        return new WP_Error('splitpro_attachment_type_invalid', __('Use a PDF, JPEG, PNG, or WebP receipt.', 'splitpro'), ['status' => 415]);
    }

    $content = file_get_contents((string) $file['tmp_name']);
    if (!is_string($content) || strlen($content) !== $size) {
        return new WP_Error('splitpro_attachment_read_failed', __('Could not read the uploaded receipt.', 'splitpro'), ['status' => 500]);
    }

    $table = $wpdb->prefix . 'splitpro_expense_attachments';
    $inserted = $wpdb->insert($table, [
        'expense_id' => $expenseId,
        'uploaded_by' => splitpro_current_person_id(),
        'original_name' => splitpro_sanitize_attachment_name((string) $file['name']),
        'mime_type' => $mime,
        'file_size' => $size,
        'file_data' => $content,
        'created_at' => current_time('mysql', true),
    ]);
    if (false === $inserted) {
        return new WP_Error('splitpro_attachment_record_failed', __('Could not link the receipt to its payment.', 'splitpro'), ['status' => 500]);
    }
    $id = (int) $wpdb->insert_id;
    $originalName = splitpro_sanitize_attachment_name((string) $file['name']);
    if (!splitpro_audit_record(
        $groupId,
        $expenseId,
        'attachment_added',
        sprintf(__('Beleg angehängt: %s', 'splitpro'), $originalName),
        ['attachment_name' => $originalName, 'mime_type' => $mime, 'file_size' => $size]
    )) {
        $wpdb->delete($table, ['id' => $id], ['%d']);
        return new WP_Error('splitpro_audit_log_write_failed', __('Could not record this receipt upload.', 'splitpro'), ['status' => 500]);
    }
    return splitpro_attachment_metadata([
        'id' => $id,
        'expense_id' => $expenseId,
        'original_name' => $originalName,
        'mime_type' => $mime,
        'file_size' => $size,
        'created_at' => current_time('mysql', true),
    ]);
}

function splitpro_attachment_row(int $attachmentId): array|WP_Error
{
    global $wpdb;
    $attachments = $wpdb->prefix . 'splitpro_expense_attachments';
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $members = $wpdb->prefix . 'splitpro_group_members';
    if (!is_user_logged_in()) {
        return new WP_Error('rest_forbidden', __('Sign in required.', 'splitpro'), ['status' => 401]);
    }
    $personId = splitpro_current_person_id();
    if (is_wp_error($personId)) {
        return $personId;
    }
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT a.id, a.expense_id, a.original_name, a.mime_type, a.file_size, a.file_data, a.created_at, e.group_id " .
        "FROM {$attachments} a INNER JOIN {$expenses} e ON e.id = a.expense_id " .
        "INNER JOIN {$members} m ON m.group_id = e.group_id AND m.user_id = %d " .
        'WHERE a.id = %d AND e.deleted_at IS NULL',
        $personId,
        $attachmentId
    ), ARRAY_A);
    if (!$row) {
        return new WP_Error('splitpro_attachment_not_found', __('Receipt not found.', 'splitpro'), ['status' => 404]);
    }
    return $row;
}

function splitpro_can_download_expense_attachment(WP_REST_Request $request): bool|WP_Error
{
    $row = splitpro_attachment_row((int) $request['attachment_id']);
    return is_wp_error($row) ? $row : true;
}

function splitpro_download_expense_attachment(WP_REST_Request $request): never
{
    splitpro_send_expense_attachment((int) $request['attachment_id']);
}

add_action('admin_post_splitpro_download_receipt', 'splitpro_download_receipt_from_export');

function splitpro_download_receipt_from_export(): never
{
    splitpro_send_expense_attachment(absint($_GET['attachment_id'] ?? 0));
}

function splitpro_send_expense_attachment(int $attachmentId): never
{
    $row = splitpro_attachment_row($attachmentId);
    if (is_wp_error($row)) {
        status_header(404);
        exit;
    }
    if (!is_string($row['file_data']) || strlen($row['file_data']) !== (int) $row['file_size']) {
        status_header(404);
        exit;
    }
    $name = sanitize_file_name((string) $row['original_name']);
    nocache_headers();
    header('Content-Type: ' . $row['mime_type']);
    header('Content-Length: ' . (string) strlen($row['file_data']));
    header('Content-Disposition: attachment; filename="' . $name . '"; filename*=UTF-8\'\'' . rawurlencode((string) $row['original_name']));
    header('X-Content-Type-Options: nosniff');
    echo $row['file_data'];
    exit;
}
