<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * GET /v2/plugin/status, cached for cache_seconds.
 * If rl-api can't be reached, the last known answer is used; with none,
 * uploads and delivery are both off (the site serves its own images).
 */
final class RL6_Status
{
    const TRANSIENT = 'rl6_status';
    const LAST_OPTION = 'rl6_status_last';

    private static $memo = null;

    public static function get($force = false)
    {
        if (!$force && self::$memo !== null) {
            return self::$memo;
        }
        if (!RL6_Settings::is_connected()) {
            return self::$memo = self::offline();
        }

        if (!$force) {
            $cached = get_transient(self::TRANSIENT);
            if (is_array($cached)) {
                return self::$memo = $cached;
            }
        }

        $api = new RL6_API();
        $res = $api->request('GET', '/v2/plugin/status', null, 10);

        if (!is_wp_error($res) && $res['code'] === 200 && isset($res['body']['delivery_allowed'])) {
            $status = $res['body'];
            $ttl = !empty($status['cache_seconds']) ? (int) $status['cache_seconds'] : 900;
            set_transient(self::TRANSIENT, $status, max(60, $ttl));
            update_option(self::LAST_OPTION, $status, false);
            return self::$memo = $status;
        }

        if (!is_wp_error($res) && ($res['code'] === 401 || ($res['code'] === 403 && ($res['body']['error'] ?? '') === 'site_not_authorized'))) {
            $status = self::offline();
            $status['reasons'] = ['token_invalid'];
            set_transient(self::TRANSIENT, $status, 300);
            return self::$memo = $status;
        }

        $last = get_option(self::LAST_OPTION);
        if (is_array($last)) {
            // Retry sooner than a full cache period.
            set_transient(self::TRANSIENT, $last, 300);
            return self::$memo = $last;
        }
        return self::$memo = self::offline();
    }

    public static function delivery_allowed()
    {
        $s = self::get();
        return !empty($s['delivery_allowed']) && !empty($s['cdn_base']);
    }

    public static function uploads_allowed()
    {
        $s = self::get();
        return !empty($s['uploads_allowed']);
    }

    public static function clear_cache()
    {
        self::$memo = null;
        delete_transient(self::TRANSIENT);
    }

    private static function offline()
    {
        return [
            'uploads_allowed' => false,
            'delivery_allowed' => false,
            'reasons' => [],
            'notices' => [],
        ];
    }
}
