<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Features\AutoKeywords;

defined('ABSPATH') || exit;

/**
 * Russian keyword lemmatizer with phpMorphy support and mb_strtolower fallback.
 */
final class Lemmatizer
{
    private static ?object $morphy = null;
    private static bool $morphyAvailable = false;
    private static bool $initialized = false;

    public static function init(): void
    {
        if (self::$initialized) {
            return;
        }
        self::$initialized = true;

        if (!class_exists('phpMorphy')) {
            self::$morphyAvailable = false;
            return;
        }

        try {
            $dictsDir = '';
            // Try standard composer paths
            $possiblePaths = [
                TSE_CG_PLUGIN_DIR . 'vendor/cijic/phpmorphy/libs/phpmorphy/dicts',
                TSE_CG_PLUGIN_DIR . 'vendor/phpmorphy/phpmorphy/dicts',
            ];

            foreach ($possiblePaths as $path) {
                if (is_dir($path)) {
                    $dictsDir = $path;
                    break;
                }
            }

            if ($dictsDir === '') {
                self::$morphyAvailable = false;
                return;
            }

            $opts = [
                'storage' => PHPMORPHY_STORAGE_FILE,
                'predict_by_suffix' => true,
                'predict_by_db' => true,
            ];

            self::$morphy = new \phpMorphy($dictsDir, 'ru_RU', $opts);
            self::$morphyAvailable = true;
        } catch (\Throwable $e) {
            self::$morphyAvailable = false;
            error_log('[AutoKeywords] phpMorphy init failed: ' . $e->getMessage());
        }
    }

    /**
     * Lemmatize text to normalized form.
     * Uses phpMorphy when available, falls back to mb_strtolower normalization.
     */
    public static function lemmatize(string $text): string
    {
        self::init();

        $text = mb_strtolower(trim($text), 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text);

        if (!self::$morphyAvailable || self::$morphy === null) {
            return $text;
        }

        $words = preg_split('/\s+/u', $text);
        if (!is_array($words)) {
            return $text;
        }

        $lemmas = [];
        foreach ($words as $word) {
            $word = trim($word);
            if ($word === '') {
                continue;
            }

            $upperWord = mb_strtoupper($word, 'UTF-8');
            try {
                $baseForms = self::$morphy->getBaseForm($upperWord);
                if (is_array($baseForms) && !empty($baseForms)) {
                    $lemmas[] = mb_strtolower($baseForms[0], 'UTF-8');
                } else {
                    $lemmas[] = $word;
                }
            } catch (\Throwable $e) {
                $lemmas[] = $word;
            }
        }

        return implode(' ', $lemmas);
    }

    /**
     * Simple normalization without lemmatization.
     */
    public static function normalize(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');
        return preg_replace('/\s+/u', ' ', $text);
    }
}
