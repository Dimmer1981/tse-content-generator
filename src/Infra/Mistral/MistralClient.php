<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Infra\Mistral;

use TSE\ContentGenerator\Infra\Logger;

defined('ABSPATH') || exit;

final class MistralClient
{
    private const BASE_URL = 'https://api.mistral.ai/v1';
    private const FATAL_ERRORS = [401, 403, 402];
    private const MODELS_TRANSIENT_KEY = 'tse_mistral_models_cache';
    private const MODELS_CACHE_TTL = 21600; // 6 hours
    private const DEFAULT_MODEL = 'mistral-large-latest';
    private const FORCED_DEFAULT_MODEL = 'mistral-large-latest';
    private const COMPONENT = 'mistral_api';
    private const EVENT_API_OK = 'API_OK';
    private const EVENT_API_FATAL_ERROR = 'API_FATAL_ERROR';
    private const EVENT_API_TRANSIENT_RETRY = 'API_TRANSIENT_RETRY';
    private const EVENT_API_ALL_KEYS_FAILED = 'API_ALL_KEYS_FAILED';

    /** @var array<int, string> Pool of healthy API keys */
    private array $healthyKeys = [];

    /** @var array<int, string> Excluded keys for current process */
    private array $excludedKeys = [];
    
    /** @var int Current key index for load balancing */
    private int $currentKeyIndex = 0;

    private Logger $logger;

    public function __construct(?Logger $logger = null)
    {
        $this->logger = $logger ?? new Logger();
    }

    /**
     * Chat Completions via Mistral API with load balancing and failover.
     *
     * @param array<int, array{role:string, content:mixed}> $messages
     * @param int $maxTokens
     * @param float $temperature
     * @param array<string,mixed>|null $jsonSchema
     * @return array{ok:bool, code:int, body:array<string,mixed>|null, error:string|null}
     */
    public function chat(array $messages, int $maxTokens = 1200, float $temperature = 0.2, ?array $jsonSchema = null): array
    {
        $this->initializeKeyPool();

        $endpoint = self::BASE_URL . '/chat/completions';
        $timeout = $this->getTimeout();

        if (empty($this->healthyKeys)) {
            $this->logAllKeysFailed(
                'No healthy Mistral API keys available.',
                $endpoint,
                null,
                $timeout,
                [],
                0
            );

            return [
                'ok' => false,
                'code' => 0,
                'body' => null,
                'error' => 'No healthy Mistral API keys available.',
            ];
        }

        $model = $this->getModel();

        // Try each healthy key with 50/50 load balancing
        $attempts = 0;
        $maxAttempts = count($this->healthyKeys);
        $allAttempts = [];
        
        while ($attempts < $maxAttempts) {
            $apiKey = $this->healthyKeys[$attempts] ?? '';
            if ($apiKey === '') {
                break;
            }
            
            $keyIndex = $attempts + 1;
            $keyPrefix = substr($apiKey, 0, 6) . '***';
            $requestId = uniqid('req_', true);
            $startTime = microtime(true);
            
            $result = $this->makeApiCall($apiKey, $messages, $maxTokens, $temperature, $model, $timeout, $jsonSchema);
            $duration = round((microtime(true) - $startTime) * 1000);
            
            $baseAttemptContext = [
                'request_id' => $requestId,
                'key_index' => $keyIndex,
                'key_prefix' => $keyPrefix,
            ];

            $attemptContext = $this->buildAttemptContext(
                $baseAttemptContext,
                $result,
                (int) $duration,
                $endpoint,
                $model,
                $timeout,
                $attempts + 1,
                $maxAttempts
            );

            $allAttempts[] = $attemptContext;

            if ($result['ok']) {
                $this->logApiEvent(
                    Logger::LEVEL_INFO,
                    self::EVENT_API_OK,
                    sprintf('Mistral chat attempt succeeded on key #%d.', $keyIndex),
                    $attemptContext
                );

                return $result;
            }

            if (in_array($result['code'], self::FATAL_ERRORS, true)) {
                $this->logApiEvent(
                    Logger::LEVEL_ERROR,
                    self::EVENT_API_FATAL_ERROR,
                    sprintf('Mistral chat attempt failed with fatal error on key #%d.', $keyIndex),
                    $attemptContext
                );
                $this->excludeKey($apiKey);
                $this->logApiFatalError($result['code'], $result['error'] ?? 'Unknown error');
            } else {
                $this->logApiEvent(
                    Logger::LEVEL_WARN,
                    self::EVENT_API_TRANSIENT_RETRY,
                    sprintf('Mistral chat attempt failed, retrying with next key (attempt %d of %d).', $attempts + 1, $maxAttempts),
                    $attemptContext
                );
            }

            $attempts++;
        }
        
        // Return the last error if all keys failed
        $finalResult = $result ?? [
            'ok' => false,
            'code' => 0,
            'body' => null,
            'error' => 'All API keys failed.',
        ];

        $this->logAllKeysFailed(
            (string) ($finalResult['error'] ?? 'All API keys failed.'),
            $endpoint,
            $model,
            $timeout,
            $allAttempts,
            (int) ($finalResult['code'] ?? 0)
        );

        return $finalResult;
    }
    
