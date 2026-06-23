<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Tasks;

defined('ABSPATH') || exit;

use wpdb;
use TSE\ContentGenerator\Infra\ActionScheduler\Scheduler;
use TSE\ContentGenerator\Domain\Tasks\TaskStatus;
use TSE\ContentGenerator\Infra\Logger;

// Import ActionScheduler Store constant
if (class_exists('ActionScheduler_Store')) {
    class_alias('ActionScheduler_Store', 'AS_Store');
}

final class TaskManager
{
    private wpdb $db;
    private string $table;
    private Logger $logger;

    public function __construct(wpdb $db)
    {
        $this->db = $db;
        $this->table = $db->prefix . TSE_CG_TABLE_TASKS;
        $this->logger = new Logger(); // <-- ВАЖНО
        
        // ТОТАЛЬНЫЙ ФИКС: Принудительная UTF-8 кодировка для ВСЕХ операций
        $this->db->query("SET NAMES 'utf8mb4'");
        $this->db->query("SET CHARACTER SET 'utf8mb4'");
        $this->db->query("SET collation_connection = 'utf8mb4_unicode_ci'");
        
        // ГЛОБАЛЬНЫЙ ФИКС для всего wpdb объекта
        $this->db->charset = 'utf8mb4';
        $this->db->collate = 'utf8mb4_unicode_ci';
        
        // REMOVED: fixExistingTasks() from constructor - moved to separate admin action
        // This prevents auto-recovery spam on every TaskManager instantiation
    }

    public function createTaskFromKeyword(string $keyword, int $categoryId): string
    {
        $keyword = trim($keyword);

        if ($keyword === '') {
            throw new \InvalidArgumentException('Empty keyword');
        }

        $existingUuid = $this->selectActiveTaskUuidByKeywordText($keyword);
        if ($existingUuid !== null) {
            return $existingUuid;
        }

        $uuid = wp_generate_uuid4();
        $now  = current_time('mysql');

        // Normalize keyword for matching (lowercase, trimmed, single spaces)
        $keywordNorm = mb_strtolower(trim(preg_replace('/\s+/', ' ', $keyword)), 'UTF-8');

        $data = [
            'task_uuid'    => $uuid,
            'status'       => 'planning',
            'step_current'  => 'planning',
            'keyword_text' => $keyword,
            'keyword_norm' => $keywordNorm, // CRITICAL: Required for marking keyword as used
            'created_at'   => $now,
            'updated_at'   => $now,
        ];

        $formats = ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s'];

        if ($categoryId > 0) {
            $data['category_id'] = $categoryId;
            $formats[]           = '%d';
        }

        $inserted = $this->db->insert($this->table, $data, $formats);

        if ($inserted === false) {
            $this->logger->error('task_manager', 'DB_INSERT_FAILED', 'Failed to insert task', [
                'table' => $this->table,
                'db_error' => $this->db->last_error,
                'data_keys' => array_keys($data)
            ]);
            
            $existingUuid = $this->selectActiveTaskUuidByKeywordText($keyword);
            if ($existingUuid !== null) {
                return $existingUuid;
            }

            throw new \RuntimeException('Failed to insert task and no existing task found');
        }

        // Проверить что step_current действительно записалось
        $verify = $this->db->get_var($this->db->prepare(
            "SELECT step_current FROM {$this->table} WHERE task_uuid = %s",
            $uuid
        ));
        
        if (empty($verify)) {
            error_log("TSE CRITICAL: step_current not set for task {$uuid}, forcing update");
            $this->db->update(
                $this->table,
                ['step_current' => 'planning'],
                ['task_uuid' => $uuid],
                ['%s'],
                ['%s']
            );
        }

        Scheduler::enqueueStep(Scheduler::HOOK_STEP_OUTLINE, $uuid, $keyword);

        return $uuid;
    }

    private function selectActiveTaskUuidByKeywordText(string $keyword): ?string
    {
        $sql = $this->db->prepare(
            "SELECT task_uuid
             FROM {$this->table}
             WHERE keyword_text = %s
               AND status NOT IN (%s, %s)
             LIMIT 1",
            $keyword,
            'finished',
            'failed'
        );

        $uuid = $this->db->get_var($sql);

        return is_string($uuid) && $uuid !== '' ? $uuid : null;
    }

