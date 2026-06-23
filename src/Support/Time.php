<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Support;

defined('ABSPATH') || exit;

/**
 * Time helpers that respect the site timezone and MySQL datetime format used by
 * the tasks, keywords and logs tables.
 */
final class Time
{
    public const MYSQL_FORMAT = 'Y-m-d H:i:s';

    /**
     * Current site-local time as a MySQL datetime string.
     */
    public static function nowMysql(): string
    {
        return current_time('mysql');
    }

    /**
     * Current UTC time as a MySQL datetime string.
     */
    public static function nowGmt(): string
    {
        return current_time('mysql', true);
    }

    /**
     * Convert a MySQL datetime string to a Unix timestamp (treats the value as
     * site-local time).
     */
    public static function toTimestamp(string $mysql): int
    {
        $ts = strtotime($mysql);
        return $ts === false ? 0 : $ts;
    }

    /**
     * Whether $mysql datetime is older than $seconds ago.
     */
    public static function isOlderThan(string $mysql, int $seconds): bool
    {
        $ts = self::toTimestamp($mysql);
        return $ts > 0 && (time() - $ts) > $seconds;
    }

    /**
     * Human-readable "x minutes ago" relative to now.
     */
    public static function humanDiff(string $mysql): string
    {
        $ts = self::toTimestamp($mysql);
        if ($ts === 0) {
            return '';
        }

        return human_time_diff($ts, time());
    }
}
