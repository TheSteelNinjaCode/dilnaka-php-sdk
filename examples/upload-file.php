<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Dilnaka\Dilnaka;
use Dilnaka\Value\UploadProgress;

$client = new Dilnaka();

$uploaded = $client->upload('./test-upload.txt', [
    'folder' => 'uploads',
    'onProgress' => function (UploadProgress $progress): void {
        echo "  {$progress->uploadedBytes} / {$progress->totalBytes} bytes" . PHP_EOL;
    },
]);

echo 'Uploaded file:' . PHP_EOL;
echo "  id: {$uploaded->id}" . PHP_EOL;
echo "  key: {$uploaded->key}" . PHP_EOL;
echo "  status: {$uploaded->status}" . PHP_EOL;
echo "  size: {$uploaded->size}" . PHP_EOL;
echo "  contentType: {$uploaded->contentType}" . PHP_EOL;
