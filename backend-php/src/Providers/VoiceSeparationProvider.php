<?php

declare(strict_types=1);

namespace VocalRemover\Providers;

use VocalRemover\Exceptions\ProviderException;

/**
 * Class VoiceSeparationProvider
 *
 * Provider 2: Voice Separation API (RapidAPI)
 * Endpoint: POST https://voice-separation-api.p.rapidapi.com/api/rapidapi/separate-audio
 * Body: application/octet-stream (raw audio binary)
 */
class VoiceSeparationProvider extends AbstractProvider
{
    public const ID = 'voice_separation';

    public function getId(): string
    {
        return self::ID;
    }

    public function getName(): string
    {
        return 'Voice Separation API (RapidAPI)';
    }

    public function hasValidCredentials(): bool
    {
        $key = $this->config['rapidapi_key'] ?? getenv('RAPIDAPI_KEY') ?: '';
        return !empty($key) && $key !== 'YOUR_RAPIDAPI_KEY';
    }

    public function testConnection(): array
    {
        if (!$this->hasValidCredentials()) {
            return ['success' => false, 'latency_ms' => 0, 'message' => 'Missing or unconfigured RapidAPI Key.'];
        }

        $host = $this->config['rapidapi_host'] ?? 'voice-separation-api.p.rapidapi.com';
        $key = $this->config['rapidapi_key'] ?? getenv('RAPIDAPI_KEY');

        try {
            $res = $this->makeHttpRequest("https://{$host}/", 'GET', null, [
                "x-rapidapi-host: {$host}",
                "x-rapidapi-key: {$key}",
            ], 10);

            if ($res['status'] === 401 || $res['status'] === 403) {
                return ['success' => false, 'latency_ms' => $res['latency_ms'], 'message' => 'Invalid RapidAPI Key or unauthorized.'];
            }

            return ['success' => true, 'latency_ms' => $res['latency_ms'], 'message' => 'Connection verified successfully.'];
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
            throw new ProviderException("Voice Separation RapidAPI key is unconfigured.", $this->getId(), ProviderException::ERROR_INVALID_CREDENTIALS, true, 401);
        }

        $host = $this->config['rapidapi_host'] ?? 'voice-separation-api.p.rapidapi.com';
        $key = $this->config['rapidapi_key'] ?? getenv('RAPIDAPI_KEY');
        $endpoint = $this->config['endpoint'] ?? "https://{$host}/api/rapidapi/separate-audio";

        $audioData = file_get_contents($audioFilePath);
        if ($audioData === false) {
            throw new ProviderException("Failed to read audio file: {$audioFilePath}", $this->getId(), ProviderException::ERROR_INVALID_AUDIO, false);
        }

        $headers = [
            "x-rapidapi-host: {$host}",
            "x-rapidapi-key: {$key}",
            'Content-Type: application/octet-stream',
            'Accept: application/json',
        ];

        $res = $this->makeHttpRequest($endpoint, 'POST', $audioData, $headers, (int)($this->config['timeout'] ?? 180));

        if ($res['status'] === 429) {
            throw new ProviderException("Voice Separation API rate limit reached (429)", $this->getId(), ProviderException::ERROR_RATE_LIMITED, true, 429);
        }
        if ($res['status'] === 401 || $res['status'] === 403) {
            throw new ProviderException("Voice Separation API authentication error ({$res['status']})", $this->getId(), ProviderException::ERROR_INVALID_CREDENTIALS, true, $res['status']);
        }
        if ($res['status'] === 402) {
            throw new ProviderException("Voice Separation API quota exhausted (402)", $this->getId(), ProviderException::ERROR_QUOTA_EXHAUSTED, true, 402);
        }
        if ($res['status'] >= 500) {
            throw new ProviderException("Voice Separation API server error ({$res['status']})", $this->getId(), ProviderException::ERROR_SERVER_ERROR, true, $res['status']);
        }

        $json = json_decode($res['body'], true);
        if (!$json || !is_array($json)) {
            throw new ProviderException("Voice Separation API returned invalid JSON: " . substr($res['body'], 0, 200), $this->getId(), ProviderException::ERROR_SERVER_ERROR, true);
        }

        // Expected output: URLs for vocal and accompaniment
        $vocalsUrl = $json['vocalUrl'] ?? $json['vocal_url'] ?? $json['vocals'] ?? $json['data']['vocalUrl'] ?? null;
        $instUrl = $json['instrumentalUrl'] ?? $json['instrumental_url'] ?? $json['instrumental'] ?? $json['music'] ?? $json['data']['instrumentalUrl'] ?? null;

        if (!$vocalsUrl || !$instUrl) {
            $msg = $json['message'] ?? $json['error'] ?? 'Missing vocal or instrumental stems in response';
            throw new ProviderException("Voice Separation API error: {$msg}", $this->getId(), ProviderException::ERROR_SERVER_ERROR, true);
        }

        $vocalsData = $this->downloadFile($vocalsUrl);
        $instData = $this->downloadFile($instUrl);

        return [
            'success' => true,
            'provider' => $this->getId(),
            'job_id' => 'vs_' . uniqid(),
            'is_async' => false,
            'vocals_url' => $vocalsUrl,
            'instrumental_url' => $instUrl,
            'vocals_data' => $vocalsData,
            'instrumental_data' => $instData,
            'duration' => null,
            'metadata' => [
                'raw_response' => $json,
                'latency_ms' => $res['latency_ms'],
            ],
        ];
    }
}
