<?php

declare(strict_types=1);

namespace Dilnaka;

use Dilnaka\Exception\DilnakaApiException;
use Dilnaka\Value\FileAccessUrl;
use Dilnaka\Value\MultipartUpload;
use Dilnaka\Value\PresignedUpload;
use Dilnaka\Value\UploadedFile;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\MimeType;
use Psr\Http\Message\ResponseInterface;

/**
 * Dilnaka upload client.
 *
 * Not final so tests and advanced integrations can extend transfer behavior
 * (e.g. retry backoff) via a subclass.
 */
class Dilnaka
{
    public readonly Config $config;

    private readonly ClientInterface $httpClient;
    /**
     * @param array{
     *   apiKey?: string,
     *   timeout?: int,
     *   envFile?: string,
     *   httpClient?: ClientInterface
     * } $options
     */
    public function __construct(array $options = [])
    {
        $this->config = Config::load($options);
        $this->httpClient = $options['httpClient'] ?? new Client([
            'http_errors' => false,
            'timeout' => $this->config->timeout,
        ]);
    }

    /**
     * Upload a local file to Dilnaka.
     *
     * Small files use a single presigned PUT. Files at or above the multipart
     * threshold (100 MB by default) automatically use the resumable multipart
     * flow so large uploads stream in chunks and retry a failed part instead of
     * discarding the whole transfer.
     *
     * @param array{folder?: string, contentType?: string, metadata?: array<string, mixed>, multipartThreshold?: int, uploadTimeout?: int} $options
     */
    public function upload(string $filePath, array $options = []): UploadedFile
    {
        if (!file_exists($filePath)) {
            throw new \InvalidArgumentException("File not found: {$filePath}");
        }

        if (!is_file($filePath)) {
            throw new \InvalidArgumentException("Path is not a file: {$filePath}");
        }

        $filename = basename($filePath);
        $contentType = $options['contentType']
            ?? MimeType::fromFilename($filename)
            ?? 'application/octet-stream';

        $size = filesize($filePath) ?: 0;
        $folder = $options['folder'] ?? 'uploads';
        $metadata = $options['metadata'] ?? null;
        $threshold = $options['multipartThreshold'] ?? $this->config->multipartThreshold;

        if ($size >= $threshold) {
            return $this->multipartUpload(
                filePath: $filePath,
                filename: $filename,
                size: $size,
                contentType: $contentType,
                folder: $folder,
                metadata: $metadata,
                partTimeout: $options['uploadTimeout'] ?? $this->config->uploadTimeout,
            );
        }

        $presigned = $this->createPresignedUpload(
            filename: $filename,
            contentType: $contentType,
            size: $size,
            folder: $folder,
            metadata: $metadata,
        );

        $uploadHeaders = $presigned->headers;
        $uploadHeaders['Content-Type'] ??= $contentType;

        $body = file_get_contents($filePath);
        if ($body === false) {
            throw new \RuntimeException("Unable to open file: {$filePath}");
        }

        try {
            $uploadResponse = $this->httpClient->request(strtoupper($presigned->method), $presigned->uploadUrl, [
                'headers' => $uploadHeaders,
                'body' => $body,
                'http_errors' => false,
                'timeout' => $options['uploadTimeout'] ?? $this->config->timeout,
            ]);
        } catch (GuzzleException $exception) {
            throw new DilnakaApiException($exception->getMessage(), $exception->getCode() ?: null);
        }

        if (!in_array($uploadResponse->getStatusCode(), [200, 201, 204], true)) {
            throw new DilnakaApiException(
                "S3 upload failed with status {$uploadResponse->getStatusCode()}.",
                $uploadResponse->getStatusCode(),
                (string) $uploadResponse->getBody(),
            );
        }

        return $this->completeUpload($presigned->fileId);
    }

