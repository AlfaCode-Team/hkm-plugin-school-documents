<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\SchoolDocuments\Application\Support\IntegrityViolation;
use Plugins\SchoolDocuments\Domain\Files\StoredFile;

/**
 * The scans of a register document — `school_document_files`.
 *
 * `stored_name` is a StoragePort KEY. This class reads and writes it as an
 * opaque string; it never builds one, and nothing in the request does either.
 */
final class FileRepository
{
    private const COLUMNS = 'file_id, document_id, stored_name, original_name, mime, size_bytes, uploaded_by, created_at';

    public function __construct(private readonly DatabasePort $db) {}

    /** @throws IntegrityViolation */
    public function insert(StoredFile $f): void
    {
        $this->write(
            'INSERT INTO school_document_files (' . self::COLUMNS . ')
             VALUES (:file_id, :document_id, :stored_name, :original_name, :mime, :size_bytes, :uploaded_by, :created_at)',
            [
                'file_id'       => $f->fileId,
                'document_id'   => $f->documentId,
                'stored_name'   => $f->storedName,
                'original_name' => $f->originalName,
                'mime'          => $f->mime,
                'size_bytes'    => $f->sizeBytes,
                'uploaded_by'   => $f->uploadedBy,
                'created_at'    => $f->createdAt,
            ],
        );
    }

    public function find(string $fileId): ?StoredFile
    {
        $row = $this->read(
            'SELECT ' . self::COLUMNS . ' FROM school_document_files WHERE file_id = :id',
            ['id' => $fileId],
        );

        return $row === null ? null : self::hydrate($row);
    }

    /** @return list<StoredFile> in the order they were attached (`documents/api/detail.php:35`) */
    public function listFor(string $documentId): array
    {
        return array_map(
            static fn (array $r): StoredFile => self::hydrate($r),
            $this->readAll(
                'SELECT ' . self::COLUMNS . ' FROM school_document_files WHERE document_id = :d ORDER BY id ASC',
                ['d' => $documentId],
            ),
        );
    }

    public function countFor(string $documentId): int
    {
        $row = $this->read(
            'SELECT COUNT(*) AS n FROM school_document_files WHERE document_id = :d',
            ['d' => $documentId],
        );

        return (int) ($row['n'] ?? 0);
    }

    /** Every storage key any register file row holds. For the orphan check. @return list<string> */
    public function allStoredNames(): array
    {
        return array_map(
            static fn (array $r): string => (string) $r['stored_name'],
            $this->readAll('SELECT stored_name FROM school_document_files', []),
        );
    }

    /** Remove a document's file rows and return their keys, so the caller can remove the bytes after the commit. @return list<string> */
    public function deleteFor(string $documentId): array
    {
        $keys = array_map(
            static fn (StoredFile $f): string => $f->storedName,
            $this->listFor($documentId),
        );

        $this->write(
            'DELETE FROM school_document_files WHERE document_id = :d',
            ['d' => $documentId],
        );

        return $keys;
    }

    /** @param array<string, mixed> $r */
    private static function hydrate(array $r): StoredFile
    {
        return new StoredFile(
            fileId:       (string) $r['file_id'],
            documentId:   (string) $r['document_id'],
            storedName:   (string) $r['stored_name'],
            originalName: (string) $r['original_name'],
            mime:         (string) $r['mime'],
            sizeBytes:    (int) $r['size_bytes'],
            uploadedBy:   (string) $r['uploaded_by'],
            createdAt:    (string) $r['created_at'],
        );
    }

    /** @param array<string, mixed> $params */
    private function write(string $sql, array $params): void
    {
        try {
            $this->db->execute($sql, $params);
        } catch (\PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                throw new IntegrityViolation('Fichier refusé : identifiant déjà utilisé.', layer: 'repository.files', previous: $e);
            }

            throw new RepositoryException('Échec de l’écriture des pièces jointes.', layer: 'repository.files', previous: $e);
        }
    }

    /** @param array<string, mixed> $params @return array<string, mixed>|null */
    private function read(string $sql, array $params): ?array
    {
        try {
            return $this->db->queryOne($sql, $params);
        } catch (\PDOException $e) {
            throw new RepositoryException('Échec de la lecture des pièces jointes.', layer: 'repository.files', previous: $e);
        }
    }

    /** @param array<string, mixed> $params @return list<array<string, mixed>> */
    private function readAll(string $sql, array $params): array
    {
        try {
            return $this->db->query($sql, $params);
        } catch (\PDOException $e) {
            throw new RepositoryException('Échec de la lecture des pièces jointes.', layer: 'repository.files', previous: $e);
        }
    }
}
