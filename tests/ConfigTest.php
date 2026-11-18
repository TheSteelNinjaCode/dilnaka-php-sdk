<?php

declare(strict_types=1);

namespace Dilnaka\Tests;

use Dilnaka\Config;
use Dilnaka\Exception\DilnakaConfigException;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    protected function tearDown(): void
    {
        $this->clearDilnakaEnv();
    }

    public function testReadsValuesFromEnvFile(): void
    {
        $this->clearDilnakaEnv();
        $directory = $this->temporaryDirectory();
        $envFile = $directory . DIRECTORY_SEPARATOR . '.env.test';
        file_put_contents($envFile, implode(PHP_EOL, [
            'DILNAKA_API_KEY=dlk_dev_from_env',
            'DILNAKA_TIMEOUT=45',
        ]));

        try {
            $config = Config::load(['envFile' => $envFile]);

            self::assertSame('dlk_dev_from_env', $config->apiKey);
            self::assertSame(Config::BASE_URL, $config->baseUrl);
            self::assertSame(45, $config->timeout);
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testPrefersExplicitApiKeyAndTimeoutOverEnvFile(): void
    {
        $this->clearDilnakaEnv();
        $directory = $this->temporaryDirectory();
        $envFile = $directory . DIRECTORY_SEPARATOR . '.env.test';
        file_put_contents($envFile, implode(PHP_EOL, [
            'DILNAKA_API_KEY=dlk_dev_from_env',
            'DILNAKA_TIMEOUT=45',
        ]));

        try {
            $config = Config::load([
                'apiKey' => 'dlk_live_explicit',
                'timeout' => 99,
                'envFile' => $envFile,
            ]);

            self::assertSame('dlk_live_explicit', $config->apiKey);
            self::assertSame(Config::BASE_URL, $config->baseUrl);
            self::assertSame(99, $config->timeout);
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testPrefersExistingEnvironmentOverEnvFile(): void
    {
        $this->clearDilnakaEnv();
        $_ENV['DILNAKA_API_KEY'] = 'dlk_live_from_process_env';
        $_ENV['DILNAKA_TIMEOUT'] = '90';

        $directory = $this->temporaryDirectory();
        $envFile = $directory . DIRECTORY_SEPARATOR . '.env.test';
        file_put_contents($envFile, implode(PHP_EOL, [
            'DILNAKA_API_KEY=dlk_dev_from_env_file',
            'DILNAKA_TIMEOUT=45',
        ]));

        try {
            $config = Config::load(['envFile' => $envFile]);

            self::assertSame('dlk_live_from_process_env', $config->apiKey);
            self::assertSame(Config::BASE_URL, $config->baseUrl);
            self::assertSame(90, $config->timeout);
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testUsesDefaultBaseUrlAndTimeout(): void
    {
        $this->clearDilnakaEnv();

        $config = Config::load([
            'apiKey' => 'dlk_dev_direct',
            'envFile' => 'C:/missing/.env',
        ]);

        self::assertSame(Config::BASE_URL, $config->baseUrl);
        self::assertSame(60, $config->timeout);
    }

    public function testRequiresApiKey(): void
    {
        $this->clearDilnakaEnv();

        $this->expectException(DilnakaConfigException::class);
        $this->expectExceptionMessage('Missing Dilnaka API key. Set DILNAKA_API_KEY in .env or pass apiKey to Dilnaka.');

        Config::load(['envFile' => 'C:/missing/.env']);
    }

    public function testRejectsInvalidApiKeyFormat(): void
    {
        $this->clearDilnakaEnv();

        $this->expectException(DilnakaConfigException::class);
        $this->expectExceptionMessage('Invalid Dilnaka API key format. Expected key starting with dlk_dev_ or dlk_live_.');

        Config::load(['apiKey' => 'not-a-dilnaka-key']);
    }

    public function testRejectsNonIntegerTimeout(): void
    {
        $this->clearDilnakaEnv();
        $_ENV['DILNAKA_TIMEOUT'] = 'abc';

        $this->expectException(DilnakaConfigException::class);
        $this->expectExceptionMessage('DILNAKA_TIMEOUT must be an integer.');

        Config::load(['apiKey' => 'dlk_dev_direct']);
    }

    public function testRejectsNonPositiveTimeout(): void
    {
        $this->clearDilnakaEnv();

        $this->expectException(DilnakaConfigException::class);
        $this->expectExceptionMessage('timeout must be greater than 0.');

        Config::load(['apiKey' => 'dlk_dev_direct', 'timeout' => 0]);
    }

    private function clearDilnakaEnv(): void
    {
        foreach (['DILNAKA_API_KEY', 'DILNAKA_TIMEOUT'] as $key) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        }
    }

    private function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dilnaka-php-' . bin2hex(random_bytes(8));
        mkdir($directory);

        return $directory;
    }

    private function removeDirectory(string $directory): void
    {
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            unlink($directory . DIRECTORY_SEPARATOR . $entry);
        }

        rmdir($directory);
    }

    public function testResolvesUploadConcurrencyAndMaxRetries(): void
    {
        $defaults = Config::load(['apiKey' => 'dlk_dev_test_key']);
        self::assertSame(4, $defaults->uploadConcurrency);
        self::assertSame(3, $defaults->maxRetries);

        $explicit = Config::load(['apiKey' => 'dlk_dev_test_key', 'uploadConcurrency' => 8, 'maxRetries' => 0]);
        self::assertSame(8, $explicit->uploadConcurrency);
        self::assertSame(0, $explicit->maxRetries);

        $_ENV['DILNAKA_UPLOAD_CONCURRENCY'] = '2';
        $_ENV['DILNAKA_MAX_RETRIES'] = '5';
        try {
            $fromEnv = Config::load(['apiKey' => 'dlk_dev_test_key']);
            self::assertSame(2, $fromEnv->uploadConcurrency);
            self::assertSame(5, $fromEnv->maxRetries);
        } finally {
            unset($_ENV['DILNAKA_UPLOAD_CONCURRENCY'], $_ENV['DILNAKA_MAX_RETRIES']);
        }
    }

    public function testRejectsInvalidUploadConcurrencyAndMaxRetries(): void
    {
        foreach ([['uploadConcurrency' => 0], ['uploadConcurrency' => 17], ['maxRetries' => -1], ['maxRetries' => 11]] as $options) {
            try {
                Config::load(['apiKey' => 'dlk_dev_test_key'] + $options);
                self::fail('Expected DilnakaConfigException.');
            } catch (DilnakaConfigException $exception) {
                self::assertStringContainsString('must be between', $exception->getMessage());
            }
        }
    }
}
