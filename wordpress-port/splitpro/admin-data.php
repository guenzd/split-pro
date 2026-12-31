<?php

if (!defined('ABSPATH')) {
    exit;
}

const SPLITPRO_FULL_BACKUP_HASH_META = 'splitpro_admin_backup_sha256';
const SPLITPRO_FULL_BACKUP_TIME_META = 'splitpro_admin_backup_created_at';
const SPLITPRO_FULL_BACKUP_MAX_AGE = 86400;

/** @return array<string, array{table: string, order: string}> */
function splitpro_full_backup_table_map(): array|WP_Error
{
    global $wpdb;
    $map = [];
    foreach ([
        'groups' => 'id',
        'group_default_splits' => 'group_id',
        'group_members' => 'group_id, user_id',
        'imported_people' => 'id',
        'expenses' => 'id',
        'expense_participants' => 'expense_id, user_id',
        'expense_payers' => 'expense_id, user_id',
        'expense_attachments' => 'id',
        'expense_notes' => 'id',
        'audit_log' => 'id',
    ] as $suffix => $order) {
        $table = $wpdb->prefix . 'splitpro_' . $suffix;
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            return new WP_Error(
                'splitpro_backup_table_missing',
                sprintf(__('Vollbackup abgebrochen: Tabelle %s fehlt.', 'splitpro'), $table),
                ['status' => 500]
            );
        }
        $map[$suffix] = ['table' => $table, 'order' => $order];
    }
    return $map;
}

/** @return array<string, mixed>|WP_Error */
function splitpro_full_backup_snapshot(): array|WP_Error
{
    global $wpdb;
    $tables = splitpro_full_backup_table_map();
    if (is_wp_error($tables)) {
        return $tables;
    }
    $tableData = [];
    foreach ($tables as $suffix => $definition) {
        $sqlTable = '`' . str_replace('`', '``', $definition['table']) . '`';
        $rows = $wpdb->get_results("SELECT * FROM {$sqlTable} ORDER BY {$definition['order']}", ARRAY_A);
        if (!is_array($rows)) {
            return new WP_Error(
                'splitpro_backup_read_failed',
                sprintf(__('Vollbackup abgebrochen: Tabelle %s konnte nicht gelesen werden.', 'splitpro'), $definition['table']),
                ['status' => 500]
            );
        }
        if ('expenses' === $suffix) {
            foreach ($rows as &$row) {
                unset($row['edit_lock_token'], $row['edit_lock_user_id'], $row['edit_lock_until']);
            }
            unset($row);
        }
        if ('expense_attachments' === $suffix) {
            foreach ($rows as &$row) {
                $row['file_data_base64'] = base64_encode((string) $row['file_data']);
                unset($row['file_data']);
            }
            unset($row);
        }
        $tableData[$suffix] = $rows;
    }
    $options = $wpdb->get_results(
        "SELECT option_name, option_value, autoload FROM {$wpdb->options} " .
        "WHERE LEFT(option_name, 9) = 'splitpro_' AND option_name <> '" . SPLITPRO_FULL_BACKUP_HASH_META . "' " .
        'ORDER BY option_name',
        ARRAY_A
    );
    if (!is_array($options)) {
        return new WP_Error('splitpro_backup_options_failed', __('SplitPro-Optionen konnten nicht gesichert werden.', 'splitpro'), ['status' => 500]);
    }
    $userMeta = $wpdb->get_results(
        "SELECT umeta_id, user_id, meta_key, meta_value FROM {$wpdb->usermeta} " .
        "WHERE LEFT(meta_key, 9) = 'splitpro_' AND meta_key NOT IN ('" . SPLITPRO_FULL_BACKUP_HASH_META . "', '" . SPLITPRO_FULL_BACKUP_TIME_META . "') " .
        'ORDER BY user_id, meta_key, umeta_id',
        ARRAY_A
    );
    if (!is_array($userMeta)) {
        return new WP_Error('splitpro_backup_user_meta_failed', __('SplitPro-Benutzereinstellungen konnten nicht gesichert werden.', 'splitpro'), ['status' => 500]);
    }
    $wordpressUserIds = [];
    foreach ([
        ['groups', 'created_by'],
        ['group_members', 'user_id'],
        ['expenses', 'paid_by'],
        ['expenses', 'added_by'],
        ['expenses', 'deleted_by'],
        ['expenses', 'updated_by'],
        ['expense_participants', 'user_id'],
        ['expense_payers', 'user_id'],
        ['expense_attachments', 'uploaded_by'],
        ['expense_notes', 'user_id'],
        ['audit_log', 'actor_user_id'],
    ] as [$tableName, $column]) {
        foreach ($tableData[$tableName] as $row) {
            $userId = (int) ($row[$column] ?? 0);
            if ($userId > 0) {
                $wordpressUserIds[$userId] = $userId;
            }
        }
    }
    foreach ($userMeta as $row) {
        $userId = (int) $row['user_id'];
        if ($userId > 0) {
            $wordpressUserIds[$userId] = $userId;
        }
    }
    $wordpressUsers = [];
    if ($wordpressUserIds) {
        $ids = array_values($wordpressUserIds);
        $marks = implode(',', array_fill(0, count($ids), '%d'));
        $wordpressUsers = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT ID AS id, user_login, user_email, display_name FROM {$wpdb->users} " .
                "WHERE ID IN ({$marks}) ORDER BY ID",
                $ids
            ),
            ARRAY_A
        );
        if (!is_array($wordpressUsers)) {
            return new WP_Error('splitpro_backup_users_failed', __('WordPress-Kontozuordnungen konnten nicht gesichert werden.', 'splitpro'), ['status' => 500]);
        }
    }
    return [
        'format' => 'splitpro-full-backup-v1',
        'schema_version' => (string) get_option('splitpro_schema_version', ''),
        'site_url' => home_url('/'),
        'tables' => $tableData,
        'wordpress_users' => $wordpressUsers,
        'options' => $options,
        'user_meta' => $userMeta,
    ];
}

