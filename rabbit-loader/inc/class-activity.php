<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Activity log for the admin Overview tab.
 *
 * Option `rl6_activity`: newest first, capped at MAX entries. Each entry:
 *   't'  => type (see TYPES), 'w' => where (page path, file rel path or domain),
 *   'd'  => detail (count or reason code), 'ts' => time, 'x' => times repeated.
 * An event identical to one of the newest few is folded into it (moved to the top,
 * time updated, x incremented) so repeated cron results don't push everything else out.
 *
 * Option `rl6_fail_counts`: [[ts, n], ...] failed uploads per sync run, last 24 h only.
 * Kept apart from the log because the log keeps only a few failures per run.
 */
final class RL6_Activity
{
    const OPTION = 'rl6_activity';
    const FAIL_OPTION = 'rl6_fail_counts';
    const MAX = 50;
    const FOLD_WINDOW = 5;

    const TYPES = ['uploaded', 'upload_failed', 'sync_done', 'heartbeat_ok', 'heartbeat_failed', 'connected', 'disconnected', 'limit'];

    public static function add($type, $where = '', $detail = '')
    {
        if (!in_array($type, self::TYPES, true)) {
            return;
        }
        $where = substr((string) $where, 0, 300);
        $detail = substr((string) $detail, 0, 100);
        $log = self::all();

        $x = 1;
        foreach (array_slice($log, 0, self::FOLD_WINDOW, true) as $i => $e) {
            if ($e['t'] === $type && $e['w'] === $where && $e['d'] === $detail) {
                $x = (int) $e['x'] + 1;
                unset($log[$i]);
                break;
            }
        }

        array_unshift($log, ['t' => $type, 'w' => $where, 'd' => $detail, 'ts' => time(), 'x' => $x]);
        update_option(self::OPTION, array_slice(array_values($log), 0, self::MAX), false);
    }

    /** Newest first. */
    public static function recent($limit = 20)
    {
        return array_slice(self::all(), 0, $limit);
    }

    public static function record_failures($n)
    {
        $n = (int) $n;
        $rows = self::fail_rows();
        if ($n > 0) {
            $rows[] = [time(), $n];
        }
        update_option(self::FAIL_OPTION, $rows, false);
    }

    /** Failed uploads in the last 24 hours. */
    public static function failed_24h()
    {
        $total = 0;
        foreach (self::fail_rows() as $r) {
            $total += (int) $r[1];
        }
        return $total;
    }

    public static function clear()
    {
        delete_option(self::OPTION);
        delete_option(self::FAIL_OPTION);
    }

    private static function all()
    {
        $log = get_option(self::OPTION, []);
        if (!is_array($log)) {
            return [];
        }
        $out = [];
        foreach ($log as $e) {
            if (is_array($e) && isset($e['t'], $e['ts'])) {
                $out[] = [
                    't' => (string) $e['t'],
                    'w' => isset($e['w']) ? (string) $e['w'] : '',
                    'd' => isset($e['d']) ? (string) $e['d'] : '',
                    'ts' => (int) $e['ts'],
                    'x' => isset($e['x']) ? max(1, (int) $e['x']) : 1,
                ];
            }
        }
        return $out;
    }

    private static function fail_rows()
    {
        $rows = get_option(self::FAIL_OPTION, []);
        $rows = is_array($rows) ? $rows : [];
        $since = time() - DAY_IN_SECONDS;
        return array_values(array_filter($rows, function ($r) use ($since) {
            return is_array($r) && isset($r[0], $r[1]) && (int) $r[0] >= $since;
        }));
    }
}
