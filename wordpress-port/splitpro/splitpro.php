<?php
/**
 * Plugin Name: SplitPro
 * Description: WordPress port of SplitPro expense sharing.
 * Version: 0.59.0
 * Requires PHP: 8.3
 * License: MIT
 */

if (!defined('ABSPATH')) {
    exit;
}

const SPLITPRO_SCHEMA_VERSION = '0.18.0';

register_activation_hook(__FILE__, 'splitpro_activate_plugin');
register_deactivation_hook(__FILE__, 'splitpro_deactivate_plugin');
add_action('plugins_loaded', 'splitpro_maybe_upgrade_schema');
add_action('init', 'splitpro_schedule_ecb_exchange_rate_refresh');
add_action('splitpro_refresh_ecb_exchange_rates', 'splitpro_refresh_ecb_exchange_rates');
add_action('init', 'splitpro_register_app_rewrite');
add_action('admin_menu', 'splitpro_register_admin_menu');
add_action('admin_post_splitpro_assign_member', 'splitpro_handle_assign_member');
add_action('admin_post_splitpro_full_backup', 'splitpro_handle_full_backup');
add_action('admin_post_splitpro_delete_all_data', 'splitpro_handle_delete_all_data');
add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'splitpro_add_plugin_action_links');
add_filter('query_vars', 'splitpro_register_app_query_var');
add_action('template_redirect', 'splitpro_render_app_route');
add_action('template_redirect', 'splitpro_render_web_app_manifest', 0);
add_filter('script_loader_tag', 'splitpro_module_script_tag', 10, 2);
add_action('init', 'splitpro_schedule_recurrence_runner');
add_action('splitpro_run_recurring_expenses', 'splitpro_process_due_recurring_expenses');
add_action('delete_user', 'splitpro_anonymize_deleted_wordpress_user', 5, 1);

function splitpro_wordpress_name(int $userId, string $fallback): string
{
    $nickname = trim((string) get_user_meta($userId, 'nickname', true));
    return '' !== $nickname ? $nickname : $fallback;
}

function splitpro_activate_plugin(): void
{
    splitpro_install_schema();
    splitpro_schedule_ecb_exchange_rate_refresh();
    splitpro_register_app_rewrite();
    flush_rewrite_rules();
}

function splitpro_deactivate_plugin(): void
{
    wp_clear_scheduled_hook('splitpro_run_recurring_expenses');
    wp_clear_scheduled_hook(SPLITPRO_ECB_FX_CRON_HOOK);
    flush_rewrite_rules();
}

function splitpro_register_app_rewrite(): void
{
    add_rewrite_rule('^splitpro/?$', 'index.php?splitpro_app=1', 'top');
}

function splitpro_register_app_query_var(array $vars): array
{
    $vars[] = 'splitpro_app';
    $vars[] = 'splitpro_manifest';
    return $vars;
}

function splitpro_app_url(): string
{
    return get_option('permalink_structure')
        ? home_url('/splitpro/')
        : add_query_arg('splitpro_app', '1', home_url('/'));
}

function splitpro_register_admin_menu(): void
{
    add_menu_page(
        __('SplitPro', 'splitpro'),
        __('SplitPro', 'splitpro'),
        'manage_options',
        'splitpro-admin',
        'splitpro_render_admin_page',
        'dashicons-groups',
        30
    );
    add_submenu_page(
        'splitpro-admin',
        __('SplitPro-Mitglieder', 'splitpro'),
        __('Mitglieder', 'splitpro'),
        'manage_options',
        'splitpro-members',
        'splitpro_render_admin_members_page'
    );
}

function splitpro_add_plugin_action_links(array $links): array
{
    array_unshift(
        $links,
        '<a href="' . esc_url(admin_url('admin.php?page=splitpro-admin')) . '">' . esc_html__('Admin öffnen', 'splitpro') . '</a>'
    );
    return $links;
}