/** @return array<string, mixed>|WP_Error */
function splitpro_create_full_backup(int $actorId): array|WP_Error
{
    if (!user_can($actorId, 'manage_options')) {
        return new WP_Error('splitpro_backup_forbidden', __('Nur Administratoren dürfen ein Vollbackup erstellen.', 'splitpro'), ['status' => 403]);
    }
    $snapshot = splitpro_full_backup_snapshot();
    if (is_wp_error($snapshot)) {
        return $snapshot;
    }
    $canonical = wp_json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($canonical)) {
        return new WP_Error('splitpro_backup_encode_failed', __('Das Vollbackup konnte nicht als JSON erstellt werden.', 'splitpro'), ['status' => 500]);
    }
    $checksum = hash('sha256', $canonical);
    return [
        'backup' => $snapshot,
        'sha256' => $checksum,
        'created_at' => gmdate('c'),
        'table_counts' => array_map('count', $snapshot['tables']),
    ];
}

function splitpro_render_data_safety_panel(): void
{
    $actorId = get_current_user_id();
    $createdAt = (int) get_user_meta($actorId, SPLITPRO_FULL_BACKUP_TIME_META, true);
    ?>
    <hr>
    <section aria-labelledby="splitpro-data-safety-title">
        <h2 id="splitpro-data-safety-title"><?php esc_html_e('Datensicherung und Daten löschen', 'splitpro'); ?></h2>
        <p><?php esc_html_e('Das Vollbackup enthält alle SplitPro-Tabellen, Belege, Importdaten, Gruppenwährungen, Wechselkurse und SplitPro-Benutzereinstellungen. WordPress-Passwörter und andere WordPress-Daten werden nicht exportiert.', 'splitpro'); ?></p>
        <form id="splitpro-full-backup-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php', 'relative')); ?>">
            <input type="hidden" name="action" value="splitpro_full_backup">
            <?php wp_nonce_field('splitpro_full_backup'); ?>
            <?php submit_button(__('Vollständiges JSON-Backup herunterladen', 'splitpro'), 'primary', 'submit', false); ?>
        </form>
        <p id="splitpro-backup-status" class="description" role="status" aria-live="polite">
            <?php if ($createdAt > 0) : ?>
                <?php esc_html_e('Backup erstellt. Die Löschung prüft zusätzlich, ob die Daten seit dem Backup unverändert sind.', 'splitpro'); ?>
            <?php endif; ?>
        </p>
        <h3><?php esc_html_e('Alle SplitPro-Daten löschen', 'splitpro'); ?></h3>
        <?php if ($createdAt > 0) : ?>
            <p class="description">
                <?php
                printf(
                    esc_html__('Letztes Vollbackup erstellt: %s. Löschung ist nur möglich, solange die SplitPro-Daten seitdem unverändert sind (maximal 24 Stunden).', 'splitpro'),
                    esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $createdAt))
                );
                ?>
            </p>
        <?php else : ?>
            <p class="description"><?php esc_html_e('Erstelle zuerst ein Vollbackup. Ohne erfolgreich erstelltes Backup ist die Löschung gesperrt.', 'splitpro'); ?></p>
        <?php endif; ?>
        <form id="splitpro-delete-all-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php', 'relative')); ?>" onsubmit="return window.confirm('<?php echo esc_js(__('Achtung: Alle SplitPro-Daten werden dauerhaft gelöscht. Fortfahren?', 'splitpro')); ?>');">
            <input type="hidden" name="action" value="splitpro_delete_all_data">
            <?php wp_nonce_field('splitpro_delete_all_data'); ?>
            <p><label><input type="checkbox" name="backup_saved" value="1" required> <?php esc_html_e('Ich habe das heruntergeladene Vollbackup an einem sicheren Ort gespeichert.', 'splitpro'); ?></label></p>
            <p><label for="splitpro-delete-confirmation"><?php esc_html_e('Zur Bestätigung exakt SPLITPRO LÖSCHEN eingeben', 'splitpro'); ?></label><br>
                <input id="splitpro-delete-confirmation" type="text" name="confirmation" autocomplete="off" required></p>
            <p><label for="splitpro-admin-password"><?php esc_html_e('WordPress-Kennwort erneut eingeben', 'splitpro'); ?></label><br>
                <input id="splitpro-admin-password" type="password" name="current_password" autocomplete="current-password" required></p>
            <?php submit_button(__('Alle SplitPro-Daten endgültig löschen', 'splitpro'), 'delete', 'submit', false, array_merge(['id' => 'splitpro-delete-button'], $createdAt > 0 ? [] : ['disabled' => 'disabled'])); ?>
        </form>
    </section>
    <script>
    (() => {
      const form = document.getElementById('splitpro-full-backup-form');
      if (!form) return;
      form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = form.querySelector('button[type="submit"]');
        const status = document.getElementById('splitpro-backup-status');
        if (button) button.disabled = true;
        if (status) status.textContent = '<?php echo esc_js(__('Vollbackup wird erstellt …', 'splitpro')); ?>';
        try {
          const response = await fetch(form.getAttribute('action'), { method: 'POST', body: new FormData(form), credentials: 'same-origin' });
          if (!response.ok) throw new Error(await response.text());
          if (!(response.headers.get('Content-Type') || '').includes('application/json')) {
            throw new Error('<?php echo esc_js(__('WordPress hat kein gültiges JSON-Backup zurückgegeben. Die Löschung bleibt gesperrt.', 'splitpro')); ?>');
          }
          const blob = await response.blob();
          const url = URL.createObjectURL(blob);
          const link = document.createElement('a');
          const disposition = response.headers.get('Content-Disposition') || '';
          const filename = disposition.match(/filename=([^;]+)/i);
          link.href = url;
          link.download = filename ? filename[1].replace(/["']/g, '') : 'splitpro-full-backup.json';
          document.body.append(link);
          link.click();
          link.remove();
          window.setTimeout(() => URL.revokeObjectURL(url), 30000);
          const deleteButton = document.getElementById('splitpro-delete-button');
          if (deleteButton) deleteButton.disabled = false;
          if (status) status.textContent = '<?php echo esc_js(__('Vollbackup erfolgreich erstellt und heruntergeladen. Die Löschung ist freigeschaltet, solange die Daten unverändert bleiben.', 'splitpro')); ?>';
        } catch (error) {
          if (button) button.disabled = false;
          if (status) status.textContent = error instanceof Error ? error.message : '<?php echo esc_js(__('Vollbackup fehlgeschlagen.', 'splitpro')); ?>';
        }
      });
    })();
    </script>
    <?php
}

