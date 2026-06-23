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

final class ChunkingHandler
{
    private const MY_STEP = 'chunking';
    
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
    public function handleChunkingStep($args): void
    {
        // ПРИНУДИТЕЛЬНАЯ УСТАНОВКА КОДИРОВКИ СОЕДИНЕНИЯ
        global $wpdb;
        $wpdb->query("SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci'");
        
        // Remove PHP time limit for heavy AI processing
        if (!ini_get('safe_mode')) {
            @set_time_limit(0);
        }
        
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
            $this->logger->error('chunking', 'INVALID_ARGUMENT_TYPE', 'ChunkingHandler received invalid argument type', [
                'type' => gettype($args),
                'task_uuid' => 'unknown'
            ]);
            return;
        }

        $taskUuid = (string) ($args['task_uuid'] ?? '');
        if ($taskUuid === '') {
            $this->logger->error('chunking', 'MISSING_TASK_UUID', 'ChunkingHandler missing task_uuid', [
                'task_uuid' => 'unknown'
            ]);
            return;
        }
        
        $this->logger->debug('chunking', 'CHUNKING_STARTED', 'Chunking task started', [
            'task_uuid' => $taskUuid
        ]);

        $task = $this->taskManager->getTaskByUuid($taskUuid);
        if ($task === null) {
            return;
        }

