<?php

if (!defined('ABSPATH')) {
    $wpLoad = dirname(__DIR__, 4) . '/wp-load.php';
    if (is_file($wpLoad)) {
        require_once $wpLoad;
    }
}
if (!defined('ABSPATH')) {
    fwrite(STDERR, "Load this file through an installed WordPress site.\n");
    exit(2);
}
if (!function_exists('wp_delete_user')) {
    require_once ABSPATH . 'wp-admin/includes/user.php';
}

global $wpdb;
$suffix = wp_generate_password(10, false, false);
$ownerId = wp_insert_user([
    'user_login' => 'splitpro_privacy_' . $suffix,
    'user_pass' => wp_generate_password(24),
    'user_email' => 'splitpro-privacy-' . $suffix . '@example.test',
    'role' => 'subscriber',
]);
$memberId = wp_insert_user([
    'user_login' => 'splitpro_privacy_member_' . $suffix,
    'user_pass' => wp_generate_password(24),
    'user_email' => 'splitpro-privacy-member-' . $suffix . '@example.test',
    'role' => 'subscriber',
]);
if (is_wp_error($ownerId) || is_wp_error($memberId)) {
    throw new RuntimeException('Could not create temporary privacy test users.');
}
$ownerId = (int) $ownerId;
$memberId = (int) $memberId;
$groupId = 0;
try {
    $now = current_time('mysql', true);
    $groups = $wpdb->prefix . 'splitpro_groups';
    $members = $wpdb->prefix . 'splitpro_group_members';
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $participants = $wpdb->prefix . 'splitpro_expense_participants';
    $notes = $wpdb->prefix . 'splitpro_expense_notes';
    $defaults = $wpdb->prefix . 'splitpro_group_default_splits';
    if (false === $wpdb->insert($groups, [
        'name' => 'Privacy test ' . $suffix,
        'default_currency' => 'EUR',
        'created_by' => $ownerId,
        'created_at' => $now,
        'updated_at' => $now,
    ])) {
        throw new RuntimeException('Could not create privacy test group.');
    }
    $groupId = (int) $wpdb->insert_id;
    foreach ([$ownerId, $memberId] as $userId) {
        if (false === $wpdb->insert($members, ['group_id' => $groupId, 'user_id' => $userId, 'joined_at' => $now])) {
            throw new RuntimeException('Could not create privacy test membership.');
        }
    }
    if (false === $wpdb->insert($defaults, [
        'group_id' => $groupId,
        'split_type' => 'PERCENTAGE',
        'shares' => wp_json_encode([(string) $ownerId => '7000', (string) $memberId => '3000']),
        'created_at' => $now,
        'updated_at' => $now,
    ])) {
        throw new RuntimeException('Could not create privacy test default split.');
    }
    $expenseId = wp_generate_uuid4();
    if (false === $wpdb->insert($expenses, [
        'id' => $expenseId,
        'name' => 'Privacy test expense',
        'group_id' => $groupId,
        'paid_by' => $ownerId,
        'added_by' => $ownerId,
        'currency' => 'EUR',
        'amount' => 1000,
        'expense_date' => $now,
        'created_at' => $now,
        'updated_at' => $now,
    ])) {
        throw new RuntimeException('Could not create privacy test expense.');
    }
    foreach ([[$ownerId, 700], [$memberId, -700]] as [$userId, $amount]) {
        if (false === $wpdb->insert($participants, [
            'expense_id' => $expenseId,
            'user_id' => $userId,
            'amount' => $amount,
        ])) {
            throw new RuntimeException('Could not create privacy test participant.');
        }
    }
    if (false === $wpdb->insert($notes, [
        'expense_id' => $expenseId,
        'user_id' => $ownerId,
        'author_name' => 'Private Test Name',
        'body' => 'Preserved shared comment',
        'created_at' => $now,
    ])) {
        throw new RuntimeException('Could not create privacy test comment.');
    }

    $template = [
        'paid_by' => $ownerId,
        'participants' => [
            ['user_id' => $ownerId, 'amount' => '700'],
            ['user_id' => $memberId, 'amount' => '-700'],
        ],
        'payers' => [['user_id' => $ownerId, 'amount' => '1000']],
    ];
    if (false === $wpdb->update($expenses, [
        'repeat_interval' => 'MONTHLY',
        'next_repeat' => '2025-02-01 00:00:00',
        'recurrence_template' => wp_json_encode($template),
    ], ['id' => $expenseId]) || !splitpro_audit_record(
        $groupId, $expenseId, 'member_added', 'Mitglied hinzugefügt: Private Test Name',
        ['user_id' => $ownerId, 'member_name' => 'Private Test Name'], null, $ownerId
    )) {
        throw new RuntimeException('Could not create privacy test audit or recurrence.');
    }

    wp_delete_user($ownerId);
    $personId = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}splitpro_imported_people WHERE source_system = %s AND source_id = %s",
        'wordpress_deleted',
        (string) $ownerId
    ));
    $groupCreator = (int) $wpdb->get_var($wpdb->prepare("SELECT created_by FROM {$groups} WHERE id = %d", $groupId));
    $expense = $wpdb->get_row($wpdb->prepare("SELECT paid_by, added_by, recurrence_template FROM {$expenses} WHERE id = %s", $expenseId), ARRAY_A);
    $participant = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$participants} WHERE expense_id = %s AND user_id = %d",
        $expenseId,
        $personId
    ));
    $member = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$members} WHERE group_id = %d AND user_id = %d",
        $groupId,
        $personId
    ));
    $note = $wpdb->get_row($wpdb->prepare("SELECT user_id, author_name, body FROM {$notes} WHERE expense_id = %s", $expenseId), ARRAY_A);
    $defaultShares = json_decode((string) $wpdb->get_var($wpdb->prepare(
        "SELECT shares FROM {$defaults} WHERE group_id = %d",
        $groupId
    )), true);
    if (
        $personId < 1 || $groupCreator !== $personId || (int) $expense['paid_by'] !== $personId ||
        (int) $expense['added_by'] !== $personId || 1 !== $participant || 1 !== $member ||
        null !== $note['user_id'] || 'Deleted member' !== $note['author_name'] ||
        'Preserved shared comment' !== $note['body'] || !isset($defaultShares[(string) $personId]) ||
        get_user_by('id', $ownerId)
    ) {
        throw new RuntimeException('WordPress account deletion did not anonymize and preserve the complete shared history.');
    }
    $anonymizedTemplate = json_decode($expense['recurrence_template'], true);
    $audit = $wpdb->get_row($wpdb->prepare(
        "SELECT actor_user_id, actor_name, summary, details FROM {$wpdb->prefix}splitpro_audit_log WHERE expense_id = %s",
        $expenseId
    ), ARRAY_A);
    if ($personId !== $anonymizedTemplate['paid_by'] ||
        $personId !== $anonymizedTemplate['participants'][0]['user_id'] ||
        $personId !== $anonymizedTemplate['payers'][0]['user_id'] ||
        null !== $audit['actor_user_id'] || 'Deleted member' !== $audit['actor_name'] ||
        str_contains($audit['summary'] . $audit['details'], 'Private Test Name') ||
        0 !== splitpro_process_due_recurring_expenses('2025-02-01 00:00:00', $groupId)) {
        throw new RuntimeException('Account deletion left personal metadata or allowed its series to run.');
    }
    echo "PASS: deleting a WordPress account anonymizes all SplitPro references and keeps group, expense, split, and comment history.\n";
} finally {
    if ($groupId > 0) {
        $wpdb->delete($wpdb->prefix . 'splitpro_audit_log', ['group_id' => $groupId], ['%d']);
        $wpdb->delete($groups, ['id' => $groupId], ['%d']);
    }
    if (get_user_by('id', $ownerId)) {
        wp_delete_user($ownerId);
    }
    if (get_user_by('id', $memberId)) {
        wp_delete_user($memberId);
    }
}
