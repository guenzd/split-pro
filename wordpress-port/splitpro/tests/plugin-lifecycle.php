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

global $wpdb;
$tables = [
    'splitpro_groups',
    'splitpro_group_members',
    'splitpro_expenses',
    'splitpro_expense_participants',
    'splitpro_expense_payers',
    'splitpro_imported_people',
    'splitpro_group_default_splits',
    'splitpro_expense_attachments',
    'splitpro_expense_notes',
];
foreach ($tables as $suffix) {
    $table = $wpdb->prefix . $suffix;
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
        throw new RuntimeException('Expected SplitPro table is missing: ' . $suffix);
    }
}

splitpro_deactivate_plugin();
if (wp_next_scheduled('splitpro_run_recurring_expenses') || wp_next_scheduled(SPLITPRO_ECB_FX_CRON_HOOK)) {
    throw new RuntimeException('Plugin deactivation left a SplitPro cron event scheduled.');
}
foreach ($tables as $suffix) {
    $table = $wpdb->prefix . $suffix;
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
        throw new RuntimeException('Plugin deactivation removed SplitPro data: ' . $suffix);
    }
}
if (is_file(dirname(__DIR__) . '/uninstall.php')) {
    throw new RuntimeException('A destructive uninstall handler exists; data must be retained by default.');
}
echo "PASS: plugin deactivation preserves SplitPro data; deleting plugin files has no destructive uninstall hook.\n";
