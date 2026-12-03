<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Background images inside CSS files (Elementor post CSS, theme CSS, ...).
 *
 * For each same-site stylesheet in the page:
 *   - read it once (cached by path + mtime) and find the upload images it uses
 *   - queue those images for upload
 *   - once any of them are on the CDN, write a copy of the CSS to
 *     uploads/rl6-css/ with those images pointing at the CDN and every other
 *     relative url()/@import made absolute, and swap the <link> to that copy
 * The original files are never changed. Any failure keeps the original link.
 */
final class RL6_Css
{
    const MAP = 'rl6_css_map';     // abs path => ['m' => mtime, 'r' => [rels]]
    const MAP_MAX = 300;
    const MAX_BYTES = 1048576;      // skip CSS files over 1 MB
    const DIR = 'rl6-css';

    public static function rewrite_links($html)
    {
        $site = wp_parse_url(home_url());
        $host = isset($site['host']) ? preg_replace('/^www\./i', '', strtolower($site['host'])) : '';
        if ($host === '') {
            return $html;
        }
        $map = get_option(self::MAP, []);
        $map = is_array($map) ? $map : [];
        $changed = false;
        $queue = [];

        $html = preg_replace_callback('~<link\b[^>]*>~i', function ($m) use ($host, &$map, &$changed, &$queue) {
            $tag = $m[0];
            if (!preg_match('~\srel\s*=\s*(["\']?)stylesheet\1~i', $tag) || preg_match('~\brl-skip\b~i', $tag)) {
                return $tag;
            }
            if (!preg_match('~\shref\s*=\s*(["\'])(.*?)\1~i', $tag, $hm)) {
                return $tag;
            }
            $href = html_entity_decode($hm[2]);
            $file = self::local_file($href, $host);
            if ($file === null) {
                return $tag;
            }
            $mtime = (int) @filemtime($file);
            $entry = isset($map[$file]) ? $map[$file] : null;
            if (!$entry || (int) $entry['m'] !== $mtime) {
                $css = self::read($file);
                if ($css === null) {
                    return $tag;
                }
                $entry = ['m' => $mtime, 'r' => self::rels_in_css($css, $href)];
                $map[$file] = $entry;
                $changed = true;
            }
            if (empty($entry['r'])) {
                return $tag;
            }
            $queue = array_merge($queue, $entry['r']);

            $on = [];
            foreach ($entry['r'] as $rel) {
                if (RL6_Frontend::cdn_url_for_rel($rel) !== null) {
                    $on[] = $rel;
                }
            }
            if (empty($on)) {
                return $tag;
            }
            sort($on);
            $copy = self::copy_url($file, $href, $mtime, $on);
            if ($copy === null) {
                return $tag;
            }
            return str_replace($hm[0], ' href=' . $hm[1] . esc_attr($copy) . $hm[1], $tag);
        }, $html);

        if ($changed) {
            if (count($map) > self::MAP_MAX) {
                $map = array_slice($map, -self::MAP_MAX, null, true);
            }
            update_option(self::MAP, $map, false);
        }
        if (!empty($queue) && RL6_Status::uploads_allowed()) {
            $is_home = function_exists('is_front_page') && (is_front_page() || is_home());
            RL6_Sync::enqueue(array_values(array_unique($queue)), $is_home ? RL6_Sync::PRIORITY_HOME : RL6_Sync::PRIORITY_PAGE);
        }
        return $html;
    }

    /** Absolute path of a same-site .css URL inside the WordPress folder, or null. */
    private static function local_file($href, $host)
    {
        if (strpos($href, '//') === 0) {
            $href = 'https:' . $href;
        }
        $p = wp_parse_url($href);
        if (!empty($p['host']) && preg_replace('/^www\./i', '', strtolower($p['host'])) !== $host) {
            return null;
        }
        $path = isset($p['path']) ? rawurldecode($p['path']) : '';
        if ($path === '' || strtolower(substr($path, -4)) !== '.css' || strpos($path, '..') !== false) {
            return null;
        }
        if (strpos($path, '/' . self::DIR . '/') !== false) {
            return null; // already one of our copies
        }
        $home_path = (string) wp_parse_url(home_url('/'), PHP_URL_PATH);
        $rel = ltrim(substr($path, strlen(rtrim($home_path, '/'))), '/');
        $file = rtrim(ABSPATH, '/') . '/' . $rel;
        $real = realpath($file);
        $root = realpath(ABSPATH);
        if ($real === false || $root === false || strpos($real, $root) !== 0 || !is_file($real)) {
            return null;
        }
        return $real;
    }

    private static function read($file)
    {
        $size = @filesize($file);
        if ($size === false || $size > self::MAX_BYTES) {
            return null;
        }
        $css = @file_get_contents($file);
        return $css === false ? null : $css;
    }

    /** Upload image rel paths referenced by url(...) in this CSS. */
    private static function rels_in_css($css, $css_url)
    {
        $out = [];
        if (!preg_match_all('~url\(\s*(["\']?)([^"\')]+)\1\s*\)~i', $css, $m)) {
            return [];
        }
        foreach ($m[2] as $u) {
            $abs = self::absolute($u, $css_url);
            if ($abs === null) {
                continue;
            }
            $rels = RL6_Frontend::find_upload_rels('"' . $abs . '"');
            foreach ($rels as $r) {
                $out[$r] = true;
            }
        }
        return array_keys($out);
    }

