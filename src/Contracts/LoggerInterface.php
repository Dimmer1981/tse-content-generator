<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Contracts;

defined('ABSPATH') || exit;

/**
 * Structured, component-aware logger contract.
 *
 * Implementations persist a level, an originating component, a machine-readable
 * event type and an optional context payload, correlating entries to a task,
 * keyword or post when available.
 */
interface LoggerInterface
{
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
    ): void;

    /**
     * @param array<string, mixed> $context
     */
    public function debug(string $component, string $eventType, string $message, array $context = [], ?string $taskUuid = null): void;

    /**
     * @param array<string, mixed> $context
     */
    public function info(string $component, string $eventType, string $message, array $context = [], ?string $taskUuid = null): void;

    /**
     * @param array<string, mixed> $context
     */
    public function warning(string $component, string $eventType, string $message, array $context = [], ?string $taskUuid = null): void;

    /**
     * @param array<string, mixed> $context
     */
    public function error(string $component, string $eventType, string $message, array $context = [], ?string $taskUuid = null): void;
}
