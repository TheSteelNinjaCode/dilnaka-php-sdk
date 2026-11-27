<?php

declare(strict_types=1);

namespace Dilnaka\Value;

/**
 * A multipart upload Dilnaka opened. Persist `fileId` to resume it later.
 */
final class MultipartUpload
{
    public function __construct(
        public readonly string $fileId,
        public readonly string $key,
        public readonly string $uploadId,
        public readonly int $partSize,
        public readonly int $partCount,
        public readonly \DateTimeImmutable $sessionExpiresAt,
    ) {
    }
}
