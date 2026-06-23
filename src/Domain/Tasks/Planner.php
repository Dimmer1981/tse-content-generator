<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Tasks;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Infra\ActionScheduler\Scheduler;
use TSE\ContentGenerator\Infra\ActionScheduler\ActionSchedulerGuard;
use TSE\ContentGenerator\Infra\Logger;

final class Planner
{
    private TaskManager $tasks;
    private Logger $logger;
    private ActionSchedulerGuard $asGuard;
    private \wpdb $wpdb;

    public function __construct(
        TaskManager $tasks,
        Logger $logger,
        ActionSchedulerGuard $asGuard,
        \wpdb $wpdb
    ) {
        $this->tasks = $tasks;
        $this->logger = $logger;
        $this->asGuard = $asGuard;
        $this->wpdb = $wpdb;
    }

    /**
     * Main planner loop entrypoint.
     * Must be idempotent and safe to run repeatedly.
     */
    public function run(): void
    {
        if (!$this->asGuard->is_active()) {
            $this->logger->error(
                'planner',
                'action_scheduler_missing',
                'Action Scheduler is not active. Planner will not schedule tasks.',
                [],
                null
            );
            return;
        }

        $paused = (bool) get_option('tse_cg_global_pause', false);
        if ($paused) {
            return;
        }

        $limit = (int) get_option('tse_cg_safety_buffer_limit', 50);
        if ($limit > 0 && $this->isSafetyBufferExceeded($limit)) {
            return;
        }

        $categoryId = $this->pickNextCategoryId();
        if ($categoryId <= 0) {
            return;
        }

        if ($this->isCategoryPaused($categoryId)) {
            return;
        }

        $keywordRow = $this->lock_next_keyword($categoryId);
        if (!is_array($keywordRow)) {
            return;
        }

        $keywordId = isset($keywordRow['id']) ? (int) $keywordRow['id'] : 0;
        $keywordText = isset($keywordRow['keyword_text']) ? (string) $keywordRow['keyword_text'] : '';

        if ($keywordId <= 0 || $keywordText === '') {
            return;
        }

        $taskUuid = $this->tasks->createTask($keywordId, $keywordText, $categoryId);
        if ($taskUuid === null) {
            return;
        }

        if (!function_exists('as_enqueue_async_action')) {
            $this->logger->error('planner', 'enqueue_missing', 'as_enqueue_async_action is missing at runtime.', [
                'task_uuid' => $taskUuid,
            ], $taskUuid);
            return;
        }

        \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::enqueueStep(
            \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_OUTLINE,
            $taskUuid,
            $keywordText
        );
    }

    private function isSafetyBufferExceeded(int $limit): bool
    {
        $counts = wp_count_posts('post');
        $draft = isset($counts->draft) ? (int) $counts->draft : 0;
        $future = isset($counts->future) ? (int) $counts->future : 0;

        return ($draft + $future) >= $limit;
    }

    private function pickNextCategoryId(): int
    {
        $cats = get_categories([
            'taxonomy' => 'category',
            'hide_empty' => false,
        ]);

        if (!is_array($cats) || $cats === []) {
            return 0;
        }

        foreach ($cats as $cat) {
            if (isset($cat->term_id)) {
                return (int) $cat->term_id;
            }
        }

        return 0;
    }

    private function isCategoryPaused(int $categoryId): bool
    {
        $paused = (array) get_option('tse_cg_local_pause_categories', []);
        $paused = array_map('absint', $paused);

        return in_array($categoryId, $paused, true);
    }

    /**
     * Phase 3 stub placeholder: must be implemented as atomic lock.
     *
     * @return array<string,mixed>|null
     */
    private function lock_next_keyword(int $categoryId): ?array
    {
        global $wpdb;
        $keywordsTable = $wpdb->prefix . 'tse_keywords';

        // Start transaction
        $wpdb->query('START TRANSACTION');

        // Find the next available keyword with status 'new'
        $sql = $wpdb->prepare(
            "SELECT * FROM {$keywordsTable} WHERE status = %s ORDER BY id ASC LIMIT 1 FOR UPDATE",
            'new'
        );
        $keywordRow = $wpdb->get_row($sql, ARRAY_A);

        if (!$keywordRow) {
            $wpdb->query('ROLLBACK');
            return null;
        }

        $keywordId = (int) $keywordRow['id'];

        // Lock the keyword through TaskManager (single source of truth)
        $keywordNorm = $keywordRow['keyword_norm'] ?? '';
        $locked = $this->tasks->lockKeyword($keywordNorm);

        if (!$locked) {
            $wpdb->query('ROLLBACK');
            $this->logger->error('planner', 'keyword_lock_failed', 'Failed to lock keyword.', ['keyword_id' => $keywordId]);
            return null;
        }

        $wpdb->query('COMMIT');

        return $keywordRow;
    }
}
