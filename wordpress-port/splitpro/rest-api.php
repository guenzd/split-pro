<?php

if (!defined('ABSPATH')) {
    exit;
}

add_action('rest_api_init', 'splitpro_register_rest_routes');

function splitpro_register_rest_routes(): void
{
    register_rest_route('splitpro/v1', '/import/splitwise', [
        [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => 'splitpro_import_splitwise_rest',
            'permission_callback' => 'splitpro_require_admin',
        ],
    ]);
    register_rest_route('splitpro/v1', '/import/splitwise/preview', [
        [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => 'splitpro_preview_splitwise_import_rest',
            'permission_callback' => 'splitpro_require_admin',
        ],
    ]);
    register_rest_route('splitpro/v1', '/exchange-rates', [
        [
            'methods' => WP_REST_Server::READABLE,
            'callback' => 'splitpro_get_ecb_exchange_rates',
            'permission_callback' => 'splitpro_require_login',
        ],
    ]);
    register_rest_route('splitpro/v1', '/export', [
        [
            'methods' => WP_REST_Server::READABLE,
            'callback' => 'splitpro_export_data',
            'permission_callback' => 'splitpro_require_login',
        ],
    ]);
    register_rest_route('splitpro/v1', '/me/group-balances', [
        [
            'methods' => WP_REST_Server::READABLE,
            'callback' => 'splitpro_get_my_group_balances',
            'permission_callback' => 'splitpro_require_login',
        ],
    ]);
    register_rest_route('splitpro/v1', '/groups', [
        [
            'methods' => WP_REST_Server::READABLE,
            'callback' => 'splitpro_list_groups',
            'permission_callback' => 'splitpro_require_login',
        ],
        [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => 'splitpro_create_group',
            'permission_callback' => 'splitpro_require_login',
            'args' => [
                'name' => ['required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
                'default_currency' => ['required' => false, 'type' => 'string'],
            ],
        ],
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/currencies', [
        'methods' => WP_REST_Server::READABLE,
        'callback' => 'splitpro_list_group_currencies',
        'permission_callback' => 'splitpro_require_group_member',
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/expenses', [
        [
            'methods' => WP_REST_Server::READABLE,
            'callback' => 'splitpro_list_group_expenses',
            'permission_callback' => 'splitpro_require_group_member',
        ],
        [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => 'splitpro_create_expense',
            'permission_callback' => 'splitpro_require_group_member',
        ],
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/expenses/(?P<expense_id>[a-fA-F0-9-]{36})', [
        [
            'methods' => WP_REST_Server::READABLE,
            'callback' => 'splitpro_get_group_expense',
            'permission_callback' => 'splitpro_require_group_member',
        ],
        [
            'methods' => WP_REST_Server::EDITABLE,
            'callback' => 'splitpro_edit_expense',
            'permission_callback' => 'splitpro_require_expense_writer',
        ],
        [
            'methods' => WP_REST_Server::DELETABLE,
            'callback' => 'splitpro_delete_expense',
            'permission_callback' => 'splitpro_require_expense_writer',
            'args' => [
                'comment' => ['required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field'],
            ],
        ],
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/expenses/(?P<expense_id>[a-fA-F0-9-]{36})/edit-lock', [
        'methods' => 'POST, DELETE',
        'callback' => 'splitpro_change_expense_lock',
        'permission_callback' => 'splitpro_require_expense_writer',
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/expenses/convert-to-eur', [
        'methods' => WP_REST_Server::CREATABLE,
        'callback' => 'splitpro_convert_group_expenses_to_eur',
        'permission_callback' => 'splitpro_require_active_group_manager',
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/expenses/(?P<expense_id>[a-fA-F0-9-]{36})/convert-to-eur', [
        'methods' => WP_REST_Server::CREATABLE,
        'callback' => 'splitpro_convert_group_expenses_to_eur',
        'permission_callback' => 'splitpro_require_expense_writer',
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/expenses/(?P<expense_id>[a-fA-F0-9-]{36})/series', [
        [
            'methods' => WP_REST_Server::READABLE,
            'callback' => 'splitpro_get_recurring_series',
            'permission_callback' => 'splitpro_require_group_member',
        ],
        [
            'methods' => WP_REST_Server::EDITABLE,
            'callback' => 'splitpro_update_recurring_series',
            'permission_callback' => 'splitpro_require_expense_writer',
        ],
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/expenses/(?P<expense_id>[a-fA-F0-9-]{36})/attachments', [
        [
            'methods' => WP_REST_Server::READABLE,
            'callback' => 'splitpro_list_group_attachments',
            'permission_callback' => 'splitpro_require_group_member',
        ],
        [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => 'splitpro_upload_expense_attachment',
            'permission_callback' => 'splitpro_require_expense_attachment_writer',
        ],
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/attachments', [
        [
            'methods' => WP_REST_Server::READABLE,
            'callback' => 'splitpro_list_group_attachments',
            'permission_callback' => 'splitpro_require_group_member',
        ],
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/comments', [
        [
            'methods' => WP_REST_Server::READABLE,
            'callback' => 'splitpro_list_group_comments',
            'permission_callback' => 'splitpro_require_group_comment_reader',
        ],
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/expenses/(?P<expense_id>[a-fA-F0-9-]{36})/comments', [
        [
            'methods' => WP_REST_Server::READABLE,
            'callback' => 'splitpro_list_group_comments',
            'permission_callback' => 'splitpro_require_group_comment_reader',
        ],
        [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => 'splitpro_create_expense_comment',
            'permission_callback' => 'splitpro_require_active_group_commenter',
            'args' => [
                'body' => ['required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field'],
            ],
        ],
    ]);
    register_rest_route('splitpro/v1', '/attachments/(?P<attachment_id>\d+)/download', [
        [
            'methods' => WP_REST_Server::READABLE,
            'callback' => 'splitpro_download_expense_attachment',
            'permission_callback' => 'splitpro_can_download_expense_attachment',
        ],
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/expenses/(?P<expense_id>[a-fA-F0-9-]{36})/move', [
        [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => 'splitpro_move_expense',
            'permission_callback' => 'splitpro_require_expense_writer',
            'args' => ['target_group_id' => ['required' => true, 'type' => 'integer', 'minimum' => 1]],
        ],
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/members', [
        [
            'methods' => WP_REST_Server::READABLE,
            'callback' => 'splitpro_list_group_members',
            'permission_callback' => 'splitpro_require_group_member',
        ],
        [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => 'splitpro_add_group_member',
            'permission_callback' => 'splitpro_require_active_group_manager',
            'args' => [
                'wordpress_user_id' => ['required' => false, 'type' => 'integer', 'minimum' => 1],
                'known_user_id' => ['type' => 'integer', 'minimum' => 1],
                'display_name' => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
                'wordpress_user_email' => ['required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_email'],
                'create_account' => ['required' => false, 'type' => 'boolean', 'default' => false],
            ],
        ],
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/known-members', [
        'methods' => WP_REST_Server::READABLE,
        'callback' => 'splitpro_list_known_members',
        'permission_callback' => 'splitpro_require_active_group_manager',
        'args' => ['search' => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field']],
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/members/(?P<user_id>\d+)', [
        [
            'methods' => WP_REST_Server::DELETABLE,
            'callback' => 'splitpro_remove_group_member',
            'permission_callback' => 'splitpro_require_active_group_manager',
        ],
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/leave', [
        [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => 'splitpro_leave_group',
            'permission_callback' => 'splitpro_require_group_member',
        ],
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)', [
        [
            'methods' => WP_REST_Server::EDITABLE,
            'callback' => 'splitpro_update_group',
            'permission_callback' => 'splitpro_require_active_group_manager',
            'args' => [
                'name' => ['required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
                'default_currency' => ['required' => false, 'type' => 'string'],
                'avatar_text' => ['required' => false, 'type' => 'string'],
            ],
        ],
        [
            'methods' => WP_REST_Server::DELETABLE,
            'callback' => 'splitpro_archive_group',
            'permission_callback' => 'splitpro_require_group_manager',
        ],
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/restore', [
        [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => 'splitpro_restore_group',
            'permission_callback' => 'splitpro_require_group_manager',
        ],
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/default-split', [
        [
            'methods' => WP_REST_Server::EDITABLE,
            'callback' => 'splitpro_update_group_default_split',
            'permission_callback' => 'splitpro_require_active_group_manager',
        ],
        [
            'methods' => WP_REST_Server::DELETABLE,
            'callback' => 'splitpro_clear_group_default_split',
            'permission_callback' => 'splitpro_require_active_group_manager',
        ],
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/balances', [
        [
            'methods' => WP_REST_Server::READABLE,
            'callback' => 'splitpro_get_group_balances',
            'permission_callback' => 'splitpro_require_group_member',
        ],
    ]);
    register_rest_route('splitpro/v1', '/me/activity', [
        'methods' => WP_REST_Server::READABLE,
        'callback' => 'splitpro_list_global_activity',
        'permission_callback' => 'splitpro_require_login',
        'args' => [
            'view' => ['type' => 'string', 'enum' => ['payments', 'log'], 'default' => 'payments'],
            'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
        ],
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/activity', [
        [
            'methods' => WP_REST_Server::READABLE,
            'callback' => 'splitpro_list_group_audit_log',
            'permission_callback' => 'splitpro_require_group_member',
        ],
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/expenses/(?P<expense_id>[a-fA-F0-9-]{36})/activity', [
        [
            'methods' => WP_REST_Server::READABLE,
            'callback' => 'splitpro_list_group_audit_log',
            'permission_callback' => 'splitpro_require_group_member',
        ],
    ]);
    register_rest_route('splitpro/v1', '/groups/(?P<id>\d+)/transfer-balance', [
        [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => 'splitpro_transfer_group_balance',
            'permission_callback' => 'splitpro_require_group_member',
        ],
    ]);
}

function splitpro_require_login(): bool|WP_Error
{
    return is_user_logged_in() ? true : new WP_Error('rest_forbidden', __('Sign in required.', 'splitpro'), ['status' => 401]);
}

function splitpro_require_admin(): bool|WP_Error
{
    return current_user_can('manage_options')
        ? true
        : new WP_Error('rest_forbidden', __('Only WordPress administrators can import Splitwise data.', 'splitpro'), ['status' => 403]);
}

function splitpro_require_group_member(WP_REST_Request $request): bool|WP_Error
{
    global $wpdb;
    $personId = splitpro_current_person_id();
    if (is_wp_error($personId)) {
        return $personId;
    }
    $table = $wpdb->prefix . 'splitpro_group_members';
    $member = $wpdb->get_var($wpdb->prepare(
        "SELECT 1 FROM {$table} WHERE group_id = %d AND user_id = %d",
        (int) $request['id'],
        $personId
    ));
    return $member ? true : new WP_Error('splitpro_forbidden', __('Group membership required.', 'splitpro'), ['status' => 403]);
}

function splitpro_require_active_group_member(WP_REST_Request $request): bool|WP_Error
{
    $member = splitpro_require_group_member($request);
    if (is_wp_error($member)) {
        return $member;
    }
    global $wpdb;
    $groups = $wpdb->prefix . 'splitpro_groups';
    $active = $wpdb->get_var($wpdb->prepare(
        "SELECT 1 FROM {$groups} WHERE id = %d AND archived_at IS NULL",
        (int) $request['id']
    ));
    return $active ? true : new WP_Error('splitpro_group_archived', __('Archived groups are read-only.', 'splitpro'), ['status' => 409]);
}

function splitpro_require_group_manager(WP_REST_Request $request): bool|WP_Error
{
    global $wpdb;
    $personId = splitpro_current_person_id();
    if (is_wp_error($personId)) {
        return $personId;
    }
    $groups = $wpdb->prefix . 'splitpro_groups';
    $group = $wpdb->get_row($wpdb->prepare("SELECT created_by FROM {$groups} WHERE id = %d", (int) $request['id']), ARRAY_A);
    if (!$group) {
        return new WP_Error('splitpro_group_not_found', __('Group not found.', 'splitpro'), ['status' => 404]);
    }
    $creatorId = (int) $group['created_by'];
    if ((int) $creatorId === $personId || current_user_can('manage_options')) {
        return true;
    }
    return new WP_Error('splitpro_forbidden', __('Only the group creator or a WordPress administrator can manage the group.', 'splitpro'), ['status' => 403]);
}

function splitpro_require_active_group_manager(WP_REST_Request $request): bool|WP_Error
{
    $manager = splitpro_require_group_manager($request);
    if (is_wp_error($manager)) {
        return $manager;
    }
    global $wpdb;
    $groups = $wpdb->prefix . 'splitpro_groups';
    $active = $wpdb->get_var($wpdb->prepare(
        "SELECT 1 FROM {$groups} WHERE id = %d AND archived_at IS NULL",
        (int) $request['id']
    ));
    return $active ? true : new WP_Error('splitpro_group_archived', __('Archived groups are read-only.', 'splitpro'), ['status' => 409]);
}

function splitpro_require_expense_writer(WP_REST_Request $request): bool|WP_Error
{
    global $wpdb;
    $member = splitpro_require_active_group_member($request);
    if (is_wp_error($member)) {
        return $member;
    }
    $personId = splitpro_current_person_id();
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $expenseId = (string) $request['expense_id'];
    $expense = $wpdb->get_row($wpdb->prepare(
        "SELECT added_by FROM {$expenses} WHERE id = %s AND group_id = %d AND deleted_at IS NULL",
        $expenseId,
        (int) $request['id']
    ), ARRAY_A);
    if (!$expense) {
        return new WP_Error('splitpro_expense_not_found', __('Expense not found.', 'splitpro'), ['status' => 404]);
    }
    $participants = $wpdb->prefix . 'splitpro_expense_participants';
    $isParticipant = $wpdb->get_var($wpdb->prepare(
        "SELECT 1 FROM {$participants} WHERE expense_id = %s AND user_id = %d",
        $expenseId,
        $personId
    ));
    return (int) $expense['added_by'] === $personId || $isParticipant
        ? true
        : new WP_Error('splitpro_forbidden', __('Only an expense participant can edit or delete it.', 'splitpro'), ['status' => 403]);
}

function splitpro_current_person_id(): int|WP_Error
{
    return splitpro_person_id_for_wordpress_user(wp_get_current_user());
}

function splitpro_person_id_for_wordpress_user(WP_User $wpUser): int|WP_Error
{
    return $wpUser->ID > 0
        ? $wpUser->ID
        : new WP_Error('splitpro_user_invalid', __('WordPress user is invalid.', 'splitpro'), ['status' => 400]);
}

function splitpro_list_known_members(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $actor = splitpro_current_person_id();
    if (is_wp_error($actor)) {
        return $actor;
    }
    $members = $wpdb->prefix . 'splitpro_group_members';
    $imported = $wpdb->prefix . 'splitpro_imported_people';
    $search = '%' . $wpdb->esc_like(mb_substr(trim((string) $request['search']), 0, 100)) . '%';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT known.id, known.display_name FROM (" .
        "SELECT DISTINCT peer.user_id AS id, COALESCE(NULLIF(TRIM((" .
        "SELECT um.meta_value FROM {$wpdb->usermeta} um WHERE um.user_id = u.ID AND um.meta_key = 'nickname' ORDER BY um.umeta_id LIMIT 1" .
        ")), ''), NULLIF(u.display_name, ''), u.user_login, i.display_name) AS display_name " .
        "FROM {$members} mine INNER JOIN {$members} peer ON peer.group_id = mine.group_id " .
        "LEFT JOIN {$wpdb->users} u ON u.ID = peer.user_id LEFT JOIN {$imported} i ON i.id = peer.user_id " .
        "WHERE mine.user_id = %d AND peer.user_id <> %d AND NOT EXISTS (" .
        "SELECT 1 FROM {$members} existing WHERE existing.group_id = %d AND existing.user_id = peer.user_id" .
        ")) known WHERE CONVERT(known.display_name USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE %s " .
        "ORDER BY CONVERT(known.display_name USING utf8mb4) COLLATE utf8mb4_unicode_ci, known.id",
        $actor,
        $actor,
        (int) $request['id'],
        $search
    ), ARRAY_A);
    if (!is_array($rows)) {
        return new WP_Error('splitpro_known_members_failed', __('Could not load known members.', 'splitpro'), ['status' => 500]);
    }
    return array_map(static fn (array $row): array => [
        'id' => (int) $row['id'],
        'display_name' => (string) $row['display_name'],
    ], $rows);
}

function splitpro_add_group_member(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $members = $wpdb->prefix . 'splitpro_group_members';
    $knownId = (int) $request->get_param('known_user_id');
    if (($knownId < 1 || $request->get_param('create_account')) && !current_user_can('create_users')) {
        return new WP_Error('splitpro_member_invite_forbidden', __('Du darfst nur bekannte Mitglieder hinzufügen.', 'splitpro'), ['status' => 403]);
    }
    $createdAccount = false;
    if ($knownId > 0) {
        $actor = splitpro_current_person_id();
        if (is_wp_error($actor)) {
            return $actor;
        }
        $known = $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$members} mine INNER JOIN {$members} peer ON mine.group_id = peer.group_id WHERE mine.user_id = %d AND peer.user_id = %d LIMIT 1",
            $actor,
            $knownId
        ));
        if (!$known || $actor === $knownId) {
            return new WP_Error('splitpro_unknown_member', __('This person is not a known member.', 'splitpro'), ['status' => 404]);
        }
        $personId = $knownId;
        $wpUser = get_userdata($personId);
        $memberName = $wpUser
            ? splitpro_wordpress_name($personId, trim((string) $wpUser->display_name) ?: (string) $wpUser->user_login)
            : $wpdb->get_var($wpdb->prepare("SELECT display_name FROM {$wpdb->prefix}splitpro_imported_people WHERE id = %d", $personId));
        if (null === $memberName) {
            return new WP_Error('splitpro_unknown_member', __('This person is not a known member.', 'splitpro'), ['status' => 404]);
        }
    } else {
        $wpUserId = (int) $request->get_param('wordpress_user_id');
        $wpUserEmail = sanitize_email((string) $request->get_param('wordpress_user_email'));
        if ($wpUserId < 1 && '' === $wpUserEmail) {
            return new WP_Error('splitpro_user_required', __('Provide a WordPress user ID or email address.', 'splitpro'), ['status' => 400]);
        }
        $wpUser = $wpUserId > 0 ? get_user_by('id', $wpUserId) : get_user_by('email', $wpUserEmail);
        if (!$wpUser instanceof WP_User) {
            if ($wpUserId > 0 || !$request->get_param('create_account') || !is_email($wpUserEmail)) {
                return new WP_Error('splitpro_user_not_found', __('WordPress user not found.', 'splitpro'), ['status' => 404]);
            }
            $localPart = (string) strtok($wpUserEmail, '@');
            $baseLogin = sanitize_user(substr($localPart, 0, 40), true);
            if ('' === $baseLogin) {
                $baseLogin = 'splitpro_user';
            }
            $displayName = mb_substr(trim((string) $request['display_name']), 0, 100);
            $wpUserId = wp_insert_user([
                'user_login' => $baseLogin . '_' . strtolower(wp_generate_password(8, false, false)),
                'user_pass' => wp_generate_password(64, true, true),
                'user_email' => $wpUserEmail,
                'role' => 'subscriber',
                ...('' === $displayName ? [] : ['display_name' => $displayName, 'nickname' => $displayName]),
            ]);
            if (is_wp_error($wpUserId)) {
                return new WP_Error('splitpro_user_create_failed', __('Could not create a Subscriber account for this email.', 'splitpro'), ['status' => 400]);
            }
            $wpUser = get_user_by('id', (int) $wpUserId);
            $createdAccount = true;
            if (!$wpUser instanceof WP_User) {
                splitpro_delete_created_group_member_user((int) $wpUserId);
                return new WP_Error('splitpro_user_create_failed', __('Could not read the new WordPress account.', 'splitpro'), ['status' => 500]);
            }
        }
        if (!is_user_member_of_blog($wpUser->ID)) {
            return new WP_Error('splitpro_user_not_found', __('WordPress user not found.', 'splitpro'), ['status' => 404]);
        }
        $personId = splitpro_person_id_for_wordpress_user($wpUser);
        if (is_wp_error($personId)) {
            return $personId;
        }
        $memberName = splitpro_wordpress_name($wpUser->ID, trim((string) $wpUser->display_name) ?: (string) $wpUser->user_login);
    }
    $groups = $wpdb->prefix . 'splitpro_groups';
    $groupId = (int) $request['id'];
    $wpdb->query('START TRANSACTION');
    $group = $wpdb->get_row($wpdb->prepare(
        "SELECT name, archived_at FROM {$groups} WHERE id = %d FOR UPDATE",
        $groupId
    ), ARRAY_A);
    if (!$group) {
        $wpdb->query('ROLLBACK');
        if ($createdAccount) {
            splitpro_delete_created_group_member_user($personId);
        }
        return new WP_Error('splitpro_group_not_found', __('Group not found.', 'splitpro'), ['status' => 404]);
    }
    if (null !== $group['archived_at']) {
        $wpdb->query('ROLLBACK');
        if ($createdAccount) {
            splitpro_delete_created_group_member_user($personId);
        }
        return new WP_Error('splitpro_group_archived', __('Archived groups cannot change membership.', 'splitpro'), ['status' => 409]);
    }
    $joined = $wpdb->insert($members, [
        'group_id' => $groupId,
        'user_id' => $personId,
        'joined_at' => current_time('mysql', true),
    ]);
    if (false === $joined) {
        $wpdb->query('ROLLBACK');
        if ($createdAccount) {
            splitpro_delete_created_group_member_user($personId);
        }
        return new WP_Error('splitpro_member_add_failed', __('Could not add group member; they may already belong to this group.', 'splitpro'), ['status' => 409]);
    }
    if (!splitpro_audit_record(
        $groupId,
        null,
        'member_added',
        sprintf(__('Mitglied hinzugefügt: %s', 'splitpro'), $memberName),
        ['user_id' => $personId, 'member_name' => $memberName]
    )) {
        $wpdb->query('ROLLBACK');
        if ($createdAccount) {
            splitpro_delete_created_group_member_user($personId);
        }
        return new WP_Error('splitpro_audit_log_write_failed', __('Could not record this member change.', 'splitpro'), ['status' => 500]);
    }
    $wpdb->delete($wpdb->prefix . 'splitpro_group_default_splits', ['group_id' => $groupId], ['%d']);
    $wpdb->query('COMMIT');
    return ['group_id' => $groupId, 'user_id' => $personId, 'created_account' => $createdAccount];
}

