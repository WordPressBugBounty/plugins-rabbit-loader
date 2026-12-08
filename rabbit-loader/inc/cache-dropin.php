<?php
/** Optional early cache hit. Loaded by the exact RabbitLoader-owned advanced-cache.php.
 * No WP bootstrap or remote API calls. Misses return to WordPress normally. */
if (!defined('ABSPATH') || !defined('WP_CACHE') || !WP_CACHE || !defined('WP_CONTENT_DIR') || (defined('MULTISITE') && MULTISITE) || (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) || headers_sent() || ob_get_length() > 0) return;
require_once __DIR__.'/class-cache-storage.php';
try {
    $request=RL6_Cache_Storage::request($_SERVER,$_COOKIE,$_GET);
    $secret=RL6_Cache_Storage::secret();
    if (!$request || !$secret) return;
    $dir=RL6_Cache_Storage::dir(1); $generation=RL6_Cache_Storage::generation($dir);
    if (!$generation) return;
    $entry=RL6_Cache_Storage::read($dir,$request,$generation,$secret,null,true);
    if (!$entry || !RL6_Cache_Storage::respond($entry,'HIT-EARLY')) return;
    if ($request['method']==='GET') echo $entry['html'];
    exit;
} catch (\Throwable $e) { return; }
