<?php

declare(strict_types=1);

namespace VocalRemover\Providers;

use CURLFile;
use VocalRemover\Exceptions\ProviderException;

/**
 * Class StemConsoleProvider
 *
 * Provider 5: StemConsole (stemconsole.ai/developers)
 * Stems: Vocals, Drums, Bass, Guitar, Piano, Other stems
 * Free tier: 5 songs monthly
 */
class StemConsoleProvider extends AbstractProvider
{
    public const ID = 'stemconsole';

    public function getId(): string
    {
        return self::ID;
    }

    public function getName(): string
    {
        return 'StemConsole (stemconsole.ai)';
    }

    public function isAsync(): bool
    {
        return true;
    }

    public function hasValidCredentials(): bool
    {
        $key = $this->config['api_key'] ?? getenv('STEMCONSOLE_API_KEY') ?: '';
        return !empty($key) && $key !== 'YOUR_STEMCONSOLE_API_KEY';
    }

    public function testConnection(): array
    {
        if (!$this->hasValidCredentials()) {
            return ['success' => false, 'latency_ms' => 0, 'message' => 'Missing or unconfigured StemConsole API Key.'];
        }

        $key = $this->config['api_key'] ?? getenv('STEMCONSOLE_API_KEY');
        $baseUrl = rtrim($this->config['base_url'] ?? 'https://api.stemconsole.ai/v1', '/');

        try {
            $res = $this->makeHttpRequest("{$baseUrl}/user/quota", 'GET', null, [
                "Authorization: Bearer {$key}",
                'Accept: application/json',
            ], 10);

            if ($res['status'] === 401 || $res['status'] === 403) {
                return ['success' => false, 'latency_ms' => $res['latency_ms'], 'message' => 'Invalid StemConsole API Key.'];
            }

            if ($res['status'] === 200) {
                return ['success' => true, 'latency_ms' => $res['latency_ms'], 'message' => 'StemConsole connection verified.'];
            }

            return ['success' => false, 'latency_ms' => $res['latency_ms'], 'message' => "StemConsole returned HTTP {$res['status']}."];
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
            throw new ProviderException("StemConsole API key is unconfigured.", $this->getId(), ProviderException::ERROR_INVALID_CREDENTIALS, true, 401);
        }

        $key = $this->config['api_key'] ?? getenv('STEMCONSOLE_API_KEY');
        $baseUrl = rtrim($this->config['base_url'] ?? 'https://api.stemconsole.ai/v1', '/');

        // Check quota (5 songs/mo on free tier)
        $quota = $this->getQuotaStatus();
        if (!$quota['has_quota']) {
            throw new ProviderException("StemConsole monthly limit (5 songs) reached.", $this->getId(), ProviderException::ERROR_QUOTA_EXHAUSTED, true, 402);
        }

        $mime = strtolower($format) === 'wav' ? 'audio/wav' : 'audio/mpeg';
        $cfile = new CURLFile($audioFilePath, $mime, basename($audioFilePath));

        $postFields = [
            'file' => $cfile,
            'stems' => 'vocals,instrumental',
        ];

        $headers = [
            "Authorization: Bearer {$key}",
            'Accept: application/json',
        ];

        $res = $this->makeHttpRequest("{$baseUrl}/tasks", 'POST', $postFields, $headers, 60);

        if ($res['status'] === 429) {
            throw new ProviderException("StemConsole rate limit reached (429)", $this->getId(), ProviderException::ERROR_RATE_LIMITED, true, 429);
        }
        if ($res['status'] === 401 || $res['status'] === 403) {
            throw new ProviderException("StemConsole authentication failure ({$res['status']})", $this->getId(), ProviderException::ERROR_INVALID_CREDENTIALS, true, $res['status']);
        }
        if ($res['status'] === 402) {
            throw new ProviderException("StemConsole free plan limit exhausted (402)", $this->getId(), ProviderException::ERROR_QUOTA_EXHAUSTED, true, 402);
        }
        if ($res['status'] >= 500) {
            throw new ProviderException("StemConsole server error ({$res['status']})", $this->getId(), ProviderException::ERROR_SERVER_ERROR, true, $res['status']);
        }

        $json = json_decode($res['body'], true);
        if (!$json || (!isset($json['id']) && !isset($json['task_id']))) {
            throw new ProviderException("StemConsole returned invalid response: " . substr($res['body'], 0, 200), $this->getId(), ProviderException::ERROR_SERVER_ERROR, true);
        }

        $taskId = (string)($json['id'] ?? $json['task_id']);

        // Poll task status
        $maxWaitSeconds = (int)($this->config['max_polling_seconds'] ?? 180);
        $startTime = time();
        $vocalsUrl = null;
        $instUrl = null;

        while ((time() - $startTime) < $maxWaitSeconds) {
            sleep(4);
            $statusCheck = $this->checkJobStatus($taskId);

            if ($statusCheck['status'] === 'completed') {
                $vocalsUrl = $statusCheck['vocals_url'];
                $instUrl = $statusCheck['instrumental_url'];
                break;
            }

            if ($statusCheck['status'] === 'failed') {
                throw new ProviderException("StemConsole separation failed: " . ($statusCheck['error'] ?? 'Unknown error'), $this->getId(), ProviderException::ERROR_SERVER_ERROR, true);
            }
        }

        if (!$vocalsUrl || !$instUrl) {
            throw new ProviderException("StemConsole job timed out after {$maxWaitSeconds} seconds.", $this->getId(), ProviderException::ERROR_TIMEOUT, true, 408);
        }

        $vocalsData = $this->downloadFile($vocalsUrl);
        $instData = $this->downloadFile($instUrl);

        return [
            'success' => true,
            'provider' => $this->getId(),
            'job_id' => $taskId,
            'is_async' => true,
            'vocals_url' => $vocalsUrl,
            'instrumental_url' => $instUrl,
            'vocals_data' => $vocalsData,
            'instrumental_data' => $instData,
            'duration' => null,
            'metadata' => [
                'task_id' => $taskId,
            ],
        ];
    }

    public function checkJobStatus(string $providerJobId): array
    {
        $key = $this->config['api_key'] ?? getenv('STEMCONSOLE_API_KEY');
        $baseUrl = rtrim($this->config['base_url'] ?? 'https://api.stemconsole.ai/v1', '/');

        $res = $this->makeHttpRequest("{$baseUrl}/tasks/{$providerJobId}", 'GET', null, [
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
        $state = strtolower($json['status'] ?? 'pending');

        if ($state === 'completed' || $state === 'success' || $state === 'done') {
            $stems = $json['stems'] ?? $json['results'] ?? [];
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
                'error' => $json['error'] ?? 'Task failed on StemConsole',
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