function splitpro_delete_created_group_member_user(int $userId): void
{
    if (!function_exists('wp_delete_user')) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
    }
    wp_delete_user($userId);
}

function splitpro_list_group_members(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $members = $wpdb->prefix . 'splitpro_group_members';
    $users = $wpdb->users;
    $imported = $wpdb->prefix . 'splitpro_imported_people';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT m.user_id AS id, COALESCE(u.display_name, i.display_name, CONCAT('Imported participant ', m.user_id)) AS display_name, " .
        "u.ID AS wordpress_user_id FROM {$members} m " .
        "LEFT JOIN {$users} u ON u.ID = m.user_id " .
        "LEFT JOIN {$imported} i ON i.id = m.user_id " .
        "WHERE m.group_id = %d ORDER BY display_name, m.user_id",
        (int) $request['id']
    ), ARRAY_A);
    $group = $wpdb->get_row($wpdb->prepare(
        "SELECT created_by, archived_at FROM {$wpdb->prefix}splitpro_groups WHERE id = %d",
        (int) $request['id']
    ), ARRAY_A);
    if (!$group || !is_array($rows)) {
        return new WP_Error('splitpro_members_load_failed', __('Group members could not be loaded.', 'splitpro'), ['status' => 500]);
    }
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $participants = $wpdb->prefix . 'splitpro_expense_participants';
    $groupId = (int) $request['id'];
    $openMemberIds = $wpdb->get_col($wpdb->prepare(
        "SELECT user_id FROM (
            SELECT p.user_id, e.currency, p.amount FROM {$expenses} e
            JOIN {$participants} p ON p.expense_id = e.id
            WHERE e.group_id = %d AND e.deleted_at IS NULL AND p.user_id <> e.paid_by
            UNION ALL
            SELECT e.paid_by, e.currency, -p.amount FROM {$expenses} e
            JOIN {$participants} p ON p.expense_id = e.id
            WHERE e.group_id = %d AND e.deleted_at IS NULL AND p.user_id <> e.paid_by
        ) directed GROUP BY user_id, currency HAVING SUM(amount) <> 0",
        $groupId,
        $groupId
    ));
    if ($wpdb->last_error) {
        return new WP_Error('splitpro_member_balance_check_failed', __('Could not check member balances.', 'splitpro'), ['status' => 500]);
    }
    $openMembers = array_fill_keys($openMemberIds, true);
    update_meta_cache('user', array_filter(array_column($rows, 'wordpress_user_id')));
    $result = [];
    foreach ($rows as $row) {
        $memberId = (int) $row['id'];
        $result[] = [
            'id' => $memberId,
            'display_name' => $row['wordpress_user_id'] ? splitpro_wordpress_name($memberId, $row['display_name']) : $row['display_name'],
            'avatar_url' => $row['wordpress_user_id'] ? get_avatar_url($memberId, ['size' => 80]) : null,
            'can_remove' => null === $group['archived_at']
                && (int) $group['created_by'] !== $memberId
                && !isset($openMembers[$memberId]),
        ];
    }
    usort($result, static fn (array $a, array $b): int => strnatcasecmp($a['display_name'], $b['display_name']) ?: ($a['id'] <=> $b['id']));
    return $result;
}

function splitpro_remove_group_member(WP_REST_Request $request): array|WP_Error
{
    return splitpro_remove_group_member_by_id((int) $request['id'], (int) $request['user_id']);
}

function splitpro_leave_group(WP_REST_Request $request): array|WP_Error
{
    $personId = splitpro_current_person_id();
    return is_wp_error($personId)
        ? $personId
        : splitpro_remove_group_member_by_id((int) $request['id'], $personId);
}

function splitpro_remove_group_member_by_id(int $groupId, int $userId): array|WP_Error
{
    global $wpdb;
    $groups = $wpdb->prefix . 'splitpro_groups';
    $members = $wpdb->prefix . 'splitpro_group_members';
    $wpdb->query('START TRANSACTION');
    $group = $wpdb->get_row($wpdb->prepare("SELECT name, created_by, archived_at FROM {$groups} WHERE id = %d FOR UPDATE", $groupId), ARRAY_A);
    if (!$group) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_group_not_found', __('Group not found.', 'splitpro'), ['status' => 404]);
    }
    if (null !== $group['archived_at']) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_group_archived', __('Archived groups cannot change membership.', 'splitpro'), ['status' => 409]);
    }
    if ((int) $group['created_by'] === $userId) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_creator_cannot_leave', __('The group creator cannot leave; archive the group instead.', 'splitpro'), ['status' => 409]);
    }
    $member = $wpdb->get_var($wpdb->prepare(
        "SELECT 1 FROM {$members} WHERE group_id = %d AND user_id = %d",
        $groupId,
        $userId
    ));
    if (!$member) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_member_not_found', __('Group member not found.', 'splitpro'), ['status' => 404]);
    }
    $wpUser = get_userdata($userId);
    $memberName = $wpUser
        ? splitpro_wordpress_name($userId, trim((string) $wpUser->display_name) ?: (string) $wpUser->user_login)
        : ((string) $wpdb->get_var($wpdb->prepare("SELECT display_name FROM {$wpdb->prefix}splitpro_imported_people WHERE id = %d", $userId)) ?: "Mitglied {$userId}");
    $openBalances = splitpro_get_nonzero_member_balances($groupId, $userId);
    if (is_wp_error($openBalances)) {
        $wpdb->query('ROLLBACK');
        return $openBalances;
    }
    if ($openBalances) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_member_has_balance', __('Settle this member’s balances before removing them.', 'splitpro'), [
            'status' => 409,
            'balances' => $openBalances,
        ]);
    }
    $removed = $wpdb->delete($members, ['group_id' => $groupId, 'user_id' => $userId], ['%d', '%d']);
    if (false === $removed) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_member_remove_failed', __('Could not remove group member.', 'splitpro'), ['status' => 500]);
    }
    if (!splitpro_audit_record(
        $groupId,
        null,
        'member_removed',
        sprintf(__('Mitglied entfernt: %s', 'splitpro'), $memberName),
        ['user_id' => $userId, 'member_name' => $memberName]
    )) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_audit_log_write_failed', __('Could not record this member change.', 'splitpro'), ['status' => 500]);
    }
    $wpdb->delete($wpdb->prefix . 'splitpro_group_default_splits', ['group_id' => $groupId], ['%d']);
    $wpdb->query('COMMIT');
    return ['group_id' => $groupId, 'user_id' => $userId, 'removed' => true];
}

function splitpro_get_nonzero_member_balances(int $groupId, int $userId): array|WP_Error
{
    global $wpdb;
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $participants = $wpdb->prefix . 'splitpro_expense_participants';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT e.currency, SUM(CASE " .
        "WHEN p.user_id < e.paid_by THEN CASE WHEN p.user_id = %d THEN p.amount ELSE -p.amount END " .
        "ELSE CASE WHEN e.paid_by = %d THEN -p.amount ELSE p.amount END END) AS amount " .
        "FROM {$participants} p INNER JOIN {$expenses} e ON e.id = p.expense_id " .
        "WHERE e.group_id = %d AND e.deleted_at IS NULL AND p.user_id <> e.paid_by " .
        "AND (p.user_id = %d OR e.paid_by = %d) GROUP BY e.currency " .
        "HAVING SUM(CASE WHEN p.user_id < e.paid_by THEN CASE WHEN p.user_id = %d THEN p.amount ELSE -p.amount END " .
        "ELSE CASE WHEN e.paid_by = %d THEN -p.amount ELSE p.amount END END) <> 0",
        $userId,
        $userId,
        $groupId,
        $userId,
        $userId,
        $userId,
        $userId
    ), ARRAY_A);
    if (!is_array($rows)) {
        return new WP_Error('splitpro_member_balance_check_failed', __('Could not check member balances.', 'splitpro'), ['status' => 500]);
    }
    return $rows;
}

function splitpro_is_fallback_group_name(string $name): bool
{
    return 'Ausgabe ohne Gruppe' === trim($name);
}

