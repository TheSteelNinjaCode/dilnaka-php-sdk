# Dilnaka PHP SDK

PHP SDK for uploading files through the Dilnaka Upload API.

The SDK reads configuration from explicit constructor options first, then environment variables. It requests a presigned S3 upload URL from your Dilnaka backend, uploads the file directly to S3, and calls the completion endpoint. The Dilnaka API base URL is fixed internally to `https://dilnaka.storage.tsnc.tech`.

Small files use a single presigned `PUT`. Large files (at or above `multipartThreshold`, 100 MB by default) automatically use a resumable S3 multipart upload that streams the file in chunks and retries a failed part instead of discarding the whole transfer.

## Install

```bash
composer require dilnaka/dilnaka
```

## Configure

You can pass configuration directly to `new Dilnaka(...)`, or set environment variables for your application.

Configuration precedence is:

1. Explicit constructor options such as `new Dilnaka(['apiKey' => '...'])`
2. Existing process environment variables such as `DILNAKA_API_KEY`
3. Values loaded from `.env`
4. Built-in defaults

If you use a `.env` file, create it in your application project:

```env
DILNAKA_API_KEY=dlk_dev_your_api_key_here
DILNAKA_TIMEOUT=60
DILNAKA_MULTIPART_THRESHOLD=104857600
DILNAKA_UPLOAD_TIMEOUT=300
DILNAKA_UPLOAD_CONCURRENCY=4
DILNAKA_MAX_RETRIES=3
```

The SDK always uses `https://dilnaka.storage.tsnc.tech` as its API base URL.

- `DILNAKA_TIMEOUT` (default `60`): timeout in seconds for JSON API calls (presign, complete, list, etc.).
- `DILNAKA_MULTIPART_THRESHOLD` (default `104857600`, i.e. 100 MB): files at or above this size use the multipart flow.
- `DILNAKA_UPLOAD_TIMEOUT` (default `300`): per-request transfer timeout in seconds for the single `PUT` or each multipart part. This is deliberately larger than `DILNAKA_TIMEOUT` so large chunks over slow links do not time out.
- `DILNAKA_UPLOAD_CONCURRENCY` (default `4`, at most `16`): multipart parts uploaded at the same time. Each part in flight holds one part buffer in memory. Also the `uploadConcurrency` constructor option, or `concurrency` per `upload()` call.
- `DILNAKA_MAX_RETRIES` (default `3`): extra attempts for a JSON API call answered `429` (waiting for the server's `Retry-After`) or `502`/`503`/`504` (with backoff). Other errors are never retried. Also the `maxRetries` constructor option.

`listFiles()` returns the newest 100 files; pass a limit from 1 to 500, as in `listFiles(500)`, to ask for a different number.

## Basic upload

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use Dilnaka\Dilnaka;

$client = new Dilnaka();

$uploaded = $client->upload('./test-upload.txt');

echo $uploaded->id . PHP_EOL;
echo $uploaded->key . PHP_EOL;
echo $uploaded->status . PHP_EOL;
```

## Explicit configuration

```php
<?php

use Dilnaka\Dilnaka;

$client = new Dilnaka([
    'apiKey' => 'dlk_dev_your_api_key_here',
]);

$uploaded = $client->upload('./avatar.png', [
    'folder' => 'avatars',
]);

var_dump($uploaded);
```

## Large file uploads

`upload(...)` picks the transfer strategy automatically based on file size, so the
call is identical for small and large files:

```php
<?php

use Dilnaka\Dilnaka;

$client = new Dilnaka();

// Uses multipart automatically when the file is >= the threshold (100 MB default).
$uploaded = $client->upload('./course-bundle.zip');
echo $uploaded->id . PHP_EOL;
echo $uploaded->status . PHP_EOL;
```

You can tune the behavior per call or per client:

```php
// Force multipart for anything over 25 MB and give each part 10 minutes.
$uploaded = $client->upload('./course-bundle.zip', [
    'multipartThreshold' => 25 * 1024 * 1024,
    'uploadTimeout' => 600,
]);
```

The lower-level multipart methods are also available if you need direct control:
`createMultipartUpload(...)`, `presignMultipartParts(...)`,
`completeMultipartUpload(...)`, and `abortMultipartUpload(...)` (plus the
`create_multipart_upload(...)` style aliases). A failed multipart transfer is
aborted automatically so it does not leave a dangling upload on the bucket.

## Request a file access URL

Use `getFileAccessUrl(...)` when you need a URL for downloading or opening a file.

```php
<?php

use Dilnaka\Dilnaka;

$client = new Dilnaka();

$access = $client->getFileAccessUrl('file_123');

echo $access->fileId . PHP_EOL;
echo $access->url . PHP_EOL;
echo $access->expiresIn . PHP_EOL;
echo $access->isTemporary ? 'temporary' : 'permanent';
```

Pass `expiresIn` to request a temporary URL from the backend:

```php
$temporaryAccess = $client->getFileAccessUrl('file_123', 600);

echo $temporaryAccess->url . PHP_EOL;
echo $temporaryAccess->expiresIn . PHP_EOL;   // 600
echo $temporaryAccess->isTemporary ? 'true' : 'false'; // true
```

`expiresIn` must be greater than `0`. If you omit it, the SDK requests the default access URL returned by your backend.

The method returns a `FileAccessUrl` object with:

- `fileId`: Dilnaka file ID
- `url`: Access URL returned by the API
- `expiresIn`: Expiration time in seconds when the backend returns a temporary URL
- `isTemporary`: `true` when the backend marks the URL as temporary, or when an expiration is present

## API

```php
$client = new Dilnaka([
    'apiKey' => 'dlk_dev_your_api_key_here',
    'timeout' => 60,
    'envFile' => __DIR__ . '/.env',
]);
```

Available methods:

- `upload($filePath, $options = [])`
- `createPresignedUpload($filename, $contentType, $size, $folder = 'uploads', $metadata = null)`
- `completeUpload($fileId)`
- `createMultipartUpload($filename, $contentType, $size, $folder = 'uploads', $metadata = null)`
- `presignMultipartParts($fileId, $partNumbers)`
- `completeMultipartUpload($fileId, $parts)`
- `abortMultipartUpload($fileId)`
- `listFiles($limit = null)`
- `getFile($fileId)`
- `getFileAccessUrl($fileId, $expiresIn = null)`
- `deleteFile($fileId)`

Python-style aliases are also available for migration convenience:

- `create_presigned_upload(...)`
- `complete_upload(...)`
- `create_multipart_upload(...)`
- `presign_multipart_parts(...)`
- `complete_multipart_upload(...)`
- `abort_multipart_upload(...)`
- `list_files($limit = null)`
- `get_file(...)`
- `get_file_access_url(...)`
- `delete_file(...)`

## Expected backend endpoints

The SDK expects your Caspian backend to expose:

```txt
POST /v1/uploads/presign
POST /v1/uploads/complete
POST /v1/uploads/multipart/create
POST /v1/uploads/multipart/parts
POST /v1/uploads/multipart/complete
POST /v1/uploads/multipart/abort
GET  /v1/files
GET  /v1/files/{file_id}
GET  /v1/files/{file_id}/access-url
DELETE /v1/files/{file_id}
```

When a temporary URL is requested, the SDK sends:

```txt
GET /v1/files/{file_id}/access-url?expiresIn=600
```

## Security model

The SDK never receives AWS credentials. It only receives a temporary presigned upload URL from your Dilnaka backend.

Your backend remains responsible for API key validation, scope checking, file validation, S3 key generation, metadata persistence, and upload completion verification.
