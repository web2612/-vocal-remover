<?php

declare(strict_types=1);

namespace VocalRemover\Providers;

use VocalRemover\Exceptions\ProviderException;

/**
 * Class AudioShakeProvider
 *
 * Provider 6: AudioShake (Optional future provider)
 * Documentation: https://audioshake.ai/api
 * Kept disabled by default until official credentials, pricing tier, and webhook endpoints are verified.
 */
class AudioShakeProvider extends AbstractProvider
{
    public const ID = 'audioshake';

    public function getId(): string
    {
        return self::ID;
    }

    public function getName(): string
    {
        return 'AudioShake (Standby / Future)';
    }

    public function isEnabled(): bool
    {
        // Explicitly disabled by default per project specification
        return (bool)($this->config['enabled'] ?? false);
    }

    public function isAsync(): bool
    {
        return true;
    }

    public function hasValidCredentials(): bool
    {
        $key = $this->config['api_key'] ?? getenv('AUDIOSHAKE_API_KEY') ?: '';
        return !empty($key) && $key !== 'YOUR_AUDIOSHAKE_API_KEY';
    }

    public function testConnection(): array
    {
        if (!$this->isEnabled()) {
            return ['success' => false, 'latency_ms' => 0, 'message' => 'AudioShake is in standby mode (disabled by default).'];
        }

        if (!$this->hasValidCredentials()) {
            return ['success' => false, 'latency_ms' => 0, 'message' => 'Missing AudioShake API Key.'];
        }

        return ['success' => false, 'latency_ms' => 0, 'message' => 'AudioShake integration contract pending credential verification.'];
    }

    public function separate(string $audioFilePath, string $format, array $options = []): array
    {
        if (!$this->isEnabled()) {
            throw new ProviderException("AudioShake is disabled pending verified credentials.", $this->getId(), ProviderException::ERROR_UNAVAILABLE, true, 503);
        }

        throw new ProviderException("AudioShake is in standby mode. Use active providers.", $this->getId(), ProviderException::ERROR_UNAVAILABLE, true, 503);
    }
}
