# Dilnaka PHP SDK

PHP SDK for Dilnaka Storage (`https://dilnaka.storage.tsnc.tech`), version 0.1.0.

The SDK never receives storage credentials. It asks Dilnaka for presigned URLs,
sends the bytes straight to storage, and tells Dilnaka when the upload is done.
Files smaller than `multipartThreshold` (16 MiB by default) go up in one
presigned `PUT` streamed from disk. Larger files use a resumable multipart
upload: parts are sent `uploadConcurrency` at a time, a failing part is retried,
and an interrupted upload can be continued later with `resumeUpload()`.

## Install

```bash
composer require dilnaka/dilnaka
```

Requires PHP 8.1+ and Guzzle 7.

## Configure

```php
use Dilnaka\Dilnaka;

$client = new Dilnaka();                                     // from the environment
$client = new Dilnaka(['apiKey' => 'dlk_dev_your_api_key']); // or explicitly
```

Each setting is resolved in this order: explicit constructor option, process
environment, `.env` (in the working directory, or the file named by the
`envFile` option), built-in default.

| Option | Environment | Default | Bounds | Meaning |
|---|---|---|---|---|
| `apiKey` | `DILNAKA_API_KEY` | none | starts `dlk_dev_` or `dlk_live_` | API key |
| `timeout` | `DILNAKA_TIMEOUT` | `60` | > 0 | seconds for each JSON API call |
| `uploadTimeout` | `DILNAKA_UPLOAD_TIMEOUT` | `300` | > 0 | seconds for the single `PUT` or each part `PUT` |
| `multipartThreshold` | `DILNAKA_MULTIPART_THRESHOLD` | `16777216` (16 MiB) | > 0 | files at or above this many bytes use multipart |
| `uploadConcurrency` | `DILNAKA_UPLOAD_CONCURRENCY` | `4` | 1 to 16 | parts in flight at once; each holds one part in memory |
| `maxRetries` | `DILNAKA_MAX_RETRIES` | `3` | 0 to 10 | retries of a JSON call answered `429`, `502`, `503` or `504` |
| `partRetries` | `DILNAKA_PART_RETRIES` | `5` | 0 to 10 | retries of a part `PUT` (see below) |

```env
DILNAKA_API_KEY=dlk_dev_your_api_key_here
DILNAKA_TIMEOUT=60
DILNAKA_UPLOAD_TIMEOUT=300
DILNAKA_MULTIPART_THRESHOLD=16777216
DILNAKA_UPLOAD_CONCURRENCY=4
DILNAKA_MAX_RETRIES=3
DILNAKA_PART_RETRIES=5
```

JSON calls retry `429` (honouring `Retry-After`) and `502`/`503`/`504`; nothing
else. A part `PUT` is retried up to `partRetries` times after a network error,
`408`, `429` or `5xx`, waiting 1, 2, 4, 8, 16 ... seconds (at most 30,
`Retry-After` honoured). A `403` (an expired URL) presigns that part again and
retries. Any other `4xx` fails the part at once.

## Upload a file

```php
$uploaded = $client->upload('./avatar.png', [
    'folder' => 'avatars',                // default "uploads"
    'filename' => 'profile.png',          // stored name; default the path's base name
    'contentType' => 'image/png',         // default guessed from the name
    'metadata' => ['userId' => 42],       // JSON object
]);

echo $uploaded->id . ' ' . $uploaded->key . ' ' . $uploaded->status . PHP_EOL;
```

Upload options:

| Option | Meaning |
|---|---|
| `folder` | default `"uploads"` |
| `filename` | stored name; default the path's base name |
| `contentType` | default guessed from the name, else `application/octet-stream` |
| `metadata` | JSON object (array with string keys) |
| `multipartThreshold` | per-call override |
| `uploadTimeout` | per-call override of the transfer timeout |
| `onProgress` | `callable(UploadProgress): void`, after each part lands, or when the single `PUT` lands |
| `onSessionStarted` | `callable(MultipartUpload): void`, multipart only, before any part is sent |
| `shouldCancel` | `callable(): bool`, checked before each part and between retries |

## Progress

```php
use Dilnaka\Value\UploadProgress;

$client->upload('./course-bundle.zip', [
    'onProgress' => function (UploadProgress $progress): void {
        $percent = intdiv($progress->uploadedBytes * 100, max($progress->totalBytes, 1));
        echo "{$progress->fileId}: {$percent}% (part {$progress->partNumber})" . PHP_EOL;
    },
]);
```

`partNumber` is `null` for a single `PUT`. On a resumed upload, progress
starts at the bytes storage already holds.

## Resume an interrupted upload

A transfer failure never aborts a multipart upload. When a part keeps failing,
`upload()` throws `UploadInterruptedException`; the parts already sent stay in
storage, and `resumeUpload()` sends only the missing ones. To survive a crash
as well, save the `fileId` as soon as the upload exists:

```php
use Dilnaka\Exception\UploadInterruptedException;
use Dilnaka\Value\MultipartUpload;

try {
    $file = $client->upload('./backup.tar', [
        'onSessionStarted' => function (MultipartUpload $session) use ($store): void {
            $store->save('backup.tar', $session->fileId); // before any part is sent
        },
    ]);
} catch (UploadInterruptedException $exception) {
    // $exception->getFileId() is the same id; getPrevious() is what failed.
}

// Later, or in the next process:
$file = $client->resumeUpload('./backup.tar', $store->load('backup.tar'));
```

