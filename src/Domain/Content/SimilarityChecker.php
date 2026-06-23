<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Content;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Infra\Logger;
use wpdb;

final class SimilarityChecker
{
    private wpdb $db;
    private Logger $logger;

    public function __construct(wpdb $db, Logger $logger)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * @return array{score:int, is_safe:bool, match_id:int|null}
     */
    public function checkInternalSimilarity(string $text, int $threshold = 85): array
    {
        $threshold = max(0, min(100, $threshold));

        $clean = $this->normalizeText($text);
        if ($clean === '') {
            return [
                'score' => 0,
                'is_safe' => true,
                'match_id' => null,
            ];
        }

        $candidateFp = $this->fingerprint32($clean);

        // Last 500 posts; include only content
        $sql = "
            SELECT ID, post_content
            FROM {$this->db->posts}
            WHERE post_type = 'post'
              AND post_status IN ('publish','future','draft','pending')
              AND post_content <> ''
            ORDER BY ID DESC
            LIMIT 500
        ";

        /** @var array<int, object{ID:string|int, post_content:string}> $rows */
        $rows = $this->db->get_results($sql);

        $bestScore = 0;
        $bestId = null;

        foreach ($rows as $row) {
            $otherClean = $this->normalizeText((string) $row->post_content);
            if ($otherClean === '') {
                continue;
            }

            $otherFp = $this->fingerprint32($otherClean);
            $score = $this->similarityScoreByHamming32($candidateFp, $otherFp);

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestId = (int) $row->ID;
            }

            // Early exit if already above threshold and can't be "un-found"
            if ($bestScore >= $threshold) {
                break;
            }
        }

        $isSafe = ($bestScore < $threshold);

        return [
            'score' => $bestScore,
            'is_safe' => $isSafe,
            'match_id' => $isSafe ? null : $bestId,
        ];
    }

    private function normalizeText(string $html): string
    {
        // wp_strip_all_tags is ideal, but keep it robust if called outside WP context.
        if (function_exists('wp_strip_all_tags')) {
            $text = wp_strip_all_tags($html, true);
        } else {
            $text = strip_tags($html);
        }

        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if (function_exists('mb_strtolower')) {
            $text = mb_strtolower($text, 'UTF-8');
        } else {
            $text = strtolower($text);
        }

        // Remove non-letter/digit (keep spaces), collapse whitespace.
        $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? '';
        $text = preg_replace('/\s+/u', ' ', $text) ?? '';
        $text = trim($text);

        return $text;
    }

    /**
     * 32-bit SimHash-like fingerprint built from 5-word shingles.
     */
    private function fingerprint32(string $text): int
    {
        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($words) || count($words) === 0) {
            return 0;
        }

        $shingleSize = 5;
        $vectors = array_fill(0, 32, 0);

        $count = count($words);
        if ($count < $shingleSize) {
            // Fallback: use the whole text as a single token.
            $h = $this->hash32($text);
            for ($i = 0; $i < 32; $i++) {
                $bit = ($h >> $i) & 1;
                $vectors[$i] += ($bit === 1) ? 1 : -1;
            }
        } else {
            for ($i = 0; $i <= $count - $shingleSize; $i++) {
                $shingle = implode(' ', array_slice($words, $i, $shingleSize));
                $h = $this->hash32($shingle);

                for ($b = 0; $b < 32; $b++) {
                    $bit = ($h >> $b) & 1;
                    $vectors[$b] += ($bit === 1) ? 1 : -1;
                }
            }
        }

        $fp = 0;
        for ($b = 0; $b < 32; $b++) {
            if ($vectors[$b] >= 0) {
                $fp |= (1 << $b);
            }
        }

        // Ensure int
        return (int) $fp;
    }

    private function hash32(string $value): int
    {
        // crc32 returns unsigned int as string on some builds; normalize to int.
        $h = crc32($value);
        if (!is_int($h)) {
            $h = (int) $h;
        }
        // Keep as 32-bit.
        return $h & 0xFFFFFFFF;
    }

    private function similarityScoreByHamming32(int $fpA, int $fpB): int
    {
        $xor = ($fpA ^ $fpB) & 0xFFFFFFFF;
        $dist = $this->popcount32($xor);

        // similarity in [0..1]
        $sim = 1.0 - ($dist / 32.0);
        $score = (int) round($sim * 100.0);

        return max(0, min(100, $score));
    }

    private function popcount32(int $x): int
    {
        $x = $x & 0xFFFFFFFF;

        // Brian Kernighan popcount
        $count = 0;
        while ($x !== 0) {
            $x = $x & ($x - 1);
            $count++;
        }
        return $count;
    }
}
