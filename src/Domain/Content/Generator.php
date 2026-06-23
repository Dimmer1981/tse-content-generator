<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Content;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Infra\Logger;
use TSE\ContentGenerator\Infra\Mistral\MistralClient;
use TSE\ContentGenerator\Domain\Tasks\TaskManager;

final class Generator
{
    private MistralClient $client;
    private PromptBuilder $prompts;
    private TaskManager $tasks;
    private Logger $logger;
    private \TSE\ContentGenerator\Actions\Handlers\ImageHandler $imageHandler;

    public function __construct(
        ?MistralClient $client = null,
        ?PromptBuilder $prompts = null,
        ?TaskManager $tasks = null,
        ?Logger $logger = null,
        ?\TSE\ContentGenerator\Actions\Handlers\ImageHandler $imageHandler = null
    ) {
        global $wpdb;
        $this->client = $client instanceof MistralClient ? $client : new MistralClient();
        $this->prompts = $prompts instanceof PromptBuilder ? $prompts : new PromptBuilder();
        $this->tasks = $tasks instanceof TaskManager ? $tasks : new TaskManager($wpdb);
        $this->logger = $logger instanceof Logger ? $logger : new Logger();
        $this->imageHandler = $imageHandler instanceof \TSE\ContentGenerator\Actions\Handlers\ImageHandler 
            ? $imageHandler 
            : new \TSE\ContentGenerator\Actions\Handlers\ImageHandler(
                $this->tasks,
                $this->client,
                new \TSE\ContentGenerator\Domain\Services\MediaProcessor(),
                $this->logger
            );
    }

