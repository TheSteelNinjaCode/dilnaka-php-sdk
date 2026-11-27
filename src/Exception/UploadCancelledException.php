<?php

declare(strict_types=1);

namespace Dilnaka\Exception;

/**
 * `shouldCancel` returned true. `getFileId()` is null when the upload did not
 * exist yet; otherwise the upload stays resumable.
 */
class UploadCancelledException extends DilnakaException
{
    public function __construct(private readonly ?string $fileId)
    {
        parent::__construct($fileId === null ? 'Upload cancelled.' : "Upload {$fileId} cancelled.");
    }

    public function getFileId(): ?string
    {
        return $this->fileId;
    }
}
