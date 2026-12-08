<?php
/**
 * Removes v2's own data. The connection option (rabbit_loader_wp_options)
 * is kept so a reinstall reconnects without logging in again.
 * The backend was already told on deactivation (files are deleted after 30 days).
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__.'/inc/class-page-cache.php';
require_once __DIR__.'/inc/class-browser-cache.php';
RL6_Page_Cache::cleanup();
RL6_Browser_Cache::cleanup();

foreach (['rl6_sync_cron', 'rl6_sync_now', 'rl6_beacon_cron', 'rl6_heartbeat_cron', 'rl6_cleanup_cache_dir', 'rl6_performance_cron', 'rl6_remote_delivery_sync_now'] as $hook) {
    wp_clear_scheduled_hook($hook);
}

foreach ([
    'rl6_optimization_policy', 'rl6_remote_optimization_policy', 'rl6_reported_optimization_policy_revision', 'rl6_settings', 'rl6_version', 'rl6_status_last', 'rl6_uploaded', 'rl6_sync_cursor',
    'rl6_epoch', 'rl6_epoch_ts', 'rl6_sync_last', 'rl6_pv_counter', 'rl6_pv_pending',
    'rl6_queue', 'rl6_qstate', 'rl6_warm_ts', 'rl6_home_rels', 'rl6_pages', 'rl6_css_map',
	'rl6_psi_key', 'rl6_performance_state', 'rl6_performance_cache', 'rl6_perf_lock', 'rl6_activity', 'rl6_fail_counts', 'rl6_heartbeat_last',
	'rl6_remote_paused', 'rl6_remote_excluded_pages',
    'rl6_page_cache_public_paths', 'rl6_page_cache_early', 'rl6_page_cache_epoch', 'rl6_cache_status_verified', 'rl6_page_cache_state', 'rl6_browser_cache_state',
    'rl6_delivery_analysis_cursor', 'rl6_remote_delivery_observations', 'rl6_js_analysis_results', 'rl6_remote_delivery_config', 'rl6_remote_delivery_enabled', 'rl6_remote_delivery_receipts', 'rl6_remote_delivery_site_changes', 'rl6_remote_delivery_local_clears', 'rl6_js_inventory_connection', 'rl6_js_delivery_plan', 'rl6_js_discovery_paths', 'rl6_js_inventory', 'rl6_js_delay_enabled', 'rl6_js_excluded_handles', 'rl6_phase3c_defer_pilot',
    'rl6_css_delivery_plan', 'rl6_css_discovery_paths', 'rl6_css_inventory', 'rl6_css_delivery_controls', 'rl6_css_excluded_urls',
    'rl6_static_cdn_receipts', 'rl6_analysis_profiles', 'rl6_analysis_assets', 'rl6_analysis_cursor', 'rl6_analysis_invalidated', 'rl6_analysis_diagnostics', 'rl6_analysis_retries', 'rl6_analysis_document_drift',
] as $opt) {
    delete_option($opt);
}
delete_transient('rl6_status');
delete_transient('rl6_sync_lock');
delete_option('rl6_remote_sync_last');
delete_post_meta_by_key('_rl6_files');

$rl6_up = wp_get_upload_dir();
foreach ((array) glob(trailingslashit($rl6_up['basedir']) . 'rl6-css/*.css') as $rl6_f) {
    @unlink($rl6_f);
}

delete_transient('rl6_remote_delivery_cron_backoff');
delete_transient('rl6_remote_delivery_sync_now_backoff');
