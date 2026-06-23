<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Publishing;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Domain\Tasks\TaskManager;
use TSE\ContentGenerator\Infra\Logger;
use TSE\ContentGenerator\Actions\Handlers\ImageHandler;

final class Publisher
{
    private const MAX_TAGS = 8;

    private const STOP_WORDS = [
        // Русские предлоги
        'без', 'для', 'при', 'про', 'над', 'под', 'перед', 'между', 'через', 'после',
        'около', 'вокруг', 'кроме', 'вместо', 'ради', 'среди', 'вдоль', 'насчёт', 'насчет',
        // Русские предлоги короткие (< 3 символов тоже отсечутся, но для ясности)
        'на', 'по', 'за', 'от', 'из', 'до', 'об', 'ко',
        // Русские союзы
        'что', 'как', 'или', 'если', 'хотя', 'когда', 'пока', 'чтобы', 'потому', 'поэтому',
        'однако', 'также', 'тоже', 'причём', 'причем', 'притом', 'зато', 'либо', 'будто',
        // Русские частицы
        'вот', 'вон', 'уже', 'ещё', 'еще', 'лишь', 'даже', 'ведь', 'именно', 'только',
        'просто', 'разве', 'неужели', 'пусть', 'пускай', 'давай',
        // Русские местоимения
        'это', 'этот', 'эта', 'эти', 'этого', 'этой', 'этих', 'этим', 'этом',
        'тот', 'того', 'тому', 'том', 'той', 'тех', 'тем',
        'весь', 'вся', 'всё', 'все', 'всех', 'всем', 'всего',
        'свой', 'свою', 'своё', 'своего', 'своей', 'своих', 'своим',
        'наш', 'наша', 'наше', 'наши', 'нашего', 'нашей', 'наших',
        'такой', 'такая', 'такое', 'такие', 'таких', 'таким',
        'который', 'которая', 'которое', 'которые', 'которого', 'которой', 'которых',
        'каждый', 'каждая', 'каждое', 'каждого',
        'его', 'неё', 'нее', 'них', 'ним', 'ней', 'нём', 'нем',
        // Русские глаголы-связки и вспомогательные
        'быть', 'быть', 'был', 'была', 'было', 'были', 'будет', 'будут',
        'есть', 'нет', 'стать', 'стал', 'стала', 'стало', 'стали',
        'может', 'могут', 'можно', 'нужно', 'надо', 'должен', 'должна',
        'очень', 'более', 'менее', 'самый', 'самая', 'самое',
        // Русские наречия общие
        'так', 'там', 'тут', 'здесь', 'где', 'куда', 'откуда', 'почему', 'зачем',
        'тогда', 'потом', 'сейчас', 'всегда', 'никогда', 'иногда', 'часто', 'редко',
        // Английские стоп-слова
        'the', 'and', 'for', 'are', 'but', 'not', 'you', 'all', 'can', 'had', 'her',
        'was', 'one', 'our', 'out', 'has', 'have', 'been', 'some', 'them', 'than',
        'its', 'over', 'such', 'that', 'this', 'with', 'will', 'each', 'make',
        'like', 'from', 'they', 'been', 'said', 'into', 'most', 'also', 'made',
        'after', 'many', 'more', 'other', 'about', 'which', 'their', 'these',
        'would', 'there', 'could', 'should', 'what', 'when', 'where', 'how', 'who',
    ];

    private TaskManager $tasks;
    private Logger $logger;
    private \TSE\ContentGenerator\Actions\Handlers\ImageHandler $imageHandler;

    public function __construct(
        TaskManager $tasks,
        Logger $logger,
        \TSE\ContentGenerator\Actions\Handlers\ImageHandler $imageHandler
    ) {
        $this->tasks = $tasks;
        $this->logger = $logger;
        $this->imageHandler = $imageHandler;
    }

