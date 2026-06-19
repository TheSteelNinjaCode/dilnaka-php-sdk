<?php

declare(strict_types=1);

namespace Dilnaka\Value;

final class FileAccessUrl
{
    public function __construct(
        public readonly string $fileId,
        public readonly string $url,
        public readonly ?int $expiresIn = null,
        public readonly bool $isTemporary = false,
    ) {
    }
}