function splitpro_render_admin_page(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to manage SplitPro.', 'splitpro'));
    }
    $pluginData = get_file_data(__FILE__, ['Version' => 'Version']);
    $pluginVersion = is_string($pluginData['Version'] ?? null) ? $pluginData['Version'] : '';
    $appUrl = splitpro_app_url();
    $importUrl = add_query_arg('splitpro_admin_import', '1', $appUrl);
    ?>
    <div class="wrap">
        <h1><?php esc_html_e('SplitPro', 'splitpro'); ?></h1>
        <p class="description">
            <?php printf(esc_html__('Version %s', 'splitpro'), esc_html($pluginVersion)); ?>
        </p>
        <?php if ('1' === (string) ($_GET['splitpro_deleted'] ?? '')) : ?>
            <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Alle SplitPro-Daten wurden gelöscht. WordPress-Konten bleiben erhalten.', 'splitpro'); ?></p></div>
        <?php endif; ?>
        <p><?php esc_html_e('Gruppen, gemeinsame Ausgaben und Salden verwalten.', 'splitpro'); ?></p>
        <p>
            <a class="button button-primary button-hero" href="<?php echo esc_url($appUrl); ?>">
                <?php esc_html_e('SplitPro öffnen', 'splitpro'); ?>
            </a>
            <a class="button button-secondary button-hero" href="<?php echo esc_url($importUrl); ?>">
                <?php esc_html_e('Splitwise-Import öffnen', 'splitpro'); ?>
            </a>
        </p>
        <p class="description">
            <?php esc_html_e('Der Splitwise-Import steht nur WordPress-Administratoren zur Verfügung.', 'splitpro'); ?>
        </p>
        <?php splitpro_render_ecb_admin_status(); ?>
        <?php splitpro_render_data_safety_panel(); ?>
    </div>
    <?php
}

function splitpro_render_ecb_admin_status(): void
{
    $rates = get_option(SPLITPRO_ECB_FX_OPTION, []);
    $fetchedAt = (int) ($rates['fetched_at'] ?? 0);
    $nextRun = wp_next_scheduled(SPLITPRO_ECB_FX_CRON_HOOK);
    $format = get_option('date_format') . ' ' . get_option('time_format') . ' T';
    ?>
    <h2><?php esc_html_e('EZB-Wechselkurse', 'splitpro'); ?></h2>
    <dl>
        <dt><?php esc_html_e('Letzter erfolgreicher Abruf', 'splitpro'); ?></dt>
        <dd><?php echo esc_html($fetchedAt ? wp_date($format, $fetchedAt) : __('Noch kein Abruf protokolliert', 'splitpro')); ?></dd>
        <dt><?php esc_html_e('Kursdatum', 'splitpro'); ?></dt>
        <dd><?php echo esc_html($rates['date'] ?? '–'); ?></dd>
        <dt><?php esc_html_e('Nächster geplanter WP-Cron-Lauf', 'splitpro'); ?></dt>
        <dd><?php echo esc_html($nextRun ? wp_date($format, $nextRun) : __('Kein Lauf geplant', 'splitpro')); ?></dd>
    </dl>
    <?php
}

