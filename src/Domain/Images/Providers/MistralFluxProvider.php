<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Images\Providers;

// Note: No ABSPATH check - loaded via require_once from ProviderManager

use TSE\ContentGenerator\Domain\Services\MediaProcessor;
use TSE\ContentGenerator\Infra\Mistral\MistralClient;
use TSE\ContentGenerator\Infra\Logger;

/**
 * Image generation provider using Mistral AI Conversations API with ImageGenerationTool.
 *
 * IMPORTANT: Mistral API changed in 2024/2025:
 * - OLD (deprecated): /agents/completions - returns "no Route matched"
 * - NEW: /conversations API with ImageGenerationTool
 *
 * @see https://docs.mistral.ai/api/endpoint/beta/conversations
 * @see https://docs.mistral.ai/agents/tools/built-in/image_generation
 */
final class MistralFluxProvider implements ImageProviderInterface
{
    private const API_BASE = 'https://api.mistral.ai/v1';

    // Supported models for image generation via Conversations API
    private const IMAGE_MODEL = 'mistral-medium-latest'; // or mistral-large-latest

    private MediaProcessor $media;
    private Logger $logger;
    private string $apiKey;

    /** @var string[] Dual-key pool for load balancing (same as MistralClient) */
    private array $keyPool = [];

    /** @var int Round-robin index for key rotation */
    private int $keyIndex = 0;

    /** @var string Last key used for generation (needed for file download with same auth) */
    private string $lastUsedKey = '';

    public function __construct(?Logger $logger = null)
    {
        $this->media = new MediaProcessor();
        $this->logger = $logger ?? new Logger();

        // Force fresh read from database (bypass object cache)
        wp_cache_delete('tse_cg_mistral_key_1', 'options');
        wp_cache_delete('tse_cg_mistral_key_2', 'options');
        wp_cache_delete('tse_cg_mistral_key', 'options');
        wp_cache_delete('alloptions', 'options');

        // Build key pool for dual-key load balancing
        $key1 = trim((string) get_option('tse_cg_mistral_key_1', ''));
        $key2 = trim((string) get_option('tse_cg_mistral_key_2', ''));
        $keyLegacy = trim((string) get_option('tse_cg_mistral_key', ''));

        if ($key1 !== '') {
            $this->keyPool[] = $key1;
        }
        if ($key2 !== '') {
            $this->keyPool[] = $key2;
        }
        // Fallback to legacy single key
        if (empty($this->keyPool) && $keyLegacy !== '') {
            $this->keyPool[] = $keyLegacy;
        }

        // Direct DB fallback if get_option failed
        if (empty($this->keyPool)) {
            global $wpdb;
            $dbKey1 = $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'tse_cg_mistral_key_1'");
            $dbKey2 = $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'tse_cg_mistral_key_2'");
            if (!empty($dbKey1)) {
                $this->keyPool[] = trim((string) $dbKey1);
            }
            if (!empty($dbKey2)) {
                $this->keyPool[] = trim((string) $dbKey2);
            }
            if (!empty($this->keyPool)) {
                $this->logger->warning('mistral_image', 'USED_DIRECT_DB', 'Used direct DB read for API keys (get_option failed)', []);
            }
        }

        // apiKey for isConfigured() check
        $this->apiKey = $this->keyPool[0] ?? '';

        $this->logger->debug('mistral_image', 'MISTRAL_PROVIDER_INIT', 'MistralFluxProvider initialized with key pool', [
            'key_pool_size'     => count($this->keyPool),
            'final_api_key_set' => !empty($this->apiKey) ? 'YES' : 'NO',
        ]);
    }

    /**
     * Get next API key with round-robin for load balancing.
     * Stores the key as lastUsedKey for subsequent requests (file download).
     */
    private function getNextKey(): string
    {
        if (empty($this->keyPool)) {
            return '';
        }
        $key = $this->keyPool[$this->keyIndex % count($this->keyPool)];
        $this->keyIndex++;
        $this->lastUsedKey = $key;
        return $key;
    }

