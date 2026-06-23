<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Support;

defined('ABSPATH') || exit;

/**
 * JSON helpers with sane defaults for the unicode (RU/EN) content this plugin
 * stores and exchanges with LLM APIs.
 */
final class Json
{
    /**
     * Encode a value, preserving unicode and forward slashes. Returns '' on
     * failure rather than throwing.
     *
     * @param mixed $value
     */
    public static function encode($value): string
    {
        $json = wp_json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json === false ? '' : $json;
    }

    /**
     * Decode to an associative array, returning null on malformed input.
     *
     * @return array<int|string, mixed>|null
     */
    public static function decode(string $json): ?array
    {
        if (trim($json) === '') {
            return null;
        }

        $data = json_decode($json, true);

        return is_array($data) && json_last_error() === JSON_ERROR_NONE ? $data : null;
    }
}
