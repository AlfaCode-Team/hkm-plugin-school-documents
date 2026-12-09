<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Domain\People;

/**
 * A file on record for a pupil, a teacher or a member of staff.
 *
 * Immutable. A replacement is a new row and the old one is removed by the
 * service: the legacy's `public/update_staff.php:369-391` deletes every old document
 * and inserts the new one, with the file removal BEFORE the database write, so
 * a failed write leaves a row pointing at a file that has gone. Here the
 * removal runs after the commit (docs/PORT.md §7).
 */
final readonly class PersonDocument
{
    private function __construct(
        public string $id,
        public OwnerKind $owner,
        public string $ownerId,
        public string $storedName,
        public string $originalName,
        public string $mime,
        public int $size,
        public string $uploadedBy,
        public \DateTimeImmutable $createdAt,
    ) {}

    public static function attach(
        string $id,
        OwnerKind $owner,
        string $ownerId,
        string $storedName,
        string $originalName,
        string $mime,
        int $size,
        string $uploadedBy,
        \DateTimeImmutable $at,
    ): self {
        $owner_id = trim($ownerId);

        if ($owner_id === '') {
            throw new \DomainException('Le propriétaire du document est requis.');
        }

        if (mb_strlen($owner_id) > 64) {
            throw new \DomainException('Identifiant du propriétaire trop long (64 caractères au maximum).');
        }

        return new self(
            id:           $id,
            owner:        $owner,
            ownerId:      $owner_id,
            storedName:   $storedName,
            originalName: mb_substr(trim($originalName), 0, 255),
            mime:         $mime,
            size:         $size,
            uploadedBy:   $uploadedBy,
            createdAt:    $at,
        );
    }

    public static function reconstitute(
        string $id,
        OwnerKind $owner,
        string $ownerId,
        string $storedName,
        string $originalName,
        string $mime,
        int $size,
        string $uploadedBy,
        \DateTimeImmutable $createdAt,
    ): self {
        return new self($id, $owner, $ownerId, $storedName, $originalName, $mime, $size, $uploadedBy, $createdAt);
    }
}
