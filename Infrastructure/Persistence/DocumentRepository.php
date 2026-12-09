<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\SchoolDocuments\API\DTO\DocumentFilter;
use Plugins\SchoolDocuments\Application\Support\IntegrityViolation;
use Plugins\SchoolDocuments\Domain\Register\Channel;
use Plugins\SchoolDocuments\Domain\Register\Direction;
use Plugins\SchoolDocuments\Domain\Register\Document;
use Plugins\SchoolDocuments\Domain\Register\DocumentFields;
use Plugins\SchoolDocuments\Domain\Register\DocumentStatus;
use Plugins\SchoolDocuments\Domain\Register\Priority;

/**
 * The register's rows — `school_documents`.
 *
 * ONE SCHOOL PER DATABASE. No predicate on any school column appears in this
 * class: isolation is the connection the port is bound to, and a query here
 * cannot reach another school's rows because it cannot reach another database.
 *
 * `SELECT *` appears nowhere. Every statement names its columns, so a schema
 * change fails loudly here rather than hydrating a half-filled entity.
 *
 * Every timestamp written is passed in from the injected clock. The legacy
 * mixes PHP's `date()`, MySQL's `NOW()` and `CURDATE()` in one file
 * (`documents/api/action.php:52`, `documents/_doc_lib.php:103`, `documents/api/list.php:43`), so one register can
 * stamp a closing time from one clock and a due-date comparison from another.
 */
final class DocumentRepository
{
    private const COLUMNS = 'document_id, reference, direction, doc_type, channel, subject, description,
        party_name, party_org, party_contact, department, assigned_to, assigned_name,
        doc_date, received_on, due_date, closed_at, priority, confidential, status,
        requires_reply, tags, note, recorded_by, recorded_by_name, record_state,
        trashed_at, trashed_by, trash_reason, created_at, updated_at';

    public function __construct(
        private readonly DatabasePort $db,
        private readonly RowLocking $locking,
    ) {}

    /** @throws IntegrityViolation when the reference or the id is already taken */
    public function insert(Document $doc): void
    {
        $this->write(
            'INSERT INTO school_documents (' . self::COLUMNS . ')
             VALUES (:document_id, :reference, :direction, :doc_type, :channel, :subject, :description,
                     :party_name, :party_org, :party_contact, :department, :assigned_to, :assigned_name,
                     :doc_date, :received_on, :due_date, :closed_at, :priority, :confidential, :status,
                     :requires_reply, :tags, :note, :recorded_by, :recorded_by_name, :record_state,
                     :trashed_at, :trashed_by, :trash_reason, :created_at, :updated_at)',
            $this->params($doc),
            'insert',
        );
    }

    public function update(Document $doc): void
    {
        $this->write(
            'UPDATE school_documents SET
                direction = :direction, doc_type = :doc_type, channel = :channel, subject = :subject,
                description = :description, party_name = :party_name, party_org = :party_org,
                party_contact = :party_contact, department = :department, assigned_to = :assigned_to,
                assigned_name = :assigned_name, doc_date = :doc_date, received_on = :received_on,
                due_date = :due_date, closed_at = :closed_at, priority = :priority,
                confidential = :confidential, status = :status, requires_reply = :requires_reply,
                tags = :tags, note = :note, record_state = :record_state, trashed_at = :trashed_at,
                trashed_by = :trashed_by, trash_reason = :trash_reason, updated_at = :updated_at
             WHERE document_id = :document_id',
            // An UPDATE binds only what it names. Binding the insert-only columns
            // (`recorded_by`, `created_at`) fails on the engine, not in PHP.
            array_diff_key($this->params($doc), array_flip(['reference', 'recorded_by', 'recorded_by_name', 'created_at'])),
            'update',
        );
    }

    public function find(string $documentId): ?Document
    {
        $row = $this->read(
            'SELECT ' . self::COLUMNS . ' FROM school_documents WHERE document_id = :id',
            ['id' => $documentId],
        );

        return $row === null ? null : $this->hydrate($row);
    }

