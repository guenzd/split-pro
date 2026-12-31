<?php

if (!defined('ABSPATH')) {
    exit;
}

function splitpro_schedule_recurrence_runner(): void
{
    $hook = 'splitpro_run_recurring_expenses';
    $event = wp_get_scheduled_event($hook);
    if ($event && 'daily' === $event->schedule) {
        return;
    }

    // Replace the legacy event at the same timestamp so the next run stays due.
    wp_schedule_event($event ? $event->timestamp : time() + MINUTE_IN_SECONDS, 'daily', $hook);
}

function splitpro_process_due_recurring_expenses(?string $nowValue = null, ?int $groupId = null): int|WP_Error
{
    global $wpdb;
    $now = splitpro_recurrence_date($nowValue ?? 'now');
    if (is_wp_error($now)) {
        return $now;
    }
    $nowSql = $now->format('Y-m-d H:i:s.u');
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $groupFilter = null === $groupId ? '' : ' AND group_id = %d';
    $query = "SELECT id FROM {$expenses} WHERE repeat_interval IN ('DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY') " .
        "AND next_repeat IS NOT NULL AND next_repeat <= %s AND deleted_at IS NULL{$groupFilter} ORDER BY next_repeat LIMIT 1000";
    $dueIds = $wpdb->get_col(null === $groupId ? $wpdb->prepare($query, $nowSql) : $wpdb->prepare($query, $nowSql, $groupId));
    if ($wpdb->last_error) {
        return new WP_Error('splitpro_recurrence_load_failed', __('Wiederholungen konnten nicht geladen werden.', 'splitpro'));
    }
    $createdCount = 0;
    foreach ($dueIds as $expenseId) {
        for ($catchup = 0; $catchup < 100; $catchup++) {
            try {
                $created = splitpro_create_due_recurring_occurrence((string) $expenseId, $now);
            } catch (Throwable) {
                $wpdb->query('ROLLBACK');
                error_log(sprintf('SplitPro skipped recurring expense %s after an unexpected error.', $expenseId));
                break;
            }
            if (is_wp_error($created)) {
                error_log(sprintf('SplitPro skipped recurring expense %s (%s).', $expenseId, $created->get_error_code()));
                break;
            }
            if (!$created) {
                break;
            }
            $createdCount++;
        }
    }
    return $createdCount;
}

