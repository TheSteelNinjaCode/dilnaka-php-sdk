<?php

declare(strict_types=1);

namespace Dilnaka\Exception;

/**
 * The upload cannot be resumed: it settled as failed, or the local file no
 * longer matches it.
 */
class UploadFailedException extends DilnakaException
{
    public function __construct(
        private readonly string $fileId,
        private readonly string $reason,
    ) {
        parent::__construct("Upload {$fileId} failed: {$reason}");
    }

    public function getFileId(): string
    {
        return $this->fileId;
    }

    public function getReason(): string
    {
        return $this->reason;
    }
}
