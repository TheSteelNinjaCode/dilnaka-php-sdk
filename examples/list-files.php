<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Dilnaka\Dilnaka;

$client = new Dilnaka();

foreach ($client->listFiles() as $file) {
    echo "{$file->id} | {$file->status} | {$file->key}" . PHP_EOL;
}
