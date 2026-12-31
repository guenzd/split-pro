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

function splitpro_test_request(string $method, string $path, array $body = []): WP_REST_Response
{
    $request = new WP_REST_Request($method, $path);
    if ('GET' === $method) {
        $request->set_query_params($body);
    } else {
        $request->set_body_params($body);
    }
    $response = rest_do_request($request);
    if (is_wp_error($response)) {
        throw new RuntimeException($response->get_error_message());
    }
    return $response;
}

function splitpro_test_expect_status(WP_REST_Response $response, int $expected, string $label): array
{
    if ($response->get_status() !== $expected) {
        throw new RuntimeException($label . ': expected HTTP ' . $expected . ', got ' . $response->get_status() . ' ' . wp_json_encode($response->get_data()));
    }
    $data = $response->get_data();
    return is_array($data) ? $data : [];
}

function splitpro_test_user(string $suffix): int
{
    $value = wp_insert_user([
        'user_login' => 'splitpro_test_' . $suffix . '_' . wp_generate_password(8, false, false),
        'user_pass' => wp_generate_password(24),
        'user_email' => 'splitpro-' . $suffix . '-' . wp_generate_password(8, false, false) . '@example.test',
        'role' => 'subscriber',
    ]);
    if (is_wp_error($value)) {
        throw new RuntimeException($value->get_error_message());
    }
    return (int) $value;
}

function splitpro_test_archive_race(int $groupId, int $adminId, int $memberId): void
{
    global $wpdb;
    $groups = $wpdb->prefix . 'splitpro_groups';
    $wpdb->query('START TRANSACTION');
    $locked = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$groups} WHERE id = %d FOR UPDATE",
        $groupId
    ));
    if (!$locked) {
        $wpdb->query('ROLLBACK');
        throw new RuntimeException('Could not lock group for concurrency test.');
    }

    $process = proc_open(
        [PHP_BINARY, __FILE__, 'concurrent-writer', (string) $groupId, (string) $adminId, (string) $memberId],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        $wpdb->query('ROLLBACK');
        throw new RuntimeException('Could not start concurrent REST writer.');
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    $stdout = '';
    $deadline = microtime(true) + 10;
    while (!str_contains($stdout, "READY\n") && microtime(true) < $deadline) {
        $stdout .= stream_get_contents($pipes[1]);
        usleep(10000);
    }
    if (!str_contains($stdout, "READY\n")) {
        $wpdb->query('ROLLBACK');
        proc_terminate($process);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        throw new RuntimeException('Concurrent writer did not reach the REST request.');
    }

    usleep(250000);
    $processStatus = proc_get_status($process);
    if (!$processStatus['running']) {
        $stderr = stream_get_contents($pipes[2]);
        $wpdb->query('ROLLBACK');
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        throw new RuntimeException('Concurrent writer did not wait for the group lock. ' . $stdout . $stderr);
    }

    $updated = $wpdb->update($groups, [
        'archived_at' => current_time('mysql', true),
        'updated_at' => current_time('mysql', true),
    ], ['id' => $groupId]);
    if (false === $updated) {
        $wpdb->query('ROLLBACK');
        proc_terminate($process);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        throw new RuntimeException('Could not archive group during concurrency test.');
    }
    $wpdb->query('COMMIT');
    stream_set_blocking($pipes[1], true);
    $stdout .= stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    $lines = array_values(array_filter(array_map('trim', explode("\n", $stdout))));
    if ('409' !== end($lines)) {
        throw new RuntimeException('Concurrent expense write was not rejected after archive: ' . $stdout . $stderr);
    }
}

global $wpdb;
$adminId = get_current_user_id() ?: (int) (getenv('SPLITPRO_TEST_ADMIN_ID') ?: 1);
wp_set_current_user($adminId);
if ($adminId < 1 || !user_can($adminId, 'manage_options')) {
    fwrite(STDERR, "Run this test as a WordPress administrator.\n");
    exit(2);
}

