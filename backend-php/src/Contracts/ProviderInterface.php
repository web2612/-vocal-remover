<?php

declare(strict_types=1);

namespace VocalRemover\Contracts;

/**
 * Interface ProviderInterface
 *
 * Contract for all vocal separation API provider adapters.
 */
interface ProviderInterface
{
    /**
     * Unique machine identifier for this provider (e.g. 'splitbeat', 'voice_separation', 'disband', 'karadeo', 'stemconsole').
     */
    public function getId(): string;

    /**
     * User-friendly display name (e.g. 'SplitBeat (RapidAPI)').
     */
    public function getName(): string;

    /**
     * Current enabled/disabled status.
     */
    public function isEnabled(): bool;

    /**
     * Priority weight (lower number = higher selection priority, e.g. 1 is tried before 2).
     */
    public function getPriority(): int;

    /**
     * Whether the provider has configured API credentials.
     */
    public function hasValidCredentials(): bool;

    /**
     * Check if provider supports the given audio container format ('mp3', 'wav', 'm4a', 'flac').
     */
    public function supportsFormat(string $format): bool;

    /**
     * Check if provider supports the given audio duration in seconds.
     */
    public function supportsDuration(float $durationSeconds): bool;

    /**
     * Maximum file size in bytes supported by this provider.
     */
    public function getMaxFileBytes(): int;

    /**
     * Retrieve current quota status (confirmed from provider API or estimated from internal ledger).
     *
     * @return array{
     *   has_quota: bool,
     *   daily_limit: int|null,
     *   daily_used: int,
     *   monthly_limit: int|null,
     *   monthly_used: int,
     *   remaining_credits: int|null,
     *   is_confirmed: bool,
     *   reset_time: int|null
     * }
     */
    public function getQuotaStatus(): array;

    /**
     * Perform live connection & authentication test.
     *
     * @return array{success: bool, latency_ms: int, message: string}
     */
    public function testConnection(): array;

    /**
     * Execute vocal separation for an audio file.
     *
     * @param string $audioFilePath Absolute path to local audio file.
     * @param string $format Container format ('mp3', 'wav').
     * @param array $options Additional options (e.g. publicFileUrl for Karadeo, callback URL, etc.)
     * @return array{
     *   success: bool,
     *   provider: string,
     *   job_id: string,
     *   is_async: bool,
     *   vocals_url: string|null,
     *   instrumental_url: string|null,
     *   vocals_data: string|null,
     *   instrumental_data: string|null,
     *   duration: float|null,
     *   metadata: array
     * }
     * @throws \VocalRemover\Exceptions\ProviderException
     */
    public function separate(string $audioFilePath, string $format, array $options = []): array;

    /**
     * Whether the provider processes asynchronously (requires polling).
     */
    public function isAsync(): bool;

    /**
     * Poll status of an asynchronous job if applicable.
     *
     * @param string $providerJobId
     * @return array{
     *   status: string, // 'processing' | 'completed' | 'failed'
     *   percent: int,
     *   vocals_url: string|null,
     *   instrumental_url: string|null,
     *   error: string|null
     * }
     */
    public function checkJobStatus(string $providerJobId): array;
}
