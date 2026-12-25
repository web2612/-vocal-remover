<?php

declare(strict_types=1);

namespace VocalRemover\Engine;

use VocalRemover\Ledger\QuotaLedger;

/**
 * Class CircuitBreaker
 *
 * Prevents cascading provider failures, handles HTTP 429/401/500 cooldowns,
 * and maintains health states for each configured vocal separation API.
 */
class CircuitBreaker
{
    private QuotaLedger $ledger;

    public const STATE_CLOSED = 'closed';     // Healthy & operating normally
    public const STATE_OPEN = 'open';         // Tripped / in cooldown
    public const STATE_HALF_OPEN = 'half_open'; // Testing recovery

    public function __construct(QuotaLedger $ledger)
    {
        $this->ledger = $ledger;
    }

    /**
     * Check if a provider is permitted to receive requests right now.
     */
    public function isAvailable(string $providerId): bool
    {
        $data = $this->ledger->getProviderData($providerId);
        $cooldownUntil = $data['cooldown_until'] ?? 0;

        if ($cooldownUntil > time()) {
            return false;
        }

        return true;
    }

    /**
     * Get circuit state and remaining cooldown seconds.
     *
     * @return array{state: string, cooldown_remaining: int, consecutive_failures: int}
     */
    public function getState(string $providerId): array
    {
        $data = $this->ledger->getProviderData($providerId);
        $cooldownUntil = $data['cooldown_until'] ?? 0;
        $now = time();

        if ($cooldownUntil > $now) {
            return [
                'state' => self::STATE_OPEN,
                'cooldown_remaining' => $cooldownUntil - $now,
                'consecutive_failures' => $data['consecutive_failures'] ?? 0,
            ];
        }

        if (($data['consecutive_failures'] ?? 0) > 0) {
            return [
                'state' => self::STATE_HALF_OPEN,
                'cooldown_remaining' => 0,
                'consecutive_failures' => $data['consecutive_failures'] ?? 0,
            ];
        }

        return [
            'state' => self::STATE_CLOSED,
            'cooldown_remaining' => 0,
            'consecutive_failures' => 0,
        ];
    }

    /**
     * Record success: reset failures and close circuit.
     */
    public function recordSuccess(string $providerId): void
    {
        $this->ledger->resetCooldown($providerId);
    }

    /**
     * Trip circuit for a specified cooldown duration based on error category.
     */
    public function trip(string $providerId, string $errorType, ?int $httpStatus = null): void
    {
        $cooldown = match ($errorType) {
            'quota_exhausted' => 86400, // 24 hours or until UTC reset
            'rate_limited' => 60,       // 1 minute backoff on 429
            'invalid_credentials' => 3600, // 1 hour for bad credentials
            'timeout' => 30,            // 30 seconds for network timeout
            default => 60,              // 1 minute general cooldown
        };

        $this->ledger->recordFailure($providerId, "Circuit tripped: {$errorType}", $errorType, $cooldown);
    }
}
