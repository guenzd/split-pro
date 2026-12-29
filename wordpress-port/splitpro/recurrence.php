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
    $createdCount = 0;
    foreach ($dueIds as $expenseId) {
        for ($catchup = 0; $catchup < 100; $catchup++) {
            $created = splitpro_create_due_recurring_occurrence((string) $expenseId, $now);
            if (is_wp_error($created)) {
                return $created;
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
    $next = splitpro_next_recurrence_date($occurrence, $interval);
    if (is_wp_error($next)) {
        $wpdb->query('ROLLBACK');
        return $next;
    }
    $nowSql = current_time('mysql', true);
    $createdOccurrence = false;
    if (!$existing) {
        $sourceCurrency = (string) ($template['currency'] ?? $parent['currency']);
        if (isset($group) && !splitpro_is_fallback_group_name((string) $group['name']) && 'EUR' !== $sourceCurrency) {
            $rates = splitpro_get_ecb_exchange_rates();
            if (is_wp_error($rates)) {
                $wpdb->query('ROLLBACK');
                return $rates;
            }
            $sourceAmount = (int) ($template['amount'] ?? $parent['amount']);
            $sourcePayer = (int) ($template['paid_by'] ?? $parent['paid_by']);
            $participantRows = $template['participants'] ?? $wpdb->get_results($wpdb->prepare(
                "SELECT user_id, amount FROM {$participants} WHERE expense_id = %s ORDER BY user_id",
                $expenseId
            ), ARRAY_A);
            $payerRows = $template['payers'] ?? $wpdb->get_results($wpdb->prepare(
                "SELECT user_id, amount FROM {$wpdb->prefix}splitpro_expense_payers WHERE expense_id = %s ORDER BY user_id",
                $expenseId
            ), ARRAY_A);
            if (!is_array($participantRows) || count($participantRows) < 2 || !is_array($payerRows)) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('splitpro_recurrence_split_missing', __('Die Aufteilung der wiederkehrenden Buchung fehlt.', 'splitpro'));
            }
            $conversion = splitpro_convert_expense_amounts(
                $sourceAmount,
                $sourceCurrency,
                $sourcePayer,
                $participantRows,
                $payerRows ?: [['user_id' => $sourcePayer, 'amount' => $sourceAmount]],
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
        $rows = $template['participants'] ?? null;
        if (!is_array($rows) || count($rows) < 2) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT user_id, amount FROM {$participants} WHERE expense_id = %s",
                $expenseId
            ), ARRAY_A);
        }
        if (count($rows) < 2) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_recurrence_split_missing', __('A recurring expense has no valid participant split.', 'splitpro'));
        }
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
        $payers = $wpdb->prefix . 'splitpro_expense_payers';
        $payerRows = $template['payers'] ?? null;
        if (!is_array($payerRows)) {
            $payerRows = $wpdb->get_results($wpdb->prepare(
                "SELECT user_id, amount FROM {$payers} WHERE expense_id = %s",
                $expenseId
            ), ARRAY_A);
        }
        if (!is_array($payerRows)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('splitpro_recurrence_payers_missing', __('A recurring payment has invalid payer data.', 'splitpro'));
        }
        if (!$payerRows) {
            $payerRows = [[
                'user_id' => (int) $parent['paid_by'],
                'amount' => (int) $parent['amount'],
            ]];
        }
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
    $updated = $wpdb->update($expenses, ['next_repeat' => $next->format('Y-m-d H:i:s.u')], ['id' => $expenseId]);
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

function splitpro_next_recurrence_date(DateTimeImmutable $date, string $interval): DateTimeImmutable|WP_Error
{
    return match ($interval) {
        'DAILY' => $date->modify('+1 day'),
        'WEEKLY' => $date->modify('+1 week'),
        'MONTHLY' => splitpro_monthly_recurrence_date($date),
        'YEARLY' => splitpro_yearly_recurrence_date($date),
        default => new WP_Error('splitpro_recurrence_interval_invalid', __('A recurring expense has an unsupported interval.', 'splitpro')),
    };
}

function splitpro_monthly_recurrence_date(DateTimeImmutable $date): DateTimeImmutable
{
    $targetMonth = $date->modify('first day of next month');
    $day = min((int) $date->format('j'), (int) $targetMonth->format('t'));
    return $targetMonth->setDate((int) $targetMonth->format('Y'), (int) $targetMonth->format('n'), $day)
        ->setTime((int) $date->format('G'), (int) $date->format('i'), (int) $date->format('s'), (int) $date->format('u'));
}

function splitpro_yearly_recurrence_date(DateTimeImmutable $date): DateTimeImmutable
{
    $year = (int) $date->format('Y') + 1;
    $month = (int) $date->format('n');
    $day = min((int) $date->format('j'), cal_days_in_month(CAL_GREGORIAN, $month, $year));
    return $date->setDate($year, $month, $day);
}
