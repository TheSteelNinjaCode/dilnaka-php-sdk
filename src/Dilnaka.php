<?php

declare(strict_types=1);

namespace Dilnaka;

use Dilnaka\Exception\DilnakaApiException;
use Dilnaka\Exception\DilnakaConfigException;
use Dilnaka\Exception\DilnakaException;
use Dilnaka\Exception\DilnakaHttpException;
use Dilnaka\Exception\FileNotFoundException;
use Dilnaka\Exception\UploadCancelledException;
use Dilnaka\Exception\UploadFailedException;
use Dilnaka\Exception\UploadInterruptedException;
use Dilnaka\Value\DeletedFile;
use Dilnaka\Value\FileAccessUrl;
use Dilnaka\Value\MultipartUpload;
use Dilnaka\Value\MultipartUploadPart;
use Dilnaka\Value\PresignedParts;
use Dilnaka\Value\PresignedUpload;
use Dilnaka\Value\UploadedFile;
use Dilnaka\Value\UploadedPart;
use Dilnaka\Value\UploadProgress;
use Dilnaka\Value\UploadStatus;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Promise\EachPromise;
use GuzzleHttp\Psr7\MimeType;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;

/**
 * Dilnaka Storage client.
 *
 * Not final so tests can replace `pause()`, the one place the client waits.
 */
class Dilnaka
{
    public const VERSION = '0.1.0';

    /** The server accepts at most this many part numbers per presign call. */
    private const MAX_PARTS_PER_PRESIGN = 500;

    /** GET /v1/files caps `limit` here. */
    private const MAX_LIST_LIMIT = 500;

    /** JSON API statuses retried up to `maxRetries` times. */
    private const RETRYABLE_STATUSES = [429, 502, 503, 504];

    /** Longest wait (seconds) between JSON API retries. */
    private const MAX_RETRY_DELAY = 60.0;

    /** First wait (seconds) before a part PUT retry; doubles each retry. */
    private const PART_RETRY_BASE_DELAY = 1.0;

    /** Longest wait (seconds) between part PUT retries. */
    private const MAX_PART_RETRY_DELAY = 30.0;

    private const CLIENT_OPTIONS = [
        'apiKey', 'timeout', 'uploadTimeout', 'multipartThreshold', 'uploadConcurrency',
        'maxRetries', 'partRetries', 'envFile', 'httpClient',
    ];

    private const UPLOAD_OPTIONS = [
        'folder', 'filename', 'contentType', 'metadata', 'multipartThreshold', 'uploadTimeout',
        'onProgress', 'onSessionStarted', 'shouldCancel',
    ];

    public readonly Config $config;

    private readonly ClientInterface $httpClient;

    /**
     * @param array{
     *   apiKey?: string,
     *   timeout?: int,
     *   uploadTimeout?: int,
     *   multipartThreshold?: int,
     *   uploadConcurrency?: int,
     *   maxRetries?: int,
     *   partRetries?: int,
     *   envFile?: string,
     *   httpClient?: ClientInterface
     * } $options
     */
    public function __construct(array $options = [])
    {
        $unknown = array_diff(array_keys($options), self::CLIENT_OPTIONS);
        if ($unknown !== []) {
            throw new DilnakaConfigException('Unknown Dilnaka option: ' . implode(', ', $unknown) . '.');
        }

        $this->config = Config::load($options);
        $this->httpClient = $options['httpClient'] ?? new Client([
            'http_errors' => false,
            'timeout' => $this->config->timeout,
        ]);
    }