    /**
     * Generate an image using Mistral Conversations API with ImageGenerationTool.
     *
     * Strategy:
     * 1. If agent_id configured -> use Conversations API with agent_id
     * 2. Fallback -> use Conversations API with model + ImageGenerationTool directly
     *
     * @param string $prompt The image generation prompt
     * @return array{attachment_id: int, url: string, prompt: string}|\WP_Error
     */
    public function generate(string $prompt): array|\WP_Error
    {
        if (empty($this->apiKey)) {
            return new \WP_Error('no_api_key', 'Mistral API key not configured');
        }

        $this->logger->debug('mistral_image', 'GENERATION_START', 'Starting Mistral image generation via Conversations API', [
            'prompt_length' => strlen($prompt),
        ]);

        // Try with agent_id first if configured
        $agentId = trim((string) get_option('tse_cg_mistral_image_agent_id', ''));

        if (!empty($agentId)) {
            $result = $this->generateViaConversationsWithAgent($agentId, $prompt);
            if (!is_wp_error($result)) {
                return $result;
            }
            $this->logger->warning('mistral_image', 'AGENT_CONV_FAILED', 'Conversations API with agent_id failed, trying direct model', [
                'error' => $result->get_error_message(),
            ]);
        }

        // Fallback: use Conversations API with model + ImageGenerationTool
        return $this->generateViaConversationsWithTool($prompt);
    }

    /**
     * Generate image via Conversations API with a pre-configured agent.
     *
     * POST /v1/conversations
     * { "agent_id": "...", "inputs": "Generate image..." }
     *
     * @return array{attachment_id: int, url: string, prompt: string}|\WP_Error
     */
    private function generateViaConversationsWithAgent(string $agentId, string $prompt): array|\WP_Error
    {
        $this->logger->debug('mistral_image', 'CONV_AGENT_ATTEMPT', 'Trying Conversations API with agent_id', [
            'agent_id' => $agentId,
        ]);

        $payload = [
            'agent_id' => $agentId,
            'inputs'   => 'Generate a professional, high-quality image for an article about: ' . $prompt,
        ];

        return $this->doConversationRequest($payload, $prompt);
    }

    /**
     * Generate image via Conversations API with model + ImageGenerationTool directly.
     *
     * POST /v1/conversations
     * { "model": "mistral-medium-latest", "tools": [{"type": "image_generation"}], "inputs": "..." }
     *
     * @return array{attachment_id: int, url: string, prompt: string}|\WP_Error
     */
    private function generateViaConversationsWithTool(string $prompt): array|\WP_Error
    {
        $this->logger->debug('mistral_image', 'CONV_TOOL_ATTEMPT', 'Trying Conversations API with ImageGenerationTool', []);

        $payload = [
            'model'  => self::IMAGE_MODEL,
            'tools'  => [
                ['type' => 'image_generation'],
            ],
            'inputs' => 'Generate a professional, high-quality image for an article about: ' . $prompt,
        ];

        return $this->doConversationRequest($payload, $prompt);
    }

