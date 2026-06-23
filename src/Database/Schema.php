<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Database;

defined('ABSPATH') || exit;

final class Schema
{
    /**
     * @return array<int, string>
     */
    public static function getSqlStatements(): array
    {
        global $wpdb;

        $charsetCollate = $wpdb->get_charset_collate();

        $tasksTable = $wpdb->prefix . TSE_CG_TABLE_TASKS;
        $keywordsTable = $wpdb->prefix . TSE_CG_TABLE_KEYWORDS;
        $logsTable = $wpdb->prefix . TSE_CG_TABLE_LOGS;

        // Phase 8 / Step 8.1
        $topicsTable = $wpdb->prefix . TSE_CG_TABLE_TOPICS;

        $sqlTasks = "CREATE TABLE {$tasksTable} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

  task_uuid CHAR(36) NOT NULL,
  task_group VARCHAR(64) NOT NULL DEFAULT 'default',

  keyword_id BIGINT UNSIGNED NULL,
  keyword_text VARCHAR(512) NULL,
  keyword_norm VARCHAR(512) COLLATE utf8mb4_unicode_ci NULL,

  language_code VARCHAR(12) NOT NULL DEFAULT 'ru',

  status VARCHAR(64) NOT NULL,
  status_reason TEXT NULL,

  step_current VARCHAR(64) NULL,
  step_last_completed VARCHAR(64) NULL,

  retry_count INT UNSIGNED NOT NULL DEFAULT 0,
  failure_code VARCHAR(64) NULL,

  category_id BIGINT UNSIGNED NULL,
  post_id BIGINT UNSIGNED NULL,
  publish_target_status VARCHAR(20) NOT NULL DEFAULT 'draft',
  scheduled_publish_at DATETIME NULL,

  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  locked_at DATETIME NULL,
  started_at DATETIME NULL,
  finished_at DATETIME NULL,

  planner_context_json LONGTEXT NULL,

  step1_response_json LONGTEXT NULL,
  step2_chunks_json LONGTEXT NULL,

  outline_json LONGTEXT NULL,
  meta_title VARCHAR(255) NULL,
  meta_description TEXT NULL,

  content_html LONGTEXT NULL,
  content_plaintext LONGTEXT NULL,

  ai_quality_score INT UNSIGNED NULL,

  lsi_terms_json LONGTEXT NULL,
  lsi_used_json LONGTEXT NULL,
  lsi_skipped_json LONGTEXT NULL,

  tone VARCHAR(64) NOT NULL DEFAULT 'professional',

  task_fingerprint VARCHAR(64) NULL,

  internal_links_json LONGTEXT NULL,

  image_prompt TEXT NULL,
  image_agent_id VARCHAR(128) NULL,
  image_attachment_id BIGINT UNSIGNED NULL,

  internal_similarity_score DECIMAL(5,4) NULL,
  internal_similarity_matches LONGTEXT NULL,
  similarity_threshold DECIMAL(5,4) NOT NULL DEFAULT 0.8500,

  is_human_edited TINYINT(1) NOT NULL DEFAULT 0,

  PRIMARY KEY  (id),

  UNIQUE KEY uq_task_uuid  (task_uuid),

  KEY idx_status  (status),
  KEY idx_category_id  (category_id),
  KEY idx_post_id  (post_id),

  KEY idx_keyword_id  (keyword_id),
  KEY idx_task_fingerprint  (task_fingerprint),
  KEY idx_created_at  (created_at),
  KEY idx_updated_at  (updated_at)

) ENGINE=InnoDB {$charsetCollate};";

        $sqlKeywords = "CREATE TABLE {$keywordsTable} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

  keyword_text VARCHAR(512) NOT NULL,
  keyword_norm VARCHAR(512) COLLATE utf8mb4_unicode_ci NULL,

  status VARCHAR(32) NOT NULL DEFAULT 'new',

  category_hint_id BIGINT UNSIGNED NULL,

  linked_post_id BIGINT UNSIGNED NULL,

  attempts_failed_duplicate INT UNSIGNED NOT NULL DEFAULT 0,
  last_failed_reason TEXT NULL,
  last_task_uuid CHAR(36) NULL,

  locked_by_task_uuid CHAR(36) NULL,
  locked_at DATETIME NULL,

  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  used_at DATETIME NULL,

  PRIMARY KEY  (id),

  UNIQUE KEY uq_keyword_norm  (keyword_norm),

