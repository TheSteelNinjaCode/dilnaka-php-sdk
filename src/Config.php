<?php

declare(strict_types=1);

namespace Dilnaka;

use Dilnaka\Exception\DilnakaConfigException;
use Dotenv\Dotenv;

/**
 * Client settings. Each one resolves from the explicit option, then the
 * process environment, then `.env`, then its default.
 */
final class Config
{
    public const BASE_URL = 'https://dilnaka.storage.tsnc.tech';

    /** Seconds allowed for each JSON API call. */
    public const DEFAULT_TIMEOUT = 60;

    /**
     * Seconds the single PUT or a multipart part PUT may go without progress
     * (a stall timeout; a total timeout with an injected HTTP client).
     */
    public const DEFAULT_UPLOAD_TIMEOUT = 300;

    /** Files at or above this many bytes use a resumable multipart upload. */
    public const DEFAULT_MULTIPART_THRESHOLD = 16 * 1024 * 1024;

    /** Multipart parts in flight at once; each streams its part from disk. */
    public const DEFAULT_UPLOAD_CONCURRENCY = 4;
    public const MAX_UPLOAD_CONCURRENCY = 16;

    /** Extra attempts for a JSON API call answered 429, 502, 503 or 504. */
    public const DEFAULT_MAX_RETRIES = 3;
    public const MAX_MAX_RETRIES = 10;

    /** Extra attempts for a part PUT after a network error, 408, 429 or 5xx. */
    public const DEFAULT_PART_RETRIES = 5;
    public const MAX_PART_RETRIES = 10;

    public function __construct(
        public readonly string $apiKey,
        public readonly string $baseUrl,
        public readonly int $timeout,
        public readonly int $uploadTimeout,
        public readonly int $multipartThreshold,
        public readonly int $uploadConcurrency,
        public readonly int $maxRetries,
        public readonly int $partRetries,
    ) {
    }

    /**
     * @param array{
     *   apiKey?: string,
     *   timeout?: int,
     *   uploadTimeout?: int,
     *   multipartThreshold?: int,
     *   uploadConcurrency?: int,
     *   maxRetries?: int,
     *   partRetries?: int,
     *   envFile?: string
     * } $options
     */
    public static function load(array $options = []): self
    {
        self::loadEnvFile($options['envFile'] ?? null);

        $apiKey = $options['apiKey'] ?? self::env('DILNAKA_API_KEY');

        if ($apiKey === null || $apiKey === '') {
            throw new DilnakaConfigException(
                'Missing Dilnaka API key. Set DILNAKA_API_KEY in .env or pass apiKey to Dilnaka.'
            );
        }

        if (!str_starts_with($apiKey, 'dlk_dev_') && !str_starts_with($apiKey, 'dlk_live_')) {
            throw new DilnakaConfigException(
                'Invalid Dilnaka API key format. Expected key starting with dlk_dev_ or dlk_live_.'
            );
        }

        $timeout = self::resolveInteger($options, 'timeout', 'DILNAKA_TIMEOUT', self::DEFAULT_TIMEOUT);
        $uploadTimeout = self::resolveInteger(
            $options,
            'uploadTimeout',
            'DILNAKA_UPLOAD_TIMEOUT',
            self::DEFAULT_UPLOAD_TIMEOUT,
        );
        $multipartThreshold = self::resolveInteger(
            $options,
            'multipartThreshold',
            'DILNAKA_MULTIPART_THRESHOLD',
            self::DEFAULT_MULTIPART_THRESHOLD,
        );
        $uploadConcurrency = self::resolveInteger(
            $options,
            'uploadConcurrency',
            'DILNAKA_UPLOAD_CONCURRENCY',
            self::DEFAULT_UPLOAD_CONCURRENCY,
        );
        $maxRetries = self::resolveInteger($options, 'maxRetries', 'DILNAKA_MAX_RETRIES', self::DEFAULT_MAX_RETRIES);
        $partRetries = self::resolveInteger(
            $options,
            'partRetries',
            'DILNAKA_PART_RETRIES',
            self::DEFAULT_PART_RETRIES,
        );

        self::requirePositive('timeout', $timeout);
        self::requirePositive('uploadTimeout', $uploadTimeout);
        self::requirePositive('multipartThreshold', $multipartThreshold);
        self::requireBetween('uploadConcurrency', $uploadConcurrency, 1, self::MAX_UPLOAD_CONCURRENCY);
        self::requireBetween('maxRetries', $maxRetries, 0, self::MAX_MAX_RETRIES);
        self::requireBetween('partRetries', $partRetries, 0, self::MAX_PART_RETRIES);

        return new self(
            apiKey: $apiKey,
            baseUrl: self::BASE_URL,
            timeout: $timeout,
            uploadTimeout: $uploadTimeout,
            multipartThreshold: $multipartThreshold,
            uploadConcurrency: $uploadConcurrency,
            maxRetries: $maxRetries,
            partRetries: $partRetries,
        );
    }

    private static function loadEnvFile(?string $envFile): void
    {
        if ($envFile !== null) {
            if (is_file($envFile)) {
                Dotenv::createImmutable(dirname($envFile), basename($envFile))->safeLoad();
            }

            return;
        }

        $directory = getcwd() ?: null;
        if ($directory !== null && is_file($directory . DIRECTORY_SEPARATOR . '.env')) {
            Dotenv::createImmutable($directory)->safeLoad();
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function resolveInteger(array $options, string $option, string $envName, int $default): int
    {
        if (isset($options[$option])) {
            if (!is_int($options[$option])) {
                throw new DilnakaConfigException("{$option} must be an integer.");
            }

            return $options[$option];
        }

        $raw = self::env($envName);
        if ($raw === null) {
            return $default;
        }

        $normalized = trim($raw);
        if (!preg_match('/^-?\d+$/', $normalized)) {
            throw new DilnakaConfigException("{$envName} must be an integer.");
        }

        return (int) $normalized;
    }

    private static function requirePositive(string $name, int $value): void
    {
        if ($value <= 0) {
            throw new DilnakaConfigException("{$name} must be greater than 0.");
        }
    }

    private static function requireBetween(string $name, int $value, int $min, int $max): void
    {
        if ($value < $min || $value > $max) {
            throw new DilnakaConfigException("{$name} must be between {$min} and {$max}.");
        }
    }

    private static function env(string $key): ?string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        if ($value === false || $value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }
}
