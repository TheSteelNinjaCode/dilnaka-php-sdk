<?php

declare(strict_types=1);

namespace Dilnaka\Value;

final class MultipartUpload
{
    public function __construct(
        public readonly string $fileId,
        public readonly string $key,
        public readonly string $bucket,
        public readonly string $uploadId,
        public readonly int $partSize,
        public readonly int $partCount,
        public readonly int $expiresIn,
    ) {
    }
}
