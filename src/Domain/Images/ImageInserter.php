<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Images;

defined('ABSPATH') || exit;

/**
 * Inserts generated images into post content with proper HTML structure.
 * SEO 2026 Best Practices:
 * - Formula: InlineImages = clamp(round(chars / 2800), 0, 8), but ≤ eligible H2 count
 * - Maximum 1 image per H2 section
 * - Place after 1st paragraph under H2, not immediately after heading
 * - Minimum 2000 characters distance between images
 * - Exclude intro/FAQ/conclusion H2s from image placement
 */
final class ImageInserter
{
    /**
     * Alignment patterns for inline images.
     * Pattern: 1st → center full, 2nd → right medium, 3rd → left medium, 4th → right medium, then cycle
     */
    private const ALIGNMENTS = ['alignnone', 'alignright', 'alignleft', 'alignright', 'alignleft', 'alignright', 'alignleft', 'alignright'];
    private const SIZES = ['full', 'medium', 'medium', 'medium', 'medium', 'medium', 'medium', 'medium'];

    /**
     * Minimum character distance between images (SEO 2026).
     */
    private const MIN_CHAR_DISTANCE = 2000;

    /**
     * Characters per image ratio (SEO 2026).
     */
    private const CHARS_PER_IMAGE = 2800;

    /**
     * Maximum inline images.
     */
    private const MAX_IMAGES = 3;

    /**
     * H2 patterns to exclude from image placement (intro/FAQ/conclusion).
     * Case-insensitive regex patterns.
     */
    private const EXCLUDED_H2_PATTERNS = [
        // Introduction patterns (RU/EN)
        '/^(введение|вступление|intro|introduction|обзор|overview|о чём|what is|что такое)/ui',
        // FAQ patterns (RU/EN)
        '/^(faq|чаво|вопросы|часто задаваемые|frequently asked|questions|ответы на вопросы)/ui',
        // Conclusion patterns (RU/EN)
        '/^(заключение|выводы|итоги|резюме|conclusion|summary|final|в заключение|подведём итоги)/ui',
        // Table of contents
        '/^(содержание|оглавление|table of contents|contents)/ui',
    ];

    /**
     * Get inline image count from manual setting, capped by eligible H2 count.
     *
     * @param string $content HTML content
     * @return int Number of images to insert
     */
    public function calculateOptimalImageCount(string $content): int
    {
        // Manual setting (1-3), default 2
        $manual = (int) get_option('tse_inline_image_count', 2);
        $clamped = max(1, min(self::MAX_IMAGES, $manual));

        // Get eligible H2 count (excluding intro/FAQ/conclusion)
        $eligibleH2Count = count($this->extractEligibleH2Positions($content));

        // Cannot exceed eligible H2 count
        return min($clamped, $eligibleH2Count);
    }

    /**
     * Extract eligible H2 heading texts from content (excluding intro/FAQ/conclusion).
     *
     * @param string $content HTML content
     * @param int $maxCount Maximum number of H2s to extract (0 = unlimited)
     * @return array<int, string> Array of eligible H2 texts
     */
    public function extractEligibleH2Texts(string $content, int $maxCount = 0): array
    {
        $positions = $this->extractEligibleH2Positions($content);

        $texts = array_map(fn($pos) => $pos['text'], $positions);

        if ($maxCount > 0) {
            $texts = array_slice($texts, 0, $maxCount);
        }

        return $texts;
    }

    /**
     * Extract eligible H2 headings with 1-2 following paragraphs as context.
     * Used for LLM-based inline image prompt generation.
     *
     * @param string $content HTML content
     * @param int $maxCount Maximum number of H2s to extract (0 = unlimited)
     * @return array<int, array{text: string, context: string}> H2 texts with context paragraphs
     */
    public function extractH2WithContext(string $content, int $maxCount = 0): array
    {
        $positions = $this->extractEligibleH2Positions($content);
        $contentLength = strlen($content);
        $results = [];

        foreach ($positions as $index => $h2) {
            $searchStart = $h2['end'];

            // Limit search to next H2 or end of content
            $searchEnd = $contentLength;
            if (isset($positions[$index + 1])) {
                $searchEnd = $positions[$index + 1]['start'];
            }

            $sectionContent = substr($content, $searchStart, $searchEnd - $searchStart);

            // Extract first 1-2 <p> paragraphs from this section
            preg_match_all('#<p[^>]*>(.*?)</p>#is', $sectionContent, $pMatches);

            $contextParts = [];
            $pCount = min(2, count($pMatches[1]));
            for ($i = 0; $i < $pCount; $i++) {
                $text = trim(strip_tags($pMatches[1][$i]));
                if (!empty($text)) {
                    $contextParts[] = $text;
                }
            }

            $results[] = [
                'text'    => $h2['text'],
                'context' => implode(' ', $contextParts),
            ];
        }

        if ($maxCount > 0) {
            $results = array_slice($results, 0, $maxCount);
        }

        return $results;
    }