    /**
     * @return array{ok:bool, retryable:bool, error:string|null}
     */
    public function generateOutline(string $taskUuid): array
    {
        $task = $this->tasks->getTaskRowByUuid($taskUuid);
        if (!is_array($task)) {
            return ['ok' => false, 'retryable' => false, 'error' => 'Task not found'];
        }

        $keywordText = (string) ($task['keyword_text'] ?? '');
        $languageCode = (string) ($task['language_code'] ?? 'ru');

        if ($keywordText === '') {
            return ['ok' => false, 'retryable' => false, 'error' => 'Missing keyword_text'];
        }

        $messages = $this->prompts->buildOutlinePrompt($keywordText, $languageCode);
        $resp = $this->client->chat($messages, (int) get_option('tse_cg_mistral_max_tokens_outline', 1200), 0.2);

        if ($resp['ok'] !== true) {
            $retryable = $this->isRetryableHttpCode((int) $resp['code']);
            $err = (string) ($resp['error'] ?? 'Unknown API error');

            $this->logger->error('generator', 'outline_api_error', $err, [
                'http_code' => (int) $resp['code'],
            ], $taskUuid);

            return ['ok' => false, 'retryable' => $retryable, 'error' => $err];
        }

        $content = $this->extractAssistantContent($resp['body']);
        if ($content === null) {
            $this->logger->error('generator', 'outline_parse_error', 'Missing assistant content in response.', [], $taskUuid);
            return ['ok' => false, 'retryable' => false, 'error' => 'Missing assistant content'];
        }

        $json = json_decode($content, true);
        if (!is_array($json)) {
            $this->logger->error('generator', 'outline_json_invalid', 'Outline response is not valid JSON.', [
                'raw' => $content,
            ], $taskUuid);

            return ['ok' => false, 'retryable' => false, 'error' => 'Invalid JSON from model'];
        }

        // РАСПАРСИВАЕМ ВСЁ ПО КОЛОНКАМ С ОЧИСТКОЙ ДАННЫХ
        $updateData = [
            'outline_json'     => wp_json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'meta_title'       => mb_substr(trim($json['meta']['title'] ?? ($json['meta_title'] ?? '')), 0, 255),
            'meta_description' => mb_substr(trim($json['meta']['description'] ?? ($json['meta_description'] ?? '')), 0, 511),
            'image_prompt'     => mb_substr(trim($json['image_prompt'] ?? ''), 0, 1000),
            'tone'             => mb_substr(trim($json['tone'] ?? 'professional'), 0, 200),
            'image_agent_id'   => mb_substr(trim(get_option('tse_cg_mistral_image_agent_id') ?: get_option('tse_cg_mistral_agent_id', '')), 0, 128),
        ];

        // Обработка LSI (превращаем массив в JSON для колонки lsi_terms_json)
        if (isset($json['lsi_terms']) && is_array($json['lsi_terms'])) {
            $updateData['lsi_terms_json'] = wp_json_encode(array_values($json['lsi_terms']), JSON_UNESCAPED_UNICODE);
        }

        // Сохраняем planner_context_json напрямую из uniqueness_strategy
        if (isset($json['uniqueness_strategy'])) {
            $updateData['planner_context_json'] = wp_json_encode($json['uniqueness_strategy'], JSON_UNESCAPED_UNICODE);
        }

        // ДОБАВЛЯЕМ ВСЕ ОСТАЛЬНЫЕ ПОЛЯ, КОТОРЫЕ МОГУТ ТЕРЯТЬСЯ
        if (isset($json['image_prompt']) && !empty($json['image_prompt'])) {
            $updateData['image_prompt'] = mb_substr(trim($json['image_prompt']), 0, 1000);
        }

        // Сохраняем категорию, если она есть (приоритет: id > slug)
        $categoryId = 0;
        if (isset($json['category']['id']) && (int) $json['category']['id'] > 0) {
            $categoryId = (int) $json['category']['id'];
            // Валидируем что категория существует
            $term = get_term($categoryId, 'category');
            if (!$term || is_wp_error($term)) {
                $categoryId = 0; // Невалидный ID - сбрасываем
            }
        }
        if ($categoryId > 0) {
            $updateData['category_id'] = $categoryId;
        }

        // Формируем task_group по формуле: {slug_категории}_{первое_слово_запроса}
        $categorySlug = $json['category']['slug'] ?? ($json['category']['name'] ?? 'default');
        $mainKeyword = explode(' ', trim($keywordText))[0];
        $updateData['task_group'] = mb_substr(sanitize_title($categorySlug . '_' . $mainKeyword), 0, 64);

        // Генерируем task_fingerprint для предотвращения дублирования
        $taskFingerprint = md5($keywordText . $languageCode . $updateData['task_group']);
        $updateData['task_fingerprint'] = mb_substr($taskFingerprint, 0, 64);

        // ДЕТАЛЬНОЕ ЛОГИРОВАНИЕ: Проверяем все данные перед сохранением
        error_log("TSE DEBUG: Generator::generateOutline - updateData BEFORE save: " . json_encode($updateData, JSON_UNESCAPED_UNICODE));
        error_log("TSE DEBUG: Generator::generateOutline - taskUuid: {$taskUuid}");
        error_log("TSE DEBUG: Generator::generateOutline - table: " . $this->tasks->table ?? 'unknown');

        $this->tasks->updateProgress($taskUuid, $updateData);
        
        // ДЕТАЛЬНОЕ ЛОГИРОВАНИЕ: Проверяем результат сохранения
        error_log("TSE DEBUG: Generator::generateOutline - updateProgress completed");

        return ['ok' => true, 'retryable' => false, 'error' => null];
    }

