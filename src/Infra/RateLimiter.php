<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Infra;

defined('ABSPATH') || exit;

/**
 * Fixed-window rate limiter for outbound API calls.
 *
 * Each key tracks a counter inside a rolling time window persisted as a
 * transient (so it expires automatically). Used to stay within provider quotas
 * and to cap spend on metered LLM / image endpoints.
 */
final class RateLimiter
{
    private const PREFIX = 'tse_cg_rl_';

    /**
     * Consume one slot for $key. Returns true if the call is allowed.
     *
     * @param string $key    Logical bucket (e.g. "mistral:chat").
     * @param int    $limit  Maximum calls permitted within the window.
     * @param int    $window Window length in seconds.
     */
    public function allow(string $key, int $limit, int $window): bool
    {
        $name    = self::PREFIX . md5($key);
        $current = get_transient($name);

        if ($current === false) {
            set_transient($name, 1, $window);
            return true;
        }

        if ((int) $current >= $limit) {
            return false;
        }

        set_transient($name, (int) $current + 1, $window);
        return true;
    }

    /**
     * Remaining calls allowed for $key in the current window.
     */
    public function remaining(string $key, int $limit): int
    {
        $current = (int) get_transient(self::PREFIX . md5($key));
        return max(0, $limit - $current);
    }

    public function reset(string $key): void
    {
        delete_transient(self::PREFIX . md5($key));
    }
}