    public function updateInternalSimilarity(string $uuid, int $score, array $matches): void
    {
        $uuid = trim($uuid);
        if ($uuid === '') {
            return;
        }

        $matchesJson = wp_json_encode($matches, JSON_UNESCAPED_UNICODE);

        $updated = $this->db->update(
            $this->table,
            [
                'internal_similarity_score'   => $score,
                'internal_similarity_matches' => $matchesJson,
                'updated_at'                  => current_time('mysql'),
            ],
            ['task_uuid' => $uuid],
            ['%d', '%s', '%s'],
            ['%s']
        );

        // intentionally ignored result
        $updated = (int) $updated;
    }

    public function getTaskByUuid(string $uuid): ?array
    {
        // ПРИНУДИТЕЛЬНАЯ УСТАНОВКА КОДИРОВКИ СОЕДИНЕНИЯ ПРИ ЧТЕНИИ
        $this->db->query("SET NAMES 'utf8mb4'");
        
        $sql = $this->db->prepare(
            "SELECT *
             FROM {$this->table}
             WHERE task_uuid = %s
             LIMIT 1",
            $uuid
        );

        $row = $this->db->get_row($sql, ARRAY_A);

        return is_array($row) ? $row : null;
    }

    /**
     * Alias for getTaskByUuid for compatibility.
     */
    public function getTaskRowByUuid(string $uuid): ?array
    {
        return $this->getTaskByUuid($uuid);
    }

    /**
     * Update task progress data.
     *
     * @param array<string, mixed> $data
     * @return bool True if update was successful
     */
    public function updateProgress(string $uuid, array $data): bool
    {
        $uuid = trim($uuid);
        if ($uuid === '' || $data === []) {
            error_log("TSE DEBUG: updateProgress - Empty UUID or data");
            return false;
        }

        // ПРИНУДИТЕЛЬНАЯ УСТАНОВКА КОДИРОВКИ СОЕДИНЕНИЯ
        $this->db->query("SET NAMES 'utf8mb4'");

        error_log("TSE DEBUG: updateProgress - Updating task {$uuid} with data: " . json_encode(array_keys($data), JSON_UNESCAPED_UNICODE));

        $data['updated_at'] = current_time('mysql');
        
        // Инициализация счетчиков ПЕРЕД началом цикла
        $atomicSuccess = 0;
        $atomicTotal = count($data);
        
        foreach ($data as $key => $value) {
            // Добавляем stripslashes для $value перед сохранением, но НЕ для HTML и JSON контента
            $jsonFields = ['content_html', 'outline_json', 'lsi_terms_json', 'planner_context_json', 'internal_links_json', 'step2_chunks_json', 'lsi_used_json', 'internal_similarity_matches'];
            if (is_string($value) && !in_array($key, $jsonFields, true)) {
                $value = stripslashes($value);
            }
            
            if (is_int($value)) {
                $fieldFormat = '%d';
            } elseif (is_float($value)) {
                $fieldFormat = '%f';
            } elseif (is_array($value)) {
                // Encode arrays to JSON before storing
                $value = json_encode($value, JSON_UNESCAPED_UNICODE);
                $fieldFormat = '%s';
            } else {
                // Ensure string values are properly encoded
                $value = (string) $value;
                $fieldFormat = '%s';
            }
            
            $atomicResult = $this->db->update(
                $this->table,
                [$key => $value],
                ['task_uuid' => $uuid],
                [$fieldFormat],
                ['%s']
            );
            
            if ($atomicResult !== false) {
                $atomicSuccess++;
                error_log("TSE DEBUG: Atomic update SUCCESS for field {$key} in task {$uuid}");
            } else {
                // SQL Guard: выводим $wpdb->last_error в лог TSE ERROR
                error_log("TSE ERROR: Atomic update FAILED for field {$key} in task {$uuid}. Error: " . $this->db->last_error);
            }
        }
        
        $this->logger->debug('task_manager', 'atomic_update_completed', 'Atomic update completed', [
            'task_uuid' => $uuid,
            'success_count' => $atomicSuccess,
            'total_count' => $atomicTotal
        ]);
        return $atomicSuccess > 0; // Возвращаем true если хотя бы одно поле обновилось
    }

    /**
     * Get field format for atomic updates
     */
    private function getFieldFormat(string $field, $value): string
    {
        if (is_int($value)) {
            return '%d';
        } elseif (is_float($value)) {
            return '%f';
        } else {
            return '%s';
        }
    }

    /**
     * Update task status with reason.
     */
    public function updateStatus(string $uuid, string $status, string $reason = ''): void
    {
        $uuid = trim($uuid);
        if ($uuid === '') {
            return;
        }

        $updateData = [
            'status' => $status,
            'updated_at' => current_time('mysql'),
        ];

        if ($reason !== '') {
            $updateData['status_reason'] = $reason;
        }

        $this->db->update(
            $this->table,
            $updateData,
            ['task_uuid' => $uuid],
            ['%s', '%s', '%s'],
            ['%s']
        );
    }

