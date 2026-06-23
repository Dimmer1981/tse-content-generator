<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Publishing;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Infra\Logger;

/**
 * Service for automatically scheduling TSE draft posts.
 *
 * Finds drafts created by the plugin (identified by _tse_task_uuid meta)
 * and schedules them for publication based on category queue.
 *
 * Best practices WordPress 2026:
 * - Batch processing with limits to prevent timeouts
 * - Category-based queue for even distribution
 * - Comprehensive logging for debugging
 * - Defensive programming with edge case handling
 */
final class DraftScheduler
{
    private const CRON_HOOK = 'tse_cg_schedule_drafts';
    private const BATCH_SIZE = 10; // Process max 10 drafts per cron run

    private Logger $logger;

    public function __construct(Logger $logger)
    {
        $this->logger = $logger;
    }

    /**
     * Register WordPress hooks for the draft scheduler.
     */
    public function register(): void
    {
        add_action(self::CRON_HOOK, [$this, 'processUnscheduledDrafts']);
    }

    /**
     * Ensure the cron event is scheduled.
     * Called on plugin init.
     */
    public static function ensureScheduled(): void
    {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            // Run every hour
            wp_schedule_event(time() + 60, 'hourly', self::CRON_HOOK);
        }
    }

    /**
     * Unschedule the cron event.
     * Called on plugin deactivation.
     */
    public static function unschedule(): void
    {
        $timestamp = wp_next_scheduled(self::CRON_HOOK);
        if ($timestamp) {
            wp_unschedule_event($timestamp, self::CRON_HOOK);
        }
    }

    /**
     * Process unscheduled TSE drafts.
     * Main cron callback - finds drafts and schedules them.
     */
    public function processUnscheduledDrafts(): void
    {
        $this->logger->info('draft_scheduler', 'CRON_START', 'Starting draft scheduling cron job', []);

        $drafts = $this->findUnscheduledTseDrafts();

        if (empty($drafts)) {
            $this->logger->debug('draft_scheduler', 'NO_DRAFTS', 'No unscheduled drafts found', []);
            return;
        }

        $this->logger->info('draft_scheduler', 'DRAFTS_FOUND', 'Found unscheduled drafts', [
            'count' => count($drafts),
        ]);

        $scheduled = 0;
        $failed = 0;

        foreach ($drafts as $post) {
            $result = $this->schedulePost($post);
            if ($result) {
                $scheduled++;
            } else {
                $failed++;
            }
        }

        $this->logger->info('draft_scheduler', 'CRON_COMPLETE', 'Draft scheduling complete', [
            'scheduled' => $scheduled,
            'failed' => $failed,
            'total' => count($drafts),
        ]);
    }

    /**
     * Find TSE drafts that don't have a scheduled publication date.
     *
     * Criteria:
     * - post_status = 'draft'
     * - Has _tse_task_uuid meta (created by TSE plugin)
     * - Not already scheduled (post_date is in past or current)
     *
     * @return \WP_Post[]
     */
    private function findUnscheduledTseDrafts(): array
    {
        $args = [
            'post_type'      => 'post',
            'post_status'    => 'draft',
            'posts_per_page' => self::BATCH_SIZE,
            'orderby'        => 'date',
            'order'          => 'ASC', // Oldest first
            'meta_query'     => [
                [
                    'key'     => '_tse_task_uuid',
                    'compare' => 'EXISTS',
                ],
            ],
            'no_found_rows'          => true,
            'update_post_meta_cache' => true,
            'update_post_term_cache' => true,
        ];

        $query = new \WP_Query($args);

        return $query->posts;
    }

    /**
     * Schedule a single post based on its category.
     *
     * @param \WP_Post $post The draft post to schedule
     * @return bool True if scheduled successfully
     */
    private function schedulePost(\WP_Post $post): bool
    {
        $postId = $post->ID;
        $taskUuid = get_post_meta($postId, '_tse_task_uuid', true);

        // Get post categories
        $categories = wp_get_post_categories($postId, ['fields' => 'ids']);

        if (empty($categories)) {
            // Assign to fallback category if none exists
            $categoryId = $this->getFallbackCategoryId();
            if ($categoryId > 0) {
                wp_set_post_categories($postId, [$categoryId], false);
                $categories = [$categoryId];
                $this->logger->debug('draft_scheduler', 'FALLBACK_CATEGORY', 'Assigned fallback category', [
                    'post_id' => $postId,
                    'category_id' => $categoryId,
                ]);
            }
        }

        $categoryId = !empty($categories) ? (int) $categories[0] : 0;

        if ($categoryId <= 0) {
            $this->logger->warning('draft_scheduler', 'NO_CATEGORY', 'Cannot schedule post without category', [
                'post_id' => $postId,
            ]);
            return false;
        }

        // Calculate next publish date for this category
        $scheduledDate = $this->calculateNextPublishDate($categoryId);
        $scheduledDateGmt = get_gmt_from_date($scheduledDate);

        // Update post to scheduled status
        $updateData = [
            'ID'            => $postId,
            'post_status'   => 'future',
            'post_date'     => $scheduledDate,
            'post_date_gmt' => $scheduledDateGmt,
        ];

        $result = wp_update_post($updateData, true);

        if (is_wp_error($result)) {
            $this->logger->error('draft_scheduler', 'SCHEDULE_FAILED', 'Failed to schedule post', [
                'post_id' => $postId,
                'category_id' => $categoryId,
                'error' => $result->get_error_message(),
            ]);
            return false;
        }

        // Flush post cache so the next getLastScheduledDateForCategory() call
        // sees this just-scheduled post (critical when processing multiple drafts in a loop)
        clean_post_cache($postId);

        $this->logger->info('draft_scheduler', 'POST_SCHEDULED', 'Draft scheduled for publication', [
            'post_id' => $postId,
            'category_id' => $categoryId,
            'scheduled_date' => $scheduledDate,
            'task_uuid' => $taskUuid ?: 'unknown',
        ]);

        return true;
    }

    /**
     * Get the last publication date for a specific category.
     * Checks both scheduled (future) and already published posts in a single query.
     * Returns the latest date to ensure max 1 post per day per category.
     *
     * @param int $categoryId The category ID to check
     * @return string|null MySQL datetime string or null if none
     */
    private function getLastScheduledDateForCategory(int $categoryId): ?string
    {
        if ($categoryId <= 0) {
            return null;
        }

        // Single query for both scheduled (future) AND published posts
        // This ensures we find the latest post regardless of status
        // cache_results=false ensures fresh DB reads when scheduling multiple drafts in a loop
        $args = [
            'post_type'      => 'post',
            'post_status'    => ['future', 'publish'], // Both scheduled AND published
            'posts_per_page' => 1,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'cat'            => $categoryId,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'cache_results'  => false,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ];

        $query = new \WP_Query($args);

        if (!$query->have_posts()) {
            $this->logger->debug('draft_scheduler', 'NO_POSTS_IN_CATEGORY', 'No scheduled or published posts found in category', [
                'category_id' => $categoryId,
            ]);
            return null;
        }

        $post = get_post($query->posts[0]);
        if (!$post) {
            return null;
        }

        $this->logger->debug('draft_scheduler', 'LAST_POST_FOUND', 'Found last post in category', [
            'category_id' => $categoryId,
            'post_id' => $post->ID,
            'post_status' => $post->post_status,
            'post_date' => $post->post_date,
        ]);

        return $post->post_date;
    }

    /**
     * Calculate the next available publish date for a category.
     *
     * Ensures maximum 1 post per day per category.
     *
     * Logic:
     * 1. Find the last post in this category (scheduled OR published)
     * 2. If exists: next day after that post
     * 3. If not exists: tomorrow
     * 4. Random time between 7:00 and 9:00 AM (WordPress timezone)
     *
     * @param int $categoryId The category ID
     * @return string MySQL datetime string
     */
    private function calculateNextPublishDate(int $categoryId): string
    {
        $wpTimezone = wp_timezone();

        // Get the latest post date (either scheduled or published)
        $lastPostDate = $this->getLastScheduledDateForCategory($categoryId);

        if ($lastPostDate !== null) {
            // Create a new DateTime to avoid modifying the original
            $lastDate = new \DateTime($lastPostDate, $wpTimezone);
            $nextDate = (clone $lastDate)->modify('+1 day');

            $this->logger->debug('draft_scheduler', 'NEXT_DATE_CALCULATED', 'Calculated next date from existing post', [
                'category_id' => $categoryId,
                'last_post_date' => $lastPostDate,
                'next_date_base' => $nextDate->format('Y-m-d'),
            ]);
        } else {
            $nextDate = new \DateTime('tomorrow', $wpTimezone);

            $this->logger->debug('draft_scheduler', 'NEXT_DATE_DEFAULT', 'No existing posts, using tomorrow', [
                'category_id' => $categoryId,
                'next_date_base' => $nextDate->format('Y-m-d'),
            ]);
        }

        // Random time between 7:00 and 8:59 AM
        $randomMinutes = random_int(420, 539);
        $hours = intdiv($randomMinutes, 60);
        $minutes = $randomMinutes % 60;

        $nextDate->setTime($hours, $minutes, 0);

        // Ensure not scheduling in the past
        $now = new \DateTime('now', $wpTimezone);
        if ($nextDate <= $now) {
            $originalDate = $nextDate->format('Y-m-d H:i:s');
            $nextDate = (clone $now)->modify('+1 day');
            $nextDate->setTime($hours, $minutes, 0);

            $this->logger->debug('draft_scheduler', 'DATE_ADJUSTED', 'Adjusted date to avoid past scheduling', [
                'category_id' => $categoryId,
                'original_date' => $originalDate,
                'adjusted_date' => $nextDate->format('Y-m-d H:i:s'),
            ]);
        }

        return $nextDate->format('Y-m-d H:i:s');
    }

    /**
     * Get fallback category ID ("Прочее").
     *
     * @return int Category ID or 0 if not found
     */
    private function getFallbackCategoryId(): int
    {
        $term = get_term_by('slug', 'prochee', 'category');
        if ($term && !is_wp_error($term)) {
            return (int) $term->term_id;
        }

        $term = get_term_by('name', 'Прочее', 'category');
        if ($term && !is_wp_error($term)) {
            return (int) $term->term_id;
        }

        // Create if doesn't exist
        $result = wp_insert_term('Прочее', 'category', [
            'slug' => 'prochee',
            'description' => 'Статьи, которые не подходят под другие категории',
        ]);

        if (!is_wp_error($result) && isset($result['term_id'])) {
            return (int) $result['term_id'];
        }

        return 0;
    }

    /**
     * Manually trigger draft scheduling (for admin/diagnostic use).
     *
     * @return array{scheduled: int, failed: int, total: int}
     */
    public function runManually(): array
    {
        $drafts = $this->findUnscheduledTseDrafts();

        if (empty($drafts)) {
            return ['scheduled' => 0, 'failed' => 0, 'total' => 0];
        }

        $scheduled = 0;
        $failed = 0;

        foreach ($drafts as $post) {
            if ($this->schedulePost($post)) {
                $scheduled++;
            } else {
                $failed++;
            }
        }

        return [
            'scheduled' => $scheduled,
            'failed' => $failed,
            'total' => count($drafts),
        ];
    }
}