function splitpro_list_groups(): array|WP_Error
{
    global $wpdb;
    $personId = splitpro_current_person_id();
    if (is_wp_error($personId)) {
        return $personId;
    }
    $groups = $wpdb->prefix . 'splitpro_groups';
    $members = $wpdb->prefix . 'splitpro_group_members';
    $defaultSplits = $wpdb->prefix . 'splitpro_group_default_splits';
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT g.id, g.name, g.default_currency, g.avatar_text, g.archived_at, g.created_by, " .
        "EXISTS (SELECT 1 FROM {$expenses} e WHERE e.group_id = g.id) AS has_expenses, " .
        "d.split_type AS default_split_type, d.shares AS default_split_shares " .
        "FROM {$groups} g INNER JOIN {$members} m ON m.group_id = g.id " .
        "LEFT JOIN {$defaultSplits} d ON d.group_id = g.id WHERE m.user_id = %d ORDER BY g.id",
        $personId
    ), ARRAY_A);
    $lastExpenseGroupId = (int) get_user_meta(get_current_user_id(), 'splitpro_last_expense_group_id', true);
    return array_map(static function (array $row) use ($personId, $lastExpenseGroupId): array {
        $isFallback = splitpro_is_fallback_group_name((string) $row['name']);
        $shares = null === $row['default_split_shares'] ? null : json_decode((string) $row['default_split_shares'], true);
        return [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'default_currency' => $isFallback ? null : (string) ($row['default_currency'] ?: 'EUR'),
            'avatar_text' => $isFallback ? null : $row['avatar_text'],
            'archived_at' => $isFallback ? null : $row['archived_at'],
            'is_fallback' => $isFallback,
            'has_expenses' => (bool) $row['has_expenses'],
            'is_last_expense_group' => $lastExpenseGroupId === (int) $row['id'],
            'can_manage' => (int) $row['created_by'] === $personId || current_user_can('manage_options'),
            'default_split' => !$isFallback && is_array($shares) && is_string($row['default_split_type'])
                ? ['split_type' => $row['default_split_type'], 'shares' => $shares]
                : null,
        ];
    }, is_array($rows) ? $rows : []);
}

function splitpro_get_my_group_balances(): array|WP_Error
{
    global $wpdb;
    $personId = splitpro_current_person_id();
    if (is_wp_error($personId)) {
        return $personId;
    }
    $participants = $wpdb->prefix . 'splitpro_expense_participants';
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $members = $wpdb->prefix . 'splitpro_group_members';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT e.group_id, e.currency, SUM(p.amount) AS amount " .
        "FROM {$participants} p " .
        "INNER JOIN {$expenses} e ON e.id = p.expense_id " .
        "INNER JOIN {$members} gm ON gm.group_id = e.group_id AND gm.user_id = %d " .
        "WHERE p.user_id = %d AND e.group_id IS NOT NULL AND e.deleted_at IS NULL " .
        "GROUP BY e.group_id, e.currency HAVING SUM(p.amount) <> 0 " .
        "ORDER BY e.group_id, e.currency",
        $personId,
        $personId
    ), ARRAY_A);
    if (!is_array($rows)) {
        return new WP_Error('splitpro_my_group_balances_failed', __('Could not load your group balances.', 'splitpro'), ['status' => 500]);
    }
    return array_map(static fn (array $row): array => [
        'group_id' => (int) $row['group_id'],
        'currency' => (string) $row['currency'],
        'amount' => (string) $row['amount'],
    ], $rows);
}

function splitpro_create_group(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $name = trim((string) $request->get_param('name'));
    $currency = strtoupper(trim((string) $request->get_param('default_currency')));
    if ('' === $name || strlen($name) > 191 || ('' !== $currency && !preg_match('/^[A-Z]{3}$/', $currency))) {
        return new WP_Error('splitpro_invalid_group', __('Group name or currency is invalid.', 'splitpro'), ['status' => 400]);
    }
    if (splitpro_is_fallback_group_name($name)) {
        return new WP_Error('splitpro_reserved_group_name', __('This name is reserved for the individual expense fallback.', 'splitpro'), ['status' => 400]);
    }
    if ('' === $currency) {
        $currency = 'EUR';
    }
    $personId = splitpro_current_person_id();
    if (is_wp_error($personId)) {
        return $personId;
    }
    $groups = $wpdb->prefix . 'splitpro_groups';
    $members = $wpdb->prefix . 'splitpro_group_members';
    $now = current_time('mysql', true);
    $wpdb->query('START TRANSACTION');
    $created = $wpdb->insert($groups, [
        'name' => $name,
        'default_currency' => $currency,
        'created_by' => $personId,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    if (false === $created) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_group_create_failed', __('Could not create group.', 'splitpro'), ['status' => 500]);
    }
    $groupId = (int) $wpdb->insert_id;
    $joined = $wpdb->insert($members, ['group_id' => $groupId, 'user_id' => $personId, 'joined_at' => $now]);
    if (false === $joined) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_group_member_create_failed', __('Could not add group creator.', 'splitpro'), ['status' => 500]);
    }
    if (!splitpro_audit_record($groupId, null, 'group_created', sprintf(__('Gruppe erstellt: %s', 'splitpro'), $name), ['name' => $name, 'currency' => $currency], null, $personId)) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_audit_log_write_failed', __('Could not record group creation.', 'splitpro'), ['status' => 500]);
    }
    $wpdb->query('COMMIT');
    return [
        'id' => $groupId,
        'name' => $name,
        'default_currency' => $currency,
        'archived_at' => null,
        'can_manage' => true,
        'avatar_text' => null,
        'default_split' => null,
        'is_fallback' => false,
    ];
}

function splitpro_update_group(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $updates = [];
    if ($request->has_param('name')) {
        $name = trim((string) $request->get_param('name'));
        if ('' === $name || strlen($name) > 191) {
            return new WP_Error('splitpro_invalid_group', __('Group name is invalid.', 'splitpro'), ['status' => 400]);
        }
        $updates['name'] = $name;
    }
    if ($request->has_param('default_currency')) {
        $currency = strtoupper(trim((string) $request->get_param('default_currency')));
        if ('' !== $currency && !preg_match('/^[A-Z]{3}$/', $currency)) {
            return new WP_Error('splitpro_invalid_group', __('Default currency is invalid.', 'splitpro'), ['status' => 400]);
        }
        $updates['default_currency'] = '' === $currency ? 'EUR' : $currency;
    }
    if ($request->has_param('avatar_text')) {
        $avatarText = mb_strtoupper(trim((string) $request->get_param('avatar_text')), 'UTF-8');
        if ('' !== $avatarText && !preg_match('/^\p{L}{1,3}$/uD', $avatarText)) {
            return new WP_Error('splitpro_invalid_group_avatar', __('Das Gruppenkürzel darf aus bis zu drei Buchstaben bestehen.', 'splitpro'), ['status' => 400]);
        }
        $updates['avatar_text'] = '' === $avatarText ? null : $avatarText;
    }
    if (!$updates) {
        return new WP_Error('splitpro_empty_group_update', __('Gib einen Gruppennamen, eine Währung oder ein Kürzel an.', 'splitpro'), ['status' => 400]);
    }
    $groups = $wpdb->prefix . 'splitpro_groups';
    $groupId = (int) $request['id'];
    $wpdb->query('START TRANSACTION');
    $group = $wpdb->get_row($wpdb->prepare(
        "SELECT name, default_currency, avatar_text, archived_at FROM {$groups} WHERE id = %d FOR UPDATE",
        $groupId
    ), ARRAY_A);
    if (!$group || null !== $group['archived_at']) {
        $wpdb->query('ROLLBACK');
        return new WP_Error(
            !$group ? 'splitpro_group_not_found' : 'splitpro_group_archived',
            !$group ? __('Group not found.', 'splitpro') : __('Archived groups are read-only.', 'splitpro'),
            ['status' => !$group ? 404 : 409]
        );
    }
    if (splitpro_is_fallback_group_name((string) $group['name'])) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_fallback_group_locked', __('The individual expense fallback has no group settings.', 'splitpro'), ['status' => 409]);
    }
    if (isset($updates['name']) && splitpro_is_fallback_group_name((string) $updates['name'])) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_reserved_group_name', __('This name is reserved for the individual expense fallback.', 'splitpro'), ['status' => 400]);
    }
    $updates['updated_at'] = current_time('mysql', true);
    $updated = $wpdb->update($groups, $updates, ['id' => $groupId]);
    if (false === $updated) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_group_update_failed', __('Could not update group.', 'splitpro'), ['status' => 500]);
    }
    $result = $wpdb->get_row($wpdb->prepare(
        "SELECT id, name, default_currency, avatar_text, archived_at FROM {$groups} WHERE id = %d",
        $groupId
    ), ARRAY_A);
    if (!$result || !splitpro_audit_record(
        $groupId,
        null,
        'group_updated',
        sprintf(__('Gruppe bearbeitet: %s', 'splitpro'), (string) $result['name']),
        ['before' => ['name' => (string) $group['name'], 'currency' => (string) ($group['default_currency'] ?: 'EUR'), 'avatar_text' => $group['avatar_text']], 'after' => ['name' => (string) $result['name'], 'currency' => (string) ($result['default_currency'] ?: 'EUR'), 'avatar_text' => $result['avatar_text']]]
    )) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_audit_log_write_failed', __('Could not record group changes.', 'splitpro'), ['status' => 500]);
    }
    $wpdb->query('COMMIT');
    return $result;
}

function splitpro_archive_group(WP_REST_Request $request): array|WP_Error
{
    return splitpro_set_group_archived((int) $request['id'], true);
}

function splitpro_restore_group(WP_REST_Request $request): array|WP_Error
{
    return splitpro_set_group_archived((int) $request['id'], false);
}

function splitpro_set_group_archived(int $groupId, bool $archived): array|WP_Error
{
    global $wpdb;
    $groups = $wpdb->prefix . 'splitpro_groups';
    $groupName = $wpdb->get_var($wpdb->prepare("SELECT name FROM {$groups} WHERE id = %d", $groupId));
    if (null === $groupName) {
        return new WP_Error('splitpro_group_not_found', __('Group not found.', 'splitpro'), ['status' => 404]);
    }
    if (splitpro_is_fallback_group_name((string) $groupName)) {
        return new WP_Error('splitpro_fallback_group_locked', __('The individual expense fallback cannot be archived.', 'splitpro'), ['status' => 409]);
    }
    if ($archived) {
        $balances = splitpro_get_group_balance_rows($groupId);
        if (is_wp_error($balances)) {
            return $balances;
        }
        if ($balances) {
            return new WP_Error('splitpro_group_has_open_balances', __('Settle all group balances before archiving this group.', 'splitpro'), ['status' => 409]);
        }
    }
    $updated = $wpdb->update($groups, [
        'archived_at' => $archived ? current_time('mysql', true) : null,
        'updated_at' => current_time('mysql', true),
    ], ['id' => $groupId]);
    if (false === $updated) {
        return new WP_Error('splitpro_group_archive_failed', __('Could not update group archive status.', 'splitpro'), ['status' => 500]);
    }
    if (0 === $updated) {
        $exists = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$groups} WHERE id = %d", $groupId));
        if (!$exists) {
            return new WP_Error('splitpro_group_not_found', __('Group not found.', 'splitpro'), ['status' => 404]);
        }
    }
    if (!splitpro_audit_record(
        $groupId,
        null,
        $archived ? 'group_archived' : 'group_restored',
        $archived
            ? sprintf(__('Gruppe archiviert: %s', 'splitpro'), (string) $groupName)
            : sprintf(__('Gruppe wiederhergestellt: %s', 'splitpro'), (string) $groupName),
        ['archived' => $archived]
    )) {
        return new WP_Error('splitpro_audit_log_write_failed', __('Could not record the group status change.', 'splitpro'), ['status' => 500]);
    }
    return ['id' => $groupId, 'archived' => $archived];
}

function splitpro_validate_group_default_split(int $groupId, array $input): array|WP_Error
{
    $splitType = strtoupper((string) ($input['split_type'] ?? ''));
    if (!in_array($splitType, ['EQUAL', 'PERCENTAGE', 'SHARE'], true)) {
        return new WP_Error('splitpro_default_split_type_invalid', __('Use equal, percentage, or share defaults.', 'splitpro'), ['status' => 400]);
    }
    $shares = $input['shares'] ?? null;
    if (!is_array($shares) || !$shares) {
        return new WP_Error('splitpro_default_split_shares_invalid', __('A default value is required for every group member.', 'splitpro'), ['status' => 400]);
    }
    global $wpdb;
    $members = $wpdb->get_col($wpdb->prepare(
        "SELECT user_id FROM {$wpdb->prefix}splitpro_group_members WHERE group_id = %d ORDER BY user_id",
        $groupId
    ));
    $memberIds = array_map('intval', is_array($members) ? $members : []);
    $shareIds = array_map('intval', array_keys($shares));
    sort($shareIds);
    if ($memberIds !== $shareIds) {
        return new WP_Error('splitpro_default_split_members_invalid', __('Default shares must match current group members.', 'splitpro'), ['status' => 400]);
    }
    $normalized = [];
    $total = 0;
    foreach ($memberIds as $memberId) {
        $raw = $shares[(string) $memberId] ?? $shares[$memberId] ?? null;
        if (!is_string($raw) && !is_int($raw)) {
            return new WP_Error('splitpro_default_split_shares_invalid', __('Default shares must be non-negative integers.', 'splitpro'), ['status' => 400]);
        }
        $value = (string) $raw;
        if (!preg_match('/^\d{1,10}$/', $value)) {
            return new WP_Error('splitpro_default_split_shares_invalid', __('Default shares must be non-negative integers.', 'splitpro'), ['status' => 400]);
        }
        $integer = (int) $value;
        if ('EQUAL' === $splitType && $integer > 1) {
            return new WP_Error('splitpro_default_split_shares_invalid', __('Equal shares must be 0 or 1.', 'splitpro'), ['status' => 400]);
        }
        if ('PERCENTAGE' === $splitType && $integer > 10000) {
            return new WP_Error('splitpro_default_split_shares_invalid', __('Percentage shares cannot exceed 100%.', 'splitpro'), ['status' => 400]);
        }
        $normalized[(string) $memberId] = (string) $integer;
        $total += $integer;
    }
    if (('EQUAL' === $splitType && 0 === $total)
        || ('PERCENTAGE' === $splitType && 10000 !== $total)
        || ('SHARE' === $splitType && 0 === $total)) {
        return new WP_Error('splitpro_default_split_total_invalid', __('Default shares must include at least one member and percentages must total 100%.', 'splitpro'), ['status' => 400]);
    }
    return ['split_type' => $splitType, 'shares' => $normalized];
}

