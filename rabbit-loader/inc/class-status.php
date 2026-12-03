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
			$status['new_uploads_allowed'] = array_key_exists('new_uploads_allowed', $status)
				? !empty($status['new_uploads_allowed'])
				: !empty($status['uploads_allowed']);
			$status['delivery_allowed'] = array_key_exists('delivery_allowed', $status)
				? !empty($status['delivery_allowed'])
				: !empty($status['uploads_allowed']);
			self::apply_remote_controls($status);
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

	public static function paused()
	{
		return !empty(self::get()['paused']);
	}

	private static function apply_remote_controls($status)
	{
		$paused = !empty($status['paused']);
		$previous_paused = get_option('rl6_remote_paused', null);
		if ($previous_paused === null || (bool) $previous_paused !== $paused) {
			update_option('rl6_remote_paused', $paused ? 1 : 0, false);
			RL6_Css::clear_copies();
			RL6_Sync::purge_page_caches();
		}
		if (isset($status['excluded_pages']) && is_array($status['excluded_pages'])) {
			$old = get_option('rl6_remote_excluded_pages', []);
			$old = is_array($old) ? $old : [];
			$new = array_values(array_filter(array_map('strval', $status['excluded_pages'])));
			update_option('rl6_remote_excluded_pages', $new, false);
			foreach (array_unique(array_merge(array_diff($old, $new), array_diff($new, $old))) as $path) {
				RL6_Sync::purge_page_cache(home_url($path));
			}
		}
		$ack = [];
		$instructions = isset($status['purge_instructions']) && is_array($status['purge_instructions']) ? $status['purge_instructions'] : [];
		foreach ($instructions as $instruction) {
			if (!is_array($instruction) || empty($instruction['id']) || empty($instruction['scope'])) { continue; }
			$id = (string) $instruction['id'];
			if ($instruction['scope'] === 'site') {
				RL6_Sync::bump_epoch();
				RL6_Sync::purge_page_caches();
				$ack[] = $id;
				continue;
			}
			if ($instruction['scope'] !== 'page' || empty($instruction['path'])) { continue; }
			$path = (string) $instruction['path'];
			$rels = RL6_Pages::rels($path);
			RL6_Css::clear_for_rels($rels);
			RL6_Sync::recheck($rels);
			RL6_Sync::purge_page_cache(home_url($path));
			if ($rels) {
				$res = (new RL6_API())->request('POST', '/v2/plugin/purge/page', ['path' => $path, 'images' => RL6_Pages::cdn_paths($rels)], 30);
				if (is_wp_error($res) || $res['code'] !== 200) { continue; }
			}
			$ack[] = $id;
		}
		if ($ack) {
			(new RL6_API())->request('POST', '/v2/plugin/purge/ack', ['ids' => array_values(array_unique($ack))], 15);
		}
	}

    public static function uploads_allowed()
    {
		return self::new_uploads_allowed();
	}

	public static function new_uploads_allowed()
	{
        $s = self::get();
		return array_key_exists('new_uploads_allowed', $s)
			? !empty($s['new_uploads_allowed'])
			: !empty($s['uploads_allowed']);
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
			'new_uploads_allowed' => false,
            'delivery_allowed' => false,
			'paused' => false,
			'excluded_pages' => [],
			'purge_instructions' => [],
            'reasons' => [],
            'notices' => [],
        ];
    }
}