  KEY idx_status  (status),
  KEY idx_linked_post_id  (linked_post_id),
  KEY idx_last_task_uuid  (last_task_uuid),
  KEY idx_locked_by_task_uuid  (locked_by_task_uuid),
  KEY idx_created_at  (created_at)

) ENGINE=InnoDB {$charsetCollate};";

        $sqlLogs = "CREATE TABLE {$logsTable} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,

  log_time DATETIME NOT NULL,

  level VARCHAR(16) NOT NULL,
  component VARCHAR(64) NOT NULL,
  event_type VARCHAR(64) NOT NULL,

  message TEXT NOT NULL,
  context_json LONGTEXT NULL,

  task_uuid CHAR(36) NULL,
  keyword_id BIGINT UNSIGNED NULL,
  post_id BIGINT UNSIGNED NULL,

  PRIMARY KEY  (id),

  KEY idx_created_at  (created_at),
  KEY idx_log_time  (log_time),
  KEY idx_level  (level),
  KEY idx_component  (component),
  KEY idx_task_uuid  (task_uuid),
  KEY idx_event_type  (event_type),
  KEY idx_keyword_id  (keyword_id),
  KEY idx_post_id  (post_id)

) ENGINE=InnoDB {$charsetCollate};";

        // Phase 8 / Step 8.1 — Orchestrator Infrastructure
        // IMPORTANT: keep double space in PRIMARY KEY  (id) to avoid dbDelta churn.
        $sqlTopics = "CREATE TABLE {$topicsTable} (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  keyword VARCHAR(255) NOT NULL,
  category_id INT(11) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  last_used_at DATETIME NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_keyword (keyword),
  KEY status (status),
  KEY status_cat (status, category_id)
) ENGINE=InnoDB {$charsetCollate};";

        $autoKeywordsTable = $wpdb->prefix . TSE_CG_TABLE_AUTO_KEYWORDS;
        $autoBatchesTable = $wpdb->prefix . TSE_CG_TABLE_AUTO_BATCHES;
        $serpCacheTable = $wpdb->prefix . TSE_CG_TABLE_SERP_CACHE;

        $sqlAutoKeywords = "CREATE TABLE {$autoKeywordsTable} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

  keyword_text VARCHAR(255) NOT NULL,
  keyword_norm VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  category_id BIGINT UNSIGNED NULL,

  search_volume INT NULL,
  allintitle_count INT NULL,
  kgr_score DECIMAL(5,3) NULL,
  word_count TINYINT NOT NULL DEFAULT 0,
  difficulty_score TINYINT NOT NULL DEFAULT 50,
  roi_score DECIMAL(8,2) NULL,

  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  source_type VARCHAR(20) NOT NULL DEFAULT 'category',
  seed_keyword VARCHAR(255) NULL,
  suggest_source VARCHAR(10) NULL,
  batch_id VARCHAR(36) NULL,

  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,

  PRIMARY KEY  (id),

  UNIQUE KEY idx_keyword_norm (keyword_norm),
  KEY idx_category (category_id),
  KEY idx_status (status),
  KEY idx_roi (roi_score),
  KEY idx_batch (batch_id)

) ENGINE=InnoDB {$charsetCollate};";

        $sqlAutoBatches = "CREATE TABLE {$autoBatchesTable} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

  batch_uuid VARCHAR(36) NOT NULL,
  trigger_type VARCHAR(20) NOT NULL DEFAULT 'manual',

  total_generated INT NOT NULL DEFAULT 0,
  total_approved INT NOT NULL DEFAULT 0,
  total_duplicates INT NOT NULL DEFAULT 0,

  categories_processed TEXT NULL,
  seed_keywords TEXT NULL,

  started_at DATETIME NOT NULL,
  finished_at DATETIME NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'running',
  error_message TEXT NULL,

  PRIMARY KEY  (id),

  UNIQUE KEY uq_batch_uuid (batch_uuid),
  KEY idx_status (status),
  KEY idx_started_at (started_at)

) ENGINE=InnoDB {$charsetCollate};";

        $sqlSerpCache = "CREATE TABLE {$serpCacheTable} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

  keyword_norm VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  allintitle_count INT NOT NULL,
  cached_at DATETIME NOT NULL,

  PRIMARY KEY  (id),

  UNIQUE KEY uq_keyword_norm (keyword_norm),
  KEY idx_cached (cached_at)

) ENGINE=InnoDB {$charsetCollate};";

        return [$sqlTasks, $sqlKeywords, $sqlLogs, $sqlTopics, $sqlAutoKeywords, $sqlAutoBatches, $sqlSerpCache];
    }
}