    /**
     * Get assembled HTML content by task UUID.
     */
    public function getAssembledHtmlByUuid(string $uuid): string
    {
        $task = $this->getTaskByUuid($uuid);
        if ($task === null) {
            return '';
        }

        return (string) ($task['content_html'] ?? '');
    }

    /**
     * Update assembled HTML content by task UUID.
     */
    public function updateAssembledHtmlByUuid(string $uuid, string $html): void
    {
        $uuid = trim($uuid);
        if ($uuid === '') {
            return;
        }

        $this->db->update(
            $this->table,
            [
                'content_html' => $html,
                'updated_at' => current_time('mysql'),
            ],
            ['task_uuid' => $uuid],
            ['%s', '%s'],
            ['%s']
        );
    }

    /**
     * Get similarity matches by task UUID.
     *
     * @return array<int>
     */
    public function getSimilarityMatchesByUuid(string $uuid): array
    {
        $task = $this->getTaskByUuid($uuid);
        if ($task === null) {
            return [];
        }

        $matchesJson = (string) ($task['internal_similarity_matches'] ?? '');
        if ($matchesJson === '') {
            return [];
        }

        $matches = json_decode($matchesJson, true);
        if (!is_array($matches)) {
            return [];
        }

        return array_values(array_filter(array_map('intval', $matches), function($v) {
            return $v > 0;
        }));
    }

    /**
     * Update similarity result.
     */
    public function updateSimilarityResult(string $uuid, int $score, array $matches): void
    {
        $this->updateInternalSimilarity($uuid, $score, $matches);
    }

    /**
     * Исправить существующие задачи с пустым step_current и неправильными статусами
     */
    public function fixExistingTasks(): void
    {
        // Фикс 1: Восстанавливаем ВСЕ failed задачи
        $sqlFailed = "UPDATE {$this->table} 
                      SET status = 'planning', 
                          step_current = 'planning',
                          status_reason = 'Auto-recovered from failed status'
                      WHERE status = 'failed'";
        
        $resultFailed = $this->db->query($sqlFailed);
        
        if ($resultFailed !== false) {
            error_log("TSE INFO: Recovered {$resultFailed} failed tasks");
        } else {
            error_log("TSE ERROR: Failed to recover failed tasks. Error: " . $this->db->last_error);
        }
        
        // Фикс 2: Восстанавливаем задачи с пустым step_current
        $sqlEmpty = "UPDATE {$this->table} 
                     SET step_current = CASE 
                         WHEN status LIKE '%planning%' THEN 'planning'
                         WHEN status LIKE '%chunking%' THEN 'chunking'
                         WHEN status LIKE '%assemble%' THEN 'assemble'
                         WHEN status LIKE '%image%' THEN 'image'
                         WHEN status LIKE '%similarity%' THEN 'similarity'
                         WHEN status LIKE '%finished%' THEN 'finished'
                         ELSE 'planning'
                     END,
                     status_reason = CASE 
                         WHEN status = 'failed' THEN 'Auto-recovered from empty step_current'
                         ELSE status_reason
                     END
                     WHERE (step_current = '' OR step_current IS NULL)";
        
        $resultEmpty = $this->db->query($sqlEmpty);
        
        if ($resultEmpty !== false) {
            error_log("TSE INFO: Fixed {$resultEmpty} tasks with empty step_current");
        } else {
            error_log("TSE ERROR: Failed to fix empty step_current tasks. Error: " . $this->db->last_error);
        }
        
        error_log("TSE INFO: Total pipeline recovery completed - failed: {$resultFailed}, empty_step: {$resultEmpty}");
    }

    /**
     * Получить ID категории по слагу с fallback к "Прочее"
     */
    public function getCategoryIdBySlug(string $slug): ?int
    {
        if (empty($slug)) {
            return null;
        }
        
        $category = get_term_by('slug', $slug, 'category');
        if ($category && !is_wp_error($category)) {
            return (int) $category->term_id;
        }
        
        // Пробуем найти по имени, если слаг не найден
        $category = get_term_by('name', $slug, 'category');
        if ($category && !is_wp_error($category)) {
            return (int) $category->term_id;
        }
        
        // Fallback: ищем категорию "Прочее"
        $otherCategory = get_term_by('slug', 'prochee', 'category');
        if (!$otherCategory || is_wp_error($otherCategory)) {
            // Создаем категорию "Прочее", если её нет
            $result = wp_insert_term('Прочее', 'category', [
                'slug' => 'prochee',
                'description' => 'Статьи, которые не подходят под другие категории'
            ]);
            
            if (!is_wp_error($result)) {
                $otherCategoryId = (int) $result['term_id'];
                error_log("TSE DEBUG: Created fallback category 'Прочее' with ID: {$otherCategoryId}");
                return $otherCategoryId;
            }
            
            error_log("TSE ERROR: Failed to create fallback category 'Прочее'");
            return null;
        }
        
        error_log("TSE DEBUG: Using fallback category 'Прочее' for slug: {$slug}");
        return (int) $otherCategory->term_id;
    }

