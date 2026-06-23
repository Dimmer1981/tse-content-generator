<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Tasks;

defined('ABSPATH') || exit;

final class TaskStatus
{
    // ЭТАЛОННЫЕ 6 ШАГОВ FSM
    public const PLANNING     = 'planning';
    public const CHUNKING    = 'chunking';
    public const ASSEMBLE    = 'assemble';
    public const IMAGE       = 'image';
    public const SIMILARITY  = 'similarity';
    public const FINISHED    = 'finished';

    // Вспомогательные статусы
    public const FAILED      = 'failed';
    public const PAUSED      = 'paused';

    /**
     * Utility: statuses that indicate terminal completion.
     */
    public static function isTerminal(string $status): bool
    {
        return in_array($status, [
            self::FINISHED,
            self::FAILED,
        ], true);
    }

    /**
     * Utility: statuses that indicate work is in progress.
     */
    public static function isWorking(string $status): bool
    {
        return in_array($status, [
            self::PLANNING,
            self::CHUNKING,
            self::ASSEMBLE,
            self::IMAGE,
            self::SIMILARITY,
        ], true);
    }

    /**
     * Allowed state transitions - линейная цепочка 6 шагов.
     *
     * @return array<string, array<string>>
     */
    public static function allowedTransitions(): array
    {
        return [
            self::PLANNING    => [self::CHUNKING, self::FAILED],
            self::CHUNKING   => [self::ASSEMBLE, self::FAILED],
            self::ASSEMBLE   => [self::IMAGE, self::FAILED],
            self::IMAGE       => [self::SIMILARITY, self::FAILED],
            self::SIMILARITY => [self::FINISHED, self::FAILED],
            self::FINISHED   => [],
            self::FAILED     => [self::PLANNING],
            self::PAUSED     => [self::PLANNING],
        ];
    }
}