    /** Resolve a url() value against the stylesheet URL. Null for data:, #ids and empty. */
    private static function absolute($u, $base)
    {
        $u = trim($u);
        if ($u === '' || stripos($u, 'data:') === 0 || $u[0] === '#') {
            return null;
        }
        if (preg_match('~^https?://~i', $u)) {
            return $u;
        }
        if (strpos($u, '//') === 0) {
            return 'https:' . $u;
        }
        $b = wp_parse_url(strpos($base, '//') === 0 ? 'https:' . $base : $base);
        if (empty($b['host'])) {
            $b = wp_parse_url(home_url($base));
        }
        $origin = (isset($b['scheme']) ? $b['scheme'] : 'https') . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
        if ($u[0] === '/') {
            return $origin . $u;
        }
        $dir = isset($b['path']) ? preg_replace('~/[^/]*$~', '/', $b['path']) : '/';
        $parts = [];
        foreach (explode('/', $dir . $u) as $seg) {
            if ($seg === '..') {
                array_pop($parts);
            } elseif ($seg !== '.') {
                $parts[] = $seg;
            }
        }
        return $origin . implode('/', $parts);
    }

    /** URL of the rewritten copy, creating it if needed. Null on any failure. */
    private static function copy_url($file, $href, $mtime, array $on)
    {
        $uploads = wp_get_upload_dir();
        if (!empty($uploads['error'])) {
            return null;
        }
        $name = md5($file . '|' . $mtime . '|' . implode(',', $on) . '|' . RL6_Settings::did()) . '.css';
        $dir = trailingslashit($uploads['basedir']) . self::DIR;
        $path = $dir . '/' . $name;
        $url = trailingslashit($uploads['baseurl']) . self::DIR . '/' . $name;

        if (!is_file($path)) {
            $css = self::read($file);
            if ($css === null || (!is_dir($dir) && !wp_mkdir_p($dir))) {
                return null;
            }
            $out = self::rewrite_css($css, $href);
            $tmp = $path . '.' . wp_generate_password(6, false) . '.tmp';
            if (@file_put_contents($tmp, $out) === false || !@rename($tmp, $path)) {
                @unlink($tmp);
                return null;
            }
        }
        $q = (string) wp_parse_url($href, PHP_URL_QUERY);
        return $url . ($q !== '' ? '?' . $q : '');
    }

    /** CDN for uploaded images; every other relative reference made absolute. */
    private static function rewrite_css($css, $css_url)
    {
        $css = preg_replace_callback('~url\(\s*(["\']?)([^"\')]+)\1\s*\)~i', function ($m) use ($css_url) {
            $abs = self::absolute($m[2], $css_url);
            if ($abs === null) {
                return $m[0];
            }
            $rels = RL6_Frontend::find_upload_rels('"' . $abs . '"');
            if (!empty($rels)) {
                $cdn = RL6_Frontend::cdn_url_for_rel($rels[0]);
                if ($cdn !== null) {
                    return 'url(' . $m[1] . $cdn . $m[1] . ')';
                }
            }
            return 'url(' . $m[1] . $abs . $m[1] . ')';
        }, $css);
        // @import "x.css" (string form) also needs an absolute URL.
        return preg_replace_callback('~@import\s+(["\'])([^"\']+)\1~i', function ($m) use ($css_url) {
            $abs = self::absolute($m[2], $css_url);
            return $abs === null ? $m[0] : '@import ' . $m[1] . $abs . $m[1];
        }, $css);
    }

    /** Remove generated copies (called on deactivation / epoch bump). */
    public static function clear_copies()
    {
        $uploads = wp_get_upload_dir();
        $dir = trailingslashit($uploads['basedir']) . self::DIR;
        foreach ((array) glob($dir . '/*.css') as $f) {
            @unlink($f);
        }
        delete_option(self::MAP);
    }

    /** Remove generated copies for stylesheets which reference any supplied image. */
    public static function clear_for_rels(array $rels)
    {
        if (!$rels) {
            return;
        }
        $wanted = array_fill_keys($rels, true);
        $map = get_option(self::MAP, []);
        if (!is_array($map)) {
            return;
        }
        $uploads = wp_get_upload_dir();
        $dir = trailingslashit($uploads['basedir']) . self::DIR;
        $changed = false;
        foreach ($map as $file => $entry) {
            $entry_rels = isset($entry['r']) && is_array($entry['r']) ? $entry['r'] : [];
            if (!array_intersect_key(array_fill_keys($entry_rels, true), $wanted)) {
                continue;
            }
            $on = [];
            foreach ($entry_rels as $rel) {
                if (RL6_Frontend::cdn_url_for_rel($rel) !== null) {
                    $on[] = $rel;
                }
            }
            sort($on);
            if ($on) {
                $name = md5($file . '|' . (int) $entry['m'] . '|' . implode(',', $on) . '|' . RL6_Settings::did()) . '.css';
                @unlink($dir . '/' . $name);
            }
            unset($map[$file]);
            $changed = true;
        }
        if ($changed) {
            update_option(self::MAP, $map, false);
        }
    }
}