    /**
     * Upload a local file.
     *
     * Files smaller than `multipartThreshold` use one presigned PUT streamed
     * from disk; larger files use a multipart upload. `onSessionStarted`
     * receives the MultipartUpload before any part is sent: persist its
     * `fileId`, and after an UploadInterruptedException or a crash pass it to
     * resumeUpload(). A transfer failure never aborts the multipart upload.
     *
     * @param array{
     *   folder?: string,
     *   filename?: string,
     *   contentType?: string,
     *   metadata?: array<string, mixed>,
     *   multipartThreshold?: int,
     *   uploadTimeout?: int,
     *   onProgress?: callable(UploadProgress): void,
     *   onSessionStarted?: callable(MultipartUpload): void,
     *   shouldCancel?: callable(): bool
     * } $options
     *
     * @throws FileNotFoundException when the path is not a readable file
     * @throws UploadInterruptedException when a multipart transfer stops; resumable
     * @throws UploadCancelledException when `shouldCancel` returns true
     * @throws UploadFailedException when the local file changes during the upload
     * @throws DilnakaApiException|DilnakaHttpException for a failed API call or single PUT
     */
    public function upload(string $path, array $options = []): UploadedFile
    {
        $run = $this->runOptions($options);
        $size = $this->localFileSize($path);

        $filename = $options['filename'] ?? basename($path);
        if (!is_string($filename) || trim($filename) === '') {
            throw new \InvalidArgumentException('filename must be a non-empty string.');
        }

        $contentType = $options['contentType'] ?? MimeType::fromFilename($filename) ?? 'application/octet-stream';
        $folder = $options['folder'] ?? 'uploads';
        $metadata = $options['metadata'] ?? null;

        $threshold = $options['multipartThreshold'] ?? $this->config->multipartThreshold;
        if (!is_int($threshold) || $threshold <= 0) {
            throw new \InvalidArgumentException('multipartThreshold must be an integer greater than 0.');
        }

        $this->throwIfCancelled($run, null);

        if ($size < $threshold) {
            return $this->singleUpload($path, $filename, $contentType, $size, $folder, $metadata, $run);
        }

        $session = $this->createMultipartUpload($filename, $contentType, $size, $folder, $metadata);
        if (isset($options['onSessionStarted'])) {
            ($options['onSessionStarted'])($session);
        }

        return $this->transferParts(
            path: $path,
            fileId: $session->fileId,
            size: $size,
            partSize: $session->partSize,
            partCount: $session->partCount,
            partNumbers: range(1, $session->partCount),
            etags: [],
            uploadedBytes: 0,
            run: $run,
        );
    }

    /**
     * Continue a multipart upload that upload() started, for example after an
     * UploadInterruptedException or a crash. Only the parts storage does not
     * hold yet are sent; progress starts at the bytes already uploaded.
     *
     * An upload that already completed returns its file without sending any
     * bytes. A failed upload, or a local file whose size no longer matches,
     * raises UploadFailedException.
     *
     * @param array{
     *   uploadTimeout?: int,
     *   onProgress?: callable(UploadProgress): void,
     *   shouldCancel?: callable(): bool
     * } $options the upload() options; those that shape a new upload are ignored
     */
    public function resumeUpload(string $path, string $fileId, array $options = []): UploadedFile
    {
        $run = $this->runOptions($options);
        $fileId = $this->requireFileId($fileId);

        $this->throwIfCancelled($run, $fileId);
        $status = $this->getMultipartUploadStatus($fileId);

        if ($status->status === 'uploaded') {
            return $status->file
                ?? throw new DilnakaApiException('Dilnaka API response missing field "file".');
        }

        if ($status->status === 'failed') {
            throw new UploadFailedException($status->fileId, $status->failureReason ?? 'The upload failed.');
        }

        if ($status->status !== 'pending') {
            throw new DilnakaApiException("Dilnaka API returned unknown upload status \"{$status->status}\".");
        }

        // Status first, then the local file: a finished upload returns its
        // file even when the local copy is gone.
        $size = $this->localFileSize($path);
        if ($size !== $status->size) {
            throw new UploadFailedException(
                $status->fileId,
                "the file changed: it is {$size} bytes, the upload expects {$status->size}.",
            );
        }

        $etags = [];
        foreach ($status->uploadedParts as $part) {
            $etags[$part->partNumber] = $part->etag;
        }

        return $this->transferParts(
            path: $path,
            fileId: $status->fileId,
            size: $size,
            partSize: $status->partSize,
            partCount: $status->partCount,
            partNumbers: $status->missingParts,
            etags: $etags,
            uploadedBytes: $status->uploadedBytes,
            run: $run,
        );
    }

    /**
     * @param array<string, mixed>|null $metadata
     */
    public function createPresignedUpload(
        string $filename,
        string $contentType,
        int $size,
        string $folder = 'uploads',
        ?array $metadata = null,
    ): PresignedUpload {
        $data = $this->post('/v1/uploads/presign', $this->uploadPayload($filename, $contentType, $size, $folder, $metadata));

        $headers = [];
        foreach (self::requireArray($data, 'headers') as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                throw new DilnakaApiException('Dilnaka API response field "headers" must map names to strings.');
            }
            $headers[$name] = $value;
        }

