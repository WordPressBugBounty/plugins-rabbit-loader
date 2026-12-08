<?php
if (!defined('ABSPATH')) exit;

/** Optional, conservative local asset optimization. Original assets are untouched. */
final class RL6_Assets
{
    const MAX_BYTES = 1048576;
    const DIR = 'rl6-assets';

    /** Fix local upload URL scheme behind HTTPS proxies, not third-party origins. */
    public static function secure_upload_url($url)
    {
        if (!function_exists('home_url') || !function_exists('wp_parse_url')) return $url;
        $home=wp_parse_url(home_url('/')); $base=wp_parse_url($url);
        if (is_array($home) && ($home['scheme']??'')==='https' && is_array($base) && ($base['scheme']??'')==='http' && !empty($base['host']) && strcasecmp($base['host'],$home['host']??'')===0 && !isset($base['port']) && !isset($home['port']) && !isset($base['user']) && !isset($base['pass']) && !isset($base['query']) && !isset($base['fragment'])) return 'https://'.substr($url,7);
        return $url;
    }

    /** Normalize CSS whitespace only; preserve strings, comments and URL tokens.
     * Skip escapes and custom properties rather than risk changing token semantics. */
    public static function minify_css($css)
    {
        if (!is_string($css) || strlen($css) > self::MAX_BYTES || strpos($css, '\\') !== false || strpos($css, '--') !== false) return $css;
        $pattern = '~\G(?:/\*.*?\*/|"[^"\r\n]*"|\x27[^\x27\r\n]*\x27|url\([ \t\r\n\f]*(?:"[^"\r\n]*"|\x27[^\x27\r\n]*\x27|[^)"\x27\r\n]*)[ \t\r\n\f]*\)|[ \t\r\n\f]+|[^/"\x27 \t\r\n\f]+?|/(?!\*))~is';
        $out = ''; $pos = 0; $n = strlen($css);
        while ($pos < $n) {
            if (!preg_match($pattern, $css, $m, 0, $pos)) return $css;
            $token = $m[0];
            $out .= strspn($token, " \t\r\n\f") === strlen($token) ? ' ' : $token;
            $pos += strlen($token);
        }
        return trim($out, " \t\r\n\f");
    }

