<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Pageview beacon.
 * Each confirmed browser page view adds 1 to option `rl6_pv_counter` with a single
 * SQL UPDATE (no read-then-write). Every 5 minutes the count is sent to
 * POST /v2/plugin/pageviews as a batch with a batch_id; the count is only
 * subtracted after rl-api confirms. An unconfirmed batch is resent with the
 * same batch_id, so rl-api can drop duplicates.
 */
final class RL6_Beacon
{
    const CRON = 'rl6_beacon_cron';
    const COUNTER = 'rl6_pv_counter';
    const PENDING = 'rl6_pv_pending';
    const LEGACY_SCOPE = 'rl6_pv_legacy_scope';
    const MAX_BATCH = 5000;
    const MAX_BATCHES_PER_RUN = 4;
	const RATE_PREFIX = 'rl6_pv_rate_';

    public static function init()
    {
		add_action('rest_api_init', [__CLASS__, 'register_rest']);
        add_action(self::CRON, [__CLASS__, 'send']);
        add_action('init', [__CLASS__, 'ensure_scheduled']);
    }

    public static function ensure_scheduled()
    {
        $next = wp_next_scheduled(self::CRON);
        if (RL6_Settings::is_connected()) {
            if (!$next) {
                wp_schedule_event(time() + 300, 'rl6_5min', self::CRON);
            }
        } elseif ($next) {
            wp_clear_scheduled_hook(self::CRON);
        }
    }

    // This is only a local queue namespace, not an authentication decision.
    // The backend verifies every token. Same account/site reconnects reuse the queue.
    private static function scope($token)
    {
        $parts = explode('.', (string) $token);
        $claims = [];
        if (count($parts) === 3) {
            $payload = base64_decode(strtr($parts[1], '-_', '+/'), true);
            if ($payload !== false) { $claims = json_decode($payload, true); }
        }
        if (is_array($claims) && isset($claims['uid'], $claims['did']) && is_string($claims['uid']) && is_string($claims['did']) && preg_match('/^[a-f0-9]{24}$/iD', $claims['uid']) && preg_match('/^[a-f0-9]{24}$/iD', $claims['did'])) {
            return hash('sha256', strtolower($claims['uid'] . ':' . $claims['did']));
        }
        return hash('sha256', (string) $token);
    }

    // Before switching accounts, assign any existing unscoped 5.0.0 queue to
    // the previous account. No counters or pending batches are deleted.
    public static function bind_existing_queue($token)
    {
        if ((string) $token !== '' && !get_option(self::LEGACY_SCOPE)) { add_option(self::LEGACY_SCOPE, self::scope($token), '', 'no'); }
    }

    private static function names($token)
    {
        $scope = self::scope($token);
        self::bind_existing_queue($token);
        if (get_option(self::LEGACY_SCOPE) === $scope) { return [self::COUNTER, self::PENDING]; }
        $suffix = '_' . substr($scope, 0, 32);
        return [self::COUNTER . $suffix, self::PENDING . $suffix];
    }

	public static function register_rest()
	{
		register_rest_route('rabbitloader/v1', '/pv', [
			'methods' => 'POST',
			'callback' => [__CLASS__, 'receive'],
			'permission_callback' => '__return_true',
		]);
	}

	public static function script($path)
	{
		if (!RL6_Settings::is_connected() || (is_user_logged_in() && current_user_can('manage_options'))) {
			return '';
		}
		$url = wp_make_link_relative(rest_url('rabbitloader/v1/pv'));
		return '<script>(()=>{let n=navigator,d=document,u=' . wp_json_encode($url) . ',f=()=>n.sendBeacon?n.sendBeacon(u):fetch(u,{method:"POST",keepalive:1});if(!d.prerendering&&!n.webdriver&&!d.body.className.includes("logged-in")&&!/bot|crawl|spider|slurp|preview|monitor|facebook/i.test(n.userAgent))d.hidden?addEventListener("visibilitychange",f,{once:1}):f()})()</script>';
	}

