<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Thin client for rl-api. Never logs or returns the token.
 */
final class RL6_API
{
    const AUTH_BACKOFF = 'rl6_connection_auth_backoff';
    const RECLAIM_BACKOFF = 'rl6_reclaim_backoff';
    const RECONNECT_NOTICE = 'rl6_reconnect_notice';

    public static function clear_auth_backoff()
    {
        delete_transient(self::AUTH_BACKOFF);
    }

    private static function backoff($token)
    {
        $blocked = get_transient(self::AUTH_BACKOFF);
        return is_string($blocked) && hash_equals($blocked, hash('sha256', $token));
    }

    private static function auth_backoff_response()
    {
        return ['code' => 401, 'body' => ['error' => 'reconnect_required']];
    }

    private static function observe($result, $token)
    {
        if (is_wp_error($result)) { return $result; }
        $reason = $result['body']['error'] ?? '';
        if (hash_equals($token, RL6_Settings::api_token()) && (($result['code'] === 401 && in_array($reason, ['token_invalid', 'reconnect_required'], true)) || ($result['code'] === 403 && $reason === 'site_not_authorized'))) {
            set_transient(self::AUTH_BACKOFF, hash('sha256', $token), 15 * MINUTE_IN_SECONDS);
            RL6_Status::clear_cache();
        }
        return $result;
    }

    private static function raw_json($path, $body, $timeout = 15)
    {
        return self::parse(wp_remote_post(RL6_Settings::api_base() . $path, [
            'timeout' => $timeout, 'redirection' => 0,
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
            'body' => wp_json_encode($body),
        ]));
    }

    /** Prove this WordPress origin and atomically replace an obsolete token. */
    private static function reclaim($failed_token)
    {
        if (get_transient(self::RECLAIM_BACKOFF)) { return false; }
        set_transient(self::RECLAIM_BACKOFF, '1', HOUR_IN_SECONDS);
        try { $secret = bin2hex(random_bytes(32)); } catch (Exception $e) { return false; }
        $site = home_url('/');
        $start = self::raw_json('/v2/plugin/reclaim', [
            'site_url' => $site, 'admin_email' => (string) get_option('admin_email'),
            'plugin_v' => RL6_VERSION, 'site_secret' => $secret,
        ]);
        if (is_wp_error($start) || $start['code'] !== 200 || !preg_match('/^[a-f0-9]{64}$/D', (string)($start['body']['nonce'] ?? ''))) { update_option(self::RECONNECT_NOTICE, 1, false); return false; }
        $nonce = (string) $start['body']['nonce'];
        set_transient('rl6_reclaim_' . $nonce, $secret, 10 * MINUTE_IN_SECONDS);
        $verify = self::raw_json('/v2/plugin/reclaim/verify', ['site_url' => $site, 'nonce' => $nonce], 15);
        delete_transient('rl6_reclaim_' . $nonce);
        if (is_wp_error($verify) || $verify['code'] !== 200 || empty($verify['body']['api_token']) || !preg_match('/^[a-f0-9]{24}$/D', (string)($verify['body']['did'] ?? ''))) { update_option(self::RECONNECT_NOTICE, 1, false); return false; }
        if (!hash_equals($failed_token, RL6_Settings::api_token()) || !RL6_Settings::save_connection((string)$verify['body']['api_token'], (string)$verify['body']['did'])) { return false; }
        delete_option(self::RECONNECT_NOTICE);
        return true;
    }

