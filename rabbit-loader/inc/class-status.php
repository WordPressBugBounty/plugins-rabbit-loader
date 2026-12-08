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

    public static function get($force = false, $require_fresh = false)
    {
        if (!$force && !$require_fresh && self::$memo !== null) {
            return self::$memo;
        }
        if (!RL6_Settings::is_connected()) {
            return self::$memo = self::offline();
        }

        if (!$force && !$require_fresh) {
            $cached = get_transient(self::TRANSIENT);
            if (is_array($cached)) {
                return self::$memo = $cached;
            }
        }

        $api = new RL6_API();
        $res = $api->request('GET', '/v2/plugin/status', null, 10);

        if (!is_wp_error($res) && $res['code'] === 200 && isset($res['body']['delivery_allowed'])) {
            $status = $res['body'];
            if(array_key_exists('optimization_policy',$status) && class_exists('RL6_Optimization_Policy')) {
                try { $accepted=RL6_Optimization_Policy::accept_remote_policy($status['optimization_policy']); }
                catch (\Throwable $e) { $accepted=false; }
                if(!$accepted) {
                    // Keep prior denials; never refresh an advanced cache lease
                    // from a malformed, stale or unpersisted policy response.
                    self::clear_cache();
                    return self::$memo=self::offline();
                }
            }
			$status['new_uploads_allowed'] = array_key_exists('new_uploads_allowed', $status)
				? !empty($status['new_uploads_allowed'])
				: !empty($status['uploads_allowed']);
			$status['delivery_allowed'] = array_key_exists('delivery_allowed', $status)
				? !empty($status['delivery_allowed'])
				: !empty($status['uploads_allowed']);
            $deferred=false;
            if(class_exists('RL6_Optimization_Delivery')) {
                try { $accepted=RL6_Optimization_Delivery::reconcile_status($status); }
                catch (\Throwable $e) { $accepted=false; }
                // null: a running sync holds the delivery lock and this status would not
                // change any installed plan or the delivery config. Accept it with a
                // short lease instead of revoking delivery for concurrent visitors.
                // Any revocation, suspension, pause, emergency or config change returns
                // false and fails closed exactly as before.
                if($accepted===null)$deferred=true;
                elseif(!$accepted){self::clear_cache();return self::$memo=self::offline();}
            }
			$old_status = get_option(self::LAST_OPTION, []);
            $html_changed = !empty($old_status['html_minify']) !== !empty($status['html_minify']) || ($old_status['static_cdn_base']??'')!==($status['static_cdn_base']??'');
            // Image CDN hostname switch (pilot or rollback): cached HTML, preconnect hints
            // and rewritten CSS copies name the previous host. Both hosts keep serving the
            // same files, so this only refreshes caches; approvals are not touched.
            $cdn_changed = self::image_cdn_changed($old_status, $status);
            if ($cdn_changed) { $html_changed = true; RL6_Css::clear_copies(); }
            foreach (['css_minify','font_preload','page_cache','browser_cache','js_minify','browser_analysis'] as $key) {
                $html_changed = $html_changed || (!empty($old_status[$key]) !== !empty($status[$key]));
            }
            self::apply_remote_controls($status);
            $ttl = !empty($status['cache_seconds']) ? (int) $status['cache_seconds'] : 900;
            if ($deferred) { $ttl = min($ttl, 60); }
            set_transient(self::TRANSIENT, $status, max(60, $ttl));
            update_option(self::LAST_OPTION, $status, false);
            self::$memo = $status;
            try { RL6_Page_Cache::mark_verified($status, max(60, $ttl)); } catch (\Throwable $e) { RL6_Page_Cache::revoke(); }
            try { RL6_Browser_Cache::configure(!empty($status['browser_cache']) && empty($status['paused'])); } catch (\Throwable $e) { /* Never block normal optimization on cache configuration. */ }
            if ($html_changed) { RL6_Sync::purge_page_caches(); }
            return $status;
        }

        if (!is_wp_error($res) && ($res['code'] === 401 || ($res['code'] === 403 && ($res['body']['error'] ?? '') === 'site_not_authorized'))) {
            RL6_Page_Cache::revoke();
            RL6_Browser_Cache::configure(false);
            $status = self::offline();
            $status['reasons'] = ['token_invalid'];
            set_transient(self::TRANSIENT, $status, 300);
            return self::$memo = $status;
        }

        RL6_Page_Cache::revoke();
        if ($require_fresh) { return self::offline(); }
        $last = get_option(self::LAST_OPTION);
        if (is_array($last)) {
            // Retry sooner than a full cache period.
            set_transient(self::TRANSIENT, $last, 300);
            return self::$memo = $last;
        }
        return self::$memo = self::offline();
    }

    /**
     * True when the last verified status named a different image CDN base or
     * alias set (pilot switch or rollback). Not a change: a first status or a
     * reconnection without a previous cdn_base, a status without a base
     * (delivery off is handled by delivery reconciliation), letter case,
     * trailing slashes, alias order or duplicates.
     */
    public static function image_cdn_changed($old, $new)
    {
        if (!is_array($old) || !is_array($new)) return false;
        $norm = static function ($v) { return is_string($v) ? strtolower(rtrim(trim($v), '/')) : ''; };
        $ob = $norm($old['cdn_base'] ?? ''); $nb = $norm($new['cdn_base'] ?? '');
        if ($ob === '' || $nb === '') return false;
        if ($ob !== $nb) return true;
        $set = static function ($s) use ($norm) {
            $a = isset($s['cdn_base_aliases']) && is_array($s['cdn_base_aliases']) ? array_values(array_filter(array_unique(array_map($norm, $s['cdn_base_aliases'])), 'strlen')) : [];
            sort($a, SORT_STRING);
            return $a;
        };
        return $set($old) !== $set($new);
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
        if (class_exists('RL6_Page_Cache')) RL6_Page_Cache::revoke();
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
