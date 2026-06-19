# Dilnaka PHP SDK

PHP SDK for uploading files through the Dilnaka Upload API.

The SDK reads configuration from explicit constructor options first, then environment variables. It requests a presigned S3 upload URL from your Dilnaka backend, uploads the file directly to S3, and calls the completion endpoint. The Dilnaka API base URL is fixed internally to `https://dilnaka.storage.tsnc.tech`.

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
```

`DILNAKA_TIMEOUT` defaults to `60`. The SDK always uses `https://dilnaka.storage.tsnc.tech` as its API base URL.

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
- `listFiles()`
- `getFile($fileId)`
- `getFileAccessUrl($fileId, $expiresIn = null)`
- `deleteFile($fileId)`

Python-style aliases are also available for migration convenience:

- `create_presigned_upload(...)`
- `complete_upload(...)`
- `list_files()`
- `get_file(...)`
- `get_file_access_url(...)`
- `delete_file(...)`

## Expected backend endpoints

The SDK expects your Caspian backend to expose:

```txt
POST /v1/uploads/presign
POST /v1/uploads/complete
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
