<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Actions\Handlers;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Infra\ActionScheduler\Scheduler;
use TSE\ContentGenerator\Domain\Content\PromptBuilder;
use TSE\ContentGenerator\Infra\Mistral\MistralClient;
use TSE\ContentGenerator\Domain\Tasks\TaskManager;
use TSE\ContentGenerator\Domain\Tasks\TaskStatus;
use TSE\ContentGenerator\Infra\Logger;

final class OutlineHandler
{
    private const MY_STEP = 'planning';
    
    private TaskManager $taskManager;
    private PromptBuilder $promptBuilder;
    private MistralClient $mistralClient;
    private Logger $logger;

    public function __construct(
        TaskManager $taskManager,
        PromptBuilder $promptBuilder,
        MistralClient $mistralClient,
        Logger $logger
    ) {
        $this->taskManager = $taskManager;
        $this->promptBuilder = $promptBuilder;
        $this->mistralClient = $mistralClient;
        $this->logger = $logger;
    }

    /**
     * @param array|string $args
     */
    public function handleOutlineStep($args): void
    {
        // Remove PHP time limit for heavy AI processing
        if (!ini_get('safe_mode')) {
            @set_time_limit(0);
        }
        
        try {
            // Handle string argument from Action Scheduler
            if (is_string($args)) {
                $decoded_args = json_decode($args, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded_args)) {
                    $args = $decoded_args;
                } else {
                    $args = ['task_uuid' => $args];
                }
            }

            if (!is_array($args)) {
                $this->logger->error('outline', 'INVALID_ARGUMENT_TYPE', 'Invalid argument type for outline handler', [
                    'type' => gettype($args),
                    'task_uuid' => 'unknown'
                ]);
                return;
            }

            $taskUuid = (string) ($args['task_uuid'] ?? '');
            if ($taskUuid === '') {
                $this->logger->error('outline', 'MISSING_TASK_UUID', 'Missing task_uuid for outline handler', [
                    'task_uuid' => 'missing'
                ]);
                return;
            }

            $this->logger->debug('outline', 'HANDLER_CALLED', 'Outline handler called', [
                'task_uuid' => $taskUuid
            ]);
            // ВСЕГДА ОБРАБАТЫВАЕМ: Обновляем все поля из JSON, даже если outline_json существует
            $task = $this->taskManager->getTaskByUuid($taskUuid);
            if ($task === null) {
                $this->logger->debug('outline', 'TASK_NOT_FOUND', 'Task not found for UUID', [
                    'task_uuid' => $taskUuid
                ]);
                return;
            }

            // Idempotency Guard - проверяем текущий статус
            if (($task['status'] ?? '') !== TaskStatus::PLANNING) {
                $currentStatus = $task['status'] ?? 'EMPTY';
                $reason = "OutlineHandler - Task {$taskUuid} status is '{$currentStatus}', expected '" . TaskStatus::PLANNING . "'";
                
                $this->logger->debug('outline', 'IDEMPOTENCY_SKIP', 'Outline handler skipped - wrong status', [
                    'task_uuid' => $taskUuid,
                    'current_status' => $currentStatus,
                    'expected_status' => TaskStatus::PLANNING,
                    'reason' => $reason
                ]);
                
                $this->taskManager->updateProgress($taskUuid, [
                    'status_reason' => $reason . ' - Wrong status, skipping'
                ]);
                return;
            }

            // Дополнительная проверка step_current для двойной защиты
            if (($task['step_current'] ?? '') !== self::MY_STEP) {
                $stepCurrent = $task['step_current'] ?? 'EMPTY';
                $reason = "OutlineHandler - Task {$taskUuid} step_current is '{$stepCurrent}', expected '" . self::MY_STEP . "'";
                
                $this->logger->debug('outline', 'IDEMPOTENCY_SKIP', 'Outline handler skipped - wrong step', [
                    'task_uuid' => $taskUuid,
                    'step_current' => $stepCurrent,
                    'expected_step' => self::MY_STEP,
                    'reason' => $reason
                ]);
                
                $this->taskManager->updateProgress($taskUuid, [
                    'status_reason' => $reason . ' - Wrong step, skipping'
                ]);
                return;
            }

            $this->logger->debug('outline', 'PROCESSING_OUTLINE', 'Processing outline for task', [
                'task_uuid' => $taskUuid
            ]);

            $keywordText = (string) ($task['keyword_text'] ?? '');
            if ($keywordText === '') {
                $this->logger->debug('outline', 'EMPTY_KEYWORD', 'Keyword text is empty', [
                    'task_uuid' => $taskUuid
                ]);
                return;
            }
            
            // CRITICAL: Fix UTF-8 encoding for keyword text
            $keywordText = mb_convert_encoding($keywordText, 'UTF-8', 'UTF-8');
            if (!mb_check_encoding($keywordText, 'UTF-8')) {
                $keywordText = mb_convert_encoding($keywordText, 'UTF-8', 'Windows-1251');
            }

            $languageCode = 'ru'; // TODO: Detect from settings

            $this->logger->debug('outline', 'PROMPT_PREPARATION', 'Starting prompt preparation', [
                'task_uuid' => $taskUuid,
                'language_code' => $languageCode
            ]);

            $messages = $this->promptBuilder->buildOutlinePrompt($keywordText, $languageCode);
            $this->logger->debug('outline', 'PROMPT_PREPARED', 'Prompt prepared', [
                'task_uuid' => $taskUuid,
                'message_count' => count($messages)
            ]);

            $this->logger->debug('outline', 'SENDING_REQUEST', 'Sending request to Mistral', [
                'task_uuid' => $taskUuid
            ]);
            
            // Check MistralClient initialization
            if (empty($this->mistralClient)) {
                $this->logger->error('outline', 'CLIENT_NOT_INITIALIZED', 'MistralClient is not initialized', [
                    'task_uuid' => $taskUuid
                ]);
                $this->taskManager->failTask($taskUuid, 'LLM_CLIENT_NOT_INITIALIZED', 'MistralClient not initialized');
                return;
            }
            
            $response = $this->mistralClient->chat($messages, 4000, 0.3);
            $this->logger->debug('outline', 'RESPONSE_RECEIVED', 'Mistral response received', [
                'task_uuid' => $taskUuid,
                'response_ok' => $response['ok'] ? 'true' : 'false'
            ]);
            
            if (!$response['ok']) {
                $this->logger->error('outline', 'API_ERROR', 'Mistral API error', [
                    'task_uuid' => $taskUuid,
                    'error' => $response['error'] ?? 'Unknown error'
                ]);
                $this->taskManager->failTask($taskUuid, 'LLM_API_ERROR', $response['error'] ?? 'Mistral API error');
                return;
            }

            $this->logger->debug('outline', 'PROCESSING_RESPONSE', 'Processing response content', [
                'task_uuid' => $taskUuid
            ]);
            
            $content = $response['body']['choices'][0]['message']['content'] ?? '';

            // Aggressive pre-cleaning
            $content = trim($content);
            $content = preg_replace('/^```json\s*/i', '', $content);
            $content = preg_replace('/^```\s*/i', '', $content);
            $content = preg_replace('/\s*```\s*$/i', '', $content);
            $content = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $content);

