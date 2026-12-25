<?php

declare(strict_types=1);

namespace VocalRemover\Database;

use SQLite3;

/**
 * Class DatabaseManager
 *
 * Persistent SQLite job and audit ledger database driver.
 * Stores audio jobs, provider rotation history, and failover logs.
 */
class DatabaseManager
{
    private ?SQLite3 $db = null;
    private string $dbPath;

    public function __construct(?string $storageDir = null)
    {
        $dir = $storageDir ?? dirname(__DIR__, 2) . '/storage/data';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $this->dbPath = $dir . '/vocalremover.sqlite';
        $this->init();
    }

    private function init(): void
    {
        try {
            if (class_exists('SQLite3')) {
                $this->db = new SQLite3($this->dbPath);
                $this->db->busyTimeout(5000);
                $this->db->exec('PRAGMA journal_mode = WAL;');
                $this->createTables();
            }
        } catch (\Throwable $e) {
            // Fallback gracefully to JSON ledger if SQLite3 driver is unavailable
            $this->db = null;
        }
    }

    private function createTables(): void
    {
        if (!$this->db) return;

        $this->db->exec("
            CREATE TABLE IF NOT EXISTS audio_jobs (
                id TEXT PRIMARY KEY,
                provider_id TEXT NOT NULL,
                input_filename TEXT NOT NULL,
                format TEXT NOT NULL DEFAULT 'mp3',
                file_bytes INTEGER NOT NULL DEFAULT 0,
                duration_seconds REAL NOT NULL DEFAULT 0.0,
                state TEXT NOT NULL DEFAULT 'queued',
                percent INTEGER NOT NULL DEFAULT 0,
                vocals_url TEXT NULL,
                instrumental_url TEXT NULL,
                failover_count INTEGER NOT NULL DEFAULT 0,
                error_message TEXT NULL,
                created_at INTEGER NOT NULL,
                completed_at INTEGER NULL
            );
            CREATE INDEX IF NOT EXISTS idx_jobs_created ON audio_jobs(created_at);

            CREATE TABLE IF NOT EXISTS failover_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id TEXT NOT NULL,
                provider_id TEXT NOT NULL,
                error_type TEXT NOT NULL,
                http_status INTEGER NULL,
                message TEXT NOT NULL,
                created_at INTEGER NOT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_failover_job ON failover_logs(job_id);
        ");
    }

    public function recordJob(
        string $jobId,
        string $providerId,
        string $filename,
        string $format,
        int $fileBytes,
        float $duration,
        string $state,
        int $percent,
        ?string $vocalsUrl = null,
        ?string $instUrl = null,
        int $failoverCount = 0,
        ?string $error = null
    ): void {
        if (!$this->db) return;

        $stmt = $this->db->prepare("
            INSERT INTO audio_jobs (
                id, provider_id, input_filename, format, file_bytes,
                duration_seconds, state, percent, vocals_url, instrumental_url,
                failover_count, error_message, created_at, completed_at
            ) VALUES (
                :id, :provider_id, :filename, :format, :file_bytes,
                :duration, :state, :percent, :vocals_url, :inst_url,
                :failover_count, :error, :created_at, :completed_at
            ) ON CONFLICT(id) DO UPDATE SET
                state = excluded.state,
                percent = excluded.percent,
                vocals_url = excluded.vocals_url,
                instrumental_url = excluded.instrumental_url,
                completed_at = excluded.completed_at,
                error_message = excluded.error_message;
        ");

        if (!$stmt) return;

        $now = time();
        $completed = ($state === 'complete' || $state === 'failed') ? $now : null;

        $stmt->bindValue(':id', $jobId, SQLITE3_TEXT);
        $stmt->bindValue(':provider_id', $providerId, SQLITE3_TEXT);
        $stmt->bindValue(':filename', $filename, SQLITE3_TEXT);
        $stmt->bindValue(':format', $format, SQLITE3_TEXT);
        $stmt->bindValue(':file_bytes', $fileBytes, SQLITE3_INTEGER);
        $stmt->bindValue(':duration', $duration, SQLITE3_FLOAT);
        $stmt->bindValue(':state', $state, SQLITE3_TEXT);
        $stmt->bindValue(':percent', $percent, SQLITE3_INTEGER);
        $stmt->bindValue(':vocals_url', $vocalsUrl, SQLITE3_TEXT);
        $stmt->bindValue(':inst_url', $instUrl, SQLITE3_TEXT);
        $stmt->bindValue(':failover_count', $failoverCount, SQLITE3_INTEGER);
        $stmt->bindValue(':error', $error, SQLITE3_TEXT);
        $stmt->bindValue(':created_at', $now, SQLITE3_INTEGER);
        $stmt->bindValue(':completed_at', $completed, SQLITE3_INTEGER);

        $stmt->execute();
    }

    public function recordFailover(string $jobId, string $providerId, string $errorType, ?int $httpStatus, string $message): void
    {
        if (!$this->db) return;

        $stmt = $this->db->prepare("
            INSERT INTO failover_logs (job_id, provider_id, error_type, http_status, message, created_at)
            VALUES (:job_id, :provider_id, :error_type, :http_status, :message, :created_at)
        ");

        if (!$stmt) return;

        $stmt->bindValue(':job_id', $jobId, SQLITE3_TEXT);
        $stmt->bindValue(':provider_id', $providerId, SQLITE3_TEXT);
        $stmt->bindValue(':error_type', $errorType, SQLITE3_TEXT);
        $stmt->bindValue(':http_status', $httpStatus, SQLITE3_INTEGER);
        $stmt->bindValue(':message', $message, SQLITE3_TEXT);
        $stmt->bindValue(':created_at', time(), SQLITE3_INTEGER);

        $stmt->execute();
    }
}