function splitpro_update_group_default_split(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $groupId = (int) $request['id'];
    $groups = $wpdb->prefix . 'splitpro_groups';
    $table = $wpdb->prefix . 'splitpro_group_default_splits';
    $wpdb->query('START TRANSACTION');
    $group = $wpdb->get_row($wpdb->prepare("SELECT name, archived_at FROM {$groups} WHERE id = %d FOR UPDATE", $groupId), ARRAY_A);
    if (!$group || null !== $group['archived_at']) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_group_archived', __('Default split cannot be changed for an archived group.', 'splitpro'), ['status' => 409]);
    }
    if (splitpro_is_fallback_group_name((string) $group['name'])) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_fallback_group_locked', __('The individual expense fallback has no default split.', 'splitpro'), ['status' => 409]);
    }
    $previous = $wpdb->get_row($wpdb->prepare("SELECT split_type, shares FROM {$table} WHERE group_id = %d FOR UPDATE", $groupId), ARRAY_A);
    $validated = splitpro_validate_group_default_split($groupId, (array) $request->get_json_params());
    if (is_wp_error($validated)) {
        $wpdb->query('ROLLBACK');
        return $validated;
    }
    $now = current_time('mysql', true);
    $updated = $wpdb->query($wpdb->prepare(
        "INSERT INTO {$table} (group_id, split_type, shares, created_at, updated_at) VALUES (%d, %s, %s, %s, %s) " .
        'ON DUPLICATE KEY UPDATE split_type = VALUES(split_type), shares = VALUES(shares), updated_at = VALUES(updated_at)',
        $groupId,
        $validated['split_type'],
        wp_json_encode($validated['shares']),
        $now,
        $now
    ));
    if (false === $updated || !splitpro_audit_record(
        $groupId,
        null,
        'group_default_split_updated',
        __('Standardaufteilung geändert', 'splitpro'),
        [
            'before' => $previous ? ['split_type' => $previous['split_type'], 'shares' => json_decode((string) $previous['shares'], true)] : null,
            'after' => $validated,
        ],
        null,
        get_current_user_id()
    )) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_default_split_save_failed', __('Could not save and record group defaults.', 'splitpro'), ['status' => 500]);
    }
    $wpdb->query('COMMIT');
    return $validated;
}

function splitpro_clear_group_default_split(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $groupId = (int) $request['id'];
    $groupName = $wpdb->get_var($wpdb->prepare("SELECT name FROM {$wpdb->prefix}splitpro_groups WHERE id = %d", $groupId));
    if (null !== $groupName && splitpro_is_fallback_group_name((string) $groupName)) {
        return new WP_Error('splitpro_fallback_group_locked', __('The individual expense fallback has no default split.', 'splitpro'), ['status' => 409]);
    }
    $table = $wpdb->prefix . 'splitpro_group_default_splits';
    $wpdb->query('START TRANSACTION');
    $previous = $wpdb->get_row($wpdb->prepare("SELECT split_type, shares FROM {$table} WHERE group_id = %d FOR UPDATE", $groupId), ARRAY_A);
    $deleted = $wpdb->delete($table, ['group_id' => $groupId], ['%d']);
    if (false === $deleted || ($previous && !splitpro_audit_record(
        $groupId,
        null,
        'group_default_split_cleared',
        __('Standardaufteilung entfernt', 'splitpro'),
        ['before' => ['split_type' => $previous['split_type'], 'shares' => json_decode((string) $previous['shares'], true)], 'after' => null],
        null,
        get_current_user_id()
    ))) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_default_split_clear_failed', __('Could not clear group defaults.', 'splitpro'), ['status' => 500]);
    }
    $wpdb->query('COMMIT');
    return ['cleared' => true];
}

function splitpro_list_group_currencies(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $table = $wpdb->prefix . 'splitpro_expenses';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT DISTINCT currency, original_currency FROM {$table} WHERE group_id = %d AND deleted_at IS NULL",
        (int) $request['id']
    ), ARRAY_A);
    if (!is_array($rows) || $wpdb->last_error) {
        return new WP_Error('splitpro_currencies_failed', __('Could not load group currencies.', 'splitpro'), ['status' => 500]);
    }
    return array_values(array_unique(array_filter(array_merge(
        array_column($rows, 'currency'),
        array_column($rows, 'original_currency')
    ))));
}

function splitpro_list_group_expenses(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $imported = $wpdb->prefix . 'splitpro_imported_people';
    $search = trim(sanitize_text_field((string) $request->get_param('search')));
    $where = 'WHERE e.group_id = %d AND e.deleted_at IS NULL';
    $queryArgs = [(int) $request['id']];
    if ('' !== $search) {
        $where .= ' AND e.name LIKE %s';
        $queryArgs[] = '%' . $wpdb->esc_like($search) . '%';
        // A generic imported title follows the booking type shown in the UI.
        $genericMatches = [];
        if (false !== stripos('Zahlung', $search) || false !== stripos(__('Zahlung', 'splitpro'), $search)) {
            $genericMatches[] = "e.split_type = 'SETTLEMENT'";
        }
        if (false !== stripos('Ausgabe', $search) || false !== stripos(__('Ausgabe', 'splitpro'), $search)) {
            $genericMatches[] = "e.split_type <> 'SETTLEMENT'";
        }
        if ($genericMatches) {
            $where = "WHERE e.group_id = %d AND e.deleted_at IS NULL AND (e.name LIKE %s OR " .
                "(LOWER(TRIM(e.name)) = 'payment' AND (" . implode(' OR ', $genericMatches) . ")))";
        }
    }
    $where .= ' ORDER BY e.expense_date DESC, e.id DESC LIMIT 100 OFFSET %d';
    $queryArgs[] = absint($request->get_param('offset'));
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT e.id, e.name, e.category, e.split_type, e.group_id, e.paid_by, e.amount, e.currency, e.original_amount, e.original_currency, e.exchange_rate, e.exchange_rate_date, e.expense_date, e.repeat_interval, e.next_repeat, e.recurring_id, " .
        "EXISTS (SELECT 1 FROM {$wpdb->prefix}splitpro_expense_attachments a WHERE a.expense_id = e.id) AS has_receipt, " .
        "COALESCE(NULLIF(u.display_name, ''), i.display_name) AS payer_name, u.ID AS payer_wp_id, " .
        "CASE WHEN e.repeat_interval IS NOT NULL AND e.next_repeat IS NOT NULL THEN 1 " .
        "WHEN series_root.repeat_interval IS NOT NULL AND series_root.next_repeat IS NOT NULL THEN 1 ELSE 0 END AS series_active " .
        "FROM {$expenses} e LEFT JOIN {$expenses} series_root ON series_root.id = e.recurring_id " .
        "LEFT JOIN {$wpdb->users} u ON u.ID = e.paid_by LEFT JOIN {$imported} i ON i.id = e.paid_by {$where}",
        $queryArgs
    ), ARRAY_A);
    if (!is_array($rows) || !$rows) {
        return is_array($rows) ? [] : new WP_Error('splitpro_expense_list_failed', __('Could not list payments.', 'splitpro'), ['status' => 500]);
    }
    $ids = array_map(static fn (array $row): string => (string) $row['id'], $rows);
    $marks = implode(',', array_fill(0, count($ids), '%s'));
    $payerRows = $wpdb->get_results($wpdb->prepare(
        "SELECT p.expense_id, p.user_id, p.amount, u.ID AS wordpress_user_id, COALESCE(NULLIF(u.display_name, ''), i.display_name) AS display_name " .
        "FROM {$wpdb->prefix}splitpro_expense_payers p LEFT JOIN {$wpdb->users} u ON u.ID = p.user_id " .
        "LEFT JOIN {$imported} i ON i.id = p.user_id WHERE p.expense_id IN ({$marks}) ORDER BY p.expense_id, p.user_id",
        $ids
    ), ARRAY_A);
    if (!is_array($payerRows)) {
        return new WP_Error('splitpro_payer_list_failed', __('Could not list payment contributors.', 'splitpro'), ['status' => 500]);
    }
    $participantRows = $wpdb->get_results($wpdb->prepare(
        "SELECT p.expense_id, p.user_id, p.amount, u.ID AS wordpress_user_id, COALESCE(NULLIF(u.display_name, ''), i.display_name) AS display_name " .
        "FROM {$wpdb->prefix}splitpro_expense_participants p LEFT JOIN {$wpdb->users} u ON u.ID = p.user_id " .
        "LEFT JOIN {$imported} i ON i.id = p.user_id WHERE p.expense_id IN ({$marks}) ORDER BY p.expense_id, p.user_id",
        $ids
    ), ARRAY_A);
    if (!is_array($participantRows)) {
        return new WP_Error('splitpro_participant_list_failed', __('Could not list payment shares.', 'splitpro'), ['status' => 500]);
    }
    update_meta_cache('user', array_filter(array_merge(
        array_column($rows, 'payer_wp_id'),
        array_column($payerRows, 'wordpress_user_id'),
        array_column($participantRows, 'wordpress_user_id')
    )));
    $byExpense = [];
    foreach ($payerRows as $payer) {
        $byExpense[(string) $payer['expense_id']][] = [
            'user_id' => (string) $payer['user_id'],
            'amount' => (string) $payer['amount'],
            'display_name' => $payer['wordpress_user_id']
                ? splitpro_wordpress_name((int) $payer['wordpress_user_id'], (string) $payer['display_name'])
                : $payer['display_name'],
        ];
    }
    $byExpenseParticipant = [];
    foreach ($participantRows as $participant) {
        $byExpenseParticipant[(string) $participant['expense_id']][] = [
            'user_id' => (string) $participant['user_id'],
            'amount' => (string) $participant['amount'],
            'display_name' => $participant['wordpress_user_id']
                ? splitpro_wordpress_name((int) $participant['wordpress_user_id'], (string) $participant['display_name'])
                : $participant['display_name'],
        ];
    }
    foreach ($rows as &$row) {
        $row['has_receipt'] = (bool) $row['has_receipt'];
        $row['series_active'] = 1 === (int) $row['series_active'];
        $row['payers'] = $byExpense[(string) $row['id']] ?? [[
            'user_id' => (string) $row['paid_by'],
            'display_name' => $row['payer_wp_id']
                ? splitpro_wordpress_name((int) $row['payer_wp_id'], (string) $row['payer_name'])
                : $row['payer_name'],
            'amount' => (string) $row['amount'],
        ]];
        unset($row['payer_name'], $row['payer_wp_id']);
        $row['participants'] = $byExpenseParticipant[(string) $row['id']] ?? [];
    }
    unset($row);
    return $rows;
}

function splitpro_get_group_expense(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $groupId = (int) $request['id'];
    $expenseId = (string) $request['expense_id'];
    $expense = $wpdb->get_row($wpdb->prepare(
        "SELECT id, name, category, split_type, group_id, paid_by, amount, currency, original_amount, original_currency, exchange_rate, exchange_rate_date, expense_date, repeat_interval, next_repeat, recurring_id, source_system, source_id, created_at, added_by " .
        "FROM {$wpdb->prefix}splitpro_expenses WHERE id = %s AND group_id = %d AND deleted_at IS NULL",
        $expenseId,
        $groupId
    ), ARRAY_A);
    if (!$expense) {
        return new WP_Error('splitpro_expense_not_found', __('Payment not found.', 'splitpro'), ['status' => 404]);
    }
    $participants = $wpdb->get_results($wpdb->prepare(
        "SELECT user_id, amount FROM {$wpdb->prefix}splitpro_expense_participants WHERE expense_id = %s ORDER BY user_id ASC",
        $expenseId
    ), ARRAY_A);
    if (!is_array($participants)) {
        return new WP_Error('splitpro_expense_participants_failed', __('Could not load payment participants.', 'splitpro'), ['status' => 500]);
    }
    $expense['participants'] = array_map(static fn (array $participant): array => [
        'user_id' => (string) $participant['user_id'],
        'amount' => (string) $participant['amount'],
    ], $participants);
    $payers = $wpdb->get_results($wpdb->prepare(
        "SELECT user_id, amount FROM {$wpdb->prefix}splitpro_expense_payers WHERE expense_id = %s ORDER BY user_id ASC",
        $expenseId
    ), ARRAY_A);
    if (!is_array($payers)) {
        return new WP_Error('splitpro_payer_list_failed', __('Could not load payment contributors.', 'splitpro'), ['status' => 500]);
    }
    $expense['payers'] = $payers ?: [[
        'user_id' => (string) $expense['paid_by'],
        'amount' => (string) $expense['amount'],
    ]];
    $expense['mirror_payment'] = splitpro_find_mirror_payment($expense);
    unset($expense['source_system'], $expense['source_id'], $expense['created_at'], $expense['added_by']);
    return $expense;
}

function splitpro_find_mirror_payment(array $expense): ?array
{
    global $wpdb;
    $personId = splitpro_current_person_id();
    $legacy = null === $expense['source_system'] && str_starts_with($expense['name'], 'Umschuldung: ');
    if (is_wp_error($personId) || 'SETTLEMENT' !== $expense['split_type'] ||
        (!$legacy && 'balance_transfer' !== $expense['source_system']) || count($expense['participants']) !== 2) {
        return null;
    }
    $payerId = (int) $expense['paid_by'];
    $recipientId = 0;
    foreach ($expense['participants'] as $participant) {
        if ((int) $participant['user_id'] !== $payerId && (int) $participant['amount'] < 0) {
            $recipientId = (int) $participant['user_id'];
        }
    }
    if (!$recipientId) {
        return null;
    }
    $match = $legacy ? "e.source_system IS NULL AND e.name = %s AND e.added_by = %d AND e.created_at = %s" : "e.source_system = 'balance_transfer' AND e.source_id LIKE %s";
    $matchArgs = $legacy ? [$expense['name'], (int) $expense['added_by'], $expense['created_at']] : [substr($expense['source_id'], 0, 36) . ':%'];
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT e.id, e.group_id FROM {$wpdb->prefix}splitpro_expenses e " .
        "INNER JOIN {$wpdb->prefix}splitpro_group_members m ON m.group_id = e.group_id AND m.user_id = %d " .
        "INNER JOIN {$wpdb->prefix}splitpro_expense_participants p ON p.expense_id = e.id AND p.user_id = %d AND p.amount = -e.amount " .
        "WHERE e.deleted_at IS NULL AND e.group_id <> %d AND e.split_type = 'SETTLEMENT' AND e.paid_by = %d " .
        "AND e.amount = %s AND e.currency = %s AND {$match} LIMIT 2",
        $personId, $payerId, (int) $expense['group_id'], $recipientId, $expense['amount'], $expense['currency'], ...$matchArgs
    ), ARRAY_A);
    return is_array($rows) && count($rows) === 1 ? ['id' => $rows[0]['id'], 'group_id' => (int) $rows[0]['group_id']] : null;
}

function splitpro_get_group_balances(WP_REST_Request $request): array|WP_Error
{
    return splitpro_get_group_balance_rows((int) $request['id']);
}

function splitpro_recurring_series_root(int $groupId, string $expenseId): array|WP_Error
{
    global $wpdb;
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $expense = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$expenses} WHERE id = %s AND group_id = %d AND deleted_at IS NULL",
        $expenseId,
        $groupId
    ), ARRAY_A);
    if (!$expense) {
        return new WP_Error('splitpro_recurring_series_not_found', __('Recurring payment series was not found.', 'splitpro'), ['status' => 404]);
    }
    $rootId = (string) ($expense['recurring_id'] ?: $expense['id']);
    $root = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$expenses} WHERE id = %s AND group_id = %d AND deleted_at IS NULL",
        $rootId,
        $groupId
    ), ARRAY_A);
    if (!$root || empty($root['repeat_interval']) || empty($root['next_repeat'])) {
        return new WP_Error('splitpro_recurring_series_stopped', __('This recurring series has already ended.', 'splitpro'), ['status' => 409]);
    }
    return $root;
}

