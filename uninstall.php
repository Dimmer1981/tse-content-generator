<?php

declare(strict_types=1);

/**
 * Uninstall routine for TSE Content Generator.
 *
 * Runs only when the plugin is deleted from the WordPress admin. Removes all
 * data the plugin created: custom tables, options and scheduled actions. This
 * is intentionally destructive and irreversible by design — deactivation does
 * not trigger it.
 */

// Guard: only execute in the genuine uninstall context.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

// 1. Drop custom tables.
$tables = [
    'tse_tasks',
    'tse_keywords',
    'tse_logs',
    'tse_topics',
    'tse_auto_keywords',
    'tse_auto_batches',
    'tse_serp_cache',
];

foreach ($tables as $table) {
    $name = $wpdb->prefix . $table;
    // Table names cannot be parameterised; they are hard-coded constants above.
    $wpdb->query("DROP TABLE IF EXISTS `{$name}`"); // phpcs:ignore WordPress.DB
}

// 2. Delete every option this plugin created (all are prefixed `tse_`).
$wpdb->query(
    $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
        $wpdb->esc_like('tse_') . '%'
    )
);

// 3. Delete leftover transients (and their timeouts) created by the plugin.
foreach (['_transient_tse_', '_transient_timeout_tse_'] as $transientPrefix) {
    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like($transientPrefix) . '%'
        )
    );
}

// 4. Clear any scheduled Action Scheduler / cron hooks owned by the plugin.
if (function_exists('as_unschedule_all_actions')) {
    as_unschedule_all_actions('', [], 'tse-content-generator');
}

wp_cache_flush();
