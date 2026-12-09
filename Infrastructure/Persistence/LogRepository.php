<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\SchoolDocuments\Domain\Register\Events\DocumentLoggedDomainEvent;

/**
 * The access log — `school_document_log`. Append-only.
 *
 * APPEND-ONLY, WITH ONE SANCTIONED EXCEPTION. Nothing here updates or deletes a
 * line. The legacy's `purge` deletes the document's history with the document
 * (`documents/api/action.php:178-179`); this port keeps it, because a read of a child's file
 * is a line in this table, and destroying the document must not destroy the
 * evidence of who read it (docs/PORT.md §6). A purge appends its own `purged`
 * line and leaves the rest.
 *
 * WRITTEN IN THE CALLER'S TRANSACTION. A change and its line commit or roll
 * back together. The legacy's `doc_log()` (`documents/_doc_lib.php:132-156`) writes after
 * the change and swallows its own failure, so a register can say a letter is
 * closed while its history has no line saying so.
 *
 * `detail` is the register's human sentence; `to_value` on a read is the FILE
 * id. Neither is a storage key, a path or document content.
 */
final class LogRepository
{
    public function __construct(private readonly DatabasePort $db) {}

    /** @throws RepositoryException when the line cannot be written — the caller's transaction must roll back */
    public function append(DocumentLoggedDomainEvent $e): void
    {
        try {
            $this->db->execute(
                'INSERT INTO school_document_log
                    (document_id, action, detail, from_value, to_value, actor_id, actor_name, created_at)
                 VALUES (:document_id, :action, :detail, :from_value, :to_value, :actor_id, :actor_name, :created_at)',
                [
                    'document_id' => $e->documentId,
                    'action'      => mb_substr($e->action, 0, 32),
                    'detail'      => mb_substr($e->detail, 0, 500),
                    'from_value'  => mb_substr($e->from, 0, 128),
                    'to_value'    => mb_substr($e->to, 0, 128),
                    'actor_id'    => mb_substr($e->by->id, 0, 64),
                    'actor_name'  => mb_substr($e->by->name, 0, 255),
                    'created_at'  => $e->occurredAt->format('Y-m-d H:i:s'),
                ],
            );
        } catch (\PDOException $e2) {
            throw new RepositoryException('Échec de l’écriture du journal d’accès.', layer: 'repository.log', previous: $e2);
        }
    }

    /**
     * The history of one document or person document, in order (`documents/api/detail.php:42-44`).
     *
     * @return list<array<string, mixed>>
     */
    public function entriesOf(string $documentId): array
    {
        try {
            return $this->db->query(
                'SELECT action, detail, from_value, to_value, actor_name, created_at
                 FROM school_document_log WHERE document_id = :d ORDER BY id ASC',
                ['d' => $documentId],
            );
        } catch (\PDOException $e) {
            throw new RepositoryException('Échec de la lecture du journal.', layer: 'repository.log', previous: $e);
        }
    }

    /** Whether a `created` line exists for the document. For the data-quality report. */
    public function hasCreation(string $documentId): bool
    {
        try {
            return $this->db->queryOne(
                "SELECT 1 AS found FROM school_document_log WHERE document_id = :d AND action = 'created'",
                ['d' => $documentId],
            ) !== null;
        } catch (\PDOException $e) {
            throw new RepositoryException('Échec de la lecture du journal.', layer: 'repository.log', previous: $e);
        }
    }
}
