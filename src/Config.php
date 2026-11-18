<?php

declare(strict_types=1);

namespace Dilnaka;

use Dilnaka\Exception\DilnakaConfigException;
use Dotenv\Dotenv;

final class Config
{
    public const BASE_URL = 'https://dilnaka.storage.tsnc.tech';

    /**
     * Files at or above this size use the resumable multipart upload flow
     * instead of a single presigned PUT.
     */
    public const DEFAULT_MULTIPART_THRESHOLD = 100 * 1024 * 1024;

    /**
     * Per-request transfer timeout (seconds) for the single PUT or each
     * multipart part. Decoupled from the JSON API timeout so large chunks over
     * slow links do not time out.
     */
    public const DEFAULT_UPLOAD_TIMEOUT = 300;

    /**
     * Multipart parts in flight at once. Each holds one part buffer in memory.
     */
    public const DEFAULT_UPLOAD_CONCURRENCY = 4;
    public const MAX_UPLOAD_CONCURRENCY = 16;

    /**
     * Extra attempts for a JSON API call answered 429, 502, 503 or 504.
     */
    public const DEFAULT_MAX_RETRIES = 3;
    public const MAX_MAX_RETRIES = 10;

    public function __construct(
        public readonly string $apiKey,
        public readonly string $baseUrl,
        public readonly int $timeout,
        public readonly int $multipartThreshold = self::DEFAULT_MULTIPART_THRESHOLD,
        public readonly int $uploadTimeout = self::DEFAULT_UPLOAD_TIMEOUT,
        public readonly int $uploadConcurrency = self::DEFAULT_UPLOAD_CONCURRENCY,
        public readonly int $maxRetries = self::DEFAULT_MAX_RETRIES,
    ) {
    }

    /**
     * @param array{apiKey?: string, timeout?: int, envFile?: string, multipartThreshold?: int, uploadTimeout?: int, uploadConcurrency?: int, maxRetries?: int} $options
     */
    public static function load(array $options = []): self
    {
        self::loadEnvFile($options['envFile'] ?? null);

        $apiKey = $options['apiKey'] ?? self::env('DILNAKA_API_KEY');
        $timeout = self::resolveTimeout($options['timeout'] ?? null);
        $multipartThreshold = self::resolveMultipartThreshold($options['multipartThreshold'] ?? null);
        $uploadTimeout = self::resolveUploadTimeout($options['uploadTimeout'] ?? null);
        $uploadConcurrency = self::resolveInteger(
            $options['uploadConcurrency'] ?? null,
            'DILNAKA_UPLOAD_CONCURRENCY',
            self::DEFAULT_UPLOAD_CONCURRENCY,
        );
        $maxRetries = self::resolveInteger(
            $options['maxRetries'] ?? null,
            'DILNAKA_MAX_RETRIES',
            self::DEFAULT_MAX_RETRIES,
        );

        if (!$apiKey) {
            throw new DilnakaConfigException(
                'Missing Dilnaka API key. Set DILNAKA_API_KEY in .env or pass apiKey to Dilnaka.'
            );
        }

        if (!str_starts_with($apiKey, 'dlk_dev_') && !str_starts_with($apiKey, 'dlk_live_')) {
            throw new DilnakaConfigException(
                'Invalid Dilnaka API key format. Expected key starting with dlk_dev_ or dlk_live_.'
            );
        }

        if ($timeout <= 0) {
            throw new DilnakaConfigException('timeout must be greater than 0.');
        }

        if ($multipartThreshold <= 0) {
            throw new DilnakaConfigException('multipartThreshold must be greater than 0.');
        }

        if ($uploadTimeout <= 0) {
            throw new DilnakaConfigException('uploadTimeout must be greater than 0.');
        }

        if ($uploadConcurrency < 1 || $uploadConcurrency > self::MAX_UPLOAD_CONCURRENCY) {
            throw new DilnakaConfigException(
                'uploadConcurrency must be between 1 and ' . self::MAX_UPLOAD_CONCURRENCY . '.'
            );
        }

        if ($maxRetries < 0 || $maxRetries > self::MAX_MAX_RETRIES) {
            throw new DilnakaConfigException('maxRetries must be between 0 and ' . self::MAX_MAX_RETRIES . '.');
        }

        return new self(
            apiKey: $apiKey,
            baseUrl: self::BASE_URL,
            timeout: $timeout,
            multipartThreshold: $multipartThreshold,
            uploadTimeout: $uploadTimeout,
            uploadConcurrency: $uploadConcurrency,
            maxRetries: $maxRetries,
        );
    }

    private static function loadEnvFile(?string $envFile): void
    {
        if ($envFile !== null) {
            $directory = dirname($envFile);
            $filename = basename($envFile);

            if (is_file($envFile)) {
                Dotenv::createImmutable($directory, $filename)->safeLoad();
            }

            return;
        }

        $directory = getcwd() ?: null;
        if ($directory !== null && is_file($directory . DIRECTORY_SEPARATOR . '.env')) {
            Dotenv::createImmutable($directory)->safeLoad();
        }
    }

    private static function resolveTimeout(?int $explicitTimeout): int
    {
        if ($explicitTimeout !== null) {
            return $explicitTimeout;
        }

        $rawTimeout = self::env('DILNAKA_TIMEOUT') ?? '60';
        $normalizedTimeout = trim($rawTimeout);

        if (!preg_match('/^-?\d+$/', $normalizedTimeout)) {
            throw new DilnakaConfigException('DILNAKA_TIMEOUT must be an integer.');
        }

        return (int) $normalizedTimeout;
    }

    private static function resolveMultipartThreshold(?int $explicitThreshold): int
    {
        if ($explicitThreshold !== null) {
            return $explicitThreshold;
        }

        $rawThreshold = self::env('DILNAKA_MULTIPART_THRESHOLD') ?? (string) self::DEFAULT_MULTIPART_THRESHOLD;
        $normalizedThreshold = trim($rawThreshold);

        if (!preg_match('/^-?\d+$/', $normalizedThreshold)) {
            throw new DilnakaConfigException('DILNAKA_MULTIPART_THRESHOLD must be an integer.');
        }

        return (int) $normalizedThreshold;
    }

    private static function resolveUploadTimeout(?int $explicitUploadTimeout): int
    {
        if ($explicitUploadTimeout !== null) {
            return $explicitUploadTimeout;
        }

        $rawUploadTimeout = self::env('DILNAKA_UPLOAD_TIMEOUT') ?? (string) self::DEFAULT_UPLOAD_TIMEOUT;
        $normalizedUploadTimeout = trim($rawUploadTimeout);

        if (!preg_match('/^-?\d+$/', $normalizedUploadTimeout)) {
            throw new DilnakaConfigException('DILNAKA_UPLOAD_TIMEOUT must be an integer.');
        }

        return (int) $normalizedUploadTimeout;
    }

    private static function resolveInteger(?int $explicit, string $envName, int $default): int
    {
        if ($explicit !== null) {
            return $explicit;
        }

        $normalized = trim(self::env($envName) ?? (string) $default);

        if (!preg_match('/^-?\d+$/', $normalized)) {
            throw new DilnakaConfigException("{$envName} must be an integer.");
        }

        return (int) $normalized;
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
