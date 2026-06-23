<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Infra;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Contracts\LockInterface;

/**
 * Named mutex backed by an atomic option insert.
 *
 * `add_option()` performs an atomic `INSERT` (the option name is UNIQUE), so it
 * succeeds for exactly one concurrent caller and returns false for the rest —
 * giving us a portable, storage-level lock without relying on a specific MySQL
 * engine. A timeout guards against locks orphaned by a crashed worker.
 */
final class Lock implements LockInterface
{
    private const PREFIX = 'tse_cg_lock_';

    /** @var array<string, bool> Locks held by the current process. */
    private array $held = [];

    public function acquire(string $name, int $timeout = 30): bool
    {
        $option = self::PREFIX . md5($name);
        $now    = time();

        // Fast path: atomic insert wins the lock.
        if (add_option($option, (string) ($now + max(1, $timeout)), '', false)) {
            $this->held[$name] = true;
            return true;
        }

        // Slow path: reclaim the lock if the previous holder's lease expired.
        $expiresAt = (int) get_option($option, '0');
        if ($expiresAt > 0 && $expiresAt < $now) {
            update_option($option, (string) ($now + max(1, $timeout)), false);
            $this->held[$name] = true;
            return true;
        }

        return false;
    }

    public function release(string $name): void
    {
        unset($this->held[$name]);
        delete_option(self::PREFIX . md5($name));
    }

    public function withLock(string $name, callable $callback, int $timeout = 30)
    {
        if (!$this->acquire($name, $timeout)) {
            return null;
        }

        try {
            return $callback();
        } finally {
            $this->release($name);
        }
    }
}
