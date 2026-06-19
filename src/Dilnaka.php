<?php

declare(strict_types=1);

namespace Dilnaka;

use Dilnaka\Exception\DilnakaApiException;
use Dilnaka\Value\FileAccessUrl;
use Dilnaka\Value\PresignedUpload;
use Dilnaka\Value\UploadedFile;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\MimeType;
use Psr\Http\Message\ResponseInterface;

final class Dilnaka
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
     * Upload a local file through the Dilnaka presigned URL flow.
     *
     * @param array{folder?: string, contentType?: string, metadata?: array<string, mixed>} $options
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

        $presigned = $this->createPresignedUpload(
            filename: $filename,
            contentType: $contentType,
            size: filesize($filePath) ?: 0,
            folder: $options['folder'] ?? 'uploads',
            metadata: $options['metadata'] ?? null,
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
                'timeout' => $this->config->timeout,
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