`resumeUpload($path, $fileId, $options)` asks Dilnaka which parts it holds:

- the upload already completed: returns its file without sending any bytes;
- the upload failed: throws `UploadFailedException` (`getReason()`);
- the local file's size no longer matches: throws `UploadFailedException`
  ("the file changed");
- otherwise sends the missing parts and completes with the old and new parts.

It takes the same options as `upload()`; `onProgress`, `shouldCancel` and
`uploadTimeout` apply. A multipart upload stays open 24 hours after its last
activity and at most 7 days after it started (`sessionExpiresAt`). Only
`abortMultipartUpload($fileId)` discards an upload.

## Cancel

```php
use Dilnaka\Exception\UploadCancelledException;

try {
    $client->upload('./video.mp4', [
        'shouldCancel' => fn (): bool => file_exists('/tmp/stop-upload'),
    ]);
} catch (UploadCancelledException $exception) {
    $fileId = $exception->getFileId(); // null if the upload did not exist yet
}
```

`shouldCancel` is checked before each part and between retries. A cancelled
multipart upload is not aborted: resume it with `resumeUpload()`, or discard it
with `abortMultipartUpload()`.

## Files

```php
$files = $client->listFiles();       // newest 100; listFiles(500) for up to 500
$file = $client->getFile('file_123');

$access = $client->getFileAccessUrl('file_123', 600); // FileAccessUrl
echo $access->url . ' ' . ($access->isTemporary ? $access->expiresIn : 'public') . PHP_EOL;

$deleted = $client->deleteFile('file_123');           // DeletedFile
echo $deleted->deleted ? "deleted {$deleted->fileId}" : 'kept';
```

## API

High level:

- `upload(string $path, array $options = []): UploadedFile`
- `resumeUpload(string $path, string $fileId, array $options = []): UploadedFile`

One HTTP call each:

- `createPresignedUpload(string $filename, string $contentType, int $size, string $folder = 'uploads', ?array $metadata = null): PresignedUpload`
- `completeUpload(string $fileId): UploadedFile`
- `createMultipartUpload(string $filename, string $contentType, int $size, string $folder = 'uploads', ?array $metadata = null): MultipartUpload`
- `presignMultipartParts(string $fileId, array $partNumbers): PresignedParts` (at most 500 parts)
- `getMultipartUploadStatus(string $fileId): UploadStatus`
- `completeMultipartUpload(string $fileId, array $parts): UploadedFile` (a list of `MultipartUploadPart`)
- `abortMultipartUpload(string $fileId): UploadedFile`
- `listFiles(?int $limit = null): array` (a list of `UploadedFile`)
- `getFile(string $fileId): UploadedFile`
- `getFileAccessUrl(string $fileId, ?int $expiresIn = null): FileAccessUrl`
- `deleteFile(string $fileId): DeletedFile`

Values (`Dilnaka\Value`, read-only):

| Class | Fields |
|---|---|
| `PresignedUpload` | `fileId`, `key`, `uploadUrl`, `expiresIn`, `method`, `headers` |
| `MultipartUpload` | `fileId`, `key`, `uploadId`, `partSize`, `partCount`, `sessionExpiresAt` |
| `PresignedParts` | `fileId`, `parts` (part number => URL), `expiresIn`, `sessionExpiresAt` |
| `UploadedPart` | `partNumber`, `etag`, `size` |
| `MultipartUploadPart` | `partNumber`, `etag` |
| `UploadStatus` | `fileId`, `status` (`pending`, `uploaded`, `failed`), `size`, `partSize`, `partCount`, `uploadedParts`, `missingParts`, `uploadedBytes`, `sessionExpiresAt` (nullable), `failureReason` (nullable), `file` (nullable) |
| `UploadedFile` | `id`, `key`, `status`, `originalName`, `contentType`, `size`, `publicUrl`, `etag`, `metadata` |
| `FileAccessUrl` | `fileId`, `url`, `expiresIn` (nullable), `isTemporary` |
| `DeletedFile` | `deleted`, `fileId`, `file` |
| `UploadProgress` | `fileId`, `uploadedBytes`, `totalBytes`, `partNumber` (nullable) |

`sessionExpiresAt` is a `DateTimeImmutable`.

## Errors

Every exception extends `Dilnaka\Exception\DilnakaException`:

| Exception | When |
|---|---|
| `DilnakaConfigException` | missing or invalid setting |
| `DilnakaApiException` | Dilnaka or storage answered with an error, or a response lacks a required field; `getStatusCode()`, `getResponseBody()` |
| `DilnakaHttpException` | no HTTP answer (DNS, connection, TLS, timeout); `getPrevious()` is Guzzle's exception |
| `FileNotFoundException` | the local path is missing, not a file, or unreadable |
| `UploadInterruptedException` | a multipart transfer stopped; `getFileId()` for `resumeUpload()`, `getPrevious()` is the cause |
| `UploadCancelledException` | `shouldCancel` returned true; `getFileId()` (nullable) |
| `UploadFailedException` | the upload cannot be resumed; `getFileId()`, `getReason()` |

## Security model

The SDK never receives storage credentials, only short-lived presigned URLs.
Dilnaka validates the API key, its scopes, the file, and the completed upload.
