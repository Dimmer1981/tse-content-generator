<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Support;

defined('ABSPATH') || exit;

/**
 * Multibyte-safe string helpers used across content generation and SEO logic.
 */
final class Strings
{
    /**
     * Truncate to $limit characters on a word boundary, appending an ellipsis.
     */
    public static function truncate(string $text, int $limit, string $suffix = '…'): string
    {
        $text = trim($text);
        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        $clipped = mb_substr($text, 0, $limit);
        $lastSpace = mb_strrpos($clipped, ' ');
        if ($lastSpace !== false && $lastSpace > 0) {
            $clipped = mb_substr($clipped, 0, $lastSpace);
        }

        return rtrim($clipped) . $suffix;
    }

    /**
     * Collapse all runs of whitespace (including non-breaking spaces) to a
     * single regular space and trim.
     */
    public static function normalizeWhitespace(string $text): string
    {
        $text = str_replace("\xC2\xA0", ' ', $text);
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Count words in a unicode string (used for content-length checks).
     */
    public static function wordCount(string $text): int
    {
        $text = self::normalizeWhitespace($text);
        if ($text === '') {
            return 0;
        }

        return count(preg_split('/\s+/u', $text) ?: []);
    }

    public static function containsCi(string $haystack, string $needle): bool
    {
        if ($needle === '') {
            return false;
        }

        return mb_stripos($haystack, $needle) !== false;
    }
}
