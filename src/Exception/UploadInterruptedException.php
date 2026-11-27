<?php

declare(strict_types=1);

namespace Dilnaka\Exception;

/**
 * A multipart transfer stopped before it completed. The parts already in
 * storage stay; pass `getFileId()` to `resumeUpload()` to continue. The
 * failure that stopped it is `getPrevious()`.
 */
class UploadInterruptedException extends DilnakaException
{
    public function __construct(
        private readonly string $fileId,
        \Throwable $cause,
    ) {
        parent::__construct(
            "Upload {$fileId} was interrupted: {$cause->getMessage()} Call resumeUpload() to continue it.",
            0,
            $cause,
        );
    }

    public function getFileId(): string
    {
        return $this->fileId;
    }
}
