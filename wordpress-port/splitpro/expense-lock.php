<?php

if (!defined('ABSPATH')) {
    exit;
}

function splitpro_expense_lock_conflict(bool $expired = false): WP_Error
{
    return new WP_Error(
        $expired ? 'splitpro_expense_lock_expired' : 'splitpro_expense_locked',
        $expired
            ? __('Die Bearbeitungssperre ist abgelaufen. Öffne die Ausgabe erneut.', 'splitpro')
            : __('Diese Ausgabe wird bereits bearbeitet. Versuche es gleich noch einmal.', 'splitpro'),
        ['status' => 409]
    );
}

function splitpro_change_expense_lock(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $table = $wpdb->prefix . 'splitpro_expenses';
    $userId = get_current_user_id();
    $expenseId = (string) $request['expense_id'];
    $groupId = (int) $request['id'];
    $token = (string) $request->get_header('X-SplitPro-Edit-Lock');

    if ('DELETE' === $request->get_method()) {
        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET edit_lock_token = NULL, edit_lock_user_id = NULL, edit_lock_until = NULL
             WHERE id = %s AND group_id = %d AND edit_lock_user_id = %d AND edit_lock_token = %s",
            $expenseId, $groupId, $userId, $token
        ));
    } elseif ('' === $token) {
        $token = wp_generate_uuid4();
        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET edit_lock_token = %s, edit_lock_user_id = %d,
                 edit_lock_until = UNIX_TIMESTAMP() + 120
             WHERE id = %s AND group_id = %d AND deleted_at IS NULL
               AND (edit_lock_until IS NULL OR edit_lock_until <= UNIX_TIMESTAMP())",
            $token, $userId, $expenseId, $groupId
        ));
    } else {
        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET edit_lock_until = GREATEST(edit_lock_until + 1, UNIX_TIMESTAMP() + 120)
             WHERE id = %s AND group_id = %d AND deleted_at IS NULL AND edit_lock_user_id = %d
               AND edit_lock_token = %s AND edit_lock_until > UNIX_TIMESTAMP()",
            $expenseId, $groupId, $userId, $token
        ));
    }

    if (false === $result) {
        return new WP_Error('splitpro_expense_lock_failed', __('Die Bearbeitungssperre konnte nicht gespeichert werden.', 'splitpro'), ['status' => 500]);
    }
    if ('DELETE' === $request->get_method()) {
        return ['released' => $result > 0];
    }
    if (0 === $result) {
        return splitpro_expense_lock_conflict('' !== (string) $request->get_header('X-SplitPro-Edit-Lock'));
    }
    return ['token' => $token];
}

/** Call with the expense row locked in the same transaction as the write. */
function splitpro_check_expense_lock(array $expense, WP_REST_Request $request): true|WP_Error
{
    $token = (string) $request->get_header('X-SplitPro-Edit-Lock');
    if (!empty($expense['edit_lock_active'])) {
        if ('' !== $token && (int) $expense['edit_lock_user_id'] === get_current_user_id()
            && hash_equals((string) $expense['edit_lock_token'], $token)) {
            return true;
        }
        return splitpro_expense_lock_conflict();
    }
    return '' === $token ? true : splitpro_expense_lock_conflict(true);
}
