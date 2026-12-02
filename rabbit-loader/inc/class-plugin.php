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

        RL6_Migrate::maybe_run();
        add_action('init', ['RL6_Admin', 'public_connection_proof'], 0);

        RL6_Sync::init();
        RL6_Beacon::init();
        RL6_Heartbeat::init();
        RL6_Performance::init();
        RL6_Frontend::init();

        if (is_admin()) {
            RL6_Admin::init();
        }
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
        foreach (['rl6_sync_cron', 'rl6_sync_now', 'rl6_beacon_cron', 'rl6_heartbeat_cron', 'rl6_performance_cron'] as $hook) {
            wp_clear_scheduled_hook($hook);
        }
    }
}
