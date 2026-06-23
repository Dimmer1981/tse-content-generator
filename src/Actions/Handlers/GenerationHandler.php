<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Actions\Handlers;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Infra\ActionScheduler\Scheduler;
use TSE\ContentGenerator\Domain\Content\Generator;
use TSE\ContentGenerator\Domain\Content\InternalLinker;
use TSE\ContentGenerator\Domain\Content\SimilarityChecker;
use TSE\ContentGenerator\Domain\Tasks\TaskManager;
use TSE\ContentGenerator\Domain\Tasks\TaskStatus;
use TSE\ContentGenerator\Domain\Services\MediaProcessor;
use TSE\ContentGenerator\Infra\Logger;
use wpdb;

final class GenerationHandler
{
    private TaskManager $taskManager;
    private Generator $generator;
    private SimilarityChecker $similarityChecker;
    private InternalLinker $internalLinker;
    private MediaProcessor $mediaProcessor;
    private Logger $logger;
    private wpdb $db;

    public function __construct(
        TaskManager $taskManager,
        Generator $generator,
        SimilarityChecker $similarityChecker,
        InternalLinker $internalLinker,
        MediaProcessor $mediaProcessor,
        Logger $logger,
        wpdb $db
    ) {
        $this->taskManager = $taskManager;
        $this->generator = $generator;
        $this->similarityChecker = $similarityChecker;
        $this->internalLinker = $internalLinker;
        $this->mediaProcessor = $mediaProcessor;
        $this->logger = $logger;
        $this->db = $db;
    }

    /**
     * @param array|string $args
     */
    public function handleAssembleStep($args): void
    {
        error_log("TSE CRITICAL [AssembleHandler] INVOKED");
        error_log("  - args type: " . gettype($args));
        error_log("  - args dump: " . json_encode($args));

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
            $this->logger->debug('generation', 'INVALID_ARGUMENT_TYPE', 'Invalid argument type for assembly handler', [
                'type' => gettype($args),
                'task_uuid' => 'unknown'
            ]);
            return;
        }

        $taskUuid = (string) ($args['task_uuid'] ?? '');
        if ($taskUuid === '') {
            $this->logger->error('generation', 'MISSING_TASK_UUID', 'Missing task_uuid for assembly handler', [
                'task_uuid' => 'missing'
            ]);
            return;
        }
        
        $this->logger->debug('generation', 'ASSEMBLY_STARTED', 'Assembly task started', [
            'task_uuid' => $taskUuid
        ]);

        $task = $this->taskManager->getTaskByUuid($taskUuid);
        
        // ПОСЛЕ получения $task
        error_log("TSE CRITICAL [AssembleHandler] Task loaded:");
        if ($task) {
            error_log("  - step_current: " . ($task['step_current'] ?? 'NULL'));
            error_log("  - status: " . ($task['status'] ?? 'NULL'));
            error_log("  - expected: step='assemble', status='assemble_pending'");
        } else {
            error_log("  - task NOT FOUND in DB");
        }
        
        if ($task === null) {
            return;
        }

        // Idempotency Guard - проверяем текущий статус
        if (($task['status'] ?? '') !== TaskStatus::ASSEMBLE) {
            $currentStatus = $task['status'] ?? 'EMPTY';
            $reason = "GenerationHandler - Task {$taskUuid} status is '{$currentStatus}', expected '" . TaskStatus::ASSEMBLE . "'";
            
            $this->logger->debug('generation', 'IDEMPOTENCY_SKIP', 'Generation handler skipped - wrong status', [
                'task_uuid' => $taskUuid,
                'current_status' => $currentStatus,
                'expected_status' => TaskStatus::ASSEMBLE,
                'reason' => $reason
            ]);
            
            $this->logger->warn('generation', 'IDEMPOTENCY_SKIP', 'Assemble skipped by guard - wrong status', [
                'task_uuid' => $taskUuid,
                'current_status' => $currentStatus,
                'expected_status' => TaskStatus::ASSEMBLE,
                'reason' => $reason
            ], $taskUuid);
            
            $this->taskManager->updateProgress($taskUuid, [
                'status_reason' => $reason . ' - Wrong status, skipping'
            ]);
            return;
        }

