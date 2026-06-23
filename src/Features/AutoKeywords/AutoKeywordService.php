<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Features\AutoKeywords;

defined('ABSPATH') || exit;

use wpdb;
use TSE\ContentGenerator\Infra\Logger;

/**
 * Main auto-keyword discovery service.
 * Orchestrates the full pipeline: seed collection -> suggest expansion -> dedup -> scoring -> storage.
 */
final class AutoKeywordService
{
    private const OPTION_LIMIT_PER_CATEGORY = 'tse_cg_auto_kw_limit_per_category';
    private const DEFAULT_LIMIT_PER_CATEGORY = 50;
    private const PROGRESS_TRANSIENT = 'tse_auto_kw_progress';
    private const STOP_TRANSIENT = 'tse_auto_kw_stop';
    private const SEEDS_TRANSIENT = 'tse_auto_kw_seeds';
    public const HOOK_PROCESS_SEED = 'tse_auto_keywords_process_seed';

    private wpdb $db;
    private Logger $logger;
    private string $autoTable;
    private string $batchTable;

    private AlphabetSoupGenerator $soupGenerator;
    private DuplicateChecker $duplicateChecker;
    private KeywordScorer $scorer;
    private SerpApiClient $serpClient;
    private CategoryMatcher $categoryMatcher;

    public function __construct(?wpdb $db = null, ?Logger $logger = null)
    {
        if ($db instanceof wpdb) {
            $this->db = $db;
        } else {
            global $wpdb;
            $this->db = $wpdb;
        }
        $this->logger = $logger ?? new Logger();
        $this->autoTable = $this->db->prefix . TSE_CG_TABLE_AUTO_KEYWORDS;
        $this->batchTable = $this->db->prefix . TSE_CG_TABLE_AUTO_BATCHES;

        $suggestClient = new SuggestApiClient($this->logger);
        $this->soupGenerator = new AlphabetSoupGenerator($suggestClient, $this->logger);
        $this->duplicateChecker = new DuplicateChecker($this->db);
        $this->scorer = new KeywordScorer();
        $this->serpClient = new SerpApiClient($this->db, $this->logger);
        $this->categoryMatcher = new CategoryMatcher(null, $this->logger);
    }

    /**
     * Start a new keyword discovery batch.
     *
     * Collects seeds, stores them, and schedules the first seed processing step
     * via Action Scheduler (each seed = one AS action, fits within 300s timeout).
     *
     * @return string Batch UUID
     */
    public function startBatch(
        string $triggerType = 'manual',
        array $categoryIds = [],
        array $manualSeeds = [],
        bool $useCategories = true
    ): string {
        $batchUuid = wp_generate_uuid4();

        // Create batch record
        $this->db->insert($this->batchTable, [
            'batch_uuid' => $batchUuid,
            'trigger_type' => $triggerType,
            'started_at' => current_time('mysql'),
            'status' => 'running',
        ], ['%s', '%s', '%s', '%s']);

        $this->logger->info('auto_keywords', 'BATCH_STARTED', 'Auto-keyword batch started', [
            'batch_uuid' => $batchUuid,
            'trigger_type' => $triggerType,
        ]);

        $this->setProgress($batchUuid, 'collecting_seeds', 0, 0);

        // Collect seeds (fast — no HTTP calls)
        $seeds = $this->collectSeeds($categoryIds, $manualSeeds, $useCategories);
        if (empty($seeds)) {
            $this->completeBatch($batchUuid, 0, 0, 0, $categoryIds, []);
            return $batchUuid;
        }

        $seedTexts = array_map(fn($s) => $s['text'], $seeds);

        // Store seeds in transient for step-by-step processing
        set_transient(self::SEEDS_TRANSIENT . '_' . $batchUuid, $seeds, 6 * HOUR_IN_SECONDS);

        // Update batch record with seed info
        $this->db->update($this->batchTable, [
            'seed_keywords' => wp_json_encode($seedTexts, JSON_UNESCAPED_UNICODE),
            'categories_processed' => wp_json_encode($categoryIds, JSON_UNESCAPED_UNICODE),
        ], ['batch_uuid' => $batchUuid], ['%s', '%s'], ['%s']);

        $this->setProgress($batchUuid, 'expanding', 0, count($seeds));

        // Schedule first seed via Action Scheduler
        $this->scheduleNextSeed($batchUuid, 0);

        return $batchUuid;
    }