    /**
     * Централизованное обновление статуса задачи с жесткой дисциплиной State Machine
     */
    public function updateTaskState(string $uuid, string $lastStep, string $currentStep, string $nextStatus, array $data = []): void
    {
        $uuid = trim($uuid);
        if ($uuid === '') {
            return;
        }

        // Проверяем, что задача не опубликована (защита от перезаписи)
        $currentTask = $this->getTaskRowByUuid($uuid);
        if ($currentTask && $currentTask['status'] === 'finished') {
            error_log("TSE INFO: Task {$uuid} already finished, skipping state update");
            return;
        }

        // Обновляем данные задачи вместе со сменой статуса
        $updateData = array_merge($data, [
            'step_last_completed' => $lastStep,
            'step_current' => $currentStep,
            'status' => $nextStatus,
            'updated_at' => current_time('mysql'),
        ]);

        $result = $this->db->update(
            $this->table,
            $updateData,
            ['task_uuid' => $uuid],
            array_fill(0, count($updateData), '%s'),
            ['%s']
        );

        error_log("TSE CRITICAL [updateTaskState]:");
        error_log("  - uuid: {$uuid}");
        error_log("  - transition: {$lastStep} → {$currentStep}");
        error_log("  - nextStatus: {$nextStatus}");
        error_log("  - wpdb->update returned: " . var_export($result, true));
        error_log("  - rows_affected: " . $this->db->rows_affected);
        error_log("  - last_error: " . ($this->db->last_error ?: 'none'));

        // Проверяем результат выполнения
        if ($result === false) {
            $error = "DB Error: " . $this->db->last_error;
            $this->logger->error('task_manager', 'DB_UPDATE_FAILED', 'Failed to update task state', [
                'task_uuid' => $uuid,
                'db_error' => $error
            ]);
            throw new \RuntimeException("Failed to update task state: {$error}");
        }

        // $result === 0 means no rows changed - this is OK if status is already correct
        if ($result === 0) {
            $this->logger->debug('task_manager', 'STATE_NO_CHANGE', 'Task state unchanged (already in target state)', [
                'task_uuid' => $uuid,
                'current_step' => $currentStep,
                'next_status' => $nextStatus
            ]);
            // Don't throw - this is not an error, task may already be in correct state
        }

        $this->logger->debug('task_manager', 'STATE_UPDATED', 'Task state updated', [
            'task_uuid' => $uuid,
            'last_step' => $lastStep,
            'current_step' => $currentStep,
            'next_status' => $nextStatus,
            'rows_affected' => $result
        ]);
    }

    /**
     * Mark task as failed.
     * Also triggers the orchestrator to pick up the next keyword (frees a concurrent slot).
     */
    public function failTask(string $uuid, string $failureCode, string $reason): void
    {
        $uuid = trim($uuid);
        if ($uuid === '') {
            return;
        }

        $this->db->update(
            $this->table,
            [
                'status' => TaskStatus::FAILED,
                'step_current' => TaskStatus::FAILED,
                'failure_code' => $failureCode,
                'status_reason' => $reason,
                'updated_at' => current_time('mysql'),
            ],
            ['task_uuid' => $uuid],
            ['%s', '%s', '%s', '%s', '%s'],
            ['%s']
        );

        // Chain: trigger orchestrator to start next task since a concurrent slot is now free
        Scheduler::enqueueOrchestratorTick();
    }

    /**
     * Create task from keyword ID, text, and category.
     */
    public function createTask(int $keywordId, string $keywordText, int $categoryId): ?string
    {
        $keywordText = trim($keywordText);
        if ($keywordText === '') {
            return null;
        }

        return $this->createTaskFromKeyword($keywordText, $categoryId);
    }

    /**
     * Delete all tasks from the tasks table
     */
    public function deleteAllTasks(): void
    {
        $this->db->query("TRUNCATE TABLE {$this->table}");
        $this->logger->debug('task_manager', 'TASKS_TRUNCATED', 'All tasks deleted', [
            'table' => $this->table
        ]);
    }

