<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Images\Providers;

// Note: No ABSPATH check - loaded via require_once from ProviderManager

use TSE\ContentGenerator\Domain\Services\MediaProcessor;
use TSE\ContentGenerator\Infra\Logger;

/**
 * Image generation provider using Bytez API with Stable Diffusion XL.
 *
 * IMPORTANT: Bytez API changed endpoints:
 * - OLD (404): https://api.bytez.com/v1/run
 * - NEW: https://api.bytez.com/models/v2/{model_id}
 *
 * @see https://docs.bytez.com/model-api/docs/task/text-to-image
 */
final class BytezProvider implements ImageProviderInterface
{
    private const API_BASE = 'https://api.bytez.com/models/v2';
    private const DEFAULT_MODEL = 'stabilityai/stable-diffusion-xl-base-1.0';

    /**
     * Known text-to-image models on Bytez free tier (<=7B params).
     * Model ID => [label, params, resolution, rating].
     */
    public const AVAILABLE_MODELS = [
        'stabilityai/stable-diffusion-xl-base-1.0' => ['SDXL 1.0 Base', '3.5B', '1024x1024', 6.0],
        'dreamlike-art/dreamlike-photoreal-2.0'     => ['Dreamlike Photoreal 2.0', '1B', '768x768', 5.25],
        'stabilityai/stable-diffusion-2-1'          => ['SD 2.1', '1B', '768x768', 4.75],
    ];

    private MediaProcessor $media;
    private Logger $logger;
    private string $apiKey;
    private string $model;

    public function __construct(?Logger $logger = null)
    {
        $this->media = new MediaProcessor();
        $this->logger = $logger ?? new Logger();

        // Force fresh read from database (bypass object cache)
        wp_cache_delete('tse_bytez_api_key', 'options');
        wp_cache_delete('alloptions', 'options');

        $this->apiKey = trim((string) get_option('tse_bytez_api_key', ''));

        // Debug: also try direct DB read
        global $wpdb;
        $dbKey = $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'tse_bytez_api_key'");

        $this->logger->debug('bytez_image', 'BYTEZ_PROVIDER_INIT', 'BytezProvider initialized', [
            'key_via_get_option' => !empty($this->apiKey) ? 'YES (' . strlen($this->apiKey) . ' chars)' : 'NO',
            'key_via_direct_db'  => !empty($dbKey) ? 'YES (' . strlen($dbKey) . ' chars)' : 'NO',
        ]);

        // If get_option failed but DB has key, use DB value
        if (empty($this->apiKey) && !empty($dbKey)) {
            $this->apiKey = trim((string) $dbKey);
            $this->logger->warning('bytez_image', 'USED_DIRECT_DB', 'Used direct DB read for API key (get_option failed)', []);
        }

        $this->model = trim((string) get_option('tse_bytez_model', self::DEFAULT_MODEL));
        if (empty($this->model)) {
            $this->model = self::DEFAULT_MODEL;
        }
    }

    /**
     * Generate an image using Bytez SDXL.
     *
     * @param string $prompt The image generation prompt
     * @return array{attachment_id: int, url: string, prompt: string}|\WP_Error
     */
    public function generate(string $prompt): array|\WP_Error
    {
        if (empty($this->apiKey)) {
            return new \WP_Error('no_api_key', 'Bytez API key not configured');
        }

        $this->logger->debug('bytez_image', 'GENERATION_START', 'Starting Bytez image generation', [
            'prompt_length' => strlen($prompt),
        ]);

        // Bytez v2 API: POST /models/v2/{model_id} with {"text": "prompt"}
        $endpoint = self::API_BASE . '/' . $this->model;

        $this->logger->debug('bytez_image', 'REQUEST_DETAILS', 'Bytez API request', [
            'endpoint' => $endpoint,
            'model'    => $this->model,
        ]);

        $response = wp_remote_post($endpoint, [
            'timeout' => 120,
            'headers' => [
                'Authorization' => $this->apiKey,
                'Content-Type'  => 'application/json',
            ],
            'body' => wp_json_encode([
                'text' => $prompt,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        if (is_wp_error($response)) {
            $this->logger->error('bytez_image', 'REQUEST_FAILED', 'Bytez API request failed', [
                'error' => $response->get_error_message(),
            ]);
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        $this->logger->debug('bytez_image', 'RESPONSE_RECEIVED', 'Bytez API response received', [
            'http_code'   => $code,
            'body_length' => strlen($body),
        ]);

        // Handle quota exceeded
        if ($code === 402) {
            $this->logger->warning('bytez_image', 'QUOTA_EXCEEDED', 'Bytez quota exceeded', []);
            return new \WP_Error('quota_exceeded', 'Bytez quota exceeded (402)');
        }

        // Handle other errors
        if ($code < 200 || $code >= 300) {
            $errorMsg = $data['error'] ?? $data['message'] ?? 'HTTP ' . $code;
            $this->logger->error('bytez_image', 'API_ERROR', 'Bytez API error', [
                'http_code' => $code,
                'error'     => $errorMsg,
            ]);
            return new \WP_Error('bytez_api_error', $errorMsg);
        }

        // Extract image URL from response
        $imageUrl = $data['output'] ?? $data['url'] ?? $data['image_url'] ?? '';

        if (empty($imageUrl)) {
            $this->logger->error('bytez_image', 'NO_IMAGE_URL', 'No image URL in response', [
                'response_keys' => is_array($data) ? array_keys($data) : 'not_array',
            ]);
            return new \WP_Error('no_image_url', 'Bytez response contains no image URL');
        }

        // Handle base64 response
        if (isset($data['output_base64'])) {
            return $this->processBase64Image($data['output_base64'], $prompt);
        }

        // Download and upload to media library
        $result = $this->media->processGeneratedImage($imageUrl, $prompt);

        if (!$result['success']) {
            $this->logger->error('bytez_image', 'UPLOAD_FAILED', 'Image upload failed', [
                'error' => $result['error'] ?? 'Unknown error',
            ]);
            return new \WP_Error('upload_failed', $result['error'] ?? 'Image upload failed');
        }

        $this->logger->info('bytez_image', 'GENERATION_SUCCESS', 'Bytez image generated successfully', [
            'attachment_id' => $result['attachment_id'],
        ]);

        return [
            'attachment_id' => $result['attachment_id'],
            'url'           => $imageUrl,
            'prompt'        => $prompt,
        ];
    }

    /**
     * Process base64 image data and upload to media library.
     *
     * @return array{attachment_id: int, url: string, prompt: string}|\WP_Error
     */
    private function processBase64Image(string $base64Data, string $prompt): array|\WP_Error
    {
        $attachmentId = $this->media->uploadFromBase64($base64Data, $prompt);

        if (is_wp_error($attachmentId)) {
            return $attachmentId;
        }

        return [
            'attachment_id' => $attachmentId,
            'url'           => wp_get_attachment_url($attachmentId),
            'prompt'        => $prompt,
        ];
    }

    public function isConfigured(): bool
    {
        return !empty($this->apiKey);
    }

    public function getName(): string
    {
        return 'bytez';
    }

    public function getPriority(): int
    {
        return 5;
    }
}
