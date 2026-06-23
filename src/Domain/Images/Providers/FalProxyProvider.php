<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Images\Providers;

// Note: No ABSPATH check - loaded via require_once from ProviderManager

use TSE\ContentGenerator\Domain\Services\MediaProcessor;
use TSE\ContentGenerator\Infra\Logger;

/**
 * Image generation provider using fal.ai via CF Worker proxy.
 *
 * Uses FLUX Pro v1.1 model via the Worker's /proxy-fal endpoint.
 * Requires FAL_API_KEY to be set in Worker environment variables.
 *
 * Requires a deployed Cloudflare Worker with the /proxy-fal endpoint.
 */
final class FalProxyProvider implements ImageProviderInterface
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

        $this->logger->debug('fal_proxy_image', 'FAL_PROXY_PROVIDER_INIT', 'FalProxyProvider initialized', [
            'worker_url_set' => !empty($this->workerUrl) ? 'YES' : 'NO',
        ]);
    }

    /**
     * Generate an image using fal.ai via the deployed Worker proxy.
     *
     * @param string $prompt The image generation prompt
     * @return array{attachment_id: int, url: string, prompt: string}|\WP_Error
     */
    public function generate(string $prompt): array|\WP_Error
    {
        if (empty($this->workerUrl)) {
            return new \WP_Error('no_worker_url', 'Cloudflare Worker URL not configured (required for fal.ai proxy)');
        }

        $this->logger->debug('fal_proxy_image', 'GENERATION_START', 'Starting fal.ai proxy image generation', [
            'prompt_length' => strlen($prompt),
        ]);

        // Build endpoint URL
        $endpoint = $this->workerUrl . '/proxy-fal';

        // fal.ai FLUX Pro request payload
        $payload = [
            'prompt'               => $prompt,
            'image_size'           => 'landscape_16_9',
            'num_inference_steps'  => 28,
            'guidance_scale'       => 3.5,
            'num_images'           => 1,
            'enable_safety_checker' => false,
        ];

        $this->logger->debug('fal_proxy_image', 'REQUEST_DETAILS', 'fal.ai proxy request', [
            'endpoint'   => $endpoint,
            'image_size' => $payload['image_size'],
        ]);

        $response = wp_remote_post($endpoint, [
            'timeout' => 180, // fal.ai can be slow
            'headers' => [
                'Content-Type' => 'application/json',
            ],
            'body' => wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        if (is_wp_error($response)) {
            $this->logger->error('fal_proxy_image', 'REQUEST_FAILED', 'fal.ai proxy request failed', [
                'error' => $response->get_error_message(),
            ]);
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        $this->logger->debug('fal_proxy_image', 'RESPONSE_RECEIVED', 'fal.ai proxy response received', [
            'http_code'   => $code,
            'body_length' => strlen($body),
        ]);

        // Handle errors
        if ($code < 200 || $code >= 300) {
            $errorMsg = $data['error'] ?? $data['detail'] ?? 'HTTP ' . $code;

            // Special handling for common errors
            if (str_contains($body, 'FAL_API_KEY not configured')) {
                $errorMsg = 'FAL_API_KEY not configured in Cloudflare Worker secrets';
            }

            $this->logger->error('fal_proxy_image', 'API_ERROR', 'fal.ai proxy error', [
                'http_code' => $code,
                'error'     => $errorMsg,
            ]);
            return new \WP_Error('fal_proxy_error', $errorMsg);
        }

        if (!is_array($data)) {
            $this->logger->error('fal_proxy_image', 'INVALID_JSON', 'Invalid JSON response', [
                'body_preview' => substr($body, 0, 200),
            ]);
            return new \WP_Error('invalid_response', 'fal.ai proxy returned invalid JSON');
        }

        // Extract image URL from response
        // fal.ai returns: { images: [{ url: "...", content_type: "..." }] }
        $imageUrl = null;

        if (isset($data['images'][0]['url'])) {
            $imageUrl = $data['images'][0]['url'];
        } elseif (isset($data['image']['url'])) {
            $imageUrl = $data['image']['url'];
        } elseif (isset($data['output'][0])) {
            $imageUrl = $data['output'][0];
        }

        if (empty($imageUrl)) {
            $this->logger->error('fal_proxy_image', 'NO_IMAGE_URL', 'No image URL in fal.ai response', [
                'response_keys' => array_keys($data),
            ]);
            return new \WP_Error('no_image_url', 'fal.ai response contains no image URL');
        }

        $this->logger->debug('fal_proxy_image', 'IMAGE_URL_FOUND', 'Image URL extracted', [
            'url' => substr($imageUrl, 0, 100) . '...',
        ]);

        // Download and upload to media library
        $attachmentId = $this->media->uploadFromUrl($imageUrl, $prompt);

        if (is_wp_error($attachmentId)) {
            $this->logger->error('fal_proxy_image', 'UPLOAD_FAILED', 'Image upload failed', [
                'error' => $attachmentId->get_error_message(),
            ]);
            return $attachmentId;
        }

        $this->logger->info('fal_proxy_image', 'GENERATION_SUCCESS', 'fal.ai proxy image generated successfully', [
            'attachment_id' => $attachmentId,
        ]);

        return [
            'attachment_id' => $attachmentId,
            'url'           => wp_get_attachment_url($attachmentId),
            'prompt'        => $prompt,
        ];
    }

    public function isConfigured(): bool
    {
        return !empty($this->workerUrl);
    }

    public function getName(): string
    {
        return 'fal';
    }

    public function getPriority(): int
    {
        return 4;
    }
}
