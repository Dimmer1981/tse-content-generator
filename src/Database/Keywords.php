<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Database;

defined('ABSPATH') || exit;

use wpdb;

final class Keywords
{
    private wpdb $db;
    private string $table;

    public function __construct(?wpdb $db = null)
    {
        global $wpdb;
        $this->db = $db instanceof wpdb ? $db : $wpdb;
        $this->table = $this->db->prefix . TSE_CG_TABLE_KEYWORDS;
    }

    /**
     * Atomically lock the next available keyword for processing.
     * Race-condition safe using SQL transaction and atomic UPDATE.
     *
     * @param string $taskUuid The UUID of the task locking the keyword
     * @return array{ok:bool, keyword_id:int|null, keyword_text:string|null, error:string|null}
     */
    public function lockNextKeyword(string $taskUuid): array
    {
        // Start transaction for atomicity
        $this->db->query('START TRANSACTION');

        try {
            // Find and lock the next available keyword atomically
            $sql = $this->db->prepare(
                "SELECT id, keyword_text, keyword_norm 
                 FROM {$this->table} 
                 WHERE status = 'new' 
                 ORDER BY created_at ASC 
                 LIMIT 1 
                 FOR UPDATE"
            );

            $keyword = $this->db->get_row($sql, ARRAY_A);

            if (!$keyword || !is_array($keyword)) {
                $this->db->query('ROLLBACK');
                return [
                    'ok' => false,
                    'keyword_id' => null,
                    'keyword_text' => null,
                    'error' => 'No available keywords found',
                ];
            }

            $keywordId = (int) $keyword['id'];
            $keywordText = (string) $keyword['keyword_text'];
            $keywordNorm = (string) $keyword['keyword_norm'];

            // Update the keyword status to locked
            $updateSql = $this->db->prepare(
                "UPDATE {$this->table} 
                 SET status = 'locked', 
                     locked_by_task_uuid = %s, 
                     locked_at = NOW(), 
                     updated_at = NOW() 
                 WHERE id = %d",
                $taskUuid,
                $keywordId
            );

            $updated = $this->db->query($updateSql);

            if ($updated === false) {
                $this->db->query('ROLLBACK');
                return [
                    'ok' => false,
                    'keyword_id' => null,
                    'keyword_text' => null,
                    'error' => 'Failed to lock keyword: ' . $this->db->last_error,
                ];
            }

            // Commit transaction
            $this->db->query('COMMIT');

            return [
                'ok' => true,
                'keyword_id' => $keywordId,
                'keyword_text' => $keywordText,
                'error' => null,
            ];

        } catch (\Exception $e) {
            $this->db->query('ROLLBACK');
            return [
                'ok' => false,
                'keyword_id' => null,
                'keyword_text' => null,
                'error' => 'Database error: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Mark a keyword as used (processed successfully).
     *
     * @param int $keywordId The keyword ID
     * @param int $postId The post ID that was created
     * @param string $taskUuid The task UUID
     * @return bool
     */
    public function markKeywordAsUsed(int $keywordId, int $postId, string $taskUuid): bool
    {
        $sql = $this->db->prepare(
            "UPDATE {$this->table} 
             SET status = 'used', 
                 linked_post_id = %d, 
                 locked_by_task_uuid = NULL, 
                 locked_at = NULL, 
                 used_at = NOW(), 
                 updated_at = NOW() 
             WHERE id = %d 
               AND locked_by_task_uuid = %s",
            $postId,
            $keywordId,
            $taskUuid
        );

        $result = $this->db->query($sql);
        return $result !== false;
    }

    /**
     * Release a failed keyword back to 'new' status or mark as auxiliary.
     *
     * @param int $keywordId The keyword ID
     * @param string $taskUuid The task UUID
     * @param bool $isAuxiliary Whether to mark as auxiliary instead of new
     * @param string $reason Optional failure reason
     * @return bool
     */
    public function releaseKeyword(int $keywordId, string $taskUuid, bool $isAuxiliary = false, string $reason = ''): bool
    {
        $status = $isAuxiliary ? 'auxiliary' : 'new';
        
        $sql = $this->db->prepare(
            "UPDATE {$this->table} 
             SET status = %s, 
                 linked_post_id = NULL, 
                 locked_by_task_uuid = NULL, 
                 locked_at = NULL, 
                 last_failed_reason = %s, 
                 last_task_uuid = %s, 
                 updated_at = NOW() 
             WHERE id = %d 
               AND locked_by_task_uuid = %s",
            $status,
            $reason,
            $taskUuid,
            $keywordId,
            $taskUuid
        );

        $result = $this->db->query($sql);
        return $result !== false;
    }

    /**
     * Quarantine a keyword after multiple duplicate failures.
     *
     * @param int $keywordId The keyword ID
     * @param string $taskUuid The task UUID
     * @param string $reason The quarantine reason
     * @return bool
     */
    public function quarantineKeyword(int $keywordId, string $taskUuid, string $reason = ''): bool
    {
        $sql = $this->db->prepare(
            "UPDATE {$this->table} 
             SET status = 'quarantined', 
                 linked_post_id = NULL, 
                 locked_by_task_uuid = NULL, 
                 locked_at = NULL, 
                 last_failed_reason = %s, 
                 last_task_uuid = %s, 
                 updated_at = NOW() 
             WHERE id = %d 
               AND locked_by_task_uuid = %s",
            $reason,
            $taskUuid,
            $keywordId,
            $taskUuid
        );

        $result = $this->db->query($sql);
        return $result !== false;
    }

    /**
     * Increment duplicate failure count for a keyword.
     *
     * @param int $keywordId The keyword ID
     * @return bool
     */
    public function incrementDuplicateFailure(int $keywordId): bool
    {
        $sql = $this->db->prepare(
            "UPDATE {$this->table} 
             SET attempts_failed_duplicate = attempts_failed_duplicate + 1, 
                 updated_at = NOW() 
             WHERE id = %d",
            $keywordId
        );

        $result = $this->db->query($sql);
        return $result !== false;
    }

    /**
     * Get keyword by ID.
     *
     * @param int $keywordId
     * @return array<string,mixed>|null
     */
    public function getKeywordById(int $keywordId): ?array
    {
        $sql = $this->db->prepare(
            "SELECT * FROM {$this->table} WHERE id = %d",
            $keywordId
        );

        $result = $this->db->get_row($sql, ARRAY_A);
        return is_array($result) ? $result : null;
    }

    /**
     * Add a new keyword to queue with Main/Auxiliary parsing.
     *
     * @param string $keywordText The keyword text (format: "MainKeyword;Auxiliary1,Auxiliary2")
     * @param string $status The initial status
     * @param int|null $categoryHintId Optional category hint
     * @return array{ok:bool, keyword_id:int|null, error:string|null}
     */
    public function addKeyword(string $keywordText, string $status = 'new', ?int $categoryHintId = null): array
    {
        // Parse Main/Auxiliary format: "MainKeyword;Auxiliary1,Auxiliary2"
        $parts = explode(';', $keywordText, 2);
        $mainKeyword = trim($parts[0] ?? '');
        $auxiliaryKeywords = isset($parts[1]) ? array_map('trim', explode(',', $parts[1])) : [];
        
        if ($mainKeyword === '') {
            return [
                'ok' => false,
                'keyword_id' => null,
                'error' => 'Main keyword is required',
            ];
        }
        
        // Add main keyword (unique anchor)
        $mainResult = $this->addSingleKeyword($mainKeyword, 'new', $categoryHintId);
        if (!$mainResult['ok']) {
            return $mainResult;
        }
        
        // Add auxiliary keywords (reusable)
        $addedCount = 1; // Main keyword added
        foreach ($auxiliaryKeywords as $auxKeyword) {
            if (!empty(trim($auxKeyword))) {
                $auxResult = $this->addSingleKeyword(trim($auxKeyword), 'auxiliary', $categoryHintId);
                if ($auxResult['ok']) {
                    $addedCount++;
                }
            }
        }
        
        return [
            'ok' => true,
            'keyword_id' => $mainResult['keyword_id'],
            'error' => null,
            'added_count' => $addedCount,
        ];
    }
    
    /**
     * Add a single keyword to database
     */
    private function addSingleKeyword(string $keywordText, string $status = 'new', ?int $categoryHintId = null): array
    {
        // Normalize keyword for uniqueness (mb_strtolower for Cyrillic support)
        $keywordNorm = mb_strtolower(trim(preg_replace('/\s+/', ' ', $keywordText)), 'UTF-8');
        
        // Check if keyword already exists
        $existing = $this->db->get_var(
            $this->db->prepare(
                "SELECT id FROM {$this->table} WHERE keyword_norm = %s",
                $keywordNorm
            )
        );

        if ($existing) {
            return [
                'ok' => false,
                'keyword_id' => null,
                'error' => 'Keyword already exists: ' . $keywordText,
            ];
        }

        $sql = $this->db->prepare(
            "INSERT INTO {$this->table} 
             (keyword_text, keyword_norm, status, category_hint_id, created_at, updated_at) 
             VALUES (%s, %s, %s, %d, NOW(), NOW())",
            $keywordText,
            $keywordNorm,
            $status,
            $categoryHintId ?? 0
        );

        $result = $this->db->query($sql);

        if ($result === false) {
            return [
                'ok' => false,
                'keyword_id' => null,
                'error' => 'Failed to add keyword: ' . $this->db->last_error,
            ];
        }

        return [
            'ok' => true,
            'keyword_id' => (int) $this->db->insert_id,
            'error' => null,
        ];
    }

    /**
     * Get keyword counts by status.
     *
     * @return array{new:int, used:int, auxiliary:int, quarantined:int, locked:int}
     */
    public function getKeywordCounts(): array
    {
        $rows = $this->db->get_results(
            "SELECT status, COUNT(*) AS cnt FROM {$this->table} GROUP BY status",
            ARRAY_A
        );

        $counts = ['new' => 0, 'used' => 0, 'auxiliary' => 0, 'quarantined' => 0, 'locked' => 0];

        if (is_array($rows)) {
            foreach ($rows as $row) {
                $status = isset($row['status']) ? (string) $row['status'] : '';
                $cnt = isset($row['cnt']) ? (int) $row['cnt'] : 0;
                if (isset($counts[$status])) {
                    $counts[$status] = $cnt;
                }
            }
        }

        return $counts;
    }

    /**
     * Get keywords by status with pagination.
     *
     * @param string $status
     * @param int $limit
     * @param int $offset
     * @return array<int, array<string,mixed>>
     */
    public function getKeywordsByStatus(string $status, int $limit = 50, int $offset = 0): array
    {
        $sql = $this->db->prepare(
            "SELECT * FROM {$this->table} 
             WHERE status = %s 
             ORDER BY created_at DESC 
             LIMIT %d OFFSET %d",
            $status,
            $limit,
            $offset
        );

        $results = $this->db->get_results($sql, ARRAY_A);
        return is_array($results) ? $results : [];
    }

    /**
     * Unquarantine keywords (reset to new status).
     *
     * @param array<int> $keywordIds Array of keyword IDs
     * @return int Number of keywords unquarantined
     */
    public function unquarantineKeywords(array $keywordIds): int
    {
        if (empty($keywordIds)) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($keywordIds), '%d'));
        
        $sql = $this->db->prepare(
            "UPDATE {$this->table} 
             SET status = 'new', 
                 attempts_failed_duplicate = 0, 
                 last_failed_reason = NULL, 
                 last_task_uuid = NULL, 
                 updated_at = NOW() 
             WHERE id IN ({$placeholders})",
            $keywordIds
        );

        $result = $this->db->query($sql);
        return $result !== false ? (int) $result : 0;
    }

    /**
     * Reset failure attempts for keywords.
     *
     * @param array<int> $keywordIds Array of keyword IDs
     * @return int Number of keywords reset
     */
    public function resetFailureAttempts(array $keywordIds): int
    {
        if (empty($keywordIds)) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($keywordIds), '%d'));
        
