<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Dilnaka\Dilnaka;

$client = new Dilnaka();

$fileId = 'maext0cfjsquw2mu9o597fb9';
$result = $client->deleteFile($fileId);

echo ($result->deleted ? 'Deleted' : 'Not deleted') . " {$result->fileId} ({$result->file->key})" . PHP_EOL;
