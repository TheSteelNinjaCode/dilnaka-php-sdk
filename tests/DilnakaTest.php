<?php

declare(strict_types=1);

namespace Dilnaka\Tests;

use Dilnaka\Dilnaka;
use Dilnaka\Exception\DilnakaApiException;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class DilnakaTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_ENV['DILNAKA_API_KEY'], $_ENV['DILNAKA_TIMEOUT']);
    }

    public function testUploadUsesPresignedFlowAndReturnsCompletedFile(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(200, [], json_encode([
                'fileId' => 'file_123',
                'fileKey' => 'uploads/sdk-test.txt',
                'uploadUrl' => 'https://s3.example.com/presigned-upload',
                'expiresIn' => 300,
                'method' => 'PUT',
                'headers' => ['x-amz-acl' => 'private'],
            ], JSON_THROW_ON_ERROR)),
            new Response(204),
            new Response(200, [], json_encode($this->uploadedFilePayload(), JSON_THROW_ON_ERROR)),
        ], $history);
        $directory = $this->temporaryDirectory();
        $filePath = $directory . DIRECTORY_SEPARATOR . 'sdk-test.txt';
        file_put_contents($filePath, "upload test body\n");

        try {
            $uploaded = $client->upload($filePath, [
                'folder' => 'avatars',
                'metadata' => ['origin' => 'tests'],
            ]);

            self::assertSame('file_123', $uploaded->id);
            self::assertSame('uploads/sdk-test.txt', $uploaded->key);
            self::assertSame('uploaded', $uploaded->status);
            self::assertSame('text/plain', $uploaded->contentType);
            self::assertCount(3, $history);

            $presign = $history[0]['request'];
            self::assertSame('POST', $presign->getMethod());
            self::assertSame('https://dilnaka.storage.tsnc.tech/v1/uploads/presign', (string) $presign->getUri());
            self::assertSame([
                'filename' => 'sdk-test.txt',
                'contentType' => 'text/plain',
                'size' => 17,
                'folder' => 'avatars',
                'metadata' => ['origin' => 'tests'],
            ], json_decode((string) $presign->getBody(), true, 512, JSON_THROW_ON_ERROR));

            $upload = $history[1]['request'];
            self::assertSame('PUT', $upload->getMethod());
            self::assertSame('https://s3.example.com/presigned-upload', (string) $upload->getUri());
            self::assertSame("upload test body\n", (string) $upload->getBody());
            self::assertSame('private', $upload->getHeaderLine('x-amz-acl'));
            self::assertSame('text/plain', $upload->getHeaderLine('Content-Type'));

            $complete = $history[2]['request'];
            self::assertSame('POST', $complete->getMethod());
            self::assertSame('https://dilnaka.storage.tsnc.tech/v1/uploads/complete', (string) $complete->getUri());
            self::assertSame(['fileId' => 'file_123'], json_decode((string) $complete->getBody(), true, 512, JSON_THROW_ON_ERROR));
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testUploadMissingFileRaisesInvalidArgument(): void
    {
        $history = [];
        $client = $this->makeClient([], $history);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('File not found');

        try {
            $client->upload('C:/missing/file.txt');
        } finally {
            self::assertSame([], $history);
        }
    }

    public function testUploadDirectoryPathRaisesInvalidArgument(): void
    {
        $history = [];
        $client = $this->makeClient([], $history);
        $directory = $this->temporaryDirectory();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Path is not a file');

        try {
            $client->upload($directory);
        } finally {
            self::assertSame([], $history);
            $this->removeDirectory($directory);
        }
    }

    public function testUploadSurfacesPresignApiError(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(403, [], json_encode(['error' => 'Invalid API key'], JSON_THROW_ON_ERROR)),
        ], $history);
        $directory = $this->temporaryDirectory();
        $filePath = $directory . DIRECTORY_SEPARATOR . 'sdk-test.txt';
        file_put_contents($filePath, "upload test body\n");

        try {
            $this->expectException(DilnakaApiException::class);
            $this->expectExceptionMessage('Invalid API key');
            $client->upload($filePath);
        } finally {
            self::assertCount(1, $history);
            $this->removeDirectory($directory);
        }
    }

    public function testUploadSurfacesS3UploadFailure(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(200, [], json_encode([
                'fileId' => 'file_123',
                'fileKey' => 'uploads/sdk-test.txt',
                'uploadUrl' => 'https://s3.example.com/presigned-upload',
                'expiresIn' => 300,
                'method' => 'PUT',
                'headers' => [],
            ], JSON_THROW_ON_ERROR)),
            new Response(403, [], 'AccessDenied'),
        ], $history);
        $directory = $this->temporaryDirectory();
        $filePath = $directory . DIRECTORY_SEPARATOR . 'sdk-test.txt';
        file_put_contents($filePath, "upload test body\n");

        try {
            $client->upload($filePath);
            self::fail('Expected DilnakaApiException.');
        } catch (DilnakaApiException $exception) {
            self::assertSame('S3 upload failed with status 403.', $exception->getMessage());
            self::assertSame(403, $exception->getStatusCode());
            self::assertSame('AccessDenied', $exception->getResponseBody());
        } finally {
            self::assertCount(2, $history);
            $this->removeDirectory($directory);
        }
    }

    public function testUploadUsesMultipartForLargeFiles(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(200, [], json_encode([
                'fileId' => 'file_big',
                'fileKey' => 'uploads/big.bin',
                'key' => 'uploads/big.bin',
                'bucket' => 'bucket-a',
                'uploadId' => 'upload-1',
                'partSize' => 8,
                'partCount' => 3,
                'expiresIn' => 900,
                'method' => 'PUT',
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode([
                'fileId' => 'file_big',
                'uploadId' => 'upload-1',
                'parts' => [
                    ['partNumber' => 1, 'uploadUrl' => 'https://s3.example.com/part-1', 'method' => 'PUT'],
                    ['partNumber' => 2, 'uploadUrl' => 'https://s3.example.com/part-2', 'method' => 'PUT'],
                    ['partNumber' => 3, 'uploadUrl' => 'https://s3.example.com/part-3', 'method' => 'PUT'],
                ],
                'expiresIn' => 900,
            ], JSON_THROW_ON_ERROR)),
            new Response(200, ['ETag' => '"etag-1"']),
            new Response(200, ['ETag' => '"etag-2"']),
            new Response(200, ['ETag' => '"etag-3"']),
            new Response(200, [], json_encode(
                $this->uploadedFilePayload(['fileId' => 'file_big', 'key' => 'uploads/big.bin', 'size' => 20]),
                JSON_THROW_ON_ERROR,
            )),
        ], $history);
        $directory = $this->temporaryDirectory();
        $filePath = $directory . DIRECTORY_SEPARATOR . 'big.bin';
        file_put_contents($filePath, '0123456789abcdefghij'); // 20 bytes -> 3 parts of size 8

        try {
            $uploaded = $client->upload($filePath, ['multipartThreshold' => 10]);

            self::assertSame('file_big', $uploaded->id);
            self::assertCount(6, $history);

            $create = $history[0]['request'];
            self::assertSame('POST', $create->getMethod());
            self::assertSame('https://dilnaka.storage.tsnc.tech/v1/uploads/multipart/create', (string) $create->getUri());
            self::assertSame(20, json_decode((string) $create->getBody(), true, 512, JSON_THROW_ON_ERROR)['size']);

            $parts = $history[1]['request'];
            self::assertSame('https://dilnaka.storage.tsnc.tech/v1/uploads/multipart/parts', (string) $parts->getUri());
            self::assertSame([1, 2, 3], json_decode((string) $parts->getBody(), true, 512, JSON_THROW_ON_ERROR)['partNumbers']);

            self::assertSame('https://s3.example.com/part-1', (string) $history[2]['request']->getUri());
            self::assertSame('01234567', (string) $history[2]['request']->getBody());
            self::assertSame('ghij', (string) $history[4]['request']->getBody());

            $complete = $history[5]['request'];
            self::assertSame('https://dilnaka.storage.tsnc.tech/v1/uploads/multipart/complete', (string) $complete->getUri());
            self::assertSame([
                'fileId' => 'file_big',
                'parts' => [
                    ['partNumber' => 1, 'etag' => '"etag-1"'],
                    ['partNumber' => 2, 'etag' => '"etag-2"'],
                    ['partNumber' => 3, 'etag' => '"etag-3"'],
                ],
            ], json_decode((string) $complete->getBody(), true, 512, JSON_THROW_ON_ERROR));
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testMultipartUploadAbortsOnPartFailure(): void
    {
        $history = [];
        $client = $this->makeClientWithoutRetryDelay([
            new Response(200, [], json_encode([
                'fileId' => 'file_big',
                'key' => 'uploads/big.bin',
                'bucket' => 'bucket-a',
                'uploadId' => 'upload-1',
                'partSize' => 8,
                'partCount' => 3,
                'expiresIn' => 900,
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode([
                'parts' => [
                    ['partNumber' => 1, 'uploadUrl' => 'https://s3.example.com/part-1'],
                    ['partNumber' => 2, 'uploadUrl' => 'https://s3.example.com/part-2'],
                    ['partNumber' => 3, 'uploadUrl' => 'https://s3.example.com/part-3'],
                ],
            ], JSON_THROW_ON_ERROR)),
            new Response(403, [], 'AccessDenied'),
            new Response(200, [], json_encode(['parts' => [['partNumber' => 1, 'uploadUrl' => 'https://s3.example.com/part-1-retry']]], JSON_THROW_ON_ERROR)),
            new Response(403, [], 'AccessDenied'),
            new Response(200, [], json_encode(['parts' => [['partNumber' => 1, 'uploadUrl' => 'https://s3.example.com/part-1-retry2']]], JSON_THROW_ON_ERROR)),
            new Response(403, [], 'AccessDenied'),
            new Response(200, [], json_encode(
                $this->uploadedFilePayload(['fileId' => 'file_big', 'status' => 'failed']),
                JSON_THROW_ON_ERROR,
            )),
        ], $history);
        $directory = $this->temporaryDirectory();
        $filePath = $directory . DIRECTORY_SEPARATOR . 'big.bin';
        file_put_contents($filePath, '0123456789abcdefghij');

        try {
            $client->upload($filePath, ['multipartThreshold' => 10]);
            self::fail('Expected DilnakaApiException.');
        } catch (DilnakaApiException $exception) {
            self::assertStringContainsString('Part 1 upload failed with status 403', $exception->getMessage());
            $abort = $history[count($history) - 1]['request'];
            self::assertSame('https://dilnaka.storage.tsnc.tech/v1/uploads/multipart/abort', (string) $abort->getUri());
            self::assertSame(['fileId' => 'file_big'], json_decode((string) $abort->getBody(), true, 512, JSON_THROW_ON_ERROR));
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testListsFilesFromWrappedAndRawCollectionResponses(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(200, [], json_encode([
                'files' => [
                    $this->uploadedFilePayload(),
                    $this->uploadedFilePayload(['fileId' => 'file_456', 'key' => 'uploads/second.txt', 'size' => 33]),
                ],
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode([
                $this->uploadedFilePayload(['fileId' => 'file_789', 'key' => 'uploads/raw-list.txt']),
            ], JSON_THROW_ON_ERROR)),
        ], $history);

        $wrappedFiles = $client->listFiles();
        $rawFiles = $client->list_files();

        self::assertSame(['file_123', 'file_456'], array_map(fn ($file) => $file->id, $wrappedFiles));
        self::assertSame(33, $wrappedFiles[1]->size);
        self::assertSame('file_789', $rawFiles[0]->id);
    }

    public function testGetsDeletesAndRequestsAccessUrlsForFiles(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(200, [], json_encode($this->uploadedFilePayload(), JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode([
                'fileId' => 'file_123',
                'url' => 'https://signed.example.com/file',
                'expiresIn' => 600,
                'isTemporary' => true,
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode(['deleted' => true, 'fileId' => 'file_123'], JSON_THROW_ON_ERROR)),
        ], $history);

        $file = $client->getFile('file_123');
        $access = $client->getFileAccessUrl('file_123', 600);
        $deleted = $client->deleteFile('file_123');

        self::assertSame('sdk-test.txt', $file->originalName);
        self::assertSame('file_123', $access->fileId);
        self::assertSame('https://signed.example.com/file', $access->url);
        self::assertSame(600, $access->expiresIn);
        self::assertTrue($access->isTemporary);
        self::assertSame(['deleted' => true, 'fileId' => 'file_123'], $deleted);
        self::assertSame('https://dilnaka.storage.tsnc.tech/v1/files/file_123/access-url?expiresIn=600', (string) $history[1]['request']->getUri());
    }

    public function testRejectsInvalidAccessUrlArguments(): void
    {
        $history = [];
        $client = $this->makeClient([], $history);

        try {
            $client->getFileAccessUrl('');
            self::fail('Expected invalid fileId exception.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('fileId is required.', $exception->getMessage());
        }

        try {
            $client->getFileAccessUrl('file_123', 0);
            self::fail('Expected invalid expiresIn exception.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('expiresIn must be greater than 0.', $exception->getMessage());
        }

        self::assertSame([], $history);
    }

    public function testRaisesApiErrorsForMissingFieldsAndNonJsonResponses(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(200, [], json_encode(['key' => 'uploads/sdk-test.txt', 'status' => 'uploaded'], JSON_THROW_ON_ERROR)),
            new Response(200, [], '<html>Redirecting</html>'),
        ], $history);

        try {
            $client->getFile('file_123');
            self::fail('Expected missing field exception.');
        } catch (DilnakaApiException $exception) {
            self::assertSame('Dilnaka API response missing file id.', $exception->getMessage());
        }

        try {
            $client->listFiles();
            self::fail('Expected non-JSON exception.');
        } catch (DilnakaApiException $exception) {
            self::assertSame('Dilnaka API returned non-JSON response.', $exception->getMessage());
            self::assertSame(200, $exception->getStatusCode());
            self::assertSame('<html>Redirecting</html>', $exception->getResponseBody());
        }
    }

    /**
     * @param list<Response> $responses
     * @param array<int, array{request: RequestInterface}> $history
     */
    private function makeClient(array $responses, array &$history): Dilnaka
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $httpClient = new Client(['handler' => $stack, 'http_errors' => false]);

        return new Dilnaka([
            'apiKey' => 'dlk_dev_test_key',
            'timeout' => 25,
            'httpClient' => $httpClient,
        ]);
    }

    /**
     * Build a client whose retry backoff is disabled so failure/retry paths run
     * without real delays.
     *
     * @param list<Response> $responses
     * @param array<int, array{request: RequestInterface}> $history
     */
    private function makeClientWithoutRetryDelay(array $responses, array &$history): Dilnaka
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $httpClient = new Client(['handler' => $stack, 'http_errors' => false]);

        return new class([
            'apiKey' => 'dlk_dev_test_key',
            'timeout' => 25,
            'httpClient' => $httpClient,
        ]) extends Dilnaka {
            protected function sleepBetweenRetries(int $attempt): void
            {
                // no-op in tests
            }
        };
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function uploadedFilePayload(array $overrides = []): array
    {
        return array_replace([
            'fileId' => 'file_123',
            'key' => 'uploads/sdk-test.txt',
            'status' => 'uploaded',
            'originalName' => 'sdk-test.txt',
            'contentType' => 'text/plain',
            'size' => 17,
            'publicUrl' => null,
        ], $overrides);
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
}
