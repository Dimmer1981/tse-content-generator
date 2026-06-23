<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Support;

defined('ABSPATH') || exit;

/**
 * Small array helpers for working with API responses and task payloads.
 */
final class Arrays
{
    /**
     * Read a nested value using "dot" notation, returning $default if any
     * segment is missing.
     *
     * @param array<string, mixed> $array
     * @param mixed                $default
     * @return mixed
     */
    public static function get(array $array, string $path, $default = null)
    {
        $segment = $array;
        foreach (explode('.', $path) as $key) {
            if (!is_array($segment) || !array_key_exists($key, $segment)) {
                return $default;
            }
            $segment = $segment[$key];
        }

        return $segment;
    }

    /**
     * Extract a single column from a list of rows.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, mixed>
     */
    public static function pluck(array $rows, string $key): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (is_array($row) && array_key_exists($key, $row)) {
                $out[] = $row[$key];
            }
        }

        return $out;
    }

    /**
     * @param array<int|string, mixed> $array
     * @param mixed                    $default
     * @return mixed
     */
    public static function first(array $array, $default = null)
    {
        foreach ($array as $value) {
            return $value;
        }

        return $default;
    }

    /**
     * Whether the array is associative (has at least one non-sequential key).
     *
     * @param array<int|string, mixed> $array
     */
    public static function isAssoc(array $array): bool
    {
        if ($array === []) {
            return false;
        }

        return array_keys($array) !== range(0, count($array) - 1);
    }
}
