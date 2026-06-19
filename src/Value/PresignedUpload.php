<?php

declare(strict_types=1);

namespace Dilnaka\Value;

final class PresignedUpload
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly string $fileId,
        public readonly string $fileKey,
        public readonly string $uploadUrl,
        public readonly int $expiresIn,
        public readonly string $method,
        public readonly array $headers,
    ) {
    }
}
