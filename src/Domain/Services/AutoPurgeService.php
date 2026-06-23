<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Services;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Database\Keywords;
use wpdb;

final class AutoPurgeService
{
    private wpdb $db;
    private Keywords $keywords;
    private string $tasksTable;
    private string $logsTable;

    public function __construct(?wpdb $db = null, ?Keywords $keywords = null)
    {
        global $wpdb;
        $this->db = $db instanceof wpdb ? $db : $wpdb;
        $this->keywords = $keywords instanceof Keywords ? $keywords : new Keywords();
        $this->tasksTable = $this->db->prefix . TSE_CG_TABLE_TASKS;
        $this->logsTable = $this->db->prefix . TSE_CG_TABLE_LOGS;
    }

    /**
     * Auto-purge generated draft/pending posts that are not human-edited.
     * This is a safety mechanism to clean up content that failed similarity checks
     * or was marked for deletion.
     *
     * @param int $limit Maximum number of posts to purge in one run
     * @return array{purged:int, skipped:int, errors:array<string>}
     */
    public function purgeGeneratedDrafts(int $limit = 10): array
    {
        $result = [
            'purged' => 0,
            'skipped' => 0,
            'errors' => [],
        ];

        // Find tasks with posts that need purging
        $sql = $this->db->prepare(
            "SELECT t.task_uuid, t.post_id, t.keyword_id, k.keyword_text
             FROM {$this->tasksTable} t
             LEFT JOIN {$this->db->prefix}tse_keywords k ON t.keyword_id = k.id
             INNER JOIN {$this->db->posts} p ON t.post_id = p.ID
             WHERE t.post_id IS NOT NULL 
               AND t.post_id > 0
               AND p.post_status IN ('draft', 'pending')
               AND t.is_human_edited = 0
               AND (t.status LIKE '%REJECTED_DUPLICATE%' OR t.status LIKE '%PURGE%')
             ORDER BY t.updated_at ASC
             LIMIT %d",
            $limit
        );

        $tasks = $this->db->get_results($sql, ARRAY_A);

        if (!is_array($tasks)) {
            $result['errors'][] = 'Failed to query tasks for purging';
            return $result;
        }

        foreach ($tasks as $task) {
            $postId = (int) ($task['post_id'] ?? 0);
            $taskUuid = (string) ($task['task_uuid'] ?? '');
            $keywordId = (int) ($task['keyword_id'] ?? 0);
            $keywordText = (string) ($task['keyword_text'] ?? '');

            if ($postId <= 0) {
                $result['skipped']++;
                continue;
            }

            // Verify post is still draft/pending and not human-edited
            $post = get_post($postId);
            if (!$post || !in_array($post->post_status, ['draft', 'pending'], true)) {
                $result['skipped']++;
                continue;
            }

            // Check if post was human-edited (additional safety check)
            if ($this->isPostHumanEdited($postId)) {
                $this->logInfo('CONTENT_PURGE_SKIPPED_HUMAN_EDITED', "Post {$postId} was human-edited, skipping purge", [
                    'task_uuid' => $taskUuid,
                    'post_id' => $postId,
                    'keyword_id' => $keywordId,
                ]);
                $result['skipped']++;
                continue;
            }

            // Delete the post permanently
            $deleteResult = wp_delete_post($postId, true);

            if ($deleteResult === false) {
                $result['errors'][] = "Failed to delete post {$postId}";
                continue;
            }

            // Update task to reflect purged content
            $this->db->update(
                $this->tasksTable,
                [
                    'post_id' => null,
                    'content_html' => null,
                    'content_plaintext' => null,
                    'status' => 'CONTENT_PURGED',
                    'status_reason' => 'Content purged due to duplicate detection or manual purge',
                    'updated_at' => current_time('mysql'),
                ],
                ['task_uuid' => $taskUuid],
                ['%s', '%s', '%s', '%s', '%s'],
                ['%s']
            );

            // Recycle keyword back to 'new' if it was used
            if ($keywordId > 0) {
                $this->keywords->releaseKeyword($keywordId, $taskUuid, false, 'Content purged, keyword recycled');
            }

            $this->logInfo('CONTENT_PURGED', "Purged post {$postId} for keyword: {$keywordText}", [
                'task_uuid' => $taskUuid,
                'post_id' => $postId,
                'keyword_id' => $keywordId,
                'keyword_text' => $keywordText,
            ]);

            $result['purged']++;
        }

        return $result;
    }

