<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Security;

defined('ABSPATH') || exit;

/**
 * Thin wrapper around the WordPress nonce API with plugin-scoped action names,
 * so CSRF protection is applied consistently across forms and AJAX endpoints.
 */
final class Nonces
{
    private const PREFIX = 'tse_cg_';

    public static function create(string $action): string
    {
        return wp_create_nonce(self::PREFIX . $action);
    }

    public static function verify(string $nonce, string $action): bool
    {
        return (bool) wp_verify_nonce($nonce, self::PREFIX . $action);
    }

    /**
     * Render a hidden nonce field for a form.
     */
    public static function field(string $action, string $name = '_tse_nonce'): string
    {
        return wp_nonce_field(self::PREFIX . $action, $name, true, false);
    }

    /**
     * Validate the nonce of an incoming AJAX request, terminating with 403 on
     * failure. Reads the nonce from the given request key.
     */
    public static function assertAjax(string $action, string $requestKey = 'nonce'): void
    {
        $nonce = isset($_REQUEST[$requestKey])
            ? sanitize_text_field(wp_unslash((string) $_REQUEST[$requestKey]))
            : '';

        if (!self::verify($nonce, $action)) {
            wp_send_json_error(['message' => 'Invalid or expired security token.'], 403);
        }
    }
}
