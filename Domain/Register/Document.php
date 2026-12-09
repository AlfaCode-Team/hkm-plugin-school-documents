<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Domain\Register;

use Plugins\SchoolDocuments\Domain\Register\Events\DocumentLoggedDomainEvent;
use Plugins\SchoolDocuments\Domain\Shared\Author;

/**
 * A letter, a bill or a circular in the school's register.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * THE LEGACY'S ROW IS A CACHE OF THE HISTORY
 * ════════════════════════════════════════════════════════════════════════════
 *
 * `documents/api/action.php:14-15` says it: the document's own columns are "a cache of where it
 * is now"; the log is the register's actual value. Every method below that
 * changes a column also records the line that explains the change, and the
 * repository writes both in one transaction.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * WHAT A TRASHED DOCUMENT CANNOT DO
 * ════════════════════════════════════════════════════════════════════════════
 *
 * The legacy lets a binned letter change status, be assigned, and gain a note:
 * `documents/api/action.php:39-111` checks only that the row exists and, for a confidential
 * row, the actor. Only `restore` and `purge` look at `record_state`. So a letter
 * in the bin could be closed by a clerk and the bin would show it closed. Here
 * every action except `restore` and `purge` refuses a trashed document.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * CLOSING DATE, ON EVERY PATH
 * ════════════════════════════════════════════════════════════════════════════
 *
 * `documents/api/action.php:46-48` stamps `closed_at` when a document reaches a terminal
 * status and clears it on leaving one. The legacy does this ONLY on the status
 * action. `save.php` (create: `documents/api/save.php:151`, edit: `documents/api/save.php:197`) writes `status`
 * with no `closed_at` at all, so a letter created or edited straight into
 * `traite` has no closing date and shows as overdue. Here every path that
 * changes the status applies the same rule.
 *
 * This is the class's invariant, and {@see DocumentFields} is the only input.
 */
final class Document
{
    /** @var list<DocumentLoggedDomainEvent> */
    private array $events = [];

    private function __construct(
        public readonly string $id,
        public readonly string $reference,
        private DocumentFields $fields,
        private readonly string $recordedBy,
        private readonly string $recordedByName,
        private bool $trashed,
        private ?\DateTimeImmutable $closedAt,
        private ?\DateTimeImmutable $trashedAt,
        private ?string $trashedBy,
        private ?string $trashReason,
        private readonly \DateTimeImmutable $createdAt,
        private \DateTimeImmutable $updatedAt,
    ) {}

    /**
     * A new letter. Records `created`, and `assigned` when it is handed over
     * on arrival (documents/api/save.php:176-179).
     *
     * An ASSIGNMENT ON ARRIVAL MOVES `recu` TO `assigne` (documents/api/save.php:111-113): the
     * status should say what the name beside it says.
     */
    public static function register(
        string $id,
        string $reference,
        DocumentFields $fields,
        Author $by,
        \DateTimeImmutable $at,
    ): self {
        if ($fields->assignedTo !== '' && $fields->status === DocumentStatus::Recu) {
            $fields = $fields->with(status: DocumentStatus::Assigne);
        }

        $doc = new self(
            id:               $id,
            reference:        $reference,
            fields:           $fields,
            recordedBy:       $by->id,
            recordedByName:   $by->name,
            trashed:          false,
            closedAt:         $fields->status->isTerminal() ? $at : null,
            trashedAt:        null,
            trashedBy:        null,
            trashReason:      null,
            createdAt:        $at,
            updatedAt:        $at,
        );

        $doc->log('created', 'Document enregistré sous la référence ' . $reference, '', $reference, $by, $at);

        if ($fields->assignedTo !== '') {
            $doc->log('assigned', 'Confié à ' . $fields->assignedName, '', $fields->assignedName, $by, $at);
        }

        return $doc;
    }

