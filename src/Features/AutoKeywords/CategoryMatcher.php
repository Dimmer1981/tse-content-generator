<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Features\AutoKeywords;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Infra\Mistral\MistralClient;
use TSE\ContentGenerator\Infra\Logger;

/**
 * AI-powered category matcher using Mistral for keyword-to-category assignment.
 */
final class CategoryMatcher
{
    private MistralClient $mistral;
    private Logger $logger;

    /** @var array<int, array{id: int, name: string}>|null Cached categories */
    private ?array $categoriesCache = null;

    public function __construct(?MistralClient $mistral = null, ?Logger $logger = null)
    {
        $this->mistral = $mistral ?? new MistralClient();
        $this->logger = $logger ?? new Logger();
    }

    /**
     * Match a keyword to the most appropriate WordPress category.
     *
     * @param string $keywordText The keyword text
     * @param int|null $seedCategoryId Category of the seed keyword (if known)
     * @return int|null Category term_id or null
     */
    public function match(string $keywordText, ?int $seedCategoryId = null): ?int
    {
        // If seed category is known and keyword is closely related, use it
        if ($seedCategoryId !== null && $seedCategoryId > 0) {
            return $seedCategoryId;
        }

        $categories = $this->getCategories();
        if (empty($categories)) {
            return null;
        }

        // Try simple text matching first
        $matched = $this->simpleMatch($keywordText, $categories);
        if ($matched !== null) {
            return $matched;
        }

        // Fall back to AI matching
        return $this->aiMatch($keywordText, $categories);
    }

    /**
     * Simple keyword-in-category-name matching.
     */
    private function simpleMatch(string $keywordText, array $categories): ?int
    {
        $keywordLower = mb_strtolower($keywordText, 'UTF-8');

        foreach ($categories as $cat) {
            $catNameLower = mb_strtolower($cat['name'], 'UTF-8');
            // Check if category name appears in keyword or vice versa
            if (mb_strpos($keywordLower, $catNameLower) !== false
                || mb_strpos($catNameLower, $keywordLower) !== false) {
                return $cat['id'];
            }
        }

        // Check for word overlap
        $keywordWords = preg_split('/\s+/u', $keywordLower);
        $bestMatch = null;
        $bestOverlap = 0;

        foreach ($categories as $cat) {
            $catWords = preg_split('/\s+/u', mb_strtolower($cat['name'], 'UTF-8'));
            $overlap = count(array_intersect($keywordWords, $catWords));
            if ($overlap > $bestOverlap) {
                $bestOverlap = $overlap;
                $bestMatch = $cat['id'];
            }
        }

        return $bestOverlap > 0 ? $bestMatch : null;
    }

    /**
     * AI-based category matching via Mistral.
     */
    private function aiMatch(string $keywordText, array $categories): ?int
    {
        $categoriesJson = wp_json_encode(
            array_map(fn($c) => ['id' => $c['id'], 'name' => $c['name']], $categories),
            JSON_UNESCAPED_UNICODE
        );

        $messages = [
            [
                'role' => 'system',
                'content' => 'You are a category classifier. Given a keyword and a list of categories, return ONLY the category id number that best matches. Respond with a JSON object: {"category_id": N}',
            ],
            [
                'role' => 'user',
                'content' => sprintf(
                    "Категории: %s\n\nКлючевое слово: '%s'\n\nОпредели ОДНУ наиболее подходящую category_id.",
                    $categoriesJson,
                    $keywordText
                ),
            ],
        ];

        $response = $this->mistral->chat($messages, 50, 0.1);

        if (!$response['ok']) {
            $this->logger->warning('auto_keywords', 'AI_CATEGORY_FAILED', 'AI category matching failed', [
                'keyword' => $keywordText,
                'error' => $response['error'] ?? 'Unknown',
            ]);
            return null;
        }

        $content = $response['body']['choices'][0]['message']['content'] ?? '';
        $content = preg_replace('/^```json\s*|```$/s', '', trim($content));
        $decoded = json_decode($content, true);

        if (is_array($decoded) && isset($decoded['category_id'])) {
            $catId = (int) $decoded['category_id'];
            // Validate that returned ID is in our categories list
            foreach ($categories as $cat) {
                if ($cat['id'] === $catId) {
                    return $catId;
                }
            }
        }

        // Try to extract just a number
        if (preg_match('/(\d+)/', $content, $matches)) {
            $catId = (int) $matches[1];
            foreach ($categories as $cat) {
                if ($cat['id'] === $catId) {
                    return $catId;
                }
            }
        }

        return null;
    }

    /**
     * Get WordPress categories list.
     *
     * @return array<int, array{id: int, name: string}>
     */
    private function getCategories(): array
    {
        if ($this->categoriesCache !== null) {
            return $this->categoriesCache;
        }

        $defaultCatId = (int) get_option('default_category', 0);

        $terms = get_terms([
            'taxonomy' => 'category',
            'hide_empty' => false,
            'exclude' => $defaultCatId > 0 ? [$defaultCatId] : [],
            'orderby' => 'name',
            'order' => 'ASC',
        ]);

        if (is_wp_error($terms) || !is_array($terms)) {
            return [];
        }

        $this->categoriesCache = [];
        foreach ($terms as $term) {
            $this->categoriesCache[] = [
                'id' => (int) $term->term_id,
                'name' => $term->name,
            ];
        }

        return $this->categoriesCache;
    }
}
