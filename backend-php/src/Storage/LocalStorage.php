<?php

declare(strict_types=1);

namespace VocalRemover\Storage;

use VocalRemover\Contracts\StorageInterface;

/**
 * Class LocalStorage
 *
 * Implements secure local temporary file storage, signed token URLs,
 * and automated cleanup for input audio files and separated vocal/instrumental stems.
 */
class LocalStorage implements StorageInterface
{
    private string $baseDir;
    private string $uploadDir;
    private string $stemsDir;
    private string $baseUrl;
    private string $signingSecret;

    public function __construct(?string $baseDir = null, ?string $baseUrl = null, ?string $signingSecret = null)
    {
        $this->baseDir = $baseDir ?? dirname(__DIR__, 2) . '/storage';
        $this->uploadDir = $this->baseDir . '/uploads';
        $this->stemsDir = $this->baseDir . '/stems';
        $this->baseUrl = rtrim($baseUrl ?? (getenv('APP_URL') ?: 'http://localhost:8000'), '/');
        $this->signingSecret = $signingSecret ?? (getenv('STORAGE_SIGNING_KEY') ?: 'vocalremover-secure-signing-key-2026');

        if (!is_dir($this->uploadDir)) {
            @mkdir($this->uploadDir, 0755, true);
        }
        if (!is_dir($this->stemsDir)) {
            @mkdir($this->stemsDir, 0755, true);
        }
    }

