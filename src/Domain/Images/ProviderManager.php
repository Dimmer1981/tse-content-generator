<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Images;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Infra\Logger;

/**
 * Manages image generation providers with fallback and quota tracking.
 */
final class ProviderManager
{
    /** @var object[] */
    private array $providers = [];

    private QuotaTracker $quota;
    private Logger $logger;

    private const PROVIDER_FILES = [
        'MistralFluxProvider'  => '/Domain/Images/Providers/MistralFluxProvider.php',
        'CloudflareProvider'   => '/Domain/Images/Providers/CloudflareProvider.php',
        'PuterProvider'        => '/Domain/Images/Providers/PuterProvider.php',
        'FalProxyProvider'     => '/Domain/Images/Providers/FalProxyProvider.php',
        'BytezProvider'        => '/Domain/Images/Providers/BytezProvider.php',
        'FalAiProvider'        => '/Domain/Images/Providers/FalAiProvider.php',
        'StableHordeProvider'  => '/Domain/Images/Providers/StableHordeProvider.php',
        'PexelsProvider'       => '/Domain/Images/Providers/PexelsProvider.php',
        'PixabayProvider'      => '/Domain/Images/Providers/PixabayProvider.php',
        'UnsplashProvider'     => '/Domain/Images/Providers/UnsplashProvider.php',
    ];

    /**
     * Maps provider class short name → WP option key suffix.
     * Used for tse_image_provider_{key}_enabled options.
     * FalProxyProvider and FalAiProvider share getName()='fal', so we need class-based mapping.
     */
    private const PROVIDER_OPTION_MAP = [
        'MistralFluxProvider'  => 'mistral',
        'CloudflareProvider'   => 'cloudflare',
        'PuterProvider'        => 'puter',
        'FalProxyProvider'     => 'fal_proxy',
        'BytezProvider'        => 'bytez',
        'FalAiProvider'        => 'fal',
        'StableHordeProvider'  => 'horde',
        'PexelsProvider'       => 'pexels',
        'PixabayProvider'      => 'pixabay',
        'UnsplashProvider'     => 'unsplash',
    ];