    /**
     * Extract H2 heading texts from content (legacy method, includes all H2s).
     *
     * @param string $content HTML content
     * @param int $maxCount Maximum number of H2s to extract
     * @return array<int, string> Array of H2 texts
     */
    public function extractH2Texts(string $content, int $maxCount = 4): array
    {
        preg_match_all('/<h2[^>]*>(.*?)<\/h2>/is', $content, $matches);

        $h2Texts = [];
        foreach ($matches[1] as $h2) {
            $text = trim(strip_tags($h2));
            if (!empty($text)) {
                $h2Texts[] = $text;
            }
        }

        return array_slice($h2Texts, 0, $maxCount);
    }

    /**
     * Insert images into content after first paragraph of eligible H2 sections.
     * SEO 2026: Place after 1st paragraph, maintain ≥2000 char distance.
     *
     * @param string $content The HTML content
     * @param array<int, array{attachment_id: int, prompt: string}> $images Array of image data
     * @param int $postId Post ID for metadata
     * @return string Content with images inserted
     */
    public function insertImages(string $content, array $images, int $postId = 0): string
    {
        if (empty($images)) {
            return $content;
        }

        // Get eligible H2 positions (excluding intro/FAQ/conclusion)
        $eligiblePositions = $this->extractEligibleH2Positions($content);

        if (empty($eligiblePositions)) {
            return $content;
        }

        // Find insertion points (after 1st paragraph under each eligible H2)
        $insertionPoints = $this->findInsertionPoints($content, $eligiblePositions);

        if (empty($insertionPoints)) {
            return $content;
        }

        // Filter insertion points by minimum distance requirement
        $validPoints = $this->filterByDistance($insertionPoints, self::MIN_CHAR_DISTANCE);

        // Insert images at valid points
        $offset = 0;
        $imageIndex = 0;

        foreach ($validPoints as $point) {
            if (!isset($images[$imageIndex])) {
                break;
            }

            $html = $this->renderImage($images[$imageIndex], $imageIndex, $postId);
            if (empty($html)) {
                $imageIndex++;
                continue;
            }

            $position = $point['position'] + $offset;
            $content = substr_replace($content, "\n\n" . $html . "\n\n", $position, 0);
            $offset += strlen($html) + 4; // 4 = 2 newlines before + 2 after

            $imageIndex++;
        }

        return $content;
    }

    /**
     * Extract eligible H2 positions (excluding intro/FAQ/conclusion patterns).
     *
     * @param string $content HTML content
     * @return array<int, array{text: string, start: int, end: int}> H2 positions
     */
    private function extractEligibleH2Positions(string $content): array
    {
        preg_match_all('/<h2[^>]*>(.*?)<\/h2>/is', $content, $matches, PREG_OFFSET_CAPTURE);

        $positions = [];

        foreach ($matches[0] as $index => $match) {
            $fullMatch = $match[0];
            $startPos = $match[1];
            $endPos = $startPos + strlen($fullMatch);
            $text = trim(strip_tags($matches[1][$index][0]));

            if (empty($text)) {
                continue;
            }

            // Check if H2 matches excluded patterns
            if ($this->isExcludedH2($text)) {
                continue;
            }

            $positions[] = [
                'text'  => $text,
                'start' => $startPos,
                'end'   => $endPos,
            ];
        }

        return $positions;
    }

