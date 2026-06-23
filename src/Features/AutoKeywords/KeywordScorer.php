<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Features\AutoKeywords;

defined('ABSPATH') || exit;

/**
 * Keyword scoring: difficulty heuristics, KGR calculation, ROI.
 */
final class KeywordScorer
{
    /**
     * Russian question words that indicate informational (lower competition) queries.
     */
    private const QUESTION_WORDS = ['как', 'что', 'почему', 'где', 'когда', 'какой', 'какая', 'какие', 'сколько', 'чем', 'зачем'];

    /**
     * Low-competition modifier phrases.
     */
    private const LOW_COMPETITION_MODIFIERS = [
        'для начинающих',
        'своими руками',
        'пошагов',
        'пошаговая',
        'инструкция',
        'обзор',
        'бесплатно',
        'простой',
        'лучший',
        'рейтинг',
        'отзывы',
        'недорого',
        'дешево',
        'сравнение',
    ];

    /**
     * Calculate all metrics for a keyword.
     *
     * @param string $text The keyword text
     * @param int|null $allintitleCount From SERP API
     * @param int|null $searchVolume From SERP API
     * @return array{word_count: int, difficulty_score: int, kgr_score: float|null, roi_score: float|null}
     */
    public function score(string $text, ?int $allintitleCount = null, ?int $searchVolume = null): array
    {
        $wordCount = $this->countWords($text);
        $difficulty = $this->calculateDifficulty($text, $wordCount);

        $kgrScore = null;
        if ($allintitleCount !== null && $searchVolume !== null && $searchVolume > 0) {
            $kgrScore = round($allintitleCount / $searchVolume, 3);

            // Adjust difficulty based on KGR
            if ($kgrScore < 0.25) {
                $difficulty -= 20;
            } elseif ($kgrScore > 0.5) {
                $difficulty += 10;
            }
        }

        $difficulty = max(0, min(100, $difficulty));

        // ROI = traffic potential / difficulty
        $volume = $searchVolume ?? 100; // Default assumed volume
        $roiScore = round($volume / max($difficulty, 1), 2);

        return [
            'word_count' => $wordCount,
            'difficulty_score' => $difficulty,
            'kgr_score' => $kgrScore,
            'roi_score' => $roiScore,
        ];
    }

    /**
     * Calculate difficulty score based on heuristics.
     */
    private function calculateDifficulty(string $text, int $wordCount): int
    {
        $score = 50; // Base score

        // Word count: longer queries = less competition
        if ($wordCount >= 5) {
            $score -= 20;
        } elseif ($wordCount >= 4) {
            $score -= 10;
        } elseif ($wordCount <= 2) {
            $score += 10;
        }

        // Question words indicate informational intent = lower competition
        $textLower = mb_strtolower($text, 'UTF-8');
        foreach (self::QUESTION_WORDS as $q) {
            if (mb_strpos($textLower, $q) !== false) {
                $score -= 10;
                break;
            }
        }

        // Low-competition modifiers
        foreach (self::LOW_COMPETITION_MODIFIERS as $mod) {
            if (mb_strpos($textLower, $mod) !== false) {
                $score -= 8;
                break;
            }
        }

        // Year in query (fresh content, less competition)
        if (preg_match('/202[5-9]/', $text)) {
            $score -= 5;
        }

        return max(0, min(100, $score));
    }

    /**
     * Count words in a text, supporting Cyrillic.
     */
    private function countWords(string $text): int
    {
        $text = trim($text);
        if ($text === '') {
            return 0;
        }

        $words = preg_split('/\s+/u', $text);
        return is_array($words) ? count($words) : 0;
    }
}
