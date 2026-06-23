<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Images\Providers;

// Note: No ABSPATH check - loaded via require_once from ProviderManager

use TSE\ContentGenerator\Domain\Services\MediaProcessor;
use TSE\ContentGenerator\Infra\Logger;

/**
 * Free image generation provider using AI Horde (Stable Horde).
 *
 * Community-powered distributed cluster. Works anonymously (key: 0000000000).
 * Async workflow: submit -> poll -> retrieve.
 *
 * @see https://stablehorde.net/api/
 */
final class StableHordeProvider implements ImageProviderInterface
{
    private const API_BASE = 'https://stablehorde.net/api/v2';
    private const ANON_KEY = '0000000000';
    private const DEFAULT_MODEL = 'SDXL 1.0';
    private const MAX_POLL_ATTEMPTS = 60;
    private const POLL_INTERVAL_SEC = 5;

    private MediaProcessor $media;
    private Logger $logger;
    private string $apiKey;

    public function __construct(?Logger $logger = null)
    {
        $this->media = new MediaProcessor();
        $this->logger = $logger ?? new Logger();
        $this->apiKey = trim((string) get_option('tse_horde_api_key', self::ANON_KEY));
        if (empty($this->apiKey)) {
            $this->apiKey = self::ANON_KEY;
        }
    }

    /**
     * Generate an image using AI Horde (async submit + poll).
     *
     * @param string $prompt The image generation prompt
     * @return array{attachment_id: int, url: string, prompt: string}|\WP_Error
     */
    public function generate(string $prompt): array|\WP_Error
    {
        $this->logger->info('horde_image', 'GENERATION_START', 'Starting Stable Horde image generation', [
            'prompt_length' => strlen($prompt),
            'anonymous'     => $this->apiKey === self::ANON_KEY,
        ]);

        // Step 1: Submit async generation request
        $submitResult = $this->submitGeneration($prompt);
        if (is_wp_error($submitResult)) {
            return $submitResult;
        }

        $requestId = $submitResult;

        // Step 2: Poll until done
        $imageUrl = $this->pollUntilDone($requestId);
        if (is_wp_error($imageUrl)) {
            return $imageUrl;
        }

        // Step 3: Download and upload to media library
        $result = $this->media->processGeneratedImage($imageUrl, $prompt);

        if (!$result['success']) {
            $this->logger->error('horde_image', 'UPLOAD_FAILED', 'Image upload failed', [
                'error' => $result['error'] ?? 'Unknown error',
            ]);
            return new \WP_Error('upload_failed', $result['error'] ?? 'Image upload failed');
        }

        $this->logger->info('horde_image', 'GENERATION_SUCCESS', 'Stable Horde image generated', [
            'attachment_id' => $result['attachment_id'],
            'request_id'    => $requestId,
        ]);

        return [
            'attachment_id' => $result['attachment_id'],
            'url'           => $imageUrl,
            'prompt'        => $prompt,
        ];
    }

    /**
     * Submit async generation request.
     *
     * @return string|\WP_Error Request ID or error
     */
    private function submitGeneration(string $prompt): string|\WP_Error
    {
        $response = wp_remote_post(self::API_BASE . '/generate/async', [
            'timeout' => 30,
            'headers' => [
                'apikey'       => $this->apiKey,
                'Content-Type' => 'application/json',
            ],
            'body' => wp_json_encode([
                'prompt' => $prompt,
                'params' => [
                    'width'     => 1024,
                    'height'    => 576,
                    'steps'     => 30,
                    'cfg_scale' => 7.5,
                ],
                'models'      => [self::DEFAULT_MODEL],
                'r2'          => true,
                'nsfw'        => false,
                'censor_nsfw' => true,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        if (is_wp_error($response)) {
            $this->logger->error('horde_image', 'SUBMIT_FAILED', 'Horde submit failed', [
                'error' => $response->get_error_message(),
            ]);
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);

        if ($code < 200 || $code >= 300) {
            $errorMsg = $data['message'] ?? 'HTTP ' . $code;
            $this->logger->error('horde_image', 'SUBMIT_ERROR', 'Horde submit error', [
                'http_code' => $code,
                'error'     => $errorMsg,
            ]);
            return new \WP_Error('horde_submit_error', $errorMsg);
        }

        $requestId = $data['id'] ?? '';
        if (empty($requestId)) {
            return new \WP_Error('no_request_id', 'Horde response missing request ID');
        }

        $this->logger->debug('horde_image', 'SUBMITTED', 'Generation submitted to Horde', [
            'request_id' => $requestId,
        ]);

        return $requestId;
    }

    /**
     * Poll for generation completion.
     *
     * @return string|\WP_Error Image URL or error
     */
    private function pollUntilDone(string $requestId): string|\WP_Error
    {
        for ($attempt = 0; $attempt < self::MAX_POLL_ATTEMPTS; $attempt++) {
            sleep(self::POLL_INTERVAL_SEC);

            $response = wp_remote_get(self::API_BASE . '/generate/status/' . urlencode($requestId), [
                'timeout' => 15,
                'headers' => ['apikey' => $this->apiKey],
            ]);

            if (is_wp_error($response)) {
                continue; // Retry on network error
            }

            $data = json_decode(wp_remote_retrieve_body($response), true);

            $done = $data['done'] ?? false;
            $faulted = $data['faulted'] ?? false;

            if ($faulted) {
                $this->logger->error('horde_image', 'GENERATION_FAULTED', 'Horde generation faulted', [
                    'request_id' => $requestId,
                ]);
                return new \WP_Error('horde_faulted', 'Horde generation faulted');
            }

            if ($done) {
                $generations = $data['generations'] ?? [];
                if (!empty($generations[0]['img'])) {
                    $this->logger->info('horde_image', 'POLL_COMPLETE', 'Generation complete', [
                        'request_id' => $requestId,
                        'attempts'   => $attempt + 1,
                        'wait_sec'   => ($attempt + 1) * self::POLL_INTERVAL_SEC,
                    ]);
                    return $generations[0]['img'];
                }

                return new \WP_Error('no_image', 'Horde generation done but no image returned');
            }

            if ($attempt % 6 === 5) {
                $queuePos = $data['queue_position'] ?? '?';
                $waitSec = $data['wait_time'] ?? '?';
                $this->logger->debug('horde_image', 'POLLING', 'Still waiting for Horde', [
                    'request_id'     => $requestId,
                    'attempt'        => $attempt + 1,
                    'queue_position' => $queuePos,
                    'est_wait'       => $waitSec,
                ]);
            }
        }

        $this->logger->error('horde_image', 'POLL_TIMEOUT', 'Horde generation timed out', [
            'request_id' => $requestId,
            'max_wait'   => self::MAX_POLL_ATTEMPTS * self::POLL_INTERVAL_SEC,
        ]);

        return new \WP_Error('horde_timeout', 'Horde generation timed out after ' . (self::MAX_POLL_ATTEMPTS * self::POLL_INTERVAL_SEC) . 's');
    }

    public function isConfigured(): bool
    {
        // Always configured - works with anonymous key
        $enabled = (bool) get_option('tse_horde_enabled', false);
        return $enabled;
    }

    public function getName(): string
    {
        return 'horde';
    }

    public function getPriority(): int
    {
        return 4;
    }
}
