<?php

declare(strict_types=1);

namespace VocalRemover\Providers;

use VocalRemover\Contracts\ProviderInterface;
use VocalRemover\Exceptions\ProviderException;
use VocalRemover\Ledger\QuotaLedger;

/**
 * Class AbstractProvider
 *
 * Base implementation providing shared HTTP client routines, audio format validation,
 * quota status retrieval, and standardized error parsing across all API providers.
 */
abstract class AbstractProvider implements ProviderInterface
{
    protected array $config;
    protected QuotaLedger $ledger;

    public function __construct(array $config, QuotaLedger $ledger)
    {
        $this->config = $config;
        $this->ledger = $ledger;
    }

    public function isEnabled(): bool
    {
        return (bool)($this->config['enabled'] ?? true);
    }

    public function getPriority(): int
    {
        return (int)($this->config['priority'] ?? 10);
    }

    public function supportsFormat(string $format): bool
    {
        $supported = $this->config['supported_formats'] ?? ['mp3', 'wav'];
        return in_array(strtolower($format), $supported, true);
    }

    public function supportsDuration(float $durationSeconds): bool
    {
        $maxSec = (float)($this->config['max_duration_seconds'] ?? 600.0);
        return $durationSeconds > 0 && $durationSeconds <= $maxSec;
    }

    public function getMaxFileBytes(): int
    {
        return (int)($this->config['max_file_bytes'] ?? (100 * 1024 * 1024));
    }

    public function getQuotaStatus(): array
    {
        $ledgerData = $this->ledger->getProviderData($this->getId(), [
            'daily_limit' => $this->config['daily_quota'] ?? null,
            'monthly_limit' => $this->config['monthly_quota'] ?? null,
            'initial_credits' => $this->config['initial_credits'] ?? null,
        ]);

        return [
            'has_quota' => $this->ledger->hasQuota($this->getId()),
            'daily_limit' => $ledgerData['daily_limit'] ?? null,
            'daily_used' => $ledgerData['daily_requests'] ?? 0,
            'monthly_limit' => $ledgerData['monthly_limit'] ?? null,
            'monthly_used' => $ledgerData['monthly_requests'] ?? 0,
            'remaining_credits' => $ledgerData['remaining_credits'] ?? null,
            'is_confirmed' => (bool)($ledgerData['is_confirmed'] ?? false),
            'reset_time' => $ledgerData['reset_time'] ?? null,
        ];
    }

    /**
     * Helper to download binary audio from a remote URL.
     */
    protected function downloadFile(string $url, int $timeoutSeconds = 60): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_USERAGENT => 'VocalRemover-MultiProvider/2.0',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_OPTIONS => defined('CURLSSLOPT_NATIVE_CA') ? CURLSSLOPT_NATIVE_CA : 0,
        ]);

        $data = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($data === false || $httpCode < 200 || $httpCode >= 300) {
            throw new ProviderException(
                "Failed to download audio result from {$url} (HTTP {$httpCode}: {$error})",
                $this->getId(),
                ProviderException::ERROR_SERVER_ERROR,
                true,
                $httpCode
            );
        }

        return $data;
    }

    /**
     * Standardized cURL request helper.
     */
    protected function makeHttpRequest(
        string $url,
        string $method = 'GET',
        mixed $body = null,
        array $headers = [],
        int $timeout = 60
    ): array {
        $ch = curl_init($url);

        $defaultHeaders = ['User-Agent: VocalRemover-MultiProvider/2.0'];
        $allHeaders = array_merge($defaultHeaders, $headers);

        $curlOptions = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $allHeaders,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_OPTIONS => defined('CURLSSLOPT_NATIVE_CA') ? CURLSSLOPT_NATIVE_CA : 0,
            CURLOPT_FOLLOWLOCATION => true,
        ];

        if ($body !== null) {
            $curlOptions[CURLOPT_POSTFIELDS] = $body;
        }

        curl_setopt_array($ch, $curlOptions);

        $responseBody = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $latencyMs = (int)(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000);
        $curlError = curl_error($ch);
        $curlErrno = curl_errno($ch);
        curl_close($ch);

        if ($curlErrno === CURLE_OPERATION_TIMEDOUT) {
            throw new ProviderException("Request timed out after {$timeout}s", $this->getId(), ProviderException::ERROR_TIMEOUT, true, 408);
        }

        if ($curlErrno !== CURLE_OK) {
            throw new ProviderException("Connection failed: {$curlError}", $this->getId(), ProviderException::ERROR_UNAVAILABLE, true, 503);
        }

        return [
            'status' => $httpCode,
            'body' => $responseBody ?: '',
            'latency_ms' => $latencyMs,
        ];
    }

    public function isAsync(): bool
    {
        return false;
    }

    public function checkJobStatus(string $providerJobId): array
    {
        return [
            'status' => 'completed',
            'percent' => 100,
            'vocals_url' => null,
            'instrumental_url' => null,
            'error' => null,
        ];
    }
}
