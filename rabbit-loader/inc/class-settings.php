<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Connection credentials live in the v1 option `rabbit_loader_wp_options`
 * (keys api_token, did, domain). v2 reads and writes the same option so
 * existing sites stay connected after the update.
 *
 * v2's own preferences live in `rl6_settings`.
 */
final class RL6_Settings
{
    const CONN_OPTION = 'rabbit_loader_wp_options';
    const PREF_OPTION = 'rl6_settings';

    public static function conn()
    {
        $value = get_option(self::CONN_OPTION, []);
        return is_array($value) ? $value : [];
    }

    public static function api_token()
    {
        $c = self::conn();
        return isset($c['api_token']) ? trim((string) $c['api_token']) : '';
    }

    public static function did()
    {
        $c = self::conn();
        return isset($c['did']) ? trim((string) $c['did']) : '';
    }

    public static function is_connected()
    {
        return !get_option(RL6_API::RECONNECT_NOTICE, false) && self::api_token() !== '' && preg_match('/^[a-f0-9]{24}$/i', self::did()) === 1;
    }

    public static function save_connection($api_token, $did)
    {
        $api_token = trim((string) $api_token);
        $did = trim((string) $did);
        if ($api_token === '' || preg_match('/^[a-f0-9]{24}$/i', $did) !== 1) {
            return false;
        }
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        $c = self::conn();
        RL6_Beacon::bind_existing_queue(self::api_token());
        $c['api_token'] = $api_token;
        $c['did'] = $did;
        $c['domain'] = is_string($host) ? strtolower($host) : '';
        $c['comments'] = '';
        $c['token_update_ts'] = time();
        update_option(self::CONN_OPTION, $c, false);
        if (!hash_equals($api_token, self::api_token()) || self::did() !== $did) { return false; }
        delete_option(RL6_API::RECONNECT_NOTICE);
        RL6_API::clear_auth_backoff();
        RL6_Status::clear_cache();
        delete_option(RL6_Status::LAST_OPTION);
        return true;
    }

    public static function clear_connection()
    {
        $c = self::conn();
        RL6_Beacon::bind_existing_queue(self::api_token());
        $c['api_token'] = '';
        $c['did'] = '';
        $c['domain'] = '';
        $c['comments'] = 'user action disconnect';
        $c['token_update_ts'] = time();
        update_option(self::CONN_OPTION, $c, false);
        RL6_API::clear_auth_backoff();
        RL6_Status::clear_cache();
        if (class_exists('RL6_Browser_Cache')) RL6_Browser_Cache::cleanup();
    }

    public static function prefs()
    {
        $defaults = [
            'cdn' => 1, 'lazy' => 1, 'dims' => 1, 'preload' => 1, 'cssbg' => 1,
            'iframes' => 1, 'fonts' => 1, 'preconnect' => 1, 'wpextras' => 0, 'defer_js' => 0,
            'excl_pages' => '', 'excl_images' => '',
        ];
        $value = get_option(self::PREF_OPTION, []);
        $prefs = array_merge($defaults, is_array($value) ? $value : []);
        $last = get_option(RL6_Status::LAST_OPTION, []);
        $prefs['html_minify'] = self::is_connected() && is_array($last) && !empty($last['html_minify']) ? 1 : 0;
        foreach (['css_minify', 'font_preload', 'page_cache', 'browser_cache', 'js_minify'] as $key) {
            $prefs[$key] = self::is_connected() && is_array($last) && !empty($last[$key]) ? 1 : 0;
        }
        return $prefs;
    }

    public static function pref($key)
    {
        $p = self::prefs();
        return !empty($p[$key]);
    }

    public static function api_base()
    {
        if (defined('RL_API_BASE') && is_string(RL_API_BASE) && RL_API_BASE !== '') {
            return untrailingslashit(RL_API_BASE);
        }
        return 'https://api-v3.rabbitloader.com';
    }

    public static function console_connect_url()
    {
        if (defined('RL_CONSOLE_CONNECT_URL') && is_string(RL_CONSOLE_CONNECT_URL) && RL_CONSOLE_CONNECT_URL !== '') {
            return RL_CONSOLE_CONNECT_URL;
        }
        return 'https://dashboard.rabbitloader.com/login';
    }

}