    /**
     * @return array{ok:bool, retryable:bool, error:string|null}
     */
    public function generateBody(string $taskUuid): array
    {
        $task = $this->tasks->getTaskRowByUuid($taskUuid);
        if (!is_array($task)) {
            return ['ok' => false, 'retryable' => false, 'error' => 'Task not found'];
        }

        $keywordText = (string) ($task['keyword_text'] ?? '');
        $languageCode = (string) ($task['language_code'] ?? 'ru');
        $outlineRaw = (string) ($task['outline_json'] ?? '');

        if ($keywordText === '') {
            return ['ok' => false, 'retryable' => false, 'error' => 'Missing keyword_text'];
        }

        if ($outlineRaw === '') {
            return ['ok' => false, 'retryable' => false, 'error' => 'Missing outline_json'];
        }

        $outlineJson = json_decode($outlineRaw, true);
        if (!is_array($outlineJson)) {
            return ['ok' => false, 'retryable' => false, 'error' => 'outline_json is invalid'];
        }

        $messages = $this->prompts->buildBodyPrompt($keywordText, $outlineJson, $languageCode);
        
        // Log the start of content generation
        error_log("TSE: [API Request] Sending prompt to Mistral (Model: " . get_option('tse_cg_mistral_model', 'mistral-large-latest') . ") for task {$taskUuid}");
        error_log("TSE: [API Request] Keyword: {$keywordText}");
        error_log("TSE: [API Request] Language: {$languageCode}");
        error_log("TSE: [API Request] Outline sections: " . count($outlineJson['sections'] ?? 0));
        
        $startTime = microtime(true);
        $resp = $this->client->chat($messages, (int) get_option('tse_cg_mistral_max_tokens_body', 3500), 0.4);
        $duration = round(microtime(true) - $startTime, 2);
        
        // Log API response
        if ($resp['ok']) {
            $tokens = $resp['body']['usage']['total_tokens'] ?? 'unknown';
            error_log("TSE: [API Response] Received payload. Tokens used: {$tokens}. Duration: {$duration} sec for task {$taskUuid}");
        } else {
            error_log("TSE: [API Response] ERROR for task {$taskUuid}: " . ($resp['error'] ?? 'Unknown error'));
        }
        
        // Log API response details
        error_log("TSE: Mistral API response code: " . ($resp['code'] ?? 'unknown'));
        error_log("TSE: Mistral API response ok: " . ($resp['ok'] ?? 'false'));
        
        if ($resp['ok'] !== true) {
            $retryable = $this->isRetryableHttpCode((int) $resp['code']);
            $err = (string) ($resp['error'] ?? 'Unknown API error');

            $this->logger->error('generator', 'body_api_error', $err, [
                'http_code' => (int) $resp['code'],
            ], $taskUuid);

            return ['ok' => false, 'retryable' => $retryable, 'error' => $err];
        }

        $content = $this->extractAssistantContent($resp['body']);
        if ($content === null) {
            $this->logger->error('generator', 'body_parse_error', 'Missing assistant content in response.', [], $taskUuid);
            return ['ok' => false, 'retryable' => false, 'error' => 'Missing assistant content'];
        }

        $json = json_decode($content, true);
        if (!is_array($json)) {
            $this->logger->error('generator', 'body_json_invalid', 'Body response is not valid JSON.', [
                'raw' => $content,
            ], $taskUuid);
            return ['ok' => false, 'retryable' => false, 'error' => 'Body response is not valid JSON'];
        }
        
        // Log successful content generation
        $contentLength = strlen($json['content'] ?? '');
        error_log("TSE: Content generated successfully for task {$taskUuid}");
        error_log("TSE: Content length: {$contentLength} characters");
        error_log("TSE: Content preview: " . substr($json['content'] ?? '', 0, 100));

        $contentHtml = isset($json['content_html']) ? (string) $json['content_html'] : '';
        $contentText = isset($json['content_plaintext']) ? (string) $json['content_plaintext'] : '';
        $quality = isset($json['quality_self_score']) ? (int) $json['quality_self_score'] : null;

        $internalLinksJson = null;
        if (isset($json['internal_links']) && is_array($json['internal_links'])) {
            $internalLinksJson = wp_json_encode($json['internal_links'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $lsiUsedJson = null;
        if (isset($json['lsi_used']) && is_array($json['lsi_used'])) {
            $lsiUsedJson = wp_json_encode(array_values($json['lsi_used']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $this->tasks->updateProgress($taskUuid, [
            'step2_chunks_json' => wp_json_encode($resp['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'content_html' => $contentHtml,
            'content_plaintext' => $contentText,
            'ai_quality_score' => $quality,
            'internal_links_json' => $internalLinksJson,
            'lsi_used_json' => $lsiUsedJson,
        ]);

        return ['ok' => true, 'retryable' => false, 'error' => null];
    }

    /**
     * Extract assistant content and normalize it for JSON decoding.
     * Robust mode: attempt to extract JSON object between first '{' and last '}'.
     *
     * @param array<string, mixed>|null $body
     */
    private function extractAssistantContent(?array $body): ?string
    {
        if (!is_array($body)) {
            return null;
        }

        if (!isset($body['choices']) || !is_array($body['choices']) || !isset($body['choices'][0])) {
            return null;
        }

        $choice = $body['choices'][0];
        if (!is_array($choice) || !isset($choice['message']) || !is_array($choice['message'])) {
            return null;
        }

        $msg = $choice['message'];
        if (!isset($msg['content'])) {
            return null;
        }

        if (is_string($msg['content'])) {
            $s = trim($msg['content']);
            $s = $this->stripMarkdownFences($s);
            $s = $this->extractJsonObjectBlock($s);
            return $s !== '' ? $s : null;
        }

        if (is_array($msg['content'])) {
            $buf = '';
            foreach ($msg['content'] as $chunk) {
                if (is_array($chunk) && isset($chunk['text']) && is_string($chunk['text'])) {
                    $buf .= $chunk['text'];
                }
            }

            $buf = trim($buf);
            $buf = $this->stripMarkdownFences($buf);
            $buf = $this->extractJsonObjectBlock($buf);

            return $buf !== '' ? $buf : null;
        }

        return null;
    }

    /**
     * Removes Markdown fences like ```json content ``` or ``` content ```
     */
    private function stripMarkdownFences(string $content): string
    {
        $content = trim($content);

        if (!str_starts_with($content, '```')) {
            return $content;
        }

        $content = preg_replace('/^```[a-zA-Z0-9_-]*\\s*/', '', $content) ?? $content;
        $content = preg_replace('/\\s*```\\s*$/', '', $content) ?? $content;

        return trim($content);
    }

    /**
     * Robust JSON extraction:
     * Find first '{' and last '}' and return substring between them (inclusive).
     * If not found, return original content as-is.
     */
    private function extractJsonObjectBlock(string $content): string
    {
        $content = trim($content);
        if ($content === '') {
            return '';
        }

        $first = strpos($content, '{');
        $last = strrpos($content, '}');

        if ($first === false || $last === false) {
            return $content;
        }

        if (!is_int($first) || !is_int($last) || $last <= $first) {
            return $content;
        }

        $json = substr($content, $first, ($last - $first) + 1);
        $json = trim($json);

        return $json !== '' ? $json : $content;
    }

    /**
     * Assemble final content from chunks stored in chunks_json.
     * Merges HTML fragments, removes duplicate H1s, and saves to content_html.
     */
    public function assemble(string $taskUuid): void
    {
        $task = $this->tasks->getTaskRowByUuid($taskUuid);
        if (!is_array($task)) {
            $this->logger->error('generator', 'ASSEMBLE_TASK_NOT_FOUND', 'Task not found for assembly', [
                'task_uuid' => $taskUuid
            ], $taskUuid);
            throw new \RuntimeException('Task not found');
        }

        // Debug: Log available task fields
        $this->logger->debug('generator', 'ASSEMBLE_TASK_DATA', 'Task data for assembly', [
            'task_uuid' => $taskUuid,
            'has_chunks_json' => !empty($task['step2_chunks_json']),
            'chunks_json_length' => strlen($task['step2_chunks_json'] ?? ''),
            'has_content_html' => !empty($task['content_html']),
            'content_html_length' => strlen($task['content_html'] ?? ''),
            'status' => $task['status'] ?? 'unknown',
            'step_current' => $task['step_current'] ?? 'unknown'
        ], $taskUuid);

        $chunksRaw = (string) ($task['step2_chunks_json'] ?? '');
        $finalHtml = '';
        $qualityScore = null;

        if ($chunksRaw !== '') {
            $data = json_decode($chunksRaw, true);

            // Debug: Log chunks_json structure
            $this->logger->debug('generator', 'ASSEMBLE_CHUNKS_JSON', 'Chunks JSON structure', [
                'task_uuid' => $taskUuid,
                'json_valid' => is_array($data),
                'has_chunks_key' => isset($data['chunks']),
                'has_content_html_key' => isset($data['content_html']),
                'top_level_keys' => is_array($data) ? implode(', ', array_keys($data)) : 'not_array'
            ], $taskUuid);

            // Try to extract chunks from different structures
            if (is_array($data)) {
                // Structure 1: { chunks: [...] }
                if (isset($data['chunks']) && is_array($data['chunks'])) {
                    foreach ($data['chunks'] as $chunk) {
                        $chunkHtml = $chunk['chunk_html'] ?? '';
                        $chunkHtml = preg_replace('/"[^"]*chunk_[^"]*"\s*:\s*"[^"]*"/', '', $chunkHtml);
                        $chunkHtml = preg_replace('/"[^"]*plaintext[^"]*"\s*:\s*"[^"]*"/', '', $chunkHtml);
                        $chunkHtml = preg_replace('/\{[^{}]*"chunk_[^{}]*\}/', '', $chunkHtml);

                        if ($finalHtml !== '') {
                            $chunkHtml = preg_replace('/<h1[^>]*>.*?<\/h1>/si', '', $chunkHtml);
                        }
                        // Only strip H1 from beginning of chunk 1 (NEVER strip H2/H3!)
                        $chunkHtml = preg_replace('/^\s*<h1[^>]*>.*?<\/h1>/si', '', $chunkHtml);

                        $finalHtml .= $chunkHtml . "\n\n";
                    }
                    $qualityScore = $data['quality_self_score'] ?? null;
                }
                // Structure 2: { content_html: "..." } - direct content
                elseif (isset($data['content_html']) && is_string($data['content_html']) && $data['content_html'] !== '') {
                    $finalHtml = $data['content_html'];
                    $qualityScore = $data['quality_self_score'] ?? null;
                    $this->logger->debug('generator', 'ASSEMBLE_USED_CONTENT_HTML_FROM_JSON', 'Used content_html from chunks_json', [
                        'task_uuid' => $taskUuid,
                        'length' => strlen($finalHtml)
                    ], $taskUuid);
                }
            }
        }

        // Fallback to legacy content_html field if chunks_json didn't yield content
        if ($finalHtml === '') {
            $finalHtml = (string) ($task['content_html'] ?? '');
            if ($finalHtml !== '') {
                $this->logger->debug('generator', 'ASSEMBLE_USED_CONTENT_HTML_FIELD', 'Used content_html field directly', [
                    'task_uuid' => $taskUuid,
                    'length' => strlen($finalHtml)
                ], $taskUuid);
            }
        }

        if ($finalHtml === '') {
            $this->logger->error('generator', 'ASSEMBLE_NO_CONTENT', 'No content found for assembly', [
                'task_uuid' => $taskUuid,
                'chunks_json_length' => strlen($chunksRaw),
                'content_html_length' => strlen($task['content_html'] ?? '')
            ], $taskUuid);
            throw new \RuntimeException('Missing content for assembly (both chunks_json and content_html are empty)');
        }

        // Замена длинного тире на дефис (Mistral игнорирует инструкции в промпте)
        $finalHtml = str_replace('—', '-', $finalHtml);

        // Convert any remaining markdown tables to HTML (Mistral often ignores prompt instructions)
        $finalHtml = $this->convertMarkdownTablesToHtml($finalHtml);

        // Safe HTML tag balancing (preserves H2/H3 structure, unlike force_balance_tags)
        $finalHtml = $this->safeBalanceTags($finalHtml);
        $finalHtml = wp_kses_post($finalHtml);

        // ✅ Internal linking MUST happen before validation (#13 requires it)
        $finalHtml = $this->injectMandatoryInternalLink($finalHtml, $taskUuid);

        // External link processing: max 1 external link, target="_blank", SEO 2026
        $finalHtml = $this->processExternalLinks($finalHtml);

        // Repair truncated content (trim to last complete sentence)
        $finalHtml = $this->repairTruncation($finalHtml, $taskUuid);

        // sanitize after injection
        $finalHtml = wp_kses_post($finalHtml);

        // Валидация собранного контента
        $validationErrors = $this->validateAssembledContent($finalHtml);

        if (!empty($validationErrors)) {
            $this->logger->warn('generator', 'ASSEMBLY_VALIDATION_FAILED', 
                'Assembled content has issues', 
                ['errors' => $validationErrors], 
                $taskUuid);
        }

        // Persist assembled content for Publishing step
        $this->tasks->updateProgress($taskUuid, [
            'content_html' => $finalHtml,
            'ai_quality_score' => $qualityScore,
        ]);

        $this->logger->info('generator', 'ASSEMBLE_COMPLETE', 'Content assembled from chunks.', [
            'quality_score' => $qualityScore,
            'length' => strlen($finalHtml)
        ], $taskUuid);
    }

    /**
     * Publish task content as WordPress post.
     */
    public function publish(string $taskUuid): void
    {
        $publisher = new \TSE\ContentGenerator\Domain\Publishing\Publisher(
            $this->tasks,
            $this->logger,
            $this->imageHandler
        );
        $result = $publisher->publishFromTask($taskUuid);

        if ($result['ok'] !== true) {
            throw new \RuntimeException($result['error'] ?? 'Publish failed');
        }
    }

    /**
     * Inject mandatory internal link before validation
     */
    private function injectMandatoryInternalLink(string $html, string $taskUuid): string
    {
        $html = trim($html);
        if ($html === '') {
            return $html;
        }

        // If already has internal link -> no-op
        if ($this->hasInternalLink($html)) {
            return $html;
        }

        global $wpdb;

        // 1) Try inject by similarity matches (if you have them)
        $task = $this->tasks->getTaskRowByUuid($taskUuid);
        $matches = [];
        if (is_array($task)) {
            $raw = (string) ($task['internal_similarity_matches'] ?? '');
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $matches = $decoded;
                }
            }
        }

        $internalLinker = new \TSE\ContentGenerator\Domain\Content\InternalLinker($wpdb);
        $linked = $internalLinker->injectLinks($html, $matches, 2);

        // If injection worked OR now we have an internal link -> return
        if ($linked !== $html && $this->hasInternalLink($linked)) {
            return $linked;
        }

        // 2) Fallback: pick 1 published post ID and add a safe internal link at the end
        $fallbackUrl = '';
        $fallbackTitle = '';

        $row = $wpdb->get_row(
            "SELECT ID, post_title
         FROM {$wpdb->posts}
         WHERE post_type='post'
           AND post_status='publish'
           AND post_title <> ''
         ORDER BY ID DESC
         LIMIT 1",
            ARRAY_A
        );

        if (is_array($row) && !empty($row['ID'])) {
            $pid = (int) $row['ID'];
            $fallbackUrl = function_exists('get_permalink') ? (string) get_permalink($pid) : '';
            $fallbackTitle = (string) ($row['post_title'] ?? '');
        }

        // Ultimate fallback: site home (still internal)
        if ($fallbackUrl === '') {
            $fallbackUrl = function_exists('home_url') ? (string) home_url('/') : '/';
            $fallbackTitle = 'Другие материалы на сайте';
        }

        $anchor = $fallbackTitle !== '' ? esc_html($fallbackTitle) : 'Другие материалы';
        $url = esc_url($fallbackUrl);

        $html .= "\n\n<p><a href=\"{$url}\">{$anchor}</a></p>";

        return $html;
    }

    /**
     * Check if HTML already has internal link
     */
    private function hasInternalLink(string $html): bool
    {
        $host = (string) parse_url(home_url(), PHP_URL_HOST);
        if ($host === '') {
            // if we cannot determine host, accept any relative link as internal
            return preg_match('/<a\s+[^>]*href=(["\'])(\/(?!\/)[^"\']*)\1/i', $html) === 1;
        }

        $host = preg_quote($host, '/');

        return preg_match(
            '/<a\s+[^>]*href=(["\'])(?:\/(?!\/)|https?:\/\/' . $host . ')(?:[^"\']*)\1/i',
            $html
        ) === 1;
    }

    /**
     * Валидация качества контента
     */
    private function validateAssembledContent(string $html): array
    {
        $errors = [];

        // 1) Min text length
        $textLength = mb_strlen(trim(strip_tags($html)), 'UTF-8');
        if ($textLength < 3000) {
            $errors[] = "Content too short: {$textLength} chars (min 3000)";
        }

        // 2) JSON artifacts
        if (preg_match('/\{[^}]*"chunk_/i', $html) || preg_match('/"chunk_(html|plaintext)"/i', $html)) {
            $errors[] = "JSON artifacts found in HTML";
        }

        // 3) Unbalanced tags (check only critical tags that force_balance_tags might miss)
        $open = preg_match_all('/<(p|h1|h2|h3|ul|ol|li)[^>]*>/i', $html);
        $close = preg_match_all('/<\/(p|h1|h2|h3|ul|ol|li)>/i', $html);
        if ($open !== $close) {
            $errors[] = "Unbalanced HTML tags: {$open} open vs {$close} close";
        }

        // 4) Multiple H1
        $h1Count = preg_match_all('/<h1[^>]*>/i', $html);
        if ($h1Count > 1) {
            $errors[] = "Multiple H1 tags found: {$h1Count}";
        }

        // 5) H2 count (SEO structure - best practice: 6+ H2 for 1000+ word articles)
        $h2Count = preg_match_all('/<h2[^>]*>(.*?)<\/h2>/si', $html, $h2Matches);
        if ($h2Count < 6) {
            $errors[] = "Insufficient H2 headings: {$h2Count} (min 6 for proper SEO structure)";
        }

        // 6) Duplicate H2 headings (parrot effect)
        if (!empty($h2Matches[1])) {
            $norm = array_map(static function (string $h2): string {
                $t = mb_strtolower(trim(strip_tags($h2)));
                $t = preg_replace('/\s+/u', ' ', $t) ?? $t;
                return $t;
            }, $h2Matches[1]);
            $unique = array_unique($norm);
            if (count($unique) !== count($norm)) {
                $errors[] = "Duplicate H2 headings detected";
            }
        }

        // 7) H3 hierarchy (with 6+ H2, expect at least 3 H3 for FAQ)
        $h3Count = preg_match_all('/<h3[^>]*>/i', $html);
        if ($h2Count >= 6 && $h3Count < 3) {
            $errors[] = "Insufficient H3 headings: {$h3Count} (min 3 for FAQ section)";
        }

        // Paragraph stats (reuse once)
        preg_match_all('/<p[^>]*>(.*?)<\/p>/si', $html, $paragraphs);
        $lengths = [];
        if (!empty($paragraphs[1])) {
            foreach ($paragraphs[1] as $p) {
                $lengths[] = mb_strlen(trim(strip_tags($p)), 'UTF-8');
            }
        }

        // 8) Avg paragraph length
        if (!empty($lengths)) {
            $avg = array_sum($lengths) / count($lengths);
            if ($avg > 800) {
                $errors[] = "Paragraphs too long (avg {$avg} chars). Break for readability.";
            }
        }

        // 9) Max paragraph length
        if (!empty($lengths)) {
            $max = max($lengths);
            if ($max > 1000) {
                $errors[] = "Found paragraph with {$max} chars (max 1000)";
            }
        }

        // 10) Lists existence
        $listCount = preg_match_all('/<(ul|ol)[^>]*>/i', $html);
        if ($listCount === 0) {
            $errors[] = "No lists found - add for scannability";
        }

        // 11) FAQ section existence (H3 questions format - JSON-LD generated separately in head)
        // Check for H3 tags that end with "?" (question format for FAQ)
        $faqQuestionCount = preg_match_all('/<h3[^>]*>[^<]*\?<\/h3>/iu', $html);
        if ($faqQuestionCount < 3) {
            $errors[] = "Insufficient FAQ questions: {$faqQuestionCount} H3 questions (min 3). Add FAQ section with H3+P format.";
        }

        // 12) Truncation: last paragraph must end with punctuation
        if (preg_match('/<p[^>]*>(.*?)<\/p>\s*$/si', $html, $m)) {
            $last = trim(strip_tags((string) $m[1]));
            if ($last !== '' && !preg_match('/[.!?»"]$/u', $last)) {
                $errors[] = "Found incomplete ending (last paragraph has no closing punctuation)";
            }
        }

        // 13) Internal links existence (reuse hasInternalLink for consistency)
        if (!$this->hasInternalLink($html)) {
            $errors[] = "No internal links found. Add at least 1 internal link for UX/SEO.";
        }

        return $errors;
    }

    /**
     * Convert markdown tables to HTML tables.
     * Handles both formats:
     *   | Header | Header |  (with leading/trailing pipes)
     *   Header | Header      (without leading/trailing pipes)
     * Mistral often outputs markdown tables despite explicit HTML-only instructions.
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
            // If so, current line is the header row.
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

                // Collect data rows (lines with | until empty line or non-table line)
                $dataRows = [];
                while ($i < $total) {
                    $rowLine = trim($lines[$i]);
                    if ($rowLine === '' || !str_contains($rowLine, '|')) {
                        break;
                    }
                    $dataRows[] = $rowLine;
                    $i++;
                }

                // Build HTML table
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
     * Safe HTML tag balancer that only closes unclosed tags at the end.
     * Unlike WordPress force_balance_tags(), this NEVER removes or reorders content.
     * Fixes the issue where force_balance_tags() destroys H2/H3 structure.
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

    /**
     * Process external links according to SEO 2026 best practices.
     * Rules:
     * - Max 1 external link per article (to 1 domain)
     * - target="_blank" is MANDATORY on all external links
     * - rel="noopener noreferrer" only if originally >1 external links
     * - Single external link should be dofollow (passes authority to Wikipedia/gov)
     */
    private function processExternalLinks(string $html): string
    {
        $siteHost = (string) parse_url(home_url(), PHP_URL_HOST);
        if ($siteHost === '') {
            return $html;
        }

        // Find all <a ...>...</a> blocks
        $pattern = '/<a\s+([^>]*)>(.*?)<\/a>/si';
        preg_match_all($pattern, $html, $allLinks, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        if (empty($allLinks)) {
            return $html;
        }

        $externalIndices = [];
        foreach ($allLinks as $i => $link) {
            $attrs = $link[1][0];
            if (!preg_match('/href=["\']([^"\']+)["\']/i', $attrs, $hrefMatch)) {
                continue;
            }

            $linkHost = (string) parse_url($hrefMatch[1], PHP_URL_HOST);
            if ($linkHost === '' || strcasecmp($linkHost, $siteHost) === 0) {
                continue;
            }

            $externalIndices[] = $i;
        }

        if (empty($externalIndices)) {
            return $html;
        }

        $totalExternal = count($externalIndices);

        // Step 1: Remove extra external links (keep first one, unwrap the rest to plain text)
        $toRemove = array_reverse(array_slice($externalIndices, 1));
        foreach ($toRemove as $idx) {
            $link = $allLinks[$idx];
            $fullMatch = $link[0][0];
            $offset = $link[0][1];
            $innerText = $link[2][0];
            $html = substr_replace($html, $innerText, $offset, strlen($fullMatch));
        }

        // Step 2: Add target="_blank" to the kept external link (and optionally rel)
        preg_match_all('/<a\s+([^>]*)>/i', $html, $openingTags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($openingTags as $tag) {
            $attrs = $tag[1][0];
            if (!preg_match('/href=["\']([^"\']+)["\']/i', $attrs, $hrefMatch)) {
                continue;
            }

            $linkHost = (string) parse_url($hrefMatch[1], PHP_URL_HOST);
            if ($linkHost === '' || strcasecmp($linkHost, $siteHost) === 0) {
                continue;
            }

            $fullOpenTag = $tag[0][0];
            $offset = $tag[0][1];

            // Clean existing target and rel
            $newAttrs = preg_replace('/\s*target=["\'][^"\']*["\']/i', '', $attrs);
            $newAttrs = preg_replace('/\s*rel=["\'][^"\']*["\']/i', '', $newAttrs);
            $newAttrs = trim($newAttrs);

            // target="_blank" is always mandatory
            $newAttrs .= ' target="_blank"';

            // rel="noopener noreferrer" ONLY if there were originally >1 external links
            if ($totalExternal > 1) {
                $newAttrs .= ' rel="noopener noreferrer"';
            }

            $newTag = '<a ' . $newAttrs . '>';
            $html = substr_replace($html, $newTag, $offset, strlen($fullOpenTag));

            break; // Only modify the first (kept) external link
        }

        return $html;
    }

    /**
     * Repair truncated content by trimming to the last complete sentence.
     * Detects AI output cut mid-word or mid-sentence due to token limits.
     */
    private function repairTruncation(string $html, string $taskUuid): string
    {
        $html = rtrim($html);
        if ($html === '') {
            return $html;
        }

        // Check if content already ends with proper punctuation
        $textContent = trim(strip_tags($html));
        if (preg_match('/[.!?»")\]]\s*$/u', $textContent)) {
            return $html;
        }

        // Content is truncated. Find the last </p> or </li> whose content ends properly.
        preg_match_all('/<\/(p|li)>/i', $html, $closes, PREG_OFFSET_CAPTURE);

        if (empty($closes[0])) {
            return $html;
        }

        for ($i = count($closes[0]) - 1; $i >= 0; $i--) {
            $endPos = $closes[0][$i][1] + strlen($closes[0][$i][0]);
            $candidate = substr($html, 0, $endPos);
            $candidateText = trim(strip_tags($candidate));

            if (preg_match('/[.!?»")\]]\s*$/u', $candidateText)) {
                // Include any closing container tags that follow (</ul>, </ol>, </table>)
                $after = substr($html, $endPos);
                if (preg_match('/^(\s*<\/(ul|ol|table|blockquote|div|section)>)+/i', $after, $containerClose)) {
                    $endPos += strlen($containerClose[0]);
                }

                $repaired = $this->safeBalanceTags(substr($html, 0, $endPos));

                $this->logger->info('generator', 'TRUNCATION_REPAIRED', 'Truncated content trimmed to last complete sentence.', [
                    'original_length' => strlen($html),
                    'repaired_length' => strlen($repaired),
                    'chars_removed' => strlen($html) - strlen($repaired),
                ], $taskUuid);

                return $repaired;
            }
        }

        return $html;
    }

    private function isRetryableHttpCode(int $code): bool
    {
        if ($code === 0) {
            return true;
        }

        return in_array($code, [408, 429, 500, 502, 503, 504], true);
    }
}