    /**
     * @return array{code:int, body:array}|WP_Error
     */
    public function request($method, $path, $body = null, $timeout = 10, $expected_token = null)
    {
        if (!RL6_Settings::is_connected()) {
            return new WP_Error('rl6_not_connected', 'RabbitLoader is not connected.');
        }

        $token = RL6_Settings::api_token();
        if ($expected_token !== null && !hash_equals((string) $expected_token, $token)) { return new WP_Error('rl6_connection_changed', 'RabbitLoader connection changed.'); }
        if ($path !== '/v2/plugin/disconnect' && self::backoff($token)) { return self::auth_backoff_response(); }
        $args = [
            'method' => $method,
            'timeout' => $timeout,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
                'X-RL-Site-Host' => (string) wp_parse_url(home_url('/'), PHP_URL_HOST),
                'X-RL-Plugin-Version' => RL6_VERSION,
                'X-RL-JS-Transform' => '1',
                'X-RL-JS-Joint' => '1',
                'X-RL-Remote-Sync' => wp_parse_url(home_url('/'), PHP_URL_SCHEME) === 'https' && wp_parse_url(home_url('/'), PHP_URL_PATH) === '/' ? '1' : '0',
                'X-RL-Browser-Analysis' => wp_parse_url(home_url('/'), PHP_URL_SCHEME) === 'https' && wp_parse_url(home_url('/'), PHP_URL_PATH) === '/' ? '1' : '0',
            ],
        ];
        if (strpos($path, '/v2/plugin/analysis') === 0 || strpos($path, '/v2/plugin/optimization-') === 0) { $args['redirection']=0; $args['limit_response_size']=2*1024*1024; }
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }

        $res = self::parse(wp_remote_request(RL6_Settings::api_base() . $path, $args));
        if (!is_wp_error($res) && $res['code'] === 401 && ($res['body']['error'] ?? '') === 'token_invalid' && self::reclaim($token)) {
            return $this->request($method, $path, $body, $timeout, RL6_Settings::api_token());
        }
        return self::observe($res, $token);
    }

    /**
     * Streams a file to PUT /v2/plugin/uploads.
     *
     * @return array{code:int, body:array}|WP_Error
     */
	public function upload($file, $url, $sha256, $content_type, $size, $homepage = false, $retried = false)
    {
        if (!RL6_Settings::is_connected()) {
            return new WP_Error('rl6_not_connected', 'RabbitLoader is not connected.');
        }

        $token = RL6_Settings::api_token();
        if (self::backoff($token)) { return self::auth_backoff_response(); }
        $endpoint = RL6_Settings::api_base() . '/v2/plugin/uploads';
        $headers = [
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
            'Content-Type: ' . $content_type,
            'Content-Length: ' . $size,
            'X-Image-URL: ' . $url,
            'X-Content-SHA256: ' . $sha256,
			'X-RabbitLoader-Homepage: ' . ($homepage ? '1' : '0'),
            'X-RL-Site-Host: ' . (string) wp_parse_url(home_url('/'), PHP_URL_HOST),
            'X-RL-Plugin-Version: ' . RL6_VERSION,
            'Expect:',
        ];

        if (function_exists('curl_init')) {
            $fh = fopen($file, 'rb');
            if (!$fh) {
                return new WP_Error('rl6_read_failed', 'Could not read the file.');
            }
            $ch = curl_init($endpoint);
            $renewed = '';
            $opts = [
                CURLOPT_UPLOAD => true,
                CURLOPT_CUSTOMREQUEST => 'PUT',
                CURLOPT_INFILE => $fh,
                CURLOPT_INFILESIZE => $size,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_HEADERFUNCTION => function ($curl, $line) use (&$renewed) {
                    if (stripos($line, 'X-RL-New-Token:') === 0) { $renewed = trim(substr($line, strlen('X-RL-New-Token:'))); }
                    return strlen($line);
                },
            ];
            $ca = ABSPATH . WPINC . '/certificates/ca-bundle.crt';
            if (is_readable($ca)) {
                $opts[CURLOPT_CAINFO] = $ca;
            }
            curl_setopt_array($ch, $opts);
            $raw = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            fclose($fh);

            if ($raw === false) {
                return new WP_Error('rl6_http', $err !== '' ? $err : 'Upload request failed.');
            }
            $body = json_decode((string) $raw, true);
            self::accept_new_token(is_array($body) ? ($body['new_token'] ?? '') : '', $renewed);
            $result = ['code' => $code, 'body' => is_array($body) ? $body : []];
            if (!$retried && $code === 401 && ($result['body']['error'] ?? '') === 'token_invalid' && self::reclaim($token)) { return $this->upload($file, $url, $sha256, $content_type, $size, $homepage, true); }
            return self::observe($result, $token);
        }

        // Fallback without cURL: only small files, read into memory.
        if ($size > 8 * 1024 * 1024) {
            return new WP_Error('rl6_no_curl', 'Large uploads need the PHP cURL extension.');
        }
        $data = file_get_contents($file);
        if ($data === false) {
            return new WP_Error('rl6_read_failed', 'Could not read the file.');
        }
        $res = wp_remote_request($endpoint, [
            'method' => 'PUT',
            'timeout' => 60,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
                'Content-Type' => $content_type,
                'X-Image-URL' => $url,
                'X-Content-SHA256' => $sha256,
				'X-RabbitLoader-Homepage' => $homepage ? '1' : '0',
                'X-RL-Site-Host' => (string) wp_parse_url(home_url('/'), PHP_URL_HOST),
                'X-RL-Plugin-Version' => RL6_VERSION,
                'X-RL-JS-Transform' => '1',
                'X-RL-JS-Joint' => '1',
            ],
            'body' => $data,
        ]);
        $result = self::parse($res);
        if (!$retried && !is_wp_error($result) && $result['code'] === 401 && ($result['body']['error'] ?? '') === 'token_invalid' && self::reclaim($token)) { return $this->upload($file, $url, $sha256, $content_type, $size, $homepage, true); }
        return self::observe($result, $token);
    }

    private static function parse($res)
    {
        if (is_wp_error($res)) {
            return $res;
        }
        $body = json_decode((string) wp_remote_retrieve_body($res), true);
        self::accept_new_token(is_array($body) ? ($body['new_token'] ?? '') : '', wp_remote_retrieve_header($res, 'x-rl-new-token'));
        return [
            'code' => (int) wp_remote_retrieve_response_code($res),
            'body' => is_array($body) ? $body : [],
        ];
    }

    private static function accept_new_token($body_token, $header_token)
    {
        $token = trim((string) ($body_token !== '' ? $body_token : $header_token));
        $did = RL6_Settings::did();
        if ($token === '' || strlen($token) > 4096 || preg_match('/^[a-f0-9]{24}$/i', $did) !== 1) { return; }
        if (RL6_Settings::save_connection($token, $did)) { delete_option(self::RECONNECT_NOTICE); }
    }
}
