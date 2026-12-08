<?php

if (!defined('ABSPATH')) {
    exit;
}
require_once __DIR__.'/class-optimization-policy.php';

/**
 * Front-end optimisation, all in one output buffer:
 *   - queue images seen on the page (homepage first) and track per-page progress
 *   - CDN rewrite of upload image URLs (HTML, inline styles, srcset)
 *   - CSS files: rewritten copies with CDN background images
 *   - width/height on images that lack them
 *   - hero image: fetchpriority + preload; other images and iframes: lazy
 *   - preconnect to the CDN / font servers; font-display: swap
 *   - exclusions (pages, image URLs, classes)
 */
final class RL6_Frontend
{
    const SKIP_CLASS = '~\b(data-no-lazy|skip-lazy|rl-skip)\b~i';
    const CDN_SKIP_CLASS = '~\brl-skip\b~i';
    const HERO_MIN_WIDTH = 300;
    const MAX_DIMS_LOOKUPS = 80;

    private static $hero_src = null;

    public static function init()
    {
        add_action('template_redirect', [__CLASS__, 'start'], 1);
        add_action('template_redirect', [__CLASS__, 'wp_extras'], 2);
        RL6_JS_Delivery::init();
        RL6_CSS_Delivery::init();
    }

    /** True for normal front-end page requests. */
    public static function is_page_request()
    {
        if (RL6_Performance::bypass() || is_admin() || wp_doing_ajax() || wp_doing_cron()) {
            return false;
        }
        if ((defined('REST_REQUEST') && REST_REQUEST) || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)) {
            return false;
        }
        if (is_feed() || is_preview() || is_robots() || is_trackback() || is_embed() || is_customize_preview()) {
            return false;
        }
        if (isset($_SERVER['REQUEST_METHOD']) && strtoupper((string) $_SERVER['REQUEST_METHOD']) !== 'GET') {
            return false;
        }
        return true;
    }

    /** Path of the current request, without query string (e.g. /venues/kolkata/). */
    public static function current_path()
    {
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '/';
        $path = (string) wp_parse_url($uri, PHP_URL_PATH);
        return $path === '' ? '/' : $path;
    }

    /** Remove WordPress emoji and oEmbed scripts (opt-in). */
    public static function wp_extras()
    {
        if (!self::is_page_request() || is_404() || !RL6_Settings::is_connected() || RL6_Status::paused() || self::page_excluded(self::current_path()) || !RL6_Optimization_Policy::pref('wp_extras','wpextras')) {
            return;
        }
        remove_action('wp_head', 'print_emoji_detection_script', 7);
        remove_action('wp_print_styles', 'print_emoji_styles');
        remove_filter('the_content_feed', 'wp_staticize_emoji');
        remove_filter('comment_text_rss', 'wp_staticize_emoji');
        remove_filter('wp_mail', 'wp_staticize_emoji_for_email');
        remove_action('wp_head', 'wp_oembed_add_host_js');
        add_action('wp_footer', function () {
            wp_deregister_script('wp-embed');
        }, 1);
    }

    /** Native WordPress strategy selection is centralized in the typed JS delivery engine. */
    public static function defer_scripts()
    {
        try { RL6_JS_Delivery::defer_scripts(); } catch (\Throwable $e) { /* Fail open. */ }
    }

    public static function start()
    {
		if (!self::is_page_request() || is_404() || !RL6_Settings::is_connected() || self::page_excluded(self::current_path()) || RL6_Status::paused()) {
            return;
        }
        if(!empty($_SERVER['HTTP_X_RABBITLOADER_STATIC_ANALYSIS'])&&!headers_sent())header('Cache-Control: private, no-store, max-age=0',true);
        $status = RL6_Status::get();
        // Browser-cache rules are configured when status is refreshed, not on every visitor request.
        $key = RL6_Page_Cache::key($status);
        $hit = false;
        $partial = false;
        $expected_level = ob_get_level() + 1;
        if ($key) {
            add_action('template_redirect', function () use ($key, &$hit, $expected_level) {
                // Allow ordinary redirect/access-control hooks to run before a hit.
                if (ob_get_level() !== $expected_level || ob_get_length() !== 0 || RL6_Page_Cache::key(RL6_Status::get()) !== $key) return;
                $cached = RL6_Page_Cache::read($key);
                if ($cached !== null) { $hit = true; echo $cached; exit; }
            }, PHP_INT_MAX);
        }
        ob_start(function ($html, $phase) use ($key, &$hit, &$partial) {
            if ($hit) return $html;
            if (!($phase & PHP_OUTPUT_HANDLER_FINAL) || ($phase & PHP_OUTPUT_HANDLER_CLEAN)) { $partial = true; return $html; }
            if ($partial) return $html;
            try {
                $optimized = self::process((string) $html);
                $stored=false;
                if ($key && RL6_Page_Cache::key(RL6_Status::get()) === $key) $stored=RL6_Page_Cache::write($key, $optimized);
                if (!$stored && RL6_Optimization_Policy::advanced_cache_blocked(self::current_path()) && !headers_sent()) header('Cache-Control: private, no-cache, max-age=0, must-revalidate',true);
                return $optimized;
            } catch (\Throwable $e) {
                return $html; // never break the page
            }
        });
    }

    private static function lines($pref)
    {
        $p = RL6_Settings::prefs();
        $v = isset($p[$pref]) ? (string) $p[$pref] : '';
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $v) as $l) {
            $l = trim($l);
            if ($l !== '') {
                $out[] = $l;
            }
        }
        return $out;
    }

    public static function page_excluded($path)
    {
		$remote = get_option('rl6_remote_excluded_pages', []);
		if (is_array($remote) && in_array($path, $remote, true)) { return true; }
        foreach (self::lines('excl_pages') as $needle) {
            if (stripos($path, $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    private static function image_excluded($url)
    {
        foreach (self::lines('excl_images') as $needle) {
            if (stripos($url, $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    public static function process($html)
    {
        if (RL6_Performance::bypass() || $html === '' || stripos($html, '<html') === false) {
            return $html;
        }
        $connected = RL6_Settings::is_connected();
        if (!$connected || RL6_Status::paused() || self::page_excluded(self::current_path())) return $html;
        if (RL6_Optimization_Policy::emergency()) return self::with_beacon($html);
        $rewrite = $connected && RL6_Optimization_Policy::pref('image_cdn','cdn') && RL6_Optimization_Policy::permits('image_optimization') && RL6_Status::delivery_allowed();

        // Queue the images this page shows (homepage highest) and track per-page progress.
        if ($connected) {
            try {
                $is_home = function_exists('is_front_page') && (is_front_page() || is_home());
                $rels = self::find_upload_rels($html);
				RL6_Sync::enqueue($rels, $is_home ? RL6_Sync::PRIORITY_HOME : RL6_Sync::PRIORITY_PAGE);
                RL6_Pages::record(self::current_path(), $rels, $is_home);
                if ($is_home && self::current_path() === '/' && empty($_SERVER['QUERY_STRING']) && !is_user_logged_in() && get_option('rl6_home_rels', []) !== $rels) update_option('rl6_home_rels', $rels, false);
            } catch (\Throwable $e) {
                // never break the page
            }
        }

        $html = RL6_Assets::normalize_https($html);
        if (RL6_Optimization_Policy::pref('image_dimensions','dims')) {
            $html = self::add_dimensions($html); // before rewrite: needs local paths
        }
        if ($rewrite && RL6_Optimization_Policy::pref('css_background','cssbg')) {
            $html = RL6_Css::rewrite_links($html);
        }
        if ($rewrite) {
            $html = self::rewrite($html);
        }
        $profile = null; $analysis_enabled = $connected && RL6_Analysis::enabled();
        if ($analysis_enabled && empty($_SERVER['QUERY_STRING']) && !is_user_logged_in()) {
            // Full source match: when markup changes, old viewport observations cannot
            // suppress or prioritize a different image. No network calls here.
            $layout = RL6_Analysis::layout_key($html);
            if (!headers_sent()) header('X-RabbitLoader-Layout-Key: '.$layout, true);
            $profile = RL6_Analysis::profile(self::current_path(), $layout);
        }
        $html = self::images_priority_and_lazy($html, RL6_Optimization_Policy::pref('lazy_loading','lazy'), RL6_Optimization_Policy::pref('image_preload','preload'), $profile, $analysis_enabled);
        if (RL6_Optimization_Policy::pref('iframe_lazy','iframes')) {
            $html = self::lazy_iframes($html);
        }
        if (RL6_Optimization_Policy::pref('font_optimization','fonts')) {
            $html = self::fonts($html);
        }
        if ($connected && RL6_Optimization_Policy::remote('css_minify',RL6_Status::get())) { $html = RL6_Assets::css_links($html); }
        if ($connected && RL6_Optimization_Policy::remote('js_minify',RL6_Status::get())) { $html = RL6_Assets::js_scripts($html); }
        if ($connected && RL6_Optimization_Policy::remote('font_preload',RL6_Status::get())) { $html = RL6_Assets::font_preloads($html); }
        $html = self::head_hints($html, $rewrite);
        $html = self::with_beacon($html);
        $html_minify = $connected && RL6_Optimization_Policy::remote('html_minify',RL6_Status::get());
        $inline_css = $connected && $analysis_enabled && RL6_Optimization_Policy::remote('css_minify',RL6_Status::get()) && RL6_Assets::inline_css_allowed($html);
        if ($html_minify || $inline_css) { $html = RL6_HTML::minify($html, $html_minify, $inline_css); }
        $advanced_baseline=$html;
        if ($analysis_enabled) {
            try { RL6_Analysis::observe_document(self::current_path(),$advanced_baseline); } catch (\Throwable $e) { /* Observation must never affect delivery. */ }
        }
        if (class_exists('RL6_JS_Delivery')) {
            try { RL6_JS_Delivery::save_inventory(); } catch (\Throwable $e) { /* Discovery must not affect delivery. */ }
            try { $html = RL6_JS_Delivery::apply_action($html); $html = RL6_JS_Delivery::apply_delay($html); } catch (\Throwable $e) { /* Keep original scripts. */ }
        }
        if (class_exists('RL6_CSS_Delivery')) {
            // Match the exact final input after existing minification and JS delivery.
            try { $html = RL6_CSS_Delivery::apply($html,$advanced_baseline); } catch (\Throwable $e) { /* Keep original CSS. */ }
        }
        if ($connected && class_exists('RL6_Static_CDN')) {
            try { $html = RL6_Static_CDN::apply($html,RL6_Status::get(),self::current_path()); } catch (\Throwable $e) { /* Keep local generated assets. */ }
        }
        return $html;
    }

    private static function with_beacon($html)
    {
		$beacon = RL6_Beacon::script(self::current_path());
		if ($beacon !== '') {
			$at = strripos($html, '</body>');
			$html = $at === false ? $html . $beacon : substr($html, 0, $at) . $beacon . substr($html, $at);
		}
        return $html;
    }

    /** Regex for upload URLs on this site, and the uploads path (e.g. wp-content/uploads). */
    public static function upload_url_pattern()
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $uploads = wp_get_upload_dir();
        $base = untrailingslashit((string) $uploads['baseurl']);
        $parts = wp_parse_url($base);
        if (empty($parts['host'])) {
            return $cache = [null, ''];
        }
        $base_path = isset($parts['path']) ? trim($parts['path'], '/') : '';
        $host = preg_replace('/^www\./i', '', strtolower($parts['host']));
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        // http(s)://[www.]host[:port]/<uploads path>/<rel>, protocol-relative, or root-relative
        $pattern = '~(?:(?:https?:)?//(?:www\.)?' . preg_quote($host . $port, '~') . '|(?<=["\'(\s=,]))/'
            . ($base_path !== '' ? preg_quote($base_path, '~') . '/' : '')
            . '([^\s"\'()<>?#,\\\\]+\.(?:jpe?g|png|webp|avif|gif))(?=[\s"\'()<>?#,\\\\]|$)~i';
        return $cache = [$pattern, $base_path];
    }

    /** Relative paths (to the uploads dir) of every upload image referenced in the HTML. */
    public static function find_upload_rels($html)
    {
        list($pattern) = self::upload_url_pattern();
        if ($pattern === null || $html === '') {
            return [];
        }
        if (!preg_match_all($pattern, $html, $m)) {
            return [];
        }
        $out = [];
        foreach ($m[1] as $rel) {
            $rel = ltrim(rawurldecode($rel), '/');
            if ($rel !== '' && strpos($rel, '..') === false) {
                $out[$rel] = true;
            }
        }
        return array_keys($out);
    }

    /** CDN URL for an uploads rel path, or null if the file is not on the CDN (or excluded). */
    public static function cdn_url_for_rel($rel, $raw_rel = null)
    {
        $set = RL6_Sync::uploaded_set();
        if (!isset($set[$rel])) {
            return null;
        }
        $status = RL6_Status::get();
        $cdn = isset($status['cdn_base']) ? untrailingslashit((string) $status['cdn_base']) : '';
        $did = RL6_Settings::did();
        list(, $base_path) = self::upload_url_pattern();
        if ($cdn === '' || $did === '') {
            return null;
        }
        $url = $cdn . '/' . $did . '/' . ($base_path !== '' ? $base_path . '/' : '') . ($raw_rel !== null ? $raw_rel : $rel);
        return self::image_excluded($url) || self::image_excluded($rel) ? null : $url;
    }

    private static function rewrite($html)
    {
        list($pattern) = self::upload_url_pattern();
        if ($pattern === null || empty(RL6_Sync::uploaded_set())) {
            return $html;
        }
        // Images carrying the rl-skip class keep their original URLs.
        $html = preg_replace_callback('~<img\b[^>]*>~i', function ($m) {
            return preg_match(self::CDN_SKIP_CLASS, $m[0]) ? str_replace('/', "\x01", $m[0]) : $m[0];
        }, $html);
        $html = preg_replace_callback($pattern, function ($m) {
            $rel = ltrim(rawurldecode($m[1]), '/');
            $url = self::cdn_url_for_rel($rel, $m[1]);
            return $url === null ? $m[0] : $url;
        }, $html);
        return str_replace("\x01", '/', $html);
    }

    /** Add width/height to <img> tags that have neither, from the file name (-WxH) or the file itself. */
    private static function add_dimensions($html)
    {
        list($pattern) = self::upload_url_pattern();
        if ($pattern === null) {
            return $html;
        }
        $uploads = wp_get_upload_dir();
        $basedir = untrailingslashit((string) $uploads['basedir']);
        $lookups = 0;

        return preg_replace_callback('~<img\b[^>]*>~i', function ($m) use ($pattern, $basedir, &$lookups) {
            $tag = $m[0];
            if (preg_match('~\swidth\s*=~i', $tag) || preg_match('~\sheight\s*=~i', $tag) || preg_match(self::SKIP_CLASS, $tag)) {
                return $tag;
            }
            if (!preg_match('~\ssrc\s*=\s*(["\'])(.*?)\1~i', $tag, $sm) || !preg_match($pattern, $sm[2], $um)) {
                return $tag;
            }
            $rel = ltrim(rawurldecode($um[1]), '/');
            $w = 0;
            $h = 0;
            if (preg_match('~-(\d{2,5})x(\d{2,5})\.[a-z0-9]+$~i', $rel, $dm)) {
                $w = (int) $dm[1];
                $h = (int) $dm[2];
            } elseif ($lookups < self::MAX_DIMS_LOOKUPS && strpos($rel, '..') === false) {
                $lookups++;
                $info = @getimagesize($basedir . '/' . $rel);
                if (is_array($info)) {
                    $w = (int) $info[0];
                    $h = (int) $info[1];
                }
            }
            if ($w <= 0 || $h <= 0) {
                return $tag;
            }
            return preg_replace('~^<img\b~i', '<img width="' . $w . '" height="' . $h . '"', $tag);
        }, $html);
    }

    /**
     * Use matching two-viewport evidence when available; no speculative priority
     * while the browser worker is pending. Legacy fallback excludes decorative images.
     */
    private static function images_priority_and_lazy($html, $lazy, $preload, $profile = null, $analysis_enabled = false)
    {
        $body_pos = stripos($html, '<body');
        if ($body_pos === false) {
            return $html;
        }
        $head = substr($html, 0, $body_pos);
        $body = substr($html, $body_pos);

        // Ignore inert/raw markup and preserve quoted attributes. A viewport cannot be
        // inferred from HTML alone; the early-image exemption is intentionally bounded.
        $pattern = '~<!--.*?-->|<(script|style|textarea|template|noscript|svg|iframe)\b(?:"[^"]*"|\x27[^\x27]*\x27|[^>"\x27])*+>.*?</\1\s*>|<img\b(?:"[^"]*"|\x27[^\x27]*\x27|[^>"\x27])*+>~is';
        if (!preg_match_all($pattern, $body, $matches, PREG_OFFSET_CAPTURE)) return $html;
        $images = [];
        foreach ($matches[0] as $match) {
            if (!preg_match('~^<img\b~i', $match[0])) continue;
            $images[] = $match;
        }
        $sources = array_map(static function($m) { return self::image_attr($m[0], 'src'); }, $images);
        $measured = is_array($profile) && ($profile['sources'] ?? null) === $sources && is_array($profile['evidence'] ?? null);
        $evidence = $measured ? $profile['evidence'] : [];
        $measured_hero = $measured && is_string($profile['hero'] ?? null) ? $profile['hero'] : '';
        $hero_index = -1; $best = -1; $already_high = false;
        foreach ($images as $i => $match) {
            $tag = $match[0];
            $priority = strtolower(self::image_attr($tag, 'fetchpriority'));
            if ($priority === 'high') $already_high = true;
            if (!$preload || !self::image_candidate($tag) || $priority === 'low') continue;
            if ($measured) {
                if ($measured_hero !== '' && count(array_keys($sources,$measured_hero,true))===1 && $sources[$i] === $measured_hero && ($evidence[$sources[$i]] ?? '') === 'above') $hero_index = $i;
                continue;
            }
            // No LCP guess on a newly analyzing page. Legacy fallback requires
            // strong semantic evidence, not merely a large intrinsic logo size.
            if ($analysis_enabled || $i >= 6 || self::decorative_image($tag)) continue;
            $width = (int) self::image_attr($tag, 'width');
            $height = (int) self::image_attr($tag, 'height');
            if (($width > 0 && $width < self::HERO_MIN_WIDTH) || ($height > 0 && $height < 100)) continue;
            $labels = implode(' ', array_map(static function($k) use ($tag) { return self::image_attr($tag,$k); }, ['src','id','class','alt']));
            if ($priority !== 'high' && !preg_match('~(?:^|[^a-z0-9])(?:hero|banner|cover|featured|masthead)(?:[^a-z0-9]|$)~i',$labels)) continue;
            $score = $priority === 'high' ? 10000 : ($width >= self::HERO_MIN_WIDTH ? 100 : 0);
            if ($score > $best) { $best = $score; $hero_index = $i; }
        }
        // Never create competing high-priority requests against author markup.
        if ($already_high && ($hero_index < 0 || strtolower(self::image_attr($images[$hero_index][0], 'fetchpriority')) !== 'high')) $hero_index = -1;
        $hero_tag = null; $hero_offset = null; $out = ''; $pos = 0;
        foreach ($images as $i => $match) {
            list($tag, $offset) = $match;
            $out .= substr($body, $pos, $offset - $pos);
            $pos = $offset + strlen($tag);
            if (!self::image_candidate($tag)) { $out .= $tag; continue; }
            $position = $evidence[$sources[$i]] ?? 'unknown';
            $above = $measured ? $position === 'above' : (!$analysis_enabled && $i < 2);
            $below = $measured ? $position === 'below' : (!$analysis_enabled && $i >= 2);
            if ($i === $hero_index || ($lazy && $above)) {
                // Remove only the native lazy attribute, never data-loading or quoted text.
                $tag = self::remove_lazy_attr($tag);
                if ($i === $hero_index) {
                    if (self::image_attr($tag, 'fetchpriority') === '') $tag = preg_replace('~^<img\b~i', '<img fetchpriority="high"', $tag);
                    $hero_tag = $tag; $hero_offset = $offset;
                }
            } elseif ($lazy && $below) {
                if (!self::has_image_attr($tag, 'loading') && strtolower(self::image_attr($tag, 'fetchpriority')) !== 'high') $tag = preg_replace('~^<img\b~i', '<img loading="lazy"', $tag);
                if (!self::has_image_attr($tag, 'decoding')) $tag = preg_replace('~^<img\b~i', '<img decoding="async"', $tag);
            }
            $out .= $tag;
        }
        $out .= substr($body, $pos);
        // Do not preload a fallback <img> inside picture: source selection can differ.
        // Respect an existing image preload rather than introduce a duplicate request.
        if ($preload && $hero_tag !== null && !preg_match('~<link\b[^>]*\bas\s*=\s*["\x27]?image\b~i', $head)) {
            $before = substr($body, 0, $hero_offset);
            $picture = strripos($before, '<picture'); $closed = strripos($before, '</picture');
            $src = self::image_attr($hero_tag, 'src');
            if (($picture === false || ($closed !== false && $closed > $picture)) && preg_match('~^(?:https?://|/[^/]|//)~i', $src)) {
                $link = '<link rel="preload" as="image" fetchpriority="high" href="' . esc_attr($src) . '"';
                $srcset = self::image_attr($hero_tag, 'srcset'); $sizes = self::image_attr($hero_tag, 'sizes');
                if ($srcset !== '') {
                    $link .= ' imagesrcset="' . esc_attr($srcset) . '"';
                    if ($sizes !== '') $link .= ' imagesizes="' . esc_attr($sizes) . '"';
                }
                if (self::has_image_attr($hero_tag, 'crossorigin')) $link .= ' crossorigin="' . esc_attr(self::image_attr($hero_tag, 'crossorigin')) . '"';
                if (self::has_image_attr($hero_tag, 'referrerpolicy')) $link .= ' referrerpolicy="' . esc_attr(self::image_attr($hero_tag, 'referrerpolicy')) . '"';
                $head = self::insert_in_head($head, $link . '>');
            }
        }
        $body = $out;
        return $head . $body;
    }

    private static function image_attributes($tag)
    {
        preg_match_all('~\s+([^\s=<>/"\x27]+)(?:\s*=\s*(?:"([^"]*)"|\x27([^\x27]*)\x27|([^\s>]+)))?~', substr($tag, 4), $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $out = [];
        foreach ($matches as $m) {
            $key = strtolower($m[1]);
            if (!array_key_exists($key, $out)) $out[$key] = html_entity_decode($m[2] ?? $m[3] ?? $m[4] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return $out;
    }
    private static function image_attr($tag, $key) { return self::image_attributes($tag)[$key] ?? ''; }
    private static function has_image_attr($tag, $key) { return array_key_exists($key, self::image_attributes($tag)); }
    private static function decorative_image($tag)
    {
        $a = self::image_attributes($tag);
        $labels = implode(' ', [$a['src']??'', $a['class']??'', $a['id']??'', $a['alt']??'']);
        return preg_match('~(?:^|[^a-z0-9])(?:logo|icon|avatar|favicon|emoji|badge|sprite)(?:[^a-z0-9]|$)~i',$labels) || strtolower($a['role']??'')==='presentation' || strtolower($a['aria-hidden']??'')==='true';
    }
    private static function image_candidate($tag)
    {
        $attrs = self::image_attributes($tag);
        if ((class_exists('RL6_Settings') && isset($attrs['src']) && self::image_excluded($attrs['src'])) || preg_match(self::SKIP_CLASS, $tag) || isset($attrs['hidden']) || isset($attrs['data-src']) || isset($attrs['data-srcset'])) return false;
        return isset($attrs['src']) && !preg_match('~^(?:data:|blob:|\s*$)~i', $attrs['src']);
    }
    private static function remove_lazy_attr($tag)
    {
        // Match whole attributes including their quoted values, so text inside another attribute is untouched.
        return preg_replace_callback('~\s+([^\s=<>/"\x27]+)(?:\s*=\s*(?:"([^"]*)"|\x27([^\x27]*)\x27|([^\s>]+)))?~', static function($m) {
            if (strtolower($m[1]) === 'loading' && strtolower(trim($m[2] ?? '', ' ')) === 'lazy') return '';
            if (strtolower($m[1]) === 'loading' && preg_match('~^\s+loading\s*=\s*(?:"lazy"|\x27lazy\x27|lazy)$~iD', $m[0])) return '';
            return $m[0];
        }, $tag);
    }

    /** Lazy-load every iframe except the first one in the page. */
    private static function lazy_iframes($html)
    {
        $i = -1;
        return preg_replace_callback('~<iframe\b[^>]*>~i', function ($m) use (&$i) {
            $i++;
            $tag = $m[0];
            if ($i === 0 || preg_match(self::SKIP_CLASS, $tag) || preg_match('~\sloading=~i', $tag)) {
                return $tag;
            }
            return preg_replace('~^<iframe\b~i', '<iframe loading="lazy"', $tag);
        }, $html);
    }

    private static function fonts($html)
    {
        return preg_replace_callback('~(https?:)?//fonts\.googleapis\.com/css2?\?[^"\'\s>]+~i', function ($m) {
            $url = $m[0];
            if (stripos($url, 'display=') !== false) {
                return $url;
            }
            $sep = (strpos($url, '&amp;') !== false) ? '&amp;' : '&';
            return $url . $sep . 'display=swap';
        }, $html);
    }

    /** Preconnect to the CDN (when delivering) and to Google Fonts (when used). */
    private static function head_hints($html, $rewrite)
    {
        if (!RL6_Optimization_Policy::pref('preconnect','preconnect')) {
            return $html;
        }
        $links = '';
        if ($rewrite) {
            $status = RL6_Status::get();
            $cdn = isset($status['cdn_base']) ? (string) $status['cdn_base'] : '';
            $p = wp_parse_url($cdn);
            if (!empty($p['scheme']) && !empty($p['host']) && stripos($html, 'rel="preconnect" href="' . $p['scheme'] . '://' . $p['host']) === false) {
                $links .= '<link rel="preconnect" href="' . esc_attr($p['scheme'] . '://' . $p['host']) . '" crossorigin>';
            }
        }
        if (stripos($html, 'fonts.googleapis.com') !== false && stripos($html, 'href="https://fonts.gstatic.com"') === false) {
            $links .= '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>';
        }
        if ($links === '') {
            return $html;
        }
        $pos = stripos($html, '<body');
        if ($pos === false) {
            return $html;
        }
        return self::insert_in_head(substr($html, 0, $pos), $links) . substr($html, $pos);
    }

    /** Insert markup right after <head ...>, else before </head>. */
    private static function insert_in_head($head, $markup)
    {
        if (preg_match('~<head\b[^>]*>~i', $head, $m, PREG_OFFSET_CAPTURE)) {
            $at = $m[0][1] + strlen($m[0][0]);
            return substr($head, 0, $at) . $markup . substr($head, $at);
        }
        $pos = stripos($head, '</head>');
        return $pos === false ? $head : substr($head, 0, $pos) . $markup . substr($head, $pos);
    }
}
