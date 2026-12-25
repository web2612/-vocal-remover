<?php

declare(strict_types=1);

namespace VocalRemover\Engine;

use VocalRemover\Contracts\ProviderInterface;
use VocalRemover\Contracts\StorageInterface;
use VocalRemover\Database\DatabaseManager;
use VocalRemover\Exceptions\ProviderException;
use VocalRemover\Ledger\QuotaLedger;

/**
 * Class ProviderManager
 *
 * Centralized Multi-Provider AI Vocal Remover Orchestrator.
 * Selects the optimal provider based on quota, credentials, file compatibility, priority,
 * and executes automatic circuit-breaking and seamless failover.
 */
class ProviderManager
{
    /** @var array<string, ProviderInterface> */
    private array $providers = [];
    private QuotaLedger $ledger;
    private CircuitBreaker $circuitBreaker;
    private StorageInterface $storage;
    private DatabaseManager $database;
    private string $logFile;

    public const BUSY_MESSAGE = 'Audio processing is temporarily busy. Please try again shortly.';

    public function __construct(QuotaLedger $ledger, StorageInterface $storage, ?string $logDir = null)
    {
        $this->ledger = $ledger;
        $this->circuitBreaker = new CircuitBreaker($ledger);
        $this->storage = $storage;
        $dir = $logDir ?? dirname(__DIR__, 2) . '/storage/data';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $this->logFile = $dir . '/orchestrator.log';
        $this->database = new DatabaseManager($dir);
    }

    public function registerProvider(ProviderInterface $provider): void
    {
        $this->providers[$provider->getId()] = $provider;
    }

    /**
     * @return array<string, ProviderInterface>
     */
    public function getProviders(): array
    {
        return $this->providers;
    }

    public function getProvider(string $id): ?ProviderInterface
    {
        return $this->providers[$id] ?? null;
    }

    public function getLedger(): QuotaLedger
    {
        return $this->ledger;
    }

    public function getCircuitBreaker(): CircuitBreaker
    {
        return $this->circuitBreaker;
    }

