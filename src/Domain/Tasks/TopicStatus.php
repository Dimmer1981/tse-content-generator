<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Tasks;

defined('ABSPATH') || exit;

final class TopicStatus
{
    public const TOPIC_PENDING = 'pending';
    public const TOPIC_USED    = 'used';
    public const TOPIC_SKIPPED = 'skipped';
}
