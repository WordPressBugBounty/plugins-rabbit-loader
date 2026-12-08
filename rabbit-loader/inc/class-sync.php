<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Background image sync: hash media files, ask rl-api which ones it needs,
 * upload those, and remember which files are on the CDN.
 *
 * Order of work (automatic, no buttons needed):
 *   1. Priority queue: images actually seen on rendered pages, homepage first
 *      (filled by RL6_Frontend and by warm_home()).
 *   2. The rest of the media library, oldest attachment first.
 *
 * Per-file state: rel path => ['m' => mtime, 's' => size, 'h' => sha256, 'st' => 'u'|'c'|'', 'e' => epoch]
 *   attachments: post meta `_rl6_files`; queued files: option `rl6_qstate`.
 *   st 'u' = on the CDN, 'c' = rl-api refused it (don't retry this epoch).
 * A state only counts when its epoch equals the current epoch. The epoch is
 * bumped on deactivation, on (re)connect and every 7 days, so every file is
 * re-verified with rl-api (files purged on the Bunny side come back as "upload").
 *
 * The set of CDN files (rel path => 1) is option `rl6_uploaded`, used by the rewriter.
 */
final class RL6_Sync
{
    const CRON = 'rl6_sync_cron';
    const NOW = 'rl6_sync_now';
    const META = '_rl6_files';
    const UPLOADED = 'rl6_uploaded';
    const CURSOR = 'rl6_sync_cursor';
    const EPOCH = 'rl6_epoch';
    const EPOCH_TS = 'rl6_epoch_ts';
    const LOCK = 'rl6_sync_lock';
    const LAST_RUN = 'rl6_sync_last';
    const QUEUE = 'rl6_queue';        // rel => ['p' => priority, 't' => first seen]
    const QSTATE = 'rl6_qstate';      // rel => file state, for queued files
    const WARM_TS = 'rl6_warm_ts';

    const PRIORITY_HOME = 100;
    const PRIORITY_PAGE = 10;
    const QUEUE_MAX = 2000;

    const MAX_ITEMS = 60;        // files sent to /sync per run
    const MAX_HASH = 120;        // files hashed per run
    const TIME_BUDGET = 15;      // seconds per run (stays under host time limits)
    const REVERIFY_DAYS = 7;
    const WARM_EVERY = DAY_IN_SECONDS;

    const TYPES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'gif' => 'image/gif',
    ];

    // Reasons that stop the whole run.
    const STOP_REASONS = ['storage_limit', 'plan_no_uploads', 'account_suspended', 'token_invalid', 'site_not_authorized'];
    // Reasons that mark one file as refused for this epoch.
    const REFUSE_REASONS = ['type_not_allowed', 'file_too_large', 'url_owned_elsewhere'];

    private static $uploaded = null;
    private static $qstate = null;

    public static function init()
    {
        add_action(self::CRON, [__CLASS__, 'run']);
        add_action(self::NOW, [__CLASS__, 'run']);
        add_action('init', [__CLASS__, 'ensure_scheduled']);
        add_filter('wp_generate_attachment_metadata', [__CLASS__, 'on_new_upload'], 99, 2);
    }

    public static function ensure_scheduled()
    {
        $next = wp_next_scheduled(self::CRON);
        if (RL6_Settings::is_connected()) {
            if (!$next) {
                wp_schedule_event(time() + 60, 'rl6_15min', self::CRON);
            }
        } elseif ($next) {
            wp_clear_scheduled_hook(self::CRON);
        }
    }

    /** Start a sync run soon (used after connect, activation, new uploads, new queue entries). */
    public static function kick($delay = 10)
    {
        if (RL6_Settings::is_connected() && !wp_next_scheduled(self::NOW)) {
            wp_schedule_single_event(time() + max(1, (int) $delay), self::NOW);
        }
    }

    public static function on_new_upload($metadata, $attachment_id)
    {
        self::kick(30);
        return $metadata;
    }

    public static function epoch()
    {
        $epoch = (int) get_option(self::EPOCH, 1);
        $ts = (int) get_option(self::EPOCH_TS, 0);
        if ($ts === 0) {
            update_option(self::EPOCH_TS, time(), false);
        } elseif (time() - $ts > self::REVERIFY_DAYS * DAY_IN_SECONDS) {
            self::bump_epoch();
            $epoch = (int) get_option(self::EPOCH, 1);
        }
        return max(1, $epoch);
    }

    /** Forget which files are on the CDN; they are re-verified on the next runs. */
    public static function bump_epoch()
    {
        update_option(self::EPOCH, (int) get_option(self::EPOCH, 1) + 1, false);
        update_option(self::EPOCH_TS, time(), false);
        update_option(self::UPLOADED, [], false);
        update_option(self::CURSOR, 0, false);
        update_option(self::WARM_TS, 0, false);
        self::$uploaded = null;
        if (class_exists('RL6_Css')) {
            RL6_Css::clear_copies();
        }
    }

    /** rel path => 1 for files on the CDN. */
    public static function uploaded_set()
    {
        if (self::$uploaded === null) {
            $v = get_option(self::UPLOADED, []);
            self::$uploaded = is_array($v) ? $v : [];
        }
        return self::$uploaded;
    }

    /**
     * The last $n rel paths added to the uploaded set, newest first (option insertion order).
     * Read-only; used by the admin Overview.
     */
    public static function recent_uploads($n)
    {
        $n = (int) $n;
        if ($n <= 0) {
            return [];
        }
        $keys = array_map('strval', array_keys(self::uploaded_set()));
        return array_reverse(array_slice($keys, -$n));
    }

    /** [on CDN, found] for the homepage's images (from the last homepage scan). */
    public static function home_progress()
    {
        $rels = get_option('rl6_home_rels', []);
        $rels = is_array($rels) ? $rels : [];
        $set = self::uploaded_set();
        $on = 0;
        foreach ($rels as $rel) {
            if (isset($set[$rel])) {
                $on++;
            }
        }
        return [$on, count($rels)];
    }

    public static function is_uploaded($rel)
    {
        $set = self::uploaded_set();
        return isset($set[$rel]);
    }

    /**
     * Add images seen on a rendered page to the priority queue.
     * $rels: relative paths (to the uploads dir) of images in the page HTML.
     */
    public static function enqueue(array $rels, $priority)
    {
        if (empty($rels) || !RL6_Settings::is_connected()) {
            return;
        }
        $set = self::uploaded_set();
        $queue = get_option(self::QUEUE, []);
        $queue = is_array($queue) ? $queue : [];
        $changed = false;
        foreach ($rels as $rel) {
            if (isset($set[$rel])) {
                continue;
            }
            if (!isset($queue[$rel])) {
                if (count($queue) >= self::QUEUE_MAX) {
                    break;
                }
                $queue[$rel] = ['p' => (int) $priority, 't' => time()];
                $changed = true;
            } elseif ($queue[$rel]['p'] < $priority) {
                $queue[$rel]['p'] = (int) $priority;
                $changed = true;
            }
        }
        if ($changed) {
            update_option(self::QUEUE, $queue, false);
            self::kick(5);
        }
    }

    /**
     * Fetch the homepage HTML and queue its images at top priority.
     * Runs after connect/activation and once a day.
     */
    public static function warm_home()
    {
        // Retry failed warmups after five minutes, without erasing confirmed observations.
        update_option(self::WARM_TS, time() - self::WARM_EVERY + 300, false);
        $res = wp_remote_get(add_query_arg('norl', '1', home_url('/')), [
            'timeout' => 15,
            'redirection' => 0,
            'headers' => ['Cache-Control' => 'no-cache, no-store', 'User-Agent' => 'RabbitLoader-Warmup/' . RL6_VERSION],
        ]);
        if (is_wp_error($res) || (int) wp_remote_retrieve_response_code($res) !== 200 || (string) wp_remote_retrieve_header($res, 'x-rabbitloader-bypass') !== '1') {
            return 0;
        }
        $html = (string) wp_remote_retrieve_body($res);
        if (stripos($html, '<html') === false || stripos($html, '</html>') === false) return 0;
        $rels = RL6_Frontend::find_upload_rels($html);
        update_option(self::WARM_TS, time(), false);
        update_option('rl6_home_rels', $rels, false);
        self::enqueue($rels, self::PRIORITY_HOME);
        return count($rels);
    }

    /**
     * One sync run. Returns a short summary array.
     */
    public static function run()
    {
        $summary = ['checked' => 0, 'uploaded' => 0, 'skipped' => 0, 'refused' => 0, 'stopped' => '', 'queue_left' => 0];

        if (!RL6_Settings::is_connected()) {
            $summary['stopped'] = 'not_connected';
            return $summary;
        }
        global $wpdb;
        $sync_lock = 'rl6_sync_' . md5(DB_NAME . ':' . $wpdb->options);
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $sync_lock)) !== '1') {
            $summary['stopped'] = 'already_running';
            return $summary;
        }
        // The database advisory lock is released in finally, or on connection close.

        $done = [];   // rel paths uploaded this run (activity log only)
        $failed = []; // [rel, reason] refused or failed this run (activity log only)

        try {
			if (RL6_Status::paused()) {
				$summary['stopped'] = 'paused';
				return $summary;
			}
            if ((int) get_option(self::WARM_TS, 0) < time() - self::WARM_EVERY) {
                self::warm_home();
            }

            $new_uploads_allowed = RL6_Status::new_uploads_allowed();

            $start = time();
            $epoch = self::epoch();
            $uploads = wp_get_upload_dir();
            if (!empty($uploads['error'])) {
                $summary['stopped'] = 'uploads_dir_error';
                return $summary;
            }
            $basedir = untrailingslashit($uploads['basedir']);
            $baseurl = untrailingslashit(set_url_scheme($uploads['baseurl']));

            // 1. Priority queue (homepage and visited pages), 2. the rest of the library.
            list($items, $metas) = self::collect_queue($basedir, $baseurl, $epoch);
            $from_queue = !empty($items);
            if (!$from_queue) {
                list($items, $metas) = self::collect_library($basedir, $baseurl, $epoch, $start);
            }
            $summary['checked'] = count($items);

            if (!empty($items)) {
                $api = new RL6_API();
                $res = $api->request('POST', '/v2/plugin/sync', ['items' => array_values(array_map(function ($i) {
                    return ['url' => $i['url'], 'sha256' => $i['sha'], 'size' => $i['size'], 'homepage' => !empty($i['homepage'])];
                }, $items))], 20);

                if (is_wp_error($res) || $res['code'] !== 200 || !isset($res['body']['items'])) {
                    $summary['stopped'] = is_wp_error($res) ? 'network' : self::reason($res);
                    if (in_array($summary['stopped'], self::STOP_REASONS, true)) {
                        RL6_Status::clear_cache();
                    }
                    self::save($metas);
                    return $summary;
                }

                $actions = [];
                foreach ($res['body']['items'] as $row) {
                    if (isset($row['url'], $row['action'])) {
                        $actions[$row['url']] = $row['action'];
                    }
                }

                foreach ($items as $item) {
                    $action = isset($actions[$item['url']]) ? $actions[$item['url']] : '';
                    if ($action === 'skip') {
                        self::mark($metas, $item, 'u', $epoch);
                        $summary['skipped']++;
                    } elseif ($action === 'conflict') {
                        self::mark($metas, $item, 'c', $epoch);
                        $summary['refused']++;
                        $failed[] = [$item['rel'], 'url_owned_elsewhere'];
                    } elseif ($action === 'upload') {
						$homepage = !empty($item['homepage']);
						if (!$new_uploads_allowed) {
							self::dequeue($item['rel']);
							continue; // check-only: leave the original file in place and retry later
						}
                        if ($summary['stopped'] !== '' || time() - $start > self::TIME_BUDGET) {
                            continue; // next run
                        }
						$r = $api->upload($item['abs'], $item['url'], $item['sha'], $item['type'], $item['size'], $homepage);
                        if (!is_wp_error($r) && $r['code'] === 200 && !empty($r['body']['ok'])) {
                            self::mark($metas, $item, 'u', $epoch);
                            $summary['uploaded']++;
                            $done[] = $item['rel'];
                            continue;
                        }
                        $reason = is_wp_error($r) ? 'network' : self::reason($r);
                        if (in_array($reason, self::STOP_REASONS, true)) {
                            $summary['stopped'] = $reason;
                            RL6_Status::clear_cache();
                        } elseif (in_array($reason, self::REFUSE_REASONS, true)) {
                            self::mark($metas, $item, 'c', $epoch);
                            $summary['refused']++;
                            $failed[] = [$item['rel'], $reason];
                        } elseif ($reason === 'checksum_mismatch') {
                            self::mark($metas, $item, '', $epoch, true);
                            $failed[] = [$item['rel'], $reason];
                        }
                        // busy, network, internal: left for the next run.
                    }
                }
            }

            self::save($metas);

            // New images are live: clear page caches so visitors get CDN URLs.
            if ($from_queue && ($summary['uploaded'] + $summary['skipped']) > 0) {
                self::purge_page_caches();
            }

            $queue = get_option(self::QUEUE, []);
            $summary['queue_left'] = is_array($queue) ? count($queue) : 0;
            update_option(self::LAST_RUN, ['ts' => time(), 'summary' => $summary], false);

            // More work left: chain the next run quickly.
            $more = $summary['queue_left'] > 0 || $summary['checked'] >= self::MAX_ITEMS || (int) get_option(self::CURSOR, 0) > 0;
            if ($summary['stopped'] === '' && $more) {
                self::kick(15);
            }
            return $summary;
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $sync_lock));
            self::log_activity($summary, $done, $failed);
        }
    }

    /** Writes this run's outcome to the admin activity log. Never breaks a run. */
    private static function log_activity($summary, $done, $failed)
    {
        try {
            if (!empty($done)) {
                RL6_Activity::add('uploaded', $done[0], (string) count($done));
            }
            foreach (array_slice($failed, 0, 10) as $f) {
                RL6_Activity::add('upload_failed', $f[0], $f[1]);
            }
            RL6_Activity::record_failures(count($failed));

            $stopped = (string) $summary['stopped'];
            if ($stopped === 'uploads_not_allowed') {
                $reasons = (array) (RL6_Status::get()['reasons'] ?? []);
                $stopped = $reasons ? (string) reset($reasons) : $stopped;
            }
            if (in_array($stopped, ['image_limit', 'storage_limit', 'plan_no_uploads', 'account_suspended', 'pageview_limit', 'quota_exhausted'], true)) {
                RL6_Activity::add('limit', '', $stopped);
            }

            $finished = $stopped === '' && $summary['checked'] > 0 && $summary['checked'] < self::MAX_ITEMS
                && (int) $summary['queue_left'] === 0 && (int) get_option(self::CURSOR, 0) === 0;
            if ($finished) {
                RL6_Activity::add('sync_done', '', (string) count(self::uploaded_set()));
            }
        } catch (\Throwable $e) {
            // logging only
        }
    }

    /** Files from the priority queue, highest priority first. Settled files leave the queue. */
    private static function collect_queue($basedir, $baseurl, $epoch)
    {
        $queue = get_option(self::QUEUE, []);
        if (!is_array($queue) || empty($queue)) {
            return [[], []];
        }
        uasort($queue, function ($a, $b) {
            return ($b['p'] <=> $a['p']) ?: ($a['t'] <=> $b['t']);
        });

        $qstate = self::qstate();
        $set = self::uploaded_set();
        $items = [];
        $hashed = 0;
        $changed = false;
		$home_rels = get_option('rl6_home_rels', []);
		$home_rels = is_array($home_rels) ? array_fill_keys($home_rels, true) : [];

        foreach ($queue as $rel => $q) {
            if (count($items) >= self::MAX_ITEMS || $hashed >= self::MAX_HASH) {
                break;
            }
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            $abs = $basedir . '/' . $rel;
            if (isset($set[$rel]) || !isset(self::TYPES[$ext]) || strpos($rel, '..') !== false || !is_file($abs) || !is_readable($abs)) {
                unset($queue[$rel]); // already on the CDN, not an image we handle, or gone
                $changed = true;
                continue;
            }
            $mtime = (int) filemtime($abs);
            $size = (int) filesize($abs);
            $e = isset($qstate[$rel]) ? $qstate[$rel] : [];
            $current = !empty($e) && (int) $e['m'] === $mtime && (int) $e['s'] === $size;
            if ($current && (int) ($e['e'] ?? 0) === $epoch && ($e['st'] ?? '') === 'c') {
                unset($queue[$rel]); // refused this epoch
                $changed = true;
                continue;
            }
            if (!$current || empty($e['h'])) {
                $sha = hash_file('sha256', $abs);
                $hashed++;
                if ($sha === false) {
                    continue;
                }
                $e = ['m' => $mtime, 's' => $size, 'h' => $sha, 'st' => '', 'e' => $epoch];
                self::$qstate[$rel] = $e;
            }
            $items[] = [
                'post_id' => 0,
                'rel' => $rel,
                'abs' => $abs,
                'url' => $baseurl . '/' . $rel,
                'sha' => $e['h'],
                'size' => $size,
                'type' => self::TYPES[$ext],
				'homepage' => (int) ($q['p'] ?? 0) >= self::PRIORITY_HOME || isset($home_rels[$rel]),
            ];
        }
        if ($changed) {
            update_option(self::QUEUE, $queue, false);
        }
        return [$items, []];
    }

    /**
     * Walk attachments from the cursor and collect files that need checking.
     */
    private static function collect_library($basedir, $baseurl, $epoch, $start)
    {
        global $wpdb;

        $items = [];
        $metas = [];
        $hashed = 0;
        $cursor = (int) get_option(self::CURSOR, 0);
		$home_rels = get_option('rl6_home_rels', []);
		$home_rels = is_array($home_rels) ? array_fill_keys($home_rels, true) : [];

        while (count($items) < self::MAX_ITEMS && $hashed < self::MAX_HASH && time() - $start < self::TIME_BUDGET / 2) {
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE %s AND ID > %d ORDER BY ID ASC LIMIT 50",
                'image/%',
                $cursor
            ));
            if (empty($ids)) {
                $cursor = 0; // full pass done; start over next time
                break;
            }

            foreach ($ids as $id) {
                $id = (int) $id;
                $cursor = $id;
                $files = self::attachment_files($id);
                if (empty($files)) {
                    continue;
                }
                $meta = get_post_meta($id, self::META, true);
                $meta = is_array($meta) ? $meta : [];

                foreach ($files as $rel) {
                    $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
                    if (!isset(self::TYPES[$ext])) {
                        continue;
                    }
                    $abs = $basedir . '/' . $rel;
                    if (!is_file($abs) || !is_readable($abs)) {
                        continue;
                    }
                    $mtime = (int) filemtime($abs);
                    $size = (int) filesize($abs);
                    $e = isset($meta[$rel]) ? $meta[$rel] : [];

                    $current = !empty($e) && (int) $e['m'] === $mtime && (int) $e['s'] === $size;
                    if ($current && (int) ($e['e'] ?? 0) === $epoch && in_array($e['st'] ?? '', ['u', 'c'], true)) {
                        continue; // already settled this epoch
                    }
                    if (self::is_uploaded($rel)) {
                        continue; // uploaded via the priority queue
                    }

                    if (!$current || empty($e['h'])) {
                        $sha = hash_file('sha256', $abs);
                        $hashed++;
                        if ($sha === false) {
                            continue;
                        }
                        $e = ['m' => $mtime, 's' => $size, 'h' => $sha, 'st' => '', 'e' => $epoch];
                        $meta[$rel] = $e;
                    }

                    $items[] = [
                        'post_id' => $id,
                        'rel' => $rel,
                        'abs' => $abs,
                        'url' => $baseurl . '/' . $rel,
                        'sha' => $e['h'],
                        'size' => $size,
                        'type' => self::TYPES[$ext],
						'homepage' => isset($home_rels[$rel]),
                    ];
                }
                $metas[$id] = $meta;

                if (count($items) >= self::MAX_ITEMS || $hashed >= self::MAX_HASH) {
                    break;
                }
            }
        }

        update_option(self::CURSOR, $cursor, false);
        return [$items, $metas];
    }

    /** Relative paths (to the uploads dir) of an attachment's original, scaled and sized files. */
    private static function attachment_files($id)
    {
        $main = get_post_meta($id, '_wp_attached_file', true);
        if (!is_string($main) || $main === '' || strpos($main, '..') !== false) {
            return [];
        }
        $main = ltrim(str_replace('\\', '/', $main), '/');
        $dir = dirname($main);
        $dir = ($dir === '.' || $dir === '') ? '' : $dir . '/';

        $files = [$main];
        $md = wp_get_attachment_metadata($id);
        if (is_array($md)) {
            if (!empty($md['original_image']) && is_string($md['original_image'])) {
                $files[] = $dir . basename($md['original_image']);
            }
            if (!empty($md['sizes']) && is_array($md['sizes'])) {
                foreach ($md['sizes'] as $size) {
                    if (!empty($size['file']) && is_string($size['file'])) {
                        $files[] = $dir . basename($size['file']);
                    }
                }
            }
        }
        return array_values(array_unique($files));
    }

    private static function qstate()
    {
        if (self::$qstate === null) {
            $v = get_option(self::QSTATE, []);
            self::$qstate = is_array($v) ? $v : [];
        }
        return self::$qstate;
    }

    private static function mark(&$metas, $item, $state, $epoch, $clear_hash = false)
    {
        $rel = $item['rel'];
        if ($item['post_id'] === 0) {
            self::qstate();
            if (!isset(self::$qstate[$rel])) {
                return;
            }
            self::$qstate[$rel]['st'] = $state;
            self::$qstate[$rel]['e'] = $epoch;
            if ($clear_hash) {
                self::$qstate[$rel]['h'] = '';
            }
            if ($state === 'u' || $state === 'c') {
                $queue = get_option(self::QUEUE, []);
                if (is_array($queue) && isset($queue[$rel])) {
                    unset($queue[$rel]);
                    update_option(self::QUEUE, $queue, false);
                }
            }
        } else {
            $id = $item['post_id'];
            if (!isset($metas[$id][$rel])) {
                return;
            }
            $metas[$id][$rel]['st'] = $state;
            $metas[$id][$rel]['e'] = $epoch;
            if ($clear_hash) {
                $metas[$id][$rel]['h'] = '';
            }
        }
        self::uploaded_set();
        if ($state === 'u') {
            self::$uploaded[$rel] = 1;
        } else {
            unset(self::$uploaded[$rel]);
        }
    }

	private static function dequeue($rel)
	{
		$queue = get_option(self::QUEUE, []);
		if (is_array($queue) && isset($queue[$rel])) {
			unset($queue[$rel]);
			update_option(self::QUEUE, $queue, false);
		}
	}

    private static function save($metas)
    {
        foreach ($metas as $post_id => $files) {
            update_post_meta($post_id, self::META, $files);
        }
        if (self::$qstate !== null) {
            update_option(self::QSTATE, self::$qstate, false);
        }
        update_option(self::UPLOADED, self::uploaded_set(), false);
    }

    /** Best-effort purge of common page caches so cached pages pick up CDN URLs. */
    public static function purge_page_caches()
    {
        RL6_Page_Cache::invalidate();
        try {
            if (function_exists('rocket_clean_domain')) { rocket_clean_domain(); }                 // WP Rocket
            do_action('litespeed_purge_all');                                                      // LiteSpeed Cache
            if (function_exists('w3tc_flush_all')) { w3tc_flush_all(); }                           // W3 Total Cache
            if (function_exists('wp_cache_clear_cache')) { wp_cache_clear_cache(); }               // WP Super Cache
            if (function_exists('sg_cachepress_purge_cache')) { sg_cachepress_purge_cache(); }     // SiteGround Optimizer
            if (class_exists('WpFastestCache') && method_exists('WpFastestCache', 'deleteCache')) { (new WpFastestCache())->deleteCache(true); }
            do_action('breeze_clear_all_cache');                                                   // Breeze
            if (class_exists('autoptimizeCache') && method_exists('autoptimizeCache', 'clearall')) { autoptimizeCache::clearall(); }
            do_action('cache_enabler_clear_complete_cache');                                       // Cache Enabler
            if (function_exists('nginx_helper_purge_all')) { nginx_helper_purge_all(); }
            do_action('rt_nginx_helper_purge_all');                                                // Nginx Helper
        } catch (\Throwable $e) {
            // never break a sync run because of a cache plugin
        }
    }

	public static function purge_page_cache($url)
	{
        RL6_Page_Cache::invalidate();
		try {
			if (function_exists('rocket_clean_files')) { rocket_clean_files([$url]); }
			do_action('litespeed_purge_url', $url);
			if (function_exists('sg_cachepress_purge_cache')) { sg_cachepress_purge_cache($url); }
			do_action('cache_enabler_clear_page_cache_by_url', $url);
		} catch (\Throwable $e) {
			// cache plugins are best effort
		}
	}

	public static function recheck(array $rels)
	{
		if (!$rels) { return; }
		$set = self::uploaded_set();
		foreach ($rels as $rel) { unset($set[$rel]); }
		self::$uploaded = $set;
		update_option(self::UPLOADED, $set, false);
		self::enqueue($rels, self::PRIORITY_PAGE);
	}

    private static function reason($res)
    {
        return isset($res['body']['error']) ? (string) $res['body']['error'] : 'http_' . $res['code'];
    }
}
