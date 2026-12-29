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

$oldOption = get_option(SPLITPRO_ECB_FX_OPTION, null);
$oldTransient = get_transient('splitpro_ecb_rates_v1');
$hadOption = false !== get_option(SPLITPRO_ECB_FX_OPTION, false);
$hadTransient = false !== $oldTransient;
$xml = "<gesmes:Envelope><Cube><Cube time='2026-12-22'>" .
    "<Cube currency='USD' rate='1.2'/><Cube currency='JPY' rate='180'/>" .
    "<Cube currency='BGN' rate='1.9558'/><Cube currency='CZK' rate='24.3'/>" .
    "<Cube currency='DKK' rate='7.46'/><Cube currency='GBP' rate='0.87'/>" .
    "<Cube currency='HUF' rate='390'/><Cube currency='PLN' rate='4.3'/>" .
    "<Cube currency='RON' rate='4.97'/><Cube currency='SEK' rate='11.2'/>" .
    "</Cube></Cube></gesmes:Envelope>";

try {
    splitpro_schedule_ecb_exchange_rate_refresh();
    if (!wp_next_scheduled(SPLITPRO_ECB_FX_CRON_HOOK)) {
        throw new RuntimeException('The daily ECB refresh was not scheduled.');
    }

    $mockResponse = static fn () => [
        'headers' => [],
        'body' => $xml,
        'response' => ['code' => 200, 'message' => 'OK'],
        'cookies' => [],
        'filename' => null,
    ];
    add_filter('pre_http_request', $mockResponse, 10, 3);
    $refreshed = splitpro_refresh_ecb_exchange_rates();
    remove_filter('pre_http_request', $mockResponse, 10);
    if (is_wp_error($refreshed) || '2026-12-22' !== ($refreshed['date'] ?? null) || '1.2' !== ($refreshed['rates']['USD'] ?? null) ||
        (int) ($refreshed['fetched_at'] ?? 0) < time() - 10) {
        throw new RuntimeException('The daily refresh did not parse and persist the ECB feed.');
    }

    delete_transient('splitpro_ecb_rates_v1');
    $offlineResponse = static fn () => new WP_Error('test_offline', 'Simulated ECB outage');
    add_filter('pre_http_request', $offlineResponse, 10, 3);
    $staleButUsable = splitpro_get_ecb_exchange_rates();
    remove_filter('pre_http_request', $offlineResponse, 10);
    if (is_wp_error($staleButUsable) || '2026-12-22' !== ($staleButUsable['date'] ?? null)) {
        throw new RuntimeException('A stored valid rate set was not served during an ECB outage.');
    }

    $conversion = splitpro_convert_expense_amounts(
        403,
        'USD',
        1,
        [['user_id' => 1, 'amount' => 120], ['user_id' => 2, 'amount' => 82], ['user_id' => 3, 'amount' => -202]],
        [['user_id' => 1, 'amount' => 201], ['user_id' => 2, 'amount' => 202]],
        $refreshed['rates']
    );
    if (is_wp_error($conversion) || 336 !== $conversion['amount'] ||
        [100, 68, -168] !== array_column($conversion['participants'], 'amount') ||
        [168, 168] !== array_column($conversion['payers'], 'amount')) {
        throw new RuntimeException('Euro conversion did not preserve the rounded total and zero-sum split.');
    }

    $settlement = splitpro_convert_expense_amounts(
        1200,
        'USD',
        2,
        [['user_id' => 1, 'amount' => -1200], ['user_id' => 2, 'amount' => 1200]],
        [['user_id' => 2, 'amount' => 1200]],
        $refreshed['rates']
    );
    if (is_wp_error($settlement) || 1000 !== $settlement['amount'] ||
        [-1000, 1000] !== array_column($settlement['participants'], 'amount')) {
        throw new RuntimeException('Foreign currency settlement did not match its EUR balance.');
    }

} finally {
    delete_transient('splitpro_ecb_rates_v1');
    if ($hadTransient) {
        set_transient('splitpro_ecb_rates_v1', $oldTransient, HOUR_IN_SECONDS);
    }
    if ($hadOption) {
        update_option(SPLITPRO_ECB_FX_OPTION, $oldOption, false);
    } else {
        delete_option(SPLITPRO_ECB_FX_OPTION);
    }
}

echo "PASS: daily ECB refresh is scheduled, valid feeds persist, the last valid rates survive an outage, and euro conversions preserve splits.\n";
