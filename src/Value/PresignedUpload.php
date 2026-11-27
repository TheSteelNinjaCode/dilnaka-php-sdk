<?php

declare(strict_types=1);

namespace Dilnaka\Value;

/**
 * A single presigned PUT for a file below the multipart threshold.
 */
final class PresignedUpload
{
    /**
     * @param array<string, string> $headers headers the PUT must carry
     */
    public function __construct(
        public readonly string $fileId,
        public readonly string $key,
        public readonly string $uploadUrl,
        public readonly int $expiresIn,
        public readonly string $method,
        public readonly array $headers,
    ) {
    }
}
