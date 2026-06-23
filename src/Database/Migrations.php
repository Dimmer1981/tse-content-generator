<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Database;

defined('ABSPATH') || exit;

final class Migrations
{
    public static function activate(): void
    {
        // Буферизация для предотвращения неожиданного вывода
        ob_start();
        
        try {
            self::createOrUpdateTables();
            self::forceCheckColumns();
            update_option(TSE_CG_OPTION_DB_VERSION, TSE_CG_DB_VERSION, true);
        } catch (Throwable $e) {
            error_log('TSE Migrations Error: ' . $e->getMessage());
        }
        
        ob_end_clean();
    }

    public static function maybeUpgrade(): void
    {
        $current = (string) get_option(TSE_CG_OPTION_DB_VERSION, '');

        if ($current === '') {
            return;
        }

        if (version_compare($current, TSE_CG_DB_VERSION, '>=')) {
            return;
        }

        self::createOrUpdateTables();
        update_option(TSE_CG_OPTION_DB_VERSION, TSE_CG_DB_VERSION, true);
    }

    private static function createOrUpdateTables(): void
    {
        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        $sqlStatements = Schema::getSqlStatements();

        // Буферизация для dbDelta, который может выводить информацию
        ob_start();
        
        foreach ($sqlStatements as $sql) {
            dbDelta($sql);
        }
        
        // Очищаем любой вывод от dbDelta
        ob_end_clean();
    }

    /**
     * Force check and add missing columns (temporary fix for schema sync issues).
     */
    public static function forceCheckColumns(): void
    {
        global $wpdb;

        $logsTable = $wpdb->prefix . TSE_CG_TABLE_LOGS;
        $tasksTable = $wpdb->prefix . TSE_CG_TABLE_TASKS;

        // Буферизация для SQL запросов
        ob_start();

        // Check if created_at column exists in logs
        $columnExists = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT COLUMN_NAME
                 FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = %s
                 AND TABLE_NAME = %s
                 AND COLUMN_NAME = 'created_at'",
                DB_NAME,
                $logsTable
            )
        );

        if (empty($columnExists)) {
            $wpdb->query(
                "ALTER TABLE {$logsTable}
                 ADD COLUMN created_at DATETIME DEFAULT CURRENT_TIMESTAMP AFTER id"
            );
        }

        // Rename chunks_json → step2_chunks_json in tasks table (dbDelta cannot rename columns)
        self::renameTasksColumn($tasksTable, 'chunks_json', 'step2_chunks_json', 'LONGTEXT NULL');

        ob_end_clean();
    }

    /**
     * Safely rename a column in a table, preserving data.
     */
    private static function renameTasksColumn(string $table, string $oldName, string $newName, string $colDef): void
    {
        global $wpdb;

        $hasOld = $wpdb->get_results($wpdb->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = %s",
            DB_NAME, $table, $oldName
        ));

        $hasNew = $wpdb->get_results($wpdb->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = %s",
            DB_NAME, $table, $newName
        ));

        if (!empty($hasOld) && empty($hasNew)) {
            // Old column exists, new doesn't — rename it
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
            $wpdb->query("ALTER TABLE {$table} CHANGE COLUMN `{$oldName}` `{$newName}` {$colDef}");
        } elseif (!empty($hasOld) && !empty($hasNew)) {
            // Both exist (dbDelta added the new one empty) — copy data from old, drop old
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $wpdb->query("UPDATE {$table} SET `{$newName}` = `{$oldName}` WHERE `{$newName}` IS NULL AND `{$oldName}` IS NOT NULL");
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
            $wpdb->query("ALTER TABLE {$table} DROP COLUMN `{$oldName}`");
        }
        // If only new exists — nothing to do
    }
}