    /**
     * Stream a large file to S3 with a resumable multipart upload.
     *
     * @param array<string, mixed>|null $metadata
     */
    private function multipartUpload(
        string $filePath,
        string $filename,
        int $size,
        string $contentType,
        string $folder,
        ?array $metadata,
        int $partTimeout,
    ): UploadedFile {
        $created = $this->createMultipartUpload(
            filename: $filename,
            contentType: $contentType,
            size: $size,
            folder: $folder,
            metadata: $metadata,
        );

        if ($created->partCount < 1 || $created->partSize < 1) {
            throw new DilnakaApiException('Storage returned an invalid multipart layout.');
        }

        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw new \RuntimeException("Unable to open file: {$filePath}");
        }

        try {
            $partNumbers = range(1, $created->partCount);
            $partUrls = $this->presignMultipartParts($created->fileId, $partNumbers);

            /** @var list<array{partNumber: int, etag: string}> $completedParts */
            $completedParts = [];
            foreach ($partNumbers as $partNumber) {
                $chunk = fread($handle, $created->partSize);
                if ($chunk === false || $chunk === '') {
                    break;
                }

                $etag = $this->uploadPartWithRetry(
                    fileId: $created->fileId,
                    partNumber: $partNumber,
                    uploadUrl: $partUrls[$partNumber] ?? null,
                    chunk: $chunk,
                    timeout: $partTimeout,
                );
                $completedParts[] = ['partNumber' => $partNumber, 'etag' => $etag];
            }

            if ($completedParts === []) {
                throw new DilnakaApiException('Refusing to complete an empty multipart upload.');
            }

            return $this->completeMultipartUpload($created->fileId, $completedParts);
        } catch (\Throwable $exception) {
            // Best-effort cleanup so a failed transfer does not leave a dangling
            // multipart upload accruing storage.
            try {
                $this->abortMultipartUpload($created->fileId);
            } catch (\Throwable) {
                // ignore abort failures; surface the original error
            }

            throw $exception;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Upload a single part, re-presigning and retrying on failure or expiry.
     */
    private function uploadPartWithRetry(
        string $fileId,
        int $partNumber,
        ?string $uploadUrl,
        string $chunk,
        int $timeout,
        int $maxAttempts = 3,
    ): string {
        $lastError = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            if ($uploadUrl === null || $uploadUrl === '') {
                $represigned = $this->presignMultipartParts($fileId, [$partNumber]);
                $uploadUrl = $represigned[$partNumber] ?? null;
                if ($uploadUrl === null || $uploadUrl === '') {
                    throw new DilnakaApiException("Could not obtain an upload URL for part {$partNumber}.");
                }
            }

            $response = null;
            try {
                $response = $this->httpClient->request('PUT', $uploadUrl, [
                    'body' => $chunk,
                    'http_errors' => false,
                    'timeout' => $timeout,
                ]);
            } catch (GuzzleException $exception) {
                $lastError = new DilnakaApiException($exception->getMessage(), $exception->getCode() ?: null);
                $uploadUrl = null;
            }

            if ($response !== null) {
                if (in_array($response->getStatusCode(), [200, 201, 204], true)) {
                    $etag = $response->getHeaderLine('ETag');
                    if ($etag === '') {
                        $etag = $response->getHeaderLine('Etag');
                    }
                    if ($etag !== '') {
                        return trim($etag);
                    }
                    $lastError = new DilnakaApiException(
                        "Storage did not return an ETag for part {$partNumber}.",
                        $response->getStatusCode(),
                    );
                } else {
                    $lastError = new DilnakaApiException(
                        "Part {$partNumber} upload failed with status {$response->getStatusCode()}.",
                        $response->getStatusCode(),
                        (string) $response->getBody(),
                    );
                    // A 403 is most often an expired presigned URL; re-presign.
                    $uploadUrl = null;
                }
            }

            if ($attempt < $maxAttempts) {
                $this->sleepBetweenRetries($attempt);
            }
        }

        throw $lastError ?? new DilnakaApiException("Part {$partNumber} upload failed.");
    }