function splitpro_recurring_series_template(array $root): array
{
    global $wpdb;
    $template = json_decode((string) ($root['recurrence_template'] ?? ''), true);
    if (is_array($template) && isset($template['participants'], $template['payers'])) {
        $template['id'] = (string) $root['id'];
        $template['group_id'] = (int) $root['group_id'];
        $template['expense_date'] = (string) $root['expense_date'];
        $template['paid_by'] = (string) ($template['paid_by'] ?? $root['paid_by']);
        $template['participants'] = array_map(static fn (array $participant): array => [
            'user_id' => (string) $participant['user_id'],
            'amount' => (string) $participant['amount'],
        ], $template['participants']);
        $template['payers'] = array_map(static fn (array $payer): array => [
            'user_id' => (string) $payer['user_id'],
            'amount' => (string) $payer['amount'],
        ], $template['payers']);
        $template['recurring_id'] = null;
        $template['repeat_interval'] = (string) $root['repeat_interval'];
        $template['next_repeat'] = substr((string) $root['next_repeat'], 0, 10);
        return $template;
    }
    $template = [
        'id' => (string) $root['id'],
        'group_id' => (int) $root['group_id'],
        'expense_date' => (string) $root['expense_date'],
        'recurring_id' => null,
        'name' => (string) $root['name'],
        'category' => (string) $root['category'],
        'split_type' => (string) $root['split_type'],
        'paid_by' => (string) $root['paid_by'],
        'currency' => (string) $root['currency'],
        'amount' => (string) $root['amount'],
        'original_currency' => $root['original_currency'],
        'original_amount' => $root['original_amount'],
        'exchange_rate' => $root['exchange_rate'],
        'exchange_rate_date' => $root['exchange_rate_date'],
        'repeat_interval' => (string) $root['repeat_interval'],
        'next_repeat' => substr((string) $root['next_repeat'], 0, 10),
    ];
    $template['participants'] = $wpdb->get_results($wpdb->prepare(
        "SELECT CAST(user_id AS CHAR) AS user_id, CAST(amount AS CHAR) AS amount FROM {$wpdb->prefix}splitpro_expense_participants WHERE expense_id = %s ORDER BY user_id",
        (string) $root['id']
    ), ARRAY_A) ?: [];
    $template['payers'] = $wpdb->get_results($wpdb->prepare(
        "SELECT CAST(user_id AS CHAR) AS user_id, CAST(amount AS CHAR) AS amount FROM {$wpdb->prefix}splitpro_expense_payers WHERE expense_id = %s ORDER BY user_id",
        (string) $root['id']
    ), ARRAY_A) ?: [['user_id' => (string) $root['paid_by'], 'amount' => (string) $root['amount']]];
    return $template;
}

function splitpro_get_recurring_series(WP_REST_Request $request): array|WP_Error
{
    $root = splitpro_recurring_series_root((int) $request['id'], (string) $request['expense_id']);
    return is_wp_error($root) ? $root : splitpro_recurring_series_template($root);
}

function splitpro_update_recurring_series(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $groupId = (int) $request['id'];
    $expenseId = (string) $request['expense_id'];
    $interval = strtoupper(trim((string) $request->get_param('repeat_interval')));
    if ('' !== $interval && !in_array($interval, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)) {
        return new WP_Error('splitpro_recurrence_interval_invalid', __('Choose a valid recurrence interval.', 'splitpro'), ['status' => 400]);
    }
    $actorId = splitpro_current_person_id();
    if (is_wp_error($actorId)) {
        return $actorId;
    }
    $groups = $wpdb->prefix . 'splitpro_groups';
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    if (false === $wpdb->query('START TRANSACTION')) {
        return new WP_Error('splitpro_recurrence_transaction_failed', __('Could not safely update the recurring series.', 'splitpro'), ['status' => 500]);
    }
    $group = $wpdb->get_row($wpdb->prepare("SELECT archived_at FROM {$groups} WHERE id = %d FOR UPDATE", $groupId), ARRAY_A);
    $root = $wpdb->get_row($wpdb->prepare(
        "SELECT *, edit_lock_until > UNIX_TIMESTAMP() AS edit_lock_active FROM {$expenses} WHERE id = %s AND group_id = %d AND deleted_at IS NULL FOR UPDATE",
        $expenseId,
        $groupId
    ), ARRAY_A);
    if (!$group || null !== $group['archived_at'] || !$root || (string) ($root['recurring_id'] ?? '') !== '') {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_recurring_series_not_found', __('Only an active series can be edited in an active group.', 'splitpro'), ['status' => 409]);
    }
    $editLock = splitpro_check_expense_lock($root, $request);
    if (is_wp_error($editLock)) {
        $wpdb->query('ROLLBACK');
        return $editLock;
    }
    if ('' === $interval) {
        $updated = $wpdb->update($expenses, [
            'repeat_interval' => null,
            'next_repeat' => null,
            'recurrence_template' => null,
            'repeat_anchor_day' => null,
            'updated_by' => $actorId,
            'updated_at' => current_time('mysql', true),
        ], ['id' => $expenseId, 'group_id' => $groupId]);
        if (false === $updated || !splitpro_audit_record(
            $groupId,
            $expenseId,
            'recurrence_stopped',
            sprintf(__('Wiederholung beendet: %s', 'splitpro'), (string) $root['name']),
            ['before' => ['repeat_interval' => $root['repeat_interval'], 'next_repeat' => $root['next_repeat']], 'after' => null],
            trim((string) $request->get_param('comment')) ?: null,
            $actorId
        )) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_recurrence_stop_failed', __('Could not safely stop this recurring series.', 'splitpro'), ['status' => 500]);
        }
        if (false === $wpdb->query('COMMIT')) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_recurrence_commit_failed', __('The recurring series could not be committed.', 'splitpro'), ['status' => 500]);
        }
        return ['id' => $expenseId, 'stopped' => true, 'historical_payments_preserved' => true];
    }

    $template = $request->get_json_params();
    $name = trim(sanitize_text_field((string) ($template['name'] ?? '')));
    $currency = strtoupper(trim((string) ($template['currency'] ?? '')));
    $amountInput = $template['amount'] ?? null;
    $amount = is_int($amountInput) ? $amountInput : (is_string($amountInput) && preg_match('/^[0-9]+$/', $amountInput) ? filter_var($amountInput, FILTER_VALIDATE_INT) : false);
    $paidBy = filter_var($template['paid_by'] ?? null, FILTER_VALIDATE_INT);
    $splitType = strtoupper(trim((string) ($template['split_type'] ?? 'EQUAL')));
    $allowedTypes = ['EQUAL', 'PERCENTAGE', 'SHARE', 'EXACT', 'SETTLEMENT'];
    $participants = $template['participants'] ?? null;
    $payersInput = $template['payers'] ?? null;
    $nextRepeat = splitpro_import_splitwise_date((string) ($template['next_repeat'] ?? ''));
    if ('' === $name || strlen($name) > 191 || !preg_match('/^[A-Z]{3}$/', $currency) || false === $amount || $amount < 1 || false === $paidBy || !in_array($splitType, $allowedTypes, true) || !is_array($participants) || !is_array($payersInput) || !$payersInput || is_wp_error($nextRepeat)) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_recurring_template_invalid', __('Check the recurring payment details and next date.', 'splitpro'), ['status' => 400]);
    }
    $participantIds = [];
    $participantTotal = 0;
    foreach ($participants as $participant) {
        if (!is_array($participant) || !isset($participant['user_id'], $participant['amount'])) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_recurring_template_invalid', __('Recurring payment participants are invalid.', 'splitpro'), ['status' => 400]);
        }
        $userId = filter_var($participant['user_id'], FILTER_VALIDATE_INT);
        $share = filter_var($participant['amount'], FILTER_VALIDATE_INT);
        if (false === $userId || false === $share || in_array($userId, $participantIds, true)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_recurring_template_invalid', __('Recurring payment participants are invalid.', 'splitpro'), ['status' => 400]);
        }
        $participantIds[] = (int) $userId;
        $participantTotal += (int) $share;
    }
    if (0 !== $participantTotal || !in_array((int) $paidBy, $participantIds, true)) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_recurring_template_split_invalid', __('The recurring payment split must balance and include the payer.', 'splitpro'), ['status' => 400]);
    }
    $payerIds = [];
    $payerTotal = 0;
    $payers = [];
    foreach ($payersInput as $payer) {
        if (!is_array($payer) || !isset($payer['user_id'], $payer['amount'])) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_recurring_template_invalid', __('Recurring payment contributors are invalid.', 'splitpro'), ['status' => 400]);
        }
        $payerId = filter_var($payer['user_id'], FILTER_VALIDATE_INT);
        $payerAmount = filter_var($payer['amount'], FILTER_VALIDATE_INT);
        if (false === $payerId || false === $payerAmount || $payerAmount < 1 || $payerTotal > (int) $amount - $payerAmount || in_array($payerId, $payerIds, true)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_recurring_template_invalid', __('Recurring payment contributors are invalid.', 'splitpro'), ['status' => 400]);
        }
        $payerIds[] = (int) $payerId;
        $payerTotal += (int) $payerAmount;
        $payers[] = ['user_id' => (int) $payerId, 'amount' => (int) $payerAmount];
    }
    if ($payerTotal !== (int) $amount || !in_array((int) $paidBy, $payerIds, true) || array_diff($payerIds, $participantIds)) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_recurring_template_payers_invalid', __('Recurring payment contributors must total the payment and be participants.', 'splitpro'), ['status' => 400]);
    }
    $validShares = splitpro_validate_expense_shares($participants, $payers, (int) $amount);
    if (is_wp_error($validShares)) {
        $wpdb->query('ROLLBACK');
        return $validShares;
    }
    $memberMarks = implode(',', array_fill(0, count($participantIds), '%d'));
    $members = $wpdb->get_col($wpdb->prepare(
        "SELECT user_id FROM {$wpdb->prefix}splitpro_group_members WHERE group_id = %d AND user_id IN ({$memberMarks}) FOR UPDATE",
        array_merge([$groupId], $participantIds)
    ));
    if (!is_array($members) || count($members) !== count($participantIds)) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_recurring_template_members_invalid', __('Every recurring payment participant must belong to this group.', 'splitpro'), ['status' => 403]);
    }
    $normalizedParticipants = array_map(static fn (array $participant): array => [
        'user_id' => (int) $participant['user_id'],
        'amount' => (int) $participant['amount'],
    ], $participants);
    $newTemplate = [
        'name' => $name,
        'category' => (string) $root['category'],
        'split_type' => $splitType,
        'paid_by' => (int) $paidBy,
        'currency' => $currency,
        'amount' => (int) $amount,
        'original_currency' => null,
        'original_amount' => null,
        'exchange_rate' => null,
        'exchange_rate_date' => null,
        'participants' => $normalizedParticipants,
        'payers' => $payers,
    ];
    $oldTemplate = splitpro_recurring_series_template($root);
    $encoded = wp_json_encode($newTemplate, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($encoded)) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_recurring_template_encode_failed', __('Could not save this recurring template.', 'splitpro'), ['status' => 500]);
    }
    $updated = $wpdb->update($expenses, [
        'repeat_interval' => $interval,
        'next_repeat' => $nextRepeat,
        'repeat_anchor_day' => $interval === $root['repeat_interval'] && substr($nextRepeat, 0, 10) === substr((string) $root['next_repeat'], 0, 10)
            ? $root['repeat_anchor_day']
            : splitpro_repeat_anchor((string) $root['expense_date'], $nextRepeat, $interval),
        'recurrence_template' => $encoded,
        'updated_by' => $actorId,
        'updated_at' => current_time('mysql', true),
    ], ['id' => $expenseId, 'group_id' => $groupId]);
    if (false === $updated || !splitpro_audit_record(
        $groupId,
        $expenseId,
        'recurring_series_updated',
        sprintf(__('Serie bearbeitet: %s', 'splitpro'), $name),
        ['before' => $oldTemplate, 'after' => array_merge($newTemplate, ['repeat_interval' => $interval, 'next_repeat' => $nextRepeat])],
        null,
        $actorId
    )) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_recurring_template_save_failed', __('Could not safely update this recurring series.', 'splitpro'), ['status' => 500]);
    }
    if (false === $wpdb->query('COMMIT')) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_recurrence_commit_failed', __('The recurring series could not be committed.', 'splitpro'), ['status' => 500]);
    }
    return array_merge(['id' => $expenseId, 'group_id' => $groupId, 'repeat_interval' => $interval, 'next_repeat' => $nextRepeat], $newTemplate);
}

function splitpro_get_group_balance_rows(int $groupId): array|WP_Error
{
    global $wpdb;
    $balance = file_get_contents(__DIR__ . '/balance.sql');
    if (false === $balance) {
        return new WP_Error('splitpro_balance_query_missing', __('Balance query could not be loaded.', 'splitpro'), ['status' => 500]);
    }
    $balance = str_replace('{prefix}', $wpdb->prefix, $balance);
    $balance = str_replace('WHERE p.user_id <> e.paid_by', 'WHERE e.group_id = %d AND p.user_id <> e.paid_by', $balance);
    $balance = str_replace([':from_at', ':until_at'], ['%s', '%s'], $balance);
    $query = $wpdb->prepare($balance, $groupId, '0001-01-01 00:00:00.000000', '9999-12-31 23:59:59.999999');
    $rows = $wpdb->get_results($query, ARRAY_A);
    if (!is_array($rows)) {
        return new WP_Error('splitpro_balance_query_failed', __('Group balances could not be loaded.', 'splitpro'), ['status' => 500]);
    }
    return $rows;
}

