<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Images\Providers;

// Note: No ABSPATH check - loaded via require_once from ProviderManager

use TSE\ContentGenerator\Domain\Services\MediaProcessor;
use TSE\ContentGenerator\Infra\Logger;

/**
 * Image generation provider using Cloudflare Workers AI via CF Worker.
 *
 * Available models:
 * - flux: @cf/black-forest-labs/flux-1-schnell (best quality, free)
 * - lightning: @cf/bytedance/stable-diffusion-xl-lightning (fastest, free)
 * - sdxl: @cf/stabilityai/stable-diffusion-xl-base-1.0
 *
 * Requires a deployed Cloudflare Worker with the /generate endpoint.
 */
final class CloudflareProvider implements ImageProviderInterface
{
    private MediaProcessor $media;
    private Logger $logger;
    private string $workerUrl;
    private string $model;

    public function __construct(?Logger $logger = null)
    {
        $this->media = new MediaProcessor();
        $this->logger = $logger ?? new Logger();

        // Force fresh read from database (bypass object cache)
        wp_cache_delete('tse_cf_worker_url', 'options');
        wp_cache_delete('tse_cf_model', 'options');
        wp_cache_delete('alloptions', 'options');

        $this->workerUrl = rtrim(trim((string) get_option('tse_cf_worker_url', '')), '/');
        $this->model = trim((string) get_option('tse_cf_model', 'flux'));

        if (empty($this->model)) {
            $this->model = 'flux';
        }

        $this->logger->debug('cloudflare_image', 'CF_PROVIDER_INIT', 'CloudflareProvider initialized', [
            'worker_url_set' => !empty($this->workerUrl) ? 'YES' : 'NO',
            'model'          => $this->model,
        ]);
    }

    /**
     * Generate an image using Cloudflare Workers AI via the deployed Worker.
     *
     * @param string $prompt The image generation prompt
     * @return array{attachment_id: int, url: string, prompt: string}|\WP_Error
     */
    public function generate(string $prompt): array|\WP_Error
    {
        if (empty($this->workerUrl)) {
            return new \WP_Error('no_worker_url', 'Cloudflare Worker URL not configured');
        }

        $this->logger->debug('cloudflare_image', 'GENERATION_START', 'Starting Cloudflare image generation', [
            'prompt_length' => strlen($prompt),
            'model'         => $this->model,
        ]);

        // Build endpoint URL with model parameter
        $endpoint = $this->workerUrl . '/generate?model=' . urlencode($this->model);

        $this->logger->debug('cloudflare_image', 'REQUEST_DETAILS', 'Cloudflare Worker request', [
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
            $this->logger->error('cloudflare_image', 'REQUEST_FAILED', 'Cloudflare Worker request failed', [
                'error' => $response->get_error_message(),
            ]);
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $contentType = wp_remote_retrieve_header($response, 'content-type');

        $this->logger->debug('cloudflare_image', 'RESPONSE_RECEIVED', 'Cloudflare Worker response received', [
            'http_code'    => $code,
            'body_length'  => strlen($body),
            'content_type' => $contentType,
        ]);

        // Handle errors
        if ($code < 200 || $code >= 300) {
            $errorData = json_decode($body, true);
            $errorMsg = $errorData['error'] ?? 'HTTP ' . $code;
            $this->logger->error('cloudflare_image', 'API_ERROR', 'Cloudflare Worker error', [
                'http_code' => $code,
                'error'     => $errorMsg,
            ]);
            return new \WP_Error('cloudflare_error', $errorMsg);
        }

        // Check if response is an image (binary PNG)
        if (str_contains($contentType, 'image/')) {
            $bodyLen = strlen($body);

            // Validate minimum size
            if ($bodyLen < 1000) {
                $this->logger->error('cloudflare_image', 'RESPONSE_TOO_SMALL', 'Image data too small', [
                    'body_length'  => $bodyLen,
                    'body_hex'     => bin2hex(substr($body, 0, 50)),
                    'body_text'    => substr($body, 0, 200),
                    'content_type' => $contentType,
                ]);
                return new \WP_Error('invalid_image', "Response too small ({$bodyLen} bytes): " . substr($body, 0, 100));
            }

            // Check PNG magic bytes
            $magic = bin2hex(substr($body, 0, 8));
            $this->logger->debug('cloudflare_image', 'IMAGE_DATA', 'Image data received', [
                'body_length' => $bodyLen,
                'magic_bytes' => $magic,
                'is_png'      => str_starts_with($magic, '89504e47') ? 'YES' : 'NO',
            ]);

            // Response is binary image data
            $base64Data = base64_encode($body);
            $attachmentId = $this->media->uploadFromBase64($base64Data, $prompt);

            if (is_wp_error($attachmentId)) {
                $this->logger->error('cloudflare_image', 'UPLOAD_FAILED', 'Image upload failed', [
                    'error'       => $attachmentId->get_error_message(),
                    'body_length' => $bodyLen,
                    'magic_bytes' => $magic,
                ]);
                return $attachmentId;
            }

            $this->logger->info('cloudflare_image', 'GENERATION_SUCCESS', 'Cloudflare image generated successfully', [
                'attachment_id' => $attachmentId,
                'provider'      => 'cloudflare',
            ]);

            return [
                'attachment_id' => $attachmentId,
                'url'           => wp_get_attachment_url($attachmentId),
                'prompt'        => $prompt,
                'provider'      => 'cloudflare',
            ];
        }

        // Try to parse as JSON (error response)
        $data = json_decode($body, true);
        if (is_array($data) && isset($data['error'])) {
            $this->logger->error('cloudflare_image', 'API_ERROR_JSON', 'Cloudflare returned JSON error', [
                'error' => $data['error'],
            ]);
            return new \WP_Error('cloudflare_error', $data['error']);
        }

        $this->logger->error('cloudflare_image', 'INVALID_RESPONSE', 'Unexpected response format', [
            'content_type' => $contentType,
            'body_length'  => strlen($body),
            'body_preview' => substr($body, 0, 200),
            'body_hex'     => bin2hex(substr($body, 0, 32)),
        ]);

        return new \WP_Error('invalid_response', "Unexpected response (content-type: {$contentType}, length: " . strlen($body) . ")");
    }

    public function isConfigured(): bool
    {
        return !empty($this->workerUrl);
    }

    public function getName(): string
    {
        return 'cloudflare';
    }

    public function getPriority(): int
    {
        return 2;
    }
}