    /**
     * Publish (or schedule) WP post from task data.
     *
     * - Creates post if task.post_id is empty.
     * - Updates post otherwise.
     * - Applies wp_kses_post() to content_html for safety.
     *
     * @return array{ok:bool, post_id:int|null, error:string|null}
     */
    public function publishFromTask(string $taskUuid): array
    {
        $task = $this->tasks->getTaskRowByUuid($taskUuid);
        if (!is_array($task)) {
            return ['ok' => false, 'post_id' => null, 'error' => 'Task not found'];
        }

        $contentHtml = (string) ($task['content_html'] ?? '');
        $metaTitle = (string) ($task['meta_title'] ?? '');
        $metaDescription = (string) ($task['meta_description'] ?? '');
        $categoryId = isset($task['category_id']) ? (int) $task['category_id'] : 0;

        $targetStatus = (string) ($task['publish_target_status'] ?? 'draft');
        $scheduledAt = (string) ($task['scheduled_publish_at'] ?? '');

        $postId = isset($task['post_id']) ? (int) $task['post_id'] : 0;

        if ($metaTitle === '') {
            $metaTitle = (string) ($task['keyword_text'] ?? 'TSE Article');
        }

        if ($contentHtml === '') {
            return ['ok' => false, 'post_id' => null, 'error' => 'Missing content_html'];
        }

        // Полная замена логики очистки content_html
        // cleanContentHtml() already applies wp_kses_post() internally — no double call
        $safeContent = $this->cleanContentHtml($contentHtml);

        $postStatus = $this->resolvePostStatus($targetStatus, $scheduledAt);

        // Generate short keyword-based slug for Rank Math URL optimization (<80 chars)
        $keywordText = (string) ($task['keyword_text'] ?? '');
        $postSlug = $this->generateSeoSlug($keywordText, $metaTitle);

        $postData = [
            'post_title' => $metaTitle,
            'post_name' => $postSlug,
            'post_content' => $safeContent,
            'post_status' => $postStatus,
            'post_type' => 'post',
            'post_author' => 1, // Default to admin user (ID=1) - ensure posts have an author
        ];

        if ($scheduledAt !== '' && $postStatus === 'future') {
            $postData['post_date'] = $scheduledAt;
            $postData['post_date_gmt'] = get_gmt_from_date($scheduledAt);
        }

        if ($postId > 0) {
            $postData['ID'] = $postId;
            error_log("TSE DEBUG: [Publisher] Updating post {$postId} for task {$taskUuid}");
            $result = wp_update_post(wp_slash($postData), true);
            error_log("TSE DEBUG: [Publisher] wp_update_post result: " . (is_wp_error($result) ? $result->get_error_message() : (string)$result));
        } else {
            error_log("TSE DEBUG: [Publisher] Inserting new post for task {$taskUuid}");
            error_log("TSE DEBUG: [Publisher] Post data: " . json_encode([
                'post_title' => $postData['post_title'] ?? '',
                'post_content' => substr($postData['post_content'] ?? '', 0, 200),
                'post_status' => $postData['post_status'] ?? '',
                'post_author' => $postData['post_author'] ?? ''
            ]));
            
            $result = wp_insert_post(wp_slash($postData), true);
            error_log("TSE DEBUG: [Publisher] wp_insert_post result: " . (is_wp_error($result) ? $result->get_error_message() : (string)$result));
            if (!is_wp_error($result)) {
                error_log("TSE DEBUG: [Publisher] Post created successfully with ID: {$result}");
            }
        }

        if (is_wp_error($result)) {
            $err = $result->get_error_message();
            error_log("TSE DEBUG: [Publisher] Post creation FAILED for task {$taskUuid}: {$err}");
            $this->logger->error('publisher', 'publish', 'WP post insert/update failed.', [
                'error' => $err,
                'post_id' => $postId,
                'post_status' => $postStatus,
            ], $taskUuid);

            return ['ok' => false, 'post_id' => null, 'error' => $err];
        }

        $newPostId = (int) $result;
        error_log("TSE DEBUG: [Publisher] [Success] Post created with ID [{$newPostId}] for task {$taskUuid}");
        $this->logger->info('publisher', 'publish', "Post created successfully with ID: {$newPostId}", [
            'post_id' => $newPostId,
            'post_status' => $postStatus,
        ], $taskUuid);

        // Update keyword status to 'used' only after successful post creation
        $this->updateKeywordStatusToUsed($taskUuid, $newPostId);

        // Assign category - fallback to "Прочее" if not set
        if ($categoryId <= 0) {
            $categoryId = $this->getFallbackCategoryId();
        }
        if ($categoryId > 0) {
            wp_set_post_categories($newPostId, [$categoryId], false);
            $this->logger->debug('publisher', 'category_assigned', 'Category assigned to post', [
                'post_id' => $newPostId,
                'category_id' => $categoryId,
            ], $taskUuid);
        }

        // Assign tags from keyword, category name, LSI terms, and content frequency
        $this->assignTags($newPostId, $task, $categoryId, $taskUuid);

        // Auto-schedule post based on category queue
        // Only if no explicit scheduling was requested and post was created as draft
        if ($scheduledAt === '' && $postStatus === 'draft' && $categoryId > 0) {
            $scheduledDate = $this->schedulePostByCategory($newPostId, $categoryId, $taskUuid);
            if ($scheduledDate !== '') {
                $postStatus = 'future'; // Update local status for logging
                $this->logger->info('publisher', 'AUTO_SCHEDULED', 'Post auto-scheduled based on category queue', [
                    'post_id' => $newPostId,
                    'category_id' => $categoryId,
                    'scheduled_date' => $scheduledDate,
                ], $taskUuid);
            }
        }

        if ($metaDescription !== '') {
            update_post_meta($newPostId, '_tse_meta_description', $metaDescription);
        }

        // Rank Math SEO metadata for score >80
        $this->setRankMathMeta($newPostId, $metaTitle, $metaDescription, $keywordText);

        update_post_meta($newPostId, '_tse_task_uuid', $taskUuid);

        $this->tasks->updateProgress($taskUuid, [
            'post_id' => $newPostId,
            'scheduled_publish_at' => ($postStatus === 'future') ? ($scheduledAt ?: $this->getPostScheduledDate($newPostId)) : null,
        ]);

        // Гарантированная привязка отложенного изображения (если есть)
        $this->imageHandler->attachDeferredImage($taskUuid, $newPostId);

        $this->logger->info('publisher', 'publish', 'Post published/updated from task.', [
            'post_id' => $newPostId,
            'category_id' => $categoryId,
            'post_status' => $postStatus,
        ], $taskUuid);

        $this->logger->info(
            'pipeline',
            'TASK_COMPLETED',
            'Task completed successfully and post was created/updated.',
            [
                'task_uuid'    => $taskUuid,
                'post_id'      => $newPostId,
                'final_status' => $postStatus,
            ],
            $taskUuid
        );

        return ['ok' => true, 'post_id' => $newPostId, 'error' => null];
    }