            if (empty($content)) {
                $this->logger->error('outline', 'EMPTY_CONTENT', 'Empty content from AI', [
                    'task_uuid' => $taskUuid
                ]);
                $this->taskManager->failTask($taskUuid, 'LLM_EMPTY_RESPONSE', 'Empty response from AI');
                return;
            }
            
            $this->logger->debug('outline', 'CONTENT_RECEIVED', 'Content received from AI', [
                'task_uuid' => $taskUuid,
                'content_length' => strlen($content)
            ]);
            
            // Красивый вывод в лог с правильной кириллицей
            $log_preview = json_encode(json_decode($content), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            $this->logger->debug('outline', 'CONTENT_PREVIEW', 'Content preview', [
                'task_uuid' => $taskUuid,
                'preview_length' => strlen($log_preview)
            ]);

            $this->logger->debug('outline', 'DECODING_JSON', 'Starting JSON decoding', [
                'task_uuid' => $taskUuid,
                'content_length' => strlen($content),
                'content_preview' => mb_substr($content, 0, 200)
            ]);

            // Step 1: Try to extract valid JSON from content
            $extractedJson = $this->extractJsonFromContent($content);
            if ($extractedJson !== null) {
                $outlineJson = json_decode($extractedJson, true);
                if (is_array($outlineJson)) {
                    $this->logger->debug('outline', 'JSON_EXTRACTED', 'JSON extracted successfully', [
                        'task_uuid' => $taskUuid
                    ]);
                }
            } else {
                $outlineJson = null;
            }

            // Step 2: If extraction failed, try repair
            if (!is_array($outlineJson)) {
                $jsonError = json_last_error_msg();
                $this->logger->warning('outline', 'INVALID_JSON', 'Invalid JSON from AI, attempting repair', [
                    'task_uuid' => $taskUuid,
                    'json_error' => $jsonError,
                    'content_preview' => mb_substr($content, 0, 500)
                ]);

                // Try to repair common JSON issues
                $repairedContent = $this->repairJson($content);
                if ($repairedContent !== null) {
                    $this->logger->debug('outline', 'ATTEMPTING_REPAIR', 'Attempting to repair JSON', [
                        'task_uuid' => $taskUuid
                    ]);
                    $outlineJson = json_decode($repairedContent, true);
                    if (is_array($outlineJson)) {
                        $this->logger->info('outline', 'JSON_REPAIR_SUCCESS', 'JSON repair successful', [
                            'task_uuid' => $taskUuid
                        ]);
                    } else {
                        $this->logger->error('outline', 'JSON_REPAIR_FAILED', 'JSON repair failed', [
                            'task_uuid' => $taskUuid,
                            'json_error' => json_last_error_msg(),
                            'repaired_preview' => mb_substr($repairedContent, 0, 500)
                        ]);
                        $this->taskManager->failTask($taskUuid, 'LLM_JSON_PARSE_ERROR', "Invalid JSON from AI: {$jsonError}");
                        return;
                    }
                } else {
                    $this->logger->error('outline', 'JSON_REPAIR_IMPOSSIBLE', 'JSON repair failed, could not fix', [
                        'task_uuid' => $taskUuid,
                        'content_full' => $content,
                        'content_length' => strlen($content),
                        'first_char' => ord(substr($content, 0, 1)),
                        'last_char' => ord(substr($content, -1))
                    ]);
                    $this->taskManager->failTask($taskUuid, 'LLM_JSON_PARSE_ERROR', "Invalid JSON from AI: {$jsonError}");
                    return;
                }
            }
            $this->logger->debug('outline', 'JSON_DECODED', 'JSON decoded successfully', [
                'task_uuid' => $taskUuid,
                'keys' => implode(', ', array_keys($outlineJson))
            ]);

            // Store outline and transition to next step using State Machine
            $this->logger->debug('outline', 'STORING_OUTLINE', 'Storing outline and transitioning', [
                'task_uuid' => $taskUuid
            ]);
            try {
                // Генерируем task_fingerprint
                $keywordText = (string) ($task['keyword_text'] ?? '');
                $outlineJsonString = wp_json_encode($outlineJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $taskFingerprint = md5($keywordText . $outlineJsonString);

                // Получаем category_id - приоритет: id > slug > name
                $categoryId = $this->resolveCategoryId($outlineJson['category'] ?? []);

                // Ensure category data in outline has correct hierarchy_path
                $outlineJson = $this->ensureCategoryHierarchyPath($outlineJson, $categoryId);
                
                // Robust image prompt - fallback если отсутствует
                $imagePrompt = $outlineJson['image_prompt'] ?? '';
                if (empty($imagePrompt)) {
                    $metaTitle = $outlineJson['meta']['title'] ?? '';
                    $imagePrompt = $metaTitle . ' фотореалистичная иллюстрация';
                    $this->logger->debug('outline', 'FALLBACK_PROMPT', 'Using fallback image prompt', [
                        'task_uuid' => $taskUuid,
                        'prompt_length' => strlen($imagePrompt)
                    ]);
                }
                
                $this->taskManager->updateTaskState(
                    $taskUuid,
                    'planning',
                    'chunking',
                    'chunking', // ОБЯЗАТЕЛЬНО status = 'chunking' вместо 'chunking_done'
                    [
                        'outline_json' => wp_json_encode($outlineJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'meta_title' => $outlineJson['meta']['title'] ?? '',
                        'meta_description' => $outlineJson['meta']['description'] ?? '',
                        'image_prompt' => $imagePrompt,
                        'lsi_terms_json' => isset($outlineJson['lsi_terms']) ? wp_json_encode($outlineJson['lsi_terms'], JSON_UNESCAPED_UNICODE) : '',
                        'planner_context_json' => isset($outlineJson['uniqueness_strategy']) ? wp_json_encode($outlineJson['uniqueness_strategy'], JSON_UNESCAPED_UNICODE) : '',
                        'category_id' => $categoryId,
                        'tone' => $outlineJson['tone'] ?? 'professional',
                        'task_fingerprint' => $taskFingerprint,
                    ]
                );
                
                // Обновление статуса и постановка в очередь следующего шага
                $this->taskManager->updateStatus($taskUuid, TaskStatus::CHUNKING);
                Scheduler::enqueueStep(Scheduler::HOOK_STEP_CHUNKING, $taskUuid, $keywordText);
                
            } catch (Exception $e) {
                $this->logger->error('outline', 'STATE_UPDATE_FAILED', 'State update error', [
                    'task_uuid' => $taskUuid,
                    'error' => $e->getMessage()
                ]);
                $this->taskManager->failTask($taskUuid, 'TASK_STATE_UPDATE_FAILED', "State update failed: " . $e->getMessage());
                return;
            }
            
            $this->logger->debug('outline', 'OUTLINE_SUCCESS', 'Outline handler completed successfully', [
                'task_uuid' => $taskUuid
            ]);
            // REMOVED ALL STATUS CHECKS - LET TASK EXECUTE IN ANY STATUS

        } catch (\Throwable $e) {
            $this->logger->error('outline', 'HANDLER_CRASHED', 'Outline handler crashed', [
                'task_uuid' => $taskUuid ?? 'unknown',
                'error' => $e->getMessage()
            ]);
            if (isset($taskUuid)) {
                $this->taskManager->failTask($taskUuid, 'OUTLINE_EXCEPTION', $e->getMessage());
                $this->logger->error(
                    'outline',
                    'OUTLINE_EXCEPTION',
                    'Outline step failed with exception.',
                    ['exception' => $e->getMessage()],
                    $taskUuid
                );
            }
        }
    }

    /**
     * Attempt to repair common JSON issues
     */
    private function repairJson(string $json): ?string
    {
        $jsonString = trim($json);

        // Strategy 1: Extract JSON from markdown code blocks
        if (preg_match('/```(?:json)?\s*([\s\S]*?)\s*```/i', $jsonString, $matches)) {
            $jsonString = trim($matches[1]);
        }

        // Strategy 2: Find JSON object by locating first { and last }
        $firstBrace = strpos($jsonString, '{');
        $lastBrace = strrpos($jsonString, '}');
        if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
            $extracted = substr($jsonString, $firstBrace, $lastBrace - $firstBrace + 1);
            json_decode($extracted);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $extracted;
            }
            $jsonString = $extracted;
        }