function splitpro_create_due_recurring_occurrence(string $expenseId, DateTimeImmutable $now): bool|WP_Error
{
    global $wpdb;
    $expenses = $wpdb->prefix . 'splitpro_expenses';
    $participants = $wpdb->prefix . 'splitpro_expense_participants';
    $groups = $wpdb->prefix . 'splitpro_groups';
    $wpdb->query('START TRANSACTION');
    $initialGroupId = $wpdb->get_var($wpdb->prepare("SELECT group_id FROM {$expenses} WHERE id = %s", $expenseId));
    if (null !== $initialGroupId) {
        $group = $wpdb->get_row($wpdb->prepare(
            "SELECT name, archived_at FROM {$groups} WHERE id = %d FOR UPDATE",
            (int) $initialGroupId
        ), ARRAY_A);
        if (!$group || null !== $group['archived_at']) {
            $wpdb->query('COMMIT');
            return false;
        }
    }
    $parent = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$expenses} WHERE id = %s FOR UPDATE",
        $expenseId
    ), ARRAY_A);
    if (!$parent || $parent['deleted_at'] || !$parent['next_repeat']) {
        $wpdb->query('COMMIT');
        return false;
    }
    $interval = strtoupper((string) $parent['repeat_interval']);
    if (!in_array($interval, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_recurrence_interval_invalid', __('A recurring expense has an unsupported interval.', 'splitpro'));
    }
    $occurrence = splitpro_recurrence_date((string) $parent['next_repeat']);
    if (is_wp_error($occurrence)) {
        $wpdb->query('ROLLBACK');
        return $occurrence;
    }
    if ($occurrence > $now) {
        $wpdb->query('COMMIT');
        return false;
    }
    if ((null === $parent['group_id']) !== (null === $initialGroupId) || (null !== $parent['group_id'] && (int) $parent['group_id'] !== (int) $initialGroupId)) {
        $wpdb->query('ROLLBACK');
        return false;
    }
    $occurrenceSql = $occurrence->format('Y-m-d H:i:s.u');
    $template = json_decode((string) ($parent['recurrence_template'] ?? ''), true);
    $template = is_array($template) ? $template : [];
    $existing = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$expenses} WHERE recurring_id = %s AND recurrence_at = %s",
        $expenseId,
        $occurrenceSql
    ));
    $anchor = (int) ($parent['repeat_anchor_day'] ?? 0);
    if ($anchor === 0) {
        $anchor = (int) $occurrence->format('j');
        $originalDay = (int) substr($parent['expense_date'], 8, 2);
        if ('MONTHLY' === $interval && $originalDay > $anchor) {
            $previous = $occurrence->modify('first day of previous month');
            if ($anchor === (int) $occurrence->format('t') ||
                ($anchor === (int) $previous->format('t') && $wpdb->get_var($wpdb->prepare(
                    "SELECT 1 FROM {$expenses} WHERE recurring_id = %s AND recurrence_at >= %s AND recurrence_at < %s LIMIT 1",
                    $expenseId,
                    $previous->format('Y-m-01 00:00:00'),
                    $occurrence->format('Y-m-01 00:00:00')
                )))) {
                $anchor = $originalDay;
            }
        }
    }
    $next = splitpro_next_recurrence_date($occurrence, $interval, $anchor);
    if (is_wp_error($next)) {
        $wpdb->query('ROLLBACK');
        return $next;
    }
    $nowSql = current_time('mysql', true);
    $createdOccurrence = false;
    if (!$existing) {
        $sourcePayer = (int) ($template['paid_by'] ?? $parent['paid_by']);
        $participantRows = $template['participants'] ?? $wpdb->get_results($wpdb->prepare(
            "SELECT user_id, amount FROM {$participants} WHERE expense_id = %s ORDER BY user_id",
            $expenseId
        ), ARRAY_A);
        $payers = $wpdb->prefix . 'splitpro_expense_payers';
        $payerRows = $template['payers'] ?? $wpdb->get_results($wpdb->prepare(
            "SELECT user_id, amount FROM {$payers} WHERE expense_id = %s ORDER BY user_id",
            $expenseId
        ), ARRAY_A);
        if (!is_array($participantRows) || count($participantRows) < 2 || !is_array($payerRows)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_recurrence_split_missing', __('Die Aufteilung der wiederkehrenden Buchung fehlt.', 'splitpro'));
        }
        $sourceAmount = (int) ($template['amount'] ?? $parent['amount']);
        $payerRows = $payerRows ?: [['user_id' => $sourcePayer, 'amount' => $sourceAmount]];
        if (null !== $parent['group_id']) {
            $ids = array_values(array_unique(array_map('intval', [
                $sourcePayer,
                ...array_column($participantRows, 'user_id'),
                ...array_column($payerRows, 'user_id'),
            ])));
            $marks = implode(',', array_fill(0, count($ids), '%d'));
            $eligible = $wpdb->get_col($wpdb->prepare(
                "SELECT m.user_id FROM {$wpdb->prefix}splitpro_group_members m
                 LEFT JOIN {$wpdb->prefix}splitpro_imported_people i ON i.id = m.user_id AND i.source_system = 'wordpress_deleted'
                 WHERE m.group_id = %d AND m.user_id IN ({$marks}) AND i.id IS NULL",
                array_merge([(int) $parent['group_id']], $ids)
            ));
            if ($wpdb->last_error || count($eligible) !== count($ids)) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('splitpro_recurrence_member_missing', __('Die Wiederholung enthält ein ehemaliges Gruppenmitglied.', 'splitpro'));
            }
        }
        $validShares = splitpro_validate_expense_shares($participantRows, $payerRows, $sourceAmount);
        if (is_wp_error($validShares)) {
            $wpdb->query('ROLLBACK');
            return $validShares;
        }
        $sourceCurrency = (string) ($template['currency'] ?? $parent['currency']);
        if (isset($group) && !splitpro_is_fallback_group_name((string) $group['name']) && 'EUR' !== $sourceCurrency) {
            $rates = splitpro_get_ecb_exchange_rates();
            if (is_wp_error($rates)) {
                $wpdb->query('ROLLBACK');
                return $rates;
            }
            $conversion = splitpro_convert_expense_amounts(
                $sourceAmount,
                $sourceCurrency,
                $sourcePayer,
                $participantRows,
                $payerRows,
                $rates['rates']
            );
            if (is_wp_error($conversion)) {
                $wpdb->query('ROLLBACK');
                return $conversion;
            }
            $template = array_replace($template, $conversion, [
                'currency' => 'EUR',
                'original_currency' => $template['original_currency'] ?? $sourceCurrency,
                'original_amount' => $template['original_amount'] ?? $sourceAmount,
                'exchange_rate' => (float) ($template['exchange_rate'] ?? 1) / (float) $rates['rates'][$sourceCurrency],
                'exchange_rate_date' => $rates['date'],
            ]);
        }
        $id = wp_generate_uuid4();
        $inserted = $wpdb->insert($expenses, [
            'id' => $id,
            'name' => (string) ($template['name'] ?? $parent['name']),
            'category' => (string) ($template['category'] ?? $parent['category']),
            'split_type' => (string) ($template['split_type'] ?? $parent['split_type']),
            'group_id' => $parent['group_id'],
            'paid_by' => (int) ($template['paid_by'] ?? $parent['paid_by']),
            'added_by' => $parent['added_by'],
            'currency' => (string) ($template['currency'] ?? $parent['currency']),
            'amount' => (int) ($template['amount'] ?? $parent['amount']),
            'original_currency' => $template['original_currency'] ?? $parent['original_currency'],
            'original_amount' => $template['original_amount'] ?? $parent['original_amount'],
            'exchange_rate' => $template['exchange_rate'] ?? $parent['exchange_rate'],
            'exchange_rate_date' => $template['exchange_rate_date'] ?? $parent['exchange_rate_date'],
            'expense_date' => $occurrenceSql,
            'recurring_id' => $expenseId,
            'recurrence_at' => $occurrenceSql,
            'created_at' => $nowSql,
            'updated_at' => $nowSql,
        ]);
        if (false === $inserted) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_recurrence_insert_failed', __('Could not create a recurring expense occurrence.', 'splitpro'));
        }
        $createdOccurrence = true;
        $rows = $template['participants'] ?? $participantRows;
        foreach ($rows as $row) {
            if (false === $wpdb->insert($participants, [
                'expense_id' => $id,
                'user_id' => (int) $row['user_id'],
                'amount' => (int) $row['amount'],
            ])) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('splitpro_recurrence_split_copy_failed', __('Could not copy recurring expense participants.', 'splitpro'));
            }
        }
        $payerRows = $template['payers'] ?? $payerRows;
        foreach ($payerRows as $row) {
            if (false === $wpdb->insert($payers, [
                'expense_id' => $id,
                'user_id' => (int) $row['user_id'],
                'amount' => (int) $row['amount'],
            ])) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('splitpro_recurrence_payer_copy_failed', __('Could not copy recurring payment payers.', 'splitpro'));
            }
        }
    }
    $updated = $wpdb->update($expenses, ['next_repeat' => $next->format('Y-m-d H:i:s.u'), 'repeat_anchor_day' => $anchor], ['id' => $expenseId]);
    if (false === $updated) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_recurrence_advance_failed', __('Could not advance the next recurring expense date.', 'splitpro'));
    }
    if ($createdOccurrence && !splitpro_audit_record(
        (int) $parent['group_id'],
        $id,
        'recurrence_created',
        sprintf(__('Wiederkehrende Zahlung erstellt: %s', 'splitpro'), (string) $parent['name']),
        ['series_id' => $expenseId, 'occurrence_date' => $occurrenceSql],
        null,
        0
    )) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('splitpro_audit_log_write_failed', __('Could not record this recurring payment.', 'splitpro'));
    }
    $wpdb->query('COMMIT');
    return true;
}

