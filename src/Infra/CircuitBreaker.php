<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Infra;

defined('ABSPATH') || exit;

/**
 * Per-service circuit breaker protecting outbound integrations (LLM, image
 * providers) from cascading failures and runaway spend.
 *
 * States:
 *   CLOSED    — calls flow normally; failures are counted.
 *   OPEN      — calls are short-circuited until the cooldown elapses.
 *   HALF_OPEN — a single probe call is allowed; success closes the circuit,
 *               failure re-opens it.
 *
 * State is persisted per service key so it survives across stateless requests
 * and Action Scheduler workers. Behaviour is fully deterministic — no randomness
 * on retry paths.
 */
final class CircuitBreaker
{
    public const STATE_CLOSED    = 'closed';
    public const STATE_OPEN      = 'open';
    public const STATE_HALF_OPEN = 'half_open';

    private const PREFIX = 'tse_cg_cb_';

    public function __construct(
        private readonly string $service,
        private readonly int $failureThreshold = 5,
        private readonly int $cooldownSeconds = 120
    ) {
    }

    /**
     * Whether a call to the protected service may proceed right now.
     */
    public function canAttempt(): bool
    {
        $state = $this->load();
        $now   = time();

        if ($state['status'] === self::STATE_OPEN) {
            if ($now >= (int) $state['open_until']) {
                // Cooldown elapsed: allow a single probe.
                $state['status'] = self::STATE_HALF_OPEN;
                $this->save($state);
                return true;
            }
            return false;
        }

        return true;
    }

    public function recordSuccess(): void
    {
        $this->save(['status' => self::STATE_CLOSED, 'failures' => 0, 'open_until' => 0]);
    }

    public function recordFailure(): void
    {
        $state = $this->load();
        $failures = (int) $state['failures'] + 1;

        if ($state['status'] === self::STATE_HALF_OPEN || $failures >= $this->failureThreshold) {
            $this->save([
                'status'     => self::STATE_OPEN,
                'failures'   => $failures,
                'open_until' => time() + $this->cooldownSeconds,
            ]);
            return;
        }

        $this->save(['status' => self::STATE_CLOSED, 'failures' => $failures, 'open_until' => 0]);
    }

    public function state(): string
    {
        return (string) $this->load()['status'];
    }

    /**
     * @return array{status: string, failures: int, open_until: int}
     */
    private function load(): array
    {
        $raw = get_option($this->optionName(), null);
        if (!is_array($raw)) {
            return ['status' => self::STATE_CLOSED, 'failures' => 0, 'open_until' => 0];
        }

        return [
            'status'     => (string) ($raw['status'] ?? self::STATE_CLOSED),
            'failures'   => (int) ($raw['failures'] ?? 0),
            'open_until' => (int) ($raw['open_until'] ?? 0),
        ];
    }

    /**
     * @param array{status: string, failures: int, open_until: int} $state
     */
    private function save(array $state): void
    {
        update_option($this->optionName(), $state, false);
    }

    private function optionName(): string
    {
        return self::PREFIX . md5($this->service);
    }
}