        // Strategy 3: Remove BOM and invisible characters
        $jsonString = preg_replace('/[\x00-\x1F\x7F]/u', '', $jsonString);
        $jsonString = preg_replace('/^\xEF\xBB\xBF/', '', $jsonString);

        // Strategy 4: Fix common JSON syntax issues
        // Remove trailing commas before closing brackets
        $jsonString = preg_replace('/,\s*([}\]])/', '$1', $jsonString);
        // Remove leading commas after opening brackets
        $jsonString = preg_replace('/([{\[])\s*,/', '$1', $jsonString);

        // Strategy 5: Balance brackets (for truncated responses)
        $openBrackets = substr_count($jsonString, '{');
        $closeBrackets = substr_count($jsonString, '}');
        $openSquares = substr_count($jsonString, '[');
        $closeSquares = substr_count($jsonString, ']');

        if ($openBrackets > $closeBrackets) {
            // Remove trailing comma if present before adding closing braces
            $jsonString = rtrim($jsonString);
            $jsonString = rtrim($jsonString, ',');
            $jsonString .= str_repeat('}', $openBrackets - $closeBrackets);
        }
        if ($openSquares > $closeSquares) {
            $jsonString = rtrim($jsonString);
            $jsonString = rtrim($jsonString, ',');
            $jsonString .= str_repeat(']', $openSquares - $closeSquares);
        }