function splitpro_transfer_group_balance(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $sourceGroupId = (int) $request['id'];
    $targetGroupId = filter_var($request->get_param('target_group_id'), FILTER_VALIDATE_INT);
    if (false === $targetGroupId || $targetGroupId < 1 || $targetGroupId === $sourceGroupId) {
        return new WP_Error('splitpro_balance_transfer_target_invalid', __('Wähle eine andere Zielgruppe.', 'splitpro'), ['status' => 400]);
    }
    $personId = splitpro_current_person_id();
    if (is_wp_error($personId)) {
        return $personId;
    }
    $groups = $wpdb->prefix . 'splitpro_groups';
    $members = $wpdb->prefix . 'splitpro_group_members';
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $participants = $wpdb->prefix . 'splitpro_expense_participants';
    $payers = $wpdb->prefix . 'splitpro_expense_payers';
    $groupIds = [min($sourceGroupId, $targetGroupId), max($sourceGroupId, $targetGroupId)];

    if (false === $wpdb->query('START TRANSACTION')) {
        return new WP_Error('splitpro_balance_transfer_transaction_failed', __('Die Umschuldung konnte nicht gestartet werden.', 'splitpro'), ['status' => 500]);
    }
    $lockedGroups = $wpdb->get_results($wpdb->prepare(
        "SELECT id, name, default_currency, archived_at FROM {$groups} WHERE id IN (%d, %d) ORDER BY id FOR UPDATE",
        ...$groupIds
    ), ARRAY_A);
    if (!is_array($lockedGroups) || count($lockedGroups) !== 2) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_balance_transfer_group_missing', __('Eine der beiden Gruppen ist nicht mehr verfügbar.', 'splitpro'), ['status' => 404]);
    }
    $groupById = [];
    foreach ($lockedGroups as $group) {
        $groupById[(int) $group['id']] = $group;
    }
    $source = $groupById[$sourceGroupId];
    $target = $groupById[$targetGroupId];
    if (null !== $source['archived_at'] || null !== $target['archived_at']) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_balance_transfer_archived', __('Beide Gruppen müssen aktiv sein.', 'splitpro'), ['status' => 409]);
    }
    if (splitpro_is_fallback_group_name((string) $source['name']) || splitpro_is_fallback_group_name((string) $target['name'])) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_balance_transfer_fallback', __('Einzelzahlungen ohne Gruppe können nicht umgeschuldet werden.', 'splitpro'), ['status' => 409]);
    }
    $memberRows = $wpdb->get_col($wpdb->prepare(
        "SELECT group_id FROM {$members} WHERE user_id = %d AND group_id IN (%d, %d)",
        $personId,
        $sourceGroupId,
        $targetGroupId
    ));
    $memberGroupIds = array_map('intval', is_array($memberRows) ? $memberRows : []);
    if (!in_array($sourceGroupId, $memberGroupIds, true) || !in_array($targetGroupId, $memberGroupIds, true)) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_balance_transfer_membership', __('Du musst Mitglied beider Gruppen sein.', 'splitpro'), ['status' => 403]);
    }
    $sourceCurrency = 'EUR';

    $sourceBalances = splitpro_get_group_balance_rows($sourceGroupId);
    $targetBalances = splitpro_get_group_balance_rows($targetGroupId);
    if (is_wp_error($sourceBalances) || is_wp_error($targetBalances)) {
        $wpdb->query('ROLLBACK');
        return is_wp_error($sourceBalances) ? $sourceBalances : $targetBalances;
    }
    if (!$sourceBalances) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_balance_transfer_empty', __('Die Quellgruppe ist bereits ausgeglichen.', 'splitpro'), ['status' => 409]);
    }
    foreach ($sourceBalances as $balance) {
        if ((string) $balance['currency'] !== $sourceCurrency) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_balance_transfer_currency', __('Konvertiere die offenen Fremdwährungsbuchungen zuerst in Euro.', 'splitpro'), ['status' => 409]);
        }
    }
    $participantsToTransfer = [];
    foreach ($sourceBalances as $balance) {
        $participantsToTransfer[(string) $balance['user_id']] = true;
        $participantsToTransfer[(string) $balance['friend_id']] = true;
    }
    $targetMemberRows = $wpdb->get_col($wpdb->prepare(
        "SELECT user_id FROM {$members} WHERE group_id = %d FOR UPDATE",
        $targetGroupId
    ));
    $targetMemberIds = array_fill_keys(array_map('strval', is_array($targetMemberRows) ? $targetMemberRows : []), true);
    if (array_diff_key($participantsToTransfer, $targetMemberIds)) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_balance_transfer_people_missing', __('Alle Personen mit offenem Saldo müssen auch in der Zielgruppe sein.', 'splitpro'), ['status' => 409]);
    }

    $beforeNet = splitpro_group_balances_net_by_person(array_merge($sourceBalances, $targetBalances));
    if (is_wp_error($beforeNet)) {
        $wpdb->query('ROLLBACK');
        return $beforeNet;
    }
    $now = current_time('mysql', true);
    $transferId = wp_generate_uuid4();
    $subject = mb_substr('Umschuldung: ' . (string) $source['name'] . ' → ' . (string) $target['name'], 0, 191);
    foreach ($sourceBalances as $balance) {
        $signedAmount = (int) $balance['amount'];
        if (PHP_INT_MIN === $signedAmount) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_balance_transfer_amount', __('Ein Saldo ist zu groß für die Umschuldung.', 'splitpro'), ['status' => 409]);
        }
        $amount = abs($signedAmount);
        if (0 === $amount) {
            continue;
        }
        $userId = (int) $balance['user_id'];
        $friendId = (int) $balance['friend_id'];
        // The source settlement cancels each old debt. The target entry recreates
        // the same directed debt, leaving every person's combined net unchanged.
        $sourcePayer = $signedAmount > 0 ? $friendId : $userId;
        $sourceRecipient = $signedAmount > 0 ? $userId : $friendId;
        $targetPayer = $signedAmount > 0 ? $userId : $friendId;
        $targetDebtor = $signedAmount > 0 ? $friendId : $userId;
        foreach ([
            [$sourceGroupId, $sourcePayer, $sourceRecipient, 0],
            [$targetGroupId, $targetPayer, $targetDebtor, 1],
        ] as [$groupId, $payerId, $otherId, $leg]) {
            $expenseId = wp_generate_uuid4();
            if (false === $wpdb->insert($expenses, [
                'id' => $expenseId,
                'name' => $subject,
                'category' => 'settlement',
                'split_type' => 'SETTLEMENT',
                'source_system' => 'balance_transfer',
                'source_id' => $transferId . ':' . $leg . ':' . $expenseId,
                'group_id' => $groupId,
                'paid_by' => $payerId,
                'added_by' => $personId,
                'currency' => $sourceCurrency,
                'amount' => $amount,
                'expense_date' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ])) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('splitpro_balance_transfer_write_failed', __('Die Umschuldungsbuchungen konnten nicht erstellt werden.', 'splitpro'), ['status' => 500]);
            }
            foreach ([[$payerId, $amount], [$otherId, -$amount]] as [$participantId, $participantAmount]) {
                if (false === $wpdb->insert($participants, [
                    'expense_id' => $expenseId,
                    'user_id' => $participantId,
                    'amount' => $participantAmount,
                ])) {
                    $wpdb->query('ROLLBACK');
                    return new WP_Error('splitpro_balance_transfer_write_failed', __('Die Umschuldungsbuchungen konnten nicht erstellt werden.', 'splitpro'), ['status' => 500]);
                }
            }
            if (false === $wpdb->insert($payers, [
                'expense_id' => $expenseId,
                'user_id' => $payerId,
                'amount' => $amount,
            ])) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('splitpro_balance_transfer_write_failed', __('Die Umschuldungsbuchungen konnten nicht erstellt werden.', 'splitpro'), ['status' => 500]);
            }
        }
    }
    $sourceAfter = splitpro_get_group_balance_rows($sourceGroupId);
    $targetAfter = splitpro_get_group_balance_rows($targetGroupId);
    $afterNet = is_wp_error($sourceAfter) || is_wp_error($targetAfter)
        ? new WP_Error('splitpro_balance_transfer_verify_failed', __('Die Salden konnten nach der Umschuldung nicht geprüft werden.', 'splitpro'), ['status' => 500])
        : splitpro_group_balances_net_by_person(array_merge($sourceAfter, $targetAfter));
    if (is_wp_error($afterNet) || $sourceAfter || $beforeNet !== $afterNet) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_balance_transfer_verify_failed', __('Die Saldenprüfung ist fehlgeschlagen. Es wurden keine Änderungen gespeichert.', 'splitpro'), ['status' => 500]);
    }
    foreach ([$sourceGroupId => 'source', $targetGroupId => 'target'] as $groupId => $role) {
        if (!splitpro_audit_record(
            $groupId,
            null,
            'balance_transferred',
            __('Umschuldung', 'splitpro'),
            ['transfer_id' => $transferId, 'group_role' => $role],
            null,
            $personId,
            $now
        )) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_audit_log_write_failed', __('Die Umschuldung konnte nicht protokolliert werden.', 'splitpro'), ['status' => 500]);
        }
    }
    if (false === $wpdb->query('COMMIT')) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_balance_transfer_commit_failed', __('Die Umschuldung konnte nicht gespeichert werden.', 'splitpro'), ['status' => 500]);
    }
    return [
        'source_group_id' => $sourceGroupId,
        'target_group_id' => $targetGroupId,
        'transferred_balances' => count($sourceBalances),
        'currency' => $sourceCurrency,
        'verified' => true,
    ];
}

/** @param list<array<string, mixed>> $balances @return array<string, int>|WP_Error */
function splitpro_group_balances_net_by_person(array $balances): array|WP_Error
{
    $net = [];
    foreach ($balances as $balance) {
        $amount = (int) $balance['amount'];
        if (PHP_INT_MIN === $amount) {
            return new WP_Error('splitpro_balance_transfer_amount', __('Ein Saldo ist zu groß für die Umschuldung.', 'splitpro'), ['status' => 409]);
        }
        $currency = (string) $balance['currency'];
        $userId = $currency . ':' . (string) $balance['user_id'];
        $friendId = $currency . ':' . (string) $balance['friend_id'];
        foreach ([[$userId, $amount], [$friendId, -$amount]] as [$id, $delta]) {
            $current = $net[$id] ?? 0;
            if (($delta > 0 && $current > PHP_INT_MAX - $delta) || ($delta < 0 && $current < PHP_INT_MIN - $delta)) {
                return new WP_Error('splitpro_balance_transfer_amount', __('Ein Gesamtsaldo ist zu groß für die Umschuldung.', 'splitpro'), ['status' => 409]);
            }
            $net[$id] = $current + $delta;
        }
    }
    $net = array_filter($net, static fn (int $amount): bool => 0 !== $amount);
    // The keys include the currency prefix, so order them as strings.
    ksort($net, SORT_STRING);
    return $net;
}

function splitpro_convert_group_expenses_to_eur(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $groupId = (int) $request['id'];
    $expenseId = (string) $request['expense_id'];
    $actor = get_current_user_id();
    $rates = splitpro_get_ecb_exchange_rates();
    if (is_wp_error($rates)) {
        return $rates;
    }
    $expectedDate = $request->get_param('rate_date');
    if ($expectedDate && $expectedDate !== $rates['date']) {
        return new WP_Error('splitpro_fx_rate_changed', __('Der EZB-Kurs hat sich geändert. Lade die Seite neu und prüfe das Kursdatum.', 'splitpro'), ['status' => 409]);
    }

    $groups = $wpdb->prefix . 'splitpro_groups';
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $participants = $wpdb->prefix . 'splitpro_expense_participants';
    $payers = $wpdb->prefix . 'splitpro_expense_payers';
    $writeError = new WP_Error('splitpro_fx_save_failed', __('Die Umrechnung konnte nicht gespeichert werden.', 'splitpro'), ['status' => 500]);
    if (false === $wpdb->query('START TRANSACTION')) {
        return $writeError;
    }
    $committed = false;
    try {
        $group = $wpdb->get_row($wpdb->prepare("SELECT name, archived_at FROM {$groups} WHERE id = %d FOR UPDATE", $groupId), ARRAY_A);
        if (!$group || null !== $group['archived_at'] || splitpro_is_fallback_group_name((string) $group['name'])) {
            return new WP_Error('splitpro_fx_group_invalid', __('Die Umrechnung ist nur in aktiven Gruppen verfügbar.', 'splitpro'), ['status' => 409]);
        }
        $query = "SELECT *, edit_lock_until > UNIX_TIMESTAMP() AS edit_lock_active FROM {$expenses} WHERE group_id = %d AND deleted_at IS NULL AND currency <> 'EUR'";
        $rows = $wpdb->get_results('' === $expenseId
            ? $wpdb->prepare($query . ' ORDER BY id FOR UPDATE', $groupId)
            : $wpdb->prepare($query . ' AND id = %s FOR UPDATE', $groupId, $expenseId), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error) {
            return $writeError;
        }
        $convertedCount = 0;
        $skippedCount = 0;
        foreach ($rows as $row) {
            $editLock = splitpro_check_expense_lock($row, $request);
            if (is_wp_error($editLock)) {
                return $editLock;
            }
            if ('balance_transfer' === $row['source_system'] ||
                ('SETTLEMENT' === $row['split_type'] && str_starts_with($row['name'], 'Umschuldung: '))) {
                if ('' !== $expenseId) {
                    return new WP_Error('splitpro_fx_linked_transfer', __('Verknüpfte Umschuldungen können nicht einzeln umgerechnet werden.', 'splitpro'), ['status' => 409]);
                }
                ++$skippedCount;
                continue;
            }

            $id = $row['id'];
            $participantRows = $wpdb->get_results($wpdb->prepare("SELECT user_id, amount FROM {$participants} WHERE expense_id = %s ORDER BY user_id FOR UPDATE", $id), ARRAY_A);
            if (!is_array($participantRows) || $wpdb->last_error) {
                return $writeError;
            }
            $payerRows = $wpdb->get_results($wpdb->prepare("SELECT user_id, amount FROM {$payers} WHERE expense_id = %s ORDER BY user_id FOR UPDATE", $id), ARRAY_A);
            if (!is_array($payerRows) || $wpdb->last_error) {
                return $writeError;
            }
            $source = (string) $row['currency'];
            $conversion = splitpro_convert_expense_amounts((int) $row['amount'], $source, (int) $row['paid_by'], $participantRows, $payerRows, $rates['rates']);
            if (is_wp_error($conversion)) {
                return $conversion;
            }

            $updates = [
                'amount' => $conversion['amount'],
                'currency' => 'EUR',
                'original_amount' => $row['original_amount'] ?? $row['amount'],
                'original_currency' => $row['original_currency'] ?? $source,
                'exchange_rate' => (float) ($row['exchange_rate'] ?? 1) / (float) $rates['rates'][$source],
                'exchange_rate_date' => $rates['date'],
                'updated_at' => current_time('mysql', true),
                'updated_by' => $actor,
            ];
            if (false === $wpdb->update($expenses, $updates, ['id' => $id])) {
                return $writeError;
            }
            foreach ([$participants => $conversion['participants'], $payers => $conversion['payers']] as $table => $shares) {
                foreach ($shares as $share) {
                    if (false === $wpdb->update($table, ['amount' => $share['amount']], ['expense_id' => $id, 'user_id' => $share['user_id']])) {
                        return $writeError;
                    }
                }
            }
            if (!splitpro_audit_record(
                $groupId,
                $id,
                'payment_updated',
                sprintf(__('In Euro umgerechnet: %s', 'splitpro'), $row['name']),
                [
                    'before' => ['currency' => $source, 'amount' => $row['amount']],
                    'after' => ['currency' => 'EUR', 'amount' => $conversion['amount']],
                ],
                sprintf(__('EZB-Kurs vom %s', 'splitpro'), $rates['date']),
                $actor
            )) {
                return $writeError;
            }
            ++$convertedCount;
        }
        $committed = false !== $wpdb->query('COMMIT');
        return $committed ? ['converted' => $convertedCount, 'skipped' => $skippedCount] : $writeError;
    } finally {
        if (!$committed) {
            $wpdb->query('ROLLBACK');
        }
    }
}

/** Net balance equals paid amount minus that person's share of the bill. */
function splitpro_validate_expense_shares(array $participants, array $payers, int $amount): true|WP_Error
{
    $invalid = new WP_Error('splitpro_invalid_expense_shares', __('Gesamtbetrag passt nicht zur Aufteilung.', 'splitpro'), ['status' => 400]);
    $paid = [];
    $unfunded = $amount;
    foreach ($payers as $payer) {
        $id = is_array($payer) ? filter_var($payer['user_id'] ?? null, FILTER_VALIDATE_INT) : false;
        $contribution = is_array($payer) ? filter_var($payer['amount'] ?? null, FILTER_VALIDATE_INT) : false;
        if (false === $id || false === $contribution || $id < 1 || $contribution < 0 ||
            $contribution > $unfunded || isset($paid[$id])) {
            return $invalid;
        }
        $paid[$id] = $contribution;
        $unfunded -= $contribution;
    }

    $remaining = $amount;
    $seen = [];
    foreach ($participants as $participant) {
        $id = is_array($participant) ? filter_var($participant['user_id'] ?? null, FILTER_VALIDATE_INT) : false;
        $net = is_array($participant) ? filter_var($participant['amount'] ?? null, FILTER_VALIDATE_INT) : false;
        if (false === $id || false === $net || $id < 1 || isset($seen[$id])) {
            return $invalid;
        }
        $seen[$id] = true;
        $contribution = $paid[$id] ?? 0;
        if ($net > $contribution || $net < $contribution - $remaining) {
            return $invalid;
        }
        $remaining -= $contribution - $net;
    }
    return 0 === $unfunded && 0 === $remaining && !array_diff_key($paid, $seen) ? true : $invalid;
}

