<?php

declare(strict_types=1);

namespace Dilnaka\Tests;

use Dilnaka\Config;
use Dilnaka\Exception\DilnakaConfigException;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    /** Setting => [environment variable, default, a valid non-default value]. */
    private const SETTINGS = [
        'timeout' => ['DILNAKA_TIMEOUT', 60, 45],
        'uploadTimeout' => ['DILNAKA_UPLOAD_TIMEOUT', 300, 600],
        'multipartThreshold' => ['DILNAKA_MULTIPART_THRESHOLD', 16 * 1024 * 1024, 1024],
        'uploadConcurrency' => ['DILNAKA_UPLOAD_CONCURRENCY', 4, 8],
        'maxRetries' => ['DILNAKA_MAX_RETRIES', 3, 7],
        'partRetries' => ['DILNAKA_PART_RETRIES', 5, 2],
    ];

    private string $directory;

    protected function setUp(): void
    {
        $this->clearDilnakaEnv();
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dilnaka-php-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        $this->clearDilnakaEnv();
        foreach (scandir($this->directory) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                unlink($this->directory . DIRECTORY_SEPARATOR . $entry);
            }
        }
        rmdir($this->directory);
    }

    public function testDefaults(): void
    {
        $config = Config::load(['apiKey' => 'dlk_dev_direct', 'envFile' => $this->missingEnvFile()]);

        self::assertSame('https://dilnaka.storage.tsnc.tech', $config->baseUrl);
        foreach (self::SETTINGS as $setting => [, $default]) {
            self::assertSame($default, $config->{$setting}, $setting);
        }
        self::assertSame(16_777_216, Config::DEFAULT_MULTIPART_THRESHOLD);
    }

    public function testEachSettingResolvesOptionThenEnvironmentThenEnvFileThenDefault(): void
    {
        foreach (self::SETTINGS as $setting => [$env, $default, $value]) {
            $this->clearDilnakaEnv();
            $envFile = $this->envFile([$env => $value + 1]);

            // .env over the default
            self::assertSame($value + 1, Config::load(['apiKey' => 'dlk_dev_k', 'envFile' => $envFile])->{$setting}, $setting);

            // process environment over .env
            $this->clearDilnakaEnv();
            $_ENV[$env] = (string) $value;
            self::assertSame($value, Config::load(['apiKey' => 'dlk_dev_k', 'envFile' => $envFile])->{$setting}, $setting);

            // explicit option over both
            self::assertSame($default, Config::load([
                'apiKey' => 'dlk_dev_k',
                'envFile' => $envFile,
                $setting => $default,
            ])->{$setting}, $setting);
        }
    }

    public function testApiKeyPrecedence(): void
    {
        $envFile = $this->envFile(['DILNAKA_API_KEY' => 'dlk_dev_from_env_file']);

        self::assertSame('dlk_dev_from_env_file', Config::load(['envFile' => $envFile])->apiKey);

        $this->clearDilnakaEnv();
        $_ENV['DILNAKA_API_KEY'] = 'dlk_live_from_process_env';
        self::assertSame('dlk_live_from_process_env', Config::load(['envFile' => $envFile])->apiKey);

        self::assertSame('dlk_live_explicit', Config::load(['apiKey' => 'dlk_live_explicit', 'envFile' => $envFile])->apiKey);
    }

    public function testRequiresApiKey(): void
    {
        $this->expectException(DilnakaConfigException::class);
        $this->expectExceptionMessage('Missing Dilnaka API key. Set DILNAKA_API_KEY in .env or pass apiKey to Dilnaka.');

        Config::load(['envFile' => $this->missingEnvFile()]);
    }

    public function testRejectsInvalidApiKeyFormat(): void
    {
        $this->expectException(DilnakaConfigException::class);
        $this->expectExceptionMessage('Invalid Dilnaka API key format. Expected key starting with dlk_dev_ or dlk_live_.');

        Config::load(['apiKey' => 'not-a-dilnaka-key', 'envFile' => $this->missingEnvFile()]);
    }

    public function testBounds(): void
    {
        $valid = [
            ['timeout', 1], ['uploadTimeout', 1], ['multipartThreshold', 1],
            ['uploadConcurrency', 1], ['uploadConcurrency', 16],
            ['maxRetries', 0], ['maxRetries', 10],
            ['partRetries', 0], ['partRetries', 10],
        ];
        foreach ($valid as [$setting, $value]) {
            $config = Config::load(['apiKey' => 'dlk_dev_k', 'envFile' => $this->missingEnvFile(), $setting => $value]);
            self::assertSame($value, $config->{$setting});
        }

        $invalid = [
            ['timeout', 0, 'timeout must be greater than 0.'],
            ['uploadTimeout', -1, 'uploadTimeout must be greater than 0.'],
            ['multipartThreshold', 0, 'multipartThreshold must be greater than 0.'],
            ['uploadConcurrency', 0, 'uploadConcurrency must be between 1 and 16.'],
            ['uploadConcurrency', 17, 'uploadConcurrency must be between 1 and 16.'],
            ['maxRetries', -1, 'maxRetries must be between 0 and 10.'],
            ['maxRetries', 11, 'maxRetries must be between 0 and 10.'],
            ['partRetries', -1, 'partRetries must be between 0 and 10.'],
            ['partRetries', 11, 'partRetries must be between 0 and 10.'],
        ];
        foreach ($invalid as [$setting, $value, $message]) {
            try {
                Config::load(['apiKey' => 'dlk_dev_k', 'envFile' => $this->missingEnvFile(), $setting => $value]);
                self::fail("Expected {$setting}={$value} to be rejected.");
            } catch (DilnakaConfigException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }
    }

    public function testBoundsApplyToEnvironmentValues(): void
    {
        $_ENV['DILNAKA_PART_RETRIES'] = '11';

        $this->expectException(DilnakaConfigException::class);
        $this->expectExceptionMessage('partRetries must be between 0 and 10.');

        Config::load(['apiKey' => 'dlk_dev_k', 'envFile' => $this->missingEnvFile()]);
    }

    public function testRejectsNonIntegerEnvironmentValues(): void
    {
        foreach (self::SETTINGS as [$env]) {
            $this->clearDilnakaEnv();
            $_ENV[$env] = 'abc';

            try {
                Config::load(['apiKey' => 'dlk_dev_k', 'envFile' => $this->missingEnvFile()]);
                self::fail("Expected {$env} to be rejected.");
            } catch (DilnakaConfigException $exception) {
                self::assertSame("{$env} must be an integer.", $exception->getMessage());
            }
        }
    }

    private function clearDilnakaEnv(): void
    {
        $keys = array_merge(['DILNAKA_API_KEY'], array_column(self::SETTINGS, 0));
        foreach ($keys as $key) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        }
    }

    /**
     * @param array<string, string|int> $values
     */
    private function envFile(array $values): string
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . '.env.test';
        $lines = [];
        foreach ($values as $key => $value) {
            $lines[] = "{$key}={$value}";
        }
        file_put_contents($path, implode(PHP_EOL, $lines));

        return $path;
    }

    private function missingEnvFile(): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . 'missing.env';
    }
}
