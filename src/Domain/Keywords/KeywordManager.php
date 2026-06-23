<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Keywords;

defined('ABSPATH') || exit;

use wpdb;

final class KeywordManager
{
    private wpdb $db;
    private string $table;

    public function __construct(?wpdb $db = null)
    {
        global $wpdb;
        $this->db = $db instanceof wpdb ? $db : $wpdb;
        $this->table = $this->db->prefix . TSE_CG_TABLE_KEYWORDS;
        
        // CRITICAL: Force UTF-8 encoding for database connection
        // Only run if headers not sent to avoid conflicts
        if (!headers_sent()) {
            $this->db->query("SET NAMES 'utf8mb4'");
            $this->db->query("SET CHARACTER SET 'utf8mb4'");
            $this->db->query("SET collation_connection = 'utf8mb4_unicode_ci'");
        }
    }

    public function getById(int $id): ?array
    {
        $sql = $this->db->prepare(
            "SELECT * FROM {$this->table} WHERE id = %d",
            $id
        );

        $row = $this->db->get_row($sql, ARRAY_A);
        return is_array($row) ? $row : null;
    }

    public function updateStatus(int $id, string $status): bool
    {
        return (bool) $this->db->update(
            $this->table,
            [
                'status' => $status,
                'updated_at' => current_time('mysql'),
            ],
            ['id' => $id],
            ['%s', '%s'],
            ['%d']
        );
    }

    public function delete(int $id): bool
    {
        return (bool) $this->db->delete(
            $this->table,
            ['id' => $id],
            ['%d']
        );
    }

    /**
     * Bulk import keywords.
     *
     * @param array<int, string> $keywords
     * @return array{inserted:int, skipped:int, duplicates:int}
     */
    public function importKeywords(array $keywords, int $categoryId): array
    {
        $keywords = array_filter(array_map('trim', $keywords));
        if ($keywords === []) {
            return ['inserted' => 0, 'skipped' => 0, 'duplicates' => 0];
        }

        $now = current_time('mysql');

        $normalized = [];
        foreach ($keywords as $kw) {
            $norm = mb_strtolower($kw);
            $normalized[$norm] = $kw;
        }

        $existing = $this->fetchExistingNorms(array_keys($normalized));

        $values = [];
        $placeholders = [];

        $duplicates = 0;
        foreach ($normalized as $norm => $text) {
            if (isset($existing[$norm])) {
                $duplicates++;
                continue;
            }

            $values[] = $text;
            $values[] = $norm;
            $values[] = $categoryId;
            $values[] = 'new';
            $values[] = $now;
            $values[] = $now;

            $placeholders[] = "(%s, %s, %d, %s, %s, %s)";
        }

        if ($placeholders === []) {
            return ['inserted' => 0, 'skipped' => 0, 'duplicates' => $duplicates];
        }

        $sql = "
            INSERT IGNORE INTO {$this->table}
            (keyword_text, keyword_norm, category_hint_id, status, created_at, updated_at)
            VALUES " . implode(',', $placeholders);

        $this->db->query($this->db->prepare($sql, $values));

        $inserted = $this->db->rows_affected;

        return [
            'inserted' => $inserted,
            'skipped' => count($keywords) - $inserted,
            'duplicates' => $duplicates,
        ];
    }

    /**
     * @param array<int, string> $norms
     * @return array<string, true>
     */
    private function fetchExistingNorms(array $norms): array
    {
        if ($norms === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($norms), '%s'));
        $sql = $this->db->prepare(
            "SELECT keyword_norm FROM {$this->table} WHERE keyword_norm IN ($placeholders)",
            $norms
        );

        $rows = $this->db->get_col($sql);
        $result = [];

        foreach ($rows as $norm) {
            $result[(string) $norm] = true;
        }

        return $result;
    }
}
