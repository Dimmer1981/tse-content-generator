<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Orchestrator;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Domain\Tasks\TaskManager;
use TSE\ContentGenerator\Domain\Tasks\TaskStatus;
use TSE\ContentGenerator\Infra\Logger;
use TSE\ContentGenerator\Infra\ActionScheduler\Scheduler;
use wpdb;

final class OrchestratorService
{
    private wpdb $db;
    private TaskManager $tasks;
    private Logger $logger;

    private string $keywordsTable;
    private string $tasksTable;
    private string $logsTable;

    public function __construct(wpdb $db, TaskManager $tasks)
    {
        $this->db = $db;
        $this->tasks = $tasks;
        $this->logger = new Logger(); // <-- ВАЖНО

        $this->keywordsTable = $this->db->prefix . TSE_CG_TABLE_KEYWORDS;
        $this->tasksTable  = $this->db->prefix . TSE_CG_TABLE_TASKS;
        $this->logsTable   = $this->db->prefix . TSE_CG_TABLE_LOGS;
    }

    public function run($args = null): void
    {
        if (!is_array($args)) {
            $args = [];
        }

        $this->logger->debug('orchestrator', 'HANDLER_STARTED', 'tse_cg_generate_content handler started');
        
        // Get task UUID from action scheduler arguments
        $taskUuid = (string) ($args['task_uuid'] ?? '');
        
        if (empty($taskUuid)) {
            // Если аргументов нет - запускаем новую задачу
            $this->logger->debug('orchestrator', 'NO_TASK_UUID', 'No task UUID provided, starting new task');
            $this->startNewTask();
            return;
        }
        
        $this->logger->debug('orchestrator', 'TASK_STARTED', 'Task UUID started execution', [
            'task_uuid' => $taskUuid
        ]);
        
        // Get task details to log keyword
        $taskDetails = $this->db->get_row(
            $this->db->prepare(
                "SELECT keyword_text FROM {$this->tasksTable} WHERE task_uuid = %s",
                $taskUuid
            ),
            ARRAY_A
        );
        
        $keyword = $taskDetails['keyword_text'] ?? 'UNKNOWN';
        $this->logger->debug('orchestrator', 'TASK_STARTED_WITH_KEYWORD', 'Task started execution for keyword', [
            'task_uuid' => $taskUuid,
            'keyword' => $keyword
        ]);
        
        // Log task start with keyword
        $this->log(
            'info',
            'task_started',
            "Task execution started for keyword: {$keyword}",
            ['task_uuid' => $taskUuid]
        );
        
        // Если task_uuid передан, но это не наш случай - просто выходим
        // Оркестратор теперь только запускает новые задачи
        $this->logger->debug('orchestrator', 'TASK_UUID_PROVIDED', 'Task UUID provided but orchestrator only starts new tasks', [
            'task_uuid' => $taskUuid
        ]);
    }

