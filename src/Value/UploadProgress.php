<?php

declare(strict_types=1);

namespace Dilnaka\Value;

/**
 * Passed to `onProgress` after each part lands, or once the single PUT lands
 * (`partNumber` is null then).
 */
final class UploadProgress
{
    public function __construct(
        public readonly string $fileId,
        public readonly int $uploadedBytes,
        public readonly int $totalBytes,
        public readonly ?int $partNumber,
    ) {
    }
}
