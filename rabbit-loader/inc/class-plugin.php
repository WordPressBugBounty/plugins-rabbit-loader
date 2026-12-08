<?php

if (!defined('ABSPATH')) {
    exit;
}

final class RL6_Plugin
{
    private static $booted = false;

    public static function init()
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;
        foreach(['added_option','updated_option','deleted_option'] as $hook)add_action($hook,['RL6_Optimization_Delivery','local_option_changed'],10,1);
        add_action('shutdown',['RL6_Optimization_Delivery','capture_observation'],PHP_INT_MAX);
        add_action(RL6_Optimization_Delivery::SYNC_NOW,['RL6_Optimization_Delivery','expedited_sync']);

        RL6_Migrate::maybe_run();
        add_action('init', ['RL6_Admin', 'public_connection_proof'], 0);
        add_action('rest_api_init', [__CLASS__, 'register_reclaim_proof']);

        RL6_Sync::init();
        RL6_Remote_Sync::init();
        RL6_Beacon::init();
        RL6_Heartbeat::init();
        RL6_Performance::init();
        RL6_Analysis::init();
        RL6_Page_Cache::init();
        RL6_Browser_Cache::init();
        RL6_Frontend::init();

        if (is_admin()) {
            RL6_Admin::init();
        }
    }

    public static function register_reclaim_proof()
    {
        register_rest_route('rabbitloader/v1', '/proof', [
            'methods' => 'GET', 'callback' => [__CLASS__, 'reclaim_proof'],
            'permission_callback' => '__return_true',
        ]);
    }

    public static function reclaim_proof($request)
    {
        $nonce = (string) $request->get_param('nonce');
        $secret = preg_match('/^[a-f0-9]{64}$/D', $nonce) ? get_transient('rl6_reclaim_' . $nonce) : false;
        if (!is_string($secret) || $secret === '') { return new WP_Error('not_found', 'Not found.', ['status' => 404]); }
        $response = new WP_REST_Response(hash_hmac('sha256', $nonce, $secret), 200);
        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $response->header('Pragma', 'no-cache');
        $response->header('X-Content-Type-Options', 'nosniff');
        return $response;
    }

    public static function cron_schedules($schedules)
    {
        $schedules['rl6_5min'] = [
            'interval' => 5 * MINUTE_IN_SECONDS,
            'display' => 'Every 5 minutes (RabbitLoader)',
        ];
        $schedules['rl6_15min'] = [
            'interval' => 15 * MINUTE_IN_SECONDS,
            'display' => 'Every 15 minutes (RabbitLoader)',
        ];
        return $schedules;
    }

    public static function activate()
    {
        RL6_Migrate::maybe_run();
        // Re-verify everything with rl-api (files may have been marked for deletion
        // while the plugin was inactive), homepage first, without any button.
        RL6_Sync::bump_epoch();
        RL6_Sync::kick(5);
    }

    public static function deactivate()
    {
        RL6_Page_Cache::cleanup();
        RL6_Browser_Cache::cleanup();
        if (RL6_Settings::is_connected()) {
            $api = new RL6_API();
            $api->request('POST', '/v2/plugin/uninstall', [], 10);
        }
        self::clear_crons();
        RL6_Sync::bump_epoch();
        RL6_Status::clear_cache();
    }

    public static function clear_crons()
    {
        foreach (['rl6_sync_cron', 'rl6_sync_now', 'rl6_beacon_cron', 'rl6_heartbeat_cron', 'rl6_performance_cron', RL6_Browser_Cache::CRON, RL6_Optimization_Delivery::SYNC_NOW] as $hook) {
            wp_clear_scheduled_hook($hook);
        }
    }
}
