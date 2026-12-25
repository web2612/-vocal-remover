<?php

declare(strict_types=1);

namespace VocalRemover\Contracts;

/**
 * Interface StorageInterface
 *
 * Contract for temporary audio input and stem output storage.
 */
interface StorageInterface
{
    /**
     * Store an uploaded input audio file.
     *
     * @param string $sourcePath Local file path or temporary upload path.
     * @param string $filename Original or sanitized file name.
     * @return string Stored file identifier or relative path.
     */
    public function storeInput(string $sourcePath, string $filename): string;

    /**
     * Store separated stem audio bytes or file.
     *
     * @param string $jobId
     * @param string $stem 'vocals' or 'instrumental'
     * @param string|resource $data Binary audio data or local file path
     * @param string $extension Default 'wav' or 'mp3'
     * @return string Relative key or path of the stored stem
     */
    public function storeStem(string $jobId, string $stem, mixed $data, string $extension = 'wav'): string;

    /**
     * Generate a secure, time-limited download URL for a stem.
     *
     * @param string $jobId
     * @param string $stem 'vocals' or 'instrumental'
     * @param int $ttlSeconds Validity lifetime (default 3600 = 1 hour)
     * @return string
     */
    public function getStemDownloadUrl(string $jobId, string $stem, int $ttlSeconds = 3600): string;

    /**
     * Generate a publicly accessible URL for Karadeo or webhook ingestion.
     *
     * @param string $storedInputKey
     * @param int $ttlSeconds
     * @return string
     */
    public function getPublicInputUrl(string $storedInputKey, int $ttlSeconds = 1800): string;

    /**
     * Stream a stem directly to HTTP output.
     *
     * @param string $jobId
     * @param string $stem
     * @return void
     */
    public function streamStem(string $jobId, string $stem): void;

    /**
     * Clean up input and stem files associated with a job.
     *
     * @param string $jobId
     * @return void
     */
    public function cleanupJob(string $jobId): void;

    /**
     * Purge all expired files older than $maxAgeSeconds.
     *
     * @param int $maxAgeSeconds Default 86400 (24 hours)
     * @return int Count of cleaned items
     */
    public function purgeExpired(int $maxAgeSeconds = 86400): int;
}