    public function __construct(?Logger $logger = null)
    {
        $this->quota = new QuotaTracker();
        $this->logger = $logger ?? new Logger();

        $this->providers = [];
        $srcDir = dirname(__DIR__, 2); // src/

        $this->logger->debug('image_provider', 'PROVIDER_MANAGER_INIT', 'Initializing ProviderManager', [
            'src_dir'         => $srcDir,
            'ABSPATH_defined' => defined('ABSPATH') ? 'YES' : 'NO',
            'ABSPATH_value'   => defined('ABSPATH') ? ABSPATH : 'N/A',
        ]);

        // CRITICAL: Load dependencies FIRST
        $dependencies = [
            '/Domain/Images/Providers/ImageProviderInterface.php',
            '/Domain/Services/MediaProcessor.php',
            '/Infra/Mistral/MistralClient.php',
            '/Domain/Images/KeywordTranslator.php',
        ];

        foreach ($dependencies as $depPath) {
            $fullPath = $srcDir . $depPath;
            if (file_exists($fullPath)) {
                require_once $fullPath;
            }
        }

        $interfaceExists = interface_exists('TSE\\ContentGenerator\\Domain\\Images\\Providers\\ImageProviderInterface', false);
        $this->logger->debug('image_provider', 'DEPENDENCIES_LOADED', 'Dependencies load result', [
            'interface_exists'       => $interfaceExists ? 'YES' : 'NO',
            'MediaProcessor_exists'  => class_exists('TSE\\ContentGenerator\\Domain\\Services\\MediaProcessor', false) ? 'YES' : 'NO',
            'MistralClient_exists'   => class_exists('TSE\\ContentGenerator\\Infra\\Mistral\\MistralClient', false) ? 'YES' : 'NO',
        ]);

        foreach (self::PROVIDER_FILES as $shortName => $relPath) {
            $filePath = $srcDir . $relPath;
            $className = 'TSE\\ContentGenerator\\Domain\\Images\\Providers\\' . $shortName;
            $fileExists = file_exists($filePath);

            $this->logger->debug('image_provider', 'PROVIDER_FILE_CHECK', "Checking provider file: {$shortName}", [
                'short_name'  => $shortName,
                'file_path'   => $filePath,
                'file_exists' => $fileExists ? 'YES' : 'NO',
            ]);

            if ($fileExists) {
                // Clear error state
                error_clear_last();

                // Capture errors during require
                $errorBefore = error_get_last();
                @require_once $filePath;
                $errorAfter = error_get_last();

                $loadError = null;
                if ($errorAfter && $errorAfter !== $errorBefore) {
                    $loadError = $errorAfter['message'] ?? 'Unknown error';
                }

                $classExists = class_exists($className, false);

                $this->logger->debug('image_provider', 'PROVIDER_CLASS_CHECK', "Checking class: {$shortName}", [
                    'class_name'   => $className,
                    'class_exists' => $classExists ? 'YES' : 'NO',
                    'load_error'   => $loadError,
                ]);

                if ($classExists) {
                    try {
                        $provider = new $className($this->logger);
                        $isConfigured = $provider->isConfigured();

                        $this->logger->info('image_provider', 'PROVIDER_LOADED', "Provider loaded: {$shortName}", [
                            'provider'      => $provider->getName(),
                            'priority'      => $provider->getPriority(),
                            'is_configured' => $isConfigured ? 'YES' : 'NO',
                        ]);

                        $this->providers[] = $provider;
                    } catch (\Throwable $e) {
                        $this->logger->error('image_provider', 'PROVIDER_INSTANTIATION_FAILED', "Failed to create: {$shortName}", [
                            'error' => $e->getMessage(),
                        ]);
                    }
                } else {
                    // Try to understand WHY class doesn't exist
                    $fileContent = file_get_contents($filePath);
                    $hasClass = preg_match('/class\s+' . $shortName . '\s/i', $fileContent);
                    $hasNamespace = preg_match('/namespace\s+TSE/', $fileContent);

                    $this->logger->error('image_provider', 'CLASS_NOT_DEFINED', "Class not defined after require: {$shortName}", [
                        'file_size'      => filesize($filePath),
                        'has_class_def'  => $hasClass ? 'YES' : 'NO',
                        'has_namespace'  => $hasNamespace ? 'YES' : 'NO',
                        'php_version'    => PHP_VERSION,
                    ]);
                }
            } else {
                $this->logger->warning('image_provider', 'PROVIDER_FILE_MISSING', "Provider file NOT found: {$shortName}", [
                    'file_path' => $filePath,
                ]);
            }
        }

        // Sort by priority (lower = higher priority)
        if (!empty($this->providers)) {
            usort($this->providers, function ($a, $b) {
                return $a->getPriority() <=> $b->getPriority();
            });
        }

        $this->logger->info('image_provider', 'PROVIDER_MANAGER_READY', 'ProviderManager initialized', [
            'providers_count' => count($this->providers),
            'providers'       => array_map(fn($p) => $p->getName(), $this->providers),
        ]);
    }

    /**
     * Maximum retries per provider for transient errors.
     */
    private const MAX_RETRIES = 1;

    /**
     * Delay in seconds before retry.
     */
    private const RETRY_DELAY = 3;