	private static function same_site()
	{
		$b = wp_parse_url(home_url('/'));
		if (!is_array($b) || empty($b['host'])) { return false; }
		$seen = false;
		foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $header) {
			if (empty($_SERVER[$header])) { continue; }
			$seen = true;
			$a = wp_parse_url((string) wp_unslash($_SERVER[$header]));
			if (!is_array($a) || empty($a['host']) || strtolower($a['host']) !== strtolower($b['host'])
				|| strtolower($a['scheme'] ?? '') !== strtolower($b['scheme'] ?? '')) { return false; }
		}
		return $seen;
	}

	private static function bot()
	{
		$ua = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
		return $ua === '' || preg_match('/bot|crawl|spider|slurp|preview|monitor|facebook|headless|lighthouse/i', $ua);
	}

	private static function rate_allowed($path)
	{
		global $wpdb;
		$ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
		if ($ip === '') { return false; }
		$name = self::RATE_PREFIX . hash('sha256', $ip . "\n" . $path);
		$now = time();
		if (add_option($name, (string) $now, '', 'no')) { return true; }
		return 1 === $wpdb->query($wpdb->prepare(
			"UPDATE {$wpdb->options} SET option_value = %d WHERE option_name = %s AND CAST(option_value AS UNSIGNED) <= %d",
			$now, $name, $now - 10
		));
	}

	public static function receive($request)
    {
		nocache_headers();
		if (!RL6_Settings::is_connected() || !self::same_site() || self::bot()) {
			return new WP_REST_Response(null, 204);
		}
        if (is_user_logged_in() && current_user_can('manage_options')) {
			return new WP_REST_Response(null, 204);
        }
		$referer = isset($_SERVER['HTTP_REFERER']) ? wp_parse_url((string) wp_unslash($_SERVER['HTTP_REFERER']), PHP_URL_PATH) : '';
		$path = is_string($referer) ? $referer : '';
		if ($path === '' || $path[0] !== '/' || strlen($path) > 2048 || !self::rate_allowed($path)) {
			return new WP_REST_Response(null, 204);
		}
		self::increment();
		return new WP_REST_Response(null, 204);
	}

	private static function increment()
	{
        $token = RL6_Settings::api_token();
		if ($token === '') { return; }
        list($counter) = self::names($token);
        global $wpdb;
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = CAST(option_value AS UNSIGNED) + 1 WHERE option_name = %s",
            $counter
        ));
        if ($updated === 0) {
            add_option($counter, '1', '', 'no');
        }
    }

    private static function counter($counter)
    {
        global $wpdb;
        $v = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            $counter
        ));
        return max(0, (int) $v);
    }

    private static function subtract($counter, $n)
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = GREATEST(CAST(option_value AS SIGNED) - %d, 0) WHERE option_name = %s",
            (int) $n,
            $counter
        ));
    }

    public static function send()
    {
        if (!RL6_Settings::is_connected()) {
            return;
        }
        $token = RL6_Settings::api_token();
        if ($token === '') { return; }
        list($counter, $pending_name) = self::names($token);
        $api = new RL6_API();
		global $wpdb;
		$wpdb->query($wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d",
			$wpdb->esc_like(self::RATE_PREFIX) . '%', time() - HOUR_IN_SECONDS
		));

        for ($i = 0; $i < self::MAX_BATCHES_PER_RUN; $i++) {
            $pending = get_option($pending_name);
            if (!is_array($pending) || empty($pending['count'])) {
                $count = min(self::counter($counter), self::MAX_BATCH);
                if ($count <= 0) {
                    return;
                }
                $pending = [
                    'count' => $count,
                    'window_start' => time(),
                    'batch_id' => wp_generate_uuid4(),
                ];
                update_option($pending_name, $pending, false);
            }

            $res = $api->request('POST', '/v2/plugin/pageviews', [
                'count' => (int) $pending['count'],
                'window_start' => (int) $pending['window_start'],
                'batch_id' => (string) $pending['batch_id'],
            ], 10, $token);

            if (is_wp_error($res)) {
                return; // keep the pending batch, retry next run
            }
            $error = isset($res['body']['error']) ? (string) $res['body']['error'] : '';

            if ($res['code'] === 200 || $error === 'batch_rejected') {
                // Accepted (or rejected as invalid / too old): either way it's settled.
                self::subtract($counter, (int) $pending['count']);
                delete_option($pending_name);
                continue;
            }
            // rate_limited, no_billing_period, internal, auth errors: retry later.
            return;
        }
    }
}