    /**
     * A row read back from storage. Records nothing: the history is already
     * written, and reading must not add a line to it.
     */
    public static function reconstitute(
        string $id,
        string $reference,
        DocumentFields $fields,
        string $recordedBy,
        string $recordedByName,
        bool $trashed,
        ?\DateTimeImmutable $closedAt,
        ?\DateTimeImmutable $trashedAt,
        ?string $trashedBy,
        ?string $trashReason,
        \DateTimeImmutable $createdAt,
        \DateTimeImmutable $updatedAt,
    ): self {
        return new self($id, $reference, $fields, $recordedBy, $recordedByName, $trashed,
            $closedAt, $trashedAt, $trashedBy, $trashReason, $createdAt, $updatedAt);
    }

    /**
     * Replace the editable fields. Records `edited` always, and `assigned` and
     * `status` when those changed (documents/api/save.php:210-220).
     */
    public function edit(DocumentFields $next, Author $by, \DateTimeImmutable $at): void
    {
        $this->requireLive('modifier');

        $before = $this->fields;

        if ($before->assignedTo !== $next->assignedTo) {
            $this->log(
                'assigned',
                $next->assignedTo === '' ? 'Assignation retirée' : 'Confié à ' . $next->assignedName,
                $before->assignedName,
                $next->assignedName,
                $by,
                $at,
            );
        }

        if ($before->status !== $next->status) {
            $this->log(
                'status',
                'Statut modifié',
                $before->status->value,
                $next->status->value,
                $by,
                $at,
            );
            $this->closedAt = $next->status->isTerminal() ? $at : null;
        }

        $this->log('edited', 'Fiche modifiée', '', '', $by, $at);

        $this->fields = $next;
        $this->updatedAt = $at;
    }

    /**
     * Move along the workflow. Returns false, and records nothing, when the
     * status is already the one asked for (documents/api/action.php:44).
     */
    public function changeStatus(DocumentStatus $to, Author $by, \DateTimeImmutable $at): bool
    {
        $this->requireLive('changer son statut');

        $from = $this->fields->status;

        if ($from === $to) {
            return false;
        }

        $this->fields = $this->fields->with(status: $to);
        $this->closedAt = $to->isTerminal() ? $at : null;
        $this->updatedAt = $at;

        $this->log(
            'status',
            'Statut : ' . $from->label() . ' → ' . $to->label(),
            $from->value,
            $to->value,
            $by,
            $at,
        );

        return true;
    }

    /**
     * Hand the document to a staff member, or take the assignment back when
     * `$staffId` is empty (documents/api/action.php:83-85). Status follows the fact.
     */
    public function assign(string $staffId, string $name, Author $by, \DateTimeImmutable $at): void
    {
        $this->requireLive('affecter');

        $previousName = $this->fields->assignedName;
        $status = $this->fields->status;

        if ($staffId !== '' && in_array($status, [DocumentStatus::Recu, DocumentStatus::EnCours], true)) {
            $status = DocumentStatus::Assigne;
        } elseif ($staffId === '' && $status === DocumentStatus::Assigne) {
            $status = DocumentStatus::EnCours;
        }

        $this->fields = $this->fields->with(
            status: $status,
            assignedTo: $staffId,
            assignedName: $staffId === '' ? '' : $name,
        );
        $this->updatedAt = $at;

        $this->log(
            'assigned',
            $staffId === '' ? 'Assignation retirée' : 'Confié à ' . $name,
            $previousName,
            $staffId === '' ? '' : $name,
            $by,
            $at,
        );
    }

    /** A dated remark in the history. Changes no column. */
    public function addNote(string $text, Author $by, \DateTimeImmutable $at): void
    {
        $this->requireLive('annoter');

        $t = trim($text);

        if (mb_strlen($t) < 2) {
            throw new \DomainException('Note vide.');
        }

        $this->log('note', mb_substr($t, 0, 500), '', '', $by, $at);
    }

