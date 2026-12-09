<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\API\DTO;

/**
 * An attached file's metadata. Never a storage key and never a path: those are
 * the storage adapter's business, and a key handed to a client is a key a client
 * can try to guess at.
 */
final readonly class FileView
{
    public function __construct(
        public string $fileId,
        public string $originalName,
        public string $mime,
        public int $sizeBytes,
        public string $createdAt,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'file_id'       => $this->fileId,
            'original_name' => $this->originalName,
            'mime'          => $this->mime,
            'size_bytes'    => $this->sizeBytes,
            'created_at'    => $this->createdAt,
        ];
    }
}
