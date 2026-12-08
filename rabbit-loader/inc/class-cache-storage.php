<?php
if (!defined('ABSPATH')) exit;

/** Shared disk format for late WordPress cache and the optional owned drop-in.
 * No WP calls, remote requests, includes of cached data, or credentials on disk. */
final class RL6_Cache_Storage
{
    const TTL = 120;
    const MAX_HTML = 2097152;
    const MAX_FILES = 200;
    const MAX_DISK = 67108864;
    const MAX_ENTRY = 2850000;
    const GUARD = '<?php exit; ?>';
    const OWNER = 'RabbitLoader HTML cache v4a';

    public static function secret()
    {
        if (!defined('AUTH_KEY') || !defined('AUTH_SALT')) return null;
        $a = (string) AUTH_KEY; $b = (string) AUTH_SALT;
        if (strlen($a) < 32 || strlen($b) < 32 || $a === $b || stripos($a, 'put your unique phrase here') !== false || stripos($b, 'put your unique phrase here') !== false) return null;
        return hash('sha256', 'rl6-html-v4a|' . $a . "\0" . $b, true);
    }

    public static function path_ok($path)
    {
        return is_string($path) && strlen($path) <= 2048 && preg_match('~^/(?:[A-Za-z0-9._\~!$&\x27()+,;=:@%/-]*)$~D', $path)
            && strpos($path, '//') === false && !preg_match('~(?:^|/)\.{1,2}(?:/|$)|%(?:2e|2f|5c|[01][a-f0-9]|7f|25|3f|23)|%(?![a-f0-9]{2})~i', $path)
            && !preg_match('~(?:^|/)(?:cart|checkout|my-account|wp-admin|wp-login\.php|wp-json|xmlrpc\.php|feed|preview)(?:/|$)~i', $path);
    }

    /** Request eligibility for fresh, non-cached optimization only.
     * Cache-Control/Pragma bypass storage, not verified transformations.
     * All other request guards are shared with the cache and remain active. */
    public static function optimization_request($server, $cookies, $query)
    {
        unset($server['HTTP_CACHE_CONTROL'], $server['HTTP_PRAGMA']);
        return self::request($server, $cookies, $query);
    }

