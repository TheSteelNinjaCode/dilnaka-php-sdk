<?php

declare(strict_types=1);

namespace Dilnaka\Tests;

use Dilnaka\Dilnaka;
use Dilnaka\Exception\DilnakaApiException;
use Dilnaka\Exception\DilnakaConfigException;
use Dilnaka\Exception\DilnakaHttpException;
use Dilnaka\Exception\FileNotFoundException;
use Dilnaka\Exception\UploadCancelledException;
use Dilnaka\Exception\UploadFailedException;
use Dilnaka\Exception\UploadInterruptedException;
use Dilnaka\Value\DeletedFile;
use Dilnaka\Value\MultipartUpload;
use Dilnaka\Value\MultipartUploadPart;
use Dilnaka\Value\UploadProgress;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class DilnakaTest extends TestCase
{
    private const API = 'https://dilnaka.storage.tsnc.tech';
    private const SESSION_EXPIRES_AT = '2026-11-27T12:00:00Z';

    /** 20 bytes: five parts of four bytes. */
    private const CONTENTS = '0123456789abcdefghij';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dilnaka-php-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->directory) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                unlink($this->directory . DIRECTORY_SEPARATOR . $entry);
            }
        }
        rmdir($this->directory);
    }

    // ---------------------------------------------------------------- single PUT

    public function testSinglePutIsStreamedFromDiskWithContentLength(): void
    {
        $history = [];
        $uploadedBody = null;
        $bodyIsStream = null;
        $client = $this->makeClient([
            $this->json($this->presignPayload(['headers' => ['Content-Type' => 'text/plain', 'x-amz-acl' => 'private']])),
            // The body is a stream over the file, closed once the request is
            // done, so it is read while the request is in flight.
            function (RequestInterface $request) use (&$uploadedBody, &$bodyIsStream): Response {
                $bodyIsStream = $request->getBody()->getMetadata('wrapper_type') === 'plainfile';
                $uploadedBody = (string) $request->getBody();

                return new Response(200);
            },
            $this->json($this->filePayload()),
        ], $history);
        $path = $this->file('sdk-test.txt', "upload test body\n");
        $progress = [];

        $uploaded = $client->upload($path, [
            'folder' => 'avatars',
            'metadata' => ['origin' => 'tests'],
            'onProgress' => function (UploadProgress $event) use (&$progress): void {
                $progress[] = $event;
            },
        ]);

        self::assertSame('file_123', $uploaded->id);
        self::assertSame('uploads/sdk-test.txt', $uploaded->key);
        self::assertCount(3, $history);

        $presign = $history[0]['request'];
        self::assertSame(self::API . '/v1/uploads/presign', (string) $presign->getUri());
        self::assertSame([
            'filename' => 'sdk-test.txt',
            'contentType' => 'text/plain',
            'size' => 17,
            'folder' => 'avatars',
            'metadata' => ['origin' => 'tests'],
        ], $this->decode((string) $presign->getBody()));
        self::assertSame('dlk_dev_test_key', substr($presign->getHeaderLine('Authorization'), 7));
        self::assertSame('dilnaka-php/0.1.0', $presign->getHeaderLine('User-Agent'));

        $put = $history[1]['request'];
        self::assertSame('PUT', $put->getMethod());
        self::assertSame('https://s3.example.com/presigned-upload', (string) $put->getUri());
        self::assertSame("upload test body\n", $uploadedBody);
        self::assertTrue($bodyIsStream, 'The single PUT body is streamed from the file.');
        self::assertSame('17', $put->getHeaderLine('Content-Length'));
        self::assertSame('private', $put->getHeaderLine('x-amz-acl'));
        self::assertSame('text/plain', $put->getHeaderLine('Content-Type'));
        self::assertSame(25, $history[0]['options']['timeout']);
        self::assertSame(300, $history[1]['options']['timeout']);

        self::assertSame(self::API . '/v1/uploads/complete', (string) $history[2]['request']->getUri());
        self::assertSame(['fileId' => 'file_123'], $this->decode((string) $history[2]['request']->getBody()));

        self::assertCount(1, $progress);
        self::assertSame(['file_123', 17, 17, null], [
            $progress[0]->fileId,
            $progress[0]->uploadedBytes,
            $progress[0]->totalBytes,
            $progress[0]->partNumber,
        ]);
    }

    public function testFilenameOptionNamesTheStoredFileAndGuessesItsType(): void
    {
        $history = [];
        $client = $this->makeClient([
            $this->json($this->presignPayload()),
            new Response(200),
            $this->json($this->filePayload()),
        ], $history);

        $client->upload($this->file('tmp-8a1f.bin', 'body'), ['filename' => 'report.pdf', 'uploadTimeout' => 42]);

        $payload = $this->decode((string) $history[0]['request']->getBody());
        self::assertSame('report.pdf', $payload['filename']);
        self::assertSame('application/pdf', $payload['contentType']);
        self::assertArrayNotHasKey('metadata', $payload);
        self::assertSame(42, $history[1]['options']['timeout']);
    }

    public function testSinglePutStreamsALargeFileWithinASmallMemoryLimit(): void
    {
        $history = [];
        $received = 0;
        $client = $this->makeClient([
            $this->json($this->presignPayload()),
            function (RequestInterface $request) use (&$received): Response {
                $body = $request->getBody();
                while (!$body->eof()) {
                    $received += strlen($body->read(65536));
                }

                return new Response(200);
            },
            $this->json($this->filePayload()),
        ], $history, ['multipartThreshold' => 64 * 1024 * 1024]);
        $path = $this->directory . DIRECTORY_SEPARATOR . 'large.bin';
        $size = 48 * 1024 * 1024;
        $handle = fopen($path, 'wb');
        ftruncate($handle, $size);
        fclose($handle);

        // Less headroom than the file is large: reading it into memory would
        // exhaust this limit.
        $previousLimit = ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 16 * 1024 * 1024));

        try {
            $client->upload($path);
        } finally {
            ini_set('memory_limit', (string) $previousLimit);
        }

        self::assertSame($size, $received);
        self::assertSame((string) $size, $history[1]['request']->getHeaderLine('Content-Length'));
    }

    public function testSinglePutFailureIsAnApiError(): void
    {
        $history = [];
        $client = $this->makeClient([
            $this->json($this->presignPayload()),
            new Response(403, [], 'AccessDenied'),
        ], $history);

        try {
            $client->upload($this->file('sdk-test.txt', 'body'));
            self::fail('Expected DilnakaApiException.');
        } catch (DilnakaApiException $exception) {
            self::assertSame('Upload PUT failed with status 403.', $exception->getMessage());
            self::assertSame(403, $exception->getStatusCode());
            self::assertSame('AccessDenied', $exception->getResponseBody());
        }

        self::assertCount(2, $history);
    }

    public function testUploadSurfacesPresignApiError(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(403, [], json_encode(['error' => 'Invalid API key'], JSON_THROW_ON_ERROR)),
        ], $history);

        $this->expectException(DilnakaApiException::class);
        $this->expectExceptionMessage('Invalid API key');

        $client->upload($this->file('sdk-test.txt', 'body'));
    }

    public function testMissingFileAndDirectoryRaiseFileNotFound(): void
    {
        $history = [];
        $client = $this->makeClient([], $history);

        foreach ([[$this->directory . '/missing.txt', 'File not found'], [$this->directory, 'Path is not a file']] as [$path, $message]) {
            try {
                $client->upload($path);
                self::fail('Expected FileNotFoundException.');
            } catch (FileNotFoundException $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        }

        self::assertSame([], $history);
    }

    public function testUnknownUploadOptionIsRejected(): void
    {
        $history = [];
        $client = $this->makeClient([], $history);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown upload option: concurrency.');

        $client->upload($this->file('a.txt', 'body'), ['concurrency' => 2]);
    }

    // ---------------------------------------------------------------- multipart

    public function testMultipartUploadsPartsConcurrentlyAndPresignsInWindows(): void
    {
        $partCount = 10;
        $contents = 'abcdefghijklmnopqrstuvwxyz0123456789AB'; // 38 bytes -> 10 parts of 4
        $calls = [];
        $active = 0;
        $peak = 0;

        // Each PUT stays pending until the queue is waited on, as a real
        // transfer would, so overlapping requests are observable.
        $onPut = function (int $partNumber) use (&$active, &$peak): PromiseInterface {
            $active++;
            $peak = max($peak, $active);
            $promise = new Promise(function () use (&$promise, &$active, $partNumber): void {
                $active--;
                $promise->resolve(new Response(200, ['ETag' => "\"etag-{$partNumber}\""]));
            });

            return $promise;
        };
        $client = $this->makeRoutedClient($this->storage(4, $partCount, $onPut, $calls), ['uploadConcurrency' => 3]);

        $uploaded = $client->upload($this->file('big.bin', $contents), ['multipartThreshold' => 10]);

        self::assertSame('file_big', $uploaded->id);
        self::assertSame(3, $peak);

        $create = $this->decode($calls[0]['body']);
        self::assertSame(self::API . '/v1/uploads/multipart/create', $calls[0]['url']);
        self::assertSame(38, $create['size']);
        self::assertSame('application/octet-stream', $create['contentType']);

        // Windows of twice the concurrency, requested as the upload reaches them.
        self::assertSame([[1, 2, 3, 4, 5, 6], [7, 8, 9, 10]], $this->presignedWindows($calls));
        $bodies = $this->putBodies($calls);
        ksort($bodies);
        self::assertSame($contents, implode('', array_map(static fn (array $b): string => $b[0], $bodies)));
        self::assertSame(['AB'], $bodies[10]);

        $complete = $calls[count($calls) - 1];
        self::assertSame(self::API . '/v1/uploads/multipart/complete', $complete['url']);
        self::assertSame(
            array_map(
                static fn (int $number): array => ['partNumber' => $number, 'etag' => "\"etag-{$number}\""],
                range(1, $partCount),
            ),
            $this->decode($complete['body'])['parts'],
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
        $client = $this->makeRoutedClient($this->storage(2, 10, $onPut, $calls));
        self::assertSame(4, $client->config->uploadConcurrency);

        $client->upload($this->file('big.bin', self::CONTENTS), ['multipartThreshold' => 10]);

        self::assertSame(4, $peak);
        self::assertSame([[1, 2, 3, 4, 5, 6, 7, 8], [9, 10]], $this->presignedWindows($calls));
    }

    public function testOnSessionStartedRunsBeforeTheFirstPart(): void
    {
        $calls = [];
        $client = $this->makeRoutedClient($this->storage(4, 5, $this->okPut(), $calls));
        $sessions = [];

        $client->upload($this->file('big.bin', self::CONTENTS), [
            'multipartThreshold' => 10,
            'onSessionStarted' => function (MultipartUpload $session) use (&$calls, &$sessions): void {
                $sessions[] = $session;
                $calls[] = ['method' => 'CALLBACK', 'url' => 'onSessionStarted', 'body' => ''];
            },
        ]);

        self::assertCount(1, $sessions);
        self::assertSame('file_big', $sessions[0]->fileId);
        self::assertSame('uploads/big.bin', $sessions[0]->key);
        self::assertSame('upload-1', $sessions[0]->uploadId);
        self::assertSame(4, $sessions[0]->partSize);
        self::assertSame(5, $sessions[0]->partCount);
        self::assertEquals(new \DateTimeImmutable(self::SESSION_EXPIRES_AT), $sessions[0]->sessionExpiresAt);

        $order = array_map(static fn (array $call): string => $call['method'] . ' ' . $call['url'], $calls);
        self::assertSame('POST ' . self::API . '/v1/uploads/multipart/create', $order[0]);
        self::assertSame('CALLBACK onSessionStarted', $order[1]);
        self::assertSame('POST ' . self::API . '/v1/uploads/multipart/parts', $order[2]);
        self::assertStringStartsWith('PUT ', $order[3]);
    }

    public function testProgressReportsEachPartUpToTheTotal(): void
    {
        $calls = [];
        $client = $this->makeRoutedClient($this->storage(8, 3, $this->okPut(), $calls), ['uploadConcurrency' => 1]);
        $progress = [];

        $client->upload($this->file('big.bin', self::CONTENTS), [
            'multipartThreshold' => 10,
            'onProgress' => function (UploadProgress $event) use (&$progress): void {
                $progress[] = [$event->fileId, $event->partNumber, $event->uploadedBytes, $event->totalBytes];
            },
        ]);

        self::assertSame([
            ['file_big', 1, 8, 20],
            ['file_big', 2, 16, 20],
            ['file_big', 3, 20, 20],
        ], $progress);
    }

    public function testAPartFailingPastPartRetriesInterruptsWithoutAborting(): void
    {
        $calls = [];
        $onPut = static fn (int $partNumber): Response => $partNumber === 2
            ? new Response(503, [], 'SlowDown')
            : new Response(200, ['ETag' => "\"etag-{$partNumber}\""]);
        $client = $this->makeRoutedClient($this->storage(4, 5, $onPut, $calls), ['uploadConcurrency' => 2]);

        try {
            $client->upload($this->file('big.bin', self::CONTENTS), ['multipartThreshold' => 10]);
            self::fail('Expected UploadInterruptedException.');
        } catch (UploadInterruptedException $exception) {
            self::assertSame('file_big', $exception->getFileId());
            $cause = $exception->getPrevious();
            self::assertInstanceOf(DilnakaApiException::class, $cause);
            self::assertSame(503, $cause->getStatusCode());
        }

        // One attempt plus partRetries (5) retries, backing off 1, 2, 4, 8, 16 s.
        self::assertCount(6, $this->putBodies($calls)[2]);
        self::assertSame([1.0, 2.0, 4.0, 8.0, 16.0], $client->pauses);
        $urls = array_column($calls, 'url');
        self::assertNotContains(self::API . '/v1/uploads/multipart/abort', $urls);
        self::assertNotContains(self::API . '/v1/uploads/multipart/complete', $urls);
        self::assertNotContains('https://s3.example.com/part-5', $urls);
    }

    public function testPartRetriesFollowPartRetriesSetting(): void
    {
        $calls = [];
        $onPut = static fn (): Response => new Response(500);
        $client = $this->makeRoutedClient(
            $this->storage(4, 5, $onPut, $calls),
            ['uploadConcurrency' => 1, 'partRetries' => 0],
        );

        try {
            $client->upload($this->file('big.bin', self::CONTENTS), ['multipartThreshold' => 10]);
            self::fail('Expected UploadInterruptedException.');
        } catch (UploadInterruptedException) {
        }

        self::assertCount(1, $this->putBodies($calls)[1]);
        self::assertSame([], $client->pauses);
    }

    public function testPartRetriesHonourRetryAfterNetworkErrorsAnd408(): void
    {
        $calls = [];
        $attempts = 0;
        $onPut = static function (int $partNumber, RequestInterface $request) use (&$attempts) {
            if ($partNumber !== 1) {
                return new Response(200, ['ETag' => "\"etag-{$partNumber}\""]);
            }

            return match ($attempts++) {
                0 => new Response(429, ['Retry-After' => '3']),
                1 => Create::rejectionFor(new ConnectException('Connection reset', $request)),
                2 => new Response(408),
                3 => new Response(503, ['Retry-After' => '120']),
                default => new Response(200, ['ETag' => '"etag-1"']),
            };
        };
        $client = $this->makeRoutedClient($this->storage(4, 5, $onPut, $calls), ['uploadConcurrency' => 1]);

        $uploaded = $client->upload($this->file('big.bin', self::CONTENTS), ['multipartThreshold' => 10]);

        self::assertSame('file_big', $uploaded->id);
        // Retry-After 3 s, then 2 s and 4 s of backoff, then Retry-After capped at 30 s.
        self::assertSame([3.0, 2.0, 4.0, 30.0], $client->pauses);
        self::assertCount(5, $this->putBodies($calls)[1]);
        self::assertSame('"etag-1"', $this->decode($calls[count($calls) - 1]['body'])['parts'][0]['etag']);
    }

    public function testA403RepresignsThePartAndRetries(): void
    {
        $calls = [];
        $attempts = 0;
        $onPut = function (int $partNumber) use (&$attempts): Response {
            if ($partNumber === 2 && $attempts++ === 0) {
                return new Response(403, [], 'Request has expired');
            }

            return new Response(200, ['ETag' => "\"etag-{$partNumber}\""]);
        };
        $client = $this->makeRoutedClient($this->storage(4, 5, $onPut, $calls), ['uploadConcurrency' => 2]);

        $client->upload($this->file('big.bin', self::CONTENTS), ['multipartThreshold' => 10]);

        self::assertSame([[1, 2, 3, 4], [2], [5]], $this->presignedWindows($calls));
        self::assertSame(['4567', '4567'], $this->putBodies($calls)[2]);
        self::assertSame([], $client->pauses);

        $complete = $this->decode($calls[count($calls) - 1]['body']);
        self::assertSame([1, 2, 3, 4, 5], array_column($complete['parts'], 'partNumber'));
        self::assertSame('"etag-2"', $complete['parts'][1]['etag']);
    }

    public function testOther4xxFailsThePartAtOnce(): void
    {
        foreach ([400, 404, 413] as $status) {
            $calls = [];
            $onPut = static fn (int $partNumber): Response => $partNumber === 2
                ? new Response($status, [], 'nope')
                : new Response(200, ['ETag' => '"e"']);
            $client = $this->makeRoutedClient($this->storage(4, 5, $onPut, $calls), ['uploadConcurrency' => 1]);

            try {
                $client->upload($this->file('big.bin', self::CONTENTS), ['multipartThreshold' => 10]);
                self::fail('Expected UploadInterruptedException.');
            } catch (UploadInterruptedException $exception) {
                self::assertSame($status, $exception->getPrevious()->getStatusCode());
            }

            self::assertCount(1, $this->putBodies($calls)[2]);
            self::assertSame([[1, 2]], $this->presignedWindows($calls));
            self::assertSame([1, 2], array_keys($this->putBodies($calls)));
            self::assertSame([], $client->pauses);
            self::assertNotContains(self::API . '/v1/uploads/multipart/abort', array_column($calls, 'url'));
        }
    }

    public function testAFailedPresignInterruptsWithoutAborting(): void
    {
        $calls = [];
        $storage = $this->storage(4, 5, $this->okPut(), $calls);
        $windows = 0;
        $client = $this->makeRoutedClient(function (RequestInterface $request) use ($storage, &$windows, &$calls) {
            if (str_ends_with((string) $request->getUri(), '/multipart/parts') && $windows++ === 1) {
                $calls[] = ['method' => 'POST', 'url' => (string) $request->getUri(), 'body' => ''];

                return new Response(500, [], json_encode(['error' => 'boom'], JSON_THROW_ON_ERROR));
            }

            return $storage($request);
        }, ['uploadConcurrency' => 2]);

        try {
            $client->upload($this->file('big.bin', self::CONTENTS), ['multipartThreshold' => 10]);
            self::fail('Expected UploadInterruptedException.');
        } catch (UploadInterruptedException $exception) {
            self::assertSame('file_big', $exception->getFileId());
            self::assertSame('boom', $exception->getPrevious()->getMessage());
        }

        self::assertNotContains(self::API . '/v1/uploads/multipart/abort', array_column($calls, 'url'));
    }

    // ---------------------------------------------------------------- resume

    public function testResumeSendsOnlyMissingPartsAndCompletesWithOldAndNewEtags(): void
    {
        $calls = [];
        $status = $this->statusPayload([
            'uploadedParts' => [
                ['partNumber' => 1, 'etag' => '"old-1"', 'size' => 4],
                ['partNumber' => 3, 'etag' => '"old-3"', 'size' => 4],
            ],
            'missingParts' => [2, 4, 5],
            'uploadedBytes' => 8,
        ]);
        $client = $this->makeRoutedClient($this->storage(4, 5, $this->okPut(), $calls, $status));
        $progress = [];

        $uploaded = $client->resumeUpload($this->file('big.bin', self::CONTENTS), 'file_big', [
            'onProgress' => function (UploadProgress $event) use (&$progress): void {
                $progress[] = [$event->partNumber, $event->uploadedBytes, $event->totalBytes];
            },
        ]);

        self::assertSame('file_big', $uploaded->id);
        self::assertSame(self::API . '/v1/uploads/multipart/status', $calls[0]['url']);
        self::assertSame(['fileId' => 'file_big'], $this->decode($calls[0]['body']));
        self::assertSame([[2, 4, 5]], $this->presignedWindows($calls));

        $bodies = $this->putBodies($calls);
        ksort($bodies);
        self::assertSame([2 => ['4567'], 4 => ['cdef'], 5 => ['ghij']], $bodies);
        self::assertSame([[2, 12, 20], [4, 16, 20], [5, 20, 20]], $progress);

        self::assertSame(['fileId' => 'file_big', 'parts' => [
            ['partNumber' => 1, 'etag' => '"old-1"'],
            ['partNumber' => 2, 'etag' => '"etag-2"'],
            ['partNumber' => 3, 'etag' => '"old-3"'],
            ['partNumber' => 4, 'etag' => '"etag-4"'],
            ['partNumber' => 5, 'etag' => '"etag-5"'],
        ]], $this->decode($calls[count($calls) - 1]['body']));
    }

    public function testResumeWithNothingMissingOnlyCompletes(): void
    {
        $calls = [];
        $status = $this->statusPayload([
            'uploadedParts' => [
                ['partNumber' => 1, 'etag' => '"a"', 'size' => 16],
                ['partNumber' => 2, 'etag' => '"b"', 'size' => 4],
            ],
            'partSize' => 16,
            'partCount' => 2,
            'missingParts' => [],
            'uploadedBytes' => 20,
        ]);
        $client = $this->makeRoutedClient($this->storage(16, 2, $this->okPut(), $calls, $status));

        $client->resumeUpload($this->file('big.bin', self::CONTENTS), 'file_big');

        self::assertSame(
            [self::API . '/v1/uploads/multipart/status', self::API . '/v1/uploads/multipart/complete'],
            array_column($calls, 'url'),
        );
    }

    public function testResumeOfAnUploadedUploadReturnsItsFileWithoutSendingBytes(): void
    {
        $history = [];
        $client = $this->makeClient([
            $this->json($this->statusPayload([
                'status' => 'uploaded',
                'uploadedParts' => [],
                'missingParts' => [],
                'uploadedBytes' => 20,
                'sessionExpiresAt' => null,
                'file' => $this->filePayload(['id' => 'file_big', 'size' => 20]),
            ])),
        ], $history);

        // Status comes first, so the local copy need not exist any more.
        $file = $client->resumeUpload($this->directory . '/gone.bin', 'file_big');

        self::assertSame('file_big', $file->id);
        self::assertCount(1, $history);
    }

    public function testResumeOfAPendingUploadWhoseLocalFileIsGoneRaisesFileNotFound(): void
    {
        $history = [];
        $client = $this->makeClient([$this->json($this->statusPayload())], $history);

        try {
            $client->resumeUpload($this->directory . '/gone.bin', 'file_big');
            self::fail('Expected FileNotFoundException.');
        } catch (FileNotFoundException) {
        }

        self::assertCount(1, $history);
    }

    public function testResumeOfAFailedUploadRaisesUploadFailed(): void
    {
        $history = [];
        $client = $this->makeClient([
            $this->json($this->statusPayload([
                'status' => 'failed',
                'uploadedParts' => [],
                'missingParts' => [],
                'uploadedBytes' => 0,
                'sessionExpiresAt' => null,
                'failureReason' => 'Multipart upload aborted by client.',
                'file' => $this->filePayload(['id' => 'file_big', 'status' => 'failed']),
            ])),
        ], $history);

        try {
            $client->resumeUpload($this->file('big.bin', self::CONTENTS), 'file_big');
            self::fail('Expected UploadFailedException.');
        } catch (UploadFailedException $exception) {
            self::assertSame('file_big', $exception->getFileId());
            self::assertSame('Multipart upload aborted by client.', $exception->getReason());
        }

        self::assertCount(1, $history);
    }

    public function testResumeOfAChangedFileFails(): void
    {
        $history = [];
        $client = $this->makeClient([$this->json($this->statusPayload())], $history);

        try {
            $client->resumeUpload($this->file('big.bin', self::CONTENTS . 'more'), 'file_big');
            self::fail('Expected UploadFailedException.');
        } catch (UploadFailedException $exception) {
            self::assertSame('file_big', $exception->getFileId());
            self::assertStringContainsString('the file changed', $exception->getReason());
        }

        self::assertCount(1, $history);
    }

    // ---------------------------------------------------------------- cancel

    public function testCancelRaisesUploadCancelledAndDoesNotAbort(): void
    {
        $calls = [];
        $client = $this->makeRoutedClient($this->storage(4, 5, $this->okPut(), $calls), ['uploadConcurrency' => 1]);
        $landed = 0;

        try {
            $client->upload($this->file('big.bin', self::CONTENTS), [
                'multipartThreshold' => 10,
                'onProgress' => function () use (&$landed): void {
                    $landed++;
                },
                'shouldCancel' => function () use (&$landed): bool {
                    return $landed >= 2;
                },
            ]);
            self::fail('Expected UploadCancelledException.');
        } catch (UploadCancelledException $exception) {
            self::assertSame('file_big', $exception->getFileId());
        }

        self::assertSame([1, 2], array_keys($this->putBodies($calls)));
        $urls = array_column($calls, 'url');
        self::assertNotContains(self::API . '/v1/uploads/multipart/abort', $urls);
        self::assertNotContains(self::API . '/v1/uploads/multipart/complete', $urls);
    }

    public function testCancelIsCheckedBetweenPartRetries(): void
    {
        $calls = [];
        $client = $this->makeRoutedClient(
            $this->storage(4, 5, static fn (): Response => new Response(503), $calls),
            ['uploadConcurrency' => 1],
        );

        try {
            $client->upload($this->file('big.bin', self::CONTENTS), [
                'multipartThreshold' => 10,
                'shouldCancel' => fn (): bool => count($client->pauses) >= 2,
            ]);
            self::fail('Expected UploadCancelledException.');
        } catch (UploadCancelledException $exception) {
            self::assertSame('file_big', $exception->getFileId());
        }

        self::assertCount(2, $this->putBodies($calls)[1]);
        self::assertNotContains(self::API . '/v1/uploads/multipart/abort', array_column($calls, 'url'));
    }

    public function testCancelBeforeTheUploadExistsCarriesNoFileId(): void
    {
        $history = [];
        $client = $this->makeClient([], $history);

        try {
            $client->upload($this->file('a.txt', 'body'), ['shouldCancel' => static fn (): bool => true]);
            self::fail('Expected UploadCancelledException.');
        } catch (UploadCancelledException $exception) {
            self::assertNull($exception->getFileId());
        }

        self::assertSame([], $history);
    }

    // ---------------------------------------------------------------- low level

    public function testParsesUploadStatus(): void
    {
        $history = [];
        $client = $this->makeClient([
            $this->json($this->statusPayload([
                'uploadedParts' => [['partNumber' => 1, 'etag' => '"a"', 'size' => 4]],
                'missingParts' => [2, 3, 4, 5],
                'uploadedBytes' => 4,
            ])),
            $this->json($this->statusPayload([
                'status' => 'failed',
                'uploadedParts' => [],
                'missingParts' => [],
                'uploadedBytes' => 0,
                'sessionExpiresAt' => null,
                'failureReason' => 'aborted',
                'file' => $this->filePayload(['id' => 'file_big', 'status' => 'failed']),
            ])),
        ], $history);

        $pending = $client->getMultipartUploadStatus('file_big');
        self::assertSame('file_big', $pending->fileId);
        self::assertSame('pending', $pending->status);
        self::assertSame([20, 4, 5, 4], [$pending->size, $pending->partSize, $pending->partCount, $pending->uploadedBytes]);
        self::assertCount(1, $pending->uploadedParts);
        self::assertSame([1, '"a"', 4], [
            $pending->uploadedParts[0]->partNumber,
            $pending->uploadedParts[0]->etag,
            $pending->uploadedParts[0]->size,
        ]);
        self::assertSame([2, 3, 4, 5], $pending->missingParts);
        self::assertEquals(new \DateTimeImmutable(self::SESSION_EXPIRES_AT), $pending->sessionExpiresAt);
        self::assertNull($pending->failureReason);
        self::assertNull($pending->file);

        $failed = $client->getMultipartUploadStatus('file_big');
        self::assertSame('failed', $failed->status);
        self::assertNull($failed->sessionExpiresAt);
        self::assertSame('aborted', $failed->failureReason);
        self::assertSame('failed', $failed->file?->status);
        self::assertSame(self::API . '/v1/uploads/multipart/status', (string) $history[0]['request']->getUri());
    }

    public function testPresignsPartsAndCompletesWithTypedParts(): void
    {
        $history = [];
        $client = $this->makeClient([
            $this->json([
                'fileId' => 'file_big',
                'uploadId' => 'upload-1',
                'parts' => [
                    ['partNumber' => 1, 'uploadUrl' => 'https://s3.example.com/part-1', 'method' => 'PUT'],
                    ['partNumber' => 2, 'uploadUrl' => 'https://s3.example.com/part-2', 'method' => 'PUT'],
                ],
                'expiresIn' => 900,
                'sessionExpiresAt' => self::SESSION_EXPIRES_AT,
            ]),
            $this->json($this->filePayload(['id' => 'file_big'])),
            $this->json($this->filePayload(['id' => 'file_big', 'status' => 'failed'])),
        ], $history);

        $parts = $client->presignMultipartParts('file_big', [1, 2]);
        self::assertSame('file_big', $parts->fileId);
        self::assertSame([1 => 'https://s3.example.com/part-1', 2 => 'https://s3.example.com/part-2'], $parts->parts);
        self::assertSame(900, $parts->expiresIn);
        self::assertEquals(new \DateTimeImmutable(self::SESSION_EXPIRES_AT), $parts->sessionExpiresAt);

        $client->completeMultipartUpload('file_big', [new MultipartUploadPart(1, '"a"'), new MultipartUploadPart(2, '"b"')]);
        self::assertSame(
            ['fileId' => 'file_big', 'parts' => [['partNumber' => 1, 'etag' => '"a"'], ['partNumber' => 2, 'etag' => '"b"']]],
            $this->decode((string) $history[1]['request']->getBody()),
        );

        self::assertSame('failed', $client->abortMultipartUpload('file_big')->status);
        self::assertSame(self::API . '/v1/uploads/multipart/abort', (string) $history[2]['request']->getUri());

        try {
            $client->presignMultipartParts('file_big', range(1, 501));
            self::fail('Expected oversized presign exception.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('partNumbers must not hold more than 500 entries.', $exception->getMessage());
        }
        self::assertCount(3, $history);
    }

    public function testDeleteFileIsTyped(): void
    {
        $history = [];
        $client = $this->makeClient([
            $this->json([
                'success' => true,
                'deleted' => true,
                'fileId' => 'file_123',
                'file' => $this->filePayload(['status' => 'deleted']),
            ]),
        ], $history);

        $deleted = $client->deleteFile('file_123');

        self::assertInstanceOf(DeletedFile::class, $deleted);
        self::assertTrue($deleted->deleted);
        self::assertSame('file_123', $deleted->fileId);
        self::assertSame('deleted', $deleted->file->status);
        self::assertSame('DELETE', $history[0]['request']->getMethod());
        self::assertSame(self::API . '/v1/files/file_123', (string) $history[0]['request']->getUri());
    }

    public function testAResponseMissingARequiredFieldIsAnApiError(): void
    {
        $history = [];
        $withoutId = $this->filePayload();
        unset($withoutId['id']);
        $createWithoutSession = [
            'fileId' => 'file_big', 'key' => 'uploads/big.bin', 'bucket' => 'b', 'uploadId' => 'u',
            'partSize' => 4, 'partCount' => 5, 'method' => 'PUT',
        ];
        $presignWithOldKeyName = $this->presignPayload();
        unset($presignWithOldKeyName['key']);
        $presignWithOldKeyName['fileKey'] = 'uploads/sdk-test.txt';

        $client = $this->makeClient([
            // A File under the dropped `fileId` name is not read as `id`.
            $this->json($withoutId + ['fileId' => 'file_123']),
            $this->json($createWithoutSession),
            $this->json($presignWithOldKeyName),
            $this->json(['deleted' => true, 'fileId' => 'file_123']),
            $this->json($this->filePayload(['size' => '17'])),
        ], $history);

        $cases = [
            ['"id"', fn () => $client->getFile('file_123')],
            ['"sessionExpiresAt"', fn () => $client->createMultipartUpload('big.bin', 'application/octet-stream', 20)],
            ['"key"', fn () => $client->createPresignedUpload('a.txt', 'text/plain', 4)],
            ['"file"', fn () => $client->deleteFile('file_123')],
            ['"size" must be an integer', fn () => $client->getFile('file_123')],
        ];

        foreach ($cases as [$field, $call]) {
            try {
                $call();
                self::fail("Expected an API error naming {$field}.");
            } catch (DilnakaApiException $exception) {
                self::assertStringContainsString($field, $exception->getMessage());
            }
        }
    }

    public function testRaisesApiErrorForNonJsonResponses(): void
    {
        $history = [];
        $client = $this->makeClient([new Response(200, [], '<html>Redirecting</html>')], $history);

        try {
            $client->listFiles();
            self::fail('Expected non-JSON exception.');
        } catch (DilnakaApiException $exception) {
            self::assertSame('Dilnaka API returned non-JSON response.', $exception->getMessage());
            self::assertSame(200, $exception->getStatusCode());
            self::assertSame('<html>Redirecting</html>', $exception->getResponseBody());
        }
    }

    public function testApiErrorPrefersTheHumanMessage(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(400, [], json_encode(['success' => false, 'error' => 'BAD_INPUT', 'message' => 'Size is too large.'], JSON_THROW_ON_ERROR)),
        ], $history);

        try {
            $client->getFile('file_123');
            self::fail('Expected DilnakaApiException.');
        } catch (DilnakaApiException $exception) {
            self::assertSame('Size is too large.', $exception->getMessage());
            self::assertSame(400, $exception->getStatusCode());
        }
    }

    public function testTransportErrorsAreHttpErrors(): void
    {
        $history = [];
        $client = $this->makeClient([
            static fn (RequestInterface $request) => throw new ConnectException('Could not resolve host', $request),
        ], $history);

        try {
            $client->getFile('file_123');
            self::fail('Expected DilnakaHttpException.');
        } catch (DilnakaHttpException $exception) {
            self::assertStringContainsString('Could not resolve host', $exception->getMessage());
            self::assertInstanceOf(ConnectException::class, $exception->getPrevious());
        }
    }

    public function testListsFilesWithOptionalLimit(): void
    {
        $history = [];
        $client = $this->makeClient([
            $this->json(['files' => [$this->filePayload(), $this->filePayload(['id' => 'file_456', 'size' => 33])]]),
            $this->json(['files' => []]),
            $this->json([$this->filePayload()]),
        ], $history);

        $files = $client->listFiles();
        self::assertSame(['file_123', 'file_456'], array_map(static fn ($file) => $file->id, $files));
        self::assertSame(33, $files[1]->size);
        self::assertSame('sdk-test.txt', $files[0]->originalName);

        self::assertSame([], $client->listFiles(500));

        // Only the `{files: [...]}` shape is read.
        try {
            $client->listFiles();
            self::fail('Expected DilnakaApiException.');
        } catch (DilnakaApiException $exception) {
            self::assertStringContainsString('"files"', $exception->getMessage());
        }

        self::assertSame(
            [self::API . '/v1/files', self::API . '/v1/files?limit=500', self::API . '/v1/files'],
            array_map(static fn (array $entry): string => (string) $entry['request']->getUri(), $history),
        );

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

    public function testGetsFilesAndAccessUrls(): void
    {
        $history = [];
        $client = $this->makeClient([
            $this->json($this->filePayload(['metadata' => ['origin' => 'tests'], 'publicUrl' => 'https://cdn.example.com/a'])),
            $this->json(['fileId' => 'file_123', 'url' => 'https://signed.example.com/file', 'expiresIn' => 600, 'isTemporary' => true]),
            $this->json(['fileId' => 'file_123', 'url' => 'https://cdn.example.com/a', 'expiresIn' => null, 'isTemporary' => false]),
        ], $history);

        $file = $client->getFile('file_123');
        self::assertSame(['origin' => 'tests'], $file->metadata);
        self::assertSame('https://cdn.example.com/a', $file->publicUrl);
        self::assertSame('"abc"', $file->etag);

        $access = $client->getFileAccessUrl('file_123', 600);
        self::assertSame(['file_123', 'https://signed.example.com/file', 600, true], [
            $access->fileId, $access->url, $access->expiresIn, $access->isTemporary,
        ]);

        $public = $client->getFileAccessUrl('file_123');
        self::assertNull($public->expiresIn);
        self::assertFalse($public->isTemporary);

        self::assertSame(self::API . '/v1/files/file_123/access-url?expiresIn=600', (string) $history[1]['request']->getUri());
        self::assertSame(self::API . '/v1/files/file_123/access-url', (string) $history[2]['request']->getUri());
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

    public function testFileIdIsPercentEncodedInPaths(): void
    {
        $history = [];
        $client = $this->makeClient([
            $this->json($this->filePayload()),
            $this->json(['fileId' => 'file_123', 'url' => 'https://signed.example.com/file', 'expiresIn' => 60, 'isTemporary' => true]),
            $this->json(['success' => true, 'deleted' => true, 'fileId' => 'a/b', 'file' => $this->filePayload()]),
        ], $history);

        $client->getFile('a/b?c#d e');
        $client->getFileAccessUrl('../admin', 60);
        $client->deleteFile('a/b');

        self::assertSame([
            self::API . '/v1/files/a%2Fb%3Fc%23d%20e',
            self::API . '/v1/files/..%2Fadmin/access-url?expiresIn=60',
            self::API . '/v1/files/a%2Fb',
        ], array_map(static fn (array $entry): string => (string) $entry['request']->getUri(), $history));
    }

    public function testRemovedSpellingsAreGone(): void
    {
        foreach ([
            'create_presigned_upload', 'complete_upload', 'create_multipart_upload', 'presign_multipart_parts',
            'complete_multipart_upload', 'abort_multipart_upload', 'list_files', 'get_file', 'get_file_access_url',
            'delete_file',
        ] as $method) {
            self::assertFalse(method_exists(Dilnaka::class, $method), "{$method} must not exist.");
        }

        $this->expectException(DilnakaConfigException::class);
        new Dilnaka(['apiKey' => 'dlk_dev_test_key', 'baseUrl' => 'https://example.com']);
    }

    // ---------------------------------------------------------------- JSON retries

    public function testRetries429HonouringRetryAfterAndGatewayErrorsWithBackoff(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(429, ['Retry-After' => '7'], json_encode(['error' => 'Too many requests'], JSON_THROW_ON_ERROR)),
            new Response(502, [], 'bad gateway'),
            new Response(503, [], 'unavailable'),
            $this->json(['files' => [$this->filePayload()]]),
        ], $history);

        self::assertCount(1, $client->listFiles());
        self::assertCount(4, $history);
        self::assertSame([7.0, 1.0, 2.0], $client->pauses);
    }

    public function testRetriesPostCallsWithTheSamePayload(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(504, [], 'gateway timeout'),
            $this->json($this->filePayload()),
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
            $this->json(['files' => []]),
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

    // ---------------------------------------------------------------- helpers

    /**
     * @param list<Response|callable> $responses
     * @param array<int, array{request: RequestInterface, options: array<string, mixed>}> $history
     * @param array<string, mixed> $options
     */
    private function makeClient(array $responses, array &$history, array $options = []): RecordingDilnaka
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        return new RecordingDilnaka([
            'apiKey' => 'dlk_dev_test_key',
            'timeout' => 25,
            'envFile' => $this->directory . DIRECTORY_SEPARATOR . 'missing.env',
            'httpClient' => new Client(['handler' => $stack, 'http_errors' => false]),
        ] + $options);
    }

    /**
     * A client whose HTTP layer answers by URL instead of by call order, for
     * flows whose requests overlap.
     *
     * @param callable(RequestInterface): (Response|PromiseInterface) $handler
     * @param array<string, mixed> $options
     */
    private function makeRoutedClient(callable $handler, array $options = []): RecordingDilnaka
    {
        $stack = HandlerStack::create(
            static fn (RequestInterface $request): PromiseInterface => Create::promiseFor($handler($request))
        );

        return new RecordingDilnaka([
            'apiKey' => 'dlk_dev_test_key',
            'timeout' => 25,
            'envFile' => $this->directory . DIRECTORY_SEPARATOR . 'missing.env',
            'httpClient' => new Client(['handler' => $stack, 'http_errors' => false]),
        ] + $options);
    }

    /**
     * A fake Dilnaka Storage for multipart flows. Part PUTs go to `$onPut`.
     *
     * @param callable(int, RequestInterface): (Response|PromiseInterface) $onPut
     * @param list<array{method: string, url: string, body: string}> $calls
     * @param array<string, mixed>|null $status the multipart/status answer
     */
    private function storage(int $partSize, int $partCount, callable $onPut, array &$calls, ?array $status = null): callable
    {
        return function (RequestInterface $request) use ($partSize, $partCount, $onPut, &$calls, $status) {
            $url = (string) $request->getUri();
            $body = (string) $request->getBody();
            $calls[] = ['method' => $request->getMethod(), 'url' => $url, 'body' => $body];

            if ($request->getMethod() === 'PUT') {
                return $onPut((int) substr($url, strrpos($url, '-') + 1), $request);
            }

            if (str_ends_with($url, '/v1/uploads/multipart/create')) {
                return $this->json([
                    'fileId' => 'file_big',
                    'key' => 'uploads/big.bin',
                    'bucket' => 'bucket-a',
                    'uploadId' => 'upload-1',
                    'partSize' => $partSize,
                    'partCount' => $partCount,
                    'method' => 'PUT',
                    'sessionExpiresAt' => self::SESSION_EXPIRES_AT,
                ]);
            }

            if (str_ends_with($url, '/v1/uploads/multipart/parts')) {
                return $this->json([
                    'fileId' => 'file_big',
                    'uploadId' => 'upload-1',
                    'parts' => array_map(
                        static fn (int $number): array => [
                            'partNumber' => $number,
                            'uploadUrl' => "https://s3.example.com/part-{$number}",
                            'method' => 'PUT',
                        ],
                        $this->decode($body)['partNumbers'],
                    ),
                    'expiresIn' => 900,
                    'sessionExpiresAt' => self::SESSION_EXPIRES_AT,
                ]);
            }

            if (str_ends_with($url, '/v1/uploads/multipart/status')) {
                return $this->json($status ?? $this->statusPayload());
            }

            $fileStatus = str_ends_with($url, '/abort') ? 'failed' : 'uploaded';

            return $this->json($this->filePayload(['id' => 'file_big', 'key' => 'uploads/big.bin', 'status' => $fileStatus]));
        };
    }

    private function okPut(): callable
    {
        return static fn (int $partNumber): Response => new Response(200, ['ETag' => "\"etag-{$partNumber}\""]);
    }

    /**
     * @param list<array{method: string, url: string, body: string}> $calls
     * @return list<list<int>>
     */
    private function presignedWindows(array $calls): array
    {
        $windows = [];
        foreach ($calls as $call) {
            if (str_ends_with($call['url'], '/multipart/parts') && $call['body'] !== '') {
                $windows[] = $this->decode($call['body'])['partNumbers'];
            }
        }

        return $windows;
    }

    /**
     * @param list<array{method: string, url: string, body: string}> $calls
     * @return array<int, list<string>> part number to the body of each attempt
     */
    private function putBodies(array $calls): array
    {
        $bodies = [];
        foreach ($calls as $call) {
            if ($call['method'] === 'PUT') {
                $bodies[(int) substr($call['url'], strrpos($call['url'], '-') + 1)][] = $call['body'];
            }
        }

        return $bodies;
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function filePayload(array $overrides = []): array
    {
        return array_replace([
            'id' => 'file_123',
            'key' => 'uploads/sdk-test.txt',
            'status' => 'uploaded',
            'originalName' => 'sdk-test.txt',
            'contentType' => 'text/plain',
            'size' => 17,
            'publicUrl' => null,
            'etag' => '"abc"',
            'metadata' => (object) [],
        ], $overrides);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function presignPayload(array $overrides = []): array
    {
        return array_replace([
            'fileId' => 'file_123',
            'key' => 'uploads/sdk-test.txt',
            'uploadUrl' => 'https://s3.example.com/presigned-upload',
            'expiresIn' => 300,
            'method' => 'PUT',
            'headers' => ['Content-Type' => 'text/plain'],
        ], $overrides);
    }

    /**
     * A pending 20-byte upload of five 4-byte parts with nothing sent yet.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function statusPayload(array $overrides = []): array
    {
        return array_replace([
            'fileId' => 'file_big',
            'status' => 'pending',
            'size' => 20,
            'partSize' => 4,
            'partCount' => 5,
            'uploadedParts' => [],
            'missingParts' => [1, 2, 3, 4, 5],
            'uploadedBytes' => 0,
            'sessionExpiresAt' => self::SESSION_EXPIRES_AT,
        ], $overrides);
    }

    /**
     * @param array<mixed> $payload
     */
    private function json(array $payload): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<mixed>
     */
    private function decode(string $json): array
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function file(string $name, string $contents): string
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, $contents);

        return $path;
    }
}

/**
 * A client that records every wait instead of sleeping: the test hook for
 * retry delays.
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
