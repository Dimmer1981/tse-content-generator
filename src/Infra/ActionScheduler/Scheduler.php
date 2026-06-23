<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Infra\ActionScheduler;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Actions\Handlers\GenerationHandler;
use TSE\ContentGenerator\Actions\Handlers\OutlineHandler;
use TSE\ContentGenerator\Actions\Handlers\ChunkingHandler;
use TSE\ContentGenerator\Actions\Handlers\ImageHandler;
use TSE\ContentGenerator\Domain\Orchestrator\OrchestratorService;

final class Scheduler
{
    public const GROUP = 'tse-cg';

    public const HOOK_GENERATE_CONTENT = 'tse_cg_generate_content';
    public const HOOK_STEP_OUTLINE    = 'tse_cg_step_outline';
    public const HOOK_STEP_CHUNKING   = 'tse_cg_step_chunking';
    public const HOOK_STEP_IMAGE      = 'tse_cg_step_image';
    public const HOOK_STEP_ASSEMBLE   = 'tse_cg_step_assemble';
    public const HOOK_STEP_SIMILARITY = 'tse_cg_step_similarity';
    public const HOOK_STEP_PUBLISH    = 'tse_cg_step_publish';

    private GenerationHandler $generationHandler;
    private OutlineHandler $outlineHandler;
    private ChunkingHandler $chunkingHandler;
    private ImageHandler $imageHandler;
    private OrchestratorService $orchestrator;

    public function __construct(
        GenerationHandler $generationHandler,
        OutlineHandler $outlineHandler,
        ChunkingHandler $chunkingHandler,
        ImageHandler $imageHandler,
        OrchestratorService $orchestrator
    ) {
        $this->generationHandler = $generationHandler;
        $this->outlineHandler = $outlineHandler;
        $this->chunkingHandler = $chunkingHandler;
        $this->imageHandler = $imageHandler;
        $this->orchestrator = $orchestrator;
        
        // Extend Action Scheduler time limit to 30 minutes for heavy AI processing
        add_filter('action_scheduler_run_schedule_time_limit', function($limit) {
            return 1800; // 30 minutes
        });
    }

    public function registerHooks(): void
    {
        // Register main content generation hook
        add_action(self::HOOK_GENERATE_CONTENT, [$this->orchestrator, 'run'], 10, 1);
        
        // Register all async task handlers
        add_action(self::HOOK_STEP_OUTLINE, [$this->outlineHandler, 'handleOutlineStep'], 10, 1);
        add_action(self::HOOK_STEP_CHUNKING, [$this->chunkingHandler, 'handleChunkingStep'], 10, 1);
        add_action(self::HOOK_STEP_IMAGE, [$this->imageHandler, 'handleImageStep'], 10, 1);
        add_action(self::HOOK_STEP_ASSEMBLE, [$this->generationHandler, 'handleAssembleStep'], 10, 1);
        add_action(self::HOOK_STEP_SIMILARITY, [$this->generationHandler, 'handleSimilarityStep'], 10, 1);
        add_action(self::HOOK_STEP_PUBLISH, [$this->generationHandler, 'handlePublishStep'], 10, 1);
    }

    /**
     * Enqueue action with task_uuid and keyword for better visibility.
     *
     * @param string $hook Action hook name
     * @param string $taskUuid Task UUID
     * @param string $keyword Keyword text for display in Action Scheduler
     * @return bool Success
     */
    public static function enqueueStep(string $hook, string $taskUuid, string $keyword = ''): bool
    {
        $args = [
            'task_uuid' => $taskUuid,
            'keyword' => $keyword,
        ];

        return self::enqueue($hook, $args);
    }

    /**
     * @param array<string,mixed> $args
     * @return bool
     */
    public static function enqueue(string $hook, array $args): bool
    {
        // Format args for better visibility in Action Scheduler admin
        $displayInfo = self::formatArgsForDisplay($args);
        error_log("TSE DEBUG: Scheduler::enqueue - hook: {$hook} | {$displayInfo}");

        if (!function_exists('as_enqueue_async_action')) {
            error_log("TSE ERROR: Scheduler::enqueue - as_enqueue_async_action function not available");
            // Guard is handled elsewhere; fail silently here.
            return false;
        }

        // CRITICAL: Use unique=true to prevent duplicate actions
        $result = as_enqueue_async_action($hook, $args, self::GROUP, true);

        // With unique=true:
        // - result > 0 = new action created with this ID
        // - result = 0 = action already scheduled (this is OK, not an error!)
        // - result = false = actual failure

        if ($result === false) {
            error_log("TSE ERROR: Scheduler::enqueue FAILED for hook={$hook} | {$displayInfo}");
            return false;
        }

        // result=0 means "already scheduled" - this is SUCCESS, not failure!
        if ($result === 0) {
            error_log("TSE DEBUG: Scheduler::enqueue - already scheduled (OK) hook={$hook} | {$displayInfo}");
            return true; // Return true because action WILL run
        }

        error_log("TSE DEBUG: Scheduler::enqueue - SUCCESS (ID: {$result}) hook={$hook} | {$displayInfo}");
        return true;
    }

    /**
     * Format args for readable display in logs and Action Scheduler.
     */
    private static function formatArgsForDisplay(array $args): string
    {
        $parts = [];

        if (isset($args['task_uuid'])) {
            // Show short UUID for readability
            $shortUuid = substr($args['task_uuid'], 0, 8);
            $parts[] = "uuid:{$shortUuid}";
        }

        if (isset($args['keyword']) && !empty($args['keyword'])) {
            // Truncate long keywords
            $keyword = mb_substr($args['keyword'], 0, 40, 'UTF-8');
            if (mb_strlen($args['keyword'], 'UTF-8') > 40) {
                $keyword .= '...';
            }
            $parts[] = "kw:\"{$keyword}\"";
        }

        return !empty($parts) ? implode(' | ', $parts) : json_encode($args, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Enqueue orchestrator tick - главный "пульс" системы
     * Запускает оркестратор без аргументов для поиска и создания новой задачи
     */
    public static function enqueueOrchestratorTick(): bool
    {
        error_log("TSE DEBUG: Scheduler::enqueueOrchestratorTick - Starting orchestrator tick");
        
        if (!function_exists('as_enqueue_async_action')) {
            error_log("TSE ERROR: Scheduler::enqueueOrchestratorTick - as_enqueue_async_action function not available");
            return false;
        }

        // Запускаем оркестратор БЕЗ аргументов - он сам найдет и создаст задачу
        $result = as_enqueue_async_action(
            self::HOOK_GENERATE_CONTENT, 
            [], // Пустые аргументы - оркестратор сам найдет ключевое слово
            self::GROUP, 
            true // unique=true для предотвращения дублей
        );
        
        $success = ($result !== false && $result >= 0);
        
        if ($result > 0) {
            error_log("TSE DEBUG: Scheduler::enqueueOrchestratorTick - SUCCESS (ID: {$result}) - orchestrator will find and start new task");
        } elseif ($result === 0) {
            error_log("TSE DEBUG: Scheduler::enqueueOrchestratorTick - DUPLICATE PREVENTED - orchestrator tick already scheduled");
        } else {
            error_log("TSE DEBUG: Scheduler::enqueueOrchestratorTick - FAILED (result: " . var_export($result, true) . ")");
        }
        
        return $success;
    }
}
