<?php

declare(strict_types=1);

namespace VocalRemover\Providers;

use VocalRemover\Exceptions\ProviderException;

/**
 * Class KaradeoProvider
 *
 * Provider 4: Karadeo (karadeo.com)
 * Endpoint: POST https://karadeo.com/api/vocal-remover
 * Auth: Authorization: Bearer KARADEO_API_KEY
 * Request JSON: { fileUrl, outputFormat: "mp3" }
 * Response: { vocalUrl, instrumentalUrl }
 */
class KaradeoProvider extends AbstractProvider
{
    public const ID = 'karadeo';

    public function getId(): string
    {
        return self::ID;
    }

    public function getName(): string
    {
        return 'Karadeo (karadeo.com)';
    }

    public function hasValidCredentials(): bool
    {
        $key = $this->config['api_key'] ?? getenv('KARADEO_API_KEY') ?: '';
        return !empty($key) && $key !== 'YOUR_KARADEO_API_KEY';
    }

    public function testConnection(): array
    {
        if (!$this->hasValidCredentials()) {
            return ['success' => false, 'latency_ms' => 0, 'message' => 'Missing or unconfigured Karadeo API Key.'];
        }

        $key = $this->config['api_key'] ?? getenv('KARADEO_API_KEY');
        $endpoint = $this->config['endpoint'] ?? 'https://karadeo.com/api/vocal-remover';

        // Ping or check auth using empty JSON or test payload
        try {
            $res = $this->makeHttpRequest($endpoint, 'POST', json_encode(['test' => true]), [
                "Authorization: Bearer {$key}",
                'Content-Type: application/json',
                'Accept: application/json',
            ], 10);

            if ($res['status'] === 401 || $res['status'] === 403) {
                return ['success' => false, 'latency_ms' => $res['latency_ms'], 'message' => 'Invalid Karadeo API Key.'];
            }

            // Karadeo returning 400 (missing fileUrl) or 200 proves authentication is accepted
            if ($res['status'] === 200 || $res['status'] === 400 || $res['status'] === 422) {
                return ['success' => true, 'latency_ms' => $res['latency_ms'], 'message' => 'Karadeo API authenticated and responsive.'];
            }

            return ['success' => false, 'latency_ms' => $res['latency_ms'], 'message' => "Karadeo returned HTTP {$res['status']}."];
        } catch (\Exception $e) {
            return ['success' => false, 'latency_ms' => 0, 'message' => $e->getMessage()];
        }
    }

    public function separate(string $audioFilePath, string $format, array $options = []): array
    {
        if (!$this->hasValidCredentials()) {
            throw new ProviderException("Karadeo API key is unconfigured.", $this->getId(), ProviderException::ERROR_INVALID_CREDENTIALS, true, 401);
        }

        $publicFileUrl = $options['publicFileUrl'] ?? null;
        if (!$publicFileUrl) {
            throw new ProviderException("Karadeo requires a publicly accessible fileUrl.", $this->getId(), ProviderException::ERROR_SERVER_ERROR, false);
        }

        $key = $this->config['api_key'] ?? getenv('KARADEO_API_KEY');
        $endpoint = $this->config['endpoint'] ?? 'https://karadeo.com/api/vocal-remover';

        $payload = [
            'fileUrl' => $publicFileUrl,
            'outputFormat' => in_array(strtolower($format), ['mp3', 'wav'], true) ? strtolower($format) : 'mp3',
        ];

        $headers = [
            "Authorization: Bearer {$key}",
            'Content-Type: application/json',
            'Accept: application/json',
        ];

        $res = $this->makeHttpRequest($endpoint, 'POST', json_encode($payload), $headers, (int)($this->config['timeout'] ?? 180));

        if ($res['status'] === 429) {
            throw new ProviderException("Karadeo rate limit exceeded (429)", $this->getId(), ProviderException::ERROR_RATE_LIMITED, true, 429);
        }
        if ($res['status'] === 401 || $res['status'] === 403) {
            throw new ProviderException("Karadeo authentication failure ({$res['status']})", $this->getId(), ProviderException::ERROR_INVALID_CREDENTIALS, true, $res['status']);
        }
        if ($res['status'] === 402) {
            throw new ProviderException("Karadeo credits exhausted (402)", $this->getId(), ProviderException::ERROR_QUOTA_EXHAUSTED, true, 402);
        }
        if ($res['status'] >= 500) {
            throw new ProviderException("Karadeo server error ({$res['status']})", $this->getId(), ProviderException::ERROR_SERVER_ERROR, true, $res['status']);
        }

        $json = json_decode($res['body'], true);
        if (!$json || !is_array($json)) {
            throw new ProviderException("Karadeo returned invalid JSON response: " . substr($res['body'], 0, 200), $this->getId(), ProviderException::ERROR_SERVER_ERROR, true);
        }

        // Check for error field in JSON
        if (isset($json['error']) || (isset($json['success']) && $json['success'] === false)) {
            $msg = $json['error'] ?? $json['message'] ?? 'Karadeo processing failed';
            if (stripos($msg, 'credit') !== false || stripos($msg, 'quota') !== false || stripos($msg, 'limit') !== false) {
                throw new ProviderException("Karadeo: {$msg}", $this->getId(), ProviderException::ERROR_QUOTA_EXHAUSTED, true, 402);
            }
            throw new ProviderException("Karadeo: {$msg}", $this->getId(), ProviderException::ERROR_SERVER_ERROR, true);
        }

        $vocalsUrl = $json['vocalUrl'] ?? $json['vocal_url'] ?? $json['vocalsUrl'] ?? null;
        $instUrl = $json['instrumentalUrl'] ?? $json['instrumental_url'] ?? $json['musicUrl'] ?? null;

        if (!$vocalsUrl || !$instUrl) {
            throw new ProviderException("Karadeo did not return vocal and instrumental URLs.", $this->getId(), ProviderException::ERROR_SERVER_ERROR, true);
        }

        // Download stems
        $vocalsData = $this->downloadFile($vocalsUrl);
        $instData = $this->downloadFile($instUrl);

        return [
            'success' => true,
            'provider' => $this->getId(),
            'job_id' => 'karadeo_' . uniqid(),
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
