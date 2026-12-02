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
            ],
        ];
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }

        $res = wp_remote_request(RL6_Settings::api_base() . $path, $args);
        return self::observe(self::parse($res), $token);
    }

    /**
     * Streams a file to PUT /v2/plugin/uploads.
     *
     * @return array{code:int, body:array}|WP_Error
     */
    public function upload($file, $url, $sha256, $content_type, $size)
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
            'Expect:',
        ];

        if (function_exists('curl_init')) {
            $fh = fopen($file, 'rb');
            if (!$fh) {
                return new WP_Error('rl6_read_failed', 'Could not read the file.');
            }
            $ch = curl_init($endpoint);
            $opts = [
                CURLOPT_UPLOAD => true,
                CURLOPT_CUSTOMREQUEST => 'PUT',
                CURLOPT_INFILE => $fh,
                CURLOPT_INFILESIZE => $size,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_CONNECTTIMEOUT => 10,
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
            return self::observe(['code' => $code, 'body' => is_array($body) ? $body : []], $token);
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
            ],
            'body' => $data,
        ]);
        return self::observe(self::parse($res), $token);
    }

    private static function parse($res)
    {
        if (is_wp_error($res)) {
            return $res;
        }
        $body = json_decode((string) wp_remote_retrieve_body($res), true);
        return [
            'code' => (int) wp_remote_retrieve_response_code($res),
            'body' => is_array($body) ? $body : [],
        ];
    }
}