    /**
     * Backoff between part retries. Overridable so tests can skip real delays.
     */
    protected function sleepBetweenRetries(int $attempt): void
    {
        usleep(min(2 ** ($attempt - 1), 5) * 1_000_000);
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
        $payload = [
            'filename' => $filename,
            'contentType' => $contentType,
            'size' => $size,
            'folder' => $folder,
        ];

        if ($metadata !== null && $metadata !== []) {
            $payload['metadata'] = $metadata;
        }

        $data = $this->post('/v1/uploads/presign', $payload);

        return new PresignedUpload(
            fileId: $this->requireStringField($data, 'file id', 'fileId'),
            fileKey: $this->optionalString($data['fileKey'] ?? null) ?? $this->optionalString($data['key'] ?? null) ?? '',
            uploadUrl: $this->requireStringField($data, 'upload url', 'uploadUrl'),
            expiresIn: (int) ($data['expiresIn'] ?? 300),
            method: $this->optionalString($data['method'] ?? null) ?? 'PUT',
            headers: $this->normalizeHeaders($data['headers'] ?? null, $contentType),
        );
    }

    public function completeUpload(string $fileId): UploadedFile
    {
        return $this->uploadedFileFromResponse($this->post('/v1/uploads/complete', ['fileId' => $fileId]));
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
        $payload = [
            'filename' => $filename,
            'contentType' => $contentType,
            'size' => $size,
            'folder' => $folder,
        ];

        if ($metadata !== null && $metadata !== []) {
            $payload['metadata'] = $metadata;
        }

        $data = $this->post('/v1/uploads/multipart/create', $payload);

        return new MultipartUpload(
            fileId: $this->requireStringField($data, 'file id', 'fileId', 'id'),
            key: $this->optionalString($data['fileKey'] ?? null) ?? $this->optionalString($data['key'] ?? null) ?? '',
            bucket: $this->optionalString($data['bucket'] ?? null) ?? '',
            uploadId: $this->requireStringField($data, 'upload id', 'uploadId'),
            partSize: (int) ($data['partSize'] ?? 0),
            partCount: (int) ($data['partCount'] ?? 0),
            expiresIn: (int) ($data['expiresIn'] ?? 900),
        );
    }

    /**
     * @param list<int> $partNumbers
     * @return array<int, string> map of part number to presigned PUT URL
     */
    public function presignMultipartParts(string $fileId, array $partNumbers): array
    {
        $normalizedFileId = trim($fileId);
        if ($normalizedFileId === '') {
            throw new \InvalidArgumentException('fileId is required.');
        }

        if ($partNumbers === []) {
            throw new \InvalidArgumentException('partNumbers must not be empty.');
        }

        $data = $this->post('/v1/uploads/multipart/parts', [
            'fileId' => $normalizedFileId,
            'partNumbers' => array_values($partNumbers),
        ]);

        $parts = $data['parts'] ?? null;
        if (!is_array($parts)) {
            throw new DilnakaApiException('Dilnaka API response missing multipart parts.');
        }

        $resolved = [];
        foreach ($parts as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $partNumber = $entry['partNumber'] ?? null;
            $uploadUrl = $this->optionalString($entry['uploadUrl'] ?? null)
                ?? $this->optionalString($entry['url'] ?? null);
            if ($partNumber === null || $uploadUrl === null) {
                continue;
            }

            $resolved[(int) $partNumber] = $uploadUrl;
        }

        return $resolved;
    }

    /**
     * @param list<array{partNumber: int, etag: string}> $parts
     */
    public function completeMultipartUpload(string $fileId, array $parts): UploadedFile
    {
        $normalizedFileId = trim($fileId);
        if ($normalizedFileId === '') {
            throw new \InvalidArgumentException('fileId is required.');
        }

        if ($parts === []) {
            throw new \InvalidArgumentException('parts must not be empty.');
        }

        $normalizedParts = array_map(
            static fn (array $part): array => [
                'partNumber' => (int) $part['partNumber'],
                'etag' => trim((string) $part['etag']),
            ],
            $parts,
        );

        $data = $this->post('/v1/uploads/multipart/complete', [
            'fileId' => $normalizedFileId,
            'parts' => $normalizedParts,
        ]);

        return $this->uploadedFileFromResponse($data);
    }