    /**
     * Check if H2 text matches excluded patterns (intro/FAQ/conclusion).
     *
     * @param string $text H2 text
     * @return bool True if should be excluded
     */
    private function isExcludedH2(string $text): bool
    {
        foreach (self::EXCLUDED_H2_PATTERNS as $pattern) {
            if (preg_match($pattern, $text)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Find insertion points after first paragraph under each eligible H2.
     *
     * @param string $content HTML content
     * @param array<int, array{text: string, start: int, end: int}> $h2Positions Eligible H2 positions
     * @return array<int, array{position: int, h2_index: int, char_position: int}> Insertion points
     */
    private function findInsertionPoints(string $content, array $h2Positions): array
    {
        $points = [];
        $contentLength = strlen($content);

        foreach ($h2Positions as $index => $h2) {
            $searchStart = $h2['end'];

            // Find next H2 or end of content to limit search
            $searchEnd = $contentLength;
            if (isset($h2Positions[$index + 1])) {
                $searchEnd = $h2Positions[$index + 1]['start'];
            }

            $sectionContent = substr($content, $searchStart, $searchEnd - $searchStart);

            // Find first </p> tag in this section
            $pClosePos = stripos($sectionContent, '</p>');

            if ($pClosePos !== false) {
                // Insertion point is after </p>
                $insertPos = $searchStart + $pClosePos + 4; // 4 = strlen('</p>')

                // Table proximity check: skip if <table within 300 bytes after, or </table> within 300 bytes before
                $afterChunk = substr($content, $insertPos, 300);
                $beforeChunk = substr($content, max(0, $insertPos - 300), min(300, $insertPos));

                if (stripos($afterChunk, '<table') !== false || stripos($beforeChunk, '</table>') !== false) {
                    continue;
                }

                // Calculate character position in plain text (for distance check)
                $textBefore = strip_tags(substr($content, 0, $insertPos));
                $charPosition = mb_strlen($textBefore, 'UTF-8');

                $points[] = [
                    'position'      => $insertPos,
                    'h2_index'      => $index,
                    'char_position' => $charPosition,
                ];
            }
        }

        return $points;
    }

    /**
     * Filter insertion points to maintain minimum character distance.
     *
     * @param array<int, array{position: int, h2_index: int, char_position: int}> $points Insertion points
     * @param int $minDistance Minimum character distance
     * @return array<int, array{position: int, h2_index: int, char_position: int}> Filtered points
     */
    private function filterByDistance(array $points, int $minDistance): array
    {
        if (empty($points)) {
            return [];
        }

        $filtered = [];
        $lastCharPos = -$minDistance; // Allow first image at any position

        foreach ($points as $point) {
            $distance = $point['char_position'] - $lastCharPos;

            if ($distance >= $minDistance) {
                $filtered[] = $point;
                $lastCharPos = $point['char_position'];
            }
        }

        return $filtered;
    }

    /**
     * Render a single image with figure/figcaption markup.
     *
     * Supports structured SEO metadata from LLM:
     * - $image['alt'] for img alt attribute (fallback: $image['prompt'])
     * - $image['caption'] for figcaption text (fallback: $image['prompt'])
     * - $image['title'] for img title attribute (fallback: post title)
     *
     * @param array{attachment_id: int, prompt: string, alt?: string, caption?: string, title?: string} $image Image data
     * @param int $index Position index (0-based)
     * @param int $postId Post ID for title
     * @return string HTML figure element
     */
    private function renderImage(array $image, int $index, int $postId): string
    {
        $attachmentId = (int) ($image['attachment_id'] ?? 0);
        $altText = (string) ($image['alt'] ?? $image['prompt'] ?? '');
        $captionText = (string) ($image['caption'] ?? $image['prompt'] ?? '');
        $titleText = (string) ($image['title'] ?? '');

        if ($attachmentId <= 0) {
            return '';
        }

        // Get alignment and size based on position (cycle through patterns)
        $align = self::ALIGNMENTS[$index % count(self::ALIGNMENTS)] ?? 'alignright';
        $size = self::SIZES[$index % count(self::SIZES)] ?? 'medium';

        // Get image data
        $imgData = wp_get_attachment_image_src($attachmentId, $size);
        if (!$imgData) {
            return '';
        }

        $imgUrl = $imgData[0];
        $imgWidth = $imgData[1];
        $imgHeight = $imgData[2];

        $fullUrl = wp_get_attachment_url($attachmentId);
        // Title: prefer LLM-generated, fallback to post title, then caption
        if (empty($titleText)) {
            $titleText = $postId > 0 ? get_the_title($postId) : $captionText;
        }

        // Get srcset for responsive images
        $imgSrcset = wp_get_attachment_image_srcset($attachmentId, $size);

        // Determine sizes attribute based on alignment
        $imgSizes = $index === 0
            ? '(max-width: 1024px) 100vw, 1024px'
            : 'auto, (max-width: 300px) 100vw, 300px';

        // Build img tag
        $loadingAttr = $index === 0 ? '' : 'loading="lazy"';

        $imgTag = sprintf(
            '<img %s decoding="async" class="wp-image-%d size-%s" src="%s" alt="%s" width="%d" height="%d" title="%s" srcset="%s" sizes="%s">',
            $loadingAttr,
            $attachmentId,
            esc_attr($size),
            esc_url($imgUrl),
            esc_attr($altText),
            $imgWidth,
            $imgHeight,
            esc_attr($titleText),
            esc_attr($imgSrcset ?: ''),
            esc_attr($imgSizes)
        );

        // Build figure element
        return sprintf(
            '<figure id="attachment_%d" aria-describedby="caption-attachment-%d" style="width: %dpx" class="wp-caption %s"><a href="%s">%s</a><figcaption id="caption-attachment-%d" class="wp-caption-text">%s</figcaption></figure>',
            $attachmentId,
            $attachmentId,
            $imgWidth,
            esc_attr($align),
            esc_url($fullUrl ?: $imgUrl),
            $imgTag,
            $attachmentId,
            esc_html($captionText)
        );
    }

    /**
     * Count existing inline images in content.
     *
     * @param string $content HTML content
     * @return int Number of images found
     */
    public function countInlineImages(string $content): int
    {
        preg_match_all('/<img[^>]+>/i', $content, $matches);
        return count($matches[0]);
    }

    /**
     * Check if content has sufficient images per SEO 2026 rules.
     *
     * @param string $content HTML content
     * @return array{optimal: int, current: int, needed: int, sufficient: bool}
     */
    public function checkImageSufficiency(string $content): array
    {
        $optimal = $this->calculateOptimalImageCount($content);
        $current = $this->countInlineImages($content);
        $needed = max(0, $optimal - $current);

        return [
            'optimal'    => $optimal,
            'current'    => $current,
            'needed'     => $needed,
            'sufficient' => $current >= $optimal,
        ];
    }
}