        $sql = $this->db->prepare(
            "UPDATE {$this->table} 
             SET attempts_failed_duplicate = 0, 
                 last_failed_reason = NULL, 
                 last_task_uuid = NULL, 
                 updated_at = NOW() 
             WHERE id IN ({$placeholders})",
            $keywordIds
        );

        $result = $this->db->query($sql);
        return $result !== false ? (int) $result : 0;
    }

    /**
     * Delete keywords (only new/auxiliary, never used).
     *
     * @param array<int> $keywordIds Array of keyword IDs
     * @return int Number of keywords deleted
     */
    public function deleteKeywords(array $keywordIds): int
    {
        if (empty($keywordIds)) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($keywordIds), '%d'));
        
        $sql = $this->db->prepare(
            "DELETE FROM {$this->table} 
             WHERE id IN ({$placeholders}) 
               AND status IN ('new', 'auxiliary')",
            $keywordIds
        );

        $result = $this->db->query($sql);
        return $result !== false ? (int) $result : 0;
    }

    /**
     * Move keywords to different status.
     *
     * @param array<int> $keywordIds Array of keyword IDs
     * @param string $newStatus New status
     * @return int Number of keywords moved
     */
    public function moveKeywordsToStatus(array $keywordIds, string $newStatus): int
    {
        if (empty($keywordIds)) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($keywordIds), '%d'));
        
        $sql = $this->db->prepare(
            "UPDATE {$this->table} 
             SET status = %s, 
                 updated_at = NOW() 
             WHERE id IN ({$placeholders})",
            $newStatus,
            $keywordIds
        );

        $result = $this->db->query($sql);
        return $result !== false ? (int) $result : 0;
    }
}
