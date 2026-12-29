<?php
declare(strict_types=1);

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

function splitpro_stress_request(int $groupId, int $adminId, int $memberId, string $token, int $worker, int $count): void
{
    wp_set_current_user($adminId);
    for ($index = 0; $index < $count; $index++) {
        $request = new WP_REST_Request('POST', '/splitpro/v1/groups/' . $groupId . '/expenses');
        $request->set_body_params([
            'name' => $token . '-' . $worker . '-' . $index,
            'currency' => 'EUR',
            'paid_by' => $adminId,
            'amount' => '0',
            'participants' => [
                ['user_id' => $adminId, 'amount' => '0'],
                ['user_id' => $memberId, 'amount' => '0'],
            ],
        ]);
        $response = rest_do_request($request);
        if (is_wp_error($response) || 200 !== $response->get_status()) {
            $detail = is_wp_error($response) ? $response->get_error_message() : wp_json_encode($response->get_data());
            fwrite(STDERR, 'worker=' . $worker . ' index=' . $index . ' status='
                . (is_wp_error($response) ? 'error' : $response->get_status()) . ' detail=' . $detail . "\n");
            exit(1);
        }
    }
}

if (($GLOBALS['argv'][1] ?? '') === 'worker') {
    splitpro_stress_request(
        (int) ($GLOBALS['argv'][2] ?? 0),
        (int) ($GLOBALS['argv'][3] ?? 0),
        (int) ($GLOBALS['argv'][4] ?? 0),
        (string) ($GLOBALS['argv'][5] ?? ''),
        (int) ($GLOBALS['argv'][6] ?? 0),
        (int) ($GLOBALS['argv'][7] ?? 0),
    );
    exit(0);
}

global $wpdb;
$adminId = get_current_user_id() ?: (int) (getenv('SPLITPRO_TEST_ADMIN_ID') ?: 1);
if ($adminId < 1 || !user_can($adminId, 'manage_options')) {
    fwrite(STDERR, "Run this test as a WordPress administrator.\n");
    exit(2);
}

$workers = 6;
$writesPerWorker = 20;
$expected = $workers * $writesPerWorker;
$token = 'stress-' . wp_generate_password(12, false, false);
$memberId = wp_insert_user([
    'user_login' => $token,
    'user_pass' => wp_generate_password(24),
    'user_email' => $token . '@example.test',
    'role' => 'subscriber',
]);
if (is_wp_error($memberId)) {
    fwrite(STDERR, $memberId->get_error_message() . "\n");
    exit(1);
}
$memberId = (int) $memberId;
$now = current_time('mysql', true);
$groups = $wpdb->prefix . 'splitpro_groups';
$members = $wpdb->prefix . 'splitpro_group_members';
$expenses = $wpdb->prefix . 'splitpro_expenses';
$participants = $wpdb->prefix . 'splitpro_expense_participants';
$groupId = 0;
$processes = [];
$failure = false;
$startedAt = microtime(true);

try {
    if (false === $wpdb->insert($groups, [
        'name' => 'Concurrency ' . $token,
        'created_by' => $adminId,
        'created_at' => $now,
        'updated_at' => $now,
    ])) {
        throw new RuntimeException('Could not create stress-test group.');
    }
    $groupId = (int) $wpdb->insert_id;
    foreach ([$adminId, $memberId] as $userId) {
        if (false === $wpdb->insert($members, ['group_id' => $groupId, 'user_id' => $userId, 'joined_at' => $now])) {
            throw new RuntimeException('Could not add stress-test group member.');
        }
    }

    for ($worker = 0; $worker < $workers; $worker++) {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, __FILE__, 'worker', (string) $groupId, (string) $adminId, (string) $memberId, $token, (string) $worker, (string) $writesPerWorker],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start stress worker ' . $worker . '.');
        }
        fclose($pipes[0]);
        $processes[] = [$process, $pipes, $worker];
    }

    foreach ($processes as $processIndex => [$process, $pipes, $worker]) {
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        unset($processes[$processIndex]);
        if (0 !== $status) {
            throw new RuntimeException('Stress worker ' . $worker . ' failed with status ' . $status . ': ' . $stdout . $stderr);
        }
    }

    $expenseCount = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$expenses} WHERE name LIKE %s", $token . '-%'));
    $participantCount = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$participants} p JOIN {$expenses} e ON e.id = p.expense_id WHERE e.name LIKE %s",
        $token . '-%'
    ));
    if ($expected !== $expenseCount || 2 * $expected !== $participantCount) {
        throw new RuntimeException('Write totals differ: expected ' . $expected . ' expenses and ' . (2 * $expected)
            . ' participant rows, got ' . $expenseCount . ' and ' . $participantCount . '.');
    }
    $elapsed = max(0.001, microtime(true) - $startedAt);
    echo 'PASS: ' . $workers . ' concurrent workers wrote ' . $expenseCount . ' expenses and '
        . $participantCount . ' participant rows in ' . number_format($elapsed, 2) . 's ('
        . number_format($expenseCount / $elapsed, 1) . " expenses/s); no REST failures or deadlocks\n";
} catch (Throwable $exception) {
    foreach ($processes as [$process, $pipes]) {
        proc_terminate($process);
        foreach (array_slice($pipes, 1) as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_close($process);
    }
    fwrite(STDERR, $exception->getMessage() . "\n");
    $failure = true;
} finally {
    if ($groupId > 0) {
        $testExpenses = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$expenses} WHERE name LIKE %s", $token . '-%'));
        foreach ($testExpenses as $expenseId) {
            $wpdb->delete($participants, ['expense_id' => $expenseId], ['%s']);
            $wpdb->delete($expenses, ['id' => $expenseId], ['%s']);
        }
        $wpdb->delete($members, ['group_id' => $groupId], ['%d']);
        $wpdb->delete($groups, ['id' => $groupId], ['%d']);
    }
    if (!function_exists('wp_delete_user')) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
    }
    wp_delete_user($memberId);
}

if (!empty($failure)) {
    exit(1);
}