    /**
     * The same row, locked until the transaction ends. Every mutation reads
     * through this, so two actions on one letter are serialised rather than the
     * second silently winning (see {@see RowLocking}).
     */
    public function findForUpdate(string $documentId): ?Document
    {
        $row = $this->read(
            'SELECT ' . self::COLUMNS . ' FROM school_documents WHERE document_id = :id' . $this->locking->forUpdate(),
            ['id' => $documentId],
        );

        return $row === null ? null : $this->hydrate($row);
    }

    public function delete(string $documentId): void
    {
        $this->write(
            'DELETE FROM school_documents WHERE document_id = :id AND record_state = :state',
            ['id' => $documentId, 'state' => 'trashed'],
            'delete',
        );
    }

    /**
     * A page of the register, in `list.php`'s order: anything still owed floats
     * above the settled pile, urgent first, newest first within that.
     *
     * The legacy's `FIELD(priority, …)` (documents/api/list.php:93) is MySQL-only; the CASE
     * below is the same order on every engine.
     *
     * @return list<Document>
     */
    public function page(DocumentFilter $f, \DateTimeImmutable $today): array
    {
        [$where, $params] = $this->filterSql($f, $today);

        // LIMIT and OFFSET cannot be bound on every driver (MySQL rejects a
        // placeholder there without emulated prepares), so both are cast to int
        // and clamped, then interpolated. The clamp is shared with the page the
        // service reports, so the pager cannot compute a count it cannot reach.
        $limit  = DocumentFilter::clampLimit($f->limit);
        $offset = DocumentFilter::clampOffset($f->offset);

        // The ORDER BY ends in `id`, a unique key: without it, two rows with the
        // same received_on would swap places between page 1 and page 2.
        try {
            $rows = $this->db->query(
                'SELECT ' . self::COLUMNS . ' FROM school_documents
                 WHERE ' . implode(' AND ', $where) . '
                 ORDER BY
                    CASE WHEN status IN (\'traite\', \'clos\', \'archive\') THEN 1 ELSE 0 END ASC,
                    CASE priority WHEN \'urgente\' THEN 0 WHEN \'importante\' THEN 1 ELSE 2 END ASC,
                    received_on DESC, id DESC
                 LIMIT ' . $limit . ' OFFSET ' . $offset,
                $params,
            );
        } catch (\Throwable $e) {
            // \Throwable, not \PDOException: the Database adapter translates every
            // PDOException to ConnectionException before it reaches here.
            throw new RepositoryException('Échec de la lecture du registre.', layer: 'repository.documents', previous: $e);
        }

        return array_map(fn (array $r): Document => $this->hydrate($r), $rows);
    }

    /**
     * How many rows the filter matches in total, ignoring the page window. The
     * pager needs it; it is a second query and is documented as one.
     */
    public function countMatching(DocumentFilter $f, \DateTimeImmutable $today): int
    {
        [$where, $params] = $this->filterSql($f, $today);

        $row = $this->read(
            'SELECT COUNT(*) AS n FROM school_documents WHERE ' . implode(' AND ', $where),
            $params,
        );

        return (int) ($row['n'] ?? 0);
    }

    /**
     * The KPI strip (`documents/_doc_lib.php:159-187`). Every figure takes the injected
     * day, so "overdue" is the same day in the strip and in the list.
     *
     * @return array<string, int>
     */
    public function summary(\DateTimeImmutable $today): array
    {
        $day   = $today->format('Y-m-d');
        $month = $today->format('Y-m-01');

        $count = function (string $where, array $params = []): int {
            $row = $this->read('SELECT COUNT(*) AS n FROM school_documents WHERE ' . $where, $params);

            return (int) ($row['n'] ?? 0);
        };

        return [
            'total'      => $count("record_state = 'live'"),
            'incoming'   => $count("record_state = 'live' AND direction = 'incoming'"),
            'outgoing'   => $count("record_state = 'live' AND direction = 'outgoing'"),
            'this_month' => $count("record_state = 'live' AND received_on >= :m", ['m' => $month]),
            'open'       => $count("record_state = 'live' AND status IN ('recu', 'en_cours', 'assigne')"),
            'unassigned' => $count("record_state = 'live' AND status IN ('recu', 'en_cours') AND assigned_to = ''"),
            'overdue'    => $count("record_state = 'live' AND due_date IS NOT NULL AND due_date < :d AND status NOT IN ('traite', 'clos', 'archive')", ['d' => $day]),
            'urgent'     => $count("record_state = 'live' AND priority = 'urgente' AND status NOT IN ('traite', 'clos', 'archive')"),
            'trashed'    => $count("record_state = 'trashed'"),
        ];
    }

    /**
     * @param array<string, mixed> $f
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    private function filterSql(DocumentFilter $f, \DateTimeImmutable $today): array
    {
        $where  = ['record_state = :state'];
        $params = ['state' => $f->state];

        if ($f->direction !== '') {
            $where[] = 'direction = :direction';
            $params['direction'] = $f->direction;
        }

        if ($f->status !== '') {
            $where[] = 'status = :status';
            $params['status'] = $f->status;
        }

        if ($f->type !== '') {
            $where[] = 'doc_type = :doc_type';
            $params['doc_type'] = $f->type;
        }

        if ($f->priority !== '') {
            $where[] = 'priority = :priority';
            $params['priority'] = $f->priority;
        }

        if ($f->assignedTo !== '') {
            $where[] = 'assigned_to = :assigned_to';
            $params['assigned_to'] = $f->assignedTo;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f->from) === 1) {
            $where[] = 'received_on >= :from_day';
            $params['from_day'] = $f->from;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f->to) === 1) {
            $where[] = 'received_on <= :to_day';
            $params['to_day'] = $f->to;
        }

        switch ($f->view) {
            case 'open':
                $where[] = "status IN ('recu', 'en_cours', 'assigne')";
                break;
            case 'unassigned':
                $where[] = "status IN ('recu', 'en_cours') AND assigned_to = ''";
                break;
            case 'overdue':
                $where[] = "due_date IS NOT NULL AND due_date < :today_day AND status NOT IN ('traite', 'clos', 'archive')";
                $params['today_day'] = $today->format('Y-m-d');
                break;
            case 'urgent':
                $where[] = "priority = 'urgente' AND status NOT IN ('traite', 'clos', 'archive')";
                break;
        }

        if ($f->search !== '') {
            // One placeholder per column. The connection runs with emulated
            // prepares OFF in the legacy (documents/api/list.php:63-68): a repeated named
            // placeholder fails with HY093 there, so none is repeated here.
            $ors = [];

            // `!` is the escape character: it is declared on every LIKE, because
            // a backslash escape works on MySQL and silently matches nothing on
            // SQLite. Without the escape, a search for "100%" matches every row.
            $needle = '%' . strtr($f->search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';

            foreach (['subject', 'reference', 'party_name', 'party_org', 'tags', 'assigned_name'] as $i => $col) {
                $ors[] = "{$col} LIKE :q{$i} ESCAPE '!'";
                $params["q{$i}"] = $needle;
            }

            $where[] = '(' . implode(' OR ', $ors) . ')';
        }

        return [$where, $params];
    }

    /** @return array<string, mixed> */
    private function params(Document $doc): array
    {
        $f = $doc->fields();

        return [
            'document_id'     => $doc->id,
            'reference'       => $doc->reference,
            'direction'       => $f->direction->value,
            'doc_type'        => $f->type,
            'channel'         => $f->channel->value,
            'subject'         => $f->subject,
            'description'     => $f->description,
            'party_name'      => $f->partyName,
            'party_org'       => $f->partyOrg,
            'party_contact'   => $f->partyContact,
            'department'      => $f->department,
            'assigned_to'     => $f->assignedTo,
            'assigned_name'   => $f->assignedName,
            'doc_date'        => $f->docDate?->format('Y-m-d'),
            'received_on'     => $f->receivedOn->format('Y-m-d'),
            'due_date'        => $f->dueDate?->format('Y-m-d'),
            'closed_at'       => $doc->closedAt()?->format('Y-m-d H:i:s'),
            'priority'        => $f->priority->value,
            'confidential'    => $f->confidential ? 1 : 0,
            'status'          => $f->status->value,
            'requires_reply'  => $f->requiresReply ? 1 : 0,
            'tags'            => $f->tags,
            'note'            => $f->note,
            'recorded_by'     => $doc->recordedBy(),
            'recorded_by_name' => $doc->recordedByName(),
            'record_state'    => $doc->isTrashed() ? 'trashed' : 'live',
            'trashed_at'      => $doc->trashedAt()?->format('Y-m-d H:i:s'),
            'trashed_by'      => $doc->trashedBy(),
            'trash_reason'    => $doc->trashReason(),
            'created_at'      => $doc->createdAt()->format('Y-m-d H:i:s'),
            'updated_at'      => $doc->updatedAt()->format('Y-m-d H:i:s'),
        ];
    }

    /** @param array<string, mixed> $r */
    private function hydrate(array $r): Document
    {
        $at = static fn (?string $v): ?\DateTimeImmutable => $v === null || $v === ''
            ? null
            : new \DateTimeImmutable($v);

        $day = static fn (?string $v): ?\DateTimeImmutable => $v === null || $v === ''
            ? null
            : new \DateTimeImmutable($v . ' 00:00:00');

        try {
            $fields = DocumentFields::of(
                subject:       (string) $r['subject'],
                direction:     Direction::from((string) $r['direction']),
                type:          (string) $r['doc_type'],
                channel:       Channel::from((string) $r['channel']),
                description:   $r['description'] === null ? null : (string) $r['description'],
                partyName:     (string) $r['party_name'],
                partyOrg:      (string) $r['party_org'],
                partyContact:  (string) $r['party_contact'],
                department:    (string) $r['department'],
                assignedTo:    (string) $r['assigned_to'],
                assignedName:  (string) $r['assigned_name'],
                docDate:       $r['doc_date'] === null ? null : (string) $r['doc_date'],
                receivedOn:    (string) $r['received_on'],
                dueDate:       $r['due_date'] === null ? null : (string) $r['due_date'],
                priority:      Priority::from((string) $r['priority']),
                confidential:  (int) $r['confidential'] === 1,
                status:        DocumentStatus::from((string) $r['status']),
                requiresReply: (int) $r['requires_reply'] === 1,
                tags:          (string) $r['tags'],
                note:          $r['note'] === null ? null : (string) $r['note'],
            );
        } catch (\ValueError | \DomainException $e) {
            // A stored value the Domain no longer accepts. Loud, because the
            // alternative is a register that silently shows a made-up status.
            throw new RepositoryException(
                'Une ligne du registre contient une valeur que le domaine ne reconnaît pas.',
                layer: 'repository.documents',
                context: ['document_id' => (string) $r['document_id']],
                previous: $e,
            );
        }

        return Document::reconstitute(
            id:              (string) $r['document_id'],
            reference:       (string) $r['reference'],
            fields:          $fields,
            recordedBy:      (string) $r['recorded_by'],
            recordedByName:  (string) $r['recorded_by_name'],
            trashed:         (string) $r['record_state'] === 'trashed',
            closedAt:        $at($r['closed_at'] === null ? null : (string) $r['closed_at']),
            trashedAt:       $at($r['trashed_at'] === null ? null : (string) $r['trashed_at']),
            trashedBy:       $r['trashed_by'] === null ? null : (string) $r['trashed_by'],
            trashReason:     $r['trash_reason'] === null ? null : (string) $r['trash_reason'],
            createdAt:       new \DateTimeImmutable((string) $r['created_at']),
            updatedAt:       new \DateTimeImmutable((string) $r['updated_at']),
        );
    }

    /** @param array<string, mixed> $params */
    private function write(string $sql, array $params, string $verb): void
    {
        try {
            $this->db->execute($sql, $params);
        } catch (\PDOException $e) {
            if ($verb === 'insert' && (string) $e->getCode() === '23000') {
                throw new IntegrityViolation(
                    'Le registre refuse cette écriture : un identifiant ou un numéro existe déjà.',
                    layer: 'repository.documents',
                    previous: $e,
                );
            }

            throw new RepositoryException(
                "Échec de l’écriture du registre ({$verb}).",
                layer: 'repository.documents',
                previous: $e,
            );
        }
    }

    /** @param array<string, mixed> $params @return array<string, mixed>|null */
    private function read(string $sql, array $params): ?array
    {
        try {
            return $this->db->queryOne($sql, $params);
        } catch (\Throwable $e) {
            throw new RepositoryException(
                'Échec de la lecture du registre.',
                layer: 'repository.documents',
                previous: $e,
            );
        }
    }
}
