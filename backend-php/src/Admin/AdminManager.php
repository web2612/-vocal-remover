<?php

declare(strict_types=1);

namespace VocalRemover\Admin;

use VocalRemover\Engine\ProviderManager;

/**
 * Class AdminManager
 *
 * Backend administration service providing system metrics, provider health,
 * secure credential updates, live connectivity testing, and job audit logs.
 */
class AdminManager
{
    private ProviderManager $manager;
    private array $config;
    private string $overrideConfigFile;

    public function __construct(ProviderManager $manager, array $config)
    {
        $this->manager = $manager;
        $this->config = $config;
        $this->overrideConfigFile = dirname(__DIR__, 2) . '/storage/data/admin_overrides.json';
    }

    /**
     * Get masked representation of a secret key (never expose plain secrets).
     */
    public static function maskSecret(?string $secret): string
    {
        if (!$secret || $secret === 'YOUR_RAPIDAPI_KEY') {
            return 'Not Configured';
        }
        $len = strlen($secret);
        if ($len <= 8) {
            return str_repeat('•', 8);
        }
        return substr($secret, 0, 4) . '••••••••' . substr($secret, -4);
    }

    /**
     * Get aggregated system overview and provider cards data.
     */
    public function getOverview(): array
    {
        $providers = $this->manager->getProviders();
        $ledger = $this->manager->getLedger();
        $circuitBreaker = $this->manager->getCircuitBreaker();

        $providerCards = [];
        $totalConfigured = count($providers);
        $totalActive = 0;
        $totalDisabled = 0;
        $totalVerified = 0;
        $totalUnverified = 0;
        $totalDailyRequests = 0;
        $totalMonthlyRequests = 0;
        $totalSuccess = 0;
        $totalFailures = 0;

        foreach ($providers as $id => $provider) {
            $quotaStatus = $provider->getQuotaStatus();
            $circuitState = $circuitBreaker->getState($id);
            $providerData = $ledger->getProviderData($id);
            $isEnabled = $provider->isEnabled();
            $hasCreds = $provider->hasValidCredentials();
            $successCount = (int)($providerData['total_success'] ?? 0);

            // A provider is ONLY production-ready if it has valid credentials AND verified successful processing
            $isProductionReady = $hasCreds && $successCount > 0;
            $verificationStatus = !$hasCreds ? 'requires_credentials' : ($isProductionReady ? 'verified' : 'pending_live_test');

            if ($isProductionReady) {
                $totalVerified++;
            } else {
                $totalUnverified++;
            }

            if ($isEnabled) {
                $totalActive++;
            } else {
                $totalDisabled++;
            }

            $totalDailyRequests += ($providerData['daily_requests'] ?? 0);
            $totalMonthlyRequests += ($providerData['monthly_requests'] ?? 0);
            $totalSuccess += ($providerData['total_success'] ?? 0);
            $totalFailures += ($providerData['total_failures'] ?? 0);

            $providerCards[] = [
                'id' => $id,
                'name' => $provider->getName(),
                'enabled' => $isEnabled,
                'priority' => $provider->getPriority(),
                'has_credentials' => $hasCreds,
                'production_ready' => $isProductionReady,
                'verification_status' => $verificationStatus,
                'circuit_state' => $circuitState['state'],
                'cooldown_remaining' => $circuitState['cooldown_remaining'],
                'quota' => [
                    'daily_limit' => $quotaStatus['daily_limit'],
                    'daily_used' => $quotaStatus['daily_used'],
                    'monthly_limit' => $quotaStatus['monthly_limit'],
                    'monthly_used' => $quotaStatus['monthly_used'],
                    'remaining_credits' => $quotaStatus['remaining_credits'],
                    'is_confirmed' => $quotaStatus['is_confirmed'],
                    'origin' => $quotaStatus['is_confirmed'] ? 'provider_reported' : 'internally_estimated',
                    'origin_label' => $quotaStatus['is_confirmed'] ? 'Provider-Reported Quota (Live Synced)' : 'Internally Estimated Quota (Local Ledger)',
                ],
                'stats' => [
                    'total_requests' => $providerData['total_requests'] ?? 0,
                    'total_success' => $providerData['total_success'] ?? 0,
                    'total_failures' => $providerData['total_failures'] ?? 0,
                    'last_success_at' => $providerData['last_success_at'] ? date('Y-m-d H:i:s', $providerData['last_success_at']) : null,
                    'last_failure_at' => $providerData['last_failure_at'] ? date('Y-m-d H:i:s', $providerData['last_failure_at']) : null,
                    'last_failure_reason' => $providerData['last_failure_reason'] ?? null,
                ],
            ];
        }

        $allRequests = $totalSuccess + $totalFailures;
        $successRate = $allRequests > 0 ? round(($totalSuccess / $allRequests) * 100, 1) : 100.0;
        $failureRate = $allRequests > 0 ? round(($totalFailures / $allRequests) * 100, 1) : 0.0;

        return [
            'metrics' => [
                'total_configured' => $totalConfigured,
                'total_active' => $totalActive,
                'total_disabled' => $totalDisabled,
                'total_verified' => $totalVerified,
                'total_unverified' => $totalUnverified,
                'daily_requests' => $totalDailyRequests,
                'monthly_requests' => $totalMonthlyRequests,
                'total_success' => $totalSuccess,
                'total_failures' => $totalFailures,
                'success_rate_percent' => $successRate,
                'failure_rate_percent' => $failureRate,
                'estimated_processing_cost' => '$' . number_format($totalMonthlyRequests * 0.002, 3),
            ],
            'providers' => $providerCards,
            'recent_logs' => $this->manager->getRecentLogs(20),
        ];
    }

    /**
     * Test connection for a specific provider.
     */
    public function testProvider(string $providerId): array
    {
        $provider = $this->manager->getProvider($providerId);
        if (!$provider) {
            return ['success' => false, 'message' => "Provider {$providerId} not found."];
        }

        return $provider->testConnection();
    }

    /**
     * Toggle provider enabled state.
     */
    public function toggleProvider(string $providerId, bool $enabled): bool
    {
        $overrides = $this->loadOverrides();
        $overrides[$providerId]['enabled'] = $enabled;
        $this->saveOverrides($overrides);
        return true;
    }

    /**
     * Update provider priority.
     */
    public function updatePriority(string $providerId, int $priority): bool
    {
        $overrides = $this->loadOverrides();
        $overrides[$providerId]['priority'] = $priority;
        $this->saveOverrides($overrides);
        return true;
    }

    /**
     * Clear circuit cooldown for a provider.
     */
    public function resetProviderCooldown(string $providerId): void
    {
        $this->manager->getLedger()->resetCooldown($providerId);
    }

    private function loadOverrides(): array
    {
        if (!file_exists($this->overrideConfigFile)) {
            return [];
        }
        $data = json_decode(file_get_contents($this->overrideConfigFile) ?: '{}', true);
        return is_array($data) ? $data : [];
    }

    private function saveOverrides(array $data): void
    {
        file_put_contents($this->overrideConfigFile, json_encode($data, JSON_PRETTY_PRINT));
    }
}