    /**
     * Полная очистка content_html от JSON-мусора с надежным алгоритмом
     */
    private function cleanContentHtml(string $html): string
    {
        $html = trim($html);
        if (empty($html)) {
            return '';
        }

        // Попытка декодировать как JSON
        $decoded = json_decode($html, true);
        
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            $html = $this->extractHtmlFromJson($decoded);
        }
        
        // Удаляем JSON-артефакты, если остались
        $html = $this->removeJsonArtifacts($html);

        // Convert any remaining markdown tables to HTML (fallback safety net)
        $html = $this->convertMarkdownTablesToHtml($html);

        // Удаляем дубли H1 (оставляем только первый)
        $html = $this->removeH1Duplicates($html);

        // Wrap standalone internal links in blockquote
        $html = $this->wrapStandaloneLinksInBlockquote($html);
        
        // Safe HTML tag balancing (preserves H2/H3 structure)
        $html = $this->safeBalanceTags($html);
        $html = wp_kses_post($html);

        return $html;
    }

    /**
     * Извлечение HTML из JSON-структуры
     */
    private function extractHtmlFromJson(array $data): string
    {
        $html = '';
        
        // Вариант 1: Массив чанков
        if (isset($data['chunks']) && is_array($data['chunks'])) {
            foreach ($data['chunks'] as $chunk) {
                if (isset($chunk['chunk_html'])) {
                    $html .= $chunk['chunk_html'] . "\n\n";
                }
            }
            return $html;
        }
        
        // Вариант 2: Прямой content_html
        if (isset($data['content_html'])) {
            return $data['content_html'];
        }
        
        // Вариант 3: Одиночный chunk_html
        if (isset($data['chunk_html'])) {
            return $data['chunk_html'];
        }
        
        // Вариант 4: Плоский массив HTML-строк
        if (isset($data[0]) && is_string($data[0])) {
            return implode("\n\n", $data);
        }
        
        return '';
    }

    /**
     * Удаление JSON-артефактов из HTML
     */
    private function removeJsonArtifacts(string $html): string
    {
        // Удаляем открывающие/закрывающие скобки JSON
        $html = preg_replace('/^\s*[\{\[]\s*/s', '', $html);
        $html = preg_replace('/\s*[\}\]]\s*$/s', '', $html);

        // Удаляем JSON-ключи и кавычки
        $html = preg_replace('/"(chunk_html|chunk_plaintext|content_html)":\s*"/i', '', $html);
        $html = preg_replace('/",?\s*"(chunk_html|chunk_plaintext)"/i', '', $html);

        // Удаляем section_completed, word_count, image_generation_prompt
        $html = preg_replace('/,?\s*"section_completed"\s*:\s*"[^"]*"\s*,?/i', '', $html);
        $html = preg_replace('/,?\s*"section_completed"\s*:\s*\[[^\]]*\]\s*,?/i', '', $html);
        $html = preg_replace('/,?\s*"word_count"\s*:\s*\d+\s*,?/i', '', $html);
        $html = preg_replace('/,?\s*"chunk_plaintext"\s*:\s*"[^"]*"\s*,?/is', '', $html);
        $html = preg_replace('/,?\s*"image_generation_prompt"\s*:\s*"[^"]*"\s*,?/i', '', $html);

        // Удаляем запятые между чанками
        $html = preg_replace('/}\s*,\s*{/s', '', $html);

        // Удаляем сиротские скобки и запятые
        $html = preg_replace('/^\s*[\[\{,\]\}]\s*$/m', '', $html);
        $html = preg_replace('/(>)\s*,\s*(<)/s', '$1$2', $html);

        // Удаляем escaped quotes
        $html = str_replace('\\"', '"', $html);
        $html = str_replace("\\'", "'", $html);

        return $html;
    }

    /**
     * Удаление дубликатов H1
     */
    private function removeH1Duplicates(string $html): string
    {
        $h1Count = 0;
        
        $html = preg_replace_callback(
            '/<h1[^>]*>.*?<\/h1>/si',
            function($matches) use (&$h1Count) {
                $h1Count++;
                return $h1Count === 1 ? $matches[0] : ''; // Оставляем только первый
            },
            $html
        );
        
        return $html;
    }
    
    /**
     * Рекурсивно извлекает chunk_html из массива
     */
    private function extractChunkHtmlFromArray(array $data, string &$html): void
    {
        foreach ($data as $key => $value) {
            if ($key === 'chunk_html' && is_string($value)) {
                $html .= $value;
            } elseif (is_array($value)) {
                $this->extractChunkHtmlFromArray($value, $html);
            }
        }
    }
    
    /**
     * Финальная очистка HTML
     */
    private function finalHtmlCleanup(string $html): string
    {
        // Аккуратная очистка без разрушения структуры
        $html = trim($html);
        
        // Удаляем только повторные пустые строки (более 2 подряд)
        $html = preg_replace('/\n{3,}/', "\n\n", $html);
        
        // Удаляем лишние пробелы между тегами, но сохраняем пробелы в тексте
        $html = preg_replace('/>\s+</', '><', $html);
        
        // Удаляем пробелы в начале и конце строк, но сохраняем переносы
        $html = preg_replace('/^[ \t]+|[ \t]+$/m', '', $html);
        
        // Восстанавливаем баланс HTML-тегов для предотвращения обрывов
        $html = $this->safeBalanceTags($html);
        
        return $html;
    }

    /**
     * Update keyword status to 'used' after successful post creation.
     */
    private function updateKeywordStatusToUsed(string $taskUuid, int $postId): void
    {
        // Get the keyword from the task
        $task = $this->tasks->getTaskRowByUuid($taskUuid);
        if (!is_array($task)) {
            $this->logger->warning('publisher', 'keyword_status_task_not_found', 'Could not find task to update keyword status', [
                'task_uuid' => $taskUuid,
                'post_id' => $postId
            ], $taskUuid);
            return;
        }

        // Try keyword_text first (always populated), then keyword_norm as fallback
        $keywordIdentifier = $task['keyword_text'] ?? '';
        if (empty($keywordIdentifier)) {
            $keywordIdentifier = $task['keyword_norm'] ?? '';
        }

        if (empty($keywordIdentifier)) {
            $this->logger->warning('publisher', 'keyword_status_no_keyword', 'Task has no keyword_text or keyword_norm', [
                'task_uuid' => $taskUuid,
                'post_id' => $postId
            ], $taskUuid);
            return;
        }

        // Update the keywords table through TaskManager (single source of truth)
        $this->tasks->markKeywordUsed($keywordIdentifier, $postId);

        $this->logger->info('publisher', 'keyword_status_updated', 'Keyword status updated to used.', [
            'keyword' => $keywordIdentifier,
            'post_id' => $postId,
            'task_uuid' => $taskUuid,
        ], $taskUuid);
    }

    /**
     * Assign WordPress tags (post_tag) to a post from multiple sources:
     * 1. keyword_text — main topic tag
     * 2. Category name
     * 3. LSI terms from AI outline
     * 4. Top frequent words from content (fallback)
     *
     * @param int    $postId     WordPress post ID
     * @param array  $task       Full task row from DB
     * @param int    $categoryId Assigned category ID
     * @param string $taskUuid   For logging
     */
    private function assignTags(int $postId, array $task, int $categoryId, string $taskUuid): void
    {
        $seen = []; // lowercase => true, for dedup
        $tags = [];

        // Helper to add a tag with deduplication
        $addTag = function (string $tag) use (&$tags, &$seen): void {
            $tag = sanitize_text_field(trim($tag));
            if (mb_strlen($tag) < 2) {
                return;
            }
            $key = mb_strtolower($tag);
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $tags[] = $tag;
        };

        // Source 1: keyword_text
        $keyword = (string) ($task['keyword_text'] ?? '');
        if ($keyword !== '') {
            $addTag($keyword);
        }

        // Source 2: Category name
        if ($categoryId > 0) {
            $term = get_term($categoryId, 'category');
            if ($term instanceof \WP_Term) {
                $addTag($term->name);
            }
        }

        // Source 3: LSI terms from AI
        $lsiRaw = (string) ($task['lsi_terms_json'] ?? '');
        if ($lsiRaw !== '') {
            $lsiTerms = json_decode($lsiRaw, true);
            if (is_array($lsiTerms)) {
                foreach ($lsiTerms as $lsi) {
                    if (count($tags) >= self::MAX_TAGS) {
                        break;
                    }
                    if (is_string($lsi)) {
                        $addTag($lsi);
                    }
                }
            }
        }

        // Source 4: Frequent words from content (fill remaining slots)
        if (count($tags) < 5) {
            $contentHtml = (string) ($task['content_html'] ?? '');
            $topWords = $this->extractTopWords($contentHtml, self::MAX_TAGS - count($tags));
            foreach ($topWords as $word) {
                if (count($tags) >= self::MAX_TAGS) {
                    break;
                }
                $addTag($word);
            }
        }

        if (empty($tags)) {
            return;
        }

        $result = wp_set_post_terms($postId, $tags, 'post_tag', false);

        if (is_wp_error($result)) {
            $this->logger->warning('publisher', 'tags_failed', 'Failed to assign tags', [
                'post_id' => $postId,
                'error'   => $result->get_error_message(),
            ], $taskUuid);
            return;
        }

        $this->logger->info('publisher', 'tags_assigned', 'Tags assigned to post', [
            'post_id'    => $postId,
            'tags_count' => count($tags),
            'tags'       => $tags,
        ], $taskUuid);
    }

    /**
     * Extract top frequent meaningful words from HTML content.
     *
     * @param string $html  Raw HTML content
     * @param int    $limit Max words to return
     * @return string[] Top words sorted by frequency
     */
    private function extractTopWords(string $html, int $limit = 5): array
    {
        if ($limit <= 0 || $html === '') {
            return [];
        }

        $text = wp_strip_all_tags($html);
        $text = mb_strtolower($text);

        // Split on non-letter characters (Unicode-aware for Cyrillic)
        $words = preg_split('/[^\p{L}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($words) || empty($words)) {
            return [];
        }

        $stopSet = array_flip(self::STOP_WORDS);
        $freq = [];

        foreach ($words as $word) {
            if (mb_strlen($word) < 3) {
                continue;
            }
            if (isset($stopSet[$word])) {
                continue;
            }
            $freq[$word] = ($freq[$word] ?? 0) + 1;
        }

        arsort($freq);

        return array_slice(array_keys($freq), 0, $limit);
    }

    /**
     * Set Rank Math SEO metadata on post.
     * Covers: focus keyword, SEO title, SEO description.
     */
    private function setRankMathMeta(int $postId, string $metaTitle, string $metaDescription, string $keywordText): void
    {
        if (empty($keywordText)) {
            return;
        }

        // Rank Math focus keyword (comma-separated for multiple)
        update_post_meta($postId, 'rank_math_focus_keyword', sanitize_text_field($keywordText));

        // Rank Math SEO title - keyword at beginning + number for higher score
        // Format: "Keyword - Title | Site Name" (Rank Math uses %sep% and %sitename% variables)
        $seoTitle = $metaTitle;
        // Ensure keyword is at the beginning of title
        if (mb_stripos($seoTitle, $keywordText) !== 0) {
            // If keyword is not at start, try to restructure
            $seoTitle = $keywordText . ' - ' . $seoTitle;
        }
        // Capitalize first letter
        $seoTitle = mb_strtoupper(mb_substr($seoTitle, 0, 1)) . mb_substr($seoTitle, 1);
        // Trim to 60 chars
        if (mb_strlen($seoTitle) > 60) {
            $seoTitle = mb_substr($seoTitle, 0, 57) . '...';
        }
        update_post_meta($postId, 'rank_math_title', sanitize_text_field($seoTitle));

        // Rank Math SEO description - keyword in first 50 chars
        $seoDesc = $metaDescription;
        if (!empty($seoDesc) && mb_stripos($seoDesc, $keywordText) === false) {
            // Prepend keyword context if missing
            $seoDesc = $keywordText . ' - ' . $seoDesc;
        }
        // Capitalize first letter
        if ($seoDesc !== '') {
            $seoDesc = mb_strtoupper(mb_substr($seoDesc, 0, 1)) . mb_substr($seoDesc, 1);
        }
        // Trim to 160 chars
        if (mb_strlen($seoDesc) > 160) {
            $seoDesc = mb_substr($seoDesc, 0, 157) . '...';
        }
        update_post_meta($postId, 'rank_math_description', sanitize_text_field($seoDesc));

        // Rank Math robots - index, follow
        update_post_meta($postId, 'rank_math_robots', ['index', 'follow']);
    }

    /**
     * Generate SEO-friendly slug from keyword text.
     * Transliterates Cyrillic to Latin, keeps under 80 chars.
     */
    private function generateSeoSlug(string $keywordText, string $metaTitle): string
    {
        $source = !empty($keywordText) ? $keywordText : $metaTitle;
        if (empty($source)) {
            return '';
        }

        // Transliterate Cyrillic to Latin
        $translitMap = [
            'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd',
            'е' => 'e', 'ё' => 'yo', 'ж' => 'zh', 'з' => 'z', 'и' => 'i',
            'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n',
            'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't',
            'у' => 'u', 'ф' => 'f', 'х' => 'kh', 'ц' => 'ts', 'ч' => 'ch',
            'ш' => 'sh', 'щ' => 'shch', 'ъ' => '', 'ы' => 'y', 'ь' => '',
            'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
        ];

        $slug = mb_strtolower($source, 'UTF-8');

        $result = '';
        $chars = preg_split('//u', $slug, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($chars as $char) {
            if (isset($translitMap[$char])) {
                $result .= $translitMap[$char];
            } elseif (preg_match('/[a-z0-9\s-]/', $char)) {
                $result .= $char;
            } else {
                $result .= ' ';
            }
        }

        // Clean up: replace spaces/multiple dashes with single dash
        $result = preg_replace('/[\s_]+/', '-', trim($result));
        $result = preg_replace('/-{2,}/', '-', $result);
        $result = trim($result, '-');

        // Keep under 80 chars (Rank Math requirement)
        if (strlen($result) > 75) {
            $result = substr($result, 0, 75);
            // Don't end with a dash
            $result = rtrim($result, '-');
        }

        return $result;
    }

    /**
     * Convert markdown tables to HTML tables.
     * Handles both formats:
     *   | Header | Header |  (with leading/trailing pipes)
     *   Header | Header      (without leading/trailing pipes)
     * Fallback safety net in case ChunkingHandler didn't catch them.
     */
    private function convertMarkdownTablesToHtml(string $html): string
    {
        $lines = explode("\n", $html);
        $output = [];
        $i = 0;
        $total = count($lines);

        while ($i < $total) {
            $line = $lines[$i];

            // Check if NEXT line is a markdown table separator (--- | --- | ---)
            if (
                $i + 1 < $total
                && str_contains($line, '|')
                && preg_match('/^\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)+\|?\s*$/', trim($lines[$i + 1]))
            ) {
                $headerLine = trim($line);
                $i += 2; // skip header and separator

                $parseCells = static function (string $row): array {
                    $row = trim($row);
                    $row = trim($row, '|');
                    return array_map('trim', explode('|', $row));
                };

                $headers = $parseCells($headerLine);
                if (count($headers) < 2) {
                    $output[] = $line;
                    $output[] = $lines[$i - 1];
                    continue;
                }

                $dataRows = [];
                while ($i < $total) {
                    $rowLine = trim($lines[$i]);
                    if ($rowLine === '' || !str_contains($rowLine, '|')) {
                        break;
                    }
                    $dataRows[] = $rowLine;
                    $i++;
                }

                $tableHtml = "<table>\n<thead>\n<tr>";
                foreach ($headers as $h) {
                    $tableHtml .= '<th>' . $h . '</th>';
                }
                $tableHtml .= "</tr>\n</thead>\n<tbody>";

                foreach ($dataRows as $row) {
                    $cells = $parseCells($row);
                    $tableHtml .= "\n<tr>";
                    foreach ($cells as $c) {
                        $tableHtml .= '<td>' . $c . '</td>';
                    }
                    $tableHtml .= '</tr>';
                }

                $tableHtml .= "\n</tbody>\n</table>";
                $output[] = $tableHtml;
                continue;
            }

            $output[] = $line;
            $i++;
        }

        return implode("\n", $output);
    }

    /**
     * Wrap standalone internal links at end of content in blockquote.
     * Detects <a> tags that appear after the last H2/H3 section or at the very end,
     * and are not already inside a paragraph with surrounding text.
     */
    private function wrapStandaloneLinksInBlockquote(string $html): string
    {
        // Pattern: find sequences of <p> tags that contain only an <a> tag (standalone links)
        // These are typically "Читайте также" / "Подробнее" links at the end
        $html = preg_replace_callback(
            '#(<p[^>]*>\s*<a\s[^>]*>[^<]+</a>\s*</p>\s*){2,}#i',
            function ($matches) {
                $linksBlock = trim($matches[0]);
                // Only wrap if not already in blockquote
                if (strpos($linksBlock, '<blockquote') !== false) {
                    return $linksBlock;
                }
                return '<blockquote class="tse-related-links">' . "\n" . $linksBlock . "\n" . '</blockquote>';
            },
            $html
        );

        return $html;
    }

    /**
     * Safe HTML tag balancer - closes unclosed tags without destroying content.
     */
    private function safeBalanceTags(string $html): string
    {
        $selfClosing = ['br', 'hr', 'img', 'input', 'meta', 'link', 'source', 'col', 'area', 'base', 'embed', 'wbr'];
        $stack = [];

        preg_match_all('/<\/?([a-zA-Z][a-zA-Z0-9]*)[^>]*\/?>/i', $html, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $fullTag = $match[0];
            $tagName = strtolower($match[1]);

            if (in_array($tagName, $selfClosing, true)) {
                continue;
            }
            if (preg_match('/\/\s*>$/', $fullTag)) {
                continue;
            }

            $isClosing = str_starts_with($fullTag, '</');

            if ($isClosing) {
                for ($j = count($stack) - 1; $j >= 0; $j--) {
                    if ($stack[$j] === $tagName) {
                        array_splice($stack, $j, 1);
                        break;
                    }
                }
            } else {
                $stack[] = $tagName;
            }
        }

        if (!empty($stack)) {
            foreach (array_reverse($stack) as $tag) {
                $html .= "</{$tag}>";
            }
        }

        return $html;
    }

    private function resolvePostStatus(string $targetStatus, string $scheduledAt): string
    {
        $targetStatus = strtolower(trim($targetStatus));
        if ($targetStatus === '') {
            $targetStatus = 'draft';
        }

        if ($scheduledAt !== '') {
            $ts = strtotime($scheduledAt);
            if (is_int($ts) && $ts > time() + 60) {
                return 'future';
            }
        }

        $allowed = ['draft', 'publish', 'pending', 'private', 'future'];
        if (!in_array($targetStatus, $allowed, true)) {
            return 'draft';
        }

        if ($targetStatus === 'future') {
            return $scheduledAt !== '' ? 'future' : 'draft';
        }

        return $targetStatus;
    }

    /**
     * Get fallback category ID ("Прочее").
     * Creates the category if it doesn't exist.
     */
    private function getFallbackCategoryId(): int
    {
        // Try to find existing "Прочее" category
        $term = get_term_by('slug', 'prochee', 'category');
        if ($term && !is_wp_error($term)) {
            return (int) $term->term_id;
        }

        // Try by name
        $term = get_term_by('name', 'Прочее', 'category');
        if ($term && !is_wp_error($term)) {
            return (int) $term->term_id;
        }

        // Create the category if it doesn't exist
        $result = wp_insert_term('Прочее', 'category', [
            'slug' => 'prochee',
            'description' => 'Статьи, которые не подходят под другие категории',
        ]);

        if (!is_wp_error($result) && isset($result['term_id'])) {
            $this->logger->info('publisher', 'fallback_category_created', 'Created fallback category "Прочее"', [
                'term_id' => $result['term_id'],
            ]);
            return (int) $result['term_id'];
        }

        // Last resort - return 0 (WordPress will use default category)
        $this->logger->warning('publisher', 'fallback_category_failed', 'Could not create or find fallback category', []);
        return 0;
    }

    /**
     * Get the last publication date for a specific category.
     * Checks both scheduled (future) and already published posts in a single query.
     * Returns the latest date to ensure max 1 post per day per category.
     *
     * IMPORTANT: cache_results=false ensures fresh DB reads when multiple posts
     * are scheduled in rapid succession within the same request/batch.
     *
     * @param int $categoryId The category ID to check
     * @return string|null MySQL datetime string of last post, or null if none
     */
    private function getLastScheduledDateForCategory(int $categoryId): ?string
    {
        if ($categoryId <= 0) {
            return null;
        }

        // Single combined query for both scheduled (future) AND published posts
        $args = [
            'post_type'      => 'post',
            'post_status'    => ['future', 'publish'],
            'posts_per_page' => 1,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'cat'            => $categoryId,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'cache_results'  => false,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ];

        $query = new \WP_Query($args);

        if (!$query->have_posts()) {
            return null;
        }

        $post = get_post($query->posts[0]);
        if (!$post) {
            return null;
        }

        return $post->post_date;
    }

    /**
     * Calculate the next available publish date for a category.
     *
     * Ensures maximum 1 post per day per category.
     *
     * Logic:
     * 1. Find the last post in this category (scheduled OR published)
     * 2. If exists: next day after that post
     * 3. If not exists: tomorrow
     * 4. Random time between 7:00 and 9:00 AM (WordPress timezone)
     *
     * @param int $categoryId The category ID
     * @return string MySQL datetime string for the scheduled date
     */
    private function calculateNextPublishDate(int $categoryId): string
    {
        // Get WordPress timezone
        $wpTimezone = wp_timezone();

        // Find last scheduled post in this category
        $lastScheduled = $this->getLastScheduledDateForCategory($categoryId);

        if ($lastScheduled !== null) {
            // Parse the last scheduled date in WordPress timezone
            $lastDate = new \DateTime($lastScheduled, $wpTimezone);
            // Add 1 day
            $nextDate = $lastDate->modify('+1 day');
        } else {
            // No scheduled posts - start from tomorrow
            $nextDate = new \DateTime('tomorrow', $wpTimezone);
        }

        // Generate random time between 7:00 and 9:00 AM
        // 7:00 = 7*60 = 420 minutes, 9:00 = 9*60 = 540 minutes
        // We want random minute between 420 and 539 (exclusive of 9:00 exactly for variety)
        $randomMinutes = random_int(420, 539);
        $hours = intdiv($randomMinutes, 60);
        $minutes = $randomMinutes % 60;

        // Set the time
        $nextDate->setTime($hours, $minutes, 0);

        // Ensure we're not scheduling in the past
        $now = new \DateTime('now', $wpTimezone);
        if ($nextDate <= $now) {
            // If calculated date is in the past, move to next available slot
            $nextDate = $now->modify('+1 day');
            $nextDate->setTime($hours, $minutes, 0);
        }

        // Return in MySQL datetime format
        return $nextDate->format('Y-m-d H:i:s');
    }

    /**
     * Get the scheduled publication date for a post.
     *
     * @param int $postId The post ID
     * @return string|null MySQL datetime string or null if not scheduled
     */
    private function getPostScheduledDate(int $postId): ?string
    {
        $post = get_post($postId);
        if ($post && $post->post_status === 'future') {
            return $post->post_date;
        }
        return null;
    }

    /**
     * Schedule a post for automatic publication based on category queue.
     * Updates the post status to 'future' and sets the post_date.
     *
     * @param int $postId The post ID to schedule
     * @param int $categoryId The category ID for queue calculation
     * @param string $taskUuid Task UUID for logging
     * @return string The scheduled datetime
     */
    public function schedulePostByCategory(int $postId, int $categoryId, string $taskUuid): string
    {
        $scheduledDate = $this->calculateNextPublishDate($categoryId);
        $scheduledDateGmt = get_gmt_from_date($scheduledDate);

        $updateData = [
            'ID'            => $postId,
            'post_status'   => 'future',
            'post_date'     => $scheduledDate,
            'post_date_gmt' => $scheduledDateGmt,
        ];

        $result = wp_update_post($updateData, true);

        if (is_wp_error($result)) {
            $this->logger->error('publisher', 'SCHEDULE_FAILED', 'Failed to schedule post', [
                'post_id' => $postId,
                'category_id' => $categoryId,
                'scheduled_date' => $scheduledDate,
                'error' => $result->get_error_message(),
            ], $taskUuid);
            return '';
        }

        // Flush post cache so the next getLastScheduledDateForCategory() call
        // sees this just-scheduled post (critical for batch processing)
        clean_post_cache($postId);

        $this->logger->info('publisher', 'POST_SCHEDULED', 'Post scheduled for publication', [
            'post_id' => $postId,
            'category_id' => $categoryId,
            'scheduled_date' => $scheduledDate,
            'scheduled_date_gmt' => $scheduledDateGmt,
        ], $taskUuid);

        return $scheduledDate;
    }
}