    /**
     * Log orchestration events (sanitized, no API keys).
     */
    public function log(string $level, string $message, array $context = []): void
    {
        $entry = json_encode([
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'level' => strtoupper($level),
            'message' => $message,
            'context' => $context,
        ], JSON_UNESCAPED_SLASHES);

        @file_put_contents($this->logFile, $entry . PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    /**
     * Get recent logs.
     */
    public function getRecentLogs(int $limit = 50): array
    {
        if (!file_exists($this->logFile)) {
            return [];
        }

        $lines = file($this->logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $slice = array_slice($lines, -$limit);
        $logs = [];

        foreach (array_reverse($slice) as $line) {
            $parsed = json_decode($line, true);
            if (is_array($parsed)) {
                $logs[] = $parsed;
            }
        }

        return $logs;
    }

    /**
     * Select the best candidate providers in priority order for the given audio.
     *
     * @return ProviderInterface[]
     */
    public function getCandidateProviders(string $format, float $durationSeconds, int $fileBytes): array
    {
        $candidates = [];

        foreach ($this->providers as $provider) {
            // 1. Must be enabled
            if (!$provider->isEnabled()) {
                continue;
            }

            // 2. Must have valid credentials configured
            if (!$provider->hasValidCredentials()) {
                continue;
            }

            // 3. Must support container format
            if (!$provider->supportsFormat($format)) {
                continue;
            }

            // 4. Must support audio duration
            if ($durationSeconds > 0 && !$provider->supportsDuration($durationSeconds)) {
                continue;
            }

            // 5. Must satisfy file size limit
            if ($fileBytes > $provider->getMaxFileBytes()) {
                continue;
            }

            // 6. Circuit breaker check (not in cooldown)
            if (!$this->circuitBreaker->isAvailable($provider->getId())) {
                continue;
            }

            // 7. Quota check
            if (!$this->ledger->hasQuota($provider->getId())) {
                continue;
            }

            $candidates[] = $provider;
        }

        // Sort candidates by priority (ascending: 1, 2, 3...)
        usort($candidates, function (ProviderInterface $a, ProviderInterface $b) {
            return $a->getPriority() <=> $b->getPriority();
        });

        return $candidates;
    }

    /**
     * Execute vocal separation with automated provider rotation and failover.
     *
     * @param string $inputFilePath Absolute local path to audio file.
     * @param string $format 'mp3' or 'wav'
     * @param float $durationSeconds Duration in seconds
     * @param array $options Options (e.g. storedInputKey for Karadeo public URL generation)
     * @return array
     * @throws ProviderException
     */
    public function processAudio(
        string $inputFilePath,
        string $format,
        float $durationSeconds = 0.0,
        array $options = []
    ): array {
        $fileBytes = file_exists($inputFilePath) ? filesize($inputFilePath) : 0;
        $candidates = $this->getCandidateProviders($format, $durationSeconds, $fileBytes);

        if (empty($candidates)) {
            $this->log('warning', 'No candidate providers available.', [
                'format' => $format,
                'duration' => $durationSeconds,
                'file_bytes' => $fileBytes,
            ]);
            throw new ProviderException(
                self::BUSY_MESSAGE,
                'orchestrator',
                ProviderException::ERROR_UNAVAILABLE,
                false,
                503
            );
        }

        $jobId = 'job_' . bin2hex(random_bytes(16));
        $failoverTrail = [];

        foreach ($candidates as $provider) {
            $providerId = $provider->getId();
            $this->log('info', "Attempting separation with provider: {$providerId}", ['job_id' => $jobId]);

            try {
                // If provider needs a public URL (e.g. Karadeo), generate signed public temporary URL
                $providerOptions = $options;
                if ($providerId === 'karadeo' && isset($options['stored_input_key'])) {
                    $providerOptions['publicFileUrl'] = $this->storage->getPublicInputUrl($options['stored_input_key'], 1800);
                }

                $result = $provider->separate($inputFilePath, $format, $providerOptions);

                // Check and store stems
                $vocalsData = $result['vocals_data'] ?? null;
                $instData = $result['instrumental_data'] ?? null;

                if (!$vocalsData && !empty($result['vocals_url'])) {
                    $vocalsData = file_get_contents($result['vocals_url']);
                }
                if (!$instData && !empty($result['instrumental_url'])) {
                    $instData = file_get_contents($result['instrumental_url']);
                }

                if (!$vocalsData || !$instData) {
                    throw new ProviderException("Separated stems data was incomplete", $providerId, ProviderException::ERROR_SERVER_ERROR, true);
                }

                // Store stems locally / persistently
                $this->storage->storeStem($jobId, 'vocals', $vocalsData, 'wav');
                $this->storage->storeStem($jobId, 'instrumental', $instData, 'wav');

                // Generate secure download URLs
                $vocalsDownloadUrl = $this->storage->getStemDownloadUrl($jobId, 'vocals');
                $instDownloadUrl = $this->storage->getStemDownloadUrl($jobId, 'instrumental');

                // Success bookkeeping
                $this->ledger->recordSuccess($providerId, $durationSeconds);
                $this->circuitBreaker->recordSuccess($providerId);
                $this->database->recordJob(
                    $jobId,
                    $providerId,
                    basename($inputFilePath),
                    $format,
                    $fileBytes,
                    $durationSeconds,
                    'complete',
                    100,
                    $vocalsDownloadUrl,
                    $instDownloadUrl,
                    count($failoverTrail)
                );

                // Cleanup input if provider required temporary public URL
                if (isset($options['stored_input_key']) && $providerId === 'karadeo') {
                    if (method_exists($this->storage, 'deleteInput')) {
                        $this->storage->deleteInput($options['stored_input_key']);
                    }
                }

                $this->log('info', "Separation successful with provider: {$providerId}", [
                    'job_id' => $jobId,
                    'failover_count' => count($failoverTrail),
                ]);

                return [
                    'success' => true,
                    'job_id' => $jobId,
                    'provider' => $providerId,
                    'duration' => $durationSeconds ?: ($result['duration'] ?? 0.0),
                    'vocals_url' => $vocalsDownloadUrl,
                    'instrumental_url' => $instDownloadUrl,
                    'expires_at' => time() + 3600,
                    'failover_trail' => $failoverTrail,
                ];
            } catch (ProviderException $e) {
                $errorType = $e->getErrorType();
                $httpStatus = $e->getHttpStatus();
                $msg = $e->getMessage();

                $failoverTrail[] = [
                    'provider' => $providerId,
                    'error_type' => $errorType,
                    'http_status' => $httpStatus,
                    'message' => $msg,
                    'timestamp' => time(),
                ];

                $this->log('warning', "Provider {$providerId} failed: {$msg}", [
                    'error_type' => $errorType,
                    'http_status' => $httpStatus,
                ]);

                // Record persistent failover log & trip circuit breaker
                $this->database->recordFailover($jobId, $providerId, $errorType, $httpStatus, $msg);
                $this->circuitBreaker->trip($providerId, $errorType, $httpStatus);

                // If not failover eligible (e.g. invalid audio file), don't failover
                if (!$e->isFailoverEligible()) {
                    throw $e;
                }

                // Continue to next available provider in loop
            } catch (\Throwable $t) {
                $failoverTrail[] = [
                    'provider' => $providerId,
                    'error_type' => 'unexpected_error',
                    'message' => $t->getMessage(),
                    'timestamp' => time(),
                ];

                $this->log('error', "Unexpected exception with provider {$providerId}: {$t->getMessage()}");
                $this->circuitBreaker->trip($providerId, 'server_error', 500);
            }
        }

        // All providers were attempted and failed
        $this->log('critical', 'All vocal removal providers failed.', ['failover_trail' => $failoverTrail]);
        $this->database->recordJob(
            $jobId,
            'none',
            basename($inputFilePath),
            $format,
            $fileBytes,
            $durationSeconds,
            'failed',
            0,
            null,
            null,
            count($failoverTrail),
            self::BUSY_MESSAGE
        );

        throw new ProviderException(
            self::BUSY_MESSAGE,
            'orchestrator',
            ProviderException::ERROR_UNAVAILABLE,
            false,
            503
        );
    }
}
