<?php

declare(strict_types=1);

namespace VocalRemover\Exceptions;

use Exception;

/**
 * Class ProviderException
 *
 * Specific exception type representing multi-provider failures, categorization, and failover triggers.
 */
class ProviderException extends Exception
{
    public const ERROR_QUOTA_EXHAUSTED = 'quota_exhausted';
    public const ERROR_RATE_LIMITED = 'rate_limited';
    public const ERROR_INVALID_CREDENTIALS = 'invalid_credentials';
    public const ERROR_TIMEOUT = 'timeout';
    public const ERROR_SERVER_ERROR = 'server_error';
    public const ERROR_INVALID_AUDIO = 'invalid_audio';
    public const ERROR_UNAVAILABLE = 'unavailable';

    protected string $providerId;
    protected string $errorType;
    protected bool $isFailoverEligible;
    protected ?int $httpStatus;

    public function __construct(
        string $message,
        string $providerId,
        string $errorType = self::ERROR_SERVER_ERROR,
        bool $isFailoverEligible = true,
        ?int $httpStatus = null,
        ?\Throwable $previous = null
    ) {
        parent::__construct("[{$providerId}] {$message}", $httpStatus ?? 500, $previous);
        $this->providerId = $providerId;
        $this->errorType = $errorType;
        $this->isFailoverEligible = $isFailoverEligible;
        $this->httpStatus = $httpStatus;
    }

    public function getProviderId(): string
    {
        return $this->providerId;
    }

    public function getErrorType(): string
    {
        return $this->errorType;
    }

    public function isFailoverEligible(): bool
    {
        return $this->isFailoverEligible;
    }

    public function getHttpStatus(): ?int
    {
        return $this->httpStatus;
    }
}
