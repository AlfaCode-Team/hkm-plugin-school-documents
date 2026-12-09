<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\API\DTO;

/** A file on record for a pupil, teacher or member of staff. Metadata only. */
final readonly class PersonFileView
{
    public function __construct(
        public string $fileId,
        public string $ownerKind,
        public string $ownerId,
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
            'owner_kind'    => $this->ownerKind,
            'owner_id'      => $this->ownerId,
            'original_name' => $this->originalName,
            'mime'          => $this->mime,
            'size_bytes'    => $this->sizeBytes,
            'created_at'    => $this->createdAt,
        ];
    }
}
