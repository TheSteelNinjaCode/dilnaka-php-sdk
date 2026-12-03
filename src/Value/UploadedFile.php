<?php

declare(strict_types=1);

namespace Dilnaka\Value;

final class UploadedFile
{
    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public readonly string $id,
        public readonly string $key,
        public readonly string $status,
        public readonly string $originalName,
        public readonly string $contentType,
        public readonly int $size,
        public readonly ?string $publicUrl,
        public readonly ?string $etag,
        public readonly array $metadata,
        public readonly ?string $folderId,
        public readonly string $folder,
    ) {
    }
}
