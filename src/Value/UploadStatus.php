<?php

declare(strict_types=1);

namespace Dilnaka\Value;

/**
 * Where a multipart upload stands: `pending`, `uploaded` or `failed`.
 *
 * A settled upload carries `file` (and `failureReason` when failed) and
 * empty part lists.
 */
final class UploadStatus
{
    /**
     * @param list<UploadedPart> $uploadedParts
     * @param list<int> $missingParts
     */
    public function __construct(
        public readonly string $fileId,
        public readonly string $status,
        public readonly int $size,
        public readonly int $partSize,
        public readonly int $partCount,
        public readonly array $uploadedParts,
        public readonly array $missingParts,
        public readonly int $uploadedBytes,
        public readonly ?\DateTimeImmutable $sessionExpiresAt,
        public readonly ?string $failureReason,
        public readonly ?UploadedFile $file,
    ) {
    }
}