function splitpro_handle_full_backup(): never
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Nur Administratoren dürfen ein Vollbackup erstellen.', 'splitpro'), '', ['response' => 403]);
    }
    check_admin_referer('splitpro_full_backup');
    $result = splitpro_create_full_backup(get_current_user_id());
    if (is_wp_error($result)) {
        wp_die(esc_html($result->get_error_message()), '', ['response' => 500]);
    }
    $json = wp_json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($json)) {
        wp_die(esc_html__('Das Vollbackup konnte nicht ausgegeben werden.', 'splitpro'), '', ['response' => 500]);
    }
    update_user_meta(get_current_user_id(), SPLITPRO_FULL_BACKUP_HASH_META, $result['sha256']);
    update_user_meta(get_current_user_id(), SPLITPRO_FULL_BACKUP_TIME_META, time());
    nocache_headers();
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename=splitpro-full-backup-' . gmdate('Y-m-d-His') . '.json');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . strlen($json));
    echo $json;
    exit;
}

/** @return array{deleted_tables: int}|WP_Error */
function splitpro_delete_all_plugin_data(int $actorId): array|WP_Error
{
    global $wpdb;
    if (!user_can($actorId, 'manage_options')) {
        return new WP_Error('splitpro_delete_forbidden', __('Nur Administratoren dürfen SplitPro-Daten löschen.', 'splitpro'), ['status' => 403]);
    }
    $backupHash = (string) get_user_meta($actorId, SPLITPRO_FULL_BACKUP_HASH_META, true);
    $backupTime = (int) get_user_meta($actorId, SPLITPRO_FULL_BACKUP_TIME_META, true);
    if ('' === $backupHash || $backupTime <= 0 || time() - $backupTime > SPLITPRO_FULL_BACKUP_MAX_AGE) {
        return new WP_Error('splitpro_delete_backup_required', __('Erstelle vor dem Löschen ein aktuelles Vollbackup.', 'splitpro'), ['status' => 400]);
    }
    $snapshot = splitpro_full_backup_snapshot();
    if (is_wp_error($snapshot)) {
        return $snapshot;
    }
    $canonical = wp_json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($canonical) || !hash_equals($backupHash, hash('sha256', $canonical))) {
        return new WP_Error('splitpro_delete_backup_stale', __('Die SplitPro-Daten haben sich seit dem Backup geändert. Erstelle ein neues Vollbackup.', 'splitpro'), ['status' => 409]);
    }
    $tables = splitpro_full_backup_table_map();
    if (is_wp_error($tables)) {
        return $tables;
    }
    if (false === $wpdb->query('START TRANSACTION')) {
        return new WP_Error('splitpro_delete_transaction_failed', __('Die sichere Löschtransaktion konnte nicht gestartet werden.', 'splitpro'), ['status' => 500]);
    }
    foreach ([
        'audit_log', 'expense_notes', 'expense_attachments', 'expense_payers', 'expense_participants',
        'expenses', 'group_default_splits', 'group_members', 'groups', 'imported_people',
    ] as $suffix) {
        $table = '`' . str_replace('`', '``', $tables[$suffix]['table']) . '`';
        if (false === $wpdb->query("DELETE FROM {$table}")) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_delete_table_failed', __('Löschen abgebrochen; die Datenbanktransaktion wurde zurückgerollt.', 'splitpro'), ['status' => 500]);
        }
    }
    $usersWithSplitproMeta = $wpdb->get_col(
        "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE LEFT(meta_key, 9) = 'splitpro_'"
    );
    if (false === $wpdb->query(
        "DELETE FROM {$wpdb->options} WHERE LEFT(option_name, 9) = 'splitpro_' " .
        "AND option_name <> 'splitpro_schema_version'"
    ) || false === $wpdb->query(
        "DELETE FROM {$wpdb->options} WHERE LEFT(option_name, 20) = '_transient_splitpro_' " .
        "OR LEFT(option_name, 28) = '_transient_timeout_splitpro_'"
    ) || false === $wpdb->query(
        "DELETE FROM {$wpdb->usermeta} WHERE LEFT(meta_key, 9) = 'splitpro_'"
    )) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_delete_metadata_failed', __('Löschen abgebrochen; die Datenbanktransaktion wurde zurückgerollt.', 'splitpro'), ['status' => 500]);
    }
    if (false === $wpdb->query('COMMIT')) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_delete_commit_failed', __('Die Löschung konnte nicht sicher abgeschlossen werden.', 'splitpro'), ['status' => 500]);
    }
    foreach ($usersWithSplitproMeta as $userId) {
        wp_cache_delete((int) $userId, 'user_meta');
    }
    delete_transient('splitpro_ecb_rates_v1');
    return ['deleted_tables' => count($tables)];
}

function splitpro_handle_delete_all_data(): never
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Nur Administratoren dürfen SplitPro-Daten löschen.', 'splitpro'), '', ['response' => 403]);
    }
    check_admin_referer('splitpro_delete_all_data');
    $actorId = get_current_user_id();
    $user = get_userdata($actorId);
    $confirmation = sanitize_text_field(wp_unslash($_POST['confirmation'] ?? ''));
    $password = (string) wp_unslash($_POST['current_password'] ?? '');
    if ('1' !== (string) wp_unslash($_POST['backup_saved'] ?? '') || 'SPLITPRO LÖSCHEN' !== $confirmation || !$user || !wp_check_password($password, $user->user_pass, $actorId)) {
        wp_die(esc_html__('Löschung abgebrochen: Backup-Bestätigung, Kennwort oder Bestätigungstext ist ungültig.', 'splitpro'), '', ['response' => 400]);
    }
    $result = splitpro_delete_all_plugin_data($actorId);
    if (is_wp_error($result)) {
        wp_die(esc_html($result->get_error_message()), '', ['response' => 409]);
    }
    wp_safe_redirect(add_query_arg(['page' => 'splitpro-admin', 'splitpro_deleted' => '1'], admin_url('admin.php')));
    exit;
}