        // Дополнительная проверка step_current для двойной защиты
        if (($task['step_current'] ?? '') !== 'assemble') {
            $stepCurrent = $task['step_current'] ?? 'EMPTY';
            $reason = "GenerationHandler - Task {$taskUuid} step_current is '{$stepCurrent}', expected 'assemble'";
            
            $this->logger->debug('generation', 'IDEMPOTENCY_SKIP', 'Generation handler skipped - wrong step', [
                'task_uuid' => $taskUuid,
                'step_current' => $stepCurrent,
                'expected_step' => 'assemble',
                'reason' => $reason
            ]);
            
            $this->logger->warn('generation', 'IDEMPOTENCY_SKIP', 'Assemble skipped by guard - wrong step', [
                'task_uuid' => $taskUuid,
                'step_current' => $stepCurrent,
                'expected_step' => 'assemble',
                'reason' => $reason
            ], $taskUuid);
            
            $this->taskManager->updateProgress($taskUuid, [
                'status_reason' => $reason . ' - Wrong step, skipping'
            ]);
            return;
        }

        try {
            $this->generator->assemble($taskUuid);
            
            // КРИТИЧЕСКАЯ ПРОВЕРКА: content_html не должен быть пустым после сборки
            $updatedTask = $this->taskManager->getTaskByUuid($taskUuid);
            $assembledHtml = $updatedTask['content_html'] ?? '';
            
            if (empty($assembledHtml)) {
                $this->taskManager->failTask($taskUuid, 'ASSEMBLE_EMPTY_CONTENT', 'Assembly produced empty content');
                $this->logger->error('generation', 'ASSEMBLY_EMPTY', 'Assembly completed but content_html is empty - Task failed officially', [
                    'task_uuid' => $taskUuid
                ]);
                return;
            }
            
            // Extract keyword for logging and scheduler
            $keywordText = (string) ($updatedTask['keyword_text'] ?? $task['keyword_text'] ?? '');

            $this->logger->debug('generation', 'ASSEMBLY_SUCCESS', 'Assembly completed successfully', [
                'task_uuid' => $taskUuid,
                'keyword' => $keywordText,
                'html_length' => strlen($assembledHtml)
            ]);

            // Update status using State Machine - только при успехе
            $this->taskManager->updateTaskState(
                $taskUuid,
                'assemble',
                'image',
                'image', // ОБЯЗАТЕЛЬНО status = 'image'
                []
            );

            // Обновление статуса и постановка в очередь следующего шага
            $this->taskManager->updateStatus($taskUuid, TaskStatus::IMAGE);
            Scheduler::enqueueStep(Scheduler::HOOK_STEP_IMAGE, $taskUuid, $keywordText);

        } catch (\Throwable $e) {
            $this->taskManager->failTask($taskUuid, 'ASSEMBLE_EXCEPTION', $e->getMessage());

            $this->logger->error(
                'generation',
                'ASSEMBLE_EXCEPTION',
                'Assemble step failed.',
                ['exception' => $e->getMessage()],
                $taskUuid
            );
        }
    }

    
    /**
     * @param array|string $args
     */
    public function handleSimilarityStep($args): void
    {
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
            return;
        }

        $taskUuid = (string) ($args['task_uuid'] ?? '');
        if ($taskUuid === '') {
            return;
        }

        $task = $this->taskManager->getTaskByUuid($taskUuid);
        if ($task === null) {
            return;
        }

        // Extract keyword for logging and scheduler
        $keywordText = (string) ($task['keyword_text'] ?? '');

        // Idempotency Guard - проверяем текущий статус
        if (($task['status'] ?? '') !== TaskStatus::SIMILARITY) {
            $currentStatus = $task['status'] ?? 'EMPTY';
            $reason = "GenerationHandler - Task {$taskUuid} status is '{$currentStatus}', expected '" . TaskStatus::SIMILARITY . "'";

            $this->logger->debug('generation', 'IDEMPOTENCY_SKIP', 'Similarity handler skipped - wrong status', [
                'task_uuid' => $taskUuid,
                'keyword' => $keywordText,
                'current_status' => $currentStatus,
                'expected_status' => TaskStatus::SIMILARITY,
                'reason' => $reason
            ]);

            $this->taskManager->updateProgress($taskUuid, [
                'status_reason' => $reason . ' - Wrong status, skipping'
            ]);

            if ($currentStatus === 'finished') {
                Scheduler::enqueueStep(Scheduler::HOOK_STEP_PUBLISH, $taskUuid, $keywordText);
            }
            return;
        }

        $threshold = (int) get_option('tse_cg_similarity_threshold', 85);
        $threshold = max(0, min(100, $threshold));

        $contentHtml = $this->taskManager->getAssembledHtmlByUuid($taskUuid);
        if (trim($contentHtml) === '') {
            $this->taskManager->failTask($taskUuid, 'SIMILARITY_NO_CONTENT', 'No assembled content found for similarity check.');

            $this->logger->error(
                'similarity',
                'SIMILARITY_NO_CONTENT',
                'Similarity check failed: missing assembled content.',
                ['threshold' => $threshold],
                $taskUuid
            );
            return;
        }

        $result = $this->similarityChecker->checkInternalSimilarity($contentHtml, $threshold);

        $this->taskManager->updateSimilarityResult(
            $taskUuid,
            (int) $result['score'],
            $result['match_id'] !== null ? [(int) $result['match_id']] : []
        );

        $this->logger->info(
            'similarity',
            'SIMILARITY_CHECK',
            'Internal similarity check completed.',
            [
                'threshold' => $threshold,
                'score' => (int) $result['score'],
                'is_safe' => (bool) $result['is_safe'],
                'match_id' => $result['match_id'],
            ],
            $taskUuid
        );

        if ((bool) $result['is_safe'] === true) {
            // НЕ меняем статус на FINISHED здесь - только после успешной публикации!
            // Оставляем статус SIMILARITY и передаем в PUBLISH
            Scheduler::enqueueStep(Scheduler::HOOK_STEP_PUBLISH, $taskUuid, $keywordText);
            return;
        }

        $matchId = (int) ($result['match_id'] ?? 0);

        $this->taskManager->failTask($taskUuid, 'SIMILARITY_DUPLICATE', sprintf('Duplicate detected with post ID %d (score: %d, threshold: %d)', $matchId, (int) $result['score'], $threshold));
        
        $this->logger->error(
            'generation',
            'SIMILARITY_DUPLICATE',
            'Similarity check failed - duplicate content detected',
            [
                'match_id' => $matchId,
                'score' => (int) $result['score'],
                'threshold' => $threshold,
                'task_uuid' => $taskUuid,
            ],
            $taskUuid
        );

        $this->logger->error(
            'similarity',
            'TASK_REJECTED_DUPLICATE',
            'Task rejected due to internal duplicate similarity.',
            [
                'threshold' => $threshold,
                'score' => (int) $result['score'],
                'match_id' => $matchId,
            ],
            $taskUuid
        );
    }

    /**
     * @param array|string $args
     */
    public function handlePublishStep($args): void
    {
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
            $this->logger->error(
                'generation',
                'PUBLISH_BAD_ARGS',
                'Publish step received invalid arguments type',
                [
                    'hook' => 'tse_cg_step_publish',
                    'args_type' => gettype($args),
                    'raw_args' => is_scalar($args) ? (string)$args : null,
                ]
            );
            return;
        }

        $taskUuid = (string) ($args['task_uuid'] ?? '');
        if ($taskUuid === '') {
            $this->logger->error(
                'generation',
                'PUBLISH_NO_TASK_UUID',
                'Publish step received empty task_uuid',
                [
                    'hook' => 'tse_cg_step_publish',
                    'args' => $args,
                ]
            );
            return;
        }

        $task = $this->taskManager->getTaskByUuid($taskUuid);
        if ($task === null) {
            $this->logger->error(
                'generation',
                'PUBLISH_TASK_NOT_FOUND',
                'Publish step could not find task',
                [
                    'task_uuid' => $taskUuid,
                ]
            );
            return;
        }

        // Idempotency Guard - проверяем текущий статус
        // Publish handler может принимать как SIMILARITY (после проверки), так и FINISHED (повторные вызовы)
        $currentStatus = $task['status'] ?? '';
        if ($currentStatus !== TaskStatus::SIMILARITY && $currentStatus !== TaskStatus::FINISHED) {
            $reason = "GenerationHandler - Task {$taskUuid} status is '{$currentStatus}', expected '" . TaskStatus::SIMILARITY . "' or '" . TaskStatus::FINISHED . "'";
            
            $this->logger->error('generation', 'INVALID_PUBLISH_STATUS', 'Invalid status for publish step', [
                'task_uuid' => $taskUuid,
                'status' => $currentStatus,
                'expected' => TaskStatus::SIMILARITY . ' or ' . TaskStatus::FINISHED,
                'reason' => $reason
            ]);
            return;
        }

        try {
            $this->logger->debug('generation', 'PUBLISH_STARTED', 'Starting publish step', [
                'task_uuid' => $taskUuid
            ]);
            
            // Если пост уже опубликован (статус FINISHED и post_id существует), пропускаем
            if ($currentStatus === TaskStatus::FINISHED && !empty($task['post_id'])) {
                $this->logger->info('generation', 'PUBLISH_ALREADY_DONE', 'Post already published', [
                    'task_uuid' => $taskUuid,
                    'post_id' => $task['post_id']
                ]);
                return;
            }
            
            $this->generator->publish($taskUuid);
            
            // Проверяем наличие post_id после публикации
            $publishedTask = $this->taskManager->getTaskByUuid($taskUuid);
            $postId = $publishedTask['post_id'] ?? 0;
            
            if (empty($postId)) {
                $this->taskManager->failTask($taskUuid, 'PUBLISH_NO_POST_ID', 'Publish completed but no post_id created');
                $this->logger->error('generation', 'PUBLISH_NO_POST_ID', 'Publish completed but no post_id created', [
                    'task_uuid' => $taskUuid
                ]);
                return;
            }
            
            $this->logger->info('generation', 'PUBLISH_SUCCESS', 'Task published successfully', [
                'task_uuid' => $taskUuid,
                'post_id' => $postId
            ]);

            // Update status using State Machine - ТОЛЬКО ПОСЛЕ УСПЕШНОЙ ПУБЛИКАЦИИ
            $this->taskManager->updateTaskState(
                $taskUuid,
                'similarity',
                'finished',
                'finished',
                []
            );

            // ═══ CHAIN: Trigger orchestrator to start the NEXT task ═══
            // This is the critical link that keeps the pipeline running continuously.
            // Without this, the system would only start a new task on the 15-min cron tick.
            Scheduler::enqueueOrchestratorTick();

            $this->logger->info('generation', 'ORCHESTRATOR_CHAINED', 'Orchestrator tick enqueued after successful publish — next task will start.', [
                'task_uuid' => $taskUuid,
                'post_id' => $postId,
            ]);
        } catch (\Throwable $e) {
            $errorMsg = $e->getMessage();
            $this->taskManager->failTask($taskUuid, 'PUBLISH_EXCEPTION', $errorMsg);
            
            $this->logger->error(
                'generation',
                'PUBLISH_EXCEPTION',
                'Publish failed: ' . $errorMsg,
                [
                    'exception' => $errorMsg,
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'trace' => $e->getTraceAsString(),
                ],
                $taskUuid
            );
        }
    }

    /**
     * @param array<int,int> $matches
     */
    protected function processInternalLinking(string $taskUuid, array $matches): void
    {
        if ($matches === []) {
            $this->logger->info(
                'internal_linking',
                'INTERNAL_LINKS_SKIPPED',
                'No similarity matches available for internal linking.',
                ['max_links' => 2, 'match_count' => 0],
                $taskUuid
            );
            return;
        }

        $html = $this->taskManager->getAssembledHtmlByUuid($taskUuid);
        if (trim($html) === '') {
            $this->logger->info(
                'internal_linking',
                'INTERNAL_LINKS_SKIPPED',
                'No assembled HTML found for internal linking.',
                ['max_links' => 2, 'match_count' => count($matches)],
                $taskUuid
            );
            return;
        }

        // Calculate remaining links to respect global cap ≤2
        $existingLinks = $this->countInternalLinks($html);
        $remaining = max(0, 2 - $existingLinks);
        
        if ($remaining === 0) {
            $this->logger->info(
                'internal_linking',
                'INTERNAL_LINKS_SKIPPED',
                'Maximum internal links (2) already present.',
                ['existing_links' => $existingLinks, 'max_links' => 2],
                $taskUuid
            );
            return;
        }

        $linked = $this->internalLinker->injectLinks($html, $matches, $remaining);

        if ($linked === $html) {
            $this->logger->info(
                'internal_linking',
                'INTERNAL_LINKS_SKIPPED',
                'No internal linking opportunities found.',
                ['max_links' => 2, 'match_count' => count($matches)],
                $taskUuid
            );
            return;
        }

        $this->taskManager->updateAssembledHtmlByUuid($taskUuid, $linked);

        $this->logger->info(
            'internal_linking',
            'INTERNAL_LINKS_INJECTED',
            'Internal linking injected before publish.',
            ['max_links' => 2, 'match_count' => count($matches)],
            $taskUuid
        );
    }

    /**
     * Count existing internal links in HTML
     */
    private function countInternalLinks(string $html): int
    {
        $host = (string) parse_url(home_url(), PHP_URL_HOST);
        if ($host === '') {
            // if we cannot determine host, accept any relative link as internal
            return preg_match_all('/<a\s+[^>]*href=(["\'])(\/(?!\/)[^"\']*)\1/i', $html);
        }

        $host = preg_quote($host, '/');

        return preg_match_all(
            '/<a\s+[^>]*href=(["\'])(?:\/(?!\/)|https?:\/\/' . $host . ')(?:[^"\']*)\1/i',
            $html
        );
    }
}