    /** Moving a stylesheet must not change the base of any relative reference.
     * Only accept stylesheets without imports/escapes or ambiguous image functions,
     * and with absolute HTTP(S) or data URLs. Otherwise keep the original. */
    public static function movable_css($css)
    {
        if (strpos($css, '\\') !== false || preg_match('~@(?:import|namespace|charset)\b|(?:image-set|image|src)\s*\(|sourceMappingURL~i', $css)) return false;
        preg_match_all('~\burl\s*\(~i', $css, $all);
        preg_match_all('~\burl\([ \t\r\n\f]*(?:"([^"\r\n]*)"|\x27([^\x27\r\n]*)\x27|([^\s)"\x27]+))[ \t\r\n\f]*\)~i', $css, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        if (count($all[0]) !== count($matches)) return false;
        foreach ($matches as $m) {
            $url = $m[1] ?? $m[2] ?? $m[3] ?? '';
            if (!preg_match('~^(?:https?://|data:)~i', $url)) return false;
        }
        return true;
    }

    private static function local_file($url, $extension = 'css')
    {
        $base = wp_parse_url(home_url('/'));
        $p = wp_parse_url($url);
        if (!is_array($p) || (isset($p['scheme']) && !in_array($p['scheme'], ['https','http'], true)) || empty($p['path']) || !empty($p['user']) || !empty($p['pass']) || isset($p['fragment'])) return null;
        if (isset($p['host']) && (strtolower($p['host']) !== strtolower($base['host'] ?? '') || ($p['port'] ?? null) !== ($base['port'] ?? null) || (isset($p['scheme']) && $p['scheme'] !== ($base['scheme'] ?? '')))) return null;
        $path = rawurldecode($p['path']);
        $prefix = rtrim($base['path'] ?? '/', '/') . '/';
        if (strpos($path, $prefix) !== 0 || strpos($path, '..') !== false || strpos($path, '\\') !== false || strpos($path, "\0") !== false || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== $extension) return null;
        $rel = substr($path, strlen($prefix));
        if (strpos($rel, self::DIR . '/') !== false) return null;
        $root = realpath(ABSPATH);
        $file = realpath(ABSPATH . $rel);
        if (!$root || !$file || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($file) || !is_readable($file)) return null;
        return $file;
    }

    private static function optimized_css_url($url)
    {
        $file = self::local_file($url);
        if (!$file || @filesize($file) > self::MAX_BYTES) return null;
        $css = @file_get_contents($file, false, null, 0, self::MAX_BYTES + 1);
        if (!is_string($css) || strlen($css) > self::MAX_BYTES || !self::movable_css($css)) return null;
        // With the central parser enabled, wait for matching immutable bytes.
        if (class_exists('RL6_Analysis') && RL6_Analysis::enabled()) return RL6_Analysis::asset_url('css', $css);
        $uploads = wp_get_upload_dir();
        if (!empty($uploads['error']) || empty($uploads['basedir']) || empty($uploads['baseurl'])) return null;
        $dir = trailingslashit($uploads['basedir']) . self::DIR;
        if (!is_dir($dir) && !wp_mkdir_p($dir)) return null;
        $name = hash('sha256', 'css-v1|' . $url . '|' . $css) . '.css';
        $dest = $dir . '/' . $name;
        if (!is_file($dest)) {
            $out = self::minify_css($css);
            if (strlen($out) >= strlen($css)) return null;
            // Bound disk usage. Keep old immutable files for cached HTML; stop creating new copies at the cap.
            if (count((array)glob($dir . '/*.css')) >= 200) return null;
            $tmp = @tempnam($dir, 'rl6-');
            if (!$tmp) return null;
            if (@file_put_contents($tmp, $out, LOCK_EX) !== strlen($out) || !@rename($tmp, $dest)) { @unlink($tmp); return null; }
            @chmod($dest, 0644);
        }
        return trailingslashit(self::secure_upload_url($uploads['baseurl'])) . self::DIR . '/' . $name;
    }

    public static function css_links($html)
    {
        if (!class_exists('WP_HTML_Tag_Processor')) return $html;
        $tags = new WP_HTML_Tag_Processor($html); $count = 0;
        while ($count < 20 && $tags->next_tag('LINK')) {
            $rel = $tags->get_attribute('rel'); $href = $tags->get_attribute('href');
            if (!is_string($rel) || strtolower(trim($rel)) !== 'stylesheet' || !is_string($href) || $tags->get_attribute('integrity') !== null || $tags->get_attribute('disabled') !== null || $tags->get_attribute('onload') !== null || $tags->get_attribute('data-no-optimize') !== null || strpos((string)$tags->get_attribute('class'), 'rl-skip') !== false) continue;
            ++$count;
            $url = self::optimized_css_url($href);
            if ($url !== null) $tags->set_attribute('href', $url);
        }
        return $tags->get_updated_html();
    }

    /** Minimal safe whitespace optimization; never rewrite JS token boundaries. */
    public static function minify_js($js)
    {
        if (!is_string($js) || strlen($js) > self::MAX_BYTES || preg_match('~sourceMappingURL|sourceURL|^\xEF\xBB\xBF|^#!~m', $js)) return $js;
        return trim($js, " \t\r\n");
    }
    private static function optimized_js_url($url)
    {
        $file = self::local_file($url, 'js');
        if (!$file || @filesize($file) > self::MAX_BYTES) return null;
        $js = @file_get_contents($file, false, null, 0, self::MAX_BYTES + 1);
        if (!is_string($js) || strlen($js) > self::MAX_BYTES || preg_match('~\b(?:import|export|currentScript|importScripts|Worker|SharedWorker|eval)\b|sourceMappingURL|sourceURL|document\s*\.\s*scripts|getElementsByTagName\s*\(\s*["\x27]script|querySelector(?:All)?\s*\(\s*["\x27]script~i', $js)) return null;
        return class_exists('RL6_Analysis') && RL6_Analysis::enabled() ? RL6_Analysis::asset_url('js', $js) : null;
    }
    public static function js_scripts($html)
    {
        if (!class_exists('WP_HTML_Tag_Processor')) return $html;
        if (!class_exists('RL6_Analysis') || !RL6_Analysis::enabled()) return $html;
        $tags = new WP_HTML_Tag_Processor($html); $count = 0;
        while ($count < 20 && $tags->next_tag('SCRIPT')) {
            $src = $tags->get_attribute('src'); $type = $tags->get_attribute('type');
            if (!is_string($src) || ($type !== null && !in_array(strtolower(trim((string)$type)), ['', 'text/javascript', 'application/javascript'], true))) continue;
            if ($tags->get_attribute('integrity') !== null || $tags->get_attribute('nonce') !== null || $tags->get_attribute('data-no-optimize') !== null || strpos((string)$tags->get_attribute('class'), 'rl-skip') !== false) continue;
            ++$count;
            $url = self::optimized_js_url($src);
            if ($url !== null && $url !== $src) { $tags->set_attribute('src', $url); if(class_exists('RL6_Optimization_Policy')) RL6_Optimization_Policy::observe('js_minify','markup_emitted',1); }
        }
        return $tags->get_updated_html();
    }

    public static function normalize_https($html)
    {
        if (!class_exists('WP_HTML_Tag_Processor') || strlen($html)>4*1024*1024 || stripos($html,'http://')===false) return $html;
        $base=wp_parse_url(home_url('/'));
        if (!is_array($base) || ($base['scheme']??'')!=='https' || !empty($base['port'])) return $html;
        $tags=new WP_HTML_Tag_Processor($html); $count=0;
        while ($count<150 && $tags->next_tag()) {
            $tag=strtoupper((string)$tags->get_tag()); $attr=null; $kind=null;
            if ($tag==='LINK' && strtolower((string)$tags->get_attribute('rel'))==='stylesheet') { $attr='href'; $kind='css'; }
            elseif ($tag==='SCRIPT') { $attr='src'; $kind='js'; }
            elseif ($tag==='IMG') { $attr='src'; }
            if ($attr===null || $tags->get_attribute('data-no-optimize')!==null || strpos((string)$tags->get_attribute('class'),'rl-skip')!==false) continue;
            $url=$tags->get_attribute($attr); if (!is_string($url) || stripos($url,'http://')!==0) continue;
            $p=wp_parse_url($url);
            if (!is_array($p)||strtolower($p['host']??'')!==strtolower($base['host']??'')||isset($p['user'])||isset($p['pass'])||isset($p['fragment'])||(!empty($p['port'])&&$p['port']!==80)) continue;
            $candidate='https://'.$p['host'].($p['path']??'').(isset($p['query'])?'?'.$p['query']:'');
            if ($kind===null) { $kind=strtolower(pathinfo($p['path']??'',PATHINFO_EXTENSION)); if (!in_array($kind,['jpg','jpeg','png','webp','avif','gif','svg','ico'],true)) continue; }
            ++$count;
            if (self::local_file($candidate,$kind)!==null) $tags->set_attribute($attr,$candidate);
        }
        return $tags->get_updated_html();
    }

    public static function inline_css_allowed($html)
    {
        // Changing inline CSS can invalidate CSP hashes supplied by WordPress or an edge.
        foreach (headers_list() as $header) if (preg_match('~^content-security-policy(?:-report-only)?:~i',$header)) return false;
        if (stripos($html,'content-security-policy')!==false) return false;
        return true;
    }

    /** Preload only explicitly approved same-origin WOFF2 URLs. Do not guess
     * critical fonts from arbitrary @font-face declarations. At most two. */
    public static function font_preloads($html)
    {
        if (!class_exists('WP_HTML_Tag_Processor') || substr_count(strtolower($html), '</head>') !== 1) return $html;
        $urls = apply_filters('rl6_critical_font_urls', [], $html);
        if (!is_array($urls)) return $html;
        $base = wp_parse_url(home_url('/')); $existing = [];
        $tags = new WP_HTML_Tag_Processor($html);
        while ($tags->next_tag('LINK')) {
            if (strtolower((string)$tags->get_attribute('rel')) === 'preload' && strtolower((string)$tags->get_attribute('as')) === 'font') $existing[(string)$tags->get_attribute('href')] = true;
        }
        $markup = ''; $count = 0;
        foreach (array_unique(array_filter($urls, 'is_string')) as $url) {
            $p = wp_parse_url($url);
            if (!is_array($p) || empty($p['host']) || empty($p['scheme']) || !in_array($p['scheme'], ['https','http'], true) || $p['scheme'] !== ($base['scheme'] ?? '') || strtolower($p['host']) !== strtolower($base['host'] ?? '') || ($p['port'] ?? null) !== ($base['port'] ?? null) || isset($p['user']) || isset($p['pass']) || isset($p['fragment']) || strtolower(substr($p['path'] ?? '', -6)) !== '.woff2' || isset($existing[$url])) continue;
            $markup .= '<link rel="preload" as="font" type="font/woff2" href="' . esc_attr($url) . '" crossorigin>';
            if (++$count >= 2) break;
        }
        $at = stripos($html, '</head>');
        return substr($html, 0, $at) . $markup . substr($html, $at);
    }
}
