<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Tracks which pages visitors open and how many of their images are on the CDN.
 * Stored in option `rl6_pages`: path => ['n' => images found, 'h' => is homepage,
 * 'v' => views counted, 't' => last seen, 'r' => image rel paths].
 * Kept to the most recently seen pages so the option stays small.
 */
final class RL6_Pages
{
    const OPTION = 'rl6_pages';
    const MAX_PAGES = 200;
    const MAX_RELS = 150;
    const WRITE_EVERY = 300; // seconds between writes for the same page

    public static function record($path, array $rels, $is_home)
    {
        $path = substr((string) $path, 0, 300);
        if ($path === '') {
            return;
        }
        $pages = get_option(self::OPTION, []);
        $pages = is_array($pages) ? $pages : [];
        $now = time();
        $prev = isset($pages[$path]) ? $pages[$path] : null;

        // Avoid a database write on every view of a busy page.
        if ($prev && ($now - (int) $prev['t']) < self::WRITE_EVERY && (int) $prev['n'] === count($rels) && ($prev['r'] ?? []) === array_slice($rels, 0, self::MAX_RELS)) {
            return;
        }

        $pages[$path] = [
            'n' => count($rels),
            'h' => $is_home ? 1 : 0,
            'v' => ($prev ? (int) $prev['v'] : 0) + 1,
            't' => $now,
            'r' => array_slice($rels, 0, self::MAX_RELS),
        ];

        if (count($pages) > self::MAX_PAGES) {
            uasort($pages, function ($a, $b) {
                return (int) $b['t'] <=> (int) $a['t'];
            });
            $pages = array_slice($pages, 0, self::MAX_PAGES, true);
        }
        update_option(self::OPTION, $pages, false);
    }

    /**
     * Rows for the admin table: homepage first, then most viewed.
     * Each row: path, found, on_cdn, views, last_seen.
     */
    public static function rows($limit = 50)
    {
        $pages = get_option(self::OPTION, []);
        if (!is_array($pages) || empty($pages)) {
            return [];
        }
        $set = RL6_Sync::uploaded_set();
        $rows = [];
        foreach ($pages as $path => $p) {
            $rels = isset($p['r']) && is_array($p['r']) ? $p['r'] : [];
            $on = 0;
            foreach ($rels as $rel) {
                if (isset($set[$rel])) {
                    $on++;
                }
            }
            $rows[] = [
                'path' => (string) $path,
                'home' => !empty($p['h']),
                'found' => count($rels),
                'on' => $on,
                'views' => (int) $p['v'],
                'seen' => (int) $p['t'],
            ];
        }
        usort($rows, function ($a, $b) {
            return ($b['home'] <=> $a['home']) ?: ($b['views'] <=> $a['views']) ?: ($b['seen'] <=> $a['seen']);
        });
        return array_slice($rows, 0, $limit);
    }

	public static function rels($path)
	{
		$pages = get_option(self::OPTION, []);
		if (!is_array($pages) || empty($pages[$path]['r']) || !is_array($pages[$path]['r'])) { return []; }
		return array_values(array_filter(array_map('strval', $pages[$path]['r'])));
	}

	public static function cdn_paths(array $rels)
	{
		$base = wp_parse_url(wp_get_upload_dir()['baseurl'], PHP_URL_PATH);
		$base = is_string($base) ? trim($base, '/') : '';
		return array_map(function ($rel) use ($base) { return ($base !== '' ? $base . '/' : '') . ltrim($rel, '/'); }, $rels);
	}
}
