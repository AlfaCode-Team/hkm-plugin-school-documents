<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\SchoolDocuments\Application\Support\IntegrityViolation;
use Plugins\SchoolDocuments\Domain\People\OwnerKind;
use Plugins\SchoolDocuments\Domain\People\PersonDocument;

/**
 * Files on record for a pupil, teacher or member of staff — `person_documents`.
 *
 * The three legacy tables collapse here (`2026_11_12_000105` shows the
 * evidence). The owner is a `(kind, id)` pair and the id is a STRING in every
 * case: the legacy inserts a pupil's `lastInsertId()` as an integer and deletes
 * by a different string (docs/PORT.md §5).
 */
final class PersonDocumentRepository
{
    private const COLUMNS = 'person_document_id, owner_kind, owner_id, stored_name, original_name, mime, size_bytes, uploaded_by, created_at';

    public function __construct(private readonly DatabasePort $db) {}

    /** @throws IntegrityViolation */
    public function insert(PersonDocument $d): void
    {
        try {
            $this->db->execute(
                'INSERT INTO person_documents (' . self::COLUMNS . ')
                 VALUES (:id, :owner_kind, :owner_id, :stored_name, :original_name, :mime, :size, :uploaded_by, :created_at)',
                [
                    'id'            => $d->id,
                    'owner_kind'    => $d->owner->value,
                    'owner_id'      => $d->ownerId,
                    'stored_name'   => $d->storedName,
                    'original_name' => $d->originalName,
                    'mime'          => $d->mime,
                    'size'          => $d->size,
                    'uploaded_by'   => $d->uploadedBy,
                    'created_at'    => $d->createdAt->format('Y-m-d H:i:s'),
                ],
            );
        } catch (\PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                throw new IntegrityViolation('Fichier refusé : identifiant déjà utilisé.', layer: 'repository.people', previous: $e);
            }

            throw new RepositoryException('Échec de l’écriture du dossier de la personne.', layer: 'repository.people', previous: $e);
        }
    }

    public function find(string $id): ?PersonDocument
    {
        $row = $this->read(
            'SELECT ' . self::COLUMNS . ' FROM person_documents WHERE person_document_id = :id',
            ['id' => $id],
        );

        return $row === null ? null : self::hydrate($row);
    }

    /** @return list<PersonDocument> oldest first, as `public/inscriptionniste/get_staff_detail.php:43` orders them */
    public function listFor(OwnerKind $kind, string $ownerId): array
    {
        try {
            $rows = $this->db->query(
                'SELECT ' . self::COLUMNS . ' FROM person_documents
                 WHERE owner_kind = :k AND owner_id = :o ORDER BY id ASC',
                ['k' => $kind->value, 'o' => $ownerId],
            );
        } catch (\PDOException $e) {
            throw new RepositoryException('Échec de la lecture du dossier de la personne.', layer: 'repository.people', previous: $e);
        }

        return array_map(static fn (array $r): PersonDocument => self::hydrate($r), $rows);
    }

    public function delete(string $id): void
    {
        try {
            $this->db->execute('DELETE FROM person_documents WHERE person_document_id = :id', ['id' => $id]);
        } catch (\PDOException $e) {
            throw new RepositoryException('Échec de la suppression du document.', layer: 'repository.people', previous: $e);
        }
    }

    /** @return list<string> every stored key a person row holds, for the orphan check */
    public function allStoredNames(): array
    {
        try {
            $rows = $this->db->query('SELECT stored_name FROM person_documents', []);
        } catch (\PDOException $e) {
            throw new RepositoryException('Échec de la lecture du dossier des personnes.', layer: 'repository.people', previous: $e);
        }

        return array_map(static fn (array $r): string => (string) $r['stored_name'], $rows);
    }

    /** @param array<string, mixed> $r */
    private static function hydrate(array $r): PersonDocument
    {
        return PersonDocument::reconstitute(
            id:           (string) $r['person_document_id'],
            owner:        OwnerKind::from((string) $r['owner_kind']),
            ownerId:      (string) $r['owner_id'],
            storedName:   (string) $r['stored_name'],
            originalName: (string) $r['original_name'],
            mime:         (string) $r['mime'],
            size:         (int) $r['size_bytes'],
            uploadedBy:   (string) $r['uploaded_by'],
            createdAt:    new \DateTimeImmutable((string) $r['created_at']),
        );
    }

    /** @param array<string, mixed> $params @return array<string, mixed>|null */
    private function read(string $sql, array $params): ?array
    {
        try {
            return $this->db->queryOne($sql, $params);
        } catch (\PDOException $e) {
            throw new RepositoryException('Échec de la lecture du dossier de la personne.', layer: 'repository.people', previous: $e);
        }
    }
}
