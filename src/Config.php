<?php

declare(strict_types=1);

namespace Dilnaka;

use Dilnaka\Exception\DilnakaConfigException;
use Dotenv\Dotenv;

final class Config
{
    public const BASE_URL = 'https://dilnaka.storage.tsnc.tech';

    public function __construct(
        public readonly string $apiKey,
        public readonly string $baseUrl,
        public readonly int $timeout,
    ) {
    }

    /**
     * @param array{apiKey?: string, timeout?: int, envFile?: string} $options
     */
    public static function load(array $options = []): self
    {
        self::loadEnvFile($options['envFile'] ?? null);

        $apiKey = $options['apiKey'] ?? self::env('DILNAKA_API_KEY');
        $timeout = self::resolveTimeout($options['timeout'] ?? null);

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

        return new self(
            apiKey: $apiKey,
            baseUrl: self::BASE_URL,
            timeout: $timeout,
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

    private static function env(string $key): ?string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        if ($value === false || $value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }
}
