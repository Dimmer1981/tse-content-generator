<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Admin\Notices;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Infra\ActionScheduler\ActionSchedulerGuard;

final class ActionSchedulerNotice
{
    private ActionSchedulerGuard $guard;

    public function __construct(?ActionSchedulerGuard $guard = null)
    {
        $this->guard = $guard instanceof ActionSchedulerGuard ? $guard : new ActionSchedulerGuard();
    }

    public function register(): void
    {
        add_action('admin_notices', [$this, 'render']);
    }

    public function render(): void
    {
        if (!is_admin()) {
            return;
        }

        if (!current_user_can('manage_options')) {
            return;
        }

        if ($this->guard->is_active()) {
            return;
        }

        echo '<div class="notice notice-error">';
        echo '<p><strong>TSE Content Generator:</strong> Action Scheduler plugin is required for async pipeline execution.</p>';
        echo '<p>Please install/activate Action Scheduler. Without it, generation tasks will not run.</p>';
        echo '</div>';
    }
}
