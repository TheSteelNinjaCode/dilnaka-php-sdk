<?php

declare(strict_types=1);

namespace Dilnaka\Value;

/**
 * A part storage already holds for a pending multipart upload.
 */
final class UploadedPart
{
    public function __construct(
        public readonly int $partNumber,
        public readonly string $etag,
        public readonly int $size,
    ) {
    }
}