    /**
     * Start new task by finding and locking a keyword.
     * PRIORITY 0: Recover orphaned tasks (active state but no pending Action Scheduler action).
     * PRIORITY 1: Resume existing planning tasks first (orphans from recovery/restart).
     * PRIORITY 2: Create new task from pending keyword.
     */
    private function startNewTask(): void
    {
        // 1) Autopilot enabled?
        $autopilot = absint(get_option('tse_cg_auto_pilot', 0));
        if ($autopilot !== 1) {
            $this->log('info', 'autopilot_disabled', 'Autopilot is disabled; orchestrator exit.');
            return;
        }

        // 1.2) Global pause check
        $globalPause = absint(get_option('tse_cg_global_pause', 0));
        if ($globalPause === 1) {
            $this->log('info', 'global_pause_active', 'Global pause is active; orchestrator exit.');
            return;
        }

        // 1.3) CRITICAL: Recover orphaned tasks BEFORE concurrent check.
        // Tasks stuck in active states without a pending Action Scheduler action
        // would block the slot forever. Re-enqueue them so they can progress.
        $this->recoverOrphanedTasks();

        // 1.5) CRITICAL: Check Max Concurrent Tasks limit
        // Option: tse_cg_safety_buffer_limit (registered in SettingsPage as "Макс. параллельных задач")
        $maxConcurrent = absint(get_option('tse_cg_safety_buffer_limit', 1));
        if ($maxConcurrent < 1) {
            $maxConcurrent = 1; // Minimum 1 concurrent task
        }

        // STALE TASK TIMEOUT: Tasks stuck for more than 45 minutes are considered stale.
        // Reduced from 2 hours: typical step completes in 2-5 min, 45 min is generous.
        $staleMinutes = 45;
        $staleThreshold = gmdate('Y-m-d H:i:s', time() - ($staleMinutes * 60));

        // Count active tasks:
        // - NOT finished, NOT failed, NOT planning
        // - AND updated within the stale threshold (not stale)
        $activeCount = (int) $this->db->get_var(
            $this->db->prepare(
                "SELECT COUNT(*) FROM {$this->tasksTable}
                 WHERE status NOT IN ('finished', 'failed', 'planning')
                 AND updated_at > %s",
                $staleThreshold
            )
        );

        // Also count stale tasks for logging
        $staleCount = (int) $this->db->get_var(
            $this->db->prepare(
                "SELECT COUNT(*) FROM {$this->tasksTable}
                 WHERE status NOT IN ('finished', 'failed', 'planning')
                 AND updated_at <= %s",
                $staleThreshold
            )
        );

        if ($staleCount > 0) {
            $this->log('warn', 'stale_tasks_detected', 'Found stale tasks (not counted against concurrent limit).', [
                'stale_count' => $staleCount,
                'stale_threshold_minutes' => $staleMinutes
            ]);
        }

        if ($activeCount >= $maxConcurrent) {
            $this->log('info', 'max_concurrent_reached', 'Max concurrent tasks limit reached; orchestrator exit.', [
                'active_count' => $activeCount,
                'stale_count' => $staleCount,
                'max_concurrent' => $maxConcurrent
            ]);
            return;
        }

        $this->log('debug', 'concurrent_check_passed', 'Concurrent tasks check passed', [
            'active_count' => $activeCount,
            'stale_count' => $staleCount,
            'max_concurrent' => $maxConcurrent,
            'available_slots' => $maxConcurrent - $activeCount
        ]);

        // ──────────────────────────────────────────────────────────
        // PRIORITY 1: Resume existing planning task (orphans from recovery/restart)
        // These tasks already have a keyword locked; just need outline enqueued.
        // ──────────────────────────────────────────────────────────
        $planningTask = $this->db->get_row(
            "SELECT task_uuid, keyword_text
             FROM {$this->tasksTable}
             WHERE status = 'planning' AND step_current = 'planning'
             ORDER BY created_at ASC
             LIMIT 1",
            ARRAY_A
        );

        if (is_array($planningTask) && !empty($planningTask['task_uuid'])) {
            $taskUuid = (string) $planningTask['task_uuid'];
            $keywordText = (string) ($planningTask['keyword_text'] ?? '');

            $this->log('info', 'resume_orphaned_planning', 'Resuming existing planning task (orphan).', [
                'task_uuid' => $taskUuid,
                'keyword' => $keywordText,
            ]);

            Scheduler::enqueueStep(Scheduler::HOOK_STEP_OUTLINE, $taskUuid, $keywordText);
            return;
        }

        // ──────────────────────────────────────────────────────────
        // PRIORITY 2: Create new task from pending keyword
        // ──────────────────────────────────────────────────────────

        // 2) Posts per day limit
        $limit = absint(get_option('tse_cg_posts_per_day', 5));
        if ($limit <= 0) {
            $this->log('info', 'daily_limit_zero', 'Posts-per-day limit is 0; continuing without limit.');
            $limit = 50;
        }

        // 3) Count tasks created today
        $createdToday = (int) $this->db->get_var(
            "SELECT COUNT(*) FROM {$this->tasksTable} WHERE DATE(created_at) = CURDATE()"
        );

        if ($createdToday >= $limit) {
            $this->log(
                'info',
                'daily_limit_reached',
                'Daily task induction limit reached; orchestrator exit.',
                ['created_today' => $createdToday, 'limit' => $limit]
            );
            return;
        }

        // 4) Lock one pending keyword using SELECT FOR UPDATE
        $this->db->query('START TRANSACTION');

        $keyword = $this->db->get_row(
            "SELECT id, keyword_text, category_hint_id
                 FROM {$this->keywordsTable}
                 WHERE status = 'new'
                 ORDER BY id ASC
                 LIMIT 1
                 FOR UPDATE",
            ARRAY_A
        );

        if (!is_array($keyword) || empty($keyword['id'])) {
            $this->db->query('ROLLBACK');
            $this->log('info', 'no_pending_keywords', 'No pending keywords and no orphaned planning tasks; orchestrator exit.');
            return;
        }

        $keywordId  = (int) $keyword['id'];
        $keywordText = (string) ($keyword['keyword_text'] ?? '');
        $categoryId = (int) ($keyword['category_hint_id'] ?? 0);

        if (trim($keywordText) === '') {
            $this->db->query('ROLLBACK');
            $this->log('warn', 'keyword_invalid_text', 'Keyword has empty text; skipping claim.', ['keyword_id' => $keywordId]);
            return;
        }

        // 5) Update keyword status to 'locked'
        $updated = $this->db->update(
            $this->keywordsTable,
            ['status' => 'locked'],
            ['id' => $keywordId],
            ['%s'],
            ['%d']
        );

        if ($updated === false) {
            $this->db->query('ROLLBACK');
            $this->log('error', 'keyword_lock_failed', 'Failed to lock keyword', ['keyword_id' => $keywordId]);
            return;
        }

        $this->db->query('COMMIT');

        $this->log('debug', 'keyword_locked', 'Keyword locked successfully', [
            'keyword_id' => $keywordId,
            'keyword_text' => $keywordText
        ]);

        // 6) Create task and enqueue outline step
        $taskUuid = $this->tasks->createTaskFromKeyword($keywordText, $categoryId);

        if ($taskUuid === '') {
            // Rollback keyword status on task creation failure
            $this->db->update(
                $this->keywordsTable,
                ['status' => 'new'],
                ['id' => $keywordId],
                ['%s'],
                ['%d']
            );

            $this->log('error', 'task_create_failed', 'Task creation failed after claim.', [
                'keyword_id' => $keywordId,
                'keyword' => $keywordText,
                'category_id' => $categoryId,
            ]);
            return;
        }

        // 7) Немедленно ставим в очередь первый шаг конвейера
        $this->log('debug', 'enqueue_outline', 'Enqueuing outline step for new task', [
            'task_uuid' => $taskUuid,
            'keyword_id' => $keywordId,
            'keyword' => $keywordText
        ]);

        Scheduler::enqueueStep(Scheduler::HOOK_STEP_OUTLINE, $taskUuid, $keywordText);

        $this->log('info', 'task_created_and_enqueued', 'Task created and outline step enqueued.', [
            'keyword_id' => $keywordId,
            'task_uuid' => $taskUuid,
            'keyword' => $keywordText,
        ]);
    }

