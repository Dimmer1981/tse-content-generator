<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Stats;

defined('ABSPATH') || exit;

use wpdb;

final class StatsService
{
    private wpdb $db;
    private string $tasksTable;

    public function __construct(?wpdb $db = null)
    {
        global $wpdb;
        $this->db = $db instanceof wpdb ? $db : $wpdb;
        $this->tasksTable = $this->db->prefix . TSE_CG_TABLE_TASKS;
    }

    /**
     * @return array{total:int, planned:int, in_progress:int, completed:int, failed:int}
     */
    public function getTaskCounts(): array
    {
        // This query doesn't need prepare as it has no user input
        $rows = $this->db->get_results(
            "SELECT status, COUNT(*) AS cnt FROM {$this->tasksTable} GROUP BY status",
            ARRAY_A
        );

        $map = [];
        if (is_array($rows)) {
            foreach ($rows as $r) {
                $s = isset($r['status']) ? (string) $r['status'] : '';
                $c = isset($r['cnt']) ? (int) $r['cnt'] : 0;
                if ($s !== '') {
                    $map[$s] = $c;
                }
            }
        }

        $total = 0;
        foreach ($map as $c) {
            $total += (int) $c;
        }

        $planned = (int) ($map['planned'] ?? 0);

        $completed = (int) ($map['completed'] ?? 0);
        $failed = (int) ($map['failed'] ?? 0);

        $inProgress = 0;
        $inProgress += (int) ($map['in_progress'] ?? 0); // Add actual in_progress status
        $inProgress += (int) ($map['planning'] ?? 0);
        $inProgress += (int) ($map['chunking'] ?? 0);
        $inProgress += (int) ($map['assemble'] ?? 0);
        $inProgress += (int) ($map['image'] ?? 0);
        $inProgress += (int) ($map['similarity'] ?? 0);
        $inProgress += (int) ($map['finished'] ?? 0);

        return [
            'total' => $total,
            'planned' => $planned,
            'in_progress' => $inProgress,
            'completed' => $completed,
            'failed' => $failed,
        ];
    }

    /**
     * Per-step task counts for Dashboard filter tabs.
     *
     * @return array<string,int>
     */
    public function getTaskCountsByStep(): array
    {
        $rows = $this->db->get_results(
            "SELECT status, COUNT(*) AS cnt FROM {$this->tasksTable} GROUP BY status",
            ARRAY_A
        );

        $map = [];
        if (is_array($rows)) {
            foreach ($rows as $r) {
                $s = isset($r['status']) ? (string) $r['status'] : '';
                $c = isset($r['cnt']) ? (int) $r['cnt'] : 0;
                if ($s !== '') {
                    $map[$s] = $c;
                }
            }
        }

        return [
            'all' => array_sum($map),
            'planning' => (int) ($map['planning'] ?? 0) + (int) ($map['chunking'] ?? 0),
            'content' => (int) ($map['assemble'] ?? 0) + (int) ($map['similarity'] ?? 0),
            'image' => (int) ($map['image'] ?? 0),
            'done' => (int) ($map['finished'] ?? 0) + (int) ($map['completed'] ?? 0),
            'failed' => (int) ($map['failed'] ?? 0),
        ];
    }

    /**
     * @return array<int, array{date:string, completed:int, failed:int}>
     */
    public function getDailyCompletionSeries(int $days = 14): array
    {
        $days = max(1, min(90, $days));
        $since = gmdate('Y-m-d H:i:s', time() - ($days * DAY_IN_SECONDS));

        $sql = $this->db->prepare(
            "SELECT DATE(finished_at) AS d,
                    SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed,
                    SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed
             FROM {$this->tasksTable}
             WHERE finished_at IS NOT NULL
               AND finished_at >= %s
             GROUP BY DATE(finished_at)
             ORDER BY d ASC",
            $since
        );

        $rows = $this->db->get_results($sql, ARRAY_A);
        $out = [];

        if (is_array($rows)) {
            foreach ($rows as $r) {
                $out[] = [
                    'date' => (string) ($r['d'] ?? ''),
                    'completed' => (int) ($r['completed'] ?? 0),
                    'failed' => (int) ($r['failed'] ?? 0),
                ];
            }
        }

        return $out;
    }
}
