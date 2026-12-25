<?php

declare(strict_types=1);

namespace VocalRemover\Providers;

use CURLFile;
use VocalRemover\Exceptions\ProviderException;

/**
 * Class SplitBeatProvider
 *
 * Provider 1: SplitBeat (RapidAPI)
 * Endpoint: POST https://splitbeat-vocal-remover-music-splitter.p.rapidapi.com/Upload_audio
 * Body: multipart/form-data with `input_audio`
 */
class SplitBeatProvider extends AbstractProvider
{
    public const ID = 'splitbeat';

    public function getId(): string
    {
        return self::ID;
    }

    public function getName(): string
    {
        return 'SplitBeat (RapidAPI)';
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

        $host = $this->config['rapidapi_host'] ?? 'splitbeat-vocal-remover-music-splitter.p.rapidapi.com';
        $key = $this->config['rapidapi_key'] ?? getenv('RAPIDAPI_KEY');

        // RapidAPI test check via HEAD/GET or endpoint check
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
            throw new ProviderException("SplitBeat RapidAPI key is unconfigured.", $this->getId(), ProviderException::ERROR_INVALID_CREDENTIALS, true, 401);
        }

        $host = $this->config['rapidapi_host'] ?? 'splitbeat-vocal-remover-music-splitter.p.rapidapi.com';
        $key = $this->config['rapidapi_key'] ?? getenv('RAPIDAPI_KEY');
        $endpoint = $this->config['endpoint'] ?? "https://{$host}/Upload_audio";

        $mime = strtolower($format) === 'wav' ? 'audio/wav' : 'audio/mpeg';
        $cfile = new CURLFile($audioFilePath, $mime, basename($audioFilePath));

        $postFields = [
            'input_audio' => $cfile,
        ];

        $headers = [
            "x-rapidapi-host: {$host}",
            "x-rapidapi-key: {$key}",
            'Accept: application/json',
        ];

        $res = $this->makeHttpRequest($endpoint, 'POST', $postFields, $headers, (int)($this->config['timeout'] ?? 180));

        // Evaluate RapidAPI / SplitBeat response
        if ($res['status'] === 429) {
            throw new ProviderException("SplitBeat rate limit reached (429)", $this->getId(), ProviderException::ERROR_RATE_LIMITED, true, 429);
        }
        if ($res['status'] === 401 || $res['status'] === 403) {
            throw new ProviderException("SplitBeat authentication error ({$res['status']})", $this->getId(), ProviderException::ERROR_INVALID_CREDENTIALS, true, $res['status']);
        }
        if ($res['status'] === 402) {
            throw new ProviderException("SplitBeat RapidAPI quota exhausted (402)", $this->getId(), ProviderException::ERROR_QUOTA_EXHAUSTED, true, 402);
        }
        if ($res['status'] >= 500) {
            throw new ProviderException("SplitBeat server error ({$res['status']})", $this->getId(), ProviderException::ERROR_SERVER_ERROR, true, $res['status']);
        }

        $json = json_decode($res['body'], true);
        if (!$json || !is_array($json)) {
            throw new ProviderException("SplitBeat returned invalid JSON response: " . substr($res['body'], 0, 200), $this->getId(), ProviderException::ERROR_SERVER_ERROR, true);
        }

        // Common SplitBeat response patterns
        $vocalsUrl = $json['vocal_path'] ?? $json['vocal_url'] ?? $json['vocals'] ?? $json['vocal'] ?? null;
        $instUrl = $json['music_path'] ?? $json['instrumental_url'] ?? $json['accompaniment'] ?? $json['instrumental'] ?? $json['music'] ?? null;

        if (!$vocalsUrl || !$instUrl) {
            $msg = $json['message'] ?? $json['error'] ?? 'Missing vocal or instrumental URLs in response';
            throw new ProviderException("SplitBeat separation error: {$msg}", $this->getId(), ProviderException::ERROR_SERVER_ERROR, true);
        }

        // Download stems binary data
        $vocalsData = $this->downloadFile($vocalsUrl);
        $instData = $this->downloadFile($instUrl);

        return [
            'success' => true,
            'provider' => $this->getId(),
            'job_id' => 'sb_' . uniqid(),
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
