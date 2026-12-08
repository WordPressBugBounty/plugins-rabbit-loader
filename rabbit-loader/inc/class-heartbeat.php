<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Twice-daily heartbeat to rl-api. Keeps the site marked as live
 * (domain_flags.plugin_hbeat), which the billing job relies on.
 */
final class RL6_Heartbeat
{
    const CRON = 'rl6_heartbeat_cron';
    const LAST = 'rl6_heartbeat_last';

    public static function init()
    {
        add_action(self::CRON, [__CLASS__, 'send']);
        add_action('init', [__CLASS__, 'ensure_scheduled']);
    }

    public static function ensure_scheduled()
    {
        $next = wp_next_scheduled(self::CRON);
        if (RL6_Settings::is_connected()) {
            if (!$next) {
                wp_schedule_event(time() + 60, 'twicedaily', self::CRON);
            }
        } elseif ($next) {
            wp_clear_scheduled_hook(self::CRON);
        }
    }

    public static function send()
    {
        if (!RL6_Settings::is_connected()) {
            return;
        }
        $api = new RL6_API();
        $res = $api->request('POST', '/v2/plugin/heartbeat', [
            'plugin_cms' => 'wp',
            'plugin_v' => RL6_VERSION,
            'cms_v' => get_bloginfo('version'),
        ], 10);

        $ok = !is_wp_error($res) && $res['code'] >= 200 && $res['code'] < 300;
        update_option(self::LAST, ['ts' => time(), 'ok' => $ok ? 1 : 0], false);
        if ($ok) {
            RL6_Activity::add('heartbeat_ok');
            // Hosts without remote-sync support still report on normal cron.
            try {
                $status=RL6_Status::get(true,true);
                if(array_key_exists('optimization_policy',$status)){RL6_Optimization_Delivery::sync($status);RL6_Optimization_Policy::send_snapshot();}
            } catch (\Throwable $e) { /* Do not alter heartbeat success. */ }
        } else {
            $why = is_wp_error($res) ? 'network' : (isset($res['body']['error']) ? (string) $res['body']['error'] : 'http_' . $res['code']);
            RL6_Activity::add('heartbeat_failed', '', $why);
        }
    }

    /** ['ts' => int, 'ok' => bool] of the last heartbeat, or null. */
    public static function last()
    {
        $v = get_option(self::LAST);
        return is_array($v) && !empty($v['ts']) ? ['ts' => (int) $v['ts'], 'ok' => !empty($v['ok'])] : null;
    }
}