    /**
     * Maximum orphaned tasks to re-enqueue per orchestrator run.
     * Prevents flooding Action Scheduler when many tasks are stuck
     * (e.g., all hit API rate limit simultaneously).
     */
    private const MAX_ORPHAN_RECOVERY_PER_RUN = 3;

    /**
     * Maximum times a task can be recovered before being marked as failed.
     * Prevents infinite recovery loops for permanently stuck tasks.
     * Uses transient: tse_orphan_count_{task_uuid}
     */
    private const MAX_ORPHAN_RECOVERIES = 5;

    /**
     * Recover orphaned tasks: tasks in active FSM states (chunking, assemble,
     * image, similarity) that have NO pending or in-progress Action Scheduler
     * action. Without this, orphaned tasks block the concurrent slot forever
     * (until the stale timeout expires), preventing new tasks from starting.
     *
     * Limits:
     * - Max 3 recoveries per orchestrator run (avoid queue flooding)
     * - Max 5 total recoveries per task (avoid infinite loops)
     *
     * Common causes of orphaned tasks:
     * - Action Scheduler action failed/was cancelled
     * - PHP fatal error during handler execution
     * - Server restart while action was running
     * - Action Scheduler queue was cleared manually
     */
    private function recoverOrphanedTasks(): void
    {
        $activeTasks = $this->db->get_results(
            "SELECT task_uuid, keyword_text, status
             FROM {$this->tasksTable}
             WHERE status IN ('chunking', 'assemble', 'image', 'similarity')
             ORDER BY updated_at ASC",
            ARRAY_A
        );

        if (!is_array($activeTasks) || empty($activeTasks)) {
            return;
        }

        $asTable = $this->db->prefix . 'actionscheduler_actions';
        $recovered = 0;
        $skippedMaxRecovery = 0;

        foreach ($activeTasks as $task) {
            // Limit recoveries per run to avoid flooding the queue
            if ($recovered >= self::MAX_ORPHAN_RECOVERY_PER_RUN) {
                break;
            }

            $taskUuid = (string) ($task['task_uuid'] ?? '');
            $status = (string) ($task['status'] ?? '');
            $keyword = (string) ($task['keyword_text'] ?? '');

            if ($taskUuid === '' || $status === '') {
                continue;
            }

            $hook = $this->getHookForStatus($status);
            if ($hook === null) {
                continue;
            }

            // Check if this task has a pending or in-progress action in Action Scheduler
            $hasPendingAction = (int) $this->db->get_var(
                $this->db->prepare(
                    "SELECT COUNT(*) FROM {$asTable}
                     WHERE hook = %s
                     AND status IN ('pending', 'in-progress')
                     AND args LIKE %s",
                    $hook,
                    '%' . $this->db->esc_like($taskUuid) . '%'
                )
            );

            if ($hasPendingAction > 0) {
                continue; // Task has a live action, not orphaned
            }

            // Check recovery counter — fail task if exceeded max recoveries
            $recoveryKey = 'tse_orphan_count_' . $taskUuid;
            $recoveryCount = (int) get_transient($recoveryKey);

            if ($recoveryCount >= self::MAX_ORPHAN_RECOVERIES) {
                $skippedMaxRecovery++;

                $this->log('error', 'orphan_max_recoveries', 'Task exceeded max orphan recoveries — marking as failed.', [
                    'task_uuid'      => $taskUuid,
                    'status'         => $status,
                    'recovery_count' => $recoveryCount,
                    'max_recoveries' => self::MAX_ORPHAN_RECOVERIES,
                ]);

                // Mark task as failed to free the slot
                $this->tasks->updateStatus($taskUuid, TaskStatus::FAILED);
                $this->tasks->updateProgress($taskUuid, [
                    'status_reason' => "Orphan recovery limit reached ({$recoveryCount}/" . self::MAX_ORPHAN_RECOVERIES . "). "
                        . "Task was stuck on '{$status}' step and repeatedly lost its Action Scheduler action.",
                ]);
                delete_transient($recoveryKey);
                continue;
            }

            // Increment recovery counter (expires in 6 hours)
            set_transient($recoveryKey, $recoveryCount + 1, 6 * HOUR_IN_SECONDS);

            // Orphaned task detected — re-enqueue its current step
            $this->log('warn', 'orphan_recovered', 'Orphaned task detected: no pending Action Scheduler action. Re-enqueuing.', [
                'task_uuid'      => $taskUuid,
                'status'         => $status,
                'hook'           => $hook,
                'recovery_count' => $recoveryCount + 1,
                'max_recoveries' => self::MAX_ORPHAN_RECOVERIES,
            ]);

            Scheduler::enqueueStep($hook, $taskUuid, $keyword);
            $recovered++;
        }

        if ($recovered > 0 || $skippedMaxRecovery > 0) {
            $this->log('info', 'orphan_recovery_summary', "Recovered {$recovered} orphaned task(s).", [
                'recovered_count'     => $recovered,
                'failed_max_recovery' => $skippedMaxRecovery,
                'total_checked'       => count($activeTasks),
                'limit_per_run'       => self::MAX_ORPHAN_RECOVERY_PER_RUN,
            ]);
        }
    }