function splitpro_render_admin_members_page(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Du darfst die SplitPro-Mitglieder nicht verwalten.', 'splitpro'));
    }

    global $wpdb;
    $members = $wpdb->prefix . 'splitpro_group_members';
    $imported = $wpdb->prefix . 'splitpro_imported_people';
    // A mapped historical participant may have no active group memberships.
    $savedMap = get_option('splitpro_splitwise_user_map_v1', []);
    $mappedIds = array_values(array_unique(array_filter(array_map('absint', (array) $savedMap))));
    $mappedAccounts = $mappedIds
        ? " UNION SELECT ID FROM {$wpdb->users} WHERE ID IN (" . implode(',', $mappedIds) . ')'
        : '';
    $rows = $wpdb->get_results(
        "SELECT people.id, u.ID AS account_id, u.display_name, u.user_login, i.id AS imported_id, i.source_system AS imported_source, i.display_name AS imported_name " .
        "FROM (SELECT user_id AS id FROM {$members} UNION SELECT id FROM {$imported}{$mappedAccounts}) people " .
        "LEFT JOIN {$wpdb->users} u ON u.ID = people.id " .
        "LEFT JOIN {$imported} i ON i.id = people.id",
        ARRAY_A
    );
    if (!is_array($rows)) {
        wp_die(esc_html__('Die Mitglieder konnten nicht geladen werden.', 'splitpro'));
    }
    update_meta_cache('user', array_filter(array_map(static fn (array $row): int => (int) $row['account_id'], $rows)));
    foreach ($rows as &$row) {
        $row['name'] = $row['account_id']
            ? splitpro_wordpress_name((int) $row['account_id'], trim((string) $row['display_name']) ?: $row['user_login'])
            : ($row['imported_name'] ?? sprintf(__('Mitglied %d', 'splitpro'), (int) $row['id']));
    }
    unset($row);
    usort($rows, static fn (array $left, array $right): int => strnatcasecmp($left['name'], $right['name']));
    $selectedId = absint($_GET['assign_member'] ?? 0);
    $status = sanitize_key(wp_unslash($_GET['assignment'] ?? ''));
    $assignedAccountId = 'saved' === $status ? absint($_GET['assigned_account'] ?? 0) : 0;
    $assignedAccount = $assignedAccountId ? get_userdata($assignedAccountId) : false;
    $selected = null;
    foreach ($rows as $row) {
        if ((int) $row['imported_id'] === $selectedId && 'splitwise' === $row['imported_source'] && $selectedId > 0) {
            $selected = $row;
            break;
        }
    }

    ?>
    <div class="wrap">
        <h1><?php esc_html_e('SplitPro-Mitglieder', 'splitpro'); ?></h1>
        <?php if ('saved' === $status) : ?>
            <div class="notice notice-success"><p><?php esc_html_e('Mitglied dem WordPress-Konto zugeordnet.', 'splitpro'); ?>
                <?php if ($assignedAccount) : ?>
                    <a href="#splitpro-member-<?php echo esc_attr((string) $assignedAccountId); ?>"><?php echo esc_html($assignedAccount->user_login); ?></a>
                <?php endif; ?>
            </p></div>
        <?php elseif ('account' === $status) : ?>
            <div class="notice notice-error"><p><?php esc_html_e('Das WordPress-Konto wurde auf dieser Website nicht gefunden.', 'splitpro'); ?></p></div>
        <?php elseif ('failed' === $status) : ?>
            <div class="notice notice-error"><p><?php esc_html_e('Die Zuordnung konnte nicht gespeichert werden.', 'splitpro'); ?></p></div>
        <?php endif; ?>
        <?php if ($selected) : ?>
            <h2><?php printf(esc_html__('%s einem Konto zuordnen', 'splitpro'), esc_html($selected['name'])); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('splitpro_assign_member_' . $selectedId); ?>
                <input type="hidden" name="action" value="splitpro_assign_member">
                <input type="hidden" name="imported_id" value="<?php echo esc_attr((string) $selectedId); ?>">
                <p>
                    <label for="splitpro-assignment-account"><?php esc_html_e('WordPress-Benutzername oder E-Mail', 'splitpro'); ?></label>
                    <input type="text" name="account" id="splitpro-assignment-account" class="regular-text" required>
                </p>
                <p><label><input type="checkbox" name="confirm_assignment" value="1" required>
                    <?php esc_html_e('Das Konto übernimmt die Gruppenmitgliedschaften und Buchungen dieser Person.', 'splitpro'); ?>
                </label></p>
                <?php submit_button(__('Konto zuordnen', 'splitpro')); ?>
            </form>
        <?php endif; ?>

        <table class="widefat striped">
            <thead>
                <tr>
                    <th scope="col"><?php esc_html_e('Name', 'splitpro'); ?></th>
                    <th scope="col"><?php esc_html_e('WordPress-Konto', 'splitpro'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$rows) : ?>
                    <tr><td colspan="2"><?php esc_html_e('Keine Mitglieder vorhanden.', 'splitpro'); ?></td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $row) : ?>
                    <tr id="splitpro-member-<?php echo esc_attr((string) $row['id']); ?>">
                        <th scope="row"><?php echo esc_html($row['name']); ?></th>
                        <td>
                            <?php $accountUrl = $row['account_id'] ? get_edit_user_link((int) $row['account_id']) : ''; ?>
                            <?php if ($accountUrl) : ?>
                                <a href="<?php echo esc_url($accountUrl); ?>"><?php echo esc_html($row['user_login']); ?></a>
                            <?php elseif ($row['account_id']) : ?>
                                <?php echo esc_html($row['user_login']); ?>
                            <?php else : ?>
                                <?php esc_html_e('Kein WordPress-Konto', 'splitpro'); ?>
                                <?php if ('splitwise' === $row['imported_source']) : ?>
                                    <a class="button button-small" href="<?php echo esc_url(add_query_arg(
                                        ['page' => 'splitpro-members', 'assign_member' => (int) $row['imported_id']],
                                        admin_url('admin.php')
                                    )); ?>"><?php esc_html_e('Konto zuordnen', 'splitpro'); ?></a>
                                <?php endif; ?>

                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
}

function splitpro_handle_assign_member(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Du darfst die SplitPro-Mitglieder nicht verwalten.', 'splitpro'));
    }
    $importedId = absint($_POST['imported_id'] ?? 0);
    check_admin_referer('splitpro_assign_member_' . $importedId);
    $account = sanitize_text_field(wp_unslash($_POST['account'] ?? ''));
    $user = is_email($account) ? get_user_by('email', $account) : get_user_by('login', $account);
    $status = 'failed';
    if (!$user || !is_user_member_of_blog($user->ID)) {
        $status = 'account';
    } elseif ('1' === ($_POST['confirm_assignment'] ?? '') && splitpro_assign_imported_person($importedId, $user->ID)) {
        $status = 'saved';
    }
    wp_safe_redirect(add_query_arg([
        'page' => 'splitpro-members',
        'assignment' => $status,
        'assigned_account' => 'saved' === $status ? $user->ID : null,
        'assign_member' => 'saved' === $status ? null : $importedId,
    ], admin_url('admin.php')));
    exit;
}