    /**
     * Force update task status by UUID (for manual intervention)
     */
    public function forceUpdateTaskStatus(string $uuid, string $status, string $reason = ''): void
    {
        $uuid = trim($uuid);
        if ($uuid === '') {
            $this->logger->error('task_manager', 'EMPTY_UUID', 'Cannot update task status - empty UUID provided', [
                'uuid' => 'empty'
            ]);
            return;
        }

        $updateData = [
            'status' => $status,
            'updated_at' => current_time('mysql'),
        ];

        if ($reason !== '') {
            $updateData['status_reason'] = $reason;
        }

        $updated = $this->db->update(
            $this->table,
            $updateData,
            ['task_uuid' => $uuid],
            ['%s', '%s', '%s'],
            ['%s']
        );

        $success = $updated !== false;
        $this->logger->debug('task_manager', 'FORCE_UPDATE', 'Force update task status', [
            'task_uuid' => $uuid,
            'status' => $status,
            'success' => $success ? 'SUCCESS' : 'FAILED'
        ]);
    }

    /**
     * Reconcile and reschedule tasks that are stuck in planning status.
     * Checks for tasks with 'planning' status that don't have corresponding ActionScheduler entries.
     */
    public function reconcile_and_reschedule_tasks(): int
    {
        // EMERGENCY: Debug output to catch 500 errors
        $this->logger->debug('task_manager', 'RECONCILE_START', 'Starting reconcile_and_reschedule_tasks');
        $lastError = error_get_last();
        if ($lastError) {
            $this->logger->debug('task_manager', 'LAST_PHP_ERROR', 'Last PHP error', [
                'error' => $lastError
            ]);
        }
        
        try {
            // Ensure required functions are available
            if (!function_exists('as_enqueue_async_action')) {
                $this->logger->error('task_manager', 'ACTION_SCHEDULER_MISSING', 'Action Scheduler not loaded');
                return 0; // Return 0 instead of void
            }
            
            // Get concurrency limit
            $limit = max(1, (int) get_option('tse_cg_safety_buffer_limit', 1));
            
            // Count active tasks (all statuses except finished, failed, and planning)
            $activeCount = $this->db->get_var(
                $this->db->prepare(
                    "SELECT COUNT(*) FROM {$this->table} WHERE status NOT IN (%s, %s, %s)",
                    TaskStatus::FINISHED,
                    TaskStatus::FAILED,
                    TaskStatus::PLANNING
                )
            );
            
            $available = $limit - (int) $activeCount;
            if ($available <= 0) {
                $this->logger->debug('task_manager', 'CONCURRENCY_LIMIT_REACHED', 'No available slots for new tasks', [
                    'limit' => $limit,
                    'active' => $activeCount,
                    'available' => $available
                ]);
                return 0;
            }
            
            // Get planning tasks limited by available slots, ordered by creation date
            $planningTasks = $this->db->get_results(
                $this->db->prepare(
                    "SELECT task_uuid, keyword_text, created_at FROM {$this->table} WHERE status = %s ORDER BY created_at ASC LIMIT %d",
                    TaskStatus::PLANNING,
                    $available
                ),
                ARRAY_A
            );

            if (!is_array($planningTasks)) {
                $this->logger->error('task_manager', 'QUERY_FAILED', 'Failed to query planning tasks - query returned non-array');
                return 0;
            }

            if (empty($planningTasks)) {
                $this->logger->debug('task_manager', 'NO_PLANNING_TASKS', 'No planning tasks found to reconcile');
                return 0;
            }

            $rescheduledCount = 0;
            
            foreach ($planningTasks as $task) {
                $uuid = $task['task_uuid'] ?? '';
                $keyword = $task['keyword_text'] ?? '';
                
                if (empty($uuid) || empty($keyword)) {
                    $this->logger->warning('task_manager', 'EMPTY_TASK_DATA', 'Skipping task with empty UUID or keyword', [
                        'task_uuid' => $uuid,
                        'keyword' => $keyword
                    ]);
                    continue;
                }

                try {
                    // Check if ActionScheduler action exists for this task
                    $actionExists = $this->checkActionSchedulerActionExists($uuid);
                    
                    if (!$actionExists) {
                        // Reschedule the task using Scheduler::enqueueStep (unified path with unique=true)
                        $result = Scheduler::enqueueStep(Scheduler::HOOK_STEP_OUTLINE, $uuid, $keyword);
                        if ($result) {
                            $rescheduledCount++;
                            error_log("TSE: Rescheduled task {$uuid} for keyword: {$keyword}");
                        } else {
                            error_log("TSE: Failed to reschedule task {$uuid} - Scheduler::enqueueStep returned false");
                        }
                    } else {
                        error_log("TSE: Task {$uuid} already has pending action, skipping reschedule");
                    }
                } catch (Exception $e) {
                    error_log("TSE: Failed to process task {$uuid}: " . $e->getMessage());
                    // Continue with next task instead of failing completely
                }
            }

            error_log("TSE: Reconciliation complete. Rescheduled {$rescheduledCount} tasks.");
            return $rescheduledCount;
            
        } catch (Exception $e) {
            error_log("TSE: Critical error in reconcile_and_reschedule_tasks: " . $e->getMessage());
            error_log("TSE: Exception details: " . $e->getTraceAsString());
            
            // Show error instead of white screen
            if (defined('DOING_AJAX') && DOING_AJAX) {
                throw $e; // Re-throw for AJAX handler
            } else {
                wp_die('TSE Recovery Error: ' . $e->getMessage() . '<br><br>File: ' . basename($e->getFile()) . '<br>Line: ' . $e->getLine());
            }
        }
    }

