<?php

declare(strict_types=1);

namespace VocalRemover\Utils;

/**
 * Class EnvLoader
 *
 * Lightweight, zero-dependency .env environment variable parser.
 * Loads variables into getenv(), $_ENV, and $_SERVER without overwriting
 * existing environment variables set by the host or container environment.
 */
class EnvLoader
{
    public static function load(?string $dir = null): void
    {
        $dir = $dir ?: dirname(__DIR__, 2);
        $candidates = [
            $dir . '/.env',
            dirname($dir) . '/.env',
            $dir . '/backend-php/.env',
        ];

        foreach ($candidates as $filePath) {
            if (file_exists($filePath) && is_readable($filePath)) {
                self::parseFile($filePath);
                break;
            }
        }
    }

    public static function parseFile(string $filePath): void
    {
        $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $line = trim($line);

            // Ignore comments and empty lines
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
                continue;
            }

            if (!str_contains($line, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $line, 2);
            $name = trim($name);
            $value = trim($value);

            // Remove surrounding single or double quotes
            if (
                (str_starts_with($value, '"') && str_ends_with($value, '"')) ||
                (str_starts_with($value, "'") && str_ends_with($value, "'"))
            ) {
                $value = substr($value, 1, -1);
            }

            // Do not overwrite existing environment variables set by host
            if (getenv($name) === false) {
                putenv("{$name}={$value}");
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;
            }
        }
    }
}
