<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Features\AutoKeywords;

defined('ABSPATH') || exit;

use wpdb;

/**
 * Checks for duplicate keywords across all TSE keyword tables.
 */
final class DuplicateChecker
{
    private wpdb $db;

    public function __construct(?wpdb $db = null)
    {
        if ($db instanceof wpdb) {
            $this->db = $db;
        } else {
            global $wpdb;
            $this->db = $wpdb;
        }
    }

    /**
     * Check if a normalized keyword exists in any of the keyword sources.
     *
     * Checks:
     * 1. wp_tse_keywords (main keyword queue)
     * 2. wp_tse_auto_keywords (already auto-generated)
     * 3. wp_tse_tasks where status='finished' (already processed)
     */
    public function exists(string $keywordNorm): bool
    {
        if ($keywordNorm === '') {
            return true; // Treat empty as duplicate
        }

        // 1. Check main keywords table
        $keywordsTable = $this->db->prefix . TSE_CG_TABLE_KEYWORDS;
        $exists = $this->db->get_var($this->db->prepare(
            "SELECT id FROM {$keywordsTable} WHERE keyword_norm = %s LIMIT 1",
            $keywordNorm
        ));
        if ($exists) {
            return true;
        }

        // 2. Check auto-keywords table
        $autoTable = $this->db->prefix . TSE_CG_TABLE_AUTO_KEYWORDS;
        $exists = $this->db->get_var($this->db->prepare(
            "SELECT id FROM {$autoTable} WHERE keyword_norm = %s LIMIT 1",
            $keywordNorm
        ));
        if ($exists) {
            return true;
        }

        // 3. Check finished tasks (already published content)
        $tasksTable = $this->db->prefix . TSE_CG_TABLE_TASKS;
        $exists = $this->db->get_var($this->db->prepare(
            "SELECT id FROM {$tasksTable} WHERE keyword_norm = %s AND status = 'finished' LIMIT 1",
            $keywordNorm
        ));
        if ($exists) {
            return true;
        }

        return false;
    }

    /**
     * Batch check for duplicates.
     *
     * @param array<int, string> $keywordNorms Normalized keywords to check
     * @return array<string, bool> Map of keyword_norm => is_duplicate
     */
    public function batchCheck(array $keywordNorms): array
    {
        if (empty($keywordNorms)) {
            return [];
        }

        $results = [];
        foreach ($keywordNorms as $norm) {
            $results[$norm] = $this->exists($norm);
        }
        return $results;
    }

    /**
     * Check if keyword can be transferred to main keywords table.
     */
    public function canTransfer(string $keywordNorm): bool
    {
        if ($keywordNorm === '') {
            return false;
        }

        $keywordsTable = $this->db->prefix . TSE_CG_TABLE_KEYWORDS;
        $exists = $this->db->get_var($this->db->prepare(
            "SELECT id FROM {$keywordsTable} WHERE keyword_norm = %s LIMIT 1",
            $keywordNorm
        ));

        return !$exists;
    }
}
