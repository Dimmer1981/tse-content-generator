<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Infra;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Contracts\LoggerInterface;

final class Logger implements LoggerInterface
{
    public const LEVEL_DEBUG = 'debug';
    public const LEVEL_INFO = 'info';
    public const LEVEL_WARN = 'warn';
    public const LEVEL_ERROR = 'error';

    private string $tableName;

    public function __construct()
    {
        global $wpdb;
        $this->tableName = $wpdb->prefix . TSE_CG_TABLE_LOGS;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(
        string $level,
        string $component,
        string $eventType,
        string $message,
        array $context = [],
        ?string $taskUuid = null,
        ?int $keywordId = null,
        ?int $postId = null
    ): void {
        global $wpdb;

        $level = strtolower(trim($level));
        if ($level === '') {
            $level = self::LEVEL_INFO;
        }

        $data = [
            'log_time' => current_time('mysql'),
            'level' => substr($level, 0, 16),
            'component' => substr($component, 0, 64),
            'event_type' => substr($eventType, 0, 64),
            'message' => $message,
            'context_json' => empty($context) ? null : wp_json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'task_uuid' => $taskUuid,
            'keyword_id' => $keywordId,
            'post_id' => $postId,
        ];

        $formats = [
            '%s',
            '%s',
            '%s',
            '%s',
            '%s',
            '%s',
            '%s',
            '%d',
            '%d',
        ];

        if ($data['context_json'] === null) {
            $formats[5] = '%s';
        }

        $wpdb->insert($this->tableName, $data, $formats);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function info(string $component, string $eventType, string $message, array $context = [], ?string $taskUuid = null): void
    {
        $this->log(self::LEVEL_INFO, $component, $eventType, $message, $context, $taskUuid);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function debug(string $component, string $eventType, string $message, array $context = [], ?string $taskUuid = null): void
    {
        $this->log(self::LEVEL_DEBUG, $component, $eventType, $message, $context, $taskUuid);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function warn(string $component, string $eventType, string $message, array $context = [], ?string $taskUuid = null): void
    {
        $this->log(self::LEVEL_WARN, $component, $eventType, $message, $context, $taskUuid);
    }

    /**
     * Alias for warn() for compatibility
     * @param array<string, mixed> $context
     */
    public function warning(string $component, string $eventType, string $message, array $context = [], ?string $taskUuid = null): void
    {
        $this->warn($component, $eventType, $message, $context, $taskUuid);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function error(string $component, string $eventType, string $message, array $context = [], ?string $taskUuid = null): void
    {
        $this->log(self::LEVEL_ERROR, $component, $eventType, $message, $context, $taskUuid);
    }
}