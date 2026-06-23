<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Features\AutoKeywords;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Infra\Logger;

/**
 * Alphabet Soup keyword expansion technique.
 * Appends each letter of the Russian alphabet to the seed query and fetches suggestions.
 */
final class AlphabetSoupGenerator
{
    private const RUSSIAN_ALPHABET = 'абвгдежзийклмнопрстуфхцчшщэюя';
    private const DELAY_BETWEEN_REQUESTS_US = 300000; // 300ms
    private const MAX_VARIANTS_PER_SEED = 200;

    private SuggestApiClient $suggestClient;
    private Logger $logger;

    public function __construct(SuggestApiClient $suggestClient, ?Logger $logger = null)
    {
        $this->suggestClient = $suggestClient;
        $this->logger = $logger ?? new Logger();
    }

    /**
     * Generate keyword variants from a seed using Alphabet Soup technique.
     *
     * @param string $seed The seed keyword
     * @param string $source 'google', 'yandex', or 'both'
     * @return array<int, array{text: string, source: string}> List of keyword variants with source info
     */
    public function generate(string $seed, string $source = 'both'): array
    {
        $seed = trim($seed);
        if ($seed === '') {
            return [];
        }

        $variants = [];
        $seenNorm = [];
        $sources = $this->resolveSources($source);
        $letters = mb_str_split(self::RUSSIAN_ALPHABET, 1, 'UTF-8');

        foreach ($sources as $src) {
            // First: direct suggestions without letter appending
            $directSuggestions = $this->suggestClient->getSuggestions($seed, $src);
            foreach ($directSuggestions as $suggestion) {
                $norm = Lemmatizer::normalize($suggestion);
                if (!isset($seenNorm[$norm]) && count($variants) < self::MAX_VARIANTS_PER_SEED) {
                    $seenNorm[$norm] = true;
                    $variants[] = [
                        'text' => $suggestion,
                        'source' => $src,
                    ];
                }
            }

            // Then: alphabet soup - seed + each letter
            foreach ($letters as $letter) {
                if (count($variants) >= self::MAX_VARIANTS_PER_SEED) {
                    break;
                }

                $query = $seed . ' ' . $letter;
                $suggestions = $this->suggestClient->getSuggestions($query, $src);

                foreach ($suggestions as $suggestion) {
                    $norm = Lemmatizer::normalize($suggestion);
                    if (!isset($seenNorm[$norm]) && count($variants) < self::MAX_VARIANTS_PER_SEED) {
                        $seenNorm[$norm] = true;
                        $variants[] = [
                            'text' => $suggestion,
                            'source' => $src,
                        ];
                    }
                }

                usleep(self::DELAY_BETWEEN_REQUESTS_US);
            }
        }

        $this->logger->info('auto_keywords', 'ALPHABET_SOUP_DONE', 'Alphabet soup generation completed', [
            'seed' => $seed,
            'source' => $source,
            'variants_count' => count($variants),
        ]);

        return $variants;
    }

    /**
     * @return array<int, string>
     */
    private function resolveSources(string $source): array
    {
        if ($source === 'both') {
            return ['google', 'yandex'];
        }
        return [$source];
    }
}
