<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Infra\ActionScheduler;

defined('ABSPATH') || exit;

final class ActionSchedulerGuard
{
    public function is_active(): bool
    {
        return function_exists('as_enqueue_async_action');
    }
}
