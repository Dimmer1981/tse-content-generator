<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Images\Providers;

// Note: No ABSPATH check - this file is loaded via require_once from trusted code

/**
 * Interface for image generation providers.
 */
interface ImageProviderInterface
{
    /**
     * Generate an image from a prompt.
     *
     * @param string $prompt The image generation prompt
     * @return array{attachment_id: int, url: string, prompt: string}|\WP_Error
     */
    public function generate(string $prompt): array|\WP_Error;

    /**
     * Check if the provider is properly configured.
     */
    public function isConfigured(): bool;

    /**
     * Get the provider name.
     */
    public function getName(): string;

    /**
     * Get the provider priority (lower = higher priority).
     */
    public function getPriority(): int;
}
