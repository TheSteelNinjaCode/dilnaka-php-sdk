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

    public function __construct(
        public readonly string $apiKey,
        public readonly string $baseUrl,
        public readonly int $timeout,
        public readonly int $multipartThreshold = self::DEFAULT_MULTIPART_THRESHOLD,
        public readonly int $uploadTimeout = self::DEFAULT_UPLOAD_TIMEOUT,
    ) {
    }

    /**
     * @param array{apiKey?: string, timeout?: int, envFile?: string, multipartThreshold?: int, uploadTimeout?: int} $options
     */
    public static function load(array $options = []): self
    {
        self::loadEnvFile($options['envFile'] ?? null);

        $apiKey = $options['apiKey'] ?? self::env('DILNAKA_API_KEY');
        $timeout = self::resolveTimeout($options['timeout'] ?? null);
        $multipartThreshold = self::resolveMultipartThreshold($options['multipartThreshold'] ?? null);
        $uploadTimeout = self::resolveUploadTimeout($options['uploadTimeout'] ?? null);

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

        return new self(
            apiKey: $apiKey,
            baseUrl: self::BASE_URL,
            timeout: $timeout,
            multipartThreshold: $multipartThreshold,
            uploadTimeout: $uploadTimeout,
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

    private static function env(string $key): ?string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        if ($value === false || $value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }
}