    /**
     * Generate an image using available providers with fallback.
     * Includes 1 retry per provider for transient errors (429, 5xx, timeouts).
     *
     * @param string $prompt The image generation prompt
     * @return array{attachment_id: int, url: string, prompt: string, provider: string}|\WP_Error
     */
    public function generateImage(string $prompt): array|\WP_Error
    {
        if (empty(trim($prompt))) {
            return new \WP_Error('empty_prompt', 'Image prompt is empty');
        }

        if (empty($this->providers)) {
            return new \WP_Error('no_providers', 'No image providers available');
        }

        $errors = [];
        $activeProviderNames = [];
        $lastResult = null;
        $lastActiveProvider = null;

        foreach ($this->providers as $provider) {
            $providerName = $provider->getName();

            // Check if provider is configured
            if (!$provider->isConfigured()) {
                $this->logger->debug('image_provider', 'PROVIDER_NOT_CONFIGURED', 'Provider not configured, skipping', [
                    'provider' => $providerName,
                ]);
                continue;
            }

            // Check if provider is enabled by user (toggle)
            $optionKey = $this->getProviderOptionKey($provider);
            if (!get_option('tse_image_provider_' . $optionKey . '_enabled', true)) {
                $this->logger->debug('image_provider', 'PROVIDER_DISABLED', 'Provider disabled by user, skipping', [
                    'provider'   => $providerName,
                    'option_key' => $optionKey,
                ]);
                continue;
            }

            // Check quota
            if (!$this->quota->hasQuota($providerName)) {
                $this->logger->warning('image_provider', 'PROVIDER_QUOTA_EXCEEDED', 'Provider quota exceeded, skipping', [
                    'provider' => $providerName,
                    'stats'    => $this->quota->getStats()[$providerName] ?? [],
                ]);
                $errors[] = "{$providerName}: Quota exceeded";
                continue;
            }

            // Track this provider as active (passed all checks)
            $activeProviderNames[] = $providerName;
            $lastActiveProvider = $provider;

            // Attempt generation with retry for transient errors
            for ($attempt = 0; $attempt <= self::MAX_RETRIES; $attempt++) {
                $this->logger->info('image_provider', 'PROVIDER_ATTEMPT', 'Attempting image generation with provider', [
                    'provider'      => $providerName,
                    'attempt'       => $attempt + 1,
                    'prompt_length' => strlen($prompt),
                ]);

                $result = $provider->generate($prompt);

                if (!is_wp_error($result) && isset($result['attachment_id']) && $result['attachment_id'] > 0) {
                    // Record quota usage
                    $this->quota->record($providerName);

                    $this->logger->info('image_provider', 'PROVIDER_SUCCESS', 'Image generated successfully', [
                        'provider'      => $providerName,
                        'attachment_id' => $result['attachment_id'],
                        'attempt'       => $attempt + 1,
                    ]);

                    $result['provider'] = $providerName;
                    return $result;
                }

                $errorMessage = is_wp_error($result) ? $result->get_error_message() : 'Unknown error';

                // Check if error is transient (worth retrying)
                $isTransient = $this->isTransientError($errorMessage);

                if ($isTransient && $attempt < self::MAX_RETRIES) {
                    $this->logger->warning('image_provider', 'PROVIDER_RETRY', 'Transient error, retrying after delay', [
                        'provider' => $providerName,
                        'error'    => $errorMessage,
                        'attempt'  => $attempt + 1,
                        'delay_s'  => self::RETRY_DELAY,
                    ]);
                    sleep(self::RETRY_DELAY);
                    continue;
                }

                // Non-transient or max retries reached — move to next provider
                $this->logger->warning('image_provider', 'PROVIDER_FAILED', 'Provider failed, trying next', [
                    'provider'   => $providerName,
                    'error'      => $errorMessage,
                    'attempts'   => $attempt + 1,
                    'is_transient' => $isTransient,
                ]);
                $errors[] = "{$providerName}: {$errorMessage}";
                $lastResult = $result;
                break;
            }
        }

        // Check for Mistral-only 429 — limited exponential backoff (max 3 attempts, max 10s per delay)
        // Prevents blocking PHP worker for minutes; Action Scheduler will retry the task later.
        $isMistralOnly = count($activeProviderNames) === 1 && $activeProviderNames[0] === 'mistral';
        $lastHttpCode = is_wp_error($lastResult) ? (int) ($lastResult->get_error_data()['http_code'] ?? 0) : 0;

        if ($isMistralOnly && $lastHttpCode === 429 && $lastActiveProvider !== null) {
            $maxBackoffAttempts = 3;
            $maxDelay = 10; // seconds

            $this->logger->info('image_provider', 'MISTRAL_429_BACKOFF_START',
                'Mistral is sole active provider with 429 — entering limited backoff', [
                    'prompt_length'      => strlen($prompt),
                    'max_attempts'       => $maxBackoffAttempts,
                    'max_delay_per_step' => $maxDelay,
                ]);

            for ($backoffAttempt = 0; $backoffAttempt < $maxBackoffAttempts; $backoffAttempt++) {
                $delay = min((int) pow(2, $backoffAttempt + 1), $maxDelay); // 2, 4, 8 (capped at 10)

                $this->logger->info('image_provider', 'MISTRAL_429_BACKOFF_WAIT',
                    "Backoff waiting {$delay}s before attempt " . ($backoffAttempt + 1), [
                        'attempt' => $backoffAttempt + 1,
                        'delay_s' => $delay,
                    ]);

                sleep($delay);

                $result = $lastActiveProvider->generate($prompt);

                if (!is_wp_error($result) && isset($result['attachment_id']) && $result['attachment_id'] > 0) {
                    $this->quota->record('mistral');

                    $this->logger->info('image_provider', 'MISTRAL_429_BACKOFF_SUCCESS',
                        'Image generated after exponential backoff', [
                            'provider'       => 'mistral',
                            'attachment_id'  => $result['attachment_id'],
                            'total_attempts' => $backoffAttempt + 1,
                        ]);

                    $result['provider'] = 'mistral';
                    return $result;
                }

                $errorMessage = is_wp_error($result) ? $result->get_error_message() : 'Unknown error';
                $httpCode = is_wp_error($result) ? (int) ($result->get_error_data()['http_code'] ?? 0) : 0;

                // Abort on non-429 errors
                if ($httpCode !== 429) {
                    $this->logger->warning('image_provider', 'MISTRAL_429_BACKOFF_ABORT',
                        'Non-429 error during backoff, aborting', [
                            'http_code' => $httpCode,
                            'error'     => $errorMessage,
                            'attempt'   => $backoffAttempt + 1,
                        ]);

                    return new \WP_Error('mistral_backoff_failed',
                        "Mistral backoff failed after " . ($backoffAttempt + 1) . " attempts: {$errorMessage}",
                        ['http_code' => $httpCode]);
                }

                $this->logger->warning('image_provider', 'MISTRAL_429_BACKOFF_CONTINUE',
                    'Still 429, continuing backoff', [
                        'attempt' => $backoffAttempt + 1,
                        'error'   => $errorMessage,
                    ]);
            }

            // All backoff attempts exhausted — fail fast, let Action Scheduler retry later
            $this->logger->warning('image_provider', 'MISTRAL_429_BACKOFF_EXHAUSTED',
                "Mistral rate limit persists after {$maxBackoffAttempts} backoff attempts — giving up for now", [
                    'total_attempts' => $maxBackoffAttempts,
                ]);

            return new \WP_Error('rate_limit_exhausted',
                "Mistral image rate limit after {$maxBackoffAttempts} backoff attempts. Task will continue without image.",
                ['http_code' => 429, 'retryable' => true]);
        }

        // All providers failed (no Mistral-only 429 backoff applicable)
        $this->logger->error('image_provider', 'ALL_PROVIDERS_FAILED', 'All image providers failed', [
            'prompt_length'  => strlen($prompt),
            'errors'         => $errors,
            'active_count'   => count($activeProviderNames),
            'last_http_code' => $lastHttpCode,
        ]);

        return new \WP_Error('all_providers_failed', 'All image providers failed: ' . implode('; ', $errors));
    }

