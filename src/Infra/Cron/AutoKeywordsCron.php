<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Infra\Cron;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Features\AutoKeywords\AutoKeywordService;
use TSE\ContentGenerator\Infra\Logger;

/**
 * WP-Cron tasks for automatic keyword discovery.
 */
final class AutoKeywordsCron
{
    private const HOOK_DAILY = 'tse_auto_keywords_daily';
    private const HOOK_QUEUE_CHECK = 'tse_auto_keywords_queue_check';
    private const HOOK_RUN_BATCH = 'tse_auto_keywords_run_batch';

    private Logger $logger;

    public function __construct(?Logger $logger = null)
    {
        $this->logger = $logger ?? new Logger();
    }

    /**
     * Register cron hooks.
     */
    public function register(): void
    {
        add_action(self::HOOK_DAILY, [$this, 'runDaily']);
        add_action(self::HOOK_QUEUE_CHECK, [$this, 'checkQueueEmpty']);
        add_action(self::HOOK_RUN_BATCH, [$this, 'runBatchFromArgs']);
        add_action(AutoKeywordService::HOOK_PROCESS_SEED, [$this, 'processSeedFromArgs'], 10, 2);
    }

    /**
     * Ensure cron events are scheduled.
     */
    public function ensureScheduled(): void
    {
        $cronDaily = get_option('tse_cg_auto_kw_cron_daily', '0') === '1';
        $cronQueueEmpty = get_option('tse_cg_auto_kw_cron_queue_empty', '0') === '1';

        // Daily schedule
        if ($cronDaily && !wp_next_scheduled(self::HOOK_DAILY)) {
            wp_schedule_event(
                strtotime('tomorrow 02:00'),
                'daily',
                self::HOOK_DAILY
            );
        } elseif (!$cronDaily) {
            $timestamp = wp_next_scheduled(self::HOOK_DAILY);
            if ($timestamp) {
                wp_unschedule_event($timestamp, self::HOOK_DAILY);
            }
        }

        // Queue check every 6 hours
        if ($cronQueueEmpty && !wp_next_scheduled(self::HOOK_QUEUE_CHECK)) {
            wp_schedule_event(
                time() + HOUR_IN_SECONDS,
                'tse_cg_6hours',
                self::HOOK_QUEUE_CHECK
            );
        } elseif (!$cronQueueEmpty) {
            $timestamp = wp_next_scheduled(self::HOOK_QUEUE_CHECK);
            if ($timestamp) {
                wp_unschedule_event($timestamp, self::HOOK_QUEUE_CHECK);
            }
        }
    }

    /**
     * Unschedule all cron events.
     */
    public static function unschedule(): void
    {
        $hooks = [self::HOOK_DAILY, self::HOOK_QUEUE_CHECK];
        foreach ($hooks as $hook) {
            $timestamp = wp_next_scheduled($hook);
            if ($timestamp) {
                wp_unschedule_event($timestamp, $hook);
            }
        }
    }

    /**
     * Daily cron: run full keyword discovery.
     */
    public function runDaily(): void
    {
        $this->logger->info('auto_keywords', 'CRON_DAILY_START', 'Daily auto-keyword cron started');

        try {
            $service = new AutoKeywordService();
            $service->startBatch('cron_daily');
        } catch (\Throwable $e) {
            $this->logger->error('auto_keywords', 'CRON_DAILY_FAILED', 'Daily cron failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Queue check cron: run only if keyword queue is empty.
     */
    public function checkQueueEmpty(): void
    {
        global $wpdb;

        $keywordsTable = $wpdb->prefix . TSE_CG_TABLE_KEYWORDS;
        $count = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$keywordsTable} WHERE status = 'new'"
        );

        if ($count > 0) {
            $this->logger->info('auto_keywords', 'CRON_QUEUE_NOT_EMPTY', 'Queue not empty, skipping auto-discovery', [
                'new_keywords_count' => $count,
            ]);
            return;
        }

        $this->logger->info('auto_keywords', 'CRON_QUEUE_EMPTY_START', 'Queue empty, starting auto-keyword discovery');

        try {
            $service = new AutoKeywordService();
            $service->startBatch('cron_queue_empty');
        } catch (\Throwable $e) {
            $this->logger->error('auto_keywords', 'CRON_QUEUE_EMPTY_FAILED', 'Queue-empty cron failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Run a batch from Action Scheduler args.
     *
     * Only collects seeds and schedules the first step — does NOT process seeds here.
     *
     * @param array<string, mixed> $args
     */
    public function runBatchFromArgs(array $args): void
    {
        $this->logger->info('auto_keywords', 'ASYNC_BATCH_INIT', 'Batch init from Action Scheduler', [
            'args' => $args,
        ]);

        try {
            $service = new AutoKeywordService();
            // startBatch() now only collects seeds and schedules the first processSeed step
            $service->startBatch(
                $args['trigger_type'] ?? 'manual',
                $args['category_ids'] ?? [],
                $args['manual_seeds'] ?? [],
                $args['use_categories'] ?? true
            );
        } catch (\Throwable $e) {
            $this->logger->error('auto_keywords', 'ASYNC_BATCH_FAILED', 'Batch init failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Process a single seed step from Action Scheduler.
     *
     * Each invocation handles ONE seed (expand → score → save) and schedules the next.
     */
    public function processSeedFromArgs(string $batchUuid, int $seedIndex): void
    {
        try {
            $service = new AutoKeywordService();
            $service->processSeed($batchUuid, $seedIndex);
        } catch (\Throwable $e) {
            $this->logger->error('auto_keywords', 'SEED_STEP_FAILED', 'Seed step failed', [
                'batch_uuid' => $batchUuid,
                'seed_index' => $seedIndex,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Register custom cron schedule for 6 hours.
     */
    public static function registerSchedules(array $schedules): array
    {
        if (!isset($schedules['tse_cg_6hours'])) {
            $schedules['tse_cg_6hours'] = [
                'interval' => 6 * HOUR_IN_SECONDS,
                'display' => 'Every 6 hours (TSE Auto-Keywords)',
            ];
        }
        return $schedules;
    }
}