function splitpro_render_web_app_manifest(): void
{
    if ('1' !== (string) get_query_var('splitpro_manifest')) {
        return;
    }
    $startUrl = splitpro_app_url();
    $appPath = (string) wp_parse_url($startUrl, PHP_URL_PATH);
    $scope = str_ends_with($appPath, '/') ? $appPath : trailingslashit(dirname($appPath));
    $manifest = [
        'id' => $startUrl,
        'name' => 'SplitPro',
        'short_name' => 'SplitPro',
        'description' => __('Geteilte Ausgaben und Gruppen verwalten.', 'splitpro'),
        'start_url' => $startUrl,
        'scope' => $scope,
        'display' => 'standalone',
        'background_color' => '#f6f7fb',
        'theme_color' => '#f6f7fb',
        'icons' => [
            [
                'src' => plugins_url('pwa-assets/splitpro-icon-192.png', __FILE__),
                'sizes' => '192x192',
                'type' => 'image/png',
                'purpose' => 'any',
            ],
            [
                'src' => plugins_url('pwa-assets/splitpro-icon-512.png', __FILE__),
                'sizes' => '512x512',
                'type' => 'image/png',
                'purpose' => 'any maskable',
            ],
        ],
    ];
    status_header(200);
    header('Content-Type: application/manifest+json; charset=' . get_option('blog_charset'));
    header('Cache-Control: public, max-age=3600');
    echo wp_json_encode($manifest, JSON_UNESCAPED_SLASHES);
    exit;
}

function splitpro_render_app_route(): void
{
    if ('1' !== (string) get_query_var('splitpro_app')) {
        return;
    }
    show_admin_bar(false);
    status_header(200);
    nocache_headers();
    $styles = splitpro_enqueue_app_assets();
    ?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#f4f7f9">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="SplitPro">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <link rel="manifest" href="<?php echo esc_url(add_query_arg('splitpro_manifest', '1', home_url('/'))); ?>">
    <link rel="apple-touch-icon" sizes="180x180" href="<?php echo esc_url(plugins_url('pwa-assets/splitpro-icon-180.png', __FILE__)); ?>">
    <title>SplitPro</title>
    <?php if ($styles) { wp_print_styles($styles); } ?>
</head>
<body <?php body_class('splitpro-app-page'); ?>>
    <div id="splitpro-app"></div>
    <?php wp_print_scripts(['splitpro-app']); ?>
</body>
</html><?php
    exit;
}

function splitpro_enqueue_app_assets(): array
{
    if ('1' !== (string) get_query_var('splitpro_app')) {
        return [];
    }
    $manifestPath = __DIR__ . '/assets/.vite/manifest.json';
    if (!is_file($manifestPath)) {
        return [];
    }
    $manifest = json_decode((string) file_get_contents($manifestPath), true);
    $entry = is_array($manifest) ? ($manifest['index.html'] ?? null) : null;
    if (!is_array($entry) || empty($entry['file'])) {
        return [];
    }
    $styles = [];
    foreach (($entry['css'] ?? []) as $index => $stylesheet) {
        $path = __DIR__ . '/assets/' . $stylesheet;
        if (is_file($path)) {
            $handle = 'splitpro-app-' . $index;
            $styles[] = $handle;
            wp_register_style($handle, plugins_url('assets/' . $stylesheet, __FILE__), [], (string) filemtime($path));
        }
    }
    $scriptPath = __DIR__ . '/assets/' . $entry['file'];
    if (!is_file($scriptPath)) {
        return [];
    }
    $handle = 'splitpro-app';
    wp_register_script($handle, plugins_url('assets/' . $entry['file'], __FILE__), [], (string) filemtime($scriptPath), true);
    $config = [
        'restUrl' => rest_url('splitpro/v1/'),
        'nonce' => wp_create_nonce('wp_rest'),
        'loginUrl' => wp_login_url(splitpro_app_url()),
        'appUrl' => splitpro_app_url(),
        'accountUrl' => get_edit_profile_url(get_current_user_id()),
        'canImport' => current_user_can('manage_options'),
        'canInviteNewMembers' => current_user_can('create_users'),
        'currentUserId' => get_current_user_id(),
    ];
    wp_add_inline_script($handle, 'window.splitproConfig = ' . wp_json_encode($config) . ';', 'before');
    return $styles;
}

