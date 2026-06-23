<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Images;

defined('ABSPATH') || exit;

/**
 * Tracks monthly quota usage for image generation providers.
 */
final class QuotaTracker
{
    /**
     * Monthly limits per provider (null = unlimited).
     * @var array<string, int|null>
     */
    private const LIMITS = [
        'mistral'    => null,
        'cloudflare' => null,
        'puter'      => null,
        'fal'        => null,
        'bytez'      => 250,
        'horde'      => null,
    ];

    /**
     * Check if provider has remaining quota.
     */
    public function hasQuota(string $provider): bool
    {
        $limit = self::LIMITS[$provider] ?? null;

        if ($limit === null) {
            return true;
        }

        $used = $this->getUsed($provider);
        return $used < $limit;
    }

    /**
     * Record a usage event for a provider.
     */
    public function record(string $provider): void
    {
        $key = $this->getTransientKey($provider);
        $used = (int) get_transient($key);
        // 30 days in seconds (DAY_IN_SECONDS = 86400)
        set_transient($key, $used + 1, 30 * 86400);
    }

    /**
     * Get usage statistics for all providers.
     *
     * @return array<string, array{used: int, limit: int|null, remaining: int|null}>
     */
    public function getStats(): array
    {
        $stats = [];

        foreach (self::LIMITS as $provider => $limit) {
            $used = $this->getUsed($provider);
            $stats[$provider] = [
                'used'      => $used,
                'limit'     => $limit,
                'remaining' => $limit !== null ? max(0, $limit - $used) : null,
            ];
        }

        return $stats;
    }

    /**
     * Get current month usage for a provider.
     */
    public function getUsed(string $provider): int
    {
        $key = $this->getTransientKey($provider);
        return (int) get_transient($key);
    }

    /**
     * Reset quota for a provider (admin use).
     */
    public function reset(string $provider): void
    {
        $key = $this->getTransientKey($provider);
        delete_transient($key);
    }

    /**
     * Get transient key for provider quota tracking.
     */
    private function getTransientKey(string $provider): string
    {
        return 'tse_quota_' . $provider . '_' . gmdate('Y-m');
    }
}
