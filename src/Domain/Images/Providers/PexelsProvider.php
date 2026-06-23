<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Images\Providers;

// Note: No ABSPATH check - loaded via require_once from ProviderManager

use TSE\ContentGenerator\Domain\Images\KeywordTranslator;
use TSE\ContentGenerator\Domain\Services\MediaProcessor;
use TSE\ContentGenerator\Infra\Logger;

/**
 * Stock photo provider using Pexels API.
 *
 * Free tier: 200 requests/hour. No attribution required.
 * Used as last-resort fallback (priority 10) when all AI generators fail.
 *
 * @see https://www.pexels.com/api/documentation/
 */
final class PexelsProvider implements ImageProviderInterface
{
    private const API_URL = 'https://api.pexels.com/v1/search';

    private MediaProcessor $media;
    private Logger $logger;
    private string $apiKey;

    public function __construct(?Logger $logger = null)
    {
        $this->media = new MediaProcessor();
        $this->logger = $logger ?? new Logger();
        $this->apiKey = trim((string) get_option('tse_pexels_api_key', ''));
    }

    public function generate(string $prompt): array|\WP_Error
    {
        if (empty($this->apiKey)) {
            return new \WP_Error('no_api_key', 'Pexels API key not configured');
        }

        $searchQuery = KeywordTranslator::extractSearchTerms($prompt);

        $this->logger->info('pexels_image', 'SEARCH_START', 'Searching Pexels for stock photo', [
            'search_query'  => $searchQuery,
            'prompt_length' => strlen($prompt),
        ]);

        $url = add_query_arg([
            'query'    => $searchQuery,
            'per_page' => 5,
            'size'     => 'large',
        ], self::API_URL);

        $response = wp_remote_get($url, [
            'timeout' => 30,
            'headers' => [
                'Authorization' => $this->apiKey,
            ],
        ]);

        if (is_wp_error($response)) {
            $this->logger->error('pexels_image', 'REQUEST_FAILED', 'Pexels API request failed', [
                'error' => $response->get_error_message(),
            ]);
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($code === 401 || $code === 403) {
            return new \WP_Error('auth_failed', 'Pexels authentication failed (HTTP ' . $code . ')');
        }

        if ($code === 429) {
            return new \WP_Error('rate_limited', 'Pexels rate limit exceeded (200 req/hr)', ['http_code' => 429]);
        }

        if ($code < 200 || $code >= 300) {
            return new \WP_Error('pexels_api_error', 'Pexels API error (HTTP ' . $code . ')');
        }

        $photos = $data['photos'] ?? [];
        if (empty($photos)) {
            $this->logger->warning('pexels_image', 'NO_RESULTS', 'No photos found on Pexels', [
                'search_query' => $searchQuery,
            ]);
            return new \WP_Error('no_results', 'No photos found on Pexels for: ' . $searchQuery);
        }

        // Pick the first landscape-oriented photo, or first available
        $imageUrl = null;
        foreach ($photos as $photo) {
            if (($photo['width'] ?? 0) >= ($photo['height'] ?? 0)) {
                $imageUrl = $photo['src']['large'] ?? $photo['src']['original'] ?? null;
                break;
            }
        }
        if ($imageUrl === null) {
            $imageUrl = $photos[0]['src']['large'] ?? $photos[0]['src']['original'] ?? null;
        }

        if (empty($imageUrl)) {
            return new \WP_Error('no_image_url', 'Could not extract image URL from Pexels response');
        }

        $result = $this->media->processGeneratedImage($imageUrl, $searchQuery);

        if (!$result['success']) {
            $this->logger->error('pexels_image', 'UPLOAD_FAILED', 'Pexels image upload failed', [
                'error' => $result['error'] ?? 'Unknown error',
            ]);
            return new \WP_Error('upload_failed', $result['error'] ?? 'Image upload failed');
        }

        $this->logger->info('pexels_image', 'SEARCH_SUCCESS', 'Pexels stock photo downloaded', [
            'attachment_id' => $result['attachment_id'],
            'search_query'  => $searchQuery,
        ]);

        return [
            'attachment_id' => $result['attachment_id'],
            'url'           => $result['image_url'] ?? $imageUrl,
            'prompt'        => $prompt,
        ];
    }

    public function isConfigured(): bool
    {
        return !empty($this->apiKey);
    }

    public function getName(): string
    {
        return 'pexels';
    }

    public function getPriority(): int
    {
        return 10;
    }
}
