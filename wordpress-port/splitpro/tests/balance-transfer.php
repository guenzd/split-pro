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

function splitpro_balance_transfer_test_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function splitpro_balance_transfer_test_group(int $ownerId, string $name, string $currency): int
{
    global $wpdb;
    $now = current_time('mysql', true);
    $wpdb->insert($wpdb->prefix . 'splitpro_groups', [
        'name' => $name,
        'default_currency' => $currency,
        'created_by' => $ownerId,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    if (!$wpdb->insert_id) {
        throw new RuntimeException('Could not create a balance transfer test group.');
    }
    return (int) $wpdb->insert_id;
}

/** @param array<int, int> $shares */
function splitpro_balance_transfer_test_expense(int $groupId, int $payerId, array $shares, string $name): void
{
    global $wpdb;
    $amount = array_sum(array_map(static fn (int $share): int => abs($share), $shares)) / 2;
    $id = wp_generate_uuid4();
    $now = current_time('mysql', true);
    $wpdb->insert($wpdb->prefix . 'splitpro_expenses', [
        'id' => $id,
        'name' => $name,
        'category' => 'general',
        'split_type' => 'EXACT',
        'group_id' => $groupId,
        'paid_by' => $payerId,
        'added_by' => $payerId,
        'currency' => 'EUR',
        'amount' => (int) $amount,
        'expense_date' => $now,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    if (false === $wpdb->insert_id) {
        throw new RuntimeException('Could not create a balance transfer test expense.');
    }
    foreach ($shares as $userId => $share) {
        if (false === $wpdb->insert($wpdb->prefix . 'splitpro_expense_participants', [
            'expense_id' => $id,
            'user_id' => $userId,
            'amount' => $share,
        ])) {
            throw new RuntimeException('Could not create balance transfer test participants.');
        }
    }
    $wpdb->insert($wpdb->prefix . 'splitpro_expense_payers', [
        'expense_id' => $id,
        'user_id' => $payerId,
        'amount' => (int) $amount,
    ]);
}

function splitpro_balance_transfer_test_add_member(int $groupId, int $userId): void
{
    global $wpdb;
    if (false === $wpdb->insert($wpdb->prefix . 'splitpro_group_members', [
        'group_id' => $groupId,
        'user_id' => $userId,
        'joined_at' => current_time('mysql', true),
    ])) {
        throw new RuntimeException('Could not create a balance transfer test membership.');
    }
}

function splitpro_balance_transfer_test_request(int $sourceId, int $targetId): WP_REST_Request
{
    $request = new WP_REST_Request('POST', '/splitpro/v1/groups/' . $sourceId . '/transfer-balance');
    $request->set_param('id', $sourceId);
    $request->set_param('target_group_id', $targetId);
    return $request;
}

function splitpro_balance_transfer_test_run(): void
{
    global $wpdb;
    $admin = get_user_by('login', 'admin');
    if (!$admin) {
        $administrators = get_users(['role' => 'administrator', 'number' => 1]);
        $admin = $administrators[0] ?? null;
    }
    if (!$admin) {
        throw new RuntimeException('A WordPress administrator is required for the transfer test.');
    }
    $suffix = wp_generate_password(8, false, false);
    $memberB = wp_insert_user([
        'user_login' => 'splitpro-transfer-b-' . $suffix,
        'user_pass' => wp_generate_password(24),
        'user_email' => 'splitpro-transfer-b-' . $suffix . '@example.test',
        'display_name' => 'Transfer member B',
        'role' => 'subscriber',
    ]);
    $memberC = wp_insert_user([
        'user_login' => 'splitpro-transfer-c-' . $suffix,
        'user_pass' => wp_generate_password(24),
        'user_email' => 'splitpro-transfer-c-' . $suffix . '@example.test',
        'display_name' => 'Transfer member C',
        'role' => 'subscriber',
    ]);
    if (is_wp_error($memberB) || is_wp_error($memberC)) {
        throw new RuntimeException('Could not create transfer test users.');
    }
    $actorId = (int) $admin->ID;
    $memberB = (int) $memberB;
    $memberC = (int) $memberC;
    wp_set_current_user($actorId);

    $sourceId = splitpro_balance_transfer_test_group($actorId, 'Transfer source ' . $suffix, 'EUR');
    $targetId = splitpro_balance_transfer_test_group($actorId, 'Transfer target ' . $suffix, 'CHF');
    $usdTargetId = splitpro_balance_transfer_test_group($actorId, 'Transfer USD ' . $suffix, 'USD');
    try {
        foreach ([$sourceId, $targetId, $usdTargetId] as $groupId) {
            splitpro_balance_transfer_test_add_member($groupId, $actorId);
            splitpro_balance_transfer_test_add_member($groupId, $memberB);
        }
        splitpro_balance_transfer_test_add_member($sourceId, $memberC);
        splitpro_balance_transfer_test_add_member($targetId, $memberC);
        splitpro_balance_transfer_test_add_member($usdTargetId, $memberC);

        splitpro_balance_transfer_test_expense($sourceId, $actorId, [
            $actorId => 1100,
            $memberC => -1100,
        ], 'Source debt for transfer');
        splitpro_balance_transfer_test_expense($sourceId, $memberB, [
            $memberB => 4000,
            $memberC => -4000,
        ], 'Second source debt for transfer');
        // The lower-ID peer appears last before the transfer, and first after it.
        splitpro_balance_transfer_test_expense($targetId, $memberB, [
            $memberB => 1500,
            $actorId => -1500,
        ], 'Existing target debt');

        $balancesBefore = array_merge(
            splitpro_get_group_balance_rows($sourceId),
            splitpro_get_group_balance_rows($targetId),
        );
        $netBefore = splitpro_group_balances_net_by_person($balancesBefore);
        splitpro_balance_transfer_test_assert(!is_wp_error($netBefore), 'Could not calculate baseline personal balances.');

        $wpdb->update($wpdb->prefix . 'splitpro_expenses', ['currency' => 'USD'], ['group_id' => $sourceId]);
        $missingMember = splitpro_transfer_group_balance(splitpro_balance_transfer_test_request($sourceId, $usdTargetId));
        splitpro_balance_transfer_test_assert(
            is_wp_error($missingMember) && 'splitpro_balance_transfer_currency' === $missingMember->get_error_code(),
            'A foreign-currency balance was not blocked before writing entries.'
        );
        $wpdb->update($wpdb->prefix . 'splitpro_expenses', ['currency' => 'EUR'], ['group_id' => $sourceId]);
        splitpro_balance_transfer_test_assert(
            $balancesBefore === array_merge(splitpro_get_group_balance_rows($sourceId), splitpro_get_group_balance_rows($targetId)),
            'A rejected currency transfer changed a balance.'
        );

        $wpdb->delete($wpdb->prefix . 'splitpro_group_members', ['group_id' => $targetId, 'user_id' => $memberC], ['%d', '%d']);
        $membershipRejected = splitpro_transfer_group_balance(splitpro_balance_transfer_test_request($sourceId, $targetId));
        splitpro_balance_transfer_test_assert(
            is_wp_error($membershipRejected) && 'splitpro_balance_transfer_people_missing' === $membershipRejected->get_error_code(),
            'A transfer was allowed while a person with debt was missing from the target group.'
        );
        splitpro_balance_transfer_test_assert(
            $balancesBefore === array_merge(splitpro_get_group_balance_rows($sourceId), splitpro_get_group_balance_rows($targetId)),
            'A rejected membership transfer changed a balance.'
        );
        splitpro_balance_transfer_test_add_member($targetId, $memberC);

        $transferred = splitpro_transfer_group_balance(splitpro_balance_transfer_test_request($sourceId, $targetId));
        splitpro_balance_transfer_test_assert(!is_wp_error($transferred), 'Valid transfer failed: ' . (is_wp_error($transferred) ? $transferred->get_error_message() : ''));
        splitpro_balance_transfer_test_assert(true === $transferred['verified'], 'The transfer endpoint did not verify personal balances.');
        $sourceBalancesAfter = splitpro_get_group_balance_rows($sourceId);
        splitpro_balance_transfer_test_assert(
            is_array($sourceBalancesAfter) && !$sourceBalancesAfter,
            'The source group still has an open balance.'
        );
        $netAfter = splitpro_group_balances_net_by_person(array_merge(
            splitpro_get_group_balance_rows($sourceId),
            splitpro_get_group_balance_rows($targetId),
        ));
        splitpro_balance_transfer_test_assert(!is_wp_error($netAfter) && $netBefore === $netAfter, 'At least one person’s combined EUR balance changed.');
        splitpro_balance_transfer_test_assert(2 === (int) $transferred['transferred_balances'], 'Expected both independent source debts to transfer.');
        $entries = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}splitpro_expenses WHERE group_id IN (%d, %d) AND name = %s AND split_type = 'SETTLEMENT'",
            $sourceId,
            $targetId,
            'Umschuldung: Transfer source ' . $suffix . ' → Transfer target ' . $suffix
        ));
        splitpro_balance_transfer_test_assert(4 === $entries, 'Expected one settlement entry per balance in each group.');
        $repeated = splitpro_transfer_group_balance(splitpro_balance_transfer_test_request($sourceId, $targetId));
        splitpro_balance_transfer_test_assert(
            is_wp_error($repeated) && 'splitpro_balance_transfer_empty' === $repeated->get_error_code(),
            'A repeated transfer created duplicate settlement entries.'
        );
        echo "PASS: currency and membership guards; source cleared; {$transferred['transferred_balances']} debts represented by paired settlement entries; every combined personal balance preserved.\n";
    } finally {
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}splitpro_expenses WHERE group_id IN (%d, %d, %d)",
            $sourceId,
            $targetId,
            $usdTargetId
        ));
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}splitpro_audit_log WHERE group_id IN (%d, %d, %d)",
            $sourceId,
            $targetId,
            $usdTargetId
        ));
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}splitpro_groups WHERE id IN (%d, %d, %d)",
            $sourceId,
            $targetId,
            $usdTargetId
        ));
        if (!function_exists('wp_delete_user')) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
        }
        wp_delete_user($memberB);
        wp_delete_user($memberC);
        wp_set_current_user(0);
    }
}

try {
    splitpro_balance_transfer_test_run();
} catch (Throwable $exception) {
    fwrite(STDERR, 'FAIL: ' . $exception->getMessage() . "\n");
    exit(1);
}
