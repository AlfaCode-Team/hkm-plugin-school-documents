<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Domain\Files;

/**
 * A file's row, as the Domain needs it to answer a read: where the bytes are,
 * what they are, and what they were called. Never a path. `$storedName` is a
 * StoragePort KEY and is passed to the storage port and nowhere else.
 */
final readonly class StoredFile
{
    public function __construct(
        public string $fileId,
        public string $documentId,
        public string $storedName,
        public string $originalName,
        public string $mime,
        public int $sizeBytes,
        public string $uploadedBy,
        public string $createdAt,
    ) {}
}