    /**
     * Check if ActionScheduler action exists for a given task UUID.
     */
    private function checkActionSchedulerActionExists(string $taskUuid): bool
    {
        if (!function_exists('as_get_scheduled_actions')) {
            error_log('TSE: ActionScheduler not available - as_get_scheduled_actions function missing');
            return false;
        }

        try {
            // EMERGENCY: Remove ActionScheduler_Store usage to prevent 500 errors
            $actions = as_get_scheduled_actions([
                'hook' => \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_OUTLINE,
                'args' => ['task_uuid' => $taskUuid],
                'status' => ['pending','in-progress'], // Check both pending and in-progress to avoid duplicates
            ], 'OBJECT');

            return !empty($actions);
            
        } catch (Exception $e) {
            error_log("TSE: Error checking ActionScheduler action for {$taskUuid}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Schedule a task for content generation in ActionScheduler.
     */
    private function scheduleTaskForGeneration(string $taskUuid, string $keyword): void
    {
        if (!function_exists('as_schedule_single_action')) {
            error_log("TSE: ActionScheduler not available for scheduling task {$taskUuid}");
            return;
        }

        try {
            // Check if the callback is callable before scheduling
            if (!is_callable(['TSE\\ContentGenerator\\Domain\\Orchestrator\\OrchestratorService', 'run'])) {
                error_log('TSE: Orchestrator run method is not callable');
                return;
            }
            
            // Schedule immediately (or with a small delay) using Scheduler::enqueueStep for consistency
            $result = Scheduler::enqueueStep(Scheduler::HOOK_STEP_OUTLINE, $taskUuid, $keyword);
            if ($result) {
                error_log("TSE: Successfully scheduled task {$taskUuid} for keyword: {$keyword}");
            } else {
                error_log("TSE: Failed to schedule task {$taskUuid} via Scheduler::enqueueStep");
            }

            // Update task status to indicate it's been scheduled
            $this->db->update(
                $this->table,
                ['updated_at' => current_time('mysql')],
                ['task_uuid' => $taskUuid],
                ['%s'],
                ['%s']
            );
            
            error_log("TSE: Successfully scheduled task {$taskUuid} for keyword: {$keyword}");
            
        } catch (Exception $e) {
            error_log("TSE: Failed to schedule task {$taskUuid}: " . $e->getMessage());
        }
    }
    
    /**
     * Mark keyword as used after successful post creation
     * Tries matching by keyword_norm first, then by keyword_text for backwards compatibility
     */
    public function markKeywordUsed(string $keywordIdentifier, int $postId): void
    {
        $keywordsTable = $this->db->prefix . TSE_CG_TABLE_KEYWORDS;

        // Normalize the identifier for matching
        $normalized = mb_strtolower(trim(preg_replace('/\s+/', ' ', $keywordIdentifier)), 'UTF-8');

        // Try updating by keyword_norm first
        $updated = $this->db->update(
            $keywordsTable,
            [
                'status' => 'used',
                'linked_post_id' => $postId,
                'used_at' => current_time('mysql'),
                'updated_at' => current_time('mysql'),
            ],
            ['keyword_norm' => $normalized],
            ['%s', '%d', '%s', '%s'],
            ['%s']
        );

        // If no rows updated, try by keyword_text
        if ($updated === 0 || $updated === false) {
            $this->logger->debug('task_manager', 'KEYWORD_NORM_NOT_FOUND', 'keyword_norm not found, trying keyword_text', [
                'keyword_norm' => $normalized,
                'keyword_text' => $keywordIdentifier
            ]);

            $updated = $this->db->update(
                $keywordsTable,
                [
                    'status' => 'used',
                    'linked_post_id' => $postId,
                    'used_at' => current_time('mysql'),
                    'updated_at' => current_time('mysql'),
                    'keyword_norm' => $normalized, // Also set keyword_norm for future matching
                ],
                ['keyword_text' => $keywordIdentifier],
                ['%s', '%d', '%s', '%s', '%s'],
                ['%s']
            );
        }

        if ($updated === false || $updated === 0) {
            $this->logger->warning('task_manager', 'KEYWORD_NOT_FOUND', 'Could not find keyword to mark as used', [
                'keyword_identifier' => $keywordIdentifier,
                'keyword_norm' => $normalized,
                'post_id' => $postId
            ]);
        } else {
            $this->logger->debug('task_manager', 'KEYWORD_USED', 'Keyword marked as used', [
                'keyword_identifier' => $keywordIdentifier,
                'post_id' => $postId,
                'rows_updated' => $updated
            ]);
        }
    }
    
    /**
     * Lock keyword for processing
     */
    public function lockKeyword(string $keywordNorm): bool
    {
        $keywordsTable = $this->db->prefix . TSE_CG_TABLE_KEYWORDS;
        
        $result = $this->db->update(
            $keywordsTable,
            [
                'status' => 'locked',
                'updated_at' => current_time('mysql'),
            ],
            ['keyword_norm' => $keywordNorm, 'status' => 'new'],
            ['%s', '%s'],
            ['%s', '%s']
        );
        
        $this->logger->debug('task_manager', 'KEYWORD_LOCKED', 'Keyword locked for processing', [
            'keyword_norm' => $keywordNorm,
            'success' => $result !== false
        ]);
        
        return $result !== false;
    }
    
    /**
     * Reset failed task to planning state for retry
     */
    public function resetFailedTaskToPlanning(string $taskUuid, string $reason = ''): bool
    {
        $updateData = [
            'status' => TaskStatus::PLANNING,
            'step_current' => TaskStatus::PLANNING,
            'status_reason' => $reason,
            'failure_code' => null,
            'updated_at' => current_time('mysql'),
        ];
        
        $result = $this->db->update(
            $this->table,
            $updateData,
            ['task_uuid' => $taskUuid],
            ['%s', '%s', '%s', '%s', '%s'],
            ['%s']
        );
        
        if ($result === false) {
            $this->logger->error('task_manager', 'TASK_RESET_FAILED', 'Failed to reset task to planning', [
                'task_uuid' => $taskUuid,
                'reason' => $reason,
                'db_error' => $this->db->last_error
            ]);
            return false;
        }
        
        $this->logger->debug('task_manager', 'TASK_RESET_TO_PLANNING', 'Failed task reset to planning', [
            'task_uuid' => $taskUuid,
            'reason' => $reason,
            'success' => true
        ]);
        
        return true;
    }
    
    /**
     * Resume failed tasks based on step_last_completed (not reset to planning)
     */
    public function resumeFailedTasksByLastCompleted(int $limit = 50): int
    {
        $failedTasks = $this->db->get_results(
            $this->db->prepare(
                "SELECT task_uuid, keyword_text, step_last_completed, status, step_current,
                        outline_json, step2_chunks_json, content_html, image_prompt
                 FROM {$this->table}
                 WHERE status = 'failed' LIMIT %d",
                $limit
            ),
            ARRAY_A
        );
        
        $resumedCount = 0;
        
        if (is_array($failedTasks)) {
            foreach ($failedTasks as $task) {
                $taskUuid = $task['task_uuid'] ?? '';
                $keyword = $task['keyword_text'] ?? '';
                $lastCompleted = $task['step_last_completed'] ?? '';
                $currentStatus = $task['status'] ?? '';
                $stepCurrent = $task['step_current'] ?? '';
                
                // Get task data for intelligent recovery
                $outlineJson = !empty($task['outline_json']);
                $chunksJson = !empty($task['step2_chunks_json']);
                $contentHtml = !empty($task['content_html']);
                $imagePrompt = !empty($task['image_prompt']);
                
                if (empty($taskUuid)) {
                    continue;
                }
                
                // Determine next status based on available data and completion state
                $nextStatus = $this->getNextStatusByTaskData($lastCompleted, $stepCurrent, $outlineJson, $chunksJson, $contentHtml, $imagePrompt);
                
                if ($nextStatus === null) {
                    continue; // Skip if can't determine next step
                }
                
                // Update task to next status
                $updateData = [
                    'status' => $nextStatus,
                    'step_current' => $nextStatus,
                    'status_reason' => "Manual recovery: resume after {$lastCompleted} (intelligent detection)",
                    'updated_at' => current_time('mysql'),
                ];
                
                $result = $this->db->update(
                    $this->table,
                    $updateData,
                    ['task_uuid' => $taskUuid],
                    ['%s', '%s', '%s', '%s'],
                    ['%s']
                );
                
                if ($result !== false) {
                    // Enqueue appropriate hook for the next status
                    $hook = $this->getHookByStatus($nextStatus);
                    if ($hook !== null) {
                        \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::enqueueStep($hook, $taskUuid, $keyword);
                    }
                    
                    $this->logger->debug('task_manager', 'TASK_RESUMED_INTELLIGENTLY', 'Failed task resumed with intelligent detection', [
                        'task_uuid' => $taskUuid,
                        'last_completed' => $lastCompleted,
                        'step_current' => $stepCurrent,
                        'has_outline' => $outlineJson,
                        'has_chunks' => $chunksJson,
                        'has_content' => $contentHtml,
                        'has_image_prompt' => $imagePrompt,
                        'next_status' => $nextStatus,
                        'hook' => $hook
                    ]);
                    
                    $resumedCount++;
                } else {
                    $this->logger->error('task_manager', 'TASK_RESUME_FAILED', 'Failed to resume task', [
                        'task_uuid' => $taskUuid,
                        'last_completed' => $lastCompleted,
                        'next_status' => $nextStatus,
                        'db_error' => $this->db->last_error
                    ]);
                }
            }
        }
        
        return $resumedCount;
    }
    
    /**
     * Get next status based on task data (intelligent recovery)
     */
    private function getNextStatusByTaskData(string $lastCompleted, string $stepCurrent, bool $hasOutline, bool $hasChunks, bool $hasContent, bool $hasImagePrompt): ?string
    {
        // First, try to use step_last_completed if it's set
        if (!empty($lastCompleted)) {
            $mapping = [
                'planning' => 'chunking',
                'chunking' => 'assemble', 
                'assemble' => 'image',
                'image' => 'similarity',
                'similarity' => 'finished',
            ];
            
            if (isset($mapping[$lastCompleted])) {
                return $mapping[$lastCompleted];
            }
        }
        
        // If step_last_completed is empty, use intelligent detection based on available data
        if ($hasContent && $hasImagePrompt) {
            // Has content and image prompt -> go to similarity
            return 'similarity';
        } elseif ($hasContent && !$hasImagePrompt) {
            // Has content but no image prompt -> go to image
            return 'image';
        } elseif ($hasChunks && !$hasContent) {
            // Has chunks but no content -> go to assemble
            return 'assemble';
        } elseif ($hasOutline && !$hasChunks) {
            // Has outline but no chunks -> go to chunking
            return 'chunking';
        } else {
            // No outline -> go to planning
            return 'planning';
        }
    }
    
    /**
     * Get next status based on step_last_completed (FSM mapping) with fallback to current status
     */
    private function getNextStatusByLastCompleted(string $lastCompleted, string $currentStatus): ?string
    {
        $mapping = [
            'planning' => 'chunking',
            'chunking' => 'assemble', 
            'assemble' => 'image',
            'image' => 'similarity',
            'similarity' => 'finished',
        ];
        
        // If step_last_completed is known, use it
        if (isset($mapping[$lastCompleted])) {
            return $mapping[$lastCompleted];
        }
        
        // If step_last_completed is empty/unknown, try to infer from current status
        // For failed tasks, current status should be 'failed', so we need to look at other indicators
        // In this case, we'll try to determine what the next step should be based on available data
        
        // Special case: if we know the task was working on a specific step but failed
        // We'll use a conservative approach - don't reset to planning, try to continue
        
        // Default fallback: if we can't determine, use current status (but this shouldn't happen for failed tasks)
        // This is a safety measure - in practice, step_last_completed should be set
        return $currentStatus !== 'failed' ? $currentStatus : 'planning';
    }
    
    /**
     * Get hook by status (same as DiagnosticsPage but for TaskManager)
     */
    private function getHookByStatus(string $status): ?string
    {
        switch ($status) {
            case 'planning':
                return \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_OUTLINE;
            case 'chunking':
                return \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_CHUNKING;
            case 'assemble':
                return \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_ASSEMBLE;
            case 'image':
                return \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_IMAGE;
            case 'similarity':
                return \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_SIMILARITY;
            case 'finished':
                return \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_PUBLISH;
            default:
                return null;
        }
    }
}
