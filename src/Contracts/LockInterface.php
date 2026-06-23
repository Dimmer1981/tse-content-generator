<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Contracts;

defined('ABSPATH') || exit;

/**
 * Mutual-exclusion contract for serialising critical sections across concurrent
 * requests and background workers (e.g. the Action Scheduler pool).
 */
interface LockInterface
{
    /**
     * Attempt to acquire the named lock without blocking.
     *
     * @param string $name    Logical lock name (scoped per site).
     * @param int    $timeout Seconds the holder is allowed to keep the lock
     *                        before it is considered stale and reclaimable.
     *
     * @return bool True if the lock was acquired by the caller.
     */
    public function acquire(string $name, int $timeout = 30): bool;

    /**
     * Release a lock previously acquired by this process.
     */
    public function release(string $name): void;

    /**
     * Run a callback while holding the named lock, releasing it afterwards.
     * Returns null if the lock could not be acquired.
     *
     * @template T
     * @param callable():T $callback
     * @return T|null
     */
    public function withLock(string $name, callable $callback, int $timeout = 30);
}
