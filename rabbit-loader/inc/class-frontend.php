<?php

if (!defined('ABSPATH')) {
    exit;
}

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
        add_action('init', [__CLASS__, 'wp_extras']);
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
        if (RL6_Performance::bypass() || is_admin() || !RL6_Settings::pref('wpextras')) {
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

    public static function start()
    {
		if (!self::is_page_request() || is_404() || self::page_excluded(self::current_path()) || RL6_Status::paused()) {
            return;
        }
        ob_start(function ($html) {
            try {
                return self::process((string) $html);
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
        $rewrite = $connected && RL6_Settings::pref('cdn') && RL6_Status::delivery_allowed();

        // Queue the images this page shows (homepage highest) and track per-page progress.
        if ($connected) {
            try {
                $is_home = function_exists('is_front_page') && (is_front_page() || is_home());
                $rels = self::find_upload_rels($html);
				RL6_Sync::enqueue($rels, $is_home ? RL6_Sync::PRIORITY_HOME : RL6_Sync::PRIORITY_PAGE);
                RL6_Pages::record(self::current_path(), $rels, $is_home);
            } catch (\Throwable $e) {
                // never break the page
            }
        }

        if (RL6_Settings::pref('dims')) {
            $html = self::add_dimensions($html); // before rewrite: needs local paths
        }
        if ($rewrite && RL6_Settings::pref('cssbg')) {
            $html = RL6_Css::rewrite_links($html);
        }
        if ($rewrite) {
            $html = self::rewrite($html);
        }
        $html = self::images_priority_and_lazy($html, RL6_Settings::pref('lazy'), RL6_Settings::pref('preload'));
        if (RL6_Settings::pref('iframes')) {
            $html = self::lazy_iframes($html);
        }
        if (RL6_Settings::pref('fonts')) {
            $html = self::fonts($html);
        }
        $html = self::head_hints($html, $rewrite);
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
     * Hero image (first content image at least HERO_MIN_WIDTH wide, else the first image):
     * fetchpriority="high", never lazy, and preloaded in <head>. Other images: lazy + async decode.
     */
    private static function images_priority_and_lazy($html, $lazy, $preload)
    {
        $body_pos = stripos($html, '<body');
        if ($body_pos === false) {
            return $html;
        }
        $head = substr($html, 0, $body_pos);
        $body = substr($html, $body_pos);

        // Pick the hero.
        $hero_index = -1;
        $first_index = -1;
        if (preg_match_all('~<img\b[^>]*>~i', $body, $all)) {
            foreach ($all[0] as $i => $tag) {
                if (preg_match('~\sloading=(["\'])eager\1~i', $tag) && $hero_index < 0) {
                    $hero_index = $i; // the theme already marked it
                    break;
                }
                if ($first_index < 0) {
                    $first_index = $i;
                }
                if ($hero_index < 0 && preg_match('~\swidth\s*=\s*["\']?(\d+)~i', $tag, $wm) && (int) $wm[1] >= self::HERO_MIN_WIDTH) {
                    $hero_index = $i;
                }
            }
        }
        if ($hero_index < 0) {
            $hero_index = $first_index;
        }

        $i = -1;
        $hero_tag = null;
        $body = preg_replace_callback('~<img\b[^>]*>~i', function ($m) use (&$i, $hero_index, $lazy, &$hero_tag) {
            $i++;
            $tag = $m[0];
            if ($i === $hero_index) {
                $tag = preg_replace('~\sloading=(["\'])lazy\1~i', '', $tag);
                if (!preg_match('~\sfetchpriority=~i', $tag)) {
                    $tag = preg_replace('~^<img\b~i', '<img fetchpriority="high"', $tag);
                }
                $hero_tag = $tag;
                return $tag;
            }
            if (!$lazy || preg_match(self::SKIP_CLASS, $tag)) {
                return $tag;
            }
            if (!preg_match('~\sloading=~i', $tag)) {
                $tag = preg_replace('~^<img\b~i', '<img loading="lazy"', $tag);
            }
            if (!preg_match('~\sdecoding=~i', $tag)) {
                $tag = preg_replace('~^<img\b~i', '<img decoding="async"', $tag);
            }
            return $tag;
        }, $body);

        // Preload the hero in <head>.
        if ($preload && $hero_tag !== null && preg_match('~\ssrc\s*=\s*(["\'])(.*?)\1~i', $hero_tag, $sm) && strpos($sm[2], 'data:') !== 0) {
            $link = '<link rel="preload" as="image" fetchpriority="high" href="' . esc_attr(html_entity_decode($sm[2])) . '"';
            if (preg_match('~\ssrcset\s*=\s*(["\'])(.*?)\1~i', $hero_tag, $ss)) {
                $link .= ' imagesrcset="' . esc_attr(html_entity_decode($ss[2])) . '"';
                if (preg_match('~\ssizes\s*=\s*(["\'])(.*?)\1~i', $hero_tag, $sz)) {
                    $link .= ' imagesizes="' . esc_attr(html_entity_decode($sz[2])) . '"';
                }
            }
            $link .= '>';
            $head = self::insert_in_head($head, $link);
        }
        return $head . $body;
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
        if (!RL6_Settings::pref('preconnect')) {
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