    /**
     * Map FSM task status to its corresponding Action Scheduler hook.
     */
    private function getHookForStatus(string $status): ?string
    {
        return match ($status) {
            'planning' => Scheduler::HOOK_STEP_OUTLINE,
            'chunking' => Scheduler::HOOK_STEP_CHUNKING,
            'assemble' => Scheduler::HOOK_STEP_ASSEMBLE,
            'image' => Scheduler::HOOK_STEP_IMAGE,
            'similarity' => Scheduler::HOOK_STEP_SIMILARITY,
            default => null,
        };
    }

    /**
     * Minimal direct insert into tse_logs (no assumptions about higher-level logger).
     *
     * Expected columns (from Schema.php):
     * log_time, level, component, event_type, message, context_json, task_uuid, keyword_id, post_id
     */
    private function log(string $level, string $eventType, string $message, array $context = []): void
    {
        $this->db->insert(
            $this->logsTable,
            [
                'log_time' => current_time('mysql'),
                'level' => $level,
                'component' => 'orchestrator',
                'event_type' => $eventType,
                'message' => $message,
                'context_json' => !empty($context) ? wp_json_encode($context, JSON_UNESCAPED_UNICODE) : null,
                'task_uuid' => null,
                'keyword_id' => null,
                'post_id' => null,
            ],
            ['%s','%s','%s','%s','%s','%s','%s','%s','%s']
        );
    }
    
    // REMOVED: healTask() - violates FSM linear pipeline
    // Self-healing logic removed to prevent automatic state changes
}