    /**
     * Handle published duplicates by moving to draft and applying noindex.
     * This does NOT delete published content - just makes it non-indexable.
     *
     * @param int $limit Maximum number of posts to process
     * @return array{processed:int, skipped:int, errors:array<string>}
     */
    public function handlePublishedDuplicates(int $limit = 5): array
    {
        $result = [
            'processed' => 0,
            'skipped' => 0,
            'errors' => [],
        ];

        // Find published posts that are duplicates
        $sql = $this->db->prepare(
            "SELECT t.task_uuid, t.post_id, t.keyword_id, k.keyword_text, t.internal_similarity_score
             FROM {$this->tasksTable} t
             LEFT JOIN {$this->db->prefix}tse_keywords k ON t.keyword_id = k.id
             INNER JOIN {$this->db->posts} p ON t.post_id = p.ID
             WHERE t.post_id IS NOT NULL 
               AND t.post_id > 0
               AND p.post_status = 'publish'
               AND t.status = 'REJECTED_DUPLICATE'
               AND t.internal_similarity_score >= 0.8500
             ORDER BY t.updated_at ASC
             LIMIT %d",
            $limit
        );

        $tasks = $this->db->get_results($sql, ARRAY_A);

        if (!is_array($tasks)) {
            $result['errors'][] = 'Failed to query published duplicates';
            return $result;
        }

        foreach ($tasks as $task) {
            $postId = (int) ($task['post_id'] ?? 0);
            $taskUuid = (string) ($task['task_uuid'] ?? '');
            $keywordId = (int) ($task['keyword_id'] ?? 0);
            $keywordText = (string) ($task['keyword_text'] ?? '');
            $similarityScore = (float) ($task['internal_similarity_score'] ?? 0);

            if ($postId <= 0) {
                $result['skipped']++;
                continue;
            }

            // Move to draft status
            $updateResult = $this->db->update(
                $this->db->posts,
                ['post_status' => 'draft'],
                ['ID' => $postId],
                ['%s'],
                ['%d']
            );

            if ($updateResult === false) {
                $result['errors'][] = "Failed to update post {$postId} to draft";
                continue;
            }

            // Apply noindex via post meta
            update_post_meta($postId, '_tse_noindex', '1');
            update_post_meta($postId, '_tse_duplicate_reason', 'Internal similarity score: ' . $similarityScore);

            // Update task status
            $this->db->update(
                $this->tasksTable,
                [
                    'status' => 'PUBLISHED_DUPLICATE_NOINDEX_APPLIED',
                    'status_reason' => 'Published duplicate moved to draft and noindex applied',
                    'updated_at' => current_time('mysql'),
                ],
                ['task_uuid' => $taskUuid],
                ['%s', '%s', '%s'],
                ['%s']
            );

            $this->logWarning('PUBLISHED_DUPLICATE_NOINDEX_APPLIED', "Published duplicate moved to draft: {$keywordText} (similarity: {$similarityScore})", [
                'task_uuid' => $taskUuid,
                'post_id' => $postId,
                'keyword_id' => $keywordId,
                'similarity_score' => $similarityScore,
            ]);

            $result['processed']++;
        }

        return $result;
    }

    /**
     * Check if a post has been human-edited.
     *
     * @param int $postId
     * @return bool
     */
    private function isPostHumanEdited(int $postId): bool
    {
        $post = get_post($postId);
        if (!$post) {
            return false;
        }

        // Check if post meta indicates human editing
        $humanEdited = get_post_meta($postId, '_tse_human_edited', true);
        if ($humanEdited === '1') {
            return true;
        }

        // Check if post was modified after initial creation
        $createdTime = strtotime($post->post_date_gmt);
        $modifiedTime = strtotime($post->post_modified_gmt);
        
        // If modified more than 5 minutes after creation, consider it human-edited
        if (($modifiedTime - $createdTime) > 300) {
            return true;
        }

        // Check for WordPress revision history (indicates manual editing)
        $revisions = wp_get_post_revisions($postId);
        if (count($revisions) > 1) {
            return true;
        }

        return false;
    }

    /**
     * Log informational message.
     */
    private function logInfo(string $eventType, string $message, array $context = []): void
    {
        $this->log('INFO', $eventType, $message, $context);
    }

    /**
     * Log warning message.
     */
    private function logWarning(string $eventType, string $message, array $context = []): void
    {
        $this->log('WARNING', $eventType, $message, $context);
    }

    /**
     * Log error message.
     */
    private function logError(string $eventType, string $message, array $context = []): void
    {
        $this->log('ERROR', $eventType, $message, $context);
    }

    /**
     * Generic logging method.
     */
    private function log(string $level, string $eventType, string $message, array $context = []): void
    {
        $this->db->insert(
            $this->logsTable,
            [
                'log_time' => current_time('mysql'),
                'level' => $level,
                'component' => 'AutoPurgeService',
                'event_type' => $eventType,
                'message' => $message,
                'context_json' => !empty($context) ? wp_json_encode($context) : null,
                'created_at' => current_time('mysql'),
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s', '%s']
        );
    }
}