function splitpro_create_expense(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $activeGroup = splitpro_require_active_group_member($request);
    if (is_wp_error($activeGroup)) {
        return $activeGroup;
    }
    $groupId = (int) $request['id'];
    $name = trim((string) $request->get_param('name'));
    $currency = strtoupper((string) $request->get_param('currency'));
    $splitType = strtoupper((string) ($request->get_param('split_type') ?: 'EQUAL'));
    $paidBy = filter_var($request->get_param('paid_by'), FILTER_VALIDATE_INT);
    $amountInput = $request->get_param('amount');
    $amount = is_int($amountInput) ? $amountInput : (is_string($amountInput) && preg_match('/^[0-9]+$/', $amountInput) ? filter_var($amountInput, FILTER_VALIDATE_INT) : false);
    $participants = $request->get_param('participants');
    $payersInput = $request->get_param('payers');
    $splitTypes = ['EQUAL', 'PERCENTAGE', 'SHARE', 'EXACT', 'ADJUSTMENT', 'SETTLEMENT'];
    $hasRepeatInterval = $request->has_param('repeat_interval');
    $repeatInterval = $hasRepeatInterval ? strtoupper(trim((string) $request->get_param('repeat_interval'))) : null;
    $repeatIntervals = ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'];
    $comment = trim(sanitize_textarea_field((string) $request->get_param('comment')));
    $nextRepeat = null;
    if ($hasRepeatInterval && '' !== $repeatInterval) {
        $nextRepeat = splitpro_import_splitwise_date((string) $request->get_param('next_repeat'));
    }
    if ('' === $name || strlen($name) > 191 || !preg_match('/^[A-Z]{3}$/', $currency) || !in_array($splitType, $splitTypes, true) || false === $amount || $amount < 0 || false === $paidBy || !is_array($participants) || count($participants) < 2 || strlen($comment) > 4000 || ($hasRepeatInterval && '' !== $repeatInterval && (!in_array($repeatInterval, $repeatIntervals, true) || is_wp_error($nextRepeat)))) {
        return new WP_Error('splitpro_invalid_expense', __('Expense fields are invalid.', 'splitpro'), ['status' => 400]);
    }
    if ($hasRepeatInterval && '' === $repeatInterval) {
        $repeatInterval = null;
        $nextRepeat = null;
    }
    $personIds = [];
    $sum = 0;
    foreach ($participants as $participant) {
        if (!is_array($participant) || !isset($participant['user_id'], $participant['amount'])) {
            return new WP_Error('splitpro_invalid_participants', __('Expense participants are invalid.', 'splitpro'), ['status' => 400]);
        }
        $participantId = filter_var($participant['user_id'], FILTER_VALIDATE_INT);
        $participantAmount = is_int($participant['amount']) ? $participant['amount'] : (is_string($participant['amount']) && preg_match('/^-?[0-9]+$/', $participant['amount']) ? filter_var($participant['amount'], FILTER_VALIDATE_INT) : false);
        if (false === $participantId || false === $participantAmount || in_array($participantId, $personIds, true)) {
            return new WP_Error('splitpro_invalid_participants', __('Expense participants are invalid.', 'splitpro'), ['status' => 400]);
        }
        if (($participantAmount > 0 && $sum > PHP_INT_MAX - $participantAmount) || ($participantAmount < 0 && $sum < PHP_INT_MIN - $participantAmount)) {
            return new WP_Error('splitpro_amount_overflow', __('Participant amounts exceed the supported integer range.', 'splitpro'), ['status' => 400]);
        }
        $personIds[] = $participantId;
        $sum += $participantAmount;
    }
    if (0 !== $sum || !in_array($paidBy, $personIds, true)) {
        return new WP_Error('splitpro_invalid_split', __('Participant amounts must total zero and include the payer.', 'splitpro'), ['status' => 400]);
    }

    $payers = [];
    $payerIds = [];
    $payerTotal = 0;
    if (null === $payersInput) {
        $payers = [['user_id' => (int) $paidBy, 'amount' => (int) $amount]];
        $payerIds = [(int) $paidBy];
        $payerTotal = (int) $amount;
    } elseif (is_array($payersInput) && count($payersInput) > 0) {
        foreach ($payersInput as $payer) {
            if (!is_array($payer) || !isset($payer['user_id'], $payer['amount'])) {
                return new WP_Error('splitpro_invalid_payers', __('Payment contributors are invalid.', 'splitpro'), ['status' => 400]);
            }
            $payerId = filter_var($payer['user_id'], FILTER_VALIDATE_INT);
            $payerAmount = is_int($payer['amount']) ? $payer['amount'] : (is_string($payer['amount']) && preg_match('/^[0-9]+$/', $payer['amount']) ? filter_var($payer['amount'], FILTER_VALIDATE_INT) : false);
            if (false === $payerId || false === $payerAmount || $payerAmount <= 0 || in_array($payerId, $payerIds, true)) {
                return new WP_Error('splitpro_invalid_payers', __('Payment contributors must be unique and have a positive amount.', 'splitpro'), ['status' => 400]);
            }
            if ($payerTotal > PHP_INT_MAX - $payerAmount) {
                return new WP_Error('splitpro_amount_overflow', __('Payment contributor amounts exceed the supported integer range.', 'splitpro'), ['status' => 400]);
            }
            $payerIds[] = $payerId;
            $payers[] = ['user_id' => $payerId, 'amount' => $payerAmount];
            $payerTotal += $payerAmount;
        }
        if ($payerTotal !== (int) $amount || !in_array((int) $paidBy, $payerIds, true)) {
            return new WP_Error('splitpro_invalid_payers', __('Payment contributors must total the payment and include the primary payer.', 'splitpro'), ['status' => 400]);
        }
    } else {
        return new WP_Error('splitpro_invalid_payers', __('Payment contributors are invalid.', 'splitpro'), ['status' => 400]);
    }
    if (array_diff($payerIds, $personIds)) {
        return new WP_Error('splitpro_invalid_payers', __('Every payer must be included in the expense participants.', 'splitpro'), ['status' => 400]);
    }

    $validShares = splitpro_validate_expense_shares($participants, $payers, (int) $amount);
    if (is_wp_error($validShares)) {
        return $validShares;
    }

    $members = $wpdb->prefix . 'splitpro_group_members';
    $marks = implode(',', array_fill(0, count($personIds), '%d'));
    $memberIds = $wpdb->get_col($wpdb->prepare(
        "SELECT user_id FROM {$members} WHERE group_id = %d AND user_id IN ({$marks})",
        array_merge([$groupId], $personIds)
    ));
    if (count($memberIds) !== count($personIds)) {
        return new WP_Error('splitpro_nonmember_participant', __('Every participant must belong to the group.', 'splitpro'), ['status' => 403]);
    }

    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $participantTable = $wpdb->prefix . 'splitpro_expense_participants';
    $expenseId = (string) ($request->get_param('expense_id') ?: '');
    $currentPerson = splitpro_current_person_id();
    if (is_wp_error($currentPerson)) {
        return $currentPerson;
    }
    $id = wp_generate_uuid4();
    $previousExpense = null;
    $now = current_time('mysql', true);
    try {
        $date = (new DateTimeImmutable((string) ($request->get_param('expense_date') ?: $now)))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s.u');
    } catch (Exception $exception) {
        return new WP_Error('splitpro_invalid_expense_date', __('Expense date must be a valid ISO-8601 timestamp.', 'splitpro'), ['status' => 400]);
    }
    $originalAmount = (int) $amount;
    $originalCurrency = $currency;
    $exchangeRate = null;
    $exchangeRateDate = null;
    $rates = null;
    $settlementCurrency = 'SETTLEMENT' === $splitType && '' === $expenseId
        ? (string) $request->get_param('settlement_currency')
        : '';
    if ('' !== $settlementCurrency && !preg_match('/^[A-Z]{3}$/', $settlementCurrency)) {
        return new WP_Error('splitpro_settlement_currency_invalid', __('Die Saldowährung ist ungültig.', 'splitpro'), ['status' => 400]);
    }
    $editedSettlementCurrency = '';
    if ('SETTLEMENT' === $splitType && '' !== $expenseId) {
        $editedSettlementCurrency = (string) $wpdb->get_var($wpdb->prepare(
            "SELECT currency FROM {$expenses} WHERE id = %s AND group_id = %d AND split_type = 'SETTLEMENT' AND deleted_at IS NULL",
            $expenseId,
            $groupId
        ));
    }
    $isFallback = splitpro_is_fallback_group_name((string) $wpdb->get_var($wpdb->prepare(
        "SELECT name FROM {$wpdb->prefix}splitpro_groups WHERE id = %d",
        $groupId
    )));
    $targetCurrency = $settlementCurrency ?: ($editedSettlementCurrency ?: ($isFallback ? $currency : 'EUR'));
    if ($targetCurrency !== $currency) {
        $rates = splitpro_get_ecb_exchange_rates();
        if (is_wp_error($rates)) {
            return $rates;
        }
        $expectedDate = $request->get_param('rate_date');
        if ($expectedDate && $expectedDate !== $rates['date']) {
            return new WP_Error('splitpro_fx_rate_changed', __('Der EZB-Kurs hat sich geändert. Lade die Seite neu und prüfe das Kursdatum.', 'splitpro'), ['status' => 409]);
        }
    }
    $wpdb->query('START TRANSACTION');
    $groups = $wpdb->prefix . 'splitpro_groups';
    $group = $wpdb->get_row($wpdb->prepare(
        "SELECT name, archived_at, default_currency FROM {$groups} WHERE id = %d FOR UPDATE",
        $groupId
    ), ARRAY_A);
    if (!$group || null !== $group['archived_at']) {
        $wpdb->query('ROLLBACK');
        return new WP_Error(
            !$group ? 'splitpro_group_not_found' : 'splitpro_group_archived',
            !$group ? __('Group not found.', 'splitpro') : __('Archived groups are read-only.', 'splitpro'),
            ['status' => !$group ? 404 : 409]
        );
    }
    $targetCurrency = $settlementCurrency ?: ($editedSettlementCurrency ?:
        (splitpro_is_fallback_group_name((string) $group['name']) ? $currency : 'EUR'));
    if ($targetCurrency !== $currency) {
        if (!is_array($rates)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_group_currency_changed', __('Bitte speichere die Buchung erneut.', 'splitpro'), ['status' => 409]);
        }
        $conversion = splitpro_convert_expense_amounts((int) $amount, $currency, (int) $paidBy, $participants, $payers, $rates['rates'], $targetCurrency);
        if (is_wp_error($conversion)) {
            $wpdb->query('ROLLBACK');
            return $conversion;
        }
        ['amount' => $amount, 'participants' => $participants, 'payers' => $payers] = $conversion;
        $currency = $targetCurrency;
        $exchangeRate = (float) $rates['rates'][$targetCurrency] / (float) $rates['rates'][$originalCurrency];
        $exchangeRateDate = $rates['date'];
    }
    if ('' !== $settlementCurrency && 'EUR' !== $settlementCurrency) {
        $balanceRows = splitpro_get_group_balance_rows($groupId);
        $net = is_wp_error($balanceRows) ? $balanceRows : splitpro_group_balances_net_by_person($balanceRows);
        if (is_wp_error($net)) {
            $wpdb->query('ROLLBACK');
            return $net;
        }
        $recipient = count($personIds) === 2 ? ($personIds[0] === $paidBy ? $personIds[1] : $personIds[0]) : 0;
        $maximum = min(-($net[$currency . ':' . $paidBy] ?? 0), $net[$currency . ':' . $recipient] ?? 0);
        if ($amount <= 0 || $amount > $maximum ||
            count($payers) !== 1 || (int) $payers[0]['user_id'] !== $paidBy ||
            array_filter($participants, static fn (array $participant): bool =>
                (int) $participant['amount'] !== ((int) $participant['user_id'] === $paidBy ? $amount : -$amount)
            )) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_settlement_legacy_balance', __('Der Betrag muss zum offenen Saldo in dieser Währung passen.', 'splitpro'), ['status' => 409]);
        }
    }
    $lockedMemberIds = $wpdb->get_col($wpdb->prepare(
        "SELECT user_id FROM {$members} WHERE group_id = %d AND user_id IN ({$marks}) FOR UPDATE",
        array_merge([$groupId], $personIds)
    ));
    if (count($lockedMemberIds) !== count($personIds)) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_nonmember_participant', __('Every participant must belong to the group.', 'splitpro'), ['status' => 403]);
    }
    if ('' !== $expenseId) {
        $previousExpense = $wpdb->get_row($wpdb->prepare(
            "SELECT id, group_id, name, category, split_type, paid_by, amount, currency, original_amount, original_currency, exchange_rate, exchange_rate_date, expense_date, repeat_interval, next_repeat, repeat_anchor_day, recurring_id, source_system, edit_lock_token, edit_lock_user_id, edit_lock_until > UNIX_TIMESTAMP() AS edit_lock_active " .
            "FROM {$expenses} WHERE id = %s AND deleted_at IS NULL FOR UPDATE",
            $expenseId
        ), ARRAY_A);
        if (!$previousExpense || (int) $previousExpense['group_id'] !== $groupId) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_expense_not_found', __('Expense not found in this group.', 'splitpro'), ['status' => 404]);
        }
        $editLock = splitpro_check_expense_lock($previousExpense, $request);
        if (is_wp_error($editLock)) {
            $wpdb->query('ROLLBACK');
            return $editLock;
        }
        if ('' !== $editedSettlementCurrency && $previousExpense['currency'] !== $editedSettlementCurrency) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_settlement_currency_changed', __('Die Saldowährung hat sich geändert. Lade die Zahlung erneut.', 'splitpro'), ['status' => 409]);
        }
        if (null !== $exchangeRate && ('balance_transfer' === $previousExpense['source_system'] ||
            ('SETTLEMENT' === $previousExpense['split_type'] && str_starts_with($previousExpense['name'], 'Umschuldung: ')))) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_fx_linked_transfer', __('Verknüpfte Umschuldungen können nicht einzeln umgerechnet werden.', 'splitpro'), ['status' => 409]);
        }
        $previousExpense['participants'] = $wpdb->get_results($wpdb->prepare(
            "SELECT user_id, amount FROM {$participantTable} WHERE expense_id = %s ORDER BY user_id",
            $expenseId
        ), ARRAY_A) ?: [];
        $previousExpense['payers'] = $wpdb->get_results($wpdb->prepare(
            "SELECT user_id, amount FROM {$wpdb->prefix}splitpro_expense_payers WHERE expense_id = %s ORDER BY user_id",
            $expenseId
        ), ARRAY_A) ?: [];
        if (null === $exchangeRate && $previousExpense['currency'] === $currency && (int) $previousExpense['amount'] === $amount
            && null !== $previousExpense['original_amount'] && null !== $previousExpense['exchange_rate']) {
            $originalCurrency = $previousExpense['original_currency'];
            $originalAmount = (int) $previousExpense['original_amount'];
            $exchangeRate = $previousExpense['exchange_rate'];
            $exchangeRateDate = $previousExpense['exchange_rate_date'];
        }
        $expenseUpdates = [
            'name' => $name,
            'paid_by' => $paidBy,
            'split_type' => $splitType,
            'currency' => $currency,
            'amount' => $amount,
            'original_currency' => $exchangeRate ? $originalCurrency : null,
            'original_amount' => $exchangeRate ? $originalAmount : null,
            'exchange_rate' => $exchangeRate,
            'exchange_rate_date' => $exchangeRateDate,
            'expense_date' => $date,
            'updated_by' => $currentPerson,
            'updated_at' => $now,
        ];
        if ($hasRepeatInterval) {
            $expenseUpdates['repeat_interval'] = $repeatInterval;
            $expenseUpdates['next_repeat'] = $nextRepeat;
            $expenseUpdates['repeat_anchor_day'] = null === $nextRepeat ? null : (
                $repeatInterval === $previousExpense['repeat_interval'] &&
                substr($nextRepeat, 0, 10) === substr((string) $previousExpense['next_repeat'], 0, 10)
                    ? $previousExpense['repeat_anchor_day']
                    : splitpro_repeat_anchor($date, $nextRepeat, $repeatInterval)
            );
        }
        $inserted = $wpdb->update($expenses, $expenseUpdates, ['id' => $expenseId, 'group_id' => $groupId]);
        if (false === $inserted || false === $wpdb->delete($participantTable, ['expense_id' => $expenseId])) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_expense_update_failed', __('Could not update expense.', 'splitpro'), ['status' => 500]);
        }
        $id = $expenseId;
    } else {
        $inserted = $wpdb->insert($expenses, [
            'id' => $id,
            'name' => $name,
            'group_id' => $groupId,
            'paid_by' => $paidBy,
            'added_by' => $currentPerson,
            'split_type' => $splitType,
            'currency' => $currency,
            'amount' => $amount,
            'original_currency' => $exchangeRate ? $originalCurrency : null,
            'original_amount' => $exchangeRate ? $originalAmount : null,
            'exchange_rate' => $exchangeRate,
            'exchange_rate_date' => $exchangeRateDate,
            'expense_date' => $date,
            'repeat_interval' => $repeatInterval,
            'next_repeat' => $nextRepeat,
            'repeat_anchor_day' => null === $nextRepeat ? null : splitpro_repeat_anchor($date, $nextRepeat, $repeatInterval),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
    if (false === $inserted) {
        $wpdb->query('ROLLBACK');
        return new WP_Error(
            '' === $expenseId ? 'splitpro_expense_create_failed' : 'splitpro_expense_update_failed',
            '' === $expenseId ? __('Could not create expense.', 'splitpro') : __('Could not update expense.', 'splitpro'),
            ['status' => 500]
        );
    }
    foreach ($participants as $participant) {
        $inserted = $wpdb->insert($participantTable, [
            'expense_id' => $id,
            'user_id' => (int) $participant['user_id'],
            'amount' => (int) $participant['amount'],
        ]);
        if (false === $inserted) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_participant_create_failed', __('Could not save expense participants.', 'splitpro'), ['status' => 500]);
        }
    }
    $payerTable = $wpdb->prefix . 'splitpro_expense_payers';
    if ('' !== $expenseId && false === $wpdb->delete($payerTable, ['expense_id' => $id], ['%s'])) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_payers_update_failed', __('Could not update payment contributors.', 'splitpro'), ['status' => 500]);
    }
    foreach ($payers as $payer) {
        if (false === $wpdb->insert($payerTable, [
            'expense_id' => $id,
            'user_id' => (int) $payer['user_id'],
            'amount' => (int) $payer['amount'],
        ])) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_payer_create_failed', __('Could not save payment contributors.', 'splitpro'), ['status' => 500]);
        }
    }
    $isSeriesRoot = !$previousExpense || empty($previousExpense['recurring_id']);
    if ($isSeriesRoot && '' !== (string) $repeatInterval) {
        $template = [
            'name' => $name,
            'category' => (string) ($previousExpense['category'] ?? 'general'),
            'split_type' => $splitType,
            'paid_by' => (int) $paidBy,
            'currency' => $currency,
            'amount' => (int) $amount,
            'original_currency' => $exchangeRate ? $originalCurrency : null,
            'original_amount' => $exchangeRate ? (int) $originalAmount : null,
            'exchange_rate' => $exchangeRate,
            'exchange_rate_date' => $exchangeRateDate,
            'participants' => $participants,
            'payers' => $payers,
        ];
        $encodedTemplate = wp_json_encode($template, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($encodedTemplate) || false === $wpdb->update($expenses, ['recurrence_template' => $encodedTemplate], ['id' => $id])) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_recurrence_template_save_failed', __('Could not save the recurring payment template.', 'splitpro'), ['status' => 500]);
        }
    }
    if ('' !== $comment) {
        $user = wp_get_current_user();
        $author = splitpro_wordpress_name($user->ID, trim((string) $user->display_name) ?: (string) $user->user_login);
        $notes = $wpdb->prefix . 'splitpro_expense_notes';
        $inserted = $wpdb->insert($notes, [
            'expense_id' => $id,
            'user_id' => $currentPerson,
            'author_name' => sanitize_text_field($author),
            'body' => $comment,
            'created_at' => $now,
        ]);
        if (false === $inserted) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_comment_create_failed', __('Could not save this comment.', 'splitpro'), ['status' => 500]);
        }
    }
    $currentExpense = [
        'name' => $name,
        'split_type' => $splitType,
        'paid_by' => (int) $paidBy,
        'amount' => (string) $amount,
        'currency' => $currency,
        'expense_date' => $date,
        'repeat_interval' => $repeatInterval,
        'next_repeat' => $nextRepeat,
        'participants' => $participants,
        'payers' => $payers,
    ];
    $auditAction = '' === $expenseId ? 'payment_created' : 'payment_updated';
    $auditSummary = '' === $expenseId
        ? sprintf(__('Zahlung erstellt: %s', 'splitpro'), $name)
        : sprintf(__('Zahlung bearbeitet: %s', 'splitpro'), $name);
    if ($previousExpense && !empty($previousExpense['repeat_interval']) && '' === (string) $repeatInterval) {
        if (!splitpro_audit_record(
            $groupId,
            $id,
            'recurrence_stopped',
            sprintf(__('Wiederholung beendet: %s', 'splitpro'), $name),
            ['before' => ['repeat_interval' => $previousExpense['repeat_interval'], 'next_repeat' => $previousExpense['next_repeat']]],
            $comment ?: null,
            $currentPerson
        )) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_audit_log_write_failed', __('Could not record this payment change.', 'splitpro'), ['status' => 500]);
        }
    }
    if (!splitpro_audit_record(
        $groupId,
        $id,
        $auditAction,
        $auditSummary,
        ['before' => $previousExpense, 'after' => $currentExpense],
        $comment ?: null,
        $currentPerson
    )) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_audit_log_write_failed', __('Could not record this payment change.', 'splitpro'), ['status' => 500]);
    }
    $wpdb->query('COMMIT');
    if ('' === $expenseId) {
        update_user_meta(get_current_user_id(), 'splitpro_last_expense_group_id', $groupId);
    }
    return [
        'id' => $id,
        'name' => $name,
        'group_id' => $groupId,
        'amount' => (string) $amount,
        'currency' => $currency,
        'original_amount' => $exchangeRate ? (string) $originalAmount : null,
        'original_currency' => $exchangeRate ? $originalCurrency : null,
        'exchange_rate' => $exchangeRate,
        'exchange_rate_date' => $exchangeRateDate,
        'split_type' => $splitType,
    ];
}