    /**
     * Get the WP option key suffix for a provider (class-based to disambiguate FalProxy vs FalAi).
     */
    private function getProviderOptionKey(object $provider): string
    {
        $class = get_class($provider);
        $shortClass = substr(strrchr($class, '\\'), 1) ?: $class;
        return self::PROVIDER_OPTION_MAP[$shortClass] ?? $provider->getName();
    }

    /**
     * Check if an error message indicates a transient (retryable) failure.
     */
    private function isTransientError(string $errorMessage): bool
    {
        $transientPatterns = [
            '429',
            'rate limit',
            'too many requests',
            'timeout',
            'timed out',
            '500',
            '502',
            '503',
            '504',
            'temporarily unavailable',
            'service unavailable',
            'connection reset',
            'connection refused',
            'curl error',
        ];

        $lower = strtolower($errorMessage);
        foreach ($transientPatterns as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get quota statistics for all providers.
     *
     * @return array<string, array{used: int, limit: int|null, remaining: int|null}>
     */
    public function getQuotaStats(): array
    {
        return $this->quota->getStats();
    }

    /**
     * Get list of configured providers with enabled status.
     *
     * @return array<string, array{configured: bool, enabled: bool, option_key: string}>
     */
    public function getProviderStatus(): array
    {
        $status = [
            'mistral'    => ['configured' => false, 'enabled' => true, 'option_key' => 'mistral'],
            'cloudflare' => ['configured' => false, 'enabled' => true, 'option_key' => 'cloudflare'],
            'puter'      => ['configured' => false, 'enabled' => true, 'option_key' => 'puter'],
            'fal'        => ['configured' => false, 'enabled' => true, 'option_key' => 'fal'],
            'bytez'      => ['configured' => false, 'enabled' => true, 'option_key' => 'bytez'],
            'horde'      => ['configured' => false, 'enabled' => true, 'option_key' => 'horde'],
        ];

        foreach ($this->providers as $provider) {
            $name = $provider->getName();
            $optionKey = $this->getProviderOptionKey($provider);
            $status[$name] = [
                'configured' => $provider->isConfigured(),
                'enabled'    => (bool) get_option('tse_image_provider_' . $optionKey . '_enabled', true),
                'option_key' => $optionKey,
            ];
        }

        return $status;
    }
}
