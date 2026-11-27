<?php

declare(strict_types=1);

namespace Dilnaka\Value;

/**
 * Presigned PUT URLs for some parts of a multipart upload.
 */
final class PresignedParts
{
    /**
     * @param array<int, string> $parts map of part number to presigned PUT URL
     */
    public function __construct(
        public readonly string $fileId,
        public readonly array $parts,
        public readonly int $expiresIn,
        public readonly \DateTimeImmutable $sessionExpiresAt,
    ) {
    }
}
