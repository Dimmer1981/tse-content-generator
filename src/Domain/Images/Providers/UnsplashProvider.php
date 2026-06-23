<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Images\Providers;

// Note: No ABSPATH check - loaded via require_once from ProviderManager

use TSE\ContentGenerator\Domain\Images\KeywordTranslator;
use TSE\ContentGenerator\Domain\Services\MediaProcessor;
use TSE\ContentGenerator\Infra\Logger;

/**
 * Stock photo provider using Unsplash API.
 *
 * Free demo tier: 50 requests/hour. Attribution required (link to photographer).
 * Used as last-resort fallback (priority 12) when all AI generators fail.
 *
 * @see https://unsplash.com/documentation
 */
final class UnsplashProvider implements ImageProviderInterface
{
    private const API_URL = 'https://api.unsplash.com/search/photos';

    private MediaProcessor $media;
    private Logger $logger;
    private string $accessKey;

    public function __construct(?Logger $logger = null)
    {
        $this->media = new MediaProcessor();
        $this->logger = $logger ?? new Logger();
        $this->accessKey = trim((string) get_option('tse_unsplash_access_key', ''));
    }

    public function generate(string $prompt): array|\WP_Error
    {
        if (empty($this->accessKey)) {
            return new \WP_Error('no_api_key', 'Unsplash access key not configured');
        }

        $searchQuery = KeywordTranslator::extractSearchTerms($prompt);

        $this->logger->info('unsplash_image', 'SEARCH_START', 'Searching Unsplash for stock photo', [
            'search_query'  => $searchQuery,
            'prompt_length' => strlen($prompt),
        ]);

        $url = add_query_arg([
            'query'       => $searchQuery,
            'per_page'    => 5,
            'orientation' => 'landscape',
        ], self::API_URL);

        $response = wp_remote_get($url, [
            'timeout' => 30,
            'headers' => [
                'Authorization' => 'Client-ID ' . $this->accessKey,
            ],
        ]);

        if (is_wp_error($response)) {
            $this->logger->error('unsplash_image', 'REQUEST_FAILED', 'Unsplash API request failed', [
                'error' => $response->get_error_message(),
            ]);
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($code === 401 || $code === 403) {
            return new \WP_Error('auth_failed', 'Unsplash authentication failed (HTTP ' . $code . ')');
        }

        if ($code === 429) {
            return new \WP_Error('rate_limited', 'Unsplash rate limit exceeded (50 req/hr)', ['http_code' => 429]);
        }

        if ($code < 200 || $code >= 300) {
            return new \WP_Error('unsplash_api_error', 'Unsplash API error (HTTP ' . $code . ')');
        }

        $results = $data['results'] ?? [];
        if (empty($results)) {
            $this->logger->warning('unsplash_image', 'NO_RESULTS', 'No photos found on Unsplash', [
                'search_query' => $searchQuery,
            ]);
            return new \WP_Error('no_results', 'No photos found on Unsplash for: ' . $searchQuery);
        }

        $photo = $results[0];
        $imageUrl = $photo['urls']['regular'] ?? $photo['urls']['full'] ?? null;

        if (empty($imageUrl)) {
            return new \WP_Error('no_image_url', 'Could not extract image URL from Unsplash response');
        }

        // Build attribution for Unsplash (required by license)
        $photographerName = $photo['user']['name'] ?? 'Unknown';
        $photographerUrl = $photo['user']['links']['html'] ?? '';
        $attribution = sprintf('Photo by %s on Unsplash', $photographerName);

        $seoMetadata = [
            'caption'     => $attribution,
            'description' => $photographerUrl ? sprintf(
                'Photo by <a href="%s">%s</a> on <a href="https://unsplash.com">Unsplash</a>',
                esc_url($photographerUrl . '?utm_source=tse_content_generator&utm_medium=referral'),
                esc_html($photographerName)
            ) : $attribution,
        ];

        $result = $this->media->processGeneratedImage($imageUrl, $searchQuery, $seoMetadata);

        if (!$result['success']) {
            $this->logger->error('unsplash_image', 'UPLOAD_FAILED', 'Unsplash image upload failed', [
                'error' => $result['error'] ?? 'Unknown error',
            ]);
            return new \WP_Error('upload_failed', $result['error'] ?? 'Image upload failed');
        }

        // Trigger Unsplash download endpoint (required by API guidelines)
        if (!empty($photo['links']['download_location'])) {
            wp_remote_get($photo['links']['download_location'], [
                'timeout'  => 5,
                'blocking' => false,
                'headers'  => [
                    'Authorization' => 'Client-ID ' . $this->accessKey,
                ],
            ]);
        }

        $this->logger->info('unsplash_image', 'SEARCH_SUCCESS', 'Unsplash stock photo downloaded', [
            'attachment_id' => $result['attachment_id'],
            'search_query'  => $searchQuery,
            'photographer'  => $photographerName,
        ]);

        return [
            'attachment_id' => $result['attachment_id'],
            'url'           => $result['image_url'] ?? $imageUrl,
            'prompt'        => $prompt,
        ];
    }

    public function isConfigured(): bool
    {
        return !empty($this->accessKey);
    }

    public function getName(): string
    {
        return 'unsplash';
    }

    public function getPriority(): int
    {
        return 12;
    }
}