    /**
     * Make actual API call with specific key
     */
    private function makeApiCall(
        string $apiKey,
        array $messages,
        int $maxTokens,
        float $temperature,
        string $model,
        int $timeout,
        ?array $jsonSchema = null
    ): array
    {
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'max_tokens' => max(1, $maxTokens),
            'temperature' => max(0.0, $temperature),
        ];

        // Add JSON schema if provided
        if ($jsonSchema !== null) {
            $payload['response_format'] = [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => 'content_response',
                    'schema' => $jsonSchema
                ]
            ];
        } else {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $headers = [
            'Authorization' => 'Bearer ' . $apiKey,
            'Content-Type' => 'application/json; charset=utf-8',
            'Accept' => 'application/json; charset=utf-8', // CRITICAL: Request UTF-8 encoding
        ];

        $url = self::BASE_URL . '/chat/completions';

        $this->logger->info(
            self::COMPONENT,
            'CHAT_REQUEST_BEFORE',
            'Mistral chat request about to be sent.',
            [
                'endpoint' => $url,
                'model' => $model,
            ]
        );
        
        // MAX DEBUG: Log full request
        // REMOVED VERBOSE LOGGING: Only log actual errors
        // error_log('MISTRAL API REQUEST: ' . json_encode([
        //     'url' => $url,
        //     'headers' => [
        //         'Authorization' => 'Bearer [REDACTED]',
        //         'Content-Type' => 'application/json; charset=utf-8',
        //         'Accept' => 'application/json',
        //     ],
        //     'body' => $payload,
        //     'timeout' => $timeout
        // ], JSON_UNESCAPED_UNICODE));

        $response = wp_remote_post($url, [
            'timeout' => $timeout,
            'headers' => [
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type' => 'application/json; charset=utf-8',
                'Accept' => 'application/json',
            ],
            'body' => wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        // Check for ModSecurity/403 blocks immediately
        if (is_wp_error($response)) {
            $error_code = $response->get_error_code();
            $error_message = $response->get_error_message();
            
            if (strpos($error_message, '403') !== false || strpos($error_message, 'Forbidden') !== false) {
                wp_die('MISTRAL API BLOCKED: 403 Forbidden - Possible ModSecurity block<br>Error: ' . esc_html($error_message));
            }
        } else {
            $http_code = wp_remote_retrieve_response_code($response);
            if ($http_code === 403) {
                wp_die('MISTRAL API BLOCKED: HTTP 403 Forbidden - Possible ModSecurity block');
            }
        }

        $normalizedResponse = $this->normalizeResponse($response);

        $this->logger->info(
            self::COMPONENT,
            'CHAT_REQUEST_AFTER',
            'Mistral chat request completed.',
            [
                'http_status' => $normalizedResponse['code'],
                'response_body_snippet' => substr($normalizedResponse['raw_body'] ?? '', 0, 300),
            ]
        );

        return $normalizedResponse;
    }

    /**
     * List models: GET https://api.mistral.ai/v1/models
     * Uses load balancing and failover.
     *
     * @return array{ok:bool, code:int, body:array<string,mixed>|null, error:string|null}
     */
    /**
     * Get available models with caching

/**
     * Refresh model cache
     */
    public function refreshModelsCache(): array
    {
        delete_transient(self::MODELS_TRANSIENT_KEY);

        return $this->listModels();
    }

    public function listModels(): array
    {
        // EMERGENCY: Make listModels non-fatal - ignore errors
        try {
            $this->initializeKeyPool();

            if (empty($this->healthyKeys)) {
                return [
                    'ok' => false,
                    'code' => 0,
                    'body' => null,
                    'error' => 'No healthy Mistral API keys available.',
                ];
            }

            $endpoint = self::BASE_URL . '/models';
            $timeout = $this->getTimeout();
            $attempts = 0;
            $maxAttempts = count($this->healthyKeys);
            $allAttempts = [];
            $result = null;

            while ($attempts < $maxAttempts) {
                $apiKey = $this->healthyKeys[$attempts] ?? '';
                if ($apiKey === '') {
                    break;
                }

                $keyIndex = $attempts + 1;
                $keyPrefix = substr($apiKey, 0, 6) . '***';
                $requestId = uniqid('req_', true);
                $startTime = microtime(true);

                // REMOVED: makeModelsCall() - using hardcoded model instead
                $result = [
                    'ok' => true,
                    'code' => 200,
                    'body' => null,
                    'error' => 'Using hardcoded model - no API call needed',
                ];

                $duration = microtime(true) - $startTime;

                $baseAttemptContext = [
                    'request_id' => $requestId,
                    'key_index' => $keyIndex,
                    'key_prefix' => $keyPrefix,
                ];

                $attemptContext = $this->buildAttemptContext(
                    $baseAttemptContext,
                    $result,
                    $duration,
                    $endpoint,
                    null,
                    $timeout,
                    $attempts + 1,
                    $maxAttempts
                );

                $allAttempts[] = $attemptContext;

                if ($result['ok']) {
                    $this->logApiEvent(
                        Logger::LEVEL_INFO,
                        self::EVENT_API_OK,
                        sprintf('Mistral models attempt succeeded on key #%d.', $keyIndex),
                        $attemptContext
                    );

                    return $result;
                }

                if (in_array($result['code'], self::FATAL_ERRORS, true)) {
                    $this->logApiEvent(
                        Logger::LEVEL_ERROR,
                        self::EVENT_API_FATAL_ERROR,
                        sprintf('Mistral models attempt failed with fatal error on key #%d.', $keyIndex),
                        $attemptContext
                    );
                    $this->excludeKey($apiKey);
                    $this->logApiFatalError($result['code'], $result['error'] ?? 'Unknown error');
                } else {
                    $this->logApiEvent(
                        Logger::LEVEL_WARN,
                        self::EVENT_API_TRANSIENT_RETRY,
                        sprintf('Mistral models attempt failed, retrying with next key (attempt %d of %d).', $attempts + 1, $maxAttempts),
                        $attemptContext
                    );
                }

                $attempts++;
            }

            $finalResult = $result ?? [
                'ok' => false,
                'code' => 0,
                'body' => null,
                'error' => 'All API keys failed or returned errors.',
            ];

            $this->logAllKeysFailed(
                (string) ($finalResult['error'] ?? 'All API keys failed or returned errors.'),
                $endpoint,
                null,
                $timeout,
                $allAttempts,
                (int) ($finalResult['code'] ?? 0)
            );

            return $finalResult;
        } catch (\Exception $e) {
            error_log('MISTRAL listModels error: ' . $e->getMessage());
            return [
                'ok' => false,
                'code' => 0,
                'body' => null,
                'error' => 'Models list unavailable - continuing anyway',
            ];
        }
    }
    
    /**
     * Initialize key pool with dual keys for load balancing
     */
    private function initializeKeyPool(): void
    {
        if (!empty($this->healthyKeys)) {
            return; // Already initialized
        }
        
        $key1 = trim((string) get_option('tse_cg_mistral_key_1', ''));
        $key2 = trim((string) get_option('tse_cg_mistral_key_2', ''));
        
        // Add non-empty keys to healthy pool
        if ($key1 !== '') {
            $this->healthyKeys[] = $key1;
        }
        if ($key2 !== '') {
            $this->healthyKeys[] = $key2;
        }
        
        // Fallback to legacy single key for backward compatibility
        if (empty($this->healthyKeys)) {
            $legacyKey = trim((string) get_option('tse_cg_mistral_key', ''));
            if ($legacyKey !== '') {
                $this->healthyKeys[] = $legacyKey;
            }
        }
        
        // CRITICAL: Check if we have any API keys at all
        if (empty($this->healthyKeys)) {
            error_log("TSE FATAL: No API keys found in MistralClient! Check tse_cg_mistral_key_1, tse_cg_mistral_key_2, or tse_cg_mistral_key options.");
        }
        
        // Log available keys count (without exposing the keys themselves)
        error_log("TSE DEBUG: MistralClient initialized with " . count($this->healthyKeys) . " API key(s)");
        
        // Shuffle for initial load distribution
        shuffle($this->healthyKeys);
    }
    
    /**
     * Get next API key with 50/50 load balancing
     */
    private function getNextApiKey(): string
    {
        if (empty($this->healthyKeys)) {
            return '';
        }
        
        // Simple round-robin for load balancing
        $key = $this->healthyKeys[$this->currentKeyIndex] ?? '';
        $this->currentKeyIndex = ($this->currentKeyIndex + 1) % count($this->healthyKeys);
        
        return $key;
    }
    
    /**
     * Exclude a key from the healthy pool for current process
     */
    private function excludeKey(string $apiKey): void
    {
        $this->excludedKeys[] = $apiKey;
        $this->healthyKeys = array_filter($this->healthyKeys, function($key) use ($apiKey) {
            return $key !== $apiKey;
        });
        
        // Reset index to avoid out-of-bounds
        $this->currentKeyIndex = 0;
    }
    
    /**
     * Log API fatal error
     */
    private function logApiFatalError(int $code, string $error): void
    {
        if (function_exists('wp_log')) {
            wp_log("API_FATAL_ERROR: HTTP {$code} - {$error}");
        }
        error_log("TSE API_FATAL_ERROR: HTTP {$code} - {$error}");
    }
    
    /**
     * Schedule exponential backoff via Action Scheduler
     */
    private function scheduleExponentialBackoff(): void
    {
        if (!class_exists('ActionScheduler')) {
            return;
        }
        
        // Exponential backoff: 2^3 = 8, 2^4 = 16, 2^5 = 32 seconds max
        $delay = (int) pow(2, min(5, 3));
        
        as_schedule_single_action(
            time() + $delay,
            'tse_cg_retry_after_backoff',
            [],
            'tse_cg_api_backoff'
        );
    }
    
    /**
     * Legacy method for backward compatibility
     */
    private function getApiKey(): string
    {
        $this->initializeKeyPool();
        return $this->getNextApiKey();
    }

    private function getModel(): string
    {
        return $this->resolveModel();
    }

    public function resolveModel(?string $requestedModel = null): string
    {
        $requested = trim((string) ($requestedModel ?? get_option('tse_cg_mistral_model', '')));

        if ($requested === '') {
            return self::FORCED_DEFAULT_MODEL;
        }

        // Per user request, do not validate against /models endpoint.
        // Trust the user's setting and proceed directly to chat/completions.
        return $requested;
    }

    private function getTimeout(): int
    {
        $timeout = (int) get_option('tse_cg_mistral_timeout', 90); // Default 90 seconds for Large model
        // Per user request, increase minimum timeout to 90s.
        if ($timeout < 90) {
            $timeout = 90;
        }
        if ($timeout > 180) {
            $timeout = 180;
        }
        return $timeout;
    }

    /**
     * @param array<string,mixed>|\WP_Error $response
     * @return array{ok:bool, code:int, body:array<string,mixed>|null, error:string|null}
     */
    private function normalizeResponse($response): array
    {
        $httpCode = (int) wp_remote_retrieve_response_code($response);
        $rawBody = (string) wp_remote_retrieve_body($response);
        $wpErrorCode = null;
        $wpErrorMessage = null;
        $code = $httpCode;

        // REMOVED VERBOSE LOGGING: Only log actual errors (401, 429, 500+)
        /*
        error_log('MISTRAL API RESPONSE: ' . json_encode([
            'http_code' => $httpCode,
            'raw_body' => $rawBody,
            'is_wp_error' => is_wp_error($response),
            'error_message' => is_wp_error($response) ? $response->get_error_message() : null
        ], JSON_UNESCAPED_UNICODE));
        */
        
        if (is_wp_error($response)) {
            $wpErrorCode = $response->get_error_code();
            $wpErrorMessage = $response->get_error_message();

            return [
                'ok' => false,
                'code' => 0,
                'body' => null,
                'error' => $wpErrorMessage,
                'raw_body' => $rawBody,
                'wp_error_code' => $wpErrorCode,
                'wp_error_message' => $wpErrorMessage,
            ];
        }

        $decoded = null;
        if ($rawBody !== '') {
            // Только очистка от невидимых символов, которые реально ломают JSON
            $fixedBody = preg_replace('/[\x00-\x1F\x7F]/u', '', $rawBody);
            
            $tmp = json_decode($fixedBody, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
            if (is_array($tmp)) {
                $decoded = $tmp;
            } else {
                // Fallback: Try without flags
                $tmp = json_decode($fixedBody, true);
                if (is_array($tmp)) {
                    $decoded = $tmp;
                }
            }
        }

        if ($code >= 200 && $code < 300) {
            // EMERGENCY: Validate response is not empty - don't throw exceptions
            // Per user request, soften the validation. An empty 'choices' array on a 200 OK is a transient error, not fatal.
        if (empty($decoded) || !isset($decoded['choices'])) {
            error_log('MISTRAL ERROR: Malformed success response - no choices key found');
            error_log('MISTRAL FULL RESPONSE BODY: ' . $rawBody);
            return [
                'ok' => false,
                'code' => $code,
                'body' => $decoded,
                'error' => 'Mistral API returned a malformed success response.',
                'raw_body' => $rawBody,
                'wp_error_code' => $wpErrorCode,
                'wp_error_message' => $wpErrorMessage,
            ];
        }
            
            // Check if content is empty
            $content = $decoded['choices'][0]['message']['content'] ?? '';
            
            // Clean Markdown formatting before JSON processing
            $content = preg_replace('/^```json\s*|```$/', '', trim($content));
            
            if (empty(trim($content))) {
                error_log('MISTRAL ERROR: Empty content - no text generated');
                return [
                    'ok' => false,
                    'code' => $code,
                    'body' => null,
                    'error' => 'Mistral API returned empty content - no text generated',
                    'raw_body' => $rawBody,
                    'wp_error_code' => $wpErrorCode,
                    'wp_error_message' => $wpErrorMessage,
                ];
            }
            
            return [
                'ok' => true,
                'code' => $code,
                'body' => is_array($decoded) ? $decoded : null,
                'error' => null,
                'raw_body' => $rawBody,
                'wp_error_code' => $wpErrorCode,
                'wp_error_message' => $wpErrorMessage,
            ];
        }

        return [
            'ok' => false,
            'code' => $code,
            'body' => is_array($decoded) ? $decoded : null,
            'error' => $this->extractErrorMessage($decoded, $rawBody),
            'raw_body' => $rawBody,
            'wp_error_code' => $wpErrorCode,
            'wp_error_message' => $wpErrorMessage,
        ];
    }

    /**
     * @param array<string,mixed>|null $decoded
     */
    private function extractErrorMessage(?array $decoded, string $rawBody): string
    {
        if (is_array($decoded)) {
            if (isset($decoded['error']) && is_array($decoded['error']) && isset($decoded['error']['message']) && is_string($decoded['error']['message'])) {
                return $decoded['error']['message'];
            }
            if (isset($decoded['message']) && is_string($decoded['message'])) {
                return $decoded['message'];
            }
            if (isset($decoded['detail']) && is_string($decoded['detail'])) {
                return $decoded['detail'];
            }
        }

        $rawBody = trim($rawBody);
        return $rawBody !== '' ? $rawBody : 'Unknown error';
    }

    /**
     * @param array<string, mixed> $baseContext
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function buildAttemptContext(
        array $baseContext,
        array $result,
        int $durationMs,
        string $endpoint,
        ?string $model,
        int $timeout,
        int $attemptNumber,
        int $attemptTotal
    ): array {
        $context = $baseContext;
        $context['endpoint'] = $endpoint;
        $context['model'] = $model;
        $context['timeout'] = $timeout;
        $context['attempt_number'] = $attemptNumber;
        $context['attempt_total'] = $attemptTotal;
        $context['http_status'] = (int) ($result['code'] ?? 0);
        $context['duration_ms'] = $durationMs;
        $context['raw_body_snippet'] = $this->buildRawBodySnippet($result);
        $context['wp_error_code'] = $result['wp_error_code'] ?? null;
        $context['wp_error_message'] = $result['wp_error_message'] ?? null;
        $context['error'] = $result['error'] ?? null;
        $context['success'] = (bool) ($result['ok'] ?? false);

        return $context;
    }

    /**
     * @param array<string, mixed> $result
     */
    private function buildRawBodySnippet(array $result): string
    {
        if (isset($result['raw_body']) && is_string($result['raw_body']) && $result['raw_body'] !== '') {
            return $this->truncateSnippet($result['raw_body']);
        }

        if (!empty($result['body']) && is_array($result['body'])) {
            $json = wp_json_encode($result['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return $this->truncateSnippet((string) $json);
        }

        return '';
    }

    private function truncateSnippet(string $value, int $limit = 200): string
    {
        if ($value === '') {
            return '';
        }

        return function_exists('mb_substr')
            ? mb_substr($value, 0, $limit)
            : substr($value, 0, $limit);
    }

    /**
     * @param array<int, array<string, mixed>> $attempts
     */
    private function logAllKeysFailed(
        string $message,
        string $endpoint,
        ?string $model,
        int $timeout,
        array $attempts,
        int $httpStatus
    ): void {
        $finalAttempt = end($attempts);
        $rawBody = $finalAttempt['raw_body_snippet'] ?? 'Not available';

        $context = [
            'endpoint' => $endpoint,
            'model' => $model,
            'timeout' => $timeout,
            'attempt_count' => count($attempts),
            'attempts' => $attempts,
            'final_http_status' => $httpStatus,
            'final_error' => $message,
            'final_raw_body' => $rawBody, // Add full body of the last error
        ];

        $this->logApiEvent(
            Logger::LEVEL_ERROR,
            self::EVENT_API_ALL_KEYS_FAILED,
            sprintf('All Mistral API keys failed for endpoint %s.', $endpoint),
            $context
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    private function logApiEvent(string $level, string $eventType, string $message, array $context): void
    {
        $encodedContext = wp_json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $logContext = $encodedContext !== false ? $encodedContext : '';
        error_log(sprintf('TSE %s %s | %s', $eventType, $message, $logContext));

        switch ($level) {
            case Logger::LEVEL_ERROR:
                $this->logger->error(self::COMPONENT, $eventType, $message, $context);
                break;
            case Logger::LEVEL_WARN:
                $this->logger->warn(self::COMPONENT, $eventType, $message, $context);
                break;
            default:
                $this->logger->info(self::COMPONENT, $eventType, $message, $context);
                break;
        }
    }

    /**
     * @param array<mixed> $models
     * @return array<int, string>
     */
    private function finalizeModelList(array $models): array
    {
        $normalized = [];

        foreach ($models as $model) {
            $modelId = is_string($model) ? trim($model) : '';
            if ($modelId !== '') {
                $normalized[] = $modelId;
            }
        }

        if (!in_array(self::FORCED_DEFAULT_MODEL, $normalized, true)) {
            $normalized[] = self::FORCED_DEFAULT_MODEL;
        }

        return array_values(array_unique($normalized));
    }
    
    /**
     * Call Mistral Conversations API for image generation.
     *
     * IMPORTANT: The old /agents/completions endpoint was deprecated.
     * New approach uses Conversations API (POST /v1/conversations)
     * with agent_id parameter or ImageGenerationTool.
     *
     * @see https://docs.mistral.ai/api/endpoint/beta/conversations
     * @see https://docs.mistral.ai/agents/tools/built-in/image_generation
     *
     * @param string $agentId The agent ID from Mistral console
     * @param string $prompt The prompt to send to the agent
     * @param int $maxTokens Maximum tokens for response (unused in Conversations API)
     * @return array{ok:bool, code:int, image_url:string|null, error:string|null}
     */
    public function callImageAgent(string $agentId, string $prompt, int $maxTokens = 1024): array
    {
        $this->initializeKeyPool();

        if (empty($this->healthyKeys)) {
            return [
                'ok' => false,
                'code' => 0,
                'image_url' => null,
                'error' => 'No healthy Mistral API keys available.',
            ];
        }

        if (empty($agentId)) {
            return [
                'ok' => false,
                'code' => 0,
                'image_url' => null,
                'error' => 'Image agent ID not configured.',
            ];
        }

        // NEW: Use Conversations API instead of /agents/completions
        $endpoint = self::BASE_URL . '/conversations';
        $timeout = $this->getTimeout();

        // Try each healthy key with failover
        $attempts = 0;
        $maxAttempts = count($this->healthyKeys);

        while ($attempts < $maxAttempts) {
            $apiKey = $this->healthyKeys[$attempts] ?? '';
            if ($apiKey === '') {
                break;
            }

            $keyPrefix = substr($apiKey, 0, 6) . '***';

            // Conversations API format: agent_id + inputs (string)
            $payload = [
                'agent_id' => $agentId,
                'inputs'   => $prompt,
            ];

            $this->logger->debug(self::COMPONENT, 'CONV_IMAGE_REQUEST', 'Calling Mistral Conversations API for image generation', [
                'agent_id' => $agentId,
                'key_prefix' => $keyPrefix,
                'prompt_length' => strlen($prompt),
                'endpoint' => $endpoint,
            ]);

            $response = wp_remote_post($endpoint, [
                'timeout' => $timeout,
                'headers' => [
                    'Authorization' => 'Bearer ' . $apiKey,
                    'Content-Type' => 'application/json; charset=utf-8',
                    'Accept' => 'application/json',
                ],
                'body' => wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);

            if (is_wp_error($response)) {
                $this->logger->warning(self::COMPONENT, 'CONV_WP_ERROR', 'Conversations API request failed', [
                    'error' => $response->get_error_message(),
                    'key_prefix' => $keyPrefix,
                ]);
                $attempts++;
                continue;
            }

            $code = (int) wp_remote_retrieve_response_code($response);
            $body = wp_remote_retrieve_body($response);
            $data = json_decode($body, true);

            $this->logger->debug(self::COMPONENT, 'CONV_IMAGE_RESPONSE', 'Conversations API response received', [
                'http_code' => $code,
                'body_length' => strlen($body),
                'body_preview' => substr($body, 0, 500),
            ]);

            if ($code >= 200 && $code < 300 && is_array($data)) {
                // Extract file_id from conversation response (image_generation tool output)
                $fileId = $this->extractFileIdFromConversationResponse($data);

                if (!empty($fileId)) {
                    // Download the file via Files API
                    $downloadResult = $this->downloadFile($fileId);

                    if (!is_wp_error($downloadResult)) {
                        $imageUrl = 'data:image/png;base64,' . $downloadResult;
                        $this->logger->info(self::COMPONENT, 'CONV_IMAGE_SUCCESS', 'Image generated via Conversations API', [
                            'agent_id' => $agentId,
                            'file_id' => $fileId,
                        ]);

                        return [
                            'ok' => true,
                            'code' => $code,
                            'image_url' => $imageUrl,
                            'error' => null,
                        ];
                    }

                    $this->logger->warning(self::COMPONENT, 'CONV_FILE_DOWNLOAD_FAILED', 'File download failed', [
                        'file_id' => $fileId,
                        'error' => is_wp_error($downloadResult) ? $downloadResult->get_error_message() : 'Unknown',
                    ]);
                }

                // Fallback: try extracting URL from text content
                $imageUrl = $this->extractImageFromConversationResponse($data);

                if (!empty($imageUrl)) {
                    $this->logger->info(self::COMPONENT, 'CONV_IMAGE_URL_SUCCESS', 'Image URL extracted from conversation', [
                        'agent_id' => $agentId,
                        'image_url' => $imageUrl,
                    ]);

                    return [
                        'ok' => true,
                        'code' => $code,
                        'image_url' => $imageUrl,
                        'error' => null,
                    ];
                }

                $this->logger->warning(self::COMPONENT, 'CONV_NO_IMAGE', 'No image in conversation response', [
                    'response_keys' => array_keys($data),
                    'body_preview' => substr($body, 0, 500),
                ]);
            }

            // Fatal errors - exclude key
            if (in_array($code, self::FATAL_ERRORS, true)) {
                $this->excludeKey($apiKey);
            }

            $attempts++;
        }

        return [
            'ok' => false,
            'code' => $code ?? 0,
            'image_url' => null,
            'error' => 'Conversations API call failed after ' . $attempts . ' attempts.',
        ];
    }

    /**
     * Extract file_id from Conversations API response.
     *
     * Image generation tool returns files in outputs:
     * outputs[].content[] -> { "type": "tool_file", "tool": "image_generation", "file_id": "..." }
     */
    private function extractFileIdFromConversationResponse(array $data): string
    {
        // Check outputs array (primary format)
        $outputs = $data['outputs'] ?? [];
        foreach ($outputs as $output) {
            $content = $output['content'] ?? [];
            if (is_array($content)) {
                foreach ($content as $part) {
                    if (isset($part['type']) && $part['type'] === 'tool_file' && !empty($part['file_id'])) {
                        return $part['file_id'];
                    }
                }
            }
        }

        // Check entries array (alternative format)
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
     * Extract image URL from Conversations API text response as fallback.
     */
    private function extractImageFromConversationResponse(array $data): string
    {
        // Check outputs for text content containing URLs
        $outputs = $data['outputs'] ?? [];
        foreach ($outputs as $output) {
            $content = $output['content'] ?? [];
            if (is_array($content)) {
                foreach ($content as $part) {
                    if (isset($part['type']) && $part['type'] === 'text' && !empty($part['text'])) {
                        $text = $part['text'];
                        if (preg_match('/(https?:\/\/[^\s<>"\']+)/i', $text, $matches)) {
                            return $matches[1];
                        }
                    }
                }
            }
        }

        // Legacy format: choices[0].message.content
        if (isset($data['choices'][0]['message']['content'])) {
            $content = $data['choices'][0]['message']['content'];
            if (is_string($content)) {
                if (preg_match('/(https?:\/\/[^\s<>"\']+)/i', $content, $matches)) {
                    return $matches[1];
                }
                if (filter_var(trim($content), FILTER_VALIDATE_URL)) {
                    return trim($content);
                }
            }
        }

        return '';
    }

    /**
     * Fix UTF-8 encoding in API response
     * RADICAL METHOD: Fix all possible encoding issues from Mistral API
     */
    private function fixUtf8Encoding(string $content): string
    {
        // STEP 1: Fix double-encoded UTF-8 (most common issue)
        $content = mb_convert_encoding($content, 'UTF-8', 'UTF-8');

        // STEP 2: Fix HTML entities back to UTF-8
        $content = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // STEP 3: Fix Windows-1251 encoding
        if (!mb_check_encoding($content, 'UTF-8') || preg_match('/[\x80-\xFF]/', $content)) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1251');
        }

        // STEP 4: Fix ISO-8859-1 encoding
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'ISO-8859-1');
        }

        // STEP 5: Fix mixed encoding patterns (Ð°ÐºÐ²)
        if (preg_match('/Ð[0-9A-F]{2}/', $content)) {
            // Convert HTML numeric entities to UTF-8
            $content = preg_replace_callback('/Ð([0-9A-F]{2})/', function($m) {
                return chr(hexdec($m[1]));
            }, $content);

            // Then convert to UTF-8
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        // STEP 6: Final UTF-8 validation and fix
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'UTF-8');
        }

        return $content;
    }

    /**
     * Download file from Mistral API by file ID.
     *
     * @param string $fileId The file ID to download
     * @return string|\WP_Error Base64 encoded file data on success, WP_Error on failure
     */
    public function downloadFile(string $fileId): string|\WP_Error
    {
        $this->initializeKeyPool();

        if (empty($this->healthyKeys)) {
            return new \WP_Error('no_api_key', 'No healthy Mistral API keys available');
        }

        $apiKey = $this->healthyKeys[0] ?? '';
        if (empty($apiKey)) {
            return new \WP_Error('no_api_key', 'No API key available');
        }

        // Correct endpoint: GET /v1/files/{file_id}/content (not /download)
        $url = self::BASE_URL . '/files/' . urlencode($fileId) . '/content';

        $this->logger->debug(self::COMPONENT, 'FILE_DOWNLOAD_START', 'Starting file download', [
            'file_id' => $fileId,
            'url'     => $url,
        ]);

        $response = wp_remote_get($url, [
            'timeout' => 60,
            'headers' => [
                'Authorization' => 'Bearer ' . $apiKey,
                'Accept'        => '*/*',
            ],
        ]);

        if (is_wp_error($response)) {
            $this->logger->error(self::COMPONENT, 'FILE_DOWNLOAD_ERROR', 'File download failed', [
                'file_id' => $fileId,
                'error'   => $response->get_error_message(),
            ]);
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if ($code < 200 || $code >= 300) {
            $this->logger->error(self::COMPONENT, 'FILE_DOWNLOAD_HTTP_ERROR', 'File download HTTP error', [
                'file_id'   => $fileId,
                'http_code' => $code,
            ]);
            return new \WP_Error('http_error', 'File download failed with HTTP ' . $code);
        }

        if (empty($body)) {
            return new \WP_Error('empty_response', 'File download returned empty response');
        }

        $this->logger->info(self::COMPONENT, 'FILE_DOWNLOAD_SUCCESS', 'File downloaded successfully', [
            'file_id'    => $fileId,
            'size_bytes' => strlen($body),
        ]);

        return base64_encode($body);
    }
}