function splitpro_recurrence_date(string $value): DateTimeImmutable|WP_Error
{
    try {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
    } catch (Exception) {
        return new WP_Error('splitpro_recurrence_date_invalid', __('A recurring expense date is invalid.', 'splitpro'));
    }
}

function splitpro_next_recurrence_date(DateTimeImmutable $date, string $interval, ?int $anchor = null): DateTimeImmutable|WP_Error
{
    return match ($interval) {
        'DAILY' => $date->modify('+1 day'),
        'WEEKLY' => $date->modify('+1 week'),
        'MONTHLY' => splitpro_monthly_recurrence_date($date, $anchor),
        'YEARLY' => splitpro_yearly_recurrence_date($date, $anchor),
        default => new WP_Error('splitpro_recurrence_interval_invalid', __('A recurring expense has an unsupported interval.', 'splitpro')),
    };
}

function splitpro_monthly_recurrence_date(DateTimeImmutable $date, ?int $anchor = null): DateTimeImmutable
{
    $targetMonth = $date->modify('first day of next month');
    $day = min($anchor ?? (int) $date->format('j'), (int) $targetMonth->format('t'));
    return $targetMonth->setDate((int) $targetMonth->format('Y'), (int) $targetMonth->format('n'), $day)
        ->setTime((int) $date->format('G'), (int) $date->format('i'), (int) $date->format('s'), (int) $date->format('u'));
}

function splitpro_yearly_recurrence_date(DateTimeImmutable $date, ?int $anchor = null): DateTimeImmutable
{
    $year = (int) $date->format('Y') + 1;
    $month = (int) $date->format('n');
    $day = min($anchor ?? (int) $date->format('j'), cal_days_in_month(CAL_GREGORIAN, $month, $year));
    return $date->setDate($year, $month, $day);
}

/** Preserve the original calendar day if the suggested next date was clipped. */
function splitpro_repeat_anchor(string $date, string $nextRepeat, string $interval): int
{
    $first = splitpro_recurrence_date($date);
    if ($first instanceof DateTimeImmutable) {
        $suggested = splitpro_next_recurrence_date($first, $interval);
        if ($suggested instanceof DateTimeImmutable && $suggested->format('Y-m-d') === substr($nextRepeat, 0, 10)) {
            return (int) $first->format('j');
        }
    }
    return (int) substr($nextRepeat, 8, 2);
}
