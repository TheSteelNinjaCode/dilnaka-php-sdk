<?php

declare(strict_types=1);

namespace Dilnaka\Value;

final class DeletedFolder
{
    public function __construct(
        public readonly bool $deleted,
        public readonly string $folderId,
        public readonly int $deletedFolders,
        public readonly int $deletedFiles,
    ) {
    }
}
