<?php

if (!defined('ABSPATH')) {
    exit;
}

add_filter('rest_pre_dispatch', static function ($result, WP_REST_Server $server, WP_REST_Request $request) {
    $language = $request->get_header('X-SplitPro-Language');
    if (str_starts_with($request->get_route(), '/splitpro/v1/') && in_array($language, ['de', 'en', 'fr'], true)) {
        add_filter('splitpro_message_language', static fn (): string => $language);
    }
    return $result;
}, 10, 3);

function splitpro_browser_message_language(): string
{
    static $language;
    if (isset($language)) {
        return $language;
    }
    $preferences = [];
    foreach (explode(',', (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) as $preference) {
        if (preg_match('/^\s*(de|en|fr)(?:[-_][a-z0-9-]+)?(?:\s*;\s*q=(0(?:\.\d+)?|1(?:\.0+)?))?\s*$/iD', $preference, $match)) {
            $weight = isset($match[2]) ? (float) $match[2] : 1.0;
            if ($weight > 0) {
                $code = strtolower($match[1]);
                $preferences[$code] = max($weight, $preferences[$code] ?? 0);
            }
        }
    }
    arsort($preferences);
    $language = array_key_first($preferences) ?? substr(determine_locale(), 0, 2);
    return $language;
}

add_filter('gettext_splitpro', static function (string $translated, string $source): string {
    $language = apply_filters('splitpro_message_language', splitpro_browser_message_language());
    if (!in_array($language, ['de', 'en', 'fr'], true)) {
        return $translated;
    }
    static $catalog;
    $catalog ??= require __DIR__ . '/message-catalog.php';
    return $catalog[$source][$language] ?? $translated;
}, 10, 2);