        // Try to decode after all repairs
        json_decode($jsonString);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $jsonString;
        }

        // Strategy 6: Try to fix unescaped quotes in values
        $jsonString = preg_replace('/(?<!\\\\)\\n/', '\\n', $jsonString);

        json_decode($jsonString);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $jsonString;
        }

        // Strategy 7: Last resort - find JSON between first { and last }
        $first = strpos($json, '{');
        $last = strrpos($json, '}');
        if ($first !== false && $last !== false && $last > $first) {
            $extracted = substr($json, $first, $last - $first + 1);
            // Balance brackets
            $open = substr_count($extracted, '{');
            $close = substr_count($extracted, '}');
            if ($open > $close) {
                $extracted .= str_repeat('}', $open - $close);
            }
            $extracted = preg_replace('/,\s*([}\]])/', '$1', $extracted);
            json_decode($extracted);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $extracted;
            }
        }

        return null;
    }

    /**
     * Extract JSON from mixed content (text + JSON)
     */
    private function extractJsonFromContent(string $content): ?string
    {
        $content = trim($content);

        // Try direct parse first
        $decoded = json_decode($content, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $content;
        }

        // Try to extract from markdown code block
        if (preg_match('/```(?:json)?\s*([\s\S]*?)\s*```/i', $content, $matches)) {
            $extracted = trim($matches[1]);
            $decoded = json_decode($extracted, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $extracted;
            }
        }

        // Try to find JSON object in content
        $firstBrace = strpos($content, '{');
        if ($firstBrace !== false) {
            // Find matching closing brace
            $depth = 0;
            $inString = false;
            $escape = false;
            $len = strlen($content);

            for ($i = $firstBrace; $i < $len; $i++) {
                $char = $content[$i];

                if ($escape) {
                    $escape = false;
                    continue;
                }

                if ($char === '\\') {
                    $escape = true;
                    continue;
                }

                if ($char === '"' && !$escape) {
                    $inString = !$inString;
                    continue;
                }

                if (!$inString) {
                    if ($char === '{') {
                        $depth++;
                    } elseif ($char === '}') {
                        $depth--;
                        if ($depth === 0) {
                            $extracted = substr($content, $firstBrace, $i - $firstBrace + 1);
                            $decoded = json_decode($extracted, true);
                            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                                return $extracted;
                            }
                            break;
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * Resolve category ID from AI response with multiple fallback strategies.
     *
     * Priority:
     * 1. Direct ID from AI (if valid WP category)
     * 2. Slug matching
     * 3. Name matching (fuzzy)
     * 4. Fallback to "Прочее"
     *
     * @param array<string, mixed> $categoryData
     */
    private function resolveCategoryId(array $categoryData): ?int
    {
        // Strategy 1: Direct ID from AI
        if (isset($categoryData['id'])) {
            $id = (int) $categoryData['id'];
            if ($id > 0) {
                // Validate that this category actually exists
                $term = get_term($id, 'category');
                if ($term && !is_wp_error($term)) {
                    $this->logger->debug('outline', 'CATEGORY_RESOLVED_BY_ID', 'Category resolved by direct ID', [
                        'category_id' => $id,
                        'category_name' => $term->name
                    ]);
                    return $id;
                }
                $this->logger->warning('outline', 'CATEGORY_ID_INVALID', 'AI returned invalid category ID', [
                    'invalid_id' => $id
                ]);
            }
        }

        // Strategy 2: Slug matching
        $slug = $categoryData['slug'] ?? '';
        if (!empty($slug)) {
            $term = get_term_by('slug', $slug, 'category');
            if ($term && !is_wp_error($term)) {
                $this->logger->debug('outline', 'CATEGORY_RESOLVED_BY_SLUG', 'Category resolved by slug', [
                    'category_id' => $term->term_id,
                    'category_slug' => $slug
                ]);
                return (int) $term->term_id;
            }
        }

        // Strategy 3: Name matching (exact first, then fuzzy)
        $name = $categoryData['name'] ?? '';
        if (!empty($name)) {
            // Exact match
            $term = get_term_by('name', $name, 'category');
            if ($term && !is_wp_error($term)) {
                $this->logger->debug('outline', 'CATEGORY_RESOLVED_BY_NAME', 'Category resolved by exact name', [
                    'category_id' => $term->term_id,
                    'category_name' => $name
                ]);
                return (int) $term->term_id;
            }

            // Fuzzy match - try to find category containing the name
            $allCategories = get_categories(['hide_empty' => false]);
            foreach ($allCategories as $cat) {
                // Case-insensitive contains
                if (mb_stripos($cat->name, $name) !== false || mb_stripos($name, $cat->name) !== false) {
                    $this->logger->debug('outline', 'CATEGORY_RESOLVED_BY_FUZZY', 'Category resolved by fuzzy name match', [
                        'category_id' => $cat->term_id,
                        'ai_name' => $name,
                        'matched_name' => $cat->name
                    ]);
                    return (int) $cat->term_id;
                }
            }
        }

        // Strategy 4: Fallback to "Прочее"
        $this->logger->debug('outline', 'CATEGORY_FALLBACK', 'Using fallback category "Прочее"', [
            'ai_category_data' => $categoryData
        ]);
        return $this->taskManager->getCategoryIdBySlug('prochee');
    }

    /**
     * Ensure the outline's category data has correct hierarchy_path.
     * If AI provided incorrect or missing hierarchy, rebuild it from WordPress data.
     *
     * @param array<string, mixed> $outlineJson
     * @param int|null $resolvedCategoryId
     * @return array<string, mixed>
     */
    private function ensureCategoryHierarchyPath(array $outlineJson, ?int $resolvedCategoryId): array
    {
        if ($resolvedCategoryId === null || $resolvedCategoryId <= 0) {
            // No valid category - ensure fallback data
            if (!isset($outlineJson['category'])) {
                $outlineJson['category'] = [];
            }
            $outlineJson['category']['id'] = 0;
            $outlineJson['category']['name'] = 'Прочее';
            $outlineJson['category']['hierarchy_path'] = 'Прочее';
            return $outlineJson;
        }

        // Get the term data from WordPress
        $term = get_term($resolvedCategoryId, 'category');
        if (!$term || is_wp_error($term)) {
            return $outlineJson;
        }

        // Build hierarchy path from WordPress data (authoritative source)
        $hierarchyPath = $this->buildHierarchyPathForCategory($resolvedCategoryId);

        // Ensure category array exists
        if (!isset($outlineJson['category'])) {
            $outlineJson['category'] = [];
        }

        // Update with verified data
        $outlineJson['category']['id'] = $resolvedCategoryId;
        $outlineJson['category']['name'] = $term->name;
        $outlineJson['category']['hierarchy_path'] = $hierarchyPath;

        $this->logger->debug('outline', 'CATEGORY_HIERARCHY_ENSURED', 'Category hierarchy path verified/updated', [
            'category_id' => $resolvedCategoryId,
            'category_name' => $term->name,
            'hierarchy_path' => $hierarchyPath
        ]);

        return $outlineJson;
    }

    /**
     * Build hierarchy path for a category from WordPress data.
     * Returns string like "Ремонт → Плитка → Керамогранит"
     */
    private function buildHierarchyPathForCategory(int $categoryId): string
    {
        $path = [];
        $currentId = $categoryId;
        $visited = [];

        while ($currentId > 0 && !isset($visited[$currentId])) {
            $visited[$currentId] = true;
            $term = get_term($currentId, 'category');

            if (!$term || is_wp_error($term)) {
                break;
            }

            array_unshift($path, $term->name);
            $currentId = (int) $term->parent;
        }

        return implode(' → ', $path);
    }
}