    /**
     * Execute Conversations API request and extract generated image.
     *
     * @param array<string, mixed> $payload
     * @return array{attachment_id: int, url: string, prompt: string}|\WP_Error
     */
    private function doConversationRequest(array $payload, string $prompt): array|\WP_Error
    {
        $endpoint = self::API_BASE . '/conversations';

        $this->logger->debug('mistral_image', 'CONV_REQUEST', 'Sending Conversations API request', [
            'endpoint'     => $endpoint,
            'has_agent_id' => isset($payload['agent_id']),
            'has_model'    => isset($payload['model']),
        ]);

        $currentKey = $this->getNextKey();
        $keySuffix = '***' . substr($currentKey, -4);

        $this->logger->debug('mistral_image', 'CONV_KEY_USED', 'Using API key for request', [
            'key_suffix' => $keySuffix,
            'key_index'  => $this->keyIndex - 1,
            'pool_size'  => count($this->keyPool),
        ]);

        $response = wp_remote_post($endpoint, [
            'timeout' => 120,
            'headers' => [
                'Authorization' => 'Bearer ' . $currentKey,
                'Content-Type'  => 'application/json; charset=utf-8',
                'Accept'        => 'application/json',
            ],
            'body' => wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        if (is_wp_error($response)) {
            $this->logger->error('mistral_image', 'CONV_WP_ERROR', 'Conversations API request failed', [
                'error' => $response->get_error_message(),
            ]);
            return new \WP_Error('conv_wp_error', $response->get_error_message(), ['http_code' => 0]);
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        $this->logger->debug('mistral_image', 'CONV_RESPONSE', 'Conversations API response received', [
            'http_code'    => $code,
            'body_length'  => strlen($body),
            'body_preview' => substr($body, 0, 500),
        ]);

        if ($code < 200 || $code >= 300) {
            $errorMsg = $this->extractApiError($data, $body, $code);
            $this->logger->error('mistral_image', 'CONV_API_ERROR', 'Conversations API error', [
                'http_code'  => $code,
                'error'      => $errorMsg,
                'key_suffix' => $keySuffix,
            ]);
            return new \WP_Error('conv_api_error', $errorMsg, ['http_code' => $code]);
        }

        if (!is_array($data)) {
            return new \WP_Error('invalid_response', 'Invalid JSON response from Conversations API');
        }

        // Extract file_id from conversation outputs
        $fileId = $this->extractFileIdFromConversation($data);

        if (!empty($fileId)) {
            // Download the file via Mistral Files API
            return $this->downloadAndProcessFile($fileId, $prompt);
        }

        // Fallback: try to extract image URL from text content
        $imageUrl = $this->extractImageUrl($data);

        if (!empty($imageUrl)) {
            if (str_starts_with($imageUrl, 'data:image/')) {
                return $this->processBase64Image($imageUrl, $prompt);
            }
            return $this->processImageUrl($imageUrl, $prompt);
        }

        $this->logger->error('mistral_image', 'CONV_NO_IMAGE', 'No image found in Conversations API response', [
            'response_keys' => array_keys($data),
            'outputs_count' => isset($data['outputs']) ? count($data['outputs']) : 0,
        ]);

        return new \WP_Error('no_image', 'Conversations API response contains no image');
    }

    /**
     * Extract file_id from Conversations API response.
     *
     * The image generation tool returns files in the outputs array:
     * outputs[].content[] -> { "type": "tool_file", "tool": "image_generation", "file_id": "..." }
     */
    private function extractFileIdFromConversation(array $data): string
    {
        // Check outputs array
        $outputs = $data['outputs'] ?? [];
        foreach ($outputs as $output) {
            // Check content parts of each output
            $content = $output['content'] ?? [];
            if (is_array($content)) {
                foreach ($content as $part) {
                    // tool_file type with image_generation tool
                    if (isset($part['type']) && $part['type'] === 'tool_file' && !empty($part['file_id'])) {
                        $this->logger->info('mistral_image', 'FOUND_FILE_ID', 'Found file_id in conversation output', [
                            'file_id' => $part['file_id'],
                            'tool'    => $part['tool'] ?? 'unknown',
                        ]);
                        return $part['file_id'];
                    }
                }
            }

            // Check message content for file references
            if (isset($output['message']['content']) && is_array($output['message']['content'])) {
                foreach ($output['message']['content'] as $part) {
                    if (isset($part['type']) && $part['type'] === 'tool_file' && !empty($part['file_id'])) {
                        return $part['file_id'];
                    }
                }
            }
        }

        // Check entries array (alternative response format)
        $entries = $data['entries'] ?? [];
        foreach ($entries as $entry) {
            $content = $entry['content'] ?? [];
            if (is_array($content)) {
                foreach ($content as $part) {
                    if (isset($part['type']) && $part['type'] === 'tool_file' && !empty($part['file_id'])) {
                        return $part['file_id'];
                    }
                }
            }
        }

        return '';
    }

    /**
     * Download generated image file via Mistral Files API and upload to media library.
     *
     * GET /v1/files/{file_id}/content
     *
     * @return array{attachment_id: int, url: string, prompt: string}|\WP_Error
     */
    private function downloadAndProcessFile(string $fileId, string $prompt): array|\WP_Error
    {
        $this->logger->debug('mistral_image', 'FILE_DOWNLOAD_START', 'Downloading generated image', [
            'file_id' => $fileId,
        ]);

        $url = self::API_BASE . '/files/' . urlencode($fileId) . '/content';

        // Use the same key that was used for the conversation request
        $downloadKey = $this->lastUsedKey ?: ($this->keyPool[0] ?? '');

        $response = wp_remote_get($url, [
            'timeout' => 60,
            'headers' => [
                'Authorization' => 'Bearer ' . $downloadKey,
                'Accept'        => '*/*',
            ],
        ]);

        if (is_wp_error($response)) {
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if ($code < 200 || $code >= 300 || empty($body)) {
            $this->logger->error('mistral_image', 'FILE_DOWNLOAD_FAIL', 'File download failed', [
                'file_id'   => $fileId,
                'http_code' => $code,
            ]);
            return new \WP_Error('file_download_failed', 'Failed to download image file: HTTP ' . $code);
        }

        // Upload raw binary to WordPress media library
        $base64Data = base64_encode($body);
        $attachmentId = $this->media->uploadFromBase64($base64Data, $prompt);

        if (is_wp_error($attachmentId)) {
            return $attachmentId;
        }

        $this->logger->info('mistral_image', 'FILE_UPLOAD_SUCCESS', 'Image uploaded to media library', [
            'file_id'       => $fileId,
            'attachment_id' => $attachmentId,
        ]);

        return [
            'attachment_id' => $attachmentId,
            'url'           => wp_get_attachment_url($attachmentId),
            'prompt'        => $prompt,
        ];
    }

    /**
     * Extract API error message from response.
     */
    private function extractApiError(?array $data, string $rawBody, int $code): string
    {
        if (is_array($data)) {
            if (isset($data['error']['message'])) {
                return (string) $data['error']['message'];
            }
            if (isset($data['message'])) {
                return (string) $data['message'];
            }
            if (isset($data['detail'])) {
                return is_string($data['detail']) ? $data['detail'] : wp_json_encode($data['detail']);
            }
        }
        return 'HTTP ' . $code . ': ' . substr($rawBody, 0, 200);
    }

    /**
     * Extract image URL from various response formats.
     */
    private function extractImageUrl(array $data): string
    {
        // Format 1: Standard chat response with URL in content
        if (isset($data['choices'][0]['message']['content'])) {
            $content = $data['choices'][0]['message']['content'];

            if (is_string($content)) {
                // Find URL in text
                if (preg_match('/(https?:\/\/[^\s<>"\']+)/i', $content, $matches)) {
                    return $matches[1];
                }
                // Check if content itself is URL
                if (filter_var(trim($content), FILTER_VALIDATE_URL)) {
                    return trim($content);
                }
            }

            // Multi-modal response
            if (is_array($content)) {
                foreach ($content as $part) {
                    if (isset($part['type']) && $part['type'] === 'image_url' && isset($part['image_url']['url'])) {
                        return $part['image_url']['url'];
                    }
                    if (isset($part['image_url']) && is_string($part['image_url'])) {
                        return $part['image_url'];
                    }
                }
            }
        }

        // Format 2: Direct data array
        if (isset($data['data'][0]['url'])) {
            return $data['data'][0]['url'];
        }

        // Format 3: Artifacts
        if (isset($data['artifacts'][0]['url'])) {
            return $data['artifacts'][0]['url'];
        }

        // Format 4: Base64
        if (isset($data['data'][0]['b64_json'])) {
            return 'data:image/png;base64,' . $data['data'][0]['b64_json'];
        }

        return '';
    }

    /**
     * Process base64 image data and upload to media library.
     *
     * @return array{attachment_id: int, url: string, prompt: string}|\WP_Error
     */
    private function processBase64Image(string $dataUrl, string $prompt): array|\WP_Error
    {
        // Extract base64 data
        if (preg_match('/^data:image\/\w+;base64,(.+)$/i', $dataUrl, $matches)) {
            $base64Data = $matches[1];
        } else {
            return new \WP_Error('invalid_data_url', 'Invalid base64 data URL');
        }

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

    /**
     * Process image URL and upload to media library.
     *
     * @return array{attachment_id: int, url: string, prompt: string}|\WP_Error
     */
    private function processImageUrl(string $imageUrl, string $prompt): array|\WP_Error
    {
        $result = $this->media->processGeneratedImage($imageUrl, $prompt);

        if (!$result['success']) {
            return new \WP_Error('upload_failed', $result['error'] ?? 'Image upload failed');
        }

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
        return 'mistral';
    }

    public function getPriority(): int
    {
        return 1;
    }
}