    /** A file was attached. Records `file` with the count, as documents/api/save.php:257-260 does. */
    public function recordAttachments(int $count, Author $by, \DateTimeImmutable $at): void
    {
        $this->requireLive('joindre un fichier');

        if ($count < 1) {
            return;
        }

        $this->updatedAt = $at;
        $this->log('file', $count . ' pièce(s) jointe(s) ajoutée(s)', '', (string) $count, $by, $at);
    }

    /**
     * Bin it. The reason is mandatory and at least five characters
     * (documents/api/action.php:116-118): "bin" with no reason is how a letter disappears.
     */
    public function trash(string $reason, Author $by, \DateTimeImmutable $at): void
    {
        if ($this->trashed) {
            throw new \DomainException('Document déjà dans la corbeille.');
        }

        $r = trim($reason);

        if (mb_strlen($r) < 5) {
            throw new \DomainException('Motif requis (5 caractères minimum).');
        }

        $this->trashed = true;
        $this->trashedAt = $at;
        $this->trashedBy = $by->id;
        $this->trashReason = mb_substr($r, 0, 1000);
        $this->updatedAt = $at;

        $this->log('trashed', $r, '', '', $by, $at);
    }

    public function restore(Author $by, \DateTimeImmutable $at): void
    {
        if (!$this->trashed) {
            throw new \DomainException('Document introuvable dans la corbeille.');
        }

        $this->trashed = false;
        $this->trashedAt = null;
        $this->trashedBy = null;
        $this->trashReason = null;
        $this->updatedAt = $at;

        $this->log('restored', 'Restauré depuis la corbeille', '', '', $by, $at);
    }

    /**
     * Refuse unless the document is in the bin. The row and its files are
     * removed by the service AFTER this, and the history line that says so is
     * kept (docs/PORT.md §6).
     */
    public function purge(Author $by, \DateTimeImmutable $at): void
    {
        if (!$this->trashed) {
            throw new \DomainException('Seul un document déjà dans la corbeille peut être détruit.');
        }

        $this->log('purged', 'Document détruit définitivement', '', '', $by, $at);
    }

    /** A file was read. The read is part of the history. */
    public function recordRead(string $fileId, Author $by, \DateTimeImmutable $at): void
    {
        $this->log('read', 'Fichier consulté', '', $fileId, $by, $at);
    }

    public function fields(): DocumentFields
    {
        return $this->fields;
    }

    public function isTrashed(): bool
    {
        return $this->trashed;
    }

    public function closedAt(): ?\DateTimeImmutable
    {
        return $this->closedAt;
    }

    public function trashedAt(): ?\DateTimeImmutable
    {
        return $this->trashedAt;
    }

    public function trashedBy(): ?string
    {
        return $this->trashedBy;
    }

    public function trashReason(): ?string
    {
        return $this->trashReason;
    }

    public function recordedBy(): string
    {
        return $this->recordedBy;
    }

    public function recordedByName(): string
    {
        return $this->recordedByName;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Overdue: a reply owed and not sent (`action.php` / `documents/api/list.php:86-87` —
     * `due_date < CURDATE()` AND not terminal). Takes the injected day, never the
     * database's.
     */
    public function isOverdue(\DateTimeImmutable $today): bool
    {
        $due = $this->fields->dueDate;

        return $due !== null
            && $due < $today->setTime(0, 0)
            && $this->fields->status->isOpen();
    }

    /** @return list<DocumentLoggedDomainEvent> and clears the buffer */
    public function releaseEvents(): array
    {
        $events = $this->events;
        $this->events = [];

        return $events;
    }

    private function requireLive(string $what): void
    {
        if ($this->trashed) {
            throw new \DomainException("Impossible de {$what} : le document est dans la corbeille.");
        }
    }

    private function log(
        string $action,
        string $detail,
        string $from,
        string $to,
        Author $by,
        \DateTimeImmutable $at,
    ): void {
        $this->events[] = new DocumentLoggedDomainEvent(
            documentId: $this->id,
            action:     $action,
            detail:     $detail,
            from:       $from,
            to:         $to,
            by:         $by,
            occurredAt: $at,
        );
    }
}
