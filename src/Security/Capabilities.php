<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Security;

defined('ABSPATH') || exit;

/**
 * Single source of truth for the capability required to operate the plugin.
 *
 * Centralising the check keeps authorisation consistent across admin pages and
 * AJAX endpoints and makes it trivial to gate the plugin behind a custom role.
 */
final class Capabilities
{
    /** Capability required to manage tasks, keywords and settings. */
    public const MANAGE = 'manage_options';

    public static function canManage(): bool
    {
        return current_user_can(self::MANAGE);
    }

    /**
     * Abort the request with a 403 if the current user is not authorised.
     * Call at the top of every privileged admin/AJAX handler.
     */
    public static function assertCanManage(): void
    {
        if (!self::canManage()) {
            wp_die(
                esc_html__('You do not have permission to access this page.', 'tse-content-generator'),
                esc_html__('Forbidden', 'tse-content-generator'),
                ['response' => 403]
            );
        }
    }
}