    /**
     * Process a single seed within a batch. Called by Action Scheduler per-step.
     *
     * Each call processes ONE seed (expand → dedupe → score → save) and schedules
     * the next one — guaranteeing each AS action finishes well within 300s.
     */
    public function processSeed(string $batchUuid, int $seedIndex): void
    {
        // Load seeds from transient
        $seeds = get_transient(self::SEEDS_TRANSIENT . '_' . $batchUuid);
        if (!is_array($seeds) || empty($seeds)) {
            $this->failBatch($batchUuid, 'Seeds data lost (transient expired)');
            return;
        }

        $totalSeeds = count($seeds);

        // Check if batch was stopped
        if ($this->isStopped($batchUuid)) {
            $this->logger->info('auto_keywords', 'BATCH_STOP_SIGNAL', 'Batch stop signal received', [
                'batch_uuid' => $batchUuid,
                'seed_index' => $seedIndex,
            ]);
            return; // stopBatch() already marked it failed
        }

        // Check if batch is still running (could have been cleaned up)
        $status = $this->db->get_var($this->db->prepare(
            "SELECT status FROM {$this->batchTable} WHERE batch_uuid = %s",
            $batchUuid
        ));
        if ($status !== 'running') {
            return;
        }

        // Already past the last seed? Complete.
        if ($seedIndex >= $totalSeeds) {
            $this->finishBatch($batchUuid, $seeds);
            return;
        }

        $seed = $seeds[$seedIndex];
        $limitPerCategory = (int) get_option(self::OPTION_LIMIT_PER_CATEGORY, self::DEFAULT_LIMIT_PER_CATEGORY);

        // Read current counters from batch record
        $batch = $this->db->get_row($this->db->prepare(
            "SELECT total_generated, total_duplicates FROM {$this->batchTable} WHERE batch_uuid = %s",
            $batchUuid
        ));
        $totalInserted = (int) ($batch->total_generated ?? 0);
        $totalDuplicates = (int) ($batch->total_duplicates ?? 0);

        $this->setProgress($batchUuid, 'expanding', $seedIndex + 1, $totalSeeds, $totalInserted, $totalDuplicates);

        try {
            // Expand this seed via Alphabet Soup
            $variants = $this->soupGenerator->generate($seed['text'], 'both');

            // Deduplicate + score + save
            $seedInserted = 0;
            foreach ($variants as $variant) {
                $norm = Lemmatizer::normalize($variant['text']);
                if ($this->duplicateChecker->exists($norm)) {
                    $totalDuplicates++;
                    continue;
                }

                // Category
                $categoryId = $seed['category_id'] ?? null;
                if ($categoryId === null || $categoryId === 0) {
                    $categoryId = $this->categoryMatcher->match($variant['text']);
                }

                // Score
                $serpData = $this->serpClient->getAllintitle($variant['text']);
                $allintitle = $serpData ? $serpData['allintitle'] : null;
                $metrics = $this->scorer->score($variant['text'], $allintitle, null);

                // Check per-category limit
                if (!$this->canInsertForCategory((int) ($categoryId ?? 0), $limitPerCategory)) {
                    continue;
                }

                // Save to DB
                $result = $this->db->insert($this->autoTable, [
                    'keyword_text' => $variant['text'],
                    'keyword_norm' => $norm,
                    'category_id' => $categoryId,
                    'search_volume' => null,
                    'allintitle_count' => $allintitle,
                    'kgr_score' => $metrics['kgr_score'],
                    'word_count' => $metrics['word_count'],
                    'difficulty_score' => $metrics['difficulty_score'],
                    'roi_score' => $metrics['roi_score'],
                    'status' => 'pending',
                    'source_type' => $seed['source_type'],
                    'seed_keyword' => $seed['text'],
                    'suggest_source' => $variant['source'],
                    'batch_id' => $batchUuid,
                    'created_at' => current_time('mysql'),
                ], ['%s', '%s', '%d', '%d', '%d', '%f', '%d', '%d', '%f', '%s', '%s', '%s', '%s', '%s', '%s']);

                if ($result !== false) {
                    $seedInserted++;
                    $totalInserted++;
                }
            }

            // Update batch counters
            $this->db->update($this->batchTable, [
                'total_generated' => $totalInserted,
                'total_duplicates' => $totalDuplicates,
            ], ['batch_uuid' => $batchUuid], ['%d', '%d'], ['%s']);

            $this->logger->info('auto_keywords', 'SEED_PROCESSED', 'Seed processed', [
                'batch_uuid' => $batchUuid,
                'seed' => $seed['text'],
                'seed_index' => $seedIndex + 1,
                'seed_total' => $totalSeeds,
                'variants_found' => count($variants),
                'inserted' => $seedInserted,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('auto_keywords', 'SEED_FAILED', 'Seed processing failed, skipping', [
                'batch_uuid' => $batchUuid,
                'seed' => $seed['text'],
                'seed_index' => $seedIndex,
                'error' => $e->getMessage(),
            ]);
            // Continue to next seed — don't kill the whole batch
        }

        // Schedule next seed (or complete if last)
        $nextIndex = $seedIndex + 1;
        if ($nextIndex >= $totalSeeds) {
            $this->finishBatch($batchUuid, $seeds);
        } else {
            $this->setProgress($batchUuid, 'expanding', $nextIndex, $totalSeeds, $totalInserted, $totalDuplicates);
            $this->scheduleNextSeed($batchUuid, $nextIndex);
        }
    }

    /**
     * Schedule the next seed processing step via Action Scheduler.
     */
    private function scheduleNextSeed(string $batchUuid, int $seedIndex): void
    {
        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action(
                time(),
                self::HOOK_PROCESS_SEED,
                [$batchUuid, $seedIndex],
                'tse-auto-keywords'
            );
        } else {
            // Synchronous fallback (no Action Scheduler)
            $this->processSeed($batchUuid, $seedIndex);
        }
    }

    /**
     * Finalize a completed batch.
     */
    private function finishBatch(string $batchUuid, array $seeds): void
    {
        $batch = $this->db->get_row($this->db->prepare(
            "SELECT total_generated, total_duplicates, categories_processed FROM {$this->batchTable} WHERE batch_uuid = %s",
            $batchUuid
        ));

        $totalInserted = (int) ($batch->total_generated ?? 0);
        $totalDuplicates = (int) ($batch->total_duplicates ?? 0);
        $categoryIds = json_decode($batch->categories_processed ?? '[]', true) ?: [];
        $seedTexts = array_map(fn($s) => $s['text'], $seeds);

        $this->completeBatch($batchUuid, $totalInserted, 0, $totalDuplicates, $categoryIds, $seedTexts);
        $this->setProgress($batchUuid, 'completed', count($seeds), count($seeds), $totalInserted, $totalDuplicates);

        // Cleanup transients
        delete_transient(self::SEEDS_TRANSIENT . '_' . $batchUuid);

        $this->logger->info('auto_keywords', 'BATCH_COMPLETED', 'Auto-keyword batch completed', [
            'batch_uuid' => $batchUuid,
            'total_inserted' => $totalInserted,
            'total_duplicates' => $totalDuplicates,
        ]);
    }

    /**
     * Check if we can still insert keywords for this category.
     */
    private function canInsertForCategory(int $categoryId, int $limit): bool
    {
        $currentCount = (int) $this->db->get_var($this->db->prepare(
            "SELECT COUNT(*) FROM {$this->autoTable} WHERE category_id = %d AND status = 'pending'",
            $categoryId
        ));
        return $currentCount < $limit;
    }

    /**
     * Collect seed phrases from categories and manual input.
     *
     * @return array<int, array{text: string, category_id: int|null, source_type: string}>
     */
    private function collectSeeds(array $categoryIds, array $manualSeeds, bool $useCategories): array
    {
        $seeds = [];

        if ($useCategories) {
            $args = [
                'taxonomy' => 'category',
                'hide_empty' => false,
                'orderby' => 'name',
                'order' => 'ASC',
            ];

            if (!empty($categoryIds)) {
                $args['include'] = $categoryIds;
            }

            // Exclude the WP default "Uncategorized" category
            $defaultCatId = (int) get_option('default_category', 0);
            if ($defaultCatId > 0) {
                $args['exclude'] = [$defaultCatId];
            }

            $terms = get_terms($args);
            if (!is_wp_error($terms) && is_array($terms)) {
                foreach ($terms as $term) {
                    $seeds[] = [
                        'text' => $term->name,
                        'category_id' => (int) $term->term_id,
                        'source_type' => 'category',
                    ];

                    // Add description as seed if available
                    $desc = wp_strip_all_tags($term->description);
                    $desc = trim($desc);
                    if ($desc !== '') {
                        // Use first sentence only
                        $firstSentence = preg_split('/[.!?\r\n]/u', $desc, 2)[0] ?? '';
                        $firstSentence = trim($firstSentence);
                        // Limit seed length to 80 chars max
                        if (mb_strlen($firstSentence) > 80) {
                            $firstSentence = mb_substr($firstSentence, 0, 80);
                        }
                        if ($firstSentence !== '' && $firstSentence !== $term->name) {
                            $seeds[] = [
                                'text' => $firstSentence,
                                'category_id' => (int) $term->term_id,
                                'source_type' => 'category',
                            ];
                        }
                    }

                    // Add parent + child combination
                    if ($term->parent > 0) {
                        $parent = get_term($term->parent, 'category');
                        if ($parent && !is_wp_error($parent)) {
                            $seeds[] = [
                                'text' => $parent->name . ' ' . $term->name,
                                'category_id' => (int) $term->term_id,
                                'source_type' => 'category',
                            ];
                        }
                    }
                }
            }
        }

        // Add manual seeds
        foreach ($manualSeeds as $seedText) {
            $seedText = trim($seedText);
            if ($seedText !== '') {
                $seeds[] = [
                    'text' => $seedText,
                    'category_id' => null,
                    'source_type' => 'manual',
                ];
            }
        }

        // Deduplicate seeds by normalized form
        $seen = [];
        $unique = [];
        foreach ($seeds as $seed) {
            $norm = Lemmatizer::normalize($seed['text']);
            if (!isset($seen[$norm])) {
                $seen[$norm] = true;
                $unique[] = $seed;
            }
        }

        return $unique;
    }

    /**
     * Transfer approved auto-keywords to main keywords table.
     *
     * @param array<int, int> $autoKeywordIds IDs from wp_tse_auto_keywords
     * @return array{transferred: int, duplicates: int, duplicate_texts: array<string>}
     */
    public function transferToMainKeywords(array $autoKeywordIds): array
    {
        $keywordsTable = $this->db->prefix . TSE_CG_TABLE_KEYWORDS;
        $transferred = 0;
        $duplicates = 0;
        $duplicateTexts = [];

        foreach ($autoKeywordIds as $id) {
            $id = (int) $id;
            $autoKw = $this->db->get_row($this->db->prepare(
                "SELECT * FROM {$this->autoTable} WHERE id = %d",
                $id
            ));

            if (!$autoKw) {
                continue;
            }

            // Check if exists in main table
            if (!$this->duplicateChecker->canTransfer($autoKw->keyword_norm)) {
                $duplicates++;
                $duplicateTexts[] = $autoKw->keyword_text;
                continue;
            }

            // Insert into main keywords table
            $result = $this->db->insert($keywordsTable, [
                'keyword_text' => $autoKw->keyword_text,
                'keyword_norm' => $autoKw->keyword_norm,
                'status' => 'new',
                'category_hint_id' => $autoKw->category_id ?? 0,
                'created_at' => current_time('mysql'),
                'updated_at' => current_time('mysql'),
            ], ['%s', '%s', '%s', '%d', '%s', '%s']);

            if ($result !== false) {
                // Mark as approved in auto-keywords table
                $this->db->update(
                    $this->autoTable,
                    ['status' => 'approved', 'updated_at' => current_time('mysql')],
                    ['id' => $id],
                    ['%s', '%s'],
                    ['%d']
                );
                $transferred++;
            }
        }

        $this->logger->info('auto_keywords', 'TRANSFER_COMPLETED', 'Keywords transferred to main table', [
            'transferred' => $transferred,
            'duplicates' => $duplicates,
        ]);

        return [
            'transferred' => $transferred,
            'duplicates' => $duplicates,
            'duplicate_texts' => $duplicateTexts,
        ];
    }

    /**
     * Get batch progress for AJAX polling.
     *
     * @return array{batch_uuid: string, phase: string, current: int, total: int}|null
     */
    public function getProgress(string $batchUuid): ?array
    {
        $data = get_transient(self::PROGRESS_TRANSIENT . '_' . $batchUuid);
        return is_array($data) ? $data : null;
    }

    /**
     * Auto-fail all batches stuck in 'running' for over 30 minutes.
     */
    private function cleanupStaleBatches(): void
    {
        $stale = $this->db->get_results(
            "SELECT batch_uuid, started_at FROM {$this->batchTable} WHERE status = 'running'"
        );

        if (!is_array($stale)) {
            return;
        }

        foreach ($stale as $row) {
            $startedAt = strtotime($row->started_at);
            if ($startedAt !== false && (time() - $startedAt) > 7200) { // 2 hours
                $this->failBatch($row->batch_uuid, 'Batch timed out (>2h)');
                $this->logger->warning('auto_keywords', 'BATCH_TIMEOUT', 'Stale batch auto-failed', [
                    'batch_uuid' => $row->batch_uuid,
                    'started_at' => $row->started_at,
                ]);
            }
        }
    }

    /**
     * Get the latest running batch UUID. Auto-fails batches stuck for over 30 minutes.
     */
    public function getRunningBatchUuid(): ?string
    {
        $this->cleanupStaleBatches();

        $uuid = $this->db->get_var(
            "SELECT batch_uuid FROM {$this->batchTable} WHERE status = 'running' ORDER BY started_at DESC LIMIT 1"
        );

        return is_string($uuid) ? $uuid : null;
    }

    /**
     * Get batches for history display. Cleans up stale batches first.
     *
     * @return array<int, object>
     */
    public function getBatches(int $limit = 20): array
    {
        $this->cleanupStaleBatches();

        $results = $this->db->get_results($this->db->prepare(
            "SELECT * FROM {$this->batchTable} ORDER BY started_at DESC LIMIT %d",
            $limit
        ));
        return is_array($results) ? $results : [];
    }

    private function setProgress(string $batchUuid, string $phase, int $current, int $total, int $inserted = 0, int $duplicates = 0): void
    {
        set_transient(self::PROGRESS_TRANSIENT . '_' . $batchUuid, [
            'batch_uuid' => $batchUuid,
            'phase' => $phase,
            'current' => $current,
            'total' => $total,
            'inserted' => $inserted,
            'duplicates' => $duplicates,
        ], 3600);
    }

    private function completeBatch(
        string $batchUuid,
        int $totalGenerated,
        int $totalApproved,
        int $totalDuplicates,
        array $categoryIds,
        array $seedTexts
    ): void {
        $this->db->update($this->batchTable, [
            'total_generated' => $totalGenerated,
            'total_approved' => $totalApproved,
            'total_duplicates' => $totalDuplicates,
            'categories_processed' => wp_json_encode($categoryIds, JSON_UNESCAPED_UNICODE),
            'seed_keywords' => wp_json_encode($seedTexts, JSON_UNESCAPED_UNICODE),
            'finished_at' => current_time('mysql'),
            'status' => 'completed',
        ], ['batch_uuid' => $batchUuid], ['%d', '%d', '%d', '%s', '%s', '%s', '%s'], ['%s']);
    }

    private function failBatch(string $batchUuid, string $error): void
    {
        $this->db->update($this->batchTable, [
            'finished_at' => current_time('mysql'),
            'status' => 'failed',
            'error_message' => $error,
        ], ['batch_uuid' => $batchUuid], ['%s', '%s', '%s'], ['%s']);
    }

    /**
     * Request a running batch to stop. The batch loop checks this flag after each seed.
     */
    public function stopBatch(string $batchUuid): void
    {
        set_transient(self::STOP_TRANSIENT . '_' . $batchUuid, '1', 3600);
        $this->failBatch($batchUuid, 'Stopped by user');
        delete_transient(self::PROGRESS_TRANSIENT . '_' . $batchUuid);

        // Cancel any pending Action Scheduler actions for this batch
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('tse_auto_keywords_run_batch', null, 'tse-auto-keywords');
            as_unschedule_all_actions(self::HOOK_PROCESS_SEED, null, 'tse-auto-keywords');
        }

        // Cleanup seeds transient
        delete_transient(self::SEEDS_TRANSIENT . '_' . $batchUuid);

        $this->logger->info('auto_keywords', 'BATCH_STOPPED', 'Batch stopped by user', [
            'batch_uuid' => $batchUuid,
        ]);
    }

