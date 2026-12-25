<?php

declare(strict_types=1);

namespace VocalRemover\Providers;

use VocalRemover\Exceptions\ProviderException;

/**
 * Class DisbandProvider
 *
 * Provider 3: Disband (api.disband.io)
 * Base URL: https://api.disband.io/v1
 * Endpoints:
 *   POST /separations (binary body, stems: vocals, instrumental)
 *   GET /separations/{id} (status polling)
 *   GET /usage (live quota status)
 */
class DisbandProvider extends AbstractProvider
{
    public const ID = 'disband';

    public function getId(): string
    {
        return self::ID;
    }

    public function getName(): string
    {
        return 'Disband (disband.io)';
    }

    public function isAsync(): bool
    {
        return true;
    }

    public function hasValidCredentials(): bool
    {
        $key = $this->config['api_key'] ?? getenv('DISBAND_KEY') ?: '';
        return !empty($key) && $key !== 'YOUR_DISBAND_KEY';
    }

    public function getQuotaStatus(): array
    {
        if (!$this->hasValidCredentials()) {
            return parent::getQuotaStatus();
        }

        // Live quota check from official GET /usage endpoint
        try {
            $key = $this->config['api_key'] ?? getenv('DISBAND_KEY');
            $baseUrl = rtrim($this->config['base_url'] ?? 'https://api.disband.io/v1', '/');

            $res = $this->makeHttpRequest("{$baseUrl}/usage", 'GET', null, [
                "Authorization: Bearer {$key}",
                'Accept: application/json',
            ], 10);

            if ($res['status'] === 200) {
                $json = json_decode($res['body'], true);
                if (is_array($json)) {
                    $quota = $json['quota'] ?? $json['monthly_limit'] ?? null;
                    $used = $json['used'] ?? $json['monthly_used'] ?? 0;
                    $remaining = $json['remaining'] ?? ($quota !== null ? max(0, $quota - $used) : null);
                    $resetTime = isset($json['reset_at']) ? strtotime((string)$json['reset_at']) : null;

                    if ($remaining !== null) {
                        $this->ledger->updateConfirmedQuota($this->getId(), (int)$remaining, $resetTime ?: null);
                    }

                    return [
                        'has_quota' => $remaining === null || $remaining > 0,
                        'daily_limit' => null,
                        'daily_used' => 0,
                        'monthly_limit' => $quota !== null ? (int)$quota : null,
                        'monthly_used' => (int)$used,
                        'remaining_credits' => $remaining !== null ? (int)$remaining : null,
                        'is_confirmed' => true,
                        'reset_time' => $resetTime,
                    ];
                }
            }
        } catch (\Exception) {
            // Fall back to ledger if endpoint is temporarily unreachable
        }

        return parent::getQuotaStatus();
    }

    public function testConnection(): array
    {
        if (!$this->hasValidCredentials()) {
            return ['success' => false, 'latency_ms' => 0, 'message' => 'Missing or unconfigured Disband API Key.'];
        }

        $key = $this->config['api_key'] ?? getenv('DISBAND_KEY');
        $baseUrl = rtrim($this->config['base_url'] ?? 'https://api.disband.io/v1', '/');

        try {
            $res = $this->makeHttpRequest("{$baseUrl}/usage", 'GET', null, [
                "Authorization: Bearer {$key}",
                'Accept: application/json',
            ], 10);

            if ($res['status'] === 401 || $res['status'] === 403) {
                return ['success' => false, 'latency_ms' => $res['latency_ms'], 'message' => 'Invalid Disband API Key.'];
            }

            if ($res['status'] === 200) {
                return ['success' => true, 'latency_ms' => $res['latency_ms'], 'message' => 'Disband API verified and connected.'];
            }

            return ['success' => false, 'latency_ms' => $res['latency_ms'], 'message' => "Disband returned HTTP {$res['status']}."];
        } catch (\Exception $e) {
            return ['success' => false, 'latency_ms' => 0, 'message' => $e->getMessage()];
        }
    }

