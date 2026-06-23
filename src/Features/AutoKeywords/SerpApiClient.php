<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Features\AutoKeywords;

defined('ABSPATH') || exit;

use wpdb;
use TSE\ContentGenerator\Infra\Logger;

/**
 * SERP API client for allintitle count.
 *
 * Fallback chain: primary provider → secondary provider → null (skip SERP).
 * Quota tracked per-provider per-day.
 */
final class SerpApiClient
{
    private const CACHE_DAYS = 30;
    private const REQUEST_TIMEOUT = 10;
    private const SERPER_DAILY_LIMIT = 2500;
    private const SERPAPI_DAILY_LIMIT = 100;

    private wpdb $db;
    private Logger $logger;
    private string $cacheTable;

    public function __construct(?wpdb $db = null, ?Logger $logger = null)
    {
        if ($db instanceof wpdb) {
            $this->db = $db;
        } else {
            global $wpdb;
            $this->db = $wpdb;
        }
        $this->logger = $logger ?? new Logger();
        $this->cacheTable = $this->db->prefix . TSE_CG_TABLE_SERP_CACHE;
    }

    /**
     * Get allintitle count for a keyword.
     *
     * Tries: cache → primary provider → fallback provider → null.
     *
     * @return array{allintitle: int}|null Null if all providers unavailable
     */
    public function getAllintitle(string $keyword): ?array
    {
        $norm = Lemmatizer::normalize($keyword);

        // Check DB cache first
        $cached = $this->getCached($norm);
        if ($cached !== null) {
            return $cached;
        }

        // Build ordered provider list: primary first, then fallback
        $providers = $this->getProviderChain();
        if (empty($providers)) {
            return null;
        }

        $query = 'allintitle:' . $keyword;

        foreach ($providers as $provider) {
            $apiKey = $this->getKeyForProvider($provider);
            if ($apiKey === '') {
                continue;
            }

            if (!$this->hasQuotaRemaining($provider)) {
                $this->logger->info('auto_keywords', 'SERP_QUOTA_SKIP', 'Quota exceeded, trying next', [
                    'provider' => $provider,
                ]);
                continue;
            }

            $count = null;
            if ($provider === 'serper') {
                $count = $this->querySerper($query, $apiKey);
            } elseif ($provider === 'serpapi') {
                $count = $this->querySerpApi($query, $apiKey);
            }

            if ($count !== null) {
                $this->saveCache($norm, $count);
                $this->incrementQuotaUsage($provider);
                return ['allintitle' => $count];
            }

            // HTTP error / timeout — try fallback
            $this->logger->info('auto_keywords', 'SERP_FALLBACK', 'Provider failed, trying next', [
                'failed_provider' => $provider,
            ]);
        }

        // All providers exhausted
        return null;
    }

    /**
     * Build ordered provider chain: selected primary first, then the other if configured.
     *
     * @return array<int, string>
     */
    private function getProviderChain(): array
    {
        $primary = $this->getProvider();
        if ($primary === 'disabled') {
            return [];
        }

        $chain = [$primary];

        // Add the other provider as fallback if it has a key
        $other = $primary === 'serper' ? 'serpapi' : 'serper';
        if ($this->getKeyForProvider($other) !== '') {
            $chain[] = $other;
        }

        return $chain;
    }

    private function querySerper(string $query, string $apiKey): ?int
    {
        $response = wp_remote_post('https://google.serper.dev/search', [
            'timeout' => self::REQUEST_TIMEOUT,
            'headers' => [
                'X-API-KEY' => $apiKey,
                'Content-Type' => 'application/json',
            ],
            'body' => wp_json_encode([
                'q' => $query,
                'gl' => 'ru',
                'hl' => 'ru',
            ]),
        ]);

        if (is_wp_error($response)) {
            $this->logger->warning('auto_keywords', 'SERPER_ERROR', 'Serper API error', [
                'error' => $response->get_error_message(),
            ]);
            return null;
        }

        $code = (int) wp_remote_retrieve_response_code($response);

        // 429 = rate limit — mark quota as exhausted
        if ($code === 429) {
            $this->exhaustQuota('serper');
            $this->logger->warning('auto_keywords', 'SERPER_RATE_LIMIT', 'Serper rate limited (429)');
            return null;
        }

        if ($code < 200 || $code >= 300) {
            $this->logger->warning('auto_keywords', 'SERPER_HTTP_ERROR', 'Serper HTTP error', [
                'http_code' => $code,
            ]);
            return null;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data)) {
            return null;
        }

