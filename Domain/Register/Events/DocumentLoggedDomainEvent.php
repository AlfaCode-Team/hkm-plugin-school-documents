<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Domain\Register\Events;

use AlfacodeTeam\PhpServicePlatform\Kernel\Events\Contracts\DomainEventContract;
use Plugins\SchoolDocuments\Domain\Shared\Author;

/**
 * One line of a document's history: created, edited, assigned, status, file,
 * note, trashed, restored, purged, or read.
 *
 * DOMAIN EVENTS ARE THE HISTORY, NOT A NOTIFICATION. The service collects these
 * inside the transaction, and {@see \Plugins\SchoolDocuments\Infrastructure\Persistence\LogRepository}
 * writes them in the SAME transaction. A rollback discards them. That is how the
 * history can never describe a change that did not happen — the legacy's
 * `doc_log()` (`documents/_doc_lib.php:132-156`) writes after the change, outside its
 * transaction, and swallows a failure.
 *
 * Nothing here is a storage key, a path or document content. `detail` is the
 * human sentence the legacy wrote (`Confié à …`, `Statut : … → …`), which is what
 * the register shows; `to` carries an identifier for a read.
 */
final readonly class DocumentLoggedDomainEvent implements DomainEventContract
{
    public function __construct(
        public string $documentId,
        public string $action,
        public string $detail,
        public string $from,
        public string $to,
        public Author $by,
        public \DateTimeImmutable $occurredAt,
    ) {}
}