    /**
     * Stop all running batches at once.
     */
    public function stopAllBatches(): int
    {
        $running = $this->db->get_results(
            "SELECT batch_uuid FROM {$this->batchTable} WHERE status = 'running'"
        );

        if (!is_array($running) || empty($running)) {
            return 0;
        }

        foreach ($running as $row) {
            $this->stopBatch($row->batch_uuid);
        }

        return count($running);
    }

    /**
     * Check if a stop was requested for this batch.
     */
    private function isStopped(string $batchUuid): bool
    {
        return (bool) get_transient(self::STOP_TRANSIENT . '_' . $batchUuid);
    }

    /**
     * Count auto-keywords by status.
     *
     * @return array{pending: int, approved: int, rejected: int, total: int}
     */
    public function getCounts(): array
    {
        $rows = $this->db->get_results(
            "SELECT status, COUNT(*) AS cnt FROM {$this->autoTable} GROUP BY status",
            ARRAY_A
        );

        $counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'total' => 0];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                $status = (string) ($row['status'] ?? '');
                $cnt = (int) ($row['cnt'] ?? 0);
                if (isset($counts[$status])) {
                    $counts[$status] = $cnt;
                }
                $counts['total'] += $cnt;
            }
        }

        return $counts;
    }

    /**
     * Update status for auto-keywords.
     *
     * @param array<int, int> $ids
     */
    public function updateStatus(array $ids, string $newStatus): int
    {
        if (empty($ids)) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $args = array_merge([$newStatus, current_time('mysql')], array_map('intval', $ids));

        $result = $this->db->query($this->db->prepare(
            "UPDATE {$this->autoTable} SET status = %s, updated_at = %s WHERE id IN ({$placeholders})",
            ...$args
        ));

        return $result !== false ? (int) $result : 0;
    }

    /**
     * Delete auto-keywords.
     *
     * @param array<int, int> $ids
     */
    public function deleteKeywords(array $ids): int
    {
        if (empty($ids)) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $result = $this->db->query($this->db->prepare(
            "DELETE FROM {$this->autoTable} WHERE id IN ({$placeholders})",
            ...array_map('intval', $ids)
        ));

        return $result !== false ? (int) $result : 0;
    }
}
