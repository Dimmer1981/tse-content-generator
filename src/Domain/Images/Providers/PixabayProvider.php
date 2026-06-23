<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Images\Providers;

// Note: No ABSPATH check - loaded via require_once from ProviderManager

use TSE\ContentGenerator\Domain\Images\KeywordTranslator;
use TSE\ContentGenerator\Domain\Services\MediaProcessor;
use TSE\ContentGenerator\Infra\Logger;

/**
 * Stock photo provider using Pixabay API.
 *
 * Free tier: 100 requests/minute. No attribution required.
 * Used as last-resort fallback (priority 11) when all AI generators fail.
 *
 * @see https://pixabay.com/api/docs/
 */
final class PixabayProvider implements ImageProviderInterface
{
    private const API_URL = 'https://pixabay.com/api/';

    private MediaProcessor $media;
    private Logger $logger;
    private string $apiKey;

    public function __construct(?Logger $logger = null)
    {
        $this->media = new MediaProcessor();
        $this->logger = $logger ?? new Logger();
        $this->apiKey = trim((string) get_option('tse_pixabay_api_key', ''));
    }

    public function generate(string $prompt): array|\WP_Error
    {
        if (empty($this->apiKey)) {
            return new \WP_Error('no_api_key', 'Pixabay API key not configured');
        }

        $searchQuery = KeywordTranslator::extractSearchTerms($prompt);

        $this->logger->info('pixabay_image', 'SEARCH_START', 'Searching Pixabay for stock photo', [
            'search_query'  => $searchQuery,
            'prompt_length' => strlen($prompt),
        ]);

        $url = add_query_arg([
            'key'        => $this->apiKey,
            'q'          => $searchQuery,
            'image_type' => 'photo',
            'per_page'   => 5,
            'min_width'  => 1000,
        ], self::API_URL);

        $response = wp_remote_get($url, [
            'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
            $this->logger->error('pixabay_image', 'REQUEST_FAILED', 'Pixabay API request failed', [
                'error' => $response->get_error_message(),
            ]);
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($code === 401 || $code === 403) {
            return new \WP_Error('auth_failed', 'Pixabay authentication failed (HTTP ' . $code . ')');
        }

        if ($code === 429) {
            return new \WP_Error('rate_limited', 'Pixabay rate limit exceeded (100 req/min)', ['http_code' => 429]);
        }

        if ($code < 200 || $code >= 300) {
            return new \WP_Error('pixabay_api_error', 'Pixabay API error (HTTP ' . $code . ')');
        }

        $hits = $data['hits'] ?? [];
        if (empty($hits)) {
            $this->logger->warning('pixabay_image', 'NO_RESULTS', 'No photos found on Pixabay', [
                'search_query' => $searchQuery,
            ]);
            return new \WP_Error('no_results', 'No photos found on Pixabay for: ' . $searchQuery);
        }

        // Pick the first landscape-oriented photo, or first available
        $imageUrl = null;
        foreach ($hits as $hit) {
            if (($hit['imageWidth'] ?? 0) >= ($hit['imageHeight'] ?? 0)) {
                $imageUrl = $hit['largeImageURL'] ?? null;
                break;
            }
        }
        if ($imageUrl === null) {
            $imageUrl = $hits[0]['largeImageURL'] ?? null;
        }

        if (empty($imageUrl)) {
            return new \WP_Error('no_image_url', 'Could not extract image URL from Pixabay response');
        }

        $result = $this->media->processGeneratedImage($imageUrl, $searchQuery);

        if (!$result['success']) {
            $this->logger->error('pixabay_image', 'UPLOAD_FAILED', 'Pixabay image upload failed', [
                'error' => $result['error'] ?? 'Unknown error',
            ]);
            return new \WP_Error('upload_failed', $result['error'] ?? 'Image upload failed');
        }

        $this->logger->info('pixabay_image', 'SEARCH_SUCCESS', 'Pixabay stock photo downloaded', [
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
        return 'pixabay';
    }

    public function getPriority(): int
    {
        return 11;
    }
}