        return new PresignedUpload(
            fileId: self::requireString($data, 'fileId'),
            key: self::requireString($data, 'key'),
            uploadUrl: self::requireString($data, 'uploadUrl'),
            expiresIn: self::requireInt($data, 'expiresIn'),
            method: self::requireString($data, 'method'),
            headers: $headers,
        );
    }

    public function completeUpload(string $fileId): UploadedFile
    {
        return self::uploadedFile($this->post('/v1/uploads/complete', ['fileId' => $this->requireFileId($fileId)]));
    }

    /**
     * @param array<string, mixed>|null $metadata
     */
    public function createMultipartUpload(
        string $filename,
        string $contentType,
        int $size,
        string $folder = 'uploads',
        ?array $metadata = null,
    ): MultipartUpload {
        $data = $this->post(
            '/v1/uploads/multipart/create',
            $this->uploadPayload($filename, $contentType, $size, $folder, $metadata),
        );

        return new MultipartUpload(
            fileId: self::requireString($data, 'fileId'),
            key: self::requireString($data, 'key'),
            uploadId: self::requireString($data, 'uploadId'),
            partSize: self::requireInt($data, 'partSize'),
            partCount: self::requireInt($data, 'partCount'),
            sessionExpiresAt: self::requireTimestamp($data, 'sessionExpiresAt'),
        );
    }

    /**
     * Presign PUT URLs for up to 500 parts of a multipart upload.
     *
     * @param list<int> $partNumbers
     */
    public function presignMultipartParts(string $fileId, array $partNumbers): PresignedParts
    {
        $fileId = $this->requireFileId($fileId);

        if ($partNumbers === []) {
            throw new \InvalidArgumentException('partNumbers must not be empty.');
        }

        if (count($partNumbers) > self::MAX_PARTS_PER_PRESIGN) {
            throw new \InvalidArgumentException(
                'partNumbers must not hold more than ' . self::MAX_PARTS_PER_PRESIGN . ' entries.'
            );
        }

        $data = $this->post('/v1/uploads/multipart/parts', [
            'fileId' => $fileId,
            'partNumbers' => array_values($partNumbers),
        ]);

        $parts = [];
        foreach (self::requireList($data, 'parts') as $entry) {
            if (!is_array($entry)) {
                throw new DilnakaApiException('Dilnaka API response field "parts" must hold objects.');
            }
            $parts[self::requireInt($entry, 'partNumber')] = self::requireString($entry, 'uploadUrl');
        }

        return new PresignedParts(
            fileId: self::requireString($data, 'fileId'),
            parts: $parts,
            expiresIn: self::requireInt($data, 'expiresIn'),
            sessionExpiresAt: self::requireTimestamp($data, 'sessionExpiresAt'),
        );
    }

    /**
     * Which parts of a multipart upload storage holds, and which are missing.
     * A pending upload whose parts storage no longer holds answers 409.
     */
    public function getMultipartUploadStatus(string $fileId): UploadStatus
    {
        $data = $this->post('/v1/uploads/multipart/status', ['fileId' => $this->requireFileId($fileId)]);

        $uploadedParts = [];
        foreach (self::requireList($data, 'uploadedParts') as $entry) {
            if (!is_array($entry)) {
                throw new DilnakaApiException('Dilnaka API response field "uploadedParts" must hold objects.');
            }
            $uploadedParts[] = new UploadedPart(
                partNumber: self::requireInt($entry, 'partNumber'),
                etag: self::requireString($entry, 'etag'),
                size: self::requireInt($entry, 'size'),
            );
        }

        $missingParts = [];
        foreach (self::requireList($data, 'missingParts') as $number) {
            if (!is_int($number)) {
                throw new DilnakaApiException('Dilnaka API response field "missingParts" must hold integers.');
            }
            $missingParts[] = $number;
        }

        $file = $data['file'] ?? null;
        if ($file !== null && !is_array($file)) {
            throw new DilnakaApiException('Dilnaka API response field "file" must be an object.');
        }

        return new UploadStatus(
            fileId: self::requireString($data, 'fileId'),
            status: self::requireString($data, 'status'),
            size: self::requireInt($data, 'size'),
            partSize: self::requireInt($data, 'partSize'),
            partCount: self::requireInt($data, 'partCount'),
            uploadedParts: $uploadedParts,
            missingParts: $missingParts,
            uploadedBytes: self::requireInt($data, 'uploadedBytes'),
            sessionExpiresAt: isset($data['sessionExpiresAt']) ? self::requireTimestamp($data, 'sessionExpiresAt') : null,
            failureReason: self::optionalString($data, 'failureReason'),
            file: $file === null ? null : self::uploadedFile($file),
        );
    }

    /**
     * @param list<MultipartUploadPart> $parts
     */
    public function completeMultipartUpload(string $fileId, array $parts): UploadedFile
    {
        $fileId = $this->requireFileId($fileId);

        if ($parts === []) {
            throw new \InvalidArgumentException('parts must not be empty.');
        }

        $payload = [];
        foreach ($parts as $part) {
            if (!$part instanceof MultipartUploadPart) {
                throw new \InvalidArgumentException('parts must be a list of MultipartUploadPart.');
            }
            $payload[] = ['partNumber' => $part->partNumber, 'etag' => $part->etag];
        }

        return self::uploadedFile($this->post('/v1/uploads/multipart/complete', [
            'fileId' => $fileId,
            'parts' => $payload,
        ]));
    }

    /**
     * Discard a multipart upload and the parts storage holds for it. The only
     * call that does; a failed transfer never aborts on its own.
     */
    public function abortMultipartUpload(string $fileId): UploadedFile
    {
        return self::uploadedFile(
            $this->post('/v1/uploads/multipart/abort', ['fileId' => $this->requireFileId($fileId)])
        );
    }

    /**
     * The newest files: 100 unless `$limit` (1 to 500) says otherwise.
     *
     * @return list<UploadedFile>
     */
    public function listFiles(?int $limit = null): array
    {
        $query = '';
        if ($limit !== null) {
            if ($limit < 1 || $limit > self::MAX_LIST_LIMIT) {
                throw new \InvalidArgumentException('limit must be between 1 and ' . self::MAX_LIST_LIMIT . '.');
            }

            $query = '?' . http_build_query(['limit' => $limit]);
        }

        $files = [];
        foreach (self::requireList($this->get('/v1/files' . $query), 'files') as $item) {
            if (!is_array($item)) {
                throw new DilnakaApiException('Dilnaka API response field "files" must hold objects.');
            }
            $files[] = self::uploadedFile($item);
        }

        return $files;
    }

    public function getFile(string $fileId): UploadedFile
    {
        return self::uploadedFile($this->get('/v1/files/' . rawurlencode($this->requireFileId($fileId))));
    }

    public function getFileAccessUrl(string $fileId, ?int $expiresIn = null): FileAccessUrl
    {
        $fileId = $this->requireFileId($fileId);

        $query = '';
        if ($expiresIn !== null) {
            if ($expiresIn <= 0) {
                throw new \InvalidArgumentException('expiresIn must be greater than 0.');
            }

            $query = '?' . http_build_query(['expiresIn' => $expiresIn]);
        }

        $data = $this->get('/v1/files/' . rawurlencode($fileId) . "/access-url{$query}");

        return new FileAccessUrl(
            fileId: self::requireString($data, 'fileId'),
            url: self::requireString($data, 'url'),
            expiresIn: self::optionalInt($data, 'expiresIn'),
            isTemporary: self::requireBool($data, 'isTemporary'),
        );
    }

    public function deleteFile(string $fileId): DeletedFile
    {
        $data = $this->delete('/v1/files/' . rawurlencode($this->requireFileId($fileId)));

        return new DeletedFile(
            deleted: self::requireBool($data, 'deleted'),
            fileId: self::requireString($data, 'fileId'),
            file: self::uploadedFile(self::requireArray($data, 'file')),
        );
    }

    /**
     * Wait `$seconds` before a retry. The one place the client sleeps, so
     * tests replace it to run retry paths without real delays.
     */
    protected function pause(float $seconds): void
    {
        if ($seconds > 0) {
            usleep((int) round($seconds * 1_000_000));
        }
    }

    /**
     * @param array<string, mixed>|null $metadata
     * @param array{uploadTimeout: int, onProgress: ?callable, shouldCancel: ?callable} $run
     */
    private function singleUpload(
        string $path,
        string $filename,
        string $contentType,
        int $size,
        string $folder,
        ?array $metadata,
        array $run,
    ): UploadedFile {
        $presigned = $this->createPresignedUpload($filename, $contentType, $size, $folder, $metadata);
        $this->throwIfCancelled($run, $presigned->fileId);

        $headers = $presigned->headers;
        $headers['Content-Type'] ??= $contentType;

        // A stream over the file: Guzzle sends it from disk with a known
        // Content-Length instead of holding the whole file in memory.
        try {
            $body = Utils::streamFor(Utils::tryFopen($path, 'rb'));
        } catch (\RuntimeException) {
            throw new FileNotFoundException("Unable to open file: {$path}");
        }

        try {
            $response = $this->httpClient->request(strtoupper($presigned->method), $presigned->uploadUrl, [
                'headers' => $headers,
                'body' => $body,
                'http_errors' => false,
                'timeout' => $run['uploadTimeout'],
            ]);
        } catch (GuzzleException $exception) {
            throw new DilnakaHttpException("Upload PUT failed: {$exception->getMessage()}", 0, $exception);
        } finally {
            $body->close();
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new DilnakaApiException(
                "Upload PUT failed with status {$status}.",
                $status,
                (string) $response->getBody(),
            );
        }

        if ($run['onProgress'] !== null) {
            ($run['onProgress'])(new UploadProgress($presigned->fileId, $size, $size, null));
        }

        return $this->completeUpload($presigned->fileId);
    }

    /**
     * Send `$partNumbers` of a multipart upload, then complete it with those
     * parts' ETags plus `$etags` already in storage.
     *
     * URLs are presigned in windows of twice the concurrency, shortly before
     * use. A part is read from disk only when a transfer slot is free, so at
     * most `uploadConcurrency` part buffers are held. When a part fails, no new
     * part starts; once the parts in flight land, the failed ones are retried
     * one at a time, and the window then carries on.
     *
     * @param list<int> $partNumbers
     * @param array<int, string> $etags
     * @param array{uploadTimeout: int, onProgress: ?callable, shouldCancel: ?callable} $run
     */
    private function transferParts(
        string $path,
        string $fileId,
        int $size,
        int $partSize,
        int $partCount,
        array $partNumbers,
        array $etags,
        int $uploadedBytes,
        array $run,
    ): UploadedFile {
        if ($partSize < 1 || $partCount < 1 || ($partCount - 1) * $partSize >= $size || $partCount * $partSize < $size) {
            throw new DilnakaApiException(
                "Dilnaka returned a multipart layout ({$partCount} parts of {$partSize} bytes) that does not fit {$size} bytes."
            );
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new FileNotFoundException("Unable to open file: {$path}");
        }

        $concurrency = $this->config->uploadConcurrency;
        $window = min($concurrency * 2, self::MAX_PARTS_PER_PRESIGN);
        $partLength = static fn (int $partNumber): int => min($partSize, $size - ($partNumber - 1) * $partSize);
        $landed = function (int $partNumber, string $etag) use (&$etags, &$uploadedBytes, $fileId, $size, $partLength, $run): void {
            $etags[$partNumber] = $etag;
            $uploadedBytes += $partLength($partNumber);
            if ($run['onProgress'] !== null) {
                ($run['onProgress'])(new UploadProgress($fileId, $uploadedBytes, $size, $partNumber));
            }
        };

        try {
            foreach (array_chunk($partNumbers, $window) as $windowParts) {
                $this->throwIfCancelled($run, $fileId);
                $urls = $this->presignForTransfer($fileId, $windowParts);
                $pending = $windowParts;

                while ($pending !== []) {
                    /** @var array<int, array{kind: string, error: DilnakaException, retryAfter: string}> $failures */
                    $failures = [];
                    $stop = false;
                    $cancelled = false;
                    $abort = null;

                    $requests = function () use ($pending, $urls, $handle, $fileId, $partSize, $partLength, $run, &$stop, &$cancelled, &$abort): \Generator {
                        foreach ($pending as $partNumber) {
                            if ($stop) {
                                return;
                            }

                            try {
                                if ($this->isCancelled($run)) {
                                    $cancelled = true;

                                    return;
                                }

                                $chunk = $this->readPart($handle, $fileId, $partNumber, $partSize, $partLength($partNumber));
                            } catch (\Throwable $exception) {
                                $abort = $exception;

                                return;
                            }

                            yield $partNumber => $this->httpClient->requestAsync('PUT', $urls[$partNumber], [
                                'body' => $chunk,
                                'http_errors' => false,
                                'timeout' => $run['uploadTimeout'],
                            ]);
                        }
                    };

                    (new EachPromise($requests(), [
                        'concurrency' => $concurrency,
                        // A throwing callback would leave EachPromise pending, so
                        // errors (an onProgress exception included) are kept and
                        // rethrown once the parts in flight have landed.
                        'fulfilled' => function (ResponseInterface $response, int $partNumber) use ($landed, &$failures, &$stop, &$abort): void {
                            $outcome = self::partOutcome($response, $partNumber);
                            if (!is_string($outcome)) {
                                $failures[$partNumber] = $outcome;
                                $stop = true;

                                return;
                            }

                            try {
                                $landed($partNumber, $outcome);
                            } catch (\Throwable $exception) {
                                $abort ??= $exception;
                                $stop = true;
                            }
                        },
                        'rejected' => function (mixed $reason, int $partNumber) use (&$failures, &$stop): void {
                            $failures[$partNumber] = self::transportFailure($reason, $partNumber);
                            $stop = true;
                        },
                    ]))->promise()->wait();

                    if ($abort !== null) {
                        throw $abort;
                    }

                    if ($cancelled) {
                        throw new UploadCancelledException($fileId);
                    }

                    ksort($failures);
                    foreach ($failures as $failure) {
                        if ($failure['kind'] === 'fatal') {
                            throw new UploadInterruptedException($fileId, $failure['error']);
                        }
                    }

                    foreach ($failures as $partNumber => $failure) {
                        $landed($partNumber, $this->retryPart(
                            $handle,
                            $fileId,
                            $partNumber,
                            $partSize,
                            $partLength($partNumber),
                            $urls[$partNumber],
                            $failure,
                            $run,
                        ));
                    }

                    $pending = array_values(array_filter(
                        $pending,
                        static fn (int $partNumber): bool => !isset($etags[$partNumber]),
                    ));
                }
            }
        } finally {
            fclose($handle);
        }

        ksort($etags);
        $parts = [];
        foreach ($etags as $partNumber => $etag) {
            $parts[] = new MultipartUploadPart($partNumber, $etag);
        }

        try {
            return $this->completeMultipartUpload($fileId, $parts);
        } catch (DilnakaApiException | DilnakaHttpException $exception) {
            throw new UploadInterruptedException($fileId, $exception);
        }
    }

    /**
     * Retry one failed part up to `partRetries` times: after a network error,
     * 408, 429 or 5xx it waits 1, 2, 4 ... s (Retry-After honoured, 30 s cap);
     * after a 403 it presigns a fresh URL. Any other 4xx stops at once.
     *
     * @param resource $handle
     * @param array{kind: string, error: DilnakaException, retryAfter: string} $failure
     * @param array{uploadTimeout: int, onProgress: ?callable, shouldCancel: ?callable} $run
     */
    private function retryPart(
        $handle,
        string $fileId,
        int $partNumber,
        int $partSize,
        int $length,
        string $uploadUrl,
        array $failure,
        array $run,
    ): string {
        for ($retry = 1; $retry <= $this->config->partRetries; $retry++) {
            $this->throwIfCancelled($run, $fileId);

            if ($failure['kind'] === 'represign') {
                $uploadUrl = $this->presignForTransfer($fileId, [$partNumber])[$partNumber];
            } else {
                $this->pause(self::partRetryDelay($retry, $failure['retryAfter']));
                $this->throwIfCancelled($run, $fileId);
            }

            $chunk = $this->readPart($handle, $fileId, $partNumber, $partSize, $length);

            try {
                $outcome = self::partOutcome($this->httpClient->request('PUT', $uploadUrl, [
                    'body' => $chunk,
                    'http_errors' => false,
                    'timeout' => $run['uploadTimeout'],
                ]), $partNumber);
            } catch (GuzzleException $exception) {
                $outcome = self::transportFailure($exception, $partNumber);
            }

            if (is_string($outcome)) {
                return $outcome;
            }

            if ($outcome['kind'] === 'fatal') {
                throw new UploadInterruptedException($fileId, $outcome['error']);
            }

            $failure = $outcome;
        }

        throw new UploadInterruptedException($fileId, $failure['error']);
    }

    /**
     * Presign URLs for parts about to be sent. A failure here leaves the
     * upload resumable, so it surfaces as UploadInterruptedException.
     *
     * @param list<int> $partNumbers
     * @return array<int, string>
     */
    private function presignForTransfer(string $fileId, array $partNumbers): array
    {
        try {
            $urls = $this->presignMultipartParts($fileId, $partNumbers)->parts;
            foreach ($partNumbers as $partNumber) {
                if (!isset($urls[$partNumber])) {
                    throw new DilnakaApiException("Dilnaka API returned no upload URL for part {$partNumber}.");
                }
            }

            return $urls;
        } catch (DilnakaApiException | DilnakaHttpException $exception) {
            throw new UploadInterruptedException($fileId, $exception);
        }
    }

    /**
     * @param resource $handle
     */
    private function readPart($handle, string $fileId, int $partNumber, int $partSize, int $length): string
    {
        $chunk = stream_get_contents($handle, $length, ($partNumber - 1) * $partSize);

        if (!is_string($chunk) || strlen($chunk) !== $length) {
            throw new UploadFailedException($fileId, "the file changed: part {$partNumber} could not be read in full.");
        }

        return $chunk;
    }

    /**
     * The part's ETag, or how its response failed.
     *
     * @return string|array{kind: string, error: DilnakaException, retryAfter: string}
     */
    private static function partOutcome(ResponseInterface $response, int $partNumber): string|array
    {
        $status = $response->getStatusCode();

        if ($status >= 200 && $status < 300) {
            $etag = trim($response->getHeaderLine('ETag'));
            if ($etag !== '') {
                return $etag;
            }

            return [
                'kind' => 'fatal',
                'error' => new DilnakaApiException("Storage returned no ETag for part {$partNumber}.", $status),
                'retryAfter' => '',
            ];
        }

        $kind = match (true) {
            $status === 403 => 'represign',
            $status === 408, $status === 429, $status >= 500 => 'retry',
            default => 'fatal',
        };

        return [
            'kind' => $kind,
            'error' => new DilnakaApiException(
                "Part {$partNumber} upload failed with status {$status}.",
                $status,
                (string) $response->getBody(),
            ),
            'retryAfter' => $response->getHeaderLine('Retry-After'),
        ];
    }

    /**
     * @return array{kind: string, error: DilnakaException, retryAfter: string}
     */
    private static function transportFailure(mixed $reason, int $partNumber): array
    {
        $message = $reason instanceof \Throwable ? $reason->getMessage() : 'unknown error';

        return [
            'kind' => 'retry',
            'error' => new DilnakaHttpException(
                "Part {$partNumber} upload failed: {$message}",
                0,
                $reason instanceof \Throwable ? $reason : null,
            ),
            'retryAfter' => '',
        ];
    }

    /**
     * Seconds before part retry number `$retry` (1-based).
     */
    private static function partRetryDelay(int $retry, string $retryAfter): float
    {
        $honoured = self::retryAfterSeconds($retryAfter);
        if ($honoured !== null) {
            return min($honoured, self::MAX_PART_RETRY_DELAY);
        }

        return min(self::PART_RETRY_BASE_DELAY * (2 ** ($retry - 1)), self::MAX_PART_RETRY_DELAY);
    }

    /**
     * @param array<string, mixed> $options
     * @return array{uploadTimeout: int, onProgress: ?callable, shouldCancel: ?callable}
     */
    private function runOptions(array $options): array
    {
        $unknown = array_diff(array_keys($options), self::UPLOAD_OPTIONS);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unknown upload option: ' . implode(', ', $unknown) . '.');
        }

        foreach (['onProgress', 'onSessionStarted', 'shouldCancel'] as $name) {
            if (isset($options[$name]) && !is_callable($options[$name])) {
                throw new \InvalidArgumentException("{$name} must be callable.");
            }
        }

        $uploadTimeout = $options['uploadTimeout'] ?? $this->config->uploadTimeout;
        if (!is_int($uploadTimeout) || $uploadTimeout <= 0) {
            throw new \InvalidArgumentException('uploadTimeout must be an integer greater than 0.');
        }

        return [
            'uploadTimeout' => $uploadTimeout,
            'onProgress' => $options['onProgress'] ?? null,
            'shouldCancel' => $options['shouldCancel'] ?? null,
        ];
    }

    /**
     * @param array{shouldCancel: ?callable} $run
     */
    private function isCancelled(array $run): bool
    {
        return $run['shouldCancel'] !== null && ($run['shouldCancel'])() === true;
    }

    /**
     * @param array{shouldCancel: ?callable} $run
     */
    private function throwIfCancelled(array $run, ?string $fileId): void
    {
        if ($this->isCancelled($run)) {
            throw new UploadCancelledException($fileId);
        }
    }

    private function localFileSize(string $path): int
    {
        if (!is_file($path)) {
            throw new FileNotFoundException(
                file_exists($path) ? "Path is not a file: {$path}" : "File not found: {$path}"
            );
        }

        $size = filesize($path);
        if ($size === false) {
            throw new FileNotFoundException("Unable to read file size: {$path}");
        }

        return $size;
    }

    private function requireFileId(string $fileId): string
    {
        $fileId = trim($fileId);
        if ($fileId === '') {
            throw new \InvalidArgumentException('fileId is required.');
        }

        return $fileId;
    }

    /**
     * @param array<string, mixed>|null $metadata
     * @return array<string, mixed>
     */
    private function uploadPayload(string $filename, string $contentType, int $size, string $folder, ?array $metadata): array
    {
        $payload = [
            'filename' => $filename,
            'contentType' => $contentType,
            'size' => $size,
            'folder' => $folder,
        ];

        if ($metadata !== null && $metadata !== []) {
            if (array_is_list($metadata)) {
                throw new \InvalidArgumentException('metadata must be a JSON object (an array with string keys).');
            }
            $payload['metadata'] = $metadata;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function uploadedFile(array $data): UploadedFile
    {
        return new UploadedFile(
            id: self::requireString($data, 'id'),
            key: self::requireString($data, 'key'),
            status: self::requireString($data, 'status'),
            originalName: self::requireString($data, 'originalName'),
            contentType: self::requireString($data, 'contentType'),
            size: self::requireInt($data, 'size'),
            publicUrl: self::optionalString($data, 'publicUrl'),
            etag: self::optionalString($data, 'etag'),
            metadata: self::requireArray($data, 'metadata'),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function requireField(array $data, string $field): mixed
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            throw new DilnakaApiException("Dilnaka API response missing field \"{$field}\".");
        }

        return $data[$field];
    }

    private static function wrongType(string $field, string $type): DilnakaApiException
    {
        return new DilnakaApiException("Dilnaka API response field \"{$field}\" must be {$type}.");
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function requireString(array $data, string $field): string
    {
        $value = self::requireField($data, $field);

        return is_string($value) ? $value : throw self::wrongType($field, 'a string');
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function requireInt(array $data, string $field): int
    {
        $value = self::requireField($data, $field);

        return is_int($value) ? $value : throw self::wrongType($field, 'an integer');
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function requireBool(array $data, string $field): bool
    {
        $value = self::requireField($data, $field);

        return is_bool($value) ? $value : throw self::wrongType($field, 'a boolean');
    }

    /**
     * @param array<string, mixed> $data
     * @return array<mixed>
     */
    private static function requireArray(array $data, string $field): array
    {
        $value = self::requireField($data, $field);

        return is_array($value) ? $value : throw self::wrongType($field, 'an object');
    }

    /**
     * @param array<string, mixed> $data
     * @return list<mixed>
     */
    private static function requireList(array $data, string $field): array
    {
        $value = self::requireField($data, $field);

        return is_array($value) && array_is_list($value) ? $value : throw self::wrongType($field, 'an array');
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function requireTimestamp(array $data, string $field): \DateTimeImmutable
    {
        $value = self::requireString($data, $field);

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            throw self::wrongType($field, 'an RFC 3339 timestamp');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function optionalString(array $data, string $field): ?string
    {
        return isset($data[$field]) ? self::requireString($data, $field) : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function optionalInt(array $data, string $field): ?int
    {
        return isset($data[$field]) ? self::requireInt($data, $field) : null;
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        return [
            'Authorization' => "Bearer {$this->config->apiKey}",
            'Content-Type' => 'application/json',
            'User-Agent' => 'dilnaka-php/' . self::VERSION,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $path): array
    {
        return $this->send('GET', $this->config->baseUrl . $path);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function post(string $path, array $payload): array
    {
        return $this->send('POST', $this->config->baseUrl . $path, ['json' => $payload]);
    }

    /**
     * @return array<string, mixed>
     */
    private function delete(string $path): array
    {
        return $this->send('DELETE', $this->config->baseUrl . $path);
    }

    /**
     * Send a JSON API call. A 429 or 502/503/504 answer is retried up to
     * `maxRetries` times, waiting for the server's Retry-After when it sends
     * one and backing off 0.5 s, 1 s, 2 s ... otherwise.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function send(string $method, string $url, array $options = []): array
    {
        for ($retry = 0; ; $retry++) {
            try {
                $response = $this->httpClient->request($method, $url, array_replace_recursive([
                    'headers' => $this->headers(),
                    'http_errors' => false,
                    'timeout' => $this->config->timeout,
                ], $options));
            } catch (GuzzleException $exception) {
                throw new DilnakaHttpException(
                    "{$method} {$url} failed: {$exception->getMessage()}",
                    0,
                    $exception,
                );
            }

            if (
                $retry < $this->config->maxRetries
                && in_array($response->getStatusCode(), self::RETRYABLE_STATUSES, true)
            ) {
                $wait = self::retryAfterSeconds($response->getHeaderLine('Retry-After')) ?? 0.5 * (2 ** $retry);
                $this->pause(min($wait, self::MAX_RETRY_DELAY));

                continue;
            }

            return $this->parseResponse($response);
        }
    }

    /**
     * Seconds a Retry-After header asks for (delta-seconds or an HTTP date).
     */
    private static function retryAfterSeconds(string $retryAfter): ?float
    {
        $value = trim($retryAfter);
        if ($value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return max((float) $value, 0.0);
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : max((float) ($timestamp - time()), 0.0);
    }

    /**
     * @return array<string, mixed>
     */
    private function parseResponse(ResponseInterface $response): array
    {
        $statusCode = $response->getStatusCode();
        $text = (string) $response->getBody();

        if ($statusCode >= 400) {
            $message = $text !== '' ? $text : "Dilnaka API answered {$statusCode}.";
            $body = json_decode($text, true);

            if (is_array($body)) {
                foreach (['message', 'error'] as $field) {
                    if (isset($body[$field]) && is_string($body[$field]) && $body[$field] !== '') {
                        $message = $body[$field];
                        break;
                    }
                }
            }

            throw new DilnakaApiException($message, $statusCode, $text);
        }

        $data = json_decode($text, true);

        if (!is_array($data)) {
            throw new DilnakaApiException('Dilnaka API returned non-JSON response.', $statusCode, $text);
        }

        return $data;
    }
}