function splitpro_edit_expense(WP_REST_Request $request): array|WP_Error
{
    $request->set_param('expense_id', (string) $request['expense_id']);
    return splitpro_create_expense($request);
}

function splitpro_delete_expense(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $groups = $wpdb->prefix . 'splitpro_groups';
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $groupId = (int) $request['id'];
    $expenseId = (string) $request['expense_id'];
    $comment = trim(sanitize_textarea_field((string) $request->get_param('comment')));
    if ('' === $comment || strlen($comment) > 4000) {
        return new WP_Error('splitpro_delete_comment_required', __('Add a short reason before deleting this payment.', 'splitpro'), ['status' => 400]);
    }
    $wpdb->query('START TRANSACTION');
    $group = $wpdb->get_row($wpdb->prepare("SELECT archived_at FROM {$groups} WHERE id = %d FOR UPDATE", $groupId), ARRAY_A);
    if (!$group || null !== $group['archived_at']) {
        $wpdb->query('ROLLBACK');
        return new WP_Error(
            !$group ? 'splitpro_group_not_found' : 'splitpro_group_archived',
            !$group ? __('Group not found.', 'splitpro') : __('Archived groups are read-only.', 'splitpro'),
            ['status' => !$group ? 404 : 409]
        );
    }
    $expense = $wpdb->get_row($wpdb->prepare(
        "SELECT id, name, amount, currency, repeat_interval, edit_lock_token, edit_lock_user_id, edit_lock_until > UNIX_TIMESTAMP() AS edit_lock_active FROM {$expenses} " .
        'WHERE id = %s AND group_id = %d AND deleted_at IS NULL FOR UPDATE',
        $expenseId,
        $groupId
    ), ARRAY_A);
    if (!$expense) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_expense_not_found', __('Expense not found.', 'splitpro'), ['status' => 404]);
    }
    $editLock = splitpro_check_expense_lock($expense, $request);
    if (is_wp_error($editLock)) {
        $wpdb->query('ROLLBACK');
        return $editLock;
    }
    if (!empty($expense['repeat_interval'])) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_recurring_series_active', __('End this recurrence in the payment editor first. Existing payments will remain; this delete only removes one payment.', 'splitpro'), ['status' => 409]);
    }
    $actorId = splitpro_current_person_id();
    if (is_wp_error($actorId)) {
        $wpdb->query('ROLLBACK');
        return $actorId;
    }
    $deleted = $wpdb->update($expenses, [
        'deleted_at' => current_time('mysql', true),
        'deleted_by' => $actorId,
    ], [
        'id' => $expenseId,
        'group_id' => $groupId,
        'deleted_at' => null,
    ]);
    if (false === $deleted || 0 === $deleted) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_expense_not_found', __('Expense not found.', 'splitpro'), ['status' => 404]);
    }
    if (!splitpro_audit_record(
        $groupId,
        $expenseId,
        'payment_deleted',
        sprintf(__('Zahlung gelöscht: %s', 'splitpro'), (string) $expense['name']),
        ['before' => ['name' => (string) $expense['name'], 'amount' => (string) $expense['amount'], 'currency' => (string) $expense['currency']], 'scope' => 'single_payment'],
        $comment,
        $actorId
    )) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_audit_log_write_failed', __('Could not record this payment deletion.', 'splitpro'), ['status' => 500]);
    }
    $wpdb->query('COMMIT');
    return ['id' => $expenseId, 'deleted' => true, 'scope' => 'single_payment'];
}

function splitpro_move_expense(WP_REST_Request $request): array|WP_Error
{
    global $wpdb;
    $sourceGroupId = (int) $request['id'];
    $targetGroupId = (int) $request->get_param('target_group_id');
    if ($targetGroupId < 1) {
        return new WP_Error('splitpro_invalid_target_group', __('Target group is invalid.', 'splitpro'), ['status' => 400]);
    }
    $personId = splitpro_current_person_id();
    if (is_wp_error($personId)) {
        return $personId;
    }

    $groups = $wpdb->prefix . 'splitpro_groups';
    $members = $wpdb->prefix . 'splitpro_group_members';
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $participants = $wpdb->prefix . 'splitpro_expense_participants';
    $expenseId = (string) $request['expense_id'];
    $now = current_time('mysql', true);

    if (false === $wpdb->query('START TRANSACTION')) {
        return new WP_Error('splitpro_expense_move_failed', __('Could not move expense.', 'splitpro'), ['status' => 500]);
    }
    $lockedGroups = $wpdb->get_results($wpdb->prepare(
        "SELECT id, archived_at FROM {$groups} WHERE id IN (%d, %d) ORDER BY id FOR UPDATE",
        min($sourceGroupId, $targetGroupId),
        max($sourceGroupId, $targetGroupId)
    ), ARRAY_A);
    $groupById = [];
    foreach ($lockedGroups as $lockedGroup) {
        $groupById[(int) $lockedGroup['id']] = $lockedGroup;
    }
    if (!isset($groupById[$sourceGroupId])) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_group_not_found', __('Source group not found.', 'splitpro'), ['status' => 404]);
    }
    if (null !== $groupById[$sourceGroupId]['archived_at']) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_group_archived', __('Archived groups are read-only.', 'splitpro'), ['status' => 409]);
    }
    $targetGroup = $groupById[$targetGroupId] ?? null;
    if (!$targetGroup) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_target_group_not_found', __('Target group not found.', 'splitpro'), ['status' => 404]);
    }
    if (null !== $targetGroup['archived_at']) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_target_group_archived', __('Expenses cannot be moved into an archived group.', 'splitpro'), ['status' => 409]);
    }
    $expense = $wpdb->get_row($wpdb->prepare(
        "SELECT group_id, name, edit_lock_token, edit_lock_user_id, edit_lock_until > UNIX_TIMESTAMP() AS edit_lock_active FROM {$expenses} WHERE id = %s AND group_id = %d AND deleted_at IS NULL FOR UPDATE",
        $expenseId,
        $sourceGroupId
    ), ARRAY_A);
    if (!$expense) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_expense_not_found', __('Expense not found in the source group.', 'splitpro'), ['status' => 404]);
    }
    $editLock = splitpro_check_expense_lock($expense, $request);
    if (is_wp_error($editLock)) {
        $wpdb->query('ROLLBACK');
        return $editLock;
    }
    $isTargetMember = $wpdb->get_var($wpdb->prepare(
        "SELECT 1 FROM {$members} WHERE group_id = %d AND user_id = %d",
        $targetGroupId,
        $personId
    ));
    if (!$isTargetMember) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_target_membership_required', __('Join the target group before moving an expense there.', 'splitpro'), ['status' => 403]);
    }
    $nonmemberParticipants = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$participants} p LEFT JOIN {$members} m " .
        "ON m.group_id = %d AND m.user_id = p.user_id " .
        "WHERE p.expense_id = %s AND m.user_id IS NULL",
        $targetGroupId,
        $expenseId
    ));
    if ($nonmemberParticipants > 0) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_target_participants_not_members', __('Every expense participant must belong to the target group.', 'splitpro'), ['status' => 409]);
    }
    if ($sourceGroupId === $targetGroupId) {
        $wpdb->query('COMMIT');
        return ['id' => $expenseId, 'source_group_id' => $sourceGroupId, 'target_group_id' => $targetGroupId, 'moved' => false];
    }

    $updated = $wpdb->update($expenses, [
        'group_id' => $targetGroupId,
        'updated_by' => $personId,
        'updated_at' => $now,
    ], ['id' => $expenseId, 'group_id' => $sourceGroupId, 'deleted_at' => null]);
    if (false === $updated) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_expense_move_failed', __('Could not move expense.', 'splitpro'), ['status' => 500]);
    }
    foreach ([$sourceGroupId, $targetGroupId] as $auditGroupId) {
        if (!splitpro_audit_record(
            $auditGroupId,
            $expenseId,
            'expense_moved',
            sprintf(__('Ausgabe verschoben: %s', 'splitpro'), $expense['name']),
            ['source_group_id' => $sourceGroupId, 'target_group_id' => $targetGroupId],
            null,
            $personId
        )) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_audit_log_write_failed', __('Could not record this payment change.', 'splitpro'), ['status' => 500]);
        }
    }
    if (false === $wpdb->query('COMMIT')) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_expense_move_failed', __('Could not move expense.', 'splitpro'), ['status' => 500]);
    }
    return ['id' => $expenseId, 'source_group_id' => $sourceGroupId, 'target_group_id' => $targetGroupId, 'moved' => true];
}
