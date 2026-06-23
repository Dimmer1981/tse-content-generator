<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Features\AutoKeywords;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Infra\Logger;

/**
 * Google + Yandex Suggest API client with transient caching.
 */
final class SuggestApiClient
{
    private const CACHE_TTL = 86400; // 24 hours
    private const REQUEST_TIMEOUT = 5;

    private Logger $logger;

    public function __construct(?Logger $logger = null)
    {
        $this->logger = $logger ?? new Logger();
    }

    /**
     * Get search suggestions for a query.
     *
     * @param string $query The search query
     * @param string $source 'google' or 'yandex'
     * @return array<int, string> List of suggestions
     */
    public function getSuggestions(string $query, string $source = 'google'): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $cacheKey = 'tse_suggest_' . md5($source . $query);
        $cached = get_transient($cacheKey);
        if ($cached !== false && is_array($cached)) {
            return $cached;
        }

        $url = $this->buildUrl($query, $source);
        if ($url === '') {
            return [];
        }

        $response = wp_remote_get($url, [
            'timeout' => self::REQUEST_TIMEOUT,
            'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            'headers' => [
                'Accept' => 'application/json',
                'Accept-Language' => 'ru-RU,ru;q=0.9',
            ],
        ]);

        if (is_wp_error($response)) {
            $this->logger->warning('auto_keywords', 'SUGGEST_API_ERROR', 'Suggest API request failed', [
                'source' => $source,
                'query' => $query,
                'error' => $response->get_error_message(),
            ]);
            return [];
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            $this->logger->warning('auto_keywords', 'SUGGEST_API_HTTP_ERROR', 'Suggest API HTTP error', [
                'source' => $source,
                'query' => $query,
                'http_code' => $code,
            ]);
            return [];
        }

        $body = wp_remote_retrieve_body($response);
        $suggestions = $this->parseResponse($body, $source);

        if (!empty($suggestions)) {
            set_transient($cacheKey, $suggestions, self::CACHE_TTL);
        }

        return $suggestions;
    }

    private function buildUrl(string $query, string $source): string
    {
        if ($source === 'yandex') {
            return 'https://suggest.yandex.ru/suggest-ya.cgi?v=4&part=' . urlencode($query) . '&uil=ru&n=10';
        }

        // Google Suggest
        return 'https://suggestqueries.google.com/complete/search?client=firefox&hl=ru&gl=RU&q=' . urlencode($query);
    }

    /**
     * @return array<int, string>
     */
    private function parseResponse(string $body, string $source): array
    {
        $data = json_decode($body, true);
        if (!is_array($data)) {
            return [];
        }

        if ($source === 'yandex') {
            // Yandex returns [query, [suggestions], ...]
            return isset($data[1]) && is_array($data[1])
                ? array_values(array_filter(array_map('strval', $data[1])))
                : [];
        }

        // Google returns [query, [suggestions]]
        return isset($data[1]) && is_array($data[1])
            ? array_values(array_filter(array_map('strval', $data[1])))
            : [];
    }
}