    /** Exact representation key. Never trust forwarded host/scheme to select a cache. */
    public static function request($server, $cookies, $query)
    {
        $method = (string) ($server['REQUEST_METHOD'] ?? '');
        if (!in_array($method, ['GET','HEAD'], true) || !empty($cookies) || !empty($query)) return null;
        foreach (['HTTP_COOKIE','HTTP_AUTHORIZATION','REDIRECT_HTTP_AUTHORIZATION','PHP_AUTH_USER','PHP_AUTH_PW','PHP_AUTH_DIGEST','REMOTE_USER','HTTP_PROXY_AUTHORIZATION','HTTP_X_FORWARDED_USER','HTTP_X_REMOTE_USER','HTTP_X_AUTH_REQUEST_USER','HTTP_X_REQUESTED_WITH','HTTP_ORIGIN','HTTP_FORWARDED','HTTP_X_FORWARDED_PREFIX','HTTP_X_FORWARDED_URI','HTTP_X_ORIGINAL_HOST','HTTP_IF_NONE_MATCH','HTTP_IF_MODIFIED_SINCE','HTTP_IF_MATCH','HTTP_IF_UNMODIFIED_SINCE','HTTP_IF_RANGE','HTTP_RANGE','HTTP_X_HTTP_METHOD_OVERRIDE','HTTP_X_METHOD_OVERRIDE','HTTP_X_ORIGINAL_URL','HTTP_X_REWRITE_URL','HTTP_X_WP_NONCE','HTTP_X_RABBITLOADER_STATIC_ANALYSIS','QUERY_STRING'] as $name) {
            if (isset($server[$name]) && (string) $server[$name] !== '') return null;
        }
        if (preg_match('~\b(?:no-cache|no-store|max-age\s*=\s*0)\b~i', (string) ($server['HTTP_CACHE_CONTROL'] ?? '')) || stripos((string) ($server['HTTP_PRAGMA'] ?? ''), 'no-cache') !== false) return null;
        $path = (string) ($server['REQUEST_URI'] ?? '');
        $host = strtolower((string) ($server['HTTP_HOST'] ?? ''));
        if (!self::path_ok($path) || !preg_match('~^[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?(?::[0-9]{1,5})?$~D', $host)) return null;
        $https = in_array(strtolower((string) ($server['HTTPS'] ?? '')), ['on','1'], true) || (string) ($server['SERVER_PORT'] ?? '') === '443';
        if (!empty($server['HTTP_X_FORWARDED_HOST']) && strtolower((string)$server['HTTP_X_FORWARDED_HOST'])!==$host) return null;
        if (!empty($server['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$server['HTTP_X_FORWARDED_PROTO'])!==($https?'https':'http')) return null;
        $parts = [$https ? 'https' : 'http', $host, $path];
        // Avoid mixing languages, mobile/desktop representations and client hints.
        foreach (['HTTP_USER_AGENT','HTTP_ACCEPT','HTTP_ACCEPT_LANGUAGE','HTTP_SEC_CH_UA','HTTP_SEC_CH_UA_MOBILE','HTTP_SEC_CH_UA_PLATFORM','HTTP_SEC_CH_UA_PLATFORM_VERSION','HTTP_SEC_CH_UA_MODEL','HTTP_SEC_CH_UA_FULL_VERSION_LIST','HTTP_VIEWPORT_WIDTH','HTTP_DPR','HTTP_SAVE_DATA','HTTP_SEC_FETCH_MODE','HTTP_SEC_FETCH_DEST','HTTP_SEC_FETCH_SITE','HTTP_SEC_FETCH_USER'] as $name) {
            $v = (string) ($server[$name] ?? '');
            if (strlen($v) > 2048 || preg_match('~[\x00-\x1f\x7f]~', $v)) return null;
            $parts[] = $v;
        }
        return ['scheme'=>$parts[0], 'host'=>$host, 'path'=>$path, 'variant'=>hash('sha256', serialize($parts)), 'method'=>$method];
    }

    public static function dir($blog = 1)
    {
        return rtrim(WP_CONTENT_DIR, '/\\') . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'rl6-html-v4a-' . (int) $blog;
    }

    /** Filesystem identity is established only by an existing, non-symlink directory. */
    private static function canonical_dir($dir)
    {
        if (!is_string($dir) || $dir === '') return null;
        $dir = rtrim($dir, '/\\');
        if ($dir === '' || is_link($dir) || is_link(dirname($dir)) || !is_dir($dir)) return null;
        $real = realpath($dir);
        return is_string($real) && $real !== '' && is_dir($real) && !is_link($real) ? $real : null;
    }

    private static function contained_file($file,$dir)
    {
        $dir=self::canonical_dir($dir);$real=is_string($file)&&!is_link($file)?realpath($file):false;
        return $dir!==null&&is_string($real)&&$real!==''&&realpath(dirname($real))===$dir;
    }

    public static function owned($dir)
    {
        $dir = self::canonical_dir($dir);
        return $dir !== null && !is_link($dir.DIRECTORY_SEPARATOR.'.owner.php') && is_file($dir.DIRECTORY_SEPARATOR.'.owner.php') && @file_get_contents($dir.DIRECTORY_SEPARATOR.'.owner.php', false, null, 0, 256) === self::GUARD.self::OWNER;
    }

    public static function prepare($dir)
    {
        if (self::owned($dir)) return is_writable($dir);
        if (is_link(dirname($dir)) || file_exists($dir) || is_link($dir)) return false;
        if (!is_dir(dirname($dir)) && !@mkdir(dirname($dir), 0755, true)) return false;
        if (!@mkdir($dir, 0700)) return false;
        $f = @fopen($dir.'/.owner.php', 'x');
        if (!$f) return false;
        $value = self::GUARD.self::OWNER; $ok = @fwrite($f, $value) === strlen($value); @fclose($f);
        return $ok && self::owned($dir);
    }

    private static function lock($dir, $mode, $wait = false)
    {
        if (!self::owned($dir) || ($dir=self::canonical_dir($dir))===null) return null;
        $file=$dir.DIRECTORY_SEPARATOR.'.lock.php';
        if (is_link($file) || (file_exists($file) && !is_file($file))) return null;
        $f = @fopen($file, 'c+b');
        if (!$f) return null;
        if (!@flock($f, $mode | ($wait ? 0 : LOCK_NB))) { @fclose($f); return null; }
        return $f;
    }

    private static function unlock($f) { @flock($f, LOCK_UN); @fclose($f); }

    private static function atomic($dir, $file, $bytes)
    {
        $dir=self::canonical_dir($dir);$parent=is_string($file)?realpath(dirname($file)):false;
        if ($dir===null || $parent===false || $parent!==$dir || is_link($file)) return false;
        $file=$dir.DIRECTORY_SEPARATOR.basename($file);
        $tmp = @tempnam($dir, '.rl6-');
        $real=$tmp?realpath($tmp):false;
        if (!$tmp || $real===false || !self::contained_file($tmp,$dir)) { if ($tmp) @unlink($tmp); return false; }
        $tmp=$real;
        @chmod($tmp, 0600);
        $ok = @file_put_contents($tmp, $bytes) === strlen($bytes) && @rename($tmp, $file);
        if (!$ok) @unlink($tmp);
        clearstatcache(true,$file);
        return $ok;
    }

    public static function generation($dir)
    {
        if (!self::owned($dir) || ($dir=self::canonical_dir($dir))===null || !is_writable($dir)) return null;
        $file=$dir.DIRECTORY_SEPARATOR.'.generation.php';clearstatcache(true,$file);
        if (is_link($file) || !is_file($file)) return null;
        $g = @file_get_contents($file, false, null, 0, 100);
        if (!is_string($g) || strpos($g, self::GUARD) !== 0) return null;
        $g = substr($g, strlen(self::GUARD));
        return preg_match('~^[a-f0-9]{32}$~D', $g) ? $g : null;
    }

    public static function ensure_generation($dir)
    {
        if (!self::prepare($dir)) return null;
        $dir=self::canonical_dir($dir);if($dir===null)return null;
        $lock = self::lock($dir, LOCK_EX); if (!$lock) return null;
        try {
            $g = self::generation($dir);
            if ($g !== null) return $g;
            $g = bin2hex(random_bytes(16));
            return self::atomic($dir, $dir.DIRECTORY_SEPARATOR.'.generation.php', self::GUARD.$g) ? $g : null;
        } finally { self::unlock($lock); }
    }

    /** Invalidation removes the lease before deleting cache entries. No foreign file deletion. */
    public static function invalidate($dir, $clean = false)
    {
        if (!self::owned($dir)) return;
        $dir=self::canonical_dir($dir);if($dir===null)return;
        // Unlink immediately even if a writer holds the lock; writers recheck generation.
        @unlink($dir.'/.generation.php');
        $lock = self::lock($dir, LOCK_EX, true); if (!$lock) return;
        try {
            @unlink($dir.'/.generation.php');
            if ($clean) foreach (glob($dir.'/*.php') ?: [] as $f) {
                if (preg_match('~^[a-f0-9]{64}\.php$~D', basename($f)) && !is_link($f)) @unlink($f);
            }
        } finally { self::unlock($lock); }
    }

    public static function cleanup($dir)
    {
        $canonical=self::canonical_dir($dir);if($canonical===null)return;$dir=$canonical;
        self::invalidate($dir,true);
        $lock=self::lock($dir,LOCK_EX,true); if(!$lock)return;
        try {
            // The owner marker disappears before the lock is removed, so no old writer can publish.
            $names=@scandir($dir);
            if (!is_array($names)) return;
            foreach ($names as $name) {
                if (in_array($name,['.','..','.owner.php','.lock.php','.generation.php'],true)) continue;
                if (preg_match('~^\.rl6-[A-Za-z0-9]+$~D',$name) && !is_link($dir.'/'.$name) && is_file($dir.'/'.$name)) { @unlink($dir.'/'.$name); continue; }
                return; // preserve unknown files and leave the owner metadata intact
            }
            @unlink($dir.'/.generation.php'); @unlink($dir.'/.owner.php');
        } finally { self::unlock($lock); }
        if (!file_exists($dir.'/.owner.php')) { @unlink($dir.'/.lock.php'); @rmdir($dir); }
    }

    public static function key($request, $generation, $secret)
    {
        return hash_hmac('sha256', 'entry|'.$generation.'|'.$request['variant'], $secret);
    }

    /** Reject unsafe/unrecognized response headers rather than silently lose them. */
    public static function headers_ok($headers)
    {
        if (!is_array($headers) || count($headers) > 40) return false;
        $allowed = ['content-type','cache-control','vary','link','x-pingback','x-robots-tag','x-frame-options','x-content-type-options','referrer-policy','permissions-policy','strict-transport-security','x-rabbitloader-layout-key','x-powered-by'];
        $seen = [];
        foreach ($headers as $header) {
            if (!is_string($header) || strlen($header) > 8192 || preg_match('~[\x00-\x1f\x7f]~', $header) || strpos($header, ':') === false) return false;
            [$name,$value] = explode(':', $header, 2); $name = strtolower(trim($name)); $value = trim($value);
            if ($name === 'x-rabbitloader-cache') continue;
            if (!in_array($name, $allowed, true) || ($name !== 'link' && isset($seen[$name]))) return false;
            $seen[$name] = true;
            if ($name === 'content-type' && !preg_match('~^text/html(?:\s*;|$)~i', $value)) return false;
            if ($name === 'cache-control' && preg_match('~(?:private|no-cache|no-store|immutable|(?:s-)?max-age\s*=\s*0\b)~i', $value)) return false;
            if ($name === 'vary' && strtolower($value) !== 'accept-encoding') return false;
            if (preg_match('~(?:_wpnonce|csrf[_-]?token|(?:[?&]|\b)nonce=)~i', $value)) return false;
        }
        return true;
    }

    public static function safe_html($html)
    {
        return is_string($html) && strlen($html) <= self::MAX_HTML && preg_match('//u', $html) && stripos($html, '<html') !== false && preg_match('~</html>\s*$~iD', $html)
            && !preg_match('~<form\b|\bnonce\s*=|["\x27](?:nonce|_nonce|restNonce|csrfToken)["\x27]\s*:|_wpnonce|wp_rest_nonce|csrf[_-]?token|woocommerce-cart-form|<body[^>]*class=[^>]*\blogged-in\b|<meta[^>]+http-equiv\s*=\s*["\x27]?refresh~i', $html);
    }

    public static function has_beacon($html)
    {
        // The ordinary client-side beacon is embedded once on misses, and reused on hits.
        return substr_count($html, 'n.sendBeacon?n.sendBeacon(u)') === 1
            && strpos(rawurldecode(str_replace('\\/', '/', $html)), 'rabbitloader/v1/pv') !== false;
    }

    public static function write($dir, $request, $generation, $secret, $state, $expires, $early, $html, $headers)
    {
        if (!self::safe_html($html) || !self::has_beacon($html) || !self::headers_ok($headers) || $expires <= time() || $request['method'] !== 'GET') return false;
        $key = self::key($request, $generation, $secret);
        $headers = array_values(array_filter($headers, function($h) { return stripos($h, 'x-rabbitloader-cache:') !== 0; }));
        $payload = json_encode(['key'=>$key,'expires'=>min((int)$expires,time()+self::TTL),'state'=>$state,'early'=>(bool)$early,'headers'=>$headers,'html'=>base64_encode($html)], JSON_UNESCAPED_SLASHES);
        if (!is_string($payload)) return false;
        $bytes = self::GUARD.hash_hmac('sha256', $payload, $secret)."\n".$payload;
        if (strlen($bytes) > self::MAX_ENTRY) return false;
        $lock = self::lock($dir, LOCK_EX); if (!$lock) return false;
        try {
            $dir=self::canonical_dir($dir);if($dir===null)return false;
            if (self::generation($dir) !== $generation) return false;
            $files = []; $total = 0; $now = time(); $dest = $dir.'/'.$key.'.php';
            // Recover abandoned temporary writes after a crash.
            foreach (glob($dir.'/.rl6-*') ?: [] as $tmp) {
                if (!is_link($tmp) && is_file($tmp) && @filemtime($tmp)+self::TTL<$now) @unlink($tmp);
            }
            foreach (glob($dir.'/*.php') ?: [] as $file) {
                if (!preg_match('~^[a-f0-9]{64}\.php$~D', basename($file)) || is_link($file)) continue;
                $mt = @filemtime($file); $sz = @filesize($file);
                if (!$mt || $mt + self::TTL < $now) { @unlink($file); continue; }
                if ($file === $dest) continue;
                if (!is_int($sz)) return false;
                $total += $sz; $files[$file] = [$mt,$sz];
            }
            // Oldest-first eviction, bounded independently of Bunny quotas.
            uasort($files, function($a,$b){return $a[0]<=>$b[0];});
            foreach ($files as $file=>$meta) {
                if (count($files) < self::MAX_FILES && $total + strlen($bytes) <= self::MAX_DISK) break;
                if (!@unlink($file)) return false;
                $total -= $meta[1]; unset($files[$file]);
            }
            if (count($files) >= self::MAX_FILES || $total + strlen($bytes) > self::MAX_DISK || self::generation($dir) !== $generation) return false;
            $ok = self::atomic($dir, $dest, $bytes);
            if (self::generation($dir) !== $generation) { @unlink($dest); return false; }
            return $ok;
        } finally { self::unlock($lock); }
    }

    public static function read($dir, $request, $generation, $secret, $state = null, $early = false)
    {
        if ($generation === null || !is_string($secret)) return null;
        $lock = self::lock($dir, LOCK_SH); if (!$lock) return null;
        try {
            $dir=self::canonical_dir($dir);if($dir===null)return null;
            if (self::generation($dir) !== $generation) return null;
            $key = self::key($request, $generation, $secret); $file = $dir.'/'.$key.'.php';
            if (is_link($file) || !is_file($file) || @filesize($file) > self::MAX_ENTRY) return null;
            $data = @file_get_contents($file, false, null, 0, self::MAX_ENTRY+1);
            if (!is_string($data) || strlen($data) > self::MAX_ENTRY || strpos($data, self::GUARD) !== 0) return null;
            $data = substr($data, strlen(self::GUARD)); $at = strpos($data, "\n");
            if ($at !== 64) return null;
            $payload = substr($data, $at+1);
            if (!hash_equals(hash_hmac('sha256', $payload, $secret), substr($data,0,$at))) return null;
            $entry = json_decode($payload, true);
            if (!is_array($entry) || ($entry['key'] ?? '') !== $key || !is_int($entry['expires'] ?? null) || $entry['expires'] <= time() || $entry['expires'] > time()+self::TTL || ($early && empty($entry['early'])) || (!$early && ($entry['state'] ?? null) !== $state) || !self::headers_ok($entry['headers'] ?? null)) return null;
            $html = base64_decode((string)($entry['html'] ?? ''), true);
            if (!self::safe_html($html) || !self::has_beacon($html) || self::generation($dir) !== $generation) return null;
            return ['html'=>$html,'headers'=>$entry['headers']];
        } finally { self::unlock($lock); }
    }

    public static function can_respond($current, $stored)
    {
        if (!self::headers_ok($current) || !self::headers_ok($stored)) return false;
        // Existing non-diagnostic headers must agree with the cached response.
        foreach ($current as $h) {
            if (stripos($h,'x-rabbitloader-cache:')===0 || stripos($h,'x-powered-by:')===0) continue;
            if (!in_array($h,$stored,true)) return false;
        }
        return true;
    }

    public static function respond($entry, $mode)
    {
        if (headers_sent() || (http_response_code() && http_response_code() !== 200) || !self::can_respond(headers_list(),$entry['headers'])) return false;
        $current = headers_list();
        foreach ($entry['headers'] as $h) {
            if (stripos($h,'x-rabbitloader-cache:')===0 || stripos($h,'cache-control:')===0 || stripos($h,'x-powered-by:')===0 || in_array($h,$current,true)) continue;
            header($h, false);
        }
        // The cache is local, not a shared reverse proxy cache.
        header('Cache-Control: private, no-cache, max-age=0, must-revalidate', true);
        header('X-RabbitLoader-Cache: '.$mode, true);
        return true;
    }
}
