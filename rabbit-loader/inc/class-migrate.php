<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * One-time cleanup when a site moves from v1 (4.x and older) to v2.
 * v2 has no page cache, so v1's caching leftovers are removed.
 * The connection option (rabbit_loader_wp_options) is kept.
 */
final class RL6_Migrate
{
    const VERSION_OPTION = 'rl6_version';
    const CLEANUP_HOOK = 'rl6_cleanup_cache_dir';

    public static function maybe_run()
    {
        add_action(self::CLEANUP_HOOK, [__CLASS__, 'cleanup_cache_dir']);

        if (get_option(self::VERSION_OPTION) === RL6_VERSION) {
            return;
        }

        // The API now renews old tokens. A site that 5.0.0 marked as needing a
        // reconnect stopped calling the API; clear that so it tries once more.
        delete_option(RL6_API::RECONNECT_NOTICE);
        delete_transient(RL6_API::RECLAIM_BACKOFF);
        RL6_API::clear_auth_backoff();

        // v2 builds (5.x) already completed the legacy v1 migration.
        $prev = get_option(self::VERSION_OPTION);
        if (is_string($prev) && $prev !== '' && version_compare($prev, '5.0.0', '>=')) {
            update_option(self::VERSION_OPTION, RL6_VERSION, true);
            if (class_exists('RL6_Sync')) {
                RL6_Sync::kick(5);
            }
            return;
        }

        // v1 cron and transients.
        wp_clear_scheduled_hook('rl5_heartbeat_cron');
        delete_transient('rabbitloader_trans_overview_data');
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_rl5\\_dashboard\\_%' OR option_name LIKE '\\_transient\\_timeout\\_rl5\\_dashboard\\_%'");

        self::remove_dropin();
        self::remove_htaccess_block();

        // The cache folder can be large: delete it in the background.
        if (!wp_next_scheduled(self::CLEANUP_HOOK)) {
            wp_schedule_single_event(time() + 60, self::CLEANUP_HOOK);
        }

        update_option(self::VERSION_OPTION, RL6_VERSION, true);

        // Existing connected sites: start uploading right away, homepage first.
        if (class_exists('RL6_Sync')) {
            RL6_Sync::kick(5);
        }
    }

    /**
     * Remove wp-content/advanced-cache.php only if RabbitLoader wrote it.
     * WP_CACHE in wp-config.php is left alone: WordPress skips the drop-in
     * when the file doesn't exist.
     */
    private static function remove_dropin()
    {
        $base = defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : ABSPATH . 'wp-content';
        $file = rtrim($base, '/\\') . '/advanced-cache.php';
        if (!is_file($file)) {
            return;
        }
        $head = (string) @file_get_contents($file, false, null, 0, 8192);
        if (strpos($head, 'RL5_AC_ACTIVE') !== false || stripos($head, 'rabbitloader') !== false || stripos($head, 'rabbit-loader') !== false) {
            @unlink($file);
        }
    }

    private static function remove_htaccess_block()
    {
        $file = rl6_home_path() . '.htaccess';
        if (!is_file($file) || !is_writable($file)) {
            return;
        }
        $content = (string) @file_get_contents($file);
        if (stripos($content, '# BEGIN RabbitLoader') === false) {
            return;
        }
        if (!function_exists('insert_with_markers')) {
            require_once ABSPATH . 'wp-admin/includes/misc.php';
        }
        insert_with_markers($file, 'RabbitLoader', []);
    }

    public static function cleanup_cache_dir()
    {
        $base = defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : ABSPATH . 'wp-content';
        $dir = rtrim($base, '/\\') . '/cache/rabbitloader';
        if (!is_dir($dir)) {
            return;
        }
        $start = time();
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            if ($f->isDir() && !$f->isLink()) {
                @rmdir($f->getPathname());
            } else {
                @unlink($f->getPathname());
            }
            if (time() - $start > 20) {
                wp_schedule_single_event(time() + 60, self::CLEANUP_HOOK);
                return;
            }
        }
        @rmdir($dir);
    }
}

/** get_home_path() lives in wp-admin; fall back to ABSPATH on the front end. */
function rl6_home_path()
{
    if (!function_exists('get_home_path')) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }
    $p = get_home_path();
    return is_string($p) && $p !== '' ? trailingslashit($p) : trailingslashit(ABSPATH);
}
