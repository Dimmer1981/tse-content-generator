<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Keywords;

defined('ABSPATH') || exit;

use wpdb;

final class KeywordService
{
    public const OPTION_QUARANTINE_THRESHOLD = 'tse_cg_quarantine_threshold';

    private wpdb $db;
    private string $table;

    public function __construct(?wpdb $db = null)
    {
        global $wpdb;
        $this->db = $db instanceof wpdb ? $db : $wpdb;
        $this->table = $this->db->prefix . TSE_CG_TABLE_KEYWORDS;
    }

    public function applyQuarantineLogic(): int
    {
        $threshold = (int) get_option(self::OPTION_QUARANTINE_THRESHOLD, 3);

        $sql = $this->db->prepare(
            "UPDATE {$this->table}
             SET status = 'quarantined', updated_at = %s
             WHERE attempts_failed_duplicate >= %d
               AND status != 'quarantined'",
            current_time('mysql'),
            $threshold
        );

        $this->db->query($sql);
        return $this->db->rows_affected;
    }

    public function cleanupUsedKeywords(): int
    {
        // This query doesn't need prepare as it has no user input
        $sql = "DELETE FROM {$this->table} WHERE linked_post_id IS NOT NULL";
        $this->db->query($sql);
        return $this->db->rows_affected;
    }

    public function cleanupOldKeywords(int $days): int
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * DAY_IN_SECONDS));

        $sql = $this->db->prepare(
            "DELETE FROM {$this->table}
             WHERE created_at < %s",
            $cutoff
        );

        $this->db->query($sql);
        return $this->db->rows_affected;
    }
}
