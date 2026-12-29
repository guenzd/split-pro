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

function splitpro_import_test_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function splitpro_import_test_run(): void
{
    global $wpdb;
    $createUsers = in_array('--create-wp-users', $GLOBALS['argv'] ?? [], true);
    $explicitFixture = getenv('SPLITPRO_IMPORT_TEST_BACKUP');
    $fixture = is_string($explicitFixture) && '' !== $explicitFixture
        ? $explicitFixture
        : __DIR__ . ($createUsers ? '/splitwise_backup.original.json' : '/splitwise_backup.anonymized.json');
    if (!is_file($fixture)) {
        throw new RuntimeException('Anonymized Splitwise fixture is missing from the test container.');
    }
    $backup = json_decode((string) file_get_contents($fixture), true);
    if (!is_array($backup)) {
        throw new RuntimeException('Anonymized Splitwise fixture is not valid JSON.');
    }
    splitpro_import_test_assert(
        'Getränke ' === splitpro_import_normalize_expense_name('Getränke 🥨', 'utf8mb3', 191),
        'An expense name was not made compatible with a three-byte UTF-8 column.'
    );
    splitpro_import_test_assert(
        'Getränke 🥨' === splitpro_import_normalize_expense_name('Getränke 🥨', 'utf8mb4', 191),
        'A supported four-byte character was removed from an utf8mb4 expense name.'
    );
    splitpro_import_test_assert(
        'abc' === splitpro_import_normalize_expense_name('abcdef', 'utf8mb4', 3),
        'Expense names were not truncated to the actual database column length.'
    );
    $admin = get_user_by('login', 'admin');
    if (!$admin) {
        throw new RuntimeException('Local WordPress test administrator was not found.');
    }
    $subscriberId = wp_insert_user([
        'user_login' => 'splitpro_import_denied_' . wp_generate_password(8, false, false),
        'user_pass' => wp_generate_password(24),
        'user_email' => 'splitpro-import-denied-' . wp_generate_password(8, false, false) . '@example.test',
        'role' => 'subscriber',
    ]);
    if (is_wp_error($subscriberId)) {
        throw new RuntimeException('Could not create an import permission test account.');
    }
    $deniedImport = splitpro_import_splitwise_backup($backup, (int) $subscriberId, [], $createUsers);
    wp_set_current_user((int) $subscriberId);
    $restPermission = splitpro_require_admin();
    wp_set_current_user((int) $admin->ID);
    if (!function_exists('wp_delete_user')) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
    }
    wp_delete_user((int) $subscriberId);
    splitpro_import_test_assert(
        is_wp_error($deniedImport) && 'splitpro_import_forbidden' === $deniedImport->get_error_code(),
        'A non-administrator WordPress account was allowed to import Splitwise data.'
    );
    splitpro_import_test_assert(
        is_wp_error($restPermission) && 403 === $restPermission->get_error_data()['status'],
        'The Splitwise REST import route did not reject a non-administrator account.'
    );
    $groups = $wpdb->prefix . 'splitpro_groups';
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $importedPeople = $wpdb->prefix . 'splitpro_imported_people';
    foreach ([[$expenses, 'source_system'], [$groups, 'source_system'], [$importedPeople, 'source_system']] as [$table, $column]) {
        if (false === $wpdb->delete($table, [$column => 'splitwise'])) {
            throw new RuntimeException('Could not clear previous local Splitwise test rows.');
        }
    }
    delete_option('splitpro_splitwise_user_map_v1');

    $first = splitpro_import_splitwise_backup($backup, (int) $admin->ID, [], $createUsers);
    splitpro_import_test_assert(!is_wp_error($first), 'Initial import failed: ' . (is_wp_error($first) ? $first->get_error_message() : ''));
    splitpro_import_test_assert($first['groups'] === 8, 'Expected eight source groups to be imported.');
    $resolvedPeople = get_option('splitpro_splitwise_user_map_v1', []);
    foreach ($backup['groups'] as $sourceGroup) {
        if (!isset($sourceGroup['id'], $sourceGroup['original_debts']) || !is_array($sourceGroup['original_debts'])) {
            continue;
        }
        $localGroupId = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$groups} WHERE source_system = %s AND source_id = %s",
            'splitwise',
            (string) $sourceGroup['id']
        ));
        if (0 === $localGroupId) {
            continue;
        }
        $expectedBalances = [];
        foreach (($sourceGroup['members'] ?? []) as $sourceMember) {
            $externalId = (string) ($sourceMember['id'] ?? '');
            $localUserId = (int) ($resolvedPeople[$externalId] ?? 0);
            if (0 === $localUserId && $externalId === (string) ($backup['user']['id'] ?? '')) {
                $localUserId = (int) $admin->ID;
            }
            if (0 === $localUserId) {
                $localUserId = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT id FROM {$importedPeople} WHERE source_system = %s AND source_id = %s",
                    'splitwise',
                    $externalId
                ));
            }
            if (0 === $localUserId) {
                continue;
            }
            foreach (($sourceMember['balance'] ?? []) as $sourceBalance) {
                if (!isset($sourceBalance['amount'], $sourceBalance['currency_code'])) {
                    continue;
                }
                $minor = splitpro_import_splitwise_minor_units((string) $sourceBalance['amount']);
                if (is_wp_error($minor)) {
                    continue;
                }
                $currency = strtoupper((string) $sourceBalance['currency_code']);
                $expectedBalances[$currency][$localUserId] = ($expectedBalances[$currency][$localUserId] ?? 0) + $minor;
            }
        }
        foreach ($expectedBalances as $currency => $membersExpected) {
            foreach ($membersExpected as $localUserId => $expectedAmount) {
                $actualAmount = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COALESCE(SUM(p.amount), 0) FROM {$wpdb->prefix}splitpro_expense_participants p " .
                    "INNER JOIN {$expenses} e ON e.id = p.expense_id " .
                    "WHERE e.group_id = %d AND e.deleted_at IS NULL AND e.currency = %s AND p.user_id = %d",
                    $localGroupId,
                    $currency,
                    (int) $localUserId
                ));
                splitpro_import_test_assert(
                    $actualAmount === $expectedAmount,
                    sprintf('Imported balance for group %s and member %d differs from the source snapshot.', (string) $sourceGroup['id'], (int) $localUserId)
                );
            }
        }
    }
    splitpro_import_test_assert($first['placeholder_groups'] > 0 && $first['placeholder_groups'] < 5, 'Expected some incomplete groups to be preserved while expenses with repayment-only participants are skipped.');
    $groupsWithoutCurrency = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$groups} WHERE source_system = %s AND (default_currency IS NULL OR default_currency = '')",
        'splitwise'
    ));
    splitpro_import_test_assert(0 === $groupsWithoutCurrency, 'An imported group did not receive the EUR default currency.');
    $currencyGroup = $wpdb->get_row($wpdb->prepare(
        "SELECT id, source_id FROM {$groups} WHERE source_system = %s ORDER BY id LIMIT 1",
        'splitwise'
    ), ARRAY_A);
    splitpro_import_test_assert(is_array($currencyGroup), 'The import did not create a group for the currency default test.');
    $wpdb->update($groups, ['default_currency' => null], ['id' => (int) $currencyGroup['id']], ['%s'], ['%d']);
    $defaultedGroupId = splitpro_import_group(
        'splitwise',
        (string) $currencyGroup['source_id'],
        'Currency retry test',
        (int) $admin->ID,
        current_time('mysql', true)
    );
    splitpro_import_test_assert(!is_wp_error($defaultedGroupId), 'Reimport did not default an empty group currency.');
    splitpro_import_test_assert(
        'EUR' === $wpdb->get_var($wpdb->prepare("SELECT default_currency FROM {$groups} WHERE id = %d", (int) $currencyGroup['id'])),
        'An empty currency on a repeated import was not changed to EUR.'
    );
    $wpdb->update($groups, ['default_currency' => 'USD'], ['id' => (int) $currencyGroup['id']], ['%s'], ['%d']);
    splitpro_import_group(
        'splitwise',
        (string) $currencyGroup['source_id'],
        'Currency retry test',
        (int) $admin->ID,
        current_time('mysql', true)
    );
    splitpro_import_test_assert(
        'USD' === $wpdb->get_var($wpdb->prepare("SELECT default_currency FROM {$groups} WHERE id = %d", (int) $currencyGroup['id'])),
        'A repeated import overwrote a previously selected group currency.'
    );
    $wpdb->update($groups, ['default_currency' => 'EUR'], ['id' => (int) $currencyGroup['id']], ['%s'], ['%d']);
    if (!$createUsers) {
        $knownGroupPeople = splitpro_collect_splitwise_people($backup);
        $expectedImportedPeople = 0;
        foreach ($knownGroupPeople as $externalId => $person) {
            if ((string) ($backup['user']['id'] ?? '') === (string) $externalId) {
                continue;
            }
            $email = sanitize_email((string) ($person['email'] ?? ''));
            if (is_email($email) && email_exists($email)) {
                continue;
            }
            $expectedImportedPeople++;
        }
        splitpro_import_test_assert($first['people'] === $expectedImportedPeople, 'The importer created people outside selected source-group membership.');
    }
    splitpro_import_test_assert($first['skipped_expenses'] > 0, 'Expenses with participants absent from source group member lists were not skipped.');
    splitpro_import_test_assert($first['recurring_expenses_pending'] === 2, 'Expected two recurring source records to be found.');

    $sourceExpenseRows = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$expenses} WHERE source_system = %s",
        'splitwise'
    ));
    splitpro_import_test_assert(
        $sourceExpenseRows === $first['expenses'] + $first['balance_adjustments'],
        'Imported expense and opening-balance source IDs are not unique.'
    );
    $recurringRows = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$expenses} WHERE source_system = %s AND repeat_interval IS NOT NULL AND next_repeat IS NOT NULL",
        'splitwise'
    ));
    splitpro_import_test_assert($recurringRows === $first['recurring_expenses_pending'], 'Recurring Splitwise rows were detected but not stored in the recurrence schedule.');
    $invalidParticipants = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM (SELECT e.id FROM {$expenses} e LEFT JOIN {$wpdb->prefix}splitpro_expense_participants p ON p.expense_id = e.id " .
        "WHERE e.source_system = %s GROUP BY e.id HAVING COUNT(p.user_id) < 2) invalid_expenses",
        'splitwise'
    ));
    splitpro_import_test_assert(0 === $invalidParticipants, 'An imported expense has fewer than two participants.');

    $firstGroupId = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT g.id FROM {$groups} g INNER JOIN {$wpdb->prefix}splitpro_group_members m ON m.group_id = g.id " .
        "INNER JOIN {$wpdb->prefix}splitpro_imported_people i ON i.id = m.user_id " .
        "WHERE g.source_system = %s ORDER BY g.id LIMIT 1",
        'splitwise'
    ));
    if (!$firstGroupId && !$createUsers) {
        throw new RuntimeException('No imported external participant was attached to a source group.');
    }
    if (!$firstGroupId) {
        $firstGroupId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$groups} WHERE source_system = %s ORDER BY id LIMIT 1", 'splitwise'));
    }
    $request = new WP_REST_Request('GET', '/splitpro/v1/groups/' . $firstGroupId . '/members');
    $request->set_param('id', $firstGroupId);
    $members = splitpro_list_group_members($request);
    splitpro_import_test_assert(is_array($members) && count($members) >= 2, 'Imported members were not readable through the REST member listing (count=' . (is_array($members) ? count($members) : -1) . ').');
    if (!$createUsers) {
        splitpro_import_test_assert(count(array_filter($members, static fn (array $member): bool => '' !== trim((string) $member['display_name']))) > 0, 'Imported group member names were not resolved for display.');
    }

    if (!$createUsers) {
        $placeholder = $wpdb->get_row($wpdb->prepare(
            "SELECT i.id, i.source_id FROM {$importedPeople} i INNER JOIN {$wpdb->prefix}splitpro_group_members m ON m.user_id = i.id " .
            "INNER JOIN {$groups} g ON g.id = m.group_id WHERE i.source_system = %s AND g.source_system = %s ORDER BY i.id LIMIT 1",
            'splitwise',
            'splitwise'
        ), ARRAY_A);
        splitpro_import_test_assert(is_array($placeholder), 'Could not find an imported participant for the mapping test.');
        $externalId = (string) $placeholder['source_id'];
        $renamed = splitpro_import_splitwise_backup(
            $backup,
            (int) $admin->ID,
            [],
            false,
            [$externalId => 'Manually named import test person']
        );
        splitpro_import_test_assert(!is_wp_error($renamed), 'Import with a manual participant name failed.');
        splitpro_import_test_assert(
            'Manually named import test person' === $wpdb->get_var($wpdb->prepare(
                "SELECT display_name FROM {$importedPeople} WHERE source_system = %s AND source_id = %s",
                'splitwise',
                $externalId
            )),
            'Manual participant name was not persisted to the imported person.'
        );
        $mappedUserId = wp_insert_user([
            'user_login' => 'splitpro_import_mapping_' . wp_generate_password(8, false, false),
            'user_pass' => wp_generate_password(24),
            'user_email' => 'splitpro-import-mapping-' . wp_generate_password(8, false, false) . '@example.test',
            'display_name' => 'Mapped WordPress test account',
            'role' => 'subscriber',
        ]);
        splitpro_import_test_assert(!is_wp_error($mappedUserId), 'Could not create a mapping test account.');
        $mapped = splitpro_import_splitwise_backup($backup, (int) $admin->ID, [$externalId => (int) $mappedUserId], false);
        splitpro_import_test_assert(!is_wp_error($mapped), 'Import with a user mapping failed.');
        splitpro_import_test_assert(0 === (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$importedPeople} WHERE source_system = %s AND source_id = %s",
            'splitwise',
            $externalId
        )), 'The mapped imported placeholder was not removed.');
        splitpro_import_test_assert((int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}splitpro_group_members WHERE user_id = %d",
            (int) $mappedUserId
        )) > 0, 'The selected WordPress account was not linked to imported groups.');
        splitpro_import_test_assert((int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$expenses} WHERE source_system = %s AND (paid_by = %d OR added_by = %d)",
            'splitwise',
            (int) $mappedUserId,
            (int) $mappedUserId
        )) > 0 || (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}splitpro_expense_participants WHERE user_id = %d",
            (int) $mappedUserId
        )) > 0, 'Imported expense references were not relinked to the selected WordPress account.');
        splitpro_import_test_assert((int) get_option('splitpro_splitwise_user_map_v1')[$externalId] === (int) $mappedUserId, 'The user mapping was not saved for later imports.');
    }
    $second = splitpro_import_splitwise_backup($backup, (int) $admin->ID, [], $createUsers);
    splitpro_import_test_assert(!is_wp_error($second), 'Repeat import failed.');
    splitpro_import_test_assert(
        $second['people'] === 0 && $second['wordpress_users_created'] === 0 && $second['expenses'] === 0 && $second['balance_adjustments'] === $first['balance_adjustments'],
        'Repeat import created duplicate people, users, expenses, or opening-balance rows.'
    );
    printf(
        "PASS: imported %d source-derived expenses and %d opening-balance rows, %d groups plus %d archived placeholders, %d non-login people, %d WordPress subscribers; repeat import created no duplicates.\n",
        $first['expenses'],
        $first['balance_adjustments'],
        $first['groups'],
        $first['placeholder_groups'],
        $first['people'],
        $first['wordpress_users_created']
    );
}

try {
    splitpro_import_test_run();
} catch (Throwable $exception) {
    fwrite(STDERR, 'FAIL: ' . $exception->getMessage() . "\n");
    exit(1);
}
