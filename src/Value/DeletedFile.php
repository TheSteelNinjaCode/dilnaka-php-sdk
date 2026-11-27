<?php

declare(strict_types=1);

namespace Dilnaka\Value;

final class DeletedFile
{
    public function __construct(
        public readonly bool $deleted,
        public readonly string $fileId,
        public readonly UploadedFile $file,
    ) {
    }
}