    public function separate(string $audioFilePath, string $format, array $options = []): array
    {
        if (!file_exists($audioFilePath)) {
            throw new ProviderException("Audio file not found: {$audioFilePath}", $this->getId(), ProviderException::ERROR_INVALID_AUDIO, false);
        }

        if (!$this->hasValidCredentials()) {
            throw new ProviderException("Disband API key is unconfigured.", $this->getId(), ProviderException::ERROR_INVALID_CREDENTIALS, true, 401);
        }

        $key = $this->config['api_key'] ?? getenv('DISBAND_KEY');
        $baseUrl = rtrim($this->config['base_url'] ?? 'https://api.disband.io/v1', '/');

        // Check live quota before submitting
        $quota = $this->getQuotaStatus();
        if (!$quota['has_quota']) {
            throw new ProviderException("Disband quota exhausted.", $this->getId(), ProviderException::ERROR_QUOTA_EXHAUSTED, true, 402);
        }

        $audioData = file_get_contents($audioFilePath);
        if ($audioData === false) {
            throw new ProviderException("Failed to read audio file: {$audioFilePath}", $this->getId(), ProviderException::ERROR_INVALID_AUDIO, false);
        }

        $mime = strtolower($format) === 'wav' ? 'audio/wav' : 'audio/mpeg';

        // 1. Submit separation request
        $createUrl = "{$baseUrl}/separations?stems=vocals,instrumental";
        $headers = [
            "Authorization: Bearer {$key}",
            "Content-Type: {$mime}",
            'Accept: application/json',
        ];

        $res = $this->makeHttpRequest($createUrl, 'POST', $audioData, $headers, 60);

        if ($res['status'] === 429) {
            throw new ProviderException("Disband rate limit reached (429)", $this->getId(), ProviderException::ERROR_RATE_LIMITED, true, 429);
        }
        if ($res['status'] === 401 || $res['status'] === 403) {
            throw new ProviderException("Disband authentication error ({$res['status']})", $this->getId(), ProviderException::ERROR_INVALID_CREDENTIALS, true, $res['status']);
        }
        if ($res['status'] === 402) {
            throw new ProviderException("Disband quota exhausted (402)", $this->getId(), ProviderException::ERROR_QUOTA_EXHAUSTED, true, 402);
        }
        if ($res['status'] >= 500) {
            throw new ProviderException("Disband server error ({$res['status']})", $this->getId(), ProviderException::ERROR_SERVER_ERROR, true, $res['status']);
        }

        $json = json_decode($res['body'], true);
        if (!$json || !isset($json['id'])) {
            throw new ProviderException("Disband returned unexpected response: " . substr($res['body'], 0, 200), $this->getId(), ProviderException::ERROR_SERVER_ERROR, true);
        }

        $separationId = (string)$json['id'];

        // If synchronous caller wants completion, poll until completed
        $maxWaitSeconds = (int)($this->config['max_polling_seconds'] ?? 180);
        $startTime = time();
        $vocalsUrl = null;
        $instUrl = null;

        while ((time() - $startTime) < $maxWaitSeconds) {
            sleep(3);
            $statusCheck = $this->checkJobStatus($separationId);

            if ($statusCheck['status'] === 'completed') {
                $vocalsUrl = $statusCheck['vocals_url'];
                $instUrl = $statusCheck['instrumental_url'];
                break;
            }

            if ($statusCheck['status'] === 'failed') {
                throw new ProviderException("Disband job failed: " . ($statusCheck['error'] ?? 'Unknown error'), $this->getId(), ProviderException::ERROR_SERVER_ERROR, true);
            }
        }

        if (!$vocalsUrl || !$instUrl) {
            throw new ProviderException("Disband job timed out after {$maxWaitSeconds} seconds.", $this->getId(), ProviderException::ERROR_TIMEOUT, true, 408);
        }

        // Download stems
        $vocalsData = $this->downloadFile($vocalsUrl);
        $instData = $this->downloadFile($instUrl);

        return [
            'success' => true,
            'provider' => $this->getId(),
            'job_id' => $separationId,
            'is_async' => true,
            'vocals_url' => $vocalsUrl,
            'instrumental_url' => $instUrl,
            'vocals_data' => $vocalsData,
            'instrumental_data' => $instData,
            'duration' => null,
            'metadata' => [
                'separation_id' => $separationId,
            ],
        ];
    }

    public function checkJobStatus(string $providerJobId): array
    {
        $key = $this->config['api_key'] ?? getenv('DISBAND_KEY');
        $baseUrl = rtrim($this->config['base_url'] ?? 'https://api.disband.io/v1', '/');

        $res = $this->makeHttpRequest("{$baseUrl}/separations/{$providerJobId}", 'GET', null, [
            "Authorization: Bearer {$key}",
            'Accept: application/json',
        ], 15);

        if ($res['status'] !== 200) {
            return [
                'status' => 'failed',
                'percent' => 0,
                'vocals_url' => null,
                'instrumental_url' => null,
                'error' => "HTTP {$res['status']} during status check",
            ];
        }

        $json = json_decode($res['body'], true);
        $state = strtolower($json['status'] ?? 'processing');

        if ($state === 'completed' || $state === 'ready') {
            $stems = $json['stems'] ?? $json['outputs'] ?? [];
            return [
                'status' => 'completed',
                'percent' => 100,
                'vocals_url' => $stems['vocals'] ?? $json['vocals_url'] ?? null,
                'instrumental_url' => $stems['instrumental'] ?? $json['instrumental_url'] ?? null,
                'error' => null,
            ];
        }

        if ($state === 'failed' || $state === 'error') {
            return [
                'status' => 'failed',
                'percent' => 0,
                'vocals_url' => null,
                'instrumental_url' => null,
                'error' => $json['error'] ?? 'Separation failed on Disband',
            ];
        }

        return [
            'status' => 'processing',
            'percent' => (int)($json['progress'] ?? 50),
            'vocals_url' => null,
            'instrumental_url' => null,
            'error' => null,
        ];
    }
}
