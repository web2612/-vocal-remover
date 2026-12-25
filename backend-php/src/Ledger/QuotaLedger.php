<?php

declare(strict_types=1);

namespace VocalRemover\Ledger;

/**
 * Class QuotaLedger
 *
 * Thread-safe, atomic quota tracking ledger.
 * Tracks daily & monthly usage, processed minutes, remaining credits,
 * and maintains strict distinction between provider-confirmed and internally estimated metrics.
 */
class QuotaLedger
{
    private string $storageFile;
    private string $lockFile;

    public function __construct(?string $storageDir = null)
    {
        $dir = $storageDir ?? dirname(__DIR__, 2) . '/storage/data';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $this->storageFile = $dir . '/quota_ledger.json';
        $this->lockFile = $dir . '/quota_ledger.lock';

        if (!file_exists($this->storageFile)) {
            $this->atomicWrite([]);
        }
    }

    /**
     * Acquire an exclusive atomic lock and execute callback.
     *
     * @param callable $callback
     * @return mixed
     */
    private function withLock(callable $callback): mixed
    {
        $lockHandle = fopen($this->lockFile, 'c+');
        if (!$lockHandle) {
            throw new \RuntimeException('Failed to open ledger lock file.');
        }

        if (!flock($lockHandle, LOCK_EX)) {
            fclose($lockHandle);
            throw new \RuntimeException('Failed to acquire ledger exclusive lock.');
        }

        try {
            return $callback();
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    /**
     * Read the ledger state with shared or exclusive lock.
     */
    public function getLedger(): array
    {
        return $this->withLock(function () {
            if (!file_exists($this->storageFile)) {
                return [];
            }
            $data = json_decode(file_get_contents($this->storageFile) ?: '{}', true);
            return is_array($data) ? $data : [];
        });
    }

    /**
     * Atomically write ledger data.
     */
    private function atomicWrite(array $data): void
    {
        $tmp = $this->storageFile . '.' . uniqid('tmp', true);
        file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        rename($tmp, $this->storageFile);
    }

    /**
     * Get or initialize ledger entry for a specific provider.
     */
    public function getProviderData(string $providerId, array $defaults = []): array
    {
        return $this->withLock(function () use ($providerId, $defaults) {
            $ledger = $this->readWithoutLock();
            $now = time();
            $todayUtc = gmdate('Y-m-d');
            $thisMonthUtc = gmdate('Y-m');

            if (!isset($ledger[$providerId])) {
                $ledger[$providerId] = [
                    'provider_id' => $providerId,
                    'daily_limit' => $defaults['daily_limit'] ?? null,
                    'monthly_limit' => $defaults['monthly_limit'] ?? null,
                    'remaining_credits' => $defaults['initial_credits'] ?? null,
                    'is_confirmed' => false,
                    'today_date' => $todayUtc,
                    'daily_requests' => 0,
                    'daily_minutes' => 0.0,
                    'current_month' => $thisMonthUtc,
                    'monthly_requests' => 0,
                    'monthly_minutes' => 0.0,
                    'total_requests' => 0,
                    'total_success' => 0,
                    'total_failures' => 0,
                    'last_success_at' => null,
                    'last_failure_at' => null,
                    'last_failure_reason' => null,
                    'last_confirmed_sync' => null,
                    'estimated_remaining' => $defaults['initial_credits'] ?? 100,
                    'consecutive_failures' => 0,
                    'cooldown_until' => 0,
                ];
                $this->atomicWrite($ledger);
                return $ledger[$providerId];
            }

            $entry = $ledger[$providerId];
            $dirty = false;

            // Daily reset check (Midnight UTC)
            if (($entry['today_date'] ?? '') !== $todayUtc) {
                $entry['today_date'] = $todayUtc;
                $entry['daily_requests'] = 0;
                $entry['daily_minutes'] = 0.0;
                $dirty = true;
            }

            // Monthly reset check (1st of month UTC)
            if (($entry['current_month'] ?? '') !== $thisMonthUtc) {
                $entry['current_month'] = $thisMonthUtc;
                $entry['monthly_requests'] = 0;
                $entry['monthly_minutes'] = 0.0;
                if ($entry['monthly_limit'] !== null) {
                    $entry['remaining_credits'] = $entry['monthly_limit'];
                }
                $dirty = true;
            }

            if ($dirty) {
                $ledger[$providerId] = $entry;
                $this->atomicWrite($ledger);
            }

            return $entry;
        });
    }

    private function readWithoutLock(): array
    {
        if (!file_exists($this->storageFile)) {
            return [];
        }
        $data = json_decode(file_get_contents($this->storageFile) ?: '{}', true);
        return is_array($data) ? $data : [];
    }

    /**
     * Atomically check if provider has available quota before consuming.
     */
    public function hasQuota(string $providerId, array $defaults = []): bool
    {
        $data = $this->getProviderData($providerId, $defaults);

        // In cooldown?
        if (($data['cooldown_until'] ?? 0) > time()) {
            return false;
        }

        // Daily limit check
        if ($data['daily_limit'] !== null && $data['daily_requests'] >= $data['daily_limit']) {
            return false;
        }

        // Monthly limit check
        if ($data['monthly_limit'] !== null && $data['monthly_requests'] >= $data['monthly_limit']) {
            return false;
        }

        // Remaining credits check
        if ($data['remaining_credits'] !== null && $data['remaining_credits'] <= 0) {
            return false;
        }

        return true;
    }

    /**
     * Record a successful separation request atomically.
     */
    public function recordSuccess(string $providerId, float $durationSeconds = 0.0): void
    {
        $this->withLock(function () use ($providerId, $durationSeconds) {
            $ledger = $this->readWithoutLock();
            $entry = $ledger[$providerId] ?? [];
            $minutes = round($durationSeconds / 60.0, 2);

            $entry['daily_requests'] = ($entry['daily_requests'] ?? 0) + 1;
            $entry['daily_minutes'] = round(($entry['daily_minutes'] ?? 0.0) + $minutes, 2);
            $entry['monthly_requests'] = ($entry['monthly_requests'] ?? 0) + 1;
            $entry['monthly_minutes'] = round(($entry['monthly_minutes'] ?? 0.0) + $minutes, 2);
            $entry['total_requests'] = ($entry['total_requests'] ?? 0) + 1;
            $entry['total_success'] = ($entry['total_success'] ?? 0) + 1;
            $entry['consecutive_failures'] = 0;
            $entry['last_success_at'] = time();

            if (isset($entry['remaining_credits']) && $entry['remaining_credits'] !== null && $entry['remaining_credits'] > 0) {
                $entry['remaining_credits']--;
            }
            if (isset($entry['estimated_remaining']) && $entry['estimated_remaining'] !== null && $entry['estimated_remaining'] > 0) {
                $entry['estimated_remaining']--;
            }

            $ledger[$providerId] = $entry;
            $this->atomicWrite($ledger);
        });
    }

    /**
     * Record a failed separation request and update circuit breaker state.
     */
    public function recordFailure(string $providerId, string $reason, string $errorType, ?int $cooldownSeconds = null): void
    {
        $this->withLock(function () use ($providerId, $reason, $errorType, $cooldownSeconds) {
            $ledger = $this->readWithoutLock();
            $entry = $ledger[$providerId] ?? [];

            $entry['total_requests'] = ($entry['total_requests'] ?? 0) + 1;
            $entry['total_failures'] = ($entry['total_failures'] ?? 0) + 1;
            $entry['consecutive_failures'] = ($entry['consecutive_failures'] ?? 0) + 1;
            $entry['last_failure_at'] = time();
            $entry['last_failure_reason'] = $reason;

            // Specific cooldown policies
            if ($errorType === 'quota_exhausted') {
                // Exhausted until next UTC midnight reset or 24 hours
                $secondsUntilMidnight = (strtotime('tomorrow midnight UTC') - time()) ?: 86400;
                $entry['cooldown_until'] = time() + ($cooldownSeconds ?? $secondsUntilMidnight);
                $entry['remaining_credits'] = 0;
            } elseif ($errorType === 'rate_limited') {
                // RapidAPI 429 backoff: 60s to 300s
                $entry['cooldown_until'] = time() + ($cooldownSeconds ?? 60);
            } elseif ($errorType === 'invalid_credentials') {
                // Invalid credentials: back off for 1 hour or until manual recheck
                $entry['cooldown_until'] = time() + ($cooldownSeconds ?? 3600);
            } elseif ($entry['consecutive_failures'] >= 3) {
                // 3 consecutive failures: trip circuit for 2 minutes
                $entry['cooldown_until'] = time() + 120;
            }

            $ledger[$providerId] = $entry;
            $this->atomicWrite($ledger);
        });
    }

    /**
     * Update confirmed quota metrics from official provider response.
     */
    public function updateConfirmedQuota(string $providerId, int $remaining, ?int $resetTimestamp = null): void
    {
        $this->withLock(function () use ($providerId, $remaining, $resetTimestamp) {
            $ledger = $this->readWithoutLock();
            $entry = $ledger[$providerId] ?? [];

            $entry['remaining_credits'] = $remaining;
            $entry['is_confirmed'] = true;
            $entry['last_confirmed_sync'] = time();
            if ($resetTimestamp !== null) {
                $entry['reset_time'] = $resetTimestamp;
            }

            $ledger[$providerId] = $entry;
            $this->atomicWrite($ledger);
        });
    }

    /**
     * Clear provider cooldown and reset consecutive failures (admin action).
     */
    public function resetCooldown(string $providerId): void
    {
        $this->withLock(function () use ($providerId) {
            $ledger = $this->readWithoutLock();
            if (isset($ledger[$providerId])) {
                $ledger[$providerId]['cooldown_until'] = 0;
                $ledger[$providerId]['consecutive_failures'] = 0;
                $this->atomicWrite($ledger);
            }
        });
    }
}
