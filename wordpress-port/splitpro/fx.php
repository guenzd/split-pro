<?php

if (!defined('ABSPATH')) {
    exit;
}

const SPLITPRO_ECB_FX_URL = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml?c843f1495c8767c157efc22fa99ab5d4';
const SPLITPRO_ECB_FX_OPTION = 'splitpro_ecb_rates_latest_v1';
const SPLITPRO_ECB_FX_CRON_HOOK = 'splitpro_refresh_ecb_exchange_rates';

function splitpro_schedule_ecb_exchange_rate_refresh(): void
{
    if (!wp_next_scheduled(SPLITPRO_ECB_FX_CRON_HOOK)) {
        wp_schedule_event(time() + 5 * MINUTE_IN_SECONDS, 'daily', SPLITPRO_ECB_FX_CRON_HOOK);
    }
}

function splitpro_refresh_ecb_exchange_rates(): array|WP_Error
{
    $response = wp_remote_get(SPLITPRO_ECB_FX_URL, [
        'timeout' => 8,
        'redirection' => 2,
        'headers' => ['Accept' => 'application/xml,text/xml;q=0.9'],
        'user-agent' => 'SplitPro WordPress plugin',
    ]);
    if (is_wp_error($response) || 200 !== wp_remote_retrieve_response_code($response)) {
        return new WP_Error('splitpro_fx_unavailable', __('ECB exchange rates are temporarily unavailable.', 'splitpro'), ['status' => 503]);
    }
    $xml = wp_remote_retrieve_body($response);
    if (!is_string($xml) || strlen($xml) > 250000) {
        return new WP_Error('splitpro_fx_invalid_response', __('The ECB exchange-rate response was invalid.', 'splitpro'), ['status' => 502]);
    }
    if (!preg_match("/<Cube\\s+time=['\"](\\d{4}-\\d{2}-\\d{2})['\"]\\s*>(.*?)<\\/Cube>/s", $xml, $dateBlock)) {
        return new WP_Error('splitpro_fx_invalid_response', __('The ECB exchange-rate response did not contain a dated rate table.', 'splitpro'), ['status' => 502]);
    }
    $rates = ['EUR' => '1'];
    preg_match_all("/<Cube\\s+currency=['\"]([A-Z]{3})['\"]\\s+rate=['\"]([0-9]+(?:\\.[0-9]+)?)['\"]\\s*\\/>/", $dateBlock[2], $matches, PREG_SET_ORDER);
    foreach ($matches as $match) {
        if ((float) $match[2] > 0) {
            $rates[$match[1]] = $match[2];
        }
    }
    if (count($rates) < 10) {
        return new WP_Error('splitpro_fx_invalid_response', __('The ECB exchange-rate response did not contain enough rates.', 'splitpro'), ['status' => 502]);
    }
    $result = ['date' => $dateBlock[1], 'base_currency' => 'EUR', 'rates' => $rates, 'fetched_at' => time()];
    update_option(SPLITPRO_ECB_FX_OPTION, $result, false);
    set_transient('splitpro_ecb_rates_v1', $result, 6 * HOUR_IN_SECONDS);
    return $result;
}

function splitpro_get_ecb_exchange_rates(): array|WP_Error
{
    $cached = get_transient('splitpro_ecb_rates_v1');
    if (is_array($cached) && isset($cached['date'], $cached['rates']) && is_array($cached['rates'])) {
        return $cached;
    }
    $stored = get_option(SPLITPRO_ECB_FX_OPTION);
    if (is_array($stored) && isset($stored['date'], $stored['rates']) && is_array($stored['rates'])) {
        set_transient('splitpro_ecb_rates_v1', $stored, 6 * HOUR_IN_SECONDS);
        return $stored;
    }
    return splitpro_refresh_ecb_exchange_rates();
}

function splitpro_convert_minor_amount(int $amount, string $source, string $target, array $rates): int|WP_Error
{
    if ($source === $target) {
        return $amount;
    }
    if (!isset($rates[$source], $rates[$target]) || !is_numeric($rates[$source]) || !is_numeric($rates[$target])) {
        return new WP_Error('splitpro_fx_currency_missing', __('The ECB does not currently publish a rate for this currency.', 'splitpro'), ['status' => 422]);
    }
    if (abs($amount) > 9007199254740991) {
        return new WP_Error('splitpro_fx_amount_too_large', __('This amount is too large to convert safely.', 'splitpro'), ['status' => 400]);
    }
    $factor = (float) $rates[$target] / (float) $rates[$source];
    $converted = round($amount * $factor, 0, PHP_ROUND_HALF_UP);
    if (!is_finite($converted) || $converted > PHP_INT_MAX || $converted < PHP_INT_MIN) {
        return new WP_Error('splitpro_fx_amount_overflow', __('The converted amount is outside the supported range.', 'splitpro'), ['status' => 400]);
    }
    return (int) $converted;
}

function splitpro_convert_expense_amounts(
    int $amount,
    string $currency,
    int $paidBy,
    array $participants,
    array $payers,
    array $rates,
    string $target = 'EUR'
): array|WP_Error {
    $total = splitpro_convert_minor_amount($amount, $currency, $target, $rates);
    if (is_wp_error($total)) {
        return $total;
    }
    if ($amount > 0 && $total === 0) {
        return new WP_Error('splitpro_fx_rounded_to_zero', __('Der umgerechnete Betrag liegt unter einem Cent.', 'splitpro'), ['status' => 422]);
    }

    $primaryParticipant = null;
    $remainder = 0;
    foreach ($participants as $index => $participant) {
        if ((int) $participant['user_id'] === $paidBy) {
            $primaryParticipant = $index;
            continue;
        }
        $converted = splitpro_convert_minor_amount((int) $participant['amount'], $currency, $target, $rates);
        if (is_wp_error($converted)) {
            return $converted;
        }
        if (($converted > 0 && $remainder < PHP_INT_MIN + $converted) ||
            ($converted < 0 && $remainder > PHP_INT_MAX + $converted)) {
            return new WP_Error('splitpro_fx_amount_overflow', __('Die Aufteilung ist zu groß für die Umrechnung.', 'splitpro'), ['status' => 422]);
        }
        $participants[$index]['amount'] = $converted;
        $remainder -= $converted;
    }
    if (null === $primaryParticipant) {
        return new WP_Error('splitpro_fx_payer_missing', __('Der Hauptzahler fehlt in der Aufteilung.', 'splitpro'), ['status' => 422]);
    }
    $participants[$primaryParticipant]['amount'] = $remainder;

    // Round cumulative contributions so they add up to the rounded total.
    $sourceSubtotal = 0;
    $convertedSubtotal = 0;
    foreach ($payers as $index => $payer) {
        $sourceSubtotal += (int) $payer['amount'];
        $nextSubtotal = splitpro_convert_minor_amount($sourceSubtotal, $currency, $target, $rates);
        if (is_wp_error($nextSubtotal)) {
            return $nextSubtotal;
        }
        $payers[$index]['amount'] = $nextSubtotal - $convertedSubtotal;
        $convertedSubtotal = $nextSubtotal;
    }
    if ($payers && $convertedSubtotal !== $total) {
        return new WP_Error('splitpro_fx_payer_total_invalid', __('Die Beiträge der Bezahler passen nicht zum Betrag.', 'splitpro'), ['status' => 422]);
    }
    return ['amount' => $total, 'participants' => $participants, 'payers' => $payers];
}
