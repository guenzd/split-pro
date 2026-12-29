<?php
declare(strict_types=1);

$wpLoad = dirname(__DIR__, 4) . '/wp-load.php';
if (!is_file($wpLoad)) {
    fwrite(STDERR, "WordPress is not installed at the expected test path.\n");
    exit(2);
}
require_once $wpLoad;

$adminLogin = 'splitpro_e2e_admin_local';
$memberLogin = 'splitpro_e2e_member_local';
$adminEmail = 'splitpro-e2e-admin-local@example.test';
$memberEmail = 'splitpro-e2e-member-local@example.test';
$password = 'splitpro-e2e-local-only-password';
$action = $argv[1] ?? '';

if ('create' === $action) {
    foreach ([$adminLogin, $memberLogin] as $login) {
        if (get_user_by('login', $login)) {
            fwrite(STDERR, 'Refusing to overwrite an existing E2E user: ' . $login . "\n");
            exit(1);
        }
    }
    $adminId = wp_insert_user([
        'user_login' => $adminLogin,
        'user_pass' => $password,
        'user_email' => $adminEmail,
        'role' => 'administrator',
    ]);
    if (is_wp_error($adminId)) {
        fwrite(STDERR, $adminId->get_error_message() . "\n");
        exit(1);
    }
    $memberId = wp_insert_user([
        'user_login' => $memberLogin,
        'user_pass' => $password,
        'user_email' => $memberEmail,
        'role' => 'subscriber',
    ]);
    if (is_wp_error($memberId)) {
        wp_delete_user((int) $adminId);
        fwrite(STDERR, $memberId->get_error_message() . "\n");
        exit(1);
    }
    echo $memberEmail . "\n";
    exit(0);
}

if ('remove' === $action) {
    require_once ABSPATH . 'wp-admin/includes/user.php';
    global $wpdb;
    $admin = get_user_by('login', $adminLogin);
    $member = get_user_by('login', $memberLogin);
    if ($admin) {
        $groups = $wpdb->prefix . 'splitpro_groups';
        $members = $wpdb->prefix . 'splitpro_group_members';
        $expenses = $wpdb->prefix . 'splitpro_expenses';
        $participants = $wpdb->prefix . 'splitpro_expense_participants';
        $groupIds = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$groups} WHERE created_by = %d", $admin->ID));
        foreach ($groupIds as $groupId) {
            $expenseIds = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$expenses} WHERE group_id = %d", $groupId));
            foreach ($expenseIds as $expenseId) {
                $wpdb->delete($participants, ['expense_id' => $expenseId], ['%s']);
                $wpdb->delete($expenses, ['id' => $expenseId], ['%s']);
            }
            $wpdb->delete($members, ['group_id' => $groupId], ['%d']);
            $wpdb->delete($groups, ['id' => $groupId], ['%d']);
        }
        wp_delete_user((int) $admin->ID);
    }
    if ($member) {
        wp_delete_user((int) $member->ID);
    }
    $inviteIds = $wpdb->get_col($wpdb->prepare(
        "SELECT ID FROM {$wpdb->users} WHERE user_email LIKE %s",
        'splitpro-invite-%@example.test'
    ));
    foreach ($inviteIds as $inviteId) {
        wp_delete_user((int) $inviteId);
    }
    exit(0);
}

fwrite(STDERR, "Usage: php e2e-accounts.php create|remove\n");
exit(2);