function splitpro_module_script_tag(string $tag, string $handle): string
{
    return 'splitpro-app' === $handle
        ? str_replace('<script ', '<script type="module" ', $tag)
        : $tag;
}

function splitpro_maybe_upgrade_schema(): void
{
    if (version_compare((string) get_option('splitpro_schema_version', '0'), SPLITPRO_SCHEMA_VERSION, '<')) {
        splitpro_install_schema();
    }
}

function splitpro_install_schema(): void
{
    global $wpdb;

    if (!preg_match('/^[A-Za-z0-9_]+$/', $wpdb->prefix)) {
        wp_die(esc_html__('SplitPro received an invalid WordPress table prefix.', 'splitpro'));
    }

    $schema = file_get_contents(__DIR__ . '/schema.sql');
    if (false === $schema) {
        wp_die(esc_html__('SplitPro database schema could not be read.', 'splitpro'));
    }

    $schema = str_replace('{prefix}', $wpdb->prefix, $schema);
    foreach (array_filter(array_map('trim', explode(';', $schema))) as $statement) {
        if (false === $wpdb->query($statement)) {
            wp_die(esc_html__('SplitPro database tables could not be installed.', 'splitpro'));
        }
    }

    $previous = (string) get_option('splitpro_schema_version', '0');
    $legacyUsers = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->prefix . 'splitpro_users'));
    if (version_compare($previous, '0.3.0', '<') && $legacyUsers) {
        $unmapped = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}splitpro_users WHERE wordpress_user_id IS NULL");
        if ($unmapped > 0) {
            wp_die(esc_html__('SplitPro has people without WordPress accounts. Import or map them before upgrading.', 'splitpro'));
        }
        splitpro_drop_schema_foreign_keys();
        $users = "{$wpdb->prefix}splitpro_users";
        $groups = "{$wpdb->prefix}splitpro_groups";
        $members = "{$wpdb->prefix}splitpro_group_members";
        $expenses = "{$wpdb->prefix}splitpro_expenses";
        $participants = "{$wpdb->prefix}splitpro_expense_participants";
        splitpro_apply_schema_query("UPDATE {$groups} g JOIN {$users} u ON u.id = g.created_by SET g.created_by = u.wordpress_user_id");
        splitpro_apply_schema_query("UPDATE {$members} m JOIN {$users} u ON u.id = m.user_id SET m.user_id = u.wordpress_user_id");
        splitpro_apply_schema_query("UPDATE {$expenses} e JOIN {$users} u ON u.id = e.paid_by SET e.paid_by = u.wordpress_user_id");
        splitpro_apply_schema_query("UPDATE {$expenses} e JOIN {$users} u ON u.id = e.added_by SET e.added_by = u.wordpress_user_id");
        splitpro_apply_schema_query("UPDATE {$participants} p JOIN {$users} u ON u.id = p.user_id SET p.user_id = u.wordpress_user_id");
        splitpro_apply_schema_query("ALTER TABLE {$groups} MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, MODIFY created_by BIGINT UNSIGNED NOT NULL");
        splitpro_apply_schema_query("ALTER TABLE {$members} MODIFY group_id BIGINT UNSIGNED NOT NULL, MODIFY user_id BIGINT UNSIGNED NOT NULL");
        splitpro_apply_schema_query("ALTER TABLE {$expenses} MODIFY group_id BIGINT UNSIGNED NULL, MODIFY paid_by BIGINT UNSIGNED NOT NULL, MODIFY added_by BIGINT UNSIGNED NOT NULL");
        splitpro_apply_schema_query("ALTER TABLE {$participants} MODIFY user_id BIGINT UNSIGNED NOT NULL");
        splitpro_apply_schema_query("DROP TABLE {$users}");
        splitpro_apply_schema_query("ALTER TABLE {$groups} ADD FOREIGN KEY (created_by) REFERENCES {$wpdb->users} (ID)");
        splitpro_apply_schema_query("ALTER TABLE {$members} ADD FOREIGN KEY (group_id) REFERENCES {$groups} (id) ON DELETE CASCADE");
        splitpro_apply_schema_query("ALTER TABLE {$members} ADD FOREIGN KEY (user_id) REFERENCES {$wpdb->users} (ID) ON DELETE CASCADE");
        splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD FOREIGN KEY (group_id) REFERENCES {$groups} (id) ON DELETE SET NULL");
        splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD FOREIGN KEY (paid_by) REFERENCES {$wpdb->users} (ID)");
        splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD FOREIGN KEY (added_by) REFERENCES {$wpdb->users} (ID)");
        splitpro_apply_schema_query("ALTER TABLE {$participants} ADD FOREIGN KEY (expense_id) REFERENCES {$expenses} (id) ON DELETE CASCADE");
        splitpro_apply_schema_query("ALTER TABLE {$participants} ADD FOREIGN KEY (user_id) REFERENCES {$wpdb->users} (ID) ON DELETE CASCADE");
    }

    if (version_compare($previous, '0.4.0', '<')) {
        $expenses = "{$wpdb->prefix}splitpro_expenses";
        foreach ([
            'split_type' => "VARCHAR(32) NOT NULL DEFAULT 'EQUAL'",
            'deleted_by' => 'BIGINT UNSIGNED NULL',
            'updated_by' => 'BIGINT UNSIGNED NULL',
        ] as $column => $definition) {
            if (!$wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$expenses} LIKE %s", $column))) {
                splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD COLUMN {$column} {$definition}");
            }
        }
        splitpro_drop_schema_foreign_keys();
        splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD FOREIGN KEY (deleted_by) REFERENCES {$wpdb->users} (ID)");
        splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD FOREIGN KEY (updated_by) REFERENCES {$wpdb->users} (ID)");
        splitpro_apply_schema_query("ALTER TABLE {$wpdb->prefix}splitpro_expenses ADD FOREIGN KEY (group_id) REFERENCES {$wpdb->prefix}splitpro_groups (id) ON DELETE SET NULL");
        splitpro_apply_schema_query("ALTER TABLE {$wpdb->prefix}splitpro_expenses ADD FOREIGN KEY (paid_by) REFERENCES {$wpdb->users} (ID)");
        splitpro_apply_schema_query("ALTER TABLE {$wpdb->prefix}splitpro_expenses ADD FOREIGN KEY (added_by) REFERENCES {$wpdb->users} (ID)");
        splitpro_apply_schema_query("ALTER TABLE {$wpdb->prefix}splitpro_groups ADD FOREIGN KEY (created_by) REFERENCES {$wpdb->users} (ID)");
        splitpro_apply_schema_query("ALTER TABLE {$wpdb->prefix}splitpro_group_members ADD FOREIGN KEY (group_id) REFERENCES {$wpdb->prefix}splitpro_groups (id) ON DELETE CASCADE");
        splitpro_apply_schema_query("ALTER TABLE {$wpdb->prefix}splitpro_group_members ADD FOREIGN KEY (user_id) REFERENCES {$wpdb->users} (ID) ON DELETE CASCADE");
        splitpro_apply_schema_query("ALTER TABLE {$wpdb->prefix}splitpro_expense_participants ADD FOREIGN KEY (expense_id) REFERENCES {$expenses} (id) ON DELETE CASCADE");
        splitpro_apply_schema_query("ALTER TABLE {$wpdb->prefix}splitpro_expense_participants ADD FOREIGN KEY (user_id) REFERENCES {$wpdb->users} (ID) ON DELETE CASCADE");
    }

    if (version_compare($previous, '0.5.0', '<')) {
        $groups = "{$wpdb->prefix}splitpro_groups";
        $members = "{$wpdb->prefix}splitpro_group_members";
        $expenses = "{$wpdb->prefix}splitpro_expenses";
        $participants = "{$wpdb->prefix}splitpro_expense_participants";
        foreach ([[$groups, 'source_system', 'VARCHAR(32) NULL'], [$groups, 'source_id', 'VARCHAR(191) NULL'], [$expenses, 'source_system', 'VARCHAR(32) NULL'], [$expenses, 'source_id', 'VARCHAR(191) NULL']] as [$table, $column, $definition]) {
            if (!$wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$table} LIKE %s", $column))) {
                splitpro_apply_schema_query("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
            }
        }
        foreach ([[$groups, 'source_record'], [$expenses, 'source_record']] as [$table, $index]) {
            if (!$wpdb->get_var($wpdb->prepare("SHOW INDEX FROM {$table} WHERE Key_name = %s", $index))) {
                splitpro_apply_schema_query("ALTER TABLE {$table} ADD UNIQUE KEY {$index} (source_system, source_id)");
            }
        }
        splitpro_drop_schema_foreign_keys();
        splitpro_apply_schema_query("ALTER TABLE {$groups} ADD FOREIGN KEY (created_by) REFERENCES {$wpdb->users} (ID)");
        splitpro_apply_schema_query("ALTER TABLE {$members} ADD FOREIGN KEY (group_id) REFERENCES {$groups} (id) ON DELETE CASCADE");
        splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD FOREIGN KEY (group_id) REFERENCES {$groups} (id) ON DELETE SET NULL");
        splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD FOREIGN KEY (added_by) REFERENCES {$wpdb->users} (ID)");
        splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD FOREIGN KEY (deleted_by) REFERENCES {$wpdb->users} (ID)");
        splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD FOREIGN KEY (updated_by) REFERENCES {$wpdb->users} (ID)");
        splitpro_apply_schema_query("ALTER TABLE {$participants} ADD FOREIGN KEY (expense_id) REFERENCES {$expenses} (id) ON DELETE CASCADE");
    }

    if (version_compare($previous, '0.6.0', '<')) {
        $expenses = "{$wpdb->prefix}splitpro_expenses";
        foreach ([
            'repeat_interval' => 'VARCHAR(32) NULL',
            'next_repeat' => 'DATETIME(6) NULL',
            'recurring_id' => 'CHAR(36) NULL',
            'recurrence_at' => 'DATETIME(6) NULL',
        ] as $column => $definition) {
            if (!$wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$expenses} LIKE %s", $column))) {
                splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD COLUMN {$column} {$definition}");
            }
        }
        foreach ([['recurring_occurrence', 'UNIQUE KEY recurring_occurrence (recurring_id, recurrence_at)'], ['due_recurrence', 'KEY due_recurrence (repeat_interval, next_repeat)']] as [$index, $definition]) {
            if (!$wpdb->get_var($wpdb->prepare("SHOW INDEX FROM {$expenses} WHERE Key_name = %s", $index))) {
                splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD {$definition}");
            }
        }
        splitpro_drop_schema_foreign_keys();
        splitpro_apply_schema_query("ALTER TABLE {$wpdb->prefix}splitpro_groups ADD FOREIGN KEY (created_by) REFERENCES {$wpdb->users} (ID)");
        splitpro_apply_schema_query("ALTER TABLE {$wpdb->prefix}splitpro_group_members ADD FOREIGN KEY (group_id) REFERENCES {$wpdb->prefix}splitpro_groups (id) ON DELETE CASCADE");
        splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD FOREIGN KEY (group_id) REFERENCES {$wpdb->prefix}splitpro_groups (id) ON DELETE SET NULL");
        splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD FOREIGN KEY (added_by) REFERENCES {$wpdb->users} (ID)");
        splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD FOREIGN KEY (deleted_by) REFERENCES {$wpdb->users} (ID)");
        splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD FOREIGN KEY (updated_by) REFERENCES {$wpdb->users} (ID)");
        splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD FOREIGN KEY (recurring_id) REFERENCES {$expenses} (id) ON DELETE CASCADE");
        splitpro_apply_schema_query("ALTER TABLE {$wpdb->prefix}splitpro_expense_participants ADD FOREIGN KEY (expense_id) REFERENCES {$expenses} (id) ON DELETE CASCADE");
    }

    if (version_compare($previous, '0.11.0', '<')) {
        $groups = $wpdb->prefix . 'splitpro_groups';
        $members = $wpdb->prefix . 'splitpro_group_members';
        $expenses = $wpdb->prefix . 'splitpro_expenses';
        $participants = $wpdb->prefix . 'splitpro_expense_participants';
        splitpro_drop_schema_foreign_keys();
        splitpro_apply_schema_query("ALTER TABLE {$members} ADD FOREIGN KEY (group_id) REFERENCES {$groups} (id) ON DELETE CASCADE");
        splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD FOREIGN KEY (group_id) REFERENCES {$groups} (id) ON DELETE SET NULL");
        splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD FOREIGN KEY (recurring_id) REFERENCES {$expenses} (id) ON DELETE CASCADE");
        splitpro_apply_schema_query("ALTER TABLE {$participants} ADD FOREIGN KEY (expense_id) REFERENCES {$expenses} (id) ON DELETE CASCADE");
    }

    if (version_compare($previous, '0.12.0', '<')) {
        $expenses = $wpdb->prefix . 'splitpro_expenses';
        foreach ([
            'original_currency' => 'CHAR(3) NULL',
            'original_amount' => 'BIGINT NULL',
            'exchange_rate' => 'DECIMAL(20,10) NULL',
            'exchange_rate_date' => 'DATE NULL',
        ] as $column => $definition) {
            if (!$wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$expenses} LIKE %s", $column))) {
                splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD COLUMN {$column} {$definition}");
            }
        }
    }

    if (version_compare($previous, '0.15.0', '<')) {
        $expenses = "{$wpdb->prefix}splitpro_expenses";
        if (!$wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$expenses} LIKE %s", 'recurrence_template'))) {
            splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD COLUMN recurrence_template LONGTEXT NULL AFTER next_repeat");
        }
    }

    if (version_compare($previous, '0.16.0', '<')) {
        $groups = "{$wpdb->prefix}splitpro_groups";
        if (!$wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$groups} LIKE %s", 'avatar_text'))) {
            splitpro_apply_schema_query("ALTER TABLE {$groups} ADD COLUMN avatar_text VARCHAR(3) CHARACTER SET utf8mb4 NULL");
        }
    }

    if (version_compare($previous, '0.17.0', '<')) {
        $expenses = "{$wpdb->prefix}splitpro_expenses";
        foreach ([
            'edit_lock_token' => 'CHAR(36) NULL',
            'edit_lock_user_id' => 'BIGINT UNSIGNED NULL',
            'edit_lock_until' => 'BIGINT UNSIGNED NULL',
        ] as $column => $definition) {
            if (!$wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$expenses} LIKE %s", $column))) {
                splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD COLUMN {$column} {$definition}");
            }
        }
    }

    if (version_compare($previous, '0.18.0', '<')) {
        $expenses = "{$wpdb->prefix}splitpro_expenses";
        if (!$wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$expenses} LIKE %s", 'repeat_anchor_day'))) {
            splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD COLUMN repeat_anchor_day SMALLINT NULL");
        }
        if (!$wpdb->get_var("SHOW INDEX FROM {$expenses} WHERE Key_name = 'activity_date'")) {
            splitpro_apply_schema_query("ALTER TABLE {$expenses} ADD KEY activity_date (deleted_at, created_at, id)");
        }
        $groups = "{$wpdb->prefix}splitpro_groups";
        $defaults = "{$wpdb->prefix}splitpro_group_default_splits";
        splitpro_apply_schema_query("UPDATE {$groups} SET default_currency = 'EUR'
            WHERE BINARY TRIM(name) <> 'Ausgabe ohne Gruppe'
            AND (default_currency IS NULL OR TRIM(default_currency) = '')");
        splitpro_apply_schema_query("UPDATE {$groups} SET default_currency = NULL, archived_at = NULL
            WHERE BINARY TRIM(name) = 'Ausgabe ohne Gruppe'");
        splitpro_apply_schema_query("DELETE d FROM {$defaults} d JOIN {$groups} g ON g.id = d.group_id
            WHERE BINARY TRIM(g.name) = 'Ausgabe ohne Gruppe'");
        if (!splitpro_backfill_deleted_identities()) {
            wp_die(esc_html__('SplitPro database upgrade failed.', 'splitpro'));
        }
    }

    update_option('splitpro_schema_version', SPLITPRO_SCHEMA_VERSION, false);
}

function splitpro_apply_schema_query(string $query): void
{
    global $wpdb;
    if (false === $wpdb->query($query)) {
        wp_die(esc_html__('SplitPro database upgrade failed.', 'splitpro'));
    }
}

function splitpro_drop_schema_foreign_keys(): void
{
    global $wpdb;
    $tables = array_map(static fn (string $suffix): string => $wpdb->prefix . 'splitpro_' . $suffix, [
        'groups', 'group_members', 'expenses', 'expense_participants',
    ]);
    $placeholders = implode(',', array_fill(0, count($tables), '%s'));
    $constraints = $wpdb->get_results($wpdb->prepare(
        "SELECT TABLE_NAME, CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE " .
        "WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL AND TABLE_NAME IN ({$placeholders})",
        $tables
    ), ARRAY_A);
    foreach ($constraints as $constraint) {
        $table = '`' . str_replace('`', '``', $constraint['TABLE_NAME']) . '`';
        $name = '`' . str_replace('`', '``', $constraint['CONSTRAINT_NAME']) . '`';
        splitpro_apply_schema_query("ALTER TABLE {$table} DROP FOREIGN KEY {$name}");
    }
}

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/rest-api.php';
require_once __DIR__ . '/expense-lock.php';
require_once __DIR__ . '/import.php';
require_once __DIR__ . '/recurrence.php';
require_once __DIR__ . '/attachments.php';
require_once __DIR__ . '/comments.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/export.php';
require_once __DIR__ . '/account-privacy.php';
require_once __DIR__ . '/fx.php';
require_once __DIR__ . '/admin-data.php';
