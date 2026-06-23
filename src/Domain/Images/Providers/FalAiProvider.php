<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Images\Providers;

// Note: No ABSPATH check - loaded via require_once from ProviderManager

use TSE\ContentGenerator\Domain\Services\MediaProcessor;
use TSE\ContentGenerator\Infra\Logger;

/**
 * Image generation provider using fal.ai API with FLUX.1 Schnell.
 *
 * FLUX.1 Schnell: 12B param flow transformer, Apache 2.0 license.
 * Generates high-quality photorealistic images in 1-4 steps.
 *
 * @see https://fal.ai/models/fal-ai/flux/schnell/api
 */
final class FalAiProvider implements ImageProviderInterface
{
    private const API_BASE = 'https://fal.run';
    private const DEFAULT_MODEL = 'fal-ai/flux/schnell';

    private MediaProcessor $media;
    private Logger $logger;
    private string $apiKey;

    public function __construct(?Logger $logger = null)
    {
        $this->media = new MediaProcessor();
        $this->logger = $logger ?? new Logger();
        $this->apiKey = trim((string) get_option('tse_fal_api_key', ''));
    }

    /**
     * Generate an image using fal.ai FLUX.1 Schnell.
     *
     * @param string $prompt The image generation prompt
     * @return array{attachment_id: int, url: string, prompt: string}|\WP_Error
     */
    public function generate(string $prompt): array|\WP_Error
    {
        if (empty($this->apiKey)) {
            return new \WP_Error('no_api_key', 'fal.ai API key not configured');
        }

        $model = get_option('tse_fal_model', self::DEFAULT_MODEL);
        $endpoint = self::API_BASE . '/' . $model;

        $this->logger->info('fal_image', 'GENERATION_START', 'Starting fal.ai image generation', [
            'model'         => $model,
            'prompt_length' => strlen($prompt),
        ]);

        $response = wp_remote_post($endpoint, [
            'timeout' => 120,
            'headers' => [
                'Authorization' => 'Key ' . $this->apiKey,
                'Content-Type'  => 'application/json',
            ],
            'body' => wp_json_encode([
                'prompt'              => $prompt,
                'image_size'          => 'landscape_16_9',
                'num_inference_steps' => 4,
                'guidance_scale'      => 3.5,
                'num_images'          => 1,
                'output_format'       => 'jpeg',
                'enable_safety_checker' => true,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        if (is_wp_error($response)) {
            $this->logger->error('fal_image', 'REQUEST_FAILED', 'fal.ai API request failed', [
                'error' => $response->get_error_message(),
            ]);
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        $this->logger->debug('fal_image', 'RESPONSE_RECEIVED', 'fal.ai API response', [
            'http_code'   => $code,
            'body_length' => strlen($body),
        ]);

        if ($code === 401 || $code === 403) {
            $this->logger->error('fal_image', 'AUTH_FAILED', 'fal.ai authentication failed', ['code' => $code]);
            return new \WP_Error('auth_failed', 'fal.ai authentication failed (HTTP ' . $code . ')');
        }

        if ($code === 422) {
            $errorMsg = $data['detail'] ?? $data['message'] ?? 'Invalid request';
            $this->logger->error('fal_image', 'VALIDATION_ERROR', 'fal.ai validation error', [
                'error' => $errorMsg,
            ]);
            return new \WP_Error('validation_error', $errorMsg);
        }

        if ($code < 200 || $code >= 300) {
            $errorMsg = $data['detail'] ?? $data['message'] ?? 'HTTP ' . $code;
            $this->logger->error('fal_image', 'API_ERROR', 'fal.ai API error', [
                'http_code' => $code,
                'error'     => $errorMsg,
            ]);
            return new \WP_Error('fal_api_error', $errorMsg);
        }

        // Extract image URL from response
        $images = $data['images'] ?? [];
        if (empty($images) || empty($images[0]['url'])) {
            $this->logger->error('fal_image', 'NO_IMAGE_URL', 'No image in fal.ai response', [
                'response_keys' => is_array($data) ? array_keys($data) : 'not_array',
            ]);
            return new \WP_Error('no_image_url', 'fal.ai response contains no image');
        }

        $imageUrl = $images[0]['url'];

        // fal.ai URLs expire in 24h - must download immediately
        $result = $this->media->processGeneratedImage($imageUrl, $prompt);

        if (!$result['success']) {
            $this->logger->error('fal_image', 'UPLOAD_FAILED', 'Image upload to media library failed', [
                'error' => $result['error'] ?? 'Unknown error',
            ]);
            return new \WP_Error('upload_failed', $result['error'] ?? 'Image upload failed');
        }

        $this->logger->info('fal_image', 'GENERATION_SUCCESS', 'fal.ai image generated successfully', [
            'attachment_id' => $result['attachment_id'],
            'seed'          => $data['seed'] ?? null,
            'inference_ms'  => ($data['timings']['inference'] ?? 0) * 1000,
        ]);

        return [
            'attachment_id' => $result['attachment_id'],
            'url'           => $imageUrl,
            'prompt'        => $prompt,
        ];
    }

    public function isConfigured(): bool
    {
        return !empty($this->apiKey);
    }

    public function getName(): string
    {
        return 'fal';
    }

    public function getPriority(): int
    {
        return 2;
    }
}
