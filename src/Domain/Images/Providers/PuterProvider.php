<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Images\Providers;

// Note: No ABSPATH check - loaded via require_once from ProviderManager

use TSE\ContentGenerator\Domain\Services\MediaProcessor;
use TSE\ContentGenerator\Infra\Logger;

/**
 * Image generation provider using Pollinations.ai via CF Worker proxy.
 *
 * Pollinations.ai is free and requires no API key.
 * Uses FLUX model for image generation.
 *
 * Requires a deployed Cloudflare Worker with the /proxy-puter endpoint.
 */
final class PuterProvider implements ImageProviderInterface
{
    private MediaProcessor $media;
    private Logger $logger;
    private string $workerUrl;

    public function __construct(?Logger $logger = null)
    {
        $this->media = new MediaProcessor();
        $this->logger = $logger ?? new Logger();

        // Force fresh read from database (bypass object cache)
        wp_cache_delete('tse_cf_worker_url', 'options');
        wp_cache_delete('alloptions', 'options');

        $this->workerUrl = rtrim(trim((string) get_option('tse_cf_worker_url', '')), '/');

        $this->logger->debug('pollinations_image', 'PROVIDER_INIT', 'PollinationsProvider initialized', [
            'worker_url_set' => !empty($this->workerUrl) ? 'YES' : 'NO',
        ]);
    }

    /**
     * Generate an image using Pollinations.ai via the deployed Worker proxy.
     *
     * @param string $prompt The image generation prompt
     * @return array{attachment_id: int, url: string, prompt: string, provider: string}|\WP_Error
     */
    public function generate(string $prompt): array|\WP_Error
    {
        if (empty($this->workerUrl)) {
            return new \WP_Error('no_worker_url', 'Cloudflare Worker URL not configured');
        }

        $this->logger->debug('pollinations_image', 'GENERATION_START', 'Starting Pollinations.ai image generation', [
            'prompt_length' => strlen($prompt),
        ]);

        // Build endpoint URL
        $endpoint = $this->workerUrl . '/proxy-puter';

        $this->logger->debug('pollinations_image', 'REQUEST_DETAILS', 'Pollinations proxy request', [
            'endpoint' => $endpoint,
        ]);

        $response = wp_remote_post($endpoint, [
            'timeout' => 120,
            'headers' => [
                'Content-Type' => 'application/json',
            ],
            'body' => wp_json_encode([
                'prompt' => $prompt,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        if (is_wp_error($response)) {
            $this->logger->error('pollinations_image', 'REQUEST_FAILED', 'Pollinations proxy request failed', [
                'error' => $response->get_error_message(),
            ]);
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $contentType = wp_remote_retrieve_header($response, 'content-type');

        $this->logger->debug('pollinations_image', 'RESPONSE_RECEIVED', 'Pollinations proxy response received', [
            'http_code'    => $code,
            'body_length'  => strlen($body),
            'content_type' => $contentType,
        ]);

        // Handle errors
        if ($code < 200 || $code >= 300) {
            $errorData = json_decode($body, true);
            $errorMsg = $errorData['error'] ?? 'HTTP ' . $code;
            $this->logger->error('pollinations_image', 'API_ERROR', 'Pollinations proxy error', [
                'http_code' => $code,
                'error'     => $errorMsg,
            ]);
            return new \WP_Error('pollinations_error', $errorMsg);
        }

        // Check if response is binary image data
        if (str_contains($contentType, 'image/')) {
            $bodyLen = strlen($body);

            // Validate minimum size
            if ($bodyLen < 1000) {
                $this->logger->error('pollinations_image', 'RESPONSE_TOO_SMALL', 'Image data too small', [
                    'body_length'  => $bodyLen,
                    'body_preview' => substr($body, 0, 100),
                ]);
                return new \WP_Error('invalid_image', "Response too small ({$bodyLen} bytes)");
            }

            // Check magic bytes
            $magic = bin2hex(substr($body, 0, 8));
            $this->logger->debug('pollinations_image', 'IMAGE_DATA', 'Binary image data received', [
                'body_length' => $bodyLen,
                'magic_bytes' => $magic,
            ]);

            // Response is binary image data - encode to base64 and upload
            $base64Data = base64_encode($body);
            $attachmentId = $this->media->uploadFromBase64($base64Data, $prompt);

            if (is_wp_error($attachmentId)) {
                $this->logger->error('pollinations_image', 'UPLOAD_FAILED', 'Image upload failed', [
                    'error' => $attachmentId->get_error_message(),
                ]);
                return $attachmentId;
            }

            $this->logger->info('pollinations_image', 'GENERATION_SUCCESS', 'Pollinations.ai image generated successfully', [
                'attachment_id' => $attachmentId,
                'provider'      => 'pollinations',
            ]);

            return [
                'attachment_id' => $attachmentId,
                'url'           => wp_get_attachment_url($attachmentId),
                'prompt'        => $prompt,
                'provider'      => 'pollinations',
            ];
        }

        // Try to parse as JSON (error response or legacy format)
        $data = json_decode($body, true);

        if (is_array($data) && isset($data['error'])) {
            return new \WP_Error('pollinations_error', $data['error']);
        }

        $this->logger->error('pollinations_image', 'INVALID_RESPONSE', 'Unexpected response format', [
            'content_type' => $contentType,
            'body_length'  => strlen($body),
            'body_preview' => substr($body, 0, 200),
        ]);

        return new \WP_Error('invalid_response', "Unexpected response (content-type: {$contentType})");
    }

    public function isConfigured(): bool
    {
        return !empty($this->workerUrl);
    }

    public function getName(): string
    {
        return 'puter';
    }

    public function getPriority(): int
    {
        return 3;
    }
}