        return (int) ($data['searchInformation']['totalResults'] ?? 0);
    }

    private function querySerpApi(string $query, string $apiKey): ?int
    {
        $url = add_query_arg([
            'engine' => 'google',
            'q' => $query,
            'gl' => 'ru',
            'hl' => 'ru',
            'api_key' => $apiKey,
        ], 'https://serpapi.com/search');

        $response = wp_remote_get($url, [
            'timeout' => self::REQUEST_TIMEOUT,
        ]);

        if (is_wp_error($response)) {
            $this->logger->warning('auto_keywords', 'SERPAPI_ERROR', 'SerpApi error', [
                'error' => $response->get_error_message(),
            ]);
            return null;
        }

        $code = (int) wp_remote_retrieve_response_code($response);

        // 429 = rate limit — mark quota as exhausted
        if ($code === 429) {
            $this->exhaustQuota('serpapi');
            $this->logger->warning('auto_keywords', 'SERPAPI_RATE_LIMIT', 'SerpApi rate limited (429)');
            return null;
        }

        if ($code < 200 || $code >= 300) {
            $this->logger->warning('auto_keywords', 'SERPAPI_HTTP_ERROR', 'SerpApi HTTP error', [
                'http_code' => $code,
            ]);
            return null;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data)) {
            return null;
        }

        return (int) ($data['search_information']['total_results'] ?? 0);
    }

    /**
     * @return array{allintitle: int}|null
     */
    private function getCached(string $norm): ?array
    {
        $row = $this->db->get_row($this->db->prepare(
            "SELECT allintitle_count FROM {$this->cacheTable}
             WHERE keyword_norm = %s
             AND cached_at > DATE_SUB(NOW(), INTERVAL %d DAY)",
            $norm,
            self::CACHE_DAYS
        ));

        if ($row) {
            return ['allintitle' => (int) $row->allintitle_count];
        }
        return null;
    }

    private function saveCache(string $norm, int $count): void
    {
        $this->db->replace($this->cacheTable, [
            'keyword_norm' => $norm,
            'allintitle_count' => $count,
            'cached_at' => current_time('mysql'),
        ], ['%s', '%d', '%s']);
    }

    private function hasQuotaRemaining(string $provider): bool
    {
        $limit = $provider === 'serper' ? self::SERPER_DAILY_LIMIT : self::SERPAPI_DAILY_LIMIT;
        $used = (int) get_transient($this->quotaKey($provider));
        return $used < $limit;
    }

    private function incrementQuotaUsage(string $provider): void
    {
        $key = $this->quotaKey($provider);
        $used = (int) get_transient($key);
        set_transient($key, $used + 1, DAY_IN_SECONDS);
    }

    /**
     * Force quota to limit (e.g. on 429 response) so we immediately fall back.
     */
    private function exhaustQuota(string $provider): void
    {
        $limit = $provider === 'serper' ? self::SERPER_DAILY_LIMIT : self::SERPAPI_DAILY_LIMIT;
        set_transient($this->quotaKey($provider), $limit, DAY_IN_SECONDS);
    }

    private function quotaKey(string $provider): string
    {
        return 'tse_serp_quota_' . $provider . '_' . gmdate('Y-m-d');
    }

    private function getProvider(): string
    {
        return (string) get_option('tse_cg_serp_provider', 'disabled');
    }

    private function getKeyForProvider(string $provider): string
    {
        $key = '';
        if ($provider === 'serper') {
            $key = trim((string) get_option('tse_cg_serper_api_key', ''));
        } elseif ($provider === 'serpapi') {
            $key = trim((string) get_option('tse_cg_serpapi_api_key', ''));
        }
        // Fallback to legacy single-key option
        if ($key === '') {
            $key = trim((string) get_option('tse_cg_serp_api_key', ''));
        }
        return $key;
    }
}