if (($GLOBALS['argv'][1] ?? '') === 'concurrent-writer') {
    $groupId = (int) ($GLOBALS['argv'][2] ?? 0);
    $adminId = (int) ($GLOBALS['argv'][3] ?? 0);
    $memberId = (int) ($GLOBALS['argv'][4] ?? 0);
    wp_set_current_user($adminId);
    fwrite(STDOUT, "READY\n");
    fflush(STDOUT);
    $response = splitpro_test_request('POST', '/splitpro/v1/groups/' . $groupId . '/expenses', [
        'name' => 'Concurrent write',
        'currency' => 'EUR',
        'paid_by' => $adminId,
        'amount' => '0',
        'participants' => [
            ['user_id' => $adminId, 'amount' => '0'],
            ['user_id' => $memberId, 'amount' => '0'],
        ],
    ]);
    echo $response->get_status() . "\n";
    exit(0);
}

$groupId = 0;
$groupIds = [];
$users = [];
try {
    $memberId = splitpro_test_user('member');
    update_user_meta($memberId, 'nickname', 'SplitPro Spitzname');
    $users[] = $memberId;
    $removableId = splitpro_test_user('removable');
    $users[] = $removableId;
    $outsiderId = splitpro_test_user('outsider');
    $users[] = $outsiderId;

    $group = splitpro_test_expect_status(
        splitpro_test_request('POST', '/splitpro/v1/groups', ['name' => 'REST lifecycle test']),
        200,
        'create group'
    );
    if ('EUR' !== $group['default_currency']) {
        throw new RuntimeException('Groups without a supplied currency must default to EUR.');
    }
    $groupId = (int) $group['id'];
    $groupIds[] = $groupId;
    global $wpdb;
    $wpdb->update($wpdb->prefix . 'splitpro_groups', ['default_currency' => null], ['id' => $groupId]);
    $listedGroups = splitpro_test_expect_status(splitpro_test_request('GET', '/splitpro/v1/groups'), 200, 'list groups');
    $listedGroup = array_values(array_filter($listedGroups, static fn (array $candidate): bool => (int) $candidate['id'] === $groupId))[0] ?? null;
    if (!$listedGroup || 'EUR' !== $listedGroup['default_currency']) {
        throw new RuntimeException('Existing groups without a currency must be normalized to EUR.');
    }
    if (null !== $wpdb->get_var($wpdb->prepare("SELECT default_currency FROM {$wpdb->prefix}splitpro_groups WHERE id = %d", $groupId))) {
        throw new RuntimeException('Listing groups unexpectedly wrote to the database.');
    }
    $targetGroup = splitpro_test_expect_status(
        splitpro_test_request('POST', '/splitpro/v1/groups', ['name' => 'Move target', 'default_currency' => 'EUR']),
        200,
        'create move target group'
    );
    $targetGroupId = (int) $targetGroup['id'];
    $groupIds[] = $targetGroupId;
    splitpro_test_expect_status(
        splitpro_test_request('POST', '/splitpro/v1/groups/' . $groupId . '/members', ['wordpress_user_id' => $memberId]),
        200,
        'add member'
    );
    splitpro_test_expect_status(
        splitpro_test_request('POST', '/splitpro/v1/groups/' . $groupId . '/members', ['wordpress_user_id' => $removableId]),
        200,
        'add removable member'
    );
    $knownPath = '/splitpro/v1/groups/' . $targetGroupId . '/known-members';
    $known = splitpro_test_expect_status(splitpro_test_request('GET', $knownPath), 200, 'list known members');
    $knownById = array_column($known, null, 'id');
    if (($knownById[$memberId] ?? null) !== ['id' => $memberId, 'display_name' => 'SplitPro Spitzname'] || isset($knownById[$outsiderId])) {
        throw new RuntimeException('Known-member lookup did not restrict results to shared members or exposed account details.');
    }
    splitpro_test_expect_status(
        splitpro_test_request('POST', '/splitpro/v1/groups/' . $targetGroupId . '/members', ['known_user_id' => $outsiderId]),
        404,
        'block adding unknown member by directory ID'
    );
    wp_set_current_user($outsiderId);
    splitpro_test_expect_status(splitpro_test_request('GET', $knownPath), 403, 'block directory for non-manager');
    foreach (['payments', 'log'] as $view) {
        $activityRequest = new WP_REST_Request('GET', '/splitpro/v1/me/activity');
        $activityRequest->set_query_params(['view' => $view]);
        $activity = splitpro_test_expect_status(
            rest_do_request($activityRequest),
            200,
            'list activity for outsider'
        );
        if ([] !== $activity['items']) {
            throw new RuntimeException('Global activity exposed another group.');
        }
    }
    wp_set_current_user($adminId);
    $expensePath = '/splitpro/v1/groups/' . $groupId . '/expenses';
    $expenseTable = $wpdb->prefix . 'splitpro_expenses';
    $now = current_time('mysql', true);
    for ($index = 0; $index < 100; $index++) {
        $createdAt = gmdate('Y-m-d H:i:s', time() - ($index * DAY_IN_SECONDS));
        if (false === $wpdb->insert($expenseTable, [
            'id' => wp_generate_uuid4(),
            'name' => 'History pagination filler ' . $index,
            'group_id' => $groupId,
            'paid_by' => $adminId,
            'added_by' => $adminId,
            'currency' => 'EUR',
            'amount' => 0,
            'expense_date' => $createdAt,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])) {
            throw new RuntimeException('Could not create search pagination fixtures.');
        }
    }
    $historicalExpenseId = wp_generate_uuid4();
    $historicalDate = gmdate('Y-m-d H:i:s', time() - (10 * YEAR_IN_SECONDS));
    if (false === $wpdb->insert($expenseTable, [
        'id' => $historicalExpenseId,
        'name' => 'Historical search target',
        'group_id' => $groupId,
        'paid_by' => $adminId,
        'added_by' => $adminId,
        'currency' => 'EUR',
        'amount' => 0,
        'expense_date' => $historicalDate,
        'created_at' => $historicalDate,
        'updated_at' => $historicalDate,
    ])) {
        throw new RuntimeException('Could not create historical search fixture.');
    }
    $initialExpenses = splitpro_test_expect_status(
        splitpro_test_request('GET', $expensePath),
        200,
        'list recent expenses'
    );
    if (100 !== count($initialExpenses) || in_array($historicalExpenseId, array_column($initialExpenses, 'id'), true)) {
        throw new RuntimeException('Historical search fixture should be outside the initial 100 expense results.');
    }
    $searchRequest = new WP_REST_Request('GET', $expensePath);
    $searchRequest->set_param('id', $groupId);
    $searchRequest->set_param('search', 'Historical search target');
    $historicalSearchResults = splitpro_list_group_expenses($searchRequest);
    if (is_wp_error($historicalSearchResults) || 1 !== count($historicalSearchResults) || $historicalExpenseId !== $historicalSearchResults[0]['id']) {
        throw new RuntimeException('Search must find a matching expense outside the initial 100 results.');
    }
    $validExpense = [
        'name' => 'Validation test',
        'currency' => 'EUR',
        'paid_by' => $adminId,
        'amount' => '1000',
        'participants' => [
            ['user_id' => $adminId, 'amount' => '500'],
            ['user_id' => $memberId, 'amount' => '-500'],
        ],
    ];
    $unbalancedExpense = $validExpense;
    $unbalancedExpense['participants'][1]['amount'] = '-499';
    splitpro_test_expect_status(splitpro_test_request('POST', $expensePath, $unbalancedExpense), 400, 'reject unbalanced participant totals');
    $duplicateParticipantExpense = $validExpense;
    $duplicateParticipantExpense['participants'][1]['user_id'] = $adminId;
    splitpro_test_expect_status(splitpro_test_request('POST', $expensePath, $duplicateParticipantExpense), 400, 'reject duplicate participants');
    $invalidPayerExpense = $validExpense;
    $invalidPayerExpense['payers'] = [
        ['user_id' => $adminId, 'amount' => '500'],
        ['user_id' => $memberId, 'amount' => '400'],
    ];
    splitpro_test_expect_status(splitpro_test_request('POST', $expensePath, $invalidPayerExpense), 400, 'reject payer totals that differ from payment amount');
    $invalidShares = $validExpense;
    $invalidShares['participants'][0]['amount'] = (string) ((int) $validExpense['amount'] + 1);
    $invalidShares['participants'][1]['amount'] = (string) (-((int) $validExpense['amount'] + 1));
    $invalidShares = splitpro_test_expect_status(splitpro_test_request('POST', $expensePath, $invalidShares), 400, 'reject shares outside the expense amount');
    if ('splitpro_invalid_expense_shares' !== ($invalidShares['code'] ?? null)) {
        throw new RuntimeException('An invalid share did not return the correct error.');
    }

    $nonmemberExpense = $validExpense;
    $nonmemberExpense['participants'][1]['user_id'] = $outsiderId;
    splitpro_test_expect_status(splitpro_test_request('POST', $expensePath, $nonmemberExpense), 403, 'reject nonmember participants');
    $memberList = splitpro_test_expect_status(
        splitpro_test_request('GET', '/splitpro/v1/groups/' . $groupId . '/members'),
        200,
        'list group members with removal eligibility'
    );
    $removableMember = array_values(array_filter($memberList, static fn (array $member): bool => (int) $member['id'] === $removableId))[0] ?? null;
    if (!$removableMember || true !== ($removableMember['can_remove'] ?? null)) {
        throw new RuntimeException('Settled member was not marked as removable.');
    }
    splitpro_test_archive_race($groupId, $adminId, $memberId);
    splitpro_test_expect_status(splitpro_test_request('POST', '/splitpro/v1/groups/' . $groupId . '/restore'), 200, 'restore after concurrent archive race');
    $movable = splitpro_test_expect_status(splitpro_test_request('POST', '/splitpro/v1/groups/' . $groupId . '/expenses', [
        'name' => 'Movable expense',
        'currency' => 'EUR',
        'paid_by' => $adminId,
        'amount' => '0',
        'participants' => [
            ['user_id' => $adminId, 'amount' => '0'],
            ['user_id' => $removableId, 'amount' => '0'],
        ],
    ]), 200, 'create movable expense');
    $movePath = '/splitpro/v1/groups/' . $groupId . '/expenses/' . $movable['id'] . '/move';
    $moveBlocked = splitpro_test_request('POST', $movePath, ['target_group_id' => $targetGroupId]);
    splitpro_test_expect_status($moveBlocked, 409, 'block move until all participants join target');
    splitpro_test_expect_status(
        splitpro_test_request('POST', '/splitpro/v1/groups/' . $targetGroupId . '/members', ['wordpress_user_email' => get_userdata($removableId)->user_email]),
        200,
        'add expense participant to target group'
    );
    $moved = splitpro_test_expect_status(
        splitpro_test_request('POST', $movePath, ['target_group_id' => $targetGroupId]),
        200,
        'move expense'
    );
    if (empty($moved['moved']) || (int) $moved['target_group_id'] !== $targetGroupId) {
        throw new RuntimeException('Expense move did not return the destination group.');
    }
    foreach ([$groupId, $targetGroupId] as $auditGroupId) {
        $moveLog = splitpro_test_expect_status(
            splitpro_test_request('GET', '/splitpro/v1/groups/' . $auditGroupId . '/activity'),
            200,
            'load move audit'
        );
        if (!array_filter($moveLog, static fn (array $entry): bool =>
            'expense_moved' === $entry['action'] && $movable['id'] === $entry['expense_id'] && $targetGroupId === $entry['expense_group_id'])) {
            throw new RuntimeException('The moved expense is missing from a group audit log.');
        }
    }

    wp_set_current_user($memberId);
    splitpro_test_expect_status(
        splitpro_test_request('PATCH', '/splitpro/v1/groups/' . $groupId, ['name' => 'Member must not edit']),
        403,
        'block non-manager group edit'
    );
    wp_set_current_user($adminId);
    $updated = splitpro_test_expect_status(
        splitpro_test_request('PATCH', '/splitpro/v1/groups/' . $groupId, ['name' => 'Renamed REST lifecycle', 'default_currency' => 'USD']),
        200,
        'update group'
    );
    if ('Renamed REST lifecycle' !== $updated['name'] || 'USD' !== $updated['default_currency']) {
        throw new RuntimeException('Group update did not persist its name and currency.');
    }

    $expenseBody = [
        'name' => 'Open member balance',
        'currency' => 'USD',
        'paid_by' => $adminId,
        'amount' => '1000',
        'participants' => [
            ['user_id' => $adminId, 'amount' => '1000'],
            ['user_id' => $memberId, 'amount' => '-1000'],
        ],
    ];
    splitpro_test_expect_status(splitpro_test_request('POST', '/splitpro/v1/groups/' . $groupId . '/expenses', $expenseBody), 200, 'create open balance');
    $memberListWithBalance = splitpro_test_expect_status(
        splitpro_test_request('GET', '/splitpro/v1/groups/' . $groupId . '/members'),
        200,
        'list group members with open balance'
    );
    $memberWithBalance = array_values(array_filter($memberListWithBalance, static fn (array $member): bool => (int) $member['id'] === $memberId))[0] ?? null;
    if ('SplitPro Spitzname' !== ($memberWithBalance['display_name'] ?? null)) {
        throw new RuntimeException('WordPress nickname was not used for a group member.');
    }
    if (!$memberWithBalance || false !== ($memberWithBalance['can_remove'] ?? null)) {
        throw new RuntimeException('Member with an open balance was marked as removable.');
    }
    $removeBlocked = splitpro_test_request('DELETE', '/splitpro/v1/groups/' . $groupId . '/members/' . $memberId);
    splitpro_test_expect_status($removeBlocked, 409, 'block member removal with open balance');
    if ('splitpro_member_has_balance' !== ($removeBlocked->get_data()['code'] ?? null)) {
        throw new RuntimeException('Open-balance removal returned an unexpected error.');
    }

    wp_set_current_user($memberId);
    $leaveBlocked = splitpro_test_request('POST', '/splitpro/v1/groups/' . $groupId . '/leave');
    splitpro_test_expect_status($leaveBlocked, 409, 'block leaving with open balance');
    wp_set_current_user($adminId);

    splitpro_test_expect_status(splitpro_test_request('POST', '/splitpro/v1/groups/' . $groupId . '/expenses', [
        'name' => 'Settlement',
        'currency' => 'USD',
        'split_type' => 'SETTLEMENT',
        'paid_by' => $memberId,
        'amount' => '1000',
        'participants' => [
            ['user_id' => $adminId, 'amount' => '-1000'],
            ['user_id' => $memberId, 'amount' => '1000'],
        ],
    ]), 200, 'settle member balance');
    wp_set_current_user($memberId);
    splitpro_test_expect_status(splitpro_test_request('POST', '/splitpro/v1/groups/' . $groupId . '/leave'), 200, 'leave after settlement');
    wp_set_current_user($adminId);

    $historicalExpenses = splitpro_test_expect_status(
        splitpro_test_request('GET', '/splitpro/v1/groups/' . $groupId . '/expenses'),
        200,
        'list expenses after member left'
    );
    $settlements = array_values(array_filter($historicalExpenses, static fn (array $expense): bool => 'Settlement' === $expense['name']));
    if ('SplitPro Spitzname' !== ($settlements[0]['payers'][0]['display_name'] ?? null)) {
        throw new RuntimeException('WordPress nickname was not used for a former member in expense history.');
    }

    splitpro_test_expect_status(splitpro_test_request('DELETE', '/splitpro/v1/groups/' . $groupId . '/members/' . $removableId), 200, 'remove settled member');
    $creatorLeave = splitpro_test_request('POST', '/splitpro/v1/groups/' . $groupId . '/leave');
    splitpro_test_expect_status($creatorLeave, 409, 'prevent creator leaving');

    splitpro_test_expect_status(splitpro_test_request('DELETE', '/splitpro/v1/groups/' . $groupId), 200, 'archive group');
    $archivedWrite = splitpro_test_request('POST', '/splitpro/v1/groups/' . $groupId . '/expenses', []);
    splitpro_test_expect_status($archivedWrite, 409, 'block writes in archived group');
    splitpro_test_expect_status(
        splitpro_test_request('PATCH', '/splitpro/v1/groups/' . $groupId, ['name' => 'Archived edit']),
        409,
        'block updates in archived group'
    );
    $archivedAdd = splitpro_test_request('POST', '/splitpro/v1/groups/' . $groupId . '/members', ['wordpress_user_id' => $memberId]);
    splitpro_test_expect_status($archivedAdd, 409, 'block membership changes in archived group');
    splitpro_test_expect_status(splitpro_test_request('POST', '/splitpro/v1/groups/' . $groupId . '/restore'), 200, 'restore group');

    $recurrenceGroup = splitpro_test_expect_status(splitpro_test_request('POST', '/splitpro/v1/groups', [
        'name' => 'Recurring REST lifecycle',
        'default_currency' => 'EUR',
    ]), 200, 'create recurring test group');
    $recurrenceGroupId = (int) $recurrenceGroup['id'];
    $groupIds[] = $recurrenceGroupId;
    splitpro_test_expect_status(splitpro_test_request('POST', '/splitpro/v1/groups/' . $recurrenceGroupId . '/members', ['wordpress_user_id' => $memberId]), 200, 'add recurring test member');
    $recurring = splitpro_test_expect_status(splitpro_test_request('POST', '/splitpro/v1/groups/' . $recurrenceGroupId . '/expenses', [
        'name' => 'Monthly recurring payment',
        'currency' => 'EUR',
        'paid_by' => $adminId,
        'amount' => '2400',
        'repeat_interval' => 'MONTHLY',
        'next_repeat' => '2026-01-15T12:00:00Z',
        'participants' => [
            ['user_id' => $adminId, 'amount' => '2400'],
            ['user_id' => $memberId, 'amount' => '-2400'],
        ],
    ]), 200, 'create monthly recurring expense');
    $parentExpenseId = (string) $recurring['id'];
    $createdOccurrences = splitpro_process_due_recurring_expenses('2026-03-20T12:00:00Z', $recurrenceGroupId);
    if (is_wp_error($createdOccurrences) || 3 !== $createdOccurrences) {
        throw new RuntimeException('Monthly recurring expense did not create its three due occurrences.');
    }
    $duplicateOccurrences = splitpro_process_due_recurring_expenses('2026-03-20T12:00:00Z', $recurrenceGroupId);
    if (is_wp_error($duplicateOccurrences) || 0 !== $duplicateOccurrences) {
        throw new RuntimeException('A repeated cron run created duplicate occurrences.');
    }
    $occurrenceCount = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}splitpro_expenses WHERE recurring_id = %s",
        $parentExpenseId
    ));
    $nextRepeat = $wpdb->get_var($wpdb->prepare(
        "SELECT next_repeat FROM {$wpdb->prefix}splitpro_expenses WHERE id = %s",
        $parentExpenseId
    ));
    if (3 !== $occurrenceCount || '2026-04-15 12:00:00.000000' !== $nextRepeat) {
        throw new RuntimeException('Recurring occurrences or next run date were not persisted correctly.');
    }
    $monthEnd = splitpro_next_recurrence_date(new DateTimeImmutable('2026-01-31 12:00:00', new DateTimeZone('UTC')), 'MONTHLY');
    if (is_wp_error($monthEnd) || '2026-02-28' !== $monthEnd->format('Y-m-d')) {
        throw new RuntimeException('Monthly recurrence did not clamp correctly at month end.');
    }

    $seriesPath = '/splitpro/v1/groups/' . $recurrenceGroupId . '/expenses';
    splitpro_test_expect_status(splitpro_test_request('POST', '/splitpro/v1/groups/' . $recurrenceGroupId . '/members', ['wordpress_user_id' => $removableId]), 200, 'add member to recurrence group');
    $inactiveSeries = splitpro_test_expect_status(splitpro_test_request('POST', $seriesPath, [
        'name' => 'Series with removed member',
        'currency' => 'EUR',
        'paid_by' => $adminId,
        'amount' => '100',
        'expense_date' => '2026-01-30',
        'repeat_interval' => 'MONTHLY',
        'next_repeat' => '2026-02-27',
        'participants' => [
            ['user_id' => $adminId, 'amount' => '0'],
            ['user_id' => $removableId, 'amount' => '0'],
        ],
    ]), 200, 'create series with removable member');
    splitpro_test_expect_status(splitpro_test_request('DELETE', '/splitpro/v1/groups/' . $recurrenceGroupId . '/members/' . $removableId), 200, 'remove settled series member');
    $monthEndSeries = splitpro_test_expect_status(splitpro_test_request('POST', $seriesPath, [
        'name' => 'Month-end series',
        'currency' => 'EUR',
        'paid_by' => $adminId,
        'amount' => '100',
        'expense_date' => '2026-01-31',
        'repeat_interval' => 'MONTHLY',
        'next_repeat' => '2026-02-28',
        'participants' => [
            ['user_id' => $adminId, 'amount' => '50'],
            ['user_id' => $memberId, 'amount' => '-50'],
        ],
    ]), 200, 'create month-end series');
    splitpro_process_due_recurring_expenses('2026-03-31T12:00:00Z', $recurrenceGroupId);
    $dates = $wpdb->get_col($wpdb->prepare(
        "SELECT DATE(expense_date) FROM {$wpdb->prefix}splitpro_expenses WHERE recurring_id = %s ORDER BY expense_date",
        $monthEndSeries['id']
    ));
    $inactiveCount = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}splitpro_expenses WHERE recurring_id = %s",
        $inactiveSeries['id']
    ));
    if (['2026-02-28', '2026-03-31'] !== $dates || 0 !== (int) $inactiveCount) {
        throw new RuntimeException('A blocked series interfered with a valid series or the month end shifted.');
    }
    $lastExpenseId = '';
    for ($index = 0; $index < 101; ++$index) {
        $lastExpenseId = wp_generate_uuid4();
        if (false === $wpdb->insert($wpdb->prefix . 'splitpro_expenses', [
            'id' => $lastExpenseId, 'name' => 'Pagination fixture', 'group_id' => $recurrenceGroupId,
            'paid_by' => $adminId, 'added_by' => $adminId, 'currency' => 'EUR', 'amount' => 100,
            'expense_date' => '2026-03-01 00:00:00', 'created_at' => '2026-03-01 00:00:00',
            'updated_at' => '2026-03-01 00:00:00',
        ])) {
            throw new RuntimeException('Could not create pagination fixture.');
        }
    }
    for ($index = 0; $index < 31; ++$index) {
        $note = $wpdb->insert($wpdb->prefix . 'splitpro_expense_notes', [
            'expense_id' => $lastExpenseId, 'user_id' => $adminId, 'author_name' => 'Fixture',
            'body' => 'Fixture comment', 'created_at' => '2026-03-01 00:00:00',
        ]);
        $receipt = $wpdb->insert($wpdb->prefix . 'splitpro_expense_attachments', [
            'expense_id' => $lastExpenseId, 'uploaded_by' => $adminId, 'original_name' => 'fixture.pdf',
            'mime_type' => 'application/pdf', 'file_size' => 1, 'file_data' => 'x',
            'created_at' => '2026-03-01 00:00:00',
        ]);
        if (false === $note || false === $receipt) {
            throw new RuntimeException('Could not create receipt or comment fixture.');
        }
    }
    foreach ([
        [$seriesPath, ['search' => 'Pagination fixture'], 100],
        ["{$seriesPath}/{$lastExpenseId}/attachments", [], 30],
        ["{$seriesPath}/{$lastExpenseId}/comments", [], 30],
    ] as [$path, $params, $limit]) {
        $pageOne = splitpro_test_expect_status(splitpro_test_request('GET', $path, $params), 200, 'first paginated result');
        $pageTwo = splitpro_test_expect_status(splitpro_test_request('GET', $path, $params + ['offset' => $limit]), 200, 'second paginated result');
        if ($limit !== count($pageOne) || 1 !== count($pageTwo) || array_intersect(array_column($pageOne, 'id'), array_column($pageTwo, 'id'))) {
            throw new RuntimeException('Pagination did not return disjoint bounded pages.');
        }
    }
    wp_set_current_user($outsiderId);
    $restrictedGroup = splitpro_test_expect_status(splitpro_test_request('POST', '/splitpro/v1/groups', ['name' => 'Restricted invitations']), 200, 'create group as non-admin');
    $groupIds[] = (int) $restrictedGroup['id'];
    $memberPath = '/splitpro/v1/groups/' . $restrictedGroup['id'] . '/members';
    splitpro_test_expect_status(splitpro_test_request('POST', $memberPath, ['wordpress_user_id' => $adminId]), 403, 'block arbitrary ID for group owner');
    splitpro_test_expect_status(splitpro_test_request('POST', $memberPath, [
        'wordpress_user_email' => 'restricted-fixture@example.test',
        'create_account' => true,
    ]), 403, 'block user creation for group owner');
    wp_set_current_user($adminId);

    echo "PASS: concurrent archive/write guard, expense reassignment, group update, balance-safe member removal/leave, archive, read-only guard, restore, idempotent monthly recurrence\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    $exitCode = 1;
} finally {
    foreach ($groupIds as $cleanupGroupId) {
        $expenses = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}splitpro_expenses WHERE group_id = %d",
            $cleanupGroupId
        ));
        foreach ($expenses as $expenseId) {
            $wpdb->delete($wpdb->prefix . 'splitpro_expense_participants', ['expense_id' => $expenseId], ['%s']);
            $wpdb->delete($wpdb->prefix . 'splitpro_expenses', ['id' => $expenseId], ['%s']);
        }
        $wpdb->delete($wpdb->prefix . 'splitpro_group_members', ['group_id' => $cleanupGroupId], ['%d']);
        $wpdb->delete($wpdb->prefix . 'splitpro_groups', ['id' => $cleanupGroupId], ['%d']);
    }
    foreach ($users as $userId) {
        if (!function_exists('wp_delete_user')) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
        }
        wp_delete_user($userId);
    }
}

if (isset($exitCode)) {
    exit($exitCode);
}
