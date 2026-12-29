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

function splitpro_recurrence_test_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function splitpro_recurrence_test_request(int $groupId, string $expenseId, array $body = []): WP_REST_Request
{
    $request = new WP_REST_Request('PUT', '/splitpro/v1/groups/' . $groupId . '/expenses/' . $expenseId . '/series');
    $request->set_param('id', $groupId);
    $request->set_param('expense_id', $expenseId);
    $request->set_header('content-type', 'application/json');
    $request->set_body(wp_json_encode($body));
    return $request;
}

function splitpro_recurrence_series_audit_test(): void
{
    global $wpdb;
    $administrators = get_users(['role' => 'administrator', 'number' => 1]);
    $admin = $administrators[0] ?? null;
    if (!$admin instanceof WP_User) {
        throw new RuntimeException('A WordPress administrator is required for the recurring series test.');
    }
    wp_set_current_user((int) $admin->ID);
    $ownerId = (int) $admin->ID;
    $otherUserId = wp_insert_user([
        'user_login' => 'splitpro_series_test_' . wp_generate_password(8, false),
        'user_pass' => wp_generate_password(24),
        'user_email' => 'splitpro-series-' . wp_generate_password(8, false) . '@example.test',
        'role' => 'subscriber',
    ]);
    if (is_wp_error($otherUserId)) {
        throw new RuntimeException('Could not create the recurring series test member.');
    }
    $now = current_time('mysql', true);
    $groupId = 0;
    $rootId = wp_generate_uuid4();
    $firstId = null;
    $secondId = null;
    try {
        $wpdb->insert($wpdb->prefix . 'splitpro_groups', [
            'name' => 'Recurrence audit test ' . wp_generate_password(6, false),
            'default_currency' => 'EUR',
            'created_by' => $ownerId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $groupId = (int) $wpdb->insert_id;
        splitpro_recurrence_test_assert($groupId > 0, 'Could not create the recurring series test group.');
        foreach ([$ownerId, (int) $otherUserId] as $memberId) {
            splitpro_recurrence_test_assert(false !== $wpdb->insert($wpdb->prefix . 'splitpro_group_members', [
                'group_id' => $groupId,
                'user_id' => $memberId,
                'joined_at' => $now,
            ]), 'Could not add a recurring series test group member.');
        }
        $template = [
            'name' => 'Series original',
            'category' => 'general',
            'split_type' => 'EXACT',
            'paid_by' => $ownerId,
            'currency' => 'EUR',
            'amount' => 1000,
            'original_currency' => null,
            'original_amount' => null,
            'exchange_rate' => null,
            'exchange_rate_date' => null,
            'participants' => [
                ['user_id' => $ownerId, 'amount' => -500],
                ['user_id' => (int) $otherUserId, 'amount' => 500],
            ],
            'payers' => [['user_id' => $ownerId, 'amount' => 1000]],
        ];
        splitpro_recurrence_test_assert(false !== $wpdb->insert($wpdb->prefix . 'splitpro_expenses', [
            'id' => $rootId,
            'name' => 'Series original',
            'category' => 'general',
            'split_type' => 'EXACT',
            'group_id' => $groupId,
            'paid_by' => $ownerId,
            'added_by' => $ownerId,
            'currency' => 'EUR',
            'amount' => 1000,
            'expense_date' => '2025-12-15 00:00:00',
            'repeat_interval' => 'MONTHLY',
            'next_repeat' => '2026-01-15 00:00:00',
            'recurrence_template' => wp_json_encode($template),
            'created_at' => $now,
            'updated_at' => $now,
        ]), 'Could not create the recurring series root payment.');
        foreach ($template['participants'] as $participant) {
            splitpro_recurrence_test_assert(false !== $wpdb->insert($wpdb->prefix . 'splitpro_expense_participants', [
                'expense_id' => $rootId,
                'user_id' => $participant['user_id'],
                'amount' => $participant['amount'],
            ]), 'Could not create the recurring series split.');
        }
        splitpro_recurrence_test_assert(false !== $wpdb->insert($wpdb->prefix . 'splitpro_expense_payers', [
            'expense_id' => $rootId,
            'user_id' => $ownerId,
            'amount' => 1000,
        ]), 'Could not create recurring series payer details.');

        $created = splitpro_process_due_recurring_expenses('2026-01-15 00:00:00', $groupId);
        splitpro_recurrence_test_assert(1 === $created, 'The first scheduled payment was not created.');
        $firstId = (string) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}splitpro_expenses WHERE recurring_id = %s AND recurrence_at LIKE %s",
            $rootId,
            '2026-01-15%'
        ));
        splitpro_recurrence_test_assert('' !== $firstId, 'Could not find the latest generated payment.');
        $listRequest = new WP_REST_Request('GET');
        $listRequest->set_param('id', $groupId);
        $listed = splitpro_list_group_expenses($listRequest);
        $listedFirst = is_array($listed) ? array_values(array_filter($listed, static fn (array $row): bool => (string) $row['id'] === $firstId))[0] ?? null : null;
        splitpro_recurrence_test_assert(is_array($listedFirst) && true === $listedFirst['series_active'], 'The latest payment did not expose its active series in the payment list.');

        // The series can be opened from an occurrence; GET resolves it to the shared template.
        $fromLatest = splitpro_get_recurring_series(splitpro_recurrence_test_request($groupId, $firstId));
        splitpro_recurrence_test_assert(!is_wp_error($fromLatest) && (string) $fromLatest['id'] === $rootId, 'Opening the series from an occurrence did not resolve its root.');
        $updatedTemplate = array_merge($template, [
            'name' => 'Series updated',
            'amount' => 2000,
            'payers' => [['user_id' => $ownerId, 'amount' => 2000]],
            'participants' => [
                ['user_id' => $ownerId, 'amount' => -1000],
                ['user_id' => (int) $otherUserId, 'amount' => 1000],
            ],
            'repeat_interval' => 'MONTHLY',
            'next_repeat' => '2026-02-15',
        ]);
        $updated = splitpro_update_recurring_series(splitpro_recurrence_test_request($groupId, $rootId, $updatedTemplate));
        splitpro_recurrence_test_assert(!is_wp_error($updated), 'Could not update the recurring series from its latest payment.');
        $created = splitpro_process_due_recurring_expenses('2026-02-15 00:00:00', $groupId);
        splitpro_recurrence_test_assert(1 === $created, 'The next payment did not use the updated recurring template.');
        $second = $wpdb->get_row($wpdb->prepare(
            "SELECT id, name, amount FROM {$wpdb->prefix}splitpro_expenses WHERE recurring_id = %s AND recurrence_at LIKE %s",
            $rootId,
            '2026-02-15%'
        ), ARRAY_A);
        splitpro_recurrence_test_assert(is_array($second) && 'Series updated' === $second['name'] && 2000 === (int) $second['amount'], 'The next occurrence did not use the edited series values.');
        $secondId = (string) $second['id'];
        splitpro_recurrence_test_assert('Series original' === $wpdb->get_var($wpdb->prepare("SELECT name FROM {$wpdb->prefix}splitpro_expenses WHERE id = %s", $rootId)), 'Editing the series changed its original historical payment.');
        splitpro_recurrence_test_assert('Series original' === $wpdb->get_var($wpdb->prepare("SELECT name FROM {$wpdb->prefix}splitpro_expenses WHERE id = %s", $firstId)), 'Editing the series changed an older occurrence.');
        $paymentAuditRequest = new WP_REST_Request('GET');
        $paymentAuditRequest->set_param('id', $groupId);
        $paymentAuditRequest->set_param('expense_id', $firstId);
        $paymentAudit = splitpro_list_group_audit_log($paymentAuditRequest);
        splitpro_recurrence_test_assert(
            is_array($paymentAudit) && 1 === count(array_filter($paymentAudit, static fn (array $event): bool => 'recurring_series_updated' === $event['action'])),
            'The payment history for the latest occurrence did not show the series edit.'
        );

        $activeRootDelete = splitpro_delete_expense((function () use ($groupId, $rootId): WP_REST_Request {
            $request = new WP_REST_Request('DELETE');
            $request->set_param('id', $groupId);
            $request->set_param('expense_id', $rootId);
            $request->set_param('comment', 'Stop series first');
            return $request;
        })());
        splitpro_recurrence_test_assert(is_wp_error($activeRootDelete) && 409 === $activeRootDelete->get_error_data()['status'], 'Deleting an active series root was not blocked.');

        $stop = splitpro_update_recurring_series(splitpro_recurrence_test_request($groupId, $rootId, ['repeat_interval' => '']));
        splitpro_recurrence_test_assert(!is_wp_error($stop) && true === $stop['historical_payments_preserved'], 'Stopping the series did not preserve its history.');
        splitpro_recurrence_test_assert(0 === splitpro_process_due_recurring_expenses('2026-06-15 00:00:00', $groupId), 'A payment was created after the series ended.');
        splitpro_recurrence_test_assert('Series original' === $wpdb->get_var($wpdb->prepare("SELECT name FROM {$wpdb->prefix}splitpro_expenses WHERE id = %s", $firstId)), 'Stopping the series removed an old payment.');
        splitpro_recurrence_test_assert('Series updated' === $wpdb->get_var($wpdb->prepare("SELECT name FROM {$wpdb->prefix}splitpro_expenses WHERE id = %s", $secondId)), 'Stopping the series removed its latest payment.');
        $listed = splitpro_list_group_expenses($listRequest);
        $listedFirst = is_array($listed) ? array_values(array_filter($listed, static fn (array $row): bool => (string) $row['id'] === $firstId))[0] ?? null : null;
        splitpro_recurrence_test_assert(is_array($listedFirst) && false === $listedFirst['series_active'], 'The payment list did not reflect the ended series.');

        $withoutComment = new WP_REST_Request('DELETE');
        $withoutComment->set_param('id', $groupId);
        $withoutComment->set_param('expense_id', $firstId);
        $missingReason = splitpro_delete_expense($withoutComment);
        splitpro_recurrence_test_assert(is_wp_error($missingReason) && 400 === $missingReason->get_error_data()['status'], 'Deleting one occurrence did not require a comment.');
        $deleteOne = new WP_REST_Request('DELETE');
        $deleteOne->set_param('id', $groupId);
        $deleteOne->set_param('expense_id', $firstId);
        $deleteOne->set_param('comment', 'Duplicate receipt, removed this payment only');
        $deleted = splitpro_delete_expense($deleteOne);
        splitpro_recurrence_test_assert(!is_wp_error($deleted) && 'single_payment' === $deleted['scope'], 'The delete result did not identify a single payment.');
        splitpro_recurrence_test_assert(null !== $wpdb->get_var($wpdb->prepare("SELECT deleted_at FROM {$wpdb->prefix}splitpro_expenses WHERE id = %s", $firstId)), 'The selected occurrence was not soft deleted.');
        splitpro_recurrence_test_assert(null === $wpdb->get_var($wpdb->prepare("SELECT deleted_at FROM {$wpdb->prefix}splitpro_expenses WHERE id = %s", $secondId)), 'Deleting one occurrence removed a different payment.');
        $audit = $wpdb->get_results($wpdb->prepare(
            "SELECT action, comment FROM {$wpdb->prefix}splitpro_audit_log WHERE group_id = %d AND expense_id IN (%s, %s) ORDER BY id",
            $groupId,
            $rootId,
            $firstId
        ), ARRAY_A);
        $actions = array_column(is_array($audit) ? $audit : [], 'action');
        splitpro_recurrence_test_assert(in_array('recurrence_created', $actions, true) && in_array('recurring_series_updated', $actions, true) && in_array('recurrence_stopped', $actions, true) && in_array('payment_deleted', $actions, true), 'The recurring series audit trail is incomplete.');
        $deleteAudit = array_values(array_filter($audit, static fn (array $row): bool => 'payment_deleted' === $row['action']));
        splitpro_recurrence_test_assert(isset($deleteAudit[0]) && 'Duplicate receipt, removed this payment only' === $deleteAudit[0]['comment'], 'The required deletion comment was not stored in the audit log.');
        echo "PASS: series edits from the latest occurrence affect future payments only; stopping preserves history; deletion is single-payment, commented, and audited.\n";
    } finally {
        if ($groupId > 0) {
            $ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$wpdb->prefix}splitpro_expenses WHERE group_id = %d", $groupId));
            foreach (['splitpro_expense_notes', 'splitpro_expense_attachments', 'splitpro_expense_payers', 'splitpro_expense_participants'] as $suffix) {
                if ($ids) {
                    $marks = implode(',', array_fill(0, count($ids), '%s'));
                    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}{$suffix} WHERE expense_id IN ({$marks})", $ids));
                }
            }
            foreach (['splitpro_audit_log', 'splitpro_group_default_splits', 'splitpro_group_members'] as $suffix) {
                $wpdb->delete($wpdb->prefix . $suffix, ['group_id' => $groupId]);
            }
            $wpdb->delete($wpdb->prefix . 'splitpro_expenses', ['group_id' => $groupId]);
            $wpdb->delete($wpdb->prefix . 'splitpro_groups', ['id' => $groupId]);
        }
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user((int) $otherUserId);
    }
}

try {
    splitpro_recurrence_series_audit_test();
} catch (Throwable $exception) {
    fwrite(STDERR, 'FAIL: ' . $exception->getMessage() . "\n");
    exit(1);
}
