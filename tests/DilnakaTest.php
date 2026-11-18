<?php

declare(strict_types=1);

namespace Dilnaka\Tests;

use Dilnaka\Dilnaka;
use Dilnaka\Exception\DilnakaApiException;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils as PromiseUtils;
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
        $uploadedBody = null;
        $uploadedBodyIsStream = null;
        $client = $this->makeClient([
            new Response(200, [], json_encode([
                'fileId' => 'file_123',
                'fileKey' => 'uploads/sdk-test.txt',
                'uploadUrl' => 'https://s3.example.com/presigned-upload',
                'expiresIn' => 300,
                'method' => 'PUT',
                'headers' => ['x-amz-acl' => 'private'],
            ], JSON_THROW_ON_ERROR)),
            // The body is a stream over the file, closed once the request is
            // done, so it is read here while the request is in flight.
            function (RequestInterface $request) use (&$uploadedBody, &$uploadedBodyIsStream): Response {
                $uploadedBodyIsStream = $request->getBody()->getMetadata('wrapper_type') === 'plainfile';
                $uploadedBody = (string) $request->getBody();

                return new Response(204);
            },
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
            self::assertSame("upload test body\n", $uploadedBody);
            self::assertTrue($uploadedBodyIsStream, 'The single PUT body is streamed from the file.');
            self::assertSame('17', $upload->getHeaderLine('Content-Length'));
            self::assertSame('private', $upload->getHeaderLine('x-amz-acl'));
            self::assertSame('text/plain', $upload->getHeaderLine('Content-Type'));
            // The transfer uses the upload timeout (300 s), not the API timeout.
            self::assertSame(25, $history[0]['options']['timeout']);
            self::assertSame(300, $history[1]['options']['timeout']);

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

    public function testMultipartUploadsPartsConcurrentlyAndPresignsInWindows(): void
    {
        $partCount = 10;
        $contents = 'abcdefghijklmnopqrstuvwxyz0123456789AB'; // 38 bytes -> 10 parts of 4
        $calls = [];
        $active = 0;
        $peak = 0;
        /** @var list<Promise> $inFlight */
        $inFlight = [];

        // Each PUT stays pending until the queue is "waited", the way a real
        // transfer would, so overlapping requests are observable.
        $onPut = function (int $partNumber) use (&$active, &$peak, &$inFlight): PromiseInterface {
            $active++;
            $peak = max($peak, $active);
            $promise = new Promise(function () use (&$promise, &$active, $partNumber): void {
                $active--;
                $promise->resolve(new Response(200, ['ETag' => "\"etag-{$partNumber}\""]));
            });
            $inFlight[] = $promise;

            return $promise;
        };
        $client = $this->makeRoutedClient($this->multipartHandler(4, $partCount, $onPut, $calls));
        $directory = $this->temporaryDirectory();
        $filePath = $directory . DIRECTORY_SEPARATOR . 'big.bin';
        file_put_contents($filePath, $contents);

        try {
            $uploaded = $client->upload($filePath, ['multipartThreshold' => 10, 'concurrency' => 3]);
        } finally {
            $this->removeDirectory($directory);
        }

        self::assertSame('file_big', $uploaded->id);
        self::assertSame(3, $peak);

        $presigned = [];
        $parts = [];
        foreach ($calls as $call) {
            if (str_ends_with($call['url'], '/multipart/parts')) {
                $presigned[] = json_decode($call['body'], true, 512, JSON_THROW_ON_ERROR)['partNumbers'];
            }
            if ($call['method'] === 'PUT') {
                $parts[(int) substr($call['url'], strrpos($call['url'], '-') + 1)] = $call['body'];
            }
        }
        // Windows of twice the concurrency, requested as the upload reaches them.
        self::assertSame([[1, 2, 3, 4, 5, 6], [7, 8, 9, 10]], $presigned);
        ksort($parts);
        self::assertSame($contents, implode('', $parts));
        self::assertSame('AB', $parts[10]);

        $complete = $calls[count($calls) - 1];
        self::assertStringEndsWith('/v1/uploads/multipart/complete', $complete['url']);
        self::assertSame(
            array_map(
                static fn (int $number): array => ['partNumber' => $number, 'etag' => "\"etag-{$number}\""],
                range(1, $partCount),
            ),
            json_decode($complete['body'], true, 512, JSON_THROW_ON_ERROR)['parts'],
        );
    }

    public function testMultipartUsesConfiguredDefaultConcurrency(): void
    {
        $calls = [];
        $active = 0;
        $peak = 0;
        $onPut = function () use (&$active, &$peak): PromiseInterface {
            $active++;
            $peak = max($peak, $active);
            $promise = new Promise(function () use (&$promise, &$active): void {
                $active--;
                $promise->resolve(new Response(200, ['ETag' => '"e"']));
            });

            return $promise;
        };
        $client = $this->makeRoutedClient($this->multipartHandler(2, 10, $onPut, $calls));
        self::assertSame(4, $client->config->uploadConcurrency);
        $directory = $this->temporaryDirectory();
        $filePath = $directory . DIRECTORY_SEPARATOR . 'big.bin';
        file_put_contents($filePath, '01234567890123456789');

        try {
            $client->upload($filePath, ['multipartThreshold' => 10]);
        } finally {
            $this->removeDirectory($directory);
        }

        self::assertSame(4, $peak);
    }

    public function testConcurrentMultipartRetriesAFailedPartWithAFreshUrl(): void
    {
        $calls = [];
        $attempts = 0;
        $onPut = function (int $partNumber) use (&$attempts): Response {
            if ($partNumber === 2 && $attempts++ === 0) {
                return new Response(403, [], 'Request has expired');
            }

            return new Response(200, ['ETag' => "\"etag-{$partNumber}\""]);
        };
        $client = $this->makeRoutedClient($this->multipartHandler(4, 5, $onPut, $calls));
        $directory = $this->temporaryDirectory();
        $filePath = $directory . DIRECTORY_SEPARATOR . 'big.bin';
        file_put_contents($filePath, '0123456789abcdefghij');

        try {
            $client->upload($filePath, ['multipartThreshold' => 10, 'concurrency' => 2]);
        } finally {
            $this->removeDirectory($directory);
        }

        $presigned = [];
        $partTwoBodies = [];
        foreach ($calls as $call) {
            if (str_ends_with($call['url'], '/multipart/parts')) {
                $presigned[] = json_decode($call['body'], true, 512, JSON_THROW_ON_ERROR)['partNumbers'];
            }
            if ($call['url'] === 'https://s3.example.com/part-2') {
                $partTwoBodies[] = $call['body'];
            }
        }
        self::assertSame([[1, 2, 3, 4], [2], [5]], $presigned);
        self::assertSame(['4567', '4567'], $partTwoBodies);

        $complete = json_decode($calls[count($calls) - 1]['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([1, 2, 3, 4, 5], array_column($complete['parts'], 'partNumber'));
        self::assertSame('"etag-2"', $complete['parts'][1]['etag']);
    }

    public function testConcurrentMultipartAbortsWhenAPartKeepsFailing(): void
    {
        $calls = [];
        $onPut = static fn (int $partNumber): Response => $partNumber === 2
            ? new Response(403, [], 'AccessDenied')
            : new Response(200, ['ETag' => '"e"']);
        $client = $this->makeRoutedClient($this->multipartHandler(2, 10, $onPut, $calls));
        $directory = $this->temporaryDirectory();
        $filePath = $directory . DIRECTORY_SEPARATOR . 'big.bin';
        file_put_contents($filePath, '01234567890123456789');

        try {
            $client->upload($filePath, ['multipartThreshold' => 10, 'concurrency' => 2]);
            self::fail('Expected DilnakaApiException.');
        } catch (DilnakaApiException $exception) {
            self::assertStringContainsString('Part 2 upload failed with status 403', $exception->getMessage());
        } finally {
            $this->removeDirectory($directory);
        }

        $urls = array_column($calls, 'url');
        self::assertStringEndsWith('/v1/uploads/multipart/abort', $urls[count($urls) - 1]);
        self::assertNotContains('https://dilnaka.storage.tsnc.tech/v1/uploads/multipart/complete', $urls);
        self::assertNotContains('https://s3.example.com/part-10', $urls);
    }

    public function testRejectsInvalidConcurrencyAndOversizedPresignRequests(): void
    {
        $history = [];
        $client = $this->makeClient([], $history);
        $directory = $this->temporaryDirectory();
        $filePath = $directory . DIRECTORY_SEPARATOR . 'sdk-test.txt';
        file_put_contents($filePath, 'body');

        try {
            $client->upload($filePath, ['concurrency' => 0]);
            self::fail('Expected invalid concurrency exception.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('concurrency must be greater than 0.', $exception->getMessage());
        } finally {
            $this->removeDirectory($directory);
        }

        try {
            $client->presignMultipartParts('file_big', range(1, 501));
            self::fail('Expected oversized presign exception.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('partNumbers must not hold more than 500 entries.', $exception->getMessage());
        }

        self::assertSame([], $history);
    }

    public function testSinglePutStreamsALargeFileWithinASmallMemoryLimit(): void
    {
        $history = [];
        $received = 0;
        $client = $this->makeClient([
            new Response(200, [], json_encode([
                'fileId' => 'file_123',
                'uploadUrl' => 'https://s3.example.com/presigned-upload',
            ], JSON_THROW_ON_ERROR)),
            function (RequestInterface $request) use (&$received): Response {
                $body = $request->getBody();
                while (!$body->eof()) {
                    $received += strlen($body->read(65536));
                }

                return new Response(200);
            },
            new Response(200, [], json_encode($this->uploadedFilePayload(), JSON_THROW_ON_ERROR)),
        ], $history);
        $directory = $this->temporaryDirectory();
        $filePath = $directory . DIRECTORY_SEPARATOR . 'large.bin';
        $size = 48 * 1024 * 1024;
        $handle = fopen($filePath, 'wb');
        ftruncate($handle, $size);
        fclose($handle);

        // Less headroom than the file is large: reading the file into memory
        // (the old file_get_contents path) would exhaust this limit.
        $previousLimit = ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 16 * 1024 * 1024));

        try {
            $client->upload($filePath);
        } finally {
            ini_set('memory_limit', (string) $previousLimit);
            $this->removeDirectory($directory);
        }

        self::assertSame($size, $received);
        self::assertSame((string) $size, $history[1]['request']->getHeaderLine('Content-Length'));
    }

    public function testListFilesSendsOptionalLimitAndValidatesIt(): void
    {
        $history = [];
        $empty = json_encode(['files' => []], JSON_THROW_ON_ERROR);
        $client = $this->makeClient([
            new Response(200, [], $empty),
            new Response(200, [], $empty),
            new Response(200, [], $empty),
        ], $history);

        $client->listFiles();
        $client->listFiles(500);
        $client->list_files(1);

        self::assertSame([
            'https://dilnaka.storage.tsnc.tech/v1/files',
            'https://dilnaka.storage.tsnc.tech/v1/files?limit=500',
            'https://dilnaka.storage.tsnc.tech/v1/files?limit=1',
        ], array_map(static fn (array $entry): string => (string) $entry['request']->getUri(), $history));

        foreach ([0, 501, -1] as $limit) {
            try {
                $client->listFiles($limit);
                self::fail('Expected invalid limit exception.');
            } catch (\InvalidArgumentException $exception) {
                self::assertSame('limit must be between 1 and 500.', $exception->getMessage());
            }
        }

        self::assertCount(3, $history);
    }

    public function testRetries429HonouringRetryAfterAndGatewayErrorsWithBackoff(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(429, ['Retry-After' => '7'], json_encode(['error' => 'Too many requests'], JSON_THROW_ON_ERROR)),
            new Response(502, [], 'bad gateway'),
            new Response(503, [], 'unavailable'),
            new Response(200, [], json_encode(['files' => [$this->uploadedFilePayload()]], JSON_THROW_ON_ERROR)),
        ], $history);

        $files = $client->listFiles();

        self::assertCount(1, $files);
        self::assertCount(4, $history);
        self::assertSame([7.0, 1.0, 2.0], $client->pauses);
    }

    public function testRetriesPostCallsWithTheSamePayload(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(504, [], 'gateway timeout'),
            new Response(200, [], json_encode($this->uploadedFilePayload(), JSON_THROW_ON_ERROR)),
        ], $history);

        $client->completeUpload('file_123');

        self::assertCount(2, $history);
        self::assertSame('{"fileId":"file_123"}', (string) $history[0]['request']->getBody());
        self::assertSame('{"fileId":"file_123"}', (string) $history[1]['request']->getBody());
    }

    public function testGivesUpAfterMaxRetries(): void
    {
        $history = [];
        $tooMany = json_encode(['error' => 'Too many requests'], JSON_THROW_ON_ERROR);
        $client = $this->makeClient([
            new Response(429, [], $tooMany),
            new Response(429, [], $tooMany),
            new Response(429, [], $tooMany),
        ], $history, ['maxRetries' => 2]);

        try {
            $client->listFiles();
            self::fail('Expected DilnakaApiException.');
        } catch (DilnakaApiException $exception) {
            self::assertSame('Too many requests', $exception->getMessage());
            self::assertSame(429, $exception->getStatusCode());
        }

        self::assertCount(3, $history);
        self::assertSame([0.5, 1.0], $client->pauses);
    }

    public function testCapsOversizedRetryAfter(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(429, ['Retry-After' => '3600']),
            new Response(200, [], json_encode(['files' => []], JSON_THROW_ON_ERROR)),
        ], $history);

        $client->listFiles();

        self::assertSame([60.0], $client->pauses);
    }

    public function testNeverRetriesOther4xxOr500(): void
    {
        foreach ([400, 401, 403, 404, 409, 422, 500] as $status) {
            $history = [];
            $client = $this->makeClient([
                new Response($status, [], json_encode(['error' => 'nope'], JSON_THROW_ON_ERROR)),
            ], $history);

            try {
                $client->getFile('file_123');
                self::fail('Expected DilnakaApiException.');
            } catch (DilnakaApiException $exception) {
                self::assertSame($status, $exception->getStatusCode());
            }

            self::assertCount(1, $history);
            self::assertSame([], $client->pauses);
        }
    }

    public function testFileIdIsPercentEncodedInPaths(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(200, [], json_encode($this->uploadedFilePayload(), JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode([
                'fileId' => 'file_123',
                'url' => 'https://signed.example.com/file',
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode(['deleted' => true], JSON_THROW_ON_ERROR)),
        ], $history);

        $client->getFile('a/b?c#d e');
        $client->getFileAccessUrl('../admin', 60);
        $client->deleteFile('a/b');

        self::assertSame([
            'https://dilnaka.storage.tsnc.tech/v1/files/a%2Fb%3Fc%23d%20e',
            'https://dilnaka.storage.tsnc.tech/v1/files/..%2Fadmin/access-url?expiresIn=60',
            'https://dilnaka.storage.tsnc.tech/v1/files/a%2Fb',
        ], array_map(static fn (array $entry): string => (string) $entry['request']->getUri(), $history));
    }

    /**
     * @param list<Response|callable> $responses
     * @param array<int, array{request: RequestInterface, options: array<string, mixed>}> $history
     * @param array<string, mixed> $options
     */
    private function makeClient(array $responses, array &$history, array $options = []): Dilnaka
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $httpClient = new Client(['handler' => $stack, 'http_errors' => false]);

        return new RecordingDilnaka([
            'apiKey' => 'dlk_dev_test_key',
            'timeout' => 25,
            'httpClient' => $httpClient,
        ] + $options);
    }

    /**
     * Build a client whose HTTP layer answers by URL instead of by call order,
     * for flows whose requests overlap.
     *
     * @param callable(RequestInterface, array<string, mixed>): (Response|PromiseInterface) $handler
     * @param array<string, mixed> $options
     */
    private function makeRoutedClient(callable $handler, array $options = []): RecordingDilnaka
    {
        $stack = HandlerStack::create(
            static fn (RequestInterface $request, array $requestOptions): PromiseInterface
                => Create::promiseFor($handler($request, $requestOptions))
        );
        $httpClient = new Client(['handler' => $stack, 'http_errors' => false]);

        return new RecordingDilnaka([
            'apiKey' => 'dlk_dev_test_key',
            'timeout' => 25,
            'httpClient' => $httpClient,
        ] + $options);
    }

    /**
     * Routes the JSON calls of a multipart upload; part PUTs go to `$onPut`.
     *
     * @param callable(int, RequestInterface): (Response|PromiseInterface) $onPut
     * @param list<array{method: string, url: string, body: string}> $calls
     */
    private function multipartHandler(int $partSize, int $partCount, callable $onPut, array &$calls): callable
    {
        return function (RequestInterface $request) use ($partSize, $partCount, $onPut, &$calls) {
            $url = (string) $request->getUri();
            $body = (string) $request->getBody();
            $calls[] = ['method' => $request->getMethod(), 'url' => $url, 'body' => $body];

            if (str_ends_with($url, '/v1/uploads/multipart/create')) {
                return new Response(200, [], json_encode([
                    'fileId' => 'file_big',
                    'key' => 'uploads/big.bin',
                    'uploadId' => 'upload-1',
                    'partSize' => $partSize,
                    'partCount' => $partCount,
                ], JSON_THROW_ON_ERROR));
            }

            if (str_ends_with($url, '/v1/uploads/multipart/parts')) {
                $numbers = json_decode($body, true, 512, JSON_THROW_ON_ERROR)['partNumbers'];

                return new Response(200, [], json_encode([
                    'parts' => array_map(
                        static fn (int $number): array => [
                            'partNumber' => $number,
                            'uploadUrl' => "https://s3.example.com/part-{$number}",
                        ],
                        $numbers,
                    ),
                ], JSON_THROW_ON_ERROR));
            }

            if ($request->getMethod() === 'PUT') {
                return $onPut((int) substr($url, strrpos($url, '-') + 1), $request);
            }

            $status = str_ends_with($url, '/abort') ? 'failed' : 'uploaded';

            return new Response(200, [], json_encode(
                $this->uploadedFilePayload(['fileId' => 'file_big', 'key' => 'uploads/big.bin', 'status' => $status]),
                JSON_THROW_ON_ERROR,
            ));
        };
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
            // One part at a time keeps the scripted response order deterministic.
            'uploadConcurrency' => 1,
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

/**
 * A client that records every wait instead of sleeping.
 */
class RecordingDilnaka extends Dilnaka
{
    /** @var list<float> */
    public array $pauses = [];

    protected function pause(float $seconds): void
    {
        $this->pauses[] = $seconds;
    }
}
