<?php

declare(strict_types=1);

namespace Dilnaka\Value;

/**
 * One entry of a multipart complete request.
 */
final class MultipartUploadPart
{
    public function __construct(
        public readonly int $partNumber,
        public readonly string $etag,
    ) {
    }
}