        // Idempotency Guard - проверяем текущий статус
        if (($task['status'] ?? '') !== TaskStatus::CHUNKING) {
            $currentStatus = $task['status'] ?? 'EMPTY';
            $reason = "ChunkingHandler - Task {$taskUuid} status is '{$currentStatus}', expected '" . TaskStatus::CHUNKING . "'";
            
            $this->logger->debug('chunking', 'IDEMPOTENCY_SKIP', 'Chunking handler skipped - wrong status', [
                'task_uuid' => $taskUuid,
                'current_status' => $currentStatus,
                'expected_status' => TaskStatus::CHUNKING,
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
            $reason = "ChunkingHandler - Task {$taskUuid} step_current is '{$stepCurrent}', expected '" . self::MY_STEP . "'";
            
            $this->logger->debug('chunking', 'IDEMPOTENCY_SKIP', 'Chunking handler skipped - wrong step', [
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

        try {
            $outlineJson = isset($task['outline_json']) ? json_decode($task['outline_json'], true) : null;
            if (!is_array($outlineJson)) {
                $this->taskManager->failTask($taskUuid, 'CHUNKING_NO_OUTLINE', 'No outline available for chunking');
                return;
            }

            $keywordText = (string) ($task['keyword_text'] ?? '');
            $tone = (string) ($task['tone'] ?? 'professional');
            $languageCode = 'ru'; // TODO: Detect from settings
            
            // CRITICAL: Fix UTF-8 encoding for keyword text
            $keywordText = mb_convert_encoding($keywordText, 'UTF-8', 'UTF-8');
            if (!mb_check_encoding($keywordText, 'UTF-8')) {
                $keywordText = mb_convert_encoding($keywordText, 'UTF-8', 'Windows-1251');
            }

            // Generate 4 chunks sequentially
            $allChunks = [];
            $totalContent = '';
            $imagePrompt = '';

            for ($chunkNum = 1; $chunkNum <= 4; $chunkNum++) {
                $this->logger->debug('chunking', 'GENERATING_CHUNK', "Generating chunk {$chunkNum} of 4", [
                    'task_uuid' => $taskUuid,
                    'chunk_num' => $chunkNum
                ]);

                // Build appropriate prompt based on chunk number
                if ($chunkNum === 1) {
                    $messages = $this->promptBuilder->buildChunk1Prompt($keywordText, $outlineJson, $languageCode);
                } elseif ($chunkNum === 4) {
                    $messages = $this->promptBuilder->buildFinalChunkPrompt($keywordText, $outlineJson, $allChunks, $languageCode);
                } else {
                    $messages = $this->promptBuilder->buildMiddleChunkPrompt($keywordText, $outlineJson, $allChunks, $chunkNum, $languageCode);
                }

                // Generous token limits to prevent truncation
                $tokenLimit = ($chunkNum === 4) ? 3000 : 2000;
                $response = $this->mistralClient->chat($messages, $tokenLimit, 0.3);

                if (!$response['ok']) {
                    $this->taskManager->failTask($taskUuid, 'CHUNKING_API_ERROR', "Chunk {$chunkNum} failed: " . ($response['error'] ?? 'Mistral API error'));
                    return;
                }

                // --- НАЧАЛО БЛОКА ОБРАБОТКИ ОТВЕТА ---

                // 1. УНИВЕРСАЛЬНОЕ ИЗВЛЕЧЕНИЕ ДАННЫХ
                // Извлекаем "payload" из обертки ответа, если она есть
                $payload = $response;
                if (is_array($response) && isset($response['body'])) {
                    $payload = $response['body'];
                }

                // 2. НОРМАЛИЗАЦИЯ В СТРОКУ (ДЛЯ ЛОГОВ И ЧИСТКИ)
                // Если payload уже массив/объект — превращаем в JSON-строку. 
                // Если строка — оставляем как есть.
                if (is_array($payload) || is_object($payload)) {
                    $rawBodyString = json_encode($payload, JSON_UNESCAPED_UNICODE);
                    $isAlreadyParsed = true;
                } else {
                    $rawBodyString = (string) $payload;
                    $isAlreadyParsed = false;
                }

                // 3. БЕЗОПАСНОЕ ЛОГИРОВАНИЕ (Теперь это точно строка!)
                $this->logger->debug('chunking', 'RESPONSE_RECEIVED', 'Response received', [
                    'task_uuid' => $taskUuid,
                    'chunk_num' => $chunkNum,
                    'response_length' => strlen($rawBodyString),
                    'response_snippet' => substr($rawBodyString, 0, 200)
                ]);

                // 4. ПОДГОТОВКА ДАННЫХ ($data)
                if ($isAlreadyParsed && is_array($payload)) {
                    // Если нам пришел уже готовый массив — используем его
                    $data = $payload;
                } else {
                    // Если пришла строка — чистим и декодируем
                    // Убираем BOM и управляющие символы
                    $cleanString = str_replace("\xEF\xBB\xBF", '', $rawBodyString);
                    $cleanString = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $cleanString);

                    // Пытаемся декодировать
                    $data = json_decode(trim($cleanString), true);

                    // Если не вышло — ищем JSON внутри Markdown (```json content ```)
                    if (json_last_error() !== JSON_ERROR_NONE) {
                        if (preg_match('/```json\s*(.*?)\s*```/is', $cleanString, $matches)) {
                            $data = json_decode(trim($matches[1]), true);
                        }
                    }
                    
                    // Если всё ещё нет — пытаемся прочитать как "грязный" JSON
                    if (!is_array($data) && preg_match('/\{(?:[^{}]|(?R))*\}/is', $cleanString, $jsonMatches)) {
                         $data = json_decode($jsonMatches[0], true);
                    }
                }

                // 5. ИЗВЛЕЧЕНИЕ КОНТЕНТА (ФИНАЛЬНЫЙ ЭТАП)
                $chunkHtml = '';

                if (is_array($data) && isset($data['chunk_html'])) {
                    // Сценарий 1: Идеальный JSON
                    $chunkHtml = $data['chunk_html'];
                } elseif (is_array($data) && isset($data['choices'][0]['message']['content'])) {
                    // Сценарий 2: Сырой ответ OpenAI/Mistral (иногда бывает)
                    $content = $data['choices'][0]['message']['content'];
                    // Пробуем распарсить контент внутри message, если он JSON
                    $innerData = json_decode($content, true);
                    $chunkHtml = ($innerData && isset($innerData['chunk_html'])) ? $innerData['chunk_html'] : $content;
                } else {
                    // Сценарий 3: Аварийный (вернулся текст или HTML напрямую)
                    // Если строка длинная и похожа на контент — берем её.
                    if (strlen($rawBodyString) > 50) {
                        $chunkHtml = $rawBodyString;
                        $this->logger->warning('chunking', 'FALLBACK_CONTENT', 'Using raw body string as content fallback', [
                            'task_uuid' => $taskUuid,
                            'chunk_num' => $chunkNum,
                            'content_length' => strlen($rawBodyString)
                        ]);
                    } else {
                        throw new \Exception("Failed to extract chunk_html. JSON Error: " . json_last_error_msg());
                    }
                }

                // Очистка от Markdown оберток, если они попали в HTML
                $chunkHtml = preg_replace('/^```html\s*|\s*```$/', '', trim($chunkHtml));

                // CRITICAL: Decode JSON escape sequences
                $chunkHtml = str_replace('\\n', "\n", $chunkHtml);
                $chunkHtml = str_replace('\\"', '"', $chunkHtml);
                $chunkHtml = str_replace('\\/', '/', $chunkHtml);

                // Remove JSON artifacts aggressively
                $chunkHtml = preg_replace('/^\s*[{,]\s*$/m', '', $chunkHtml);  // Lines with only { or ,
                $chunkHtml = preg_replace('/^,\s*$/m', '', $chunkHtml);        // Lines with only comma
                $chunkHtml = preg_replace('/\n\s*,\s*\n/', "\n", $chunkHtml);  // Comma between newlines
                $chunkHtml = preg_replace('/^\s*[{,]\s*/m', '', $chunkHtml);   // { or , at line start
                $chunkHtml = preg_replace('/\s*[}]\s*$/m', '', $chunkHtml);    // } at line end

                // Remove JSON key-value residuals that leaked into HTML
                $chunkHtml = preg_replace('/,?\s*"section_completed"\s*:\s*"[^"]*"\s*,?/i', '', $chunkHtml);
                $chunkHtml = preg_replace('/,?\s*"section_completed"\s*:\s*\[[^\]]*\]\s*,?/i', '', $chunkHtml);
                $chunkHtml = preg_replace('/,?\s*"word_count"\s*:\s*\d+\s*,?/i', '', $chunkHtml);
                $chunkHtml = preg_replace('/,?\s*"chunk_plaintext"\s*:\s*"[^"]*"\s*,?/is', '', $chunkHtml);
                $chunkHtml = preg_replace('/,?\s*"image_generation_prompt"\s*:\s*"[^"]*"\s*,?/i', '', $chunkHtml);

                // Remove orphan commas between HTML tags
                $chunkHtml = preg_replace('/(>)\s*,\s*(<)/s', '$1$2', $chunkHtml);

                // 6. СОХРАНЕНИЕ
                $chunkData = [
                    'chunk_html' => $chunkHtml,
                    'chunk_plaintext' => strip_tags($chunkHtml),
                    'image_generation_prompt' => $data['image_generation_prompt'] ?? ''
                ];

                // Remove H1 duplicates from chunks 2-4
                if ($chunkNum > 1) {
                    $chunkHtml = preg_replace('/<h1[^>]*>.*?<\/h1>/si', '', $chunkData['chunk_html']);
                    $chunkData['chunk_html'] = $chunkHtml;
                }

                // --- КОНЕЦ БЛОКА ---

                // Validate chunk completeness for ALL chunks
                $plaintext = $chunkData['chunk_plaintext'] ?? '';
                $lastWord = mb_substr(trim($plaintext), -20);

                if (!preg_match('/[.!?»)]$/', $lastWord)) {
                    $this->logger->error('chunking', 'CHUNK_TRUNCATED', "Chunk {$chunkNum} appears truncated", [
                        'task_uuid' => $taskUuid,
                        'chunk_num' => $chunkNum,
                        'last_30_chars' => mb_substr($plaintext, -30)
                    ]);

                    // Fail task if final chunk is truncated
                    if ($chunkNum === 4) {
                        $this->taskManager->failTask($taskUuid, 'CHUNK4_TRUNCATED', 'Final chunk truncated - increase token limit');
                        return;
                    }
                }

                // Additional FAQ check for chunk 4 (simple H3+P format, JSON-LD generated separately)
                if ($chunkNum === 4) {
                    $chunk4Html = $chunkData['chunk_html'] ?? '';

                    // Count H3 tags ending with ? (FAQ questions in simple format)
                    preg_match_all('/<h3[^>]*>[^<]*\?<\/h3>/iu', $chunk4Html, $faqH3Matches);
                    $faqH3Count = count($faqH3Matches[0]);

                    // Count P tags after H3 (FAQ answers)
                    $pAfterH3 = preg_match_all('/<\/h3>\s*<p/i', $chunk4Html);

                    // Detailed FAQ structure logging
                    $this->logger->debug('chunking', 'CHUNK4_FAQ_ANALYSIS', 'Chunk 4 FAQ structure analysis (simple H3+P format)', [
                        'task_uuid' => $taskUuid,
                        'h3_question_count' => $faqH3Count,
                        'p_answers_after_h3' => $pAfterH3,
                        'chunk4_length' => strlen($chunk4Html),
                        'chunk4_tail_300' => substr($chunk4Html, -300)
                    ]);

                    if ($faqH3Count < 5) {
                        $this->logger->warning('chunking', 'FAQ_INSUFFICIENT_QUESTIONS', 'FAQ has less than 5 questions', [
                            'task_uuid' => $taskUuid,
                            'h3_question_count' => $faqH3Count,
                            'expected' => 5
                        ]);
                    }

                    if ($pAfterH3 < $faqH3Count) {
                        $this->logger->error('chunking', 'FAQ_MISSING_ANSWERS', 'Some FAQ questions missing answers (H3 not followed by P)', [
                            'task_uuid' => $taskUuid,
                            'questions' => $faqH3Count,
                            'answers' => $pAfterH3
                        ]);
                    }
                }

                // Validate chunk structure
                if (!isset($chunkData['chunk_html']) || !isset($chunkData['chunk_plaintext'])) {
                    $this->taskManager->failTask($taskUuid, 'CHUNKING_MISSING_FIELDS', "Chunk {$chunkNum} missing required fields");
                    return;
                }

                $this->logger->debug('chunking', 'CHUNK_DECODED', "Chunk {$chunkNum} decoded successfully", [
                    'task_uuid' => $taskUuid,
                    'chunk_num' => $chunkNum
                ]);

                // Add to chunks array
                $allChunks[] = $chunkData;
                $totalContent .= $chunkData['chunk_html'];

                // Extract image prompt from final chunk
                if ($chunkNum === 4 && isset($chunkData['image_generation_prompt'])) {
                    $imagePrompt = $chunkData['image_generation_prompt'];
                }

                $this->logger->debug('chunking', 'CHUNK_ADDED', "Chunk {$chunkNum} added", [
                    'task_uuid' => $taskUuid,
                    'chunk_num' => $chunkNum,
                    'total_length' => strlen($totalContent)
                ]);
            }

            // Собираем финальный контент из всех чанков с валидацией
            $assembledHtml = '';
            $assembledText = '';

            foreach ($allChunks as $i => $chunk) {
                $chunkHtml = $chunk['chunk_html'] ?? '';
                
                // Удаляем H1 из чанков 2-4 (уже реализовано)
                if ($i > 0) {
                    $chunkHtml = preg_replace('/<h1[^>]*>.*?<\/h1>/si', '', $chunkHtml);
                }
                
                // Проверка на обрыв чанка (недописанные теги или предложения)
                if (!$this->isChunkComplete($chunkHtml)) {
                    $this->logger->warning('chunking', 'INCOMPLETE_CHUNK', 
                        "Chunk " . ($i + 1) . " appears incomplete", 
                        ['chunk_length' => strlen($chunkHtml)], 
                        $taskUuid);
                }
                
                $assembledHtml .= $chunkHtml . "\n\n";
                $assembledText .= ($chunk['chunk_plaintext'] ?? '') . "\n\n";
            }

            // Финальная очистка
            $assembledHtml = $this->cleanAssembledHtml($assembledHtml);

            // Debug: Log HTML before fixHtmlArtifacts
            preg_match_all('/<h3[^>]*>[^<]*\?<\/h3>/iu', $assembledHtml, $faqH3Before);
            $this->logger->debug('chunking', 'HTML_BEFORE_FIX', 'HTML before fixHtmlArtifacts', [
                'task_uuid' => $taskUuid,
                'has_h2' => substr_count(strtolower($assembledHtml), '<h2'),
                'has_h3' => substr_count(strtolower($assembledHtml), '<h3'),
                'faq_h3_questions' => count($faqH3Before[0]),
                'html_tail_500' => substr($assembledHtml, -500)
            ]);

            $assembledHtml = $this->fixHtmlArtifacts($assembledHtml);

            // Debug: Log HTML after fixHtmlArtifacts
            preg_match_all('/<h3[^>]*>[^<]*\?<\/h3>/iu', $assembledHtml, $faqH3After);
            $this->logger->debug('chunking', 'HTML_AFTER_FIX', 'HTML after fixHtmlArtifacts', [
                'task_uuid' => $taskUuid,
                'has_h2' => substr_count(strtolower($assembledHtml), '<h2'),
                'has_h3' => substr_count(strtolower($assembledHtml), '<h3'),
                'faq_h3_questions' => count($faqH3After[0]),
                'html_tail_500' => substr($assembledHtml, -500)
            ]);

            // SEO Quality validation
            $qualityIssues = $this->validateSeoQuality($assembledHtml, $keywordText);
            if (!empty($qualityIssues)) {
                $this->logger->warning('chunking', 'SEO_QUALITY_ISSUES', 'Content quality issues', [
                    'task_uuid' => $taskUuid,
                    'issues' => $qualityIssues
                ]);
            }

            // Assemble final content
            $finalData = [
                'content_html' => $assembledHtml,
                'content_plaintext' => strip_tags($assembledHtml),
                'internal_links' => [
                    ['anchor' => 'Подробнее о теме', 'suggested_slug' => 'podrobnee-o-teme'],
                    ['anchor' => 'Дополнительная информация', 'suggested_slug' => 'dopolnitelnaya-informaciya']
                ],
                'lsi_used' => $outlineJson['lsi_terms'] ?? [],
                'quality_self_score' => 85,
                'image_generation_prompt' => $imagePrompt,
                'chunks' => $allChunks // Store chunks for debugging
            ];

            $this->logger->debug('chunking', 'CHUNKS_ASSEMBLED', 'All chunks assembled', [
                'task_uuid' => $taskUuid,
                'final_content_length' => strlen($totalContent)
            ]);

            // Save assembled content
            $chunksJson = wp_json_encode($finalData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($chunksJson === false) {
                $this->taskManager->failTask($taskUuid, 'CHUNKING_JSON_ENCODE_FAILED', 'Failed to encode final JSON');
                return;
            }

            // Build update data - only include image_prompt if non-empty
            // (outline step already saved image_prompt, don't overwrite with empty)
            $updateData = [
                'step2_chunks_json' => $chunksJson,
                'content_html' => $totalContent,
                'content_plaintext' => strip_tags($totalContent),
            ];
            if (!empty($imagePrompt)) {
                $updateData['image_prompt'] = $imagePrompt;
            }

            // Update task status using State Machine
            $this->taskManager->updateTaskState(
                $taskUuid,
                'chunking',
                'assemble',
                'assemble', // ОБЯЗАТЕЛЬНО status = 'assemble' вместо 'assemble_done'
                $updateData
            );

            $this->logger->debug('chunking', 'STATUS_UPDATED', 'Status updated to assemble via State Machine', [
                'task_uuid' => $taskUuid
            ]);

            // CRITICAL: Also update status explicitly for consistency with other handlers
            $this->taskManager->updateStatus($taskUuid, TaskStatus::ASSEMBLE);

            // Enqueue assemble step deterministically via Scheduler
            $enqueued = \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::enqueueStep(
                \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_ASSEMBLE,
                $taskUuid,
                $keywordText
            );

            // Log enqueue result but don't fail task if already scheduled
            if ($enqueued) {
                $this->taskManager->updateProgress($taskUuid, [
                    'status_reason' => 'Assemble step enqueued successfully'
                ]);
                $this->logger->info('chunking', 'ENQUEUE_ASSEMBLE_OK', 'Assemble step queued after chunking', [
                    'task_uuid' => $taskUuid,
                    'hook' => \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_ASSEMBLE,
                ], $taskUuid);
            } else {
                // Don't fail task - action may already be scheduled or will be picked up by reconciliation
                $this->logger->warning('chunking', 'ENQUEUE_ASSEMBLE_WARNING', 'Could not enqueue assemble step (may already exist)', [
                    'task_uuid' => $taskUuid,
                    'hook' => \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_ASSEMBLE,
                ], $taskUuid);
                $this->taskManager->updateProgress($taskUuid, [
                    'status_reason' => 'Assemble status set, enqueue returned false (may already be scheduled)'
                ]);
            }

        } catch (\Throwable $e) {
            $this->taskManager->failTask($taskUuid, 'CHUNKING_EXCEPTION', $e->getMessage());
            $this->logger->error(
                'chunking',
                'CHUNKING_EXCEPTION',
                'Chunking step failed with exception.',
                ['exception' => $e->getMessage()],
                $taskUuid
            );
        }
    }
    
    /**
     * Проверка полноты чанка (нет обрывов)
     */
    private function isChunkComplete(string $html): bool
    {
        // Проверка балансировки тегов
        $openTags = preg_match_all('/<(p|h2|h3|ul|ol|li|div|section)[^>]*>/i', $html);
        $closeTags = preg_match_all('/<\/(p|h2|h3|ul|ol|li|div|section)>/i', $html);
        
        if ($openTags !== $closeTags) {
            return false;
        }
        
        // Проверка на обрыв предложения (нет точки в конце последнего параграфа)
        if (preg_match('/<p[^>]*>(.+?)<\/p>\s*$/si', $html, $matches)) {
            $lastP = trim(strip_tags($matches[1]));
            if (!preg_match('/[.!?»"]$/u', $lastP)) {
                return false;
            }
        }
        
        return true;
    }

    /**
     * Финальная очистка собранного HTML
     */
    private function cleanAssembledHtml(string $html): string
    {
        // Count H2 tags before cleaning for validation
        $h2CountBefore = substr_count(strtolower($html), '<h2');

        // Convert markdown tables to HTML tables (Mistral often ignores HTML table instructions)
        $html = $this->convertMarkdownTablesToHtml($html);

        // Замена длинного тире на дефис (Mistral игнорирует инструкции в промпте)
        $html = str_replace('—', '-', $html);

        // Удаляем множественные переносы строк
        $html = preg_replace('/\n{3,}/', "\n\n", $html);

        // Балансируем теги (ОСТОРОЖНО - может повредить структуру)
        // Применяем только если явно есть незакрытые теги
        $openTags = preg_match_all('/<(p|div|ul|ol|li|h[1-6]|section|article)[^>]*>/i', $html);
        $closeTags = preg_match_all('/<\/(p|div|ul|ol|li|h[1-6]|section|article)>/i', $html);

        if ($openTags !== $closeTags) {
            $html = $this->safeBalanceTags($html);
        }

        // Удаляем пустые параграфы
        $html = preg_replace('/<p[^>]*>\s*<\/p>/i', '', $html);

        // Очищаем от JSON-артефактов (если попали)
        $html = preg_replace('/\{[^}]*"chunk_[^}]*\}/s', '', $html);
        $html = preg_replace('/"chunk_(html|plaintext)":\s*"/i', '', $html);

        // Remove section_completed, word_count, and other JSON key-value residuals
        $html = preg_replace('/,?\s*"section_completed"\s*:\s*"[^"]*"\s*,?/i', '', $html);
        $html = preg_replace('/,?\s*"word_count"\s*:\s*\d+\s*,?/i', '', $html);
        $html = preg_replace('/,?\s*"chunk_plaintext"\s*:\s*"[^"]*"\s*,?/is', '', $html);
        $html = preg_replace('/,?\s*"image_generation_prompt"\s*:\s*"[^"]*"\s*,?/i', '', $html);

        // Remove orphan JSON brackets/braces that survived previous cleanup
        $html = preg_replace('/^\s*[\[\{]\s*$/m', '', $html);
        $html = preg_replace('/^\s*[\]\}]\s*$/m', '', $html);

        // Remove orphan commas between HTML blocks
        $html = preg_replace('/(>)\s*,\s*(<)/s', '$1$2', $html);
        $html = preg_replace('/^\s*,\s*$/m', '', $html);

        // Разбиваем длинные параграфы (>600 символов) - НО не внутри FAQ
        $html = preg_replace_callback('/<p[^>]*>([^<]{600,}?)<\/p>/si', function($matches) {
            $text = $matches[1];

            // Не разбиваем если это внутри FAQ (короткие ответы)
            if (mb_strlen($text) < 800) {
                return $matches[0];
            }

            // Ищем точку после 300 символов для разбивки
            if (preg_match('/^(.{300,}?\.)\s+(.+)$/su', $text, $parts)) {
                return '<p>' . $parts[1] . '</p>' . "\n" . '<p>' . $parts[2] . '</p>';
            }

            return $matches[0];
        }, $html);

        // Добавляем пробелы после знаков препинания (если забыли)
        $html = preg_replace('/([.,!?])([А-ЯA-Z])/u', '$1 $2', $html);

        // Validate H2 count after cleaning (should not decrease)
        $h2CountAfter = substr_count(strtolower($html), '<h2');
        if ($h2CountAfter < $h2CountBefore) {
            // H2 tags were lost - this is a bug, log it
            $this->logger->warning('chunking', 'H2_TAGS_LOST', 'H2 tags lost during HTML cleanup', [
                'h2_before' => $h2CountBefore,
                'h2_after' => $h2CountAfter
            ]);
        }

        return trim($html);
    }

    /**
     * Fix UTF-8 encoding inside JSON values
     * RADICAL METHOD: Fix all possible encoding issues
     */
    /**
     * Validate SEO 2026 requirements
     */
    private function validateSeoQuality(string $html, string $keyword): array
    {
        $issues = [];

        // H1 check
        $h1Count = substr_count(strtolower($html), '<h1');
        if ($h1Count !== 1) {
            $issues[] = "H1 count: {$h1Count} (required: 1)";
        }

        // H1 keyword check
        if (preg_match('/<h1[^>]*>(.*?)<\/h1>/is', $html, $match)) {
            if (stripos(strip_tags($match[1]), $keyword) === false) {
                $issues[] = 'H1 missing main keyword';
            }
        }

        // H2 check - article MUST have H2 structure (SEO best practice: 6+ H2 for ~1000 word articles)
        $h2Count = substr_count(strtolower($html), '<h2');
        if ($h2Count < 6) {
            $issues[] = "H2 count: {$h2Count} (minimum: 6 for proper SEO structure)";
        }

        // H2 with id attributes for navigation (optional but recommended)
        preg_match_all('/<h2[^>]*id=["\'][^"\']+["\'][^>]*>/i', $html, $h2WithId);
        $h2IdCount = count($h2WithId[0]);
        if ($h2IdCount < $h2Count && $h2Count > 0) {
            // This is now a soft warning, not critical
            // $issues[] = "H2 tags without id attribute: " . ($h2Count - $h2IdCount);
        }

        // FAQ check - simple format: H3 (question) + P (answer)
        // Count H3 tags ending with ? as FAQ questions
        preg_match_all('/<h3[^>]*>[^<]*\?<\/h3>/i', $html, $faqQuestions);
        $faqQuestionCount = count($faqQuestions[0]);

        if ($faqQuestionCount < 5) {
            $issues[] = "FAQ questions (h3 ending with ?): {$faqQuestionCount} (minimum: 5)";
        }

        // Check that each H3 question is followed by a P answer
        $h3Count = substr_count(strtolower($html), '<h3');
        $pAfterH3 = preg_match_all('/<\/h3>\s*<p/i', $html);
        if ($pAfterH3 < $faqQuestionCount) {
            $issues[] = "FAQ: some questions missing answers (h3 not followed by p)";
        }

        // Freshness check
        if (stripos($html, '2026') === false) {
            $issues[] = 'No 2026 freshness signals';
        }

        // Content length check
        $plaintext = strip_tags($html);
        $wordCount = str_word_count($plaintext, 0, 'АБВГДЕЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯабвгдежзийклмнопрстуфхцчшщъыьэюя');
        if ($wordCount < 1500) {
            $issues[] = "Word count: ~{$wordCount} (minimum: 1500 for comprehensive article)";
        }

        return $issues;
    }

    /**
     * Fix HTML artifacts from JSON parsing
     * NOTE: Microdata is NOT injected here - JSON-LD schema is generated separately by helper
     */
    private function fixHtmlArtifacts(string $html): string
    {
        // Convert single quotes to double in standard HTML attributes
        $html = preg_replace("/href='([^']+)'/", 'href="$1"', $html);
        $html = preg_replace("/id='([^']+)'/", 'id="$1"', $html);
        $html = preg_replace("/class='([^']+)'/", 'class="$1"', $html);
        $html = preg_replace("/src='([^']+)'/", 'src="$1"', $html);
        $html = preg_replace("/alt='([^']+)'/", 'alt="$1"', $html);

        // Remove any microdata attributes if Mistral added them (not needed - JSON-LD generated separately)
        $html = preg_replace('/\s*itemscope[^>]*/i', '', $html);
        $html = preg_replace('/\s*itemtype=["\'][^"\']*["\']/i', '', $html);
        $html = preg_replace('/\s*itemprop=["\'][^"\']*["\']/i', '', $html);

        // Remove any remaining JSON artifacts
        $html = preg_replace('/^[\s\{,]+/', '', $html);
        $html = preg_replace('/[\}\s]+$/', '', $html);

        // Fix escape sequences that slipped through
        $html = str_replace('\\n', "\n", $html);
        $html = str_replace('\\"', '"', $html);

        // Remove duplicate spaces (but preserve newlines)
        $html = preg_replace('/[ \t]{2,}/', ' ', $html);

        // Proper line breaks for readability
        $html = preg_replace('/<\/p>\s*<p/', "</p>\n<p", $html);
        $html = preg_replace('/<\/h2>\s*</', "</h2>\n<", $html);
        $html = preg_replace('/<\/h3>\s*</', "</h3>\n<", $html);
        $html = preg_replace('/<\/ul>\s*</', "</ul>\n<", $html);
        $html = preg_replace('/<\/ol>\s*</', "</ol>\n<", $html);
        $html = preg_replace('/<\/table>\s*</', "</table>\n<", $html);
        $html = preg_replace('/<\/div>\s*<div/', "</div>\n<div", $html);

        return trim($html);
    }

    /**
     * Convert markdown-style tables to HTML <table> tags.
     * Mistral often returns markdown tables despite explicit HTML-only instructions.
     */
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

    private function fixJsonUtf8Encoding(string $json): string
{
    if (empty($json)) return '';

    // 1. Если видим характерные признаки "кракозябр" (Ð или Â), 
    // значит UTF-8 интерпретирован как Latin1. Исправляем это.
    if (strpos($json, 'Ð') !== false || strpos($json, 'Â') !== false) {
        // Это "схлопывает" двухбайтовые кракозябры в нормальные русские буквы
        $fixed = mb_convert_encoding($json, 'ISO-8859-1', 'UTF-8');
        $fixed = mb_convert_encoding($fixed, 'UTF-8', 'ISO-8859-1');
        
        // Проверяем, стал ли JSON валидным после этого
        json_decode($fixed);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $fixed;
        }
        $json = $fixed;
    }

    // 2. Очистка от невидимых управляющих символов (Control characters),
    // которые вызывают "Control character error" в json_decode
    $json = preg_replace('/[\x00-\x1F\x7F]/u', '', $json);

    // 3. Удаляем BOM (Byte Order Mark), если он есть
    $bom = pack('H*','EFBBBF');
    $json = preg_replace("/^$bom/", '', $json);

    return trim($json);
}
}
