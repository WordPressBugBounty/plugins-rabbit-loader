<?php
/**
 * Removes v2's own data. The connection option (rabbit_loader_wp_options)
 * is kept so a reinstall reconnects without logging in again.
 * The backend was already told on deactivation (files are deleted after 30 days).
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

foreach (['rl6_sync_cron', 'rl6_sync_now', 'rl6_beacon_cron', 'rl6_heartbeat_cron', 'rl6_cleanup_cache_dir', 'rl6_performance_cron'] as $hook) {
    wp_clear_scheduled_hook($hook);
}

foreach ([
    'rl6_settings', 'rl6_version', 'rl6_status_last', 'rl6_uploaded', 'rl6_sync_cursor',
    'rl6_epoch', 'rl6_epoch_ts', 'rl6_sync_last', 'rl6_pv_counter', 'rl6_pv_pending',
    'rl6_queue', 'rl6_qstate', 'rl6_warm_ts', 'rl6_home_rels', 'rl6_pages', 'rl6_css_map',
	'rl6_psi_key', 'rl6_performance_state', 'rl6_performance_cache', 'rl6_perf_lock', 'rl6_activity', 'rl6_fail_counts', 'rl6_heartbeat_last',
	'rl6_remote_paused', 'rl6_remote_excluded_pages',
] as $opt) {
    delete_option($opt);
}
delete_transient('rl6_status');
delete_transient('rl6_sync_lock');
delete_post_meta_by_key('_rl6_files');

$rl6_up = wp_get_upload_dir();
foreach ((array) glob(trailingslashit($rl6_up['basedir']) . 'rl6-css/*.css') as $rl6_f) {
    @unlink($rl6_f);
}