    /**
     * @inheritDoc
     */
    public function storeInput(string $sourcePath, string $filename): string
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION)) ?: 'mp3';
        $cleanExt = in_array($ext, ['mp3', 'wav', 'm4a', 'flac'], true) ? $ext : 'mp3';
        $storedId = bin2hex(random_bytes(16));
        $destName = $storedId . '.' . $cleanExt;
        $destPath = $this->uploadDir . '/' . $destName;

        if (is_uploaded_file($sourcePath)) {
            if (!move_uploaded_file($sourcePath, $destPath)) {
                throw new \RuntimeException('Failed to save uploaded file.');
            }
        } else {
            if (!copy($sourcePath, $destPath)) {
                throw new \RuntimeException('Failed to copy input file.');
            }
        }

        return $destName;
    }

    /**
     * @inheritDoc
     */
    public function storeStem(string $jobId, string $stem, mixed $data, string $extension = 'wav'): string
    {
        $jobDir = $this->stemsDir . '/' . preg_replace('/[^a-zA-Z0-9_-]/', '', $jobId);
        if (!is_dir($jobDir)) {
            @mkdir($jobDir, 0755, true);
        }

        $cleanExt = in_array(strtolower($extension), ['wav', 'mp3'], true) ? strtolower($extension) : 'wav';
        $stemFile = $jobDir . '/' . $stem . '.' . $cleanExt;

        if (is_string($data) && file_exists($data)) {
            copy($data, $stemFile);
        } elseif (is_string($data)) {
            file_put_contents($stemFile, $data);
        } elseif (is_resource($data)) {
            $dest = fopen($stemFile, 'wb');
            stream_copy_to_stream($data, $dest);
            fclose($dest);
        } else {
            throw new \InvalidArgumentException('Invalid stem data provided.');
        }

        return "{$jobId}/{$stem}.{$cleanExt}";
    }

    /**
     * @inheritDoc
     */
    public function getStemDownloadUrl(string $jobId, string $stem, int $ttlSeconds = 3600): string
    {
        $expires = time() + $ttlSeconds;
        $cleanJobId = preg_replace('/[^a-zA-Z0-9_-]/', '', $jobId);
        $signature = hash_hmac('sha256', "stem:{$cleanJobId}:{$stem}:{$expires}", $this->signingSecret);

        return "{$this->baseUrl}/api/v1/jobs/{$cleanJobId}/stems/{$stem}?expires={$expires}&sig={$signature}";
    }

    /**
     * Verify signed stem request.
     */
    public function verifyStemSignature(string $jobId, string $stem, int $expires, string $signature): bool
    {
        if ($expires < time()) {
            return false;
        }
        $expected = hash_hmac('sha256', "stem:{$jobId}:{$stem}:{$expires}", $this->signingSecret);
        return hash_equals($expected, $signature);
    }

    /**
     * @inheritDoc
     */
    public function getPublicInputUrl(string $storedInputKey, int $ttlSeconds = 1800): string
    {
        $cleanKey = basename($storedInputKey);
        $expires = time() + $ttlSeconds;
        $signature = hash_hmac('sha256', "input:{$cleanKey}:{$expires}", $this->signingSecret);

        return "{$this->baseUrl}/api/v1/temporary-input/{$cleanKey}?expires={$expires}&sig={$signature}";
    }

    /**
     * Verify signed input URL.
     */
    public function verifyInputSignature(string $filename, int $expires, string $signature): bool
    {
        if ($expires < time()) {
            return false;
        }
        $expected = hash_hmac('sha256', "input:{$filename}:{$expires}", $this->signingSecret);
        return hash_equals($expected, $signature);
    }

    /**
     * Get absolute path for an input key.
     */
    public function getInputPath(string $storedInputKey): ?string
    {
        $path = $this->uploadDir . '/' . basename($storedInputKey);
        return file_exists($path) ? $path : null;
    }

    /**
     * Get absolute path for a stem file.
     */
    public function getStemPath(string $jobId, string $stem): ?string
    {
        $jobDir = $this->stemsDir . '/' . preg_replace('/[^a-zA-Z0-9_-]/', '', $jobId);
        foreach (['wav', 'mp3'] as $ext) {
            $path = "{$jobDir}/{$stem}.{$ext}";
            if (file_exists($path)) {
                return $path;
            }
        }
        return null;
    }

    /**
     * @inheritDoc
     */
    public function streamStem(string $jobId, string $stem): void
    {
        $path = $this->getStemPath($jobId, $stem);
        if (!$path || !file_exists($path)) {
            http_response_code(404);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Stem not found or expired.']);
            exit;
        }

        $size = filesize($path);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = $ext === 'mp3' ? 'audio/mpeg' : 'audio/wav';

        header('Content-Type: ' . $mime);
        header('Content-Length: ' . $size);
        header('Accept-Ranges: bytes');
        header('Cache-Control: private, max-age=3600');
        header('Content-Disposition: attachment; filename="' . $stem . '.' . $ext . '"');

        $fp = fopen($path, 'rb');
        fpassthru($fp);
        fclose($fp);
        exit;
    }

    /**
     * @inheritDoc
     */
    public function cleanupJob(string $jobId): void
    {
        $jobDir = $this->stemsDir . '/' . preg_replace('/[^a-zA-Z0-9_-]/', '', $jobId);
        if (is_dir($jobDir)) {
            $files = glob($jobDir . '/*');
            if ($files) {
                foreach ($files as $f) {
                    @unlink($f);
                }
            }
            @rmdir($jobDir);
        }
    }

    /**
     * Delete an input audio file.
     */
    public function deleteInput(string $storedInputKey): void
    {
        $path = $this->uploadDir . '/' . basename($storedInputKey);
        if (file_exists($path)) {
            @unlink($path);
        }
    }

    /**
     * @inheritDoc
     */
    public function purgeExpired(int $maxAgeSeconds = 86400): int
    {
        $count = 0;
        $now = time();

        // Purge uploads
        foreach (glob($this->uploadDir . '/*') ?: [] as $file) {
            if (is_file($file) && ($now - filemtime($file)) > $maxAgeSeconds) {
                @unlink($file);
                $count++;
            }
        }

        // Purge stem directories
        foreach (glob($this->stemsDir . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (($now - filemtime($dir)) > $maxAgeSeconds) {
                $files = glob($dir . '/*');
                if ($files) {
                    foreach ($files as $f) {
                        @unlink($f);
                    }
                }
                @rmdir($dir);
                $count++;
            }
        }

        return $count;
    }
}