    public function abortMultipartUpload(string $fileId): UploadedFile
    {
        $normalizedFileId = trim($fileId);
        if ($normalizedFileId === '') {
            throw new \InvalidArgumentException('fileId is required.');
        }

        return $this->uploadedFileFromResponse(
            $this->post('/v1/uploads/multipart/abort', ['fileId' => $normalizedFileId])
        );
    }

    /**
     * @return list<UploadedFile>
     */
    public function listFiles(): array
    {
        $data = $this->get('/v1/files');
        $items = array_is_list($data) ? $data : ($data['files'] ?? []);

        if (!is_array($items)) {
            return [];
        }

        return array_map(fn (array $item): UploadedFile => $this->uploadedFileFromResponse($item), $items);
    }

    public function getFile(string $fileId): UploadedFile
    {
        return $this->uploadedFileFromResponse($this->get("/v1/files/{$fileId}"));
    }

    public function getFileAccessUrl(string $fileId, ?int $expiresIn = null): FileAccessUrl
    {
        $normalizedFileId = trim($fileId);
        if ($normalizedFileId === '') {
            throw new \InvalidArgumentException('fileId is required.');
        }

        $query = '';
        if ($expiresIn !== null) {
            if ($expiresIn <= 0) {
                throw new \InvalidArgumentException('expiresIn must be greater than 0.');
            }

            $query = '?' . http_build_query(['expiresIn' => $expiresIn]);
        }

        return $this->fileAccessUrlFromResponse(
            $this->get("/v1/files/{$normalizedFileId}/access-url{$query}")
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteFile(string $fileId): array
    {
        return $this->delete("/v1/files/{$fileId}");
    }

    /**
     * @param array<string, mixed>|null $metadata
     */
    public function create_presigned_upload(
        string $filename,
        string $contentType,
        int $size,
        string $folder = 'uploads',
        ?array $metadata = null,
    ): PresignedUpload {
        return $this->createPresignedUpload($filename, $contentType, $size, $folder, $metadata);
    }

    public function complete_upload(string $fileId): UploadedFile
    {
        return $this->completeUpload($fileId);
    }

    /**
     * @param array<string, mixed>|null $metadata
     */
    public function create_multipart_upload(
        string $filename,
        string $contentType,
        int $size,
        string $folder = 'uploads',
        ?array $metadata = null,
    ): MultipartUpload {
        return $this->createMultipartUpload($filename, $contentType, $size, $folder, $metadata);
    }

    /**
     * @param list<int> $partNumbers
     * @return array<int, string>
     */
    public function presign_multipart_parts(string $fileId, array $partNumbers): array
    {
        return $this->presignMultipartParts($fileId, $partNumbers);
    }

    /**
     * @param list<array{partNumber: int, etag: string}> $parts
     */
    public function complete_multipart_upload(string $fileId, array $parts): UploadedFile
    {
        return $this->completeMultipartUpload($fileId, $parts);
    }

    public function abort_multipart_upload(string $fileId): UploadedFile
    {
        return $this->abortMultipartUpload($fileId);
    }

    /**
     * @return list<UploadedFile>
     */
    public function list_files(): array
    {
        return $this->listFiles();
    }

    public function get_file(string $fileId): UploadedFile
    {
        return $this->getFile($fileId);
    }

    public function get_file_access_url(string $fileId, ?int $expiresIn = null): FileAccessUrl
    {
        return $this->getFileAccessUrl($fileId, $expiresIn);
    }

    /**
     * @return array<string, mixed>
     */
    public function delete_file(string $fileId): array
    {
        return $this->deleteFile($fileId);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function fileAccessUrlFromResponse(array $data): FileAccessUrl
    {
        $expiresIn = array_key_exists('expiresIn', $data) && $data['expiresIn'] !== null
            ? (int) $data['expiresIn']
            : null;

        return new FileAccessUrl(
            fileId: $this->requireStringField($data, 'file id', 'fileId', 'id'),
            url: $this->requireStringField($data, 'file access url', 'url'),
            expiresIn: $expiresIn,
            isTemporary: (bool) ($data['isTemporary'] ?? $expiresIn !== null),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function uploadedFileFromResponse(array $data): UploadedFile
    {
        $metadata = $data['metadata'] ?? null;

        return new UploadedFile(
            id: $this->requireStringField($data, 'file id', 'fileId', 'id'),
            key: $this->requireStringField($data, 'file key', 'key'),
            status: $this->requireStringField($data, 'file status', 'status'),
            originalName: $this->optionalString($data['originalName'] ?? null)
                ?? $this->optionalString($data['original_name'] ?? null)
                ?? '',
            contentType: $this->optionalString($data['contentType'] ?? null)
                ?? $this->optionalString($data['content_type'] ?? null)
                ?? 'application/octet-stream',
            size: (int) ($data['size'] ?? 0),
            publicUrl: $this->optionalString($data['publicUrl'] ?? null)
                ?? $this->optionalString($data['public_url'] ?? null),
            etag: $this->optionalString($data['etag'] ?? null),
            metadata: is_array($metadata) ? $metadata : null,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function requireStringField(array $data, string $fieldName, string ...$keys): string
    {
        foreach ($keys as $key) {
            if (isset($data[$key]) && is_string($data[$key]) && $data[$key] !== '') {
                return $data[$key];
            }
        }

        throw new DilnakaApiException("Dilnaka API response missing {$fieldName}.");
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        return [
            'Authorization' => "Bearer {$this->config->apiKey}",
            'Content-Type' => 'application/json',
            'User-Agent' => 'dilnaka-php/0.0.7',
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
        return $this->send('POST', $this->config->baseUrl . $path, [
            'json' => $payload,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function delete(string $path): array
    {
        return $this->send('DELETE', $this->config->baseUrl . $path);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function send(string $method, string $url, array $options = []): array
    {
        try {
            $response = $this->httpClient->request($method, $url, array_replace_recursive([
                'headers' => $this->headers(),
                'http_errors' => false,
                'timeout' => $this->config->timeout,
            ], $options));
        } catch (GuzzleException $exception) {
            throw new DilnakaApiException($exception->getMessage(), $exception->getCode() ?: null);
        }

        return $this->parseResponse($response);
    }

    /**
     * @return array<string, mixed>
     */
    private function parseResponse(ResponseInterface $response): array
    {
        $statusCode = $response->getStatusCode();
        $text = (string) $response->getBody();

        if ($statusCode >= 400) {
            $message = $text;
            $body = json_decode($text, true);

            if (is_array($body)) {
                $message = $this->optionalString($body['error'] ?? null)
                    ?? $this->optionalString($body['message'] ?? null)
                    ?? $message;
            }

            throw new DilnakaApiException($message, $statusCode, $text);
        }

        if ($text === '') {
            return [];
        }

        $data = json_decode($text, true);

        if (!is_array($data)) {
            throw new DilnakaApiException(
                'Dilnaka API returned non-JSON response.',
                $statusCode,
                $text,
            );
        }

        return $data;
    }

    private function optionalString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * @return array<string, string>
     */
    private function normalizeHeaders(mixed $headers, string $contentType): array
    {
        if (!is_array($headers)) {
            return ['Content-Type' => $contentType];
        }

        $normalized = [];
        foreach ($headers as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $normalized[$key] = $value;
            }
        }

        return $normalized !== [] ? $normalized : ['Content-Type' => $contentType];
    }
}
