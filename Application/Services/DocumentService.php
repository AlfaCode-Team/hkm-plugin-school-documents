<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Events\DomainEventCollector;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\LoggerPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\RangeReadableStorage;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\StoragePort;
use Plugins\SchoolDocuments\API\DTO\DocumentFilter;
use Plugins\SchoolDocuments\API\DTO\DocumentView;
use Plugins\SchoolDocuments\API\DTO\FileView;
use Plugins\SchoolDocuments\API\DTO\IncomingFile;
use Plugins\SchoolDocuments\API\DTO\ReadableFile;
use Plugins\SchoolDocuments\API\DTO\RegisterDocumentCommand;
use Plugins\SchoolDocuments\API\DTO\RegisterPageView;
use Plugins\SchoolDocuments\API\Exceptions\DocumentRefused;
use Plugins\SchoolDocuments\Application\Contracts\StaffRecognition;
use Plugins\SchoolDocuments\Application\Support\DocumentPresenter;
use Plugins\SchoolDocuments\Application\Support\Identifiers;
use Plugins\SchoolDocuments\Application\Support\IntegrityViolation;
use Plugins\SchoolDocuments\Application\Support\UploadGate;
use Plugins\SchoolDocuments\Domain\Files\AttachmentPolicy;
use Plugins\SchoolDocuments\Domain\Files\ByteRange;
use Plugins\SchoolDocuments\Domain\Files\StoredFile;
use Plugins\SchoolDocuments\Domain\Register\Access;
use Plugins\SchoolDocuments\Domain\Register\Channel;
use Plugins\SchoolDocuments\Domain\Register\Direction;
use Plugins\SchoolDocuments\Domain\Register\Document;
use Plugins\SchoolDocuments\Domain\Register\DocumentFields;
use Plugins\SchoolDocuments\Domain\Register\DocumentStatus;
use Plugins\SchoolDocuments\Domain\Register\Priority;
use Plugins\SchoolDocuments\Domain\Register\Reference;
use Plugins\SchoolDocuments\Domain\Shared\Author;
use Plugins\SchoolDocuments\Infrastructure\Persistence\CounterRepository;
use Plugins\SchoolDocuments\Infrastructure\Persistence\DocumentRepository;
use Plugins\SchoolDocuments\Infrastructure\Persistence\FileRepository;
use Plugins\SchoolDocuments\Infrastructure\Persistence\LogRepository;

/**
 * The register of letters, bills and circulars — `documents/api/save.php`,
 * `action.php`, `file.php`, `detail.php` and `list.php`, as one service.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * ONE RULE PER ACTION, IN ONE PLACE
 * ════════════════════════════════════════════════════════════════════════════
 *
 * Each method below does the same four things in the same order: load the row
 * LOCKED, decide whether the author may act on it (403) and whether the state
 * allows it (409), change the entity, then write the row and its history in one
 * transaction. The entity repeats the state checks as an invariant; the service
 * answers the client, so a refusal is a 409 rather than a 422 that says "fix
 * your payload" about a payload that is fine.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * FILES ARE WRITTEN IN THE TRANSACTION, AND REMOVED IF IT FAILS
 * ════════════════════════════════════════════════════════════════════════════
 *
 * The legacy writes each scan to disk (`documents/api/save.php:241`) inside the transaction
 * but outside its rollback: a failed commit leaves the bytes behind with no row
 * pointing at them. Here a failure removes what was written before the error is
 * rethrown. The data-quality report counts what slipped past that.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * A READ IS LOGGED BEFORE THE BYTES LEAVE
 * ════════════════════════════════════════════════════════════════════════════
 *
 * {@see openFile()} writes the access-log line and COMMITS it, and only then
 * opens the stream. If the line cannot be written the file is not opened and the
 * request answers 503. The legacy's `file.php` writes nothing, so it has no
 * such decision to make; the reason for making it here is in `docs/PORT.md` §3.
 */
final class DocumentService
{
    public function __construct(
        private readonly DocumentRepository $documents,
        private readonly FileRepository $files,
        private readonly LogRepository $log,
        private readonly CounterRepository $counters,
        private readonly StaffRecognition $staff,
        private readonly StoragePort $storage,
        private readonly TransactionManager $transaction,
        private readonly DomainEventCollector $collector,
        private readonly ClockPort $clock,
        private readonly Identifiers $ids,
        private readonly DocumentPresenter $presenter,
        private readonly UploadGate $uploads,
        private readonly LoggerPort $logger,
        private readonly Author $author,
    ) {}

    // ── Register, edit ──────────────────────────────────────────────────────

    /** @param list<IncomingFile> $files */
    public function register(RegisterDocumentCommand $command, array $files = []): DocumentView
    {
        $now      = $this->clock->now();
        $fields   = $this->fieldsFrom($command, null, $now);
        $prepared = $this->uploads->prepare($files);
        $written  = [];

        try {
            $result = $this->unit(function () use ($fields, $prepared, $now, &$written): array {
                $year      = (int) $now->format('Y');
                $number    = $this->counters->allocate($year, $fields->direction);
                $reference = Reference::of($fields->direction, $year, $number)->value;
                $id        = $this->ids->handle('DOC');

                $doc = Document::register($id, $reference, $fields, $this->author, $now);

                $this->documents->insert($doc);
                $this->persist($doc->releaseEvents());

                $fileRows = $this->attachInTransaction($doc, $prepared, $now, $written);

                return [$doc, $fileRows];
            });
        } catch (\Throwable $e) {
            $this->removeObjects($written);

            throw $e;
        }

        [$doc, $fileRows] = $result;

        return $this->presenter->view($doc, $fileRows, null, $this->author, $now);
    }

    public function update(string $id, RegisterDocumentCommand $command): DocumentView
    {
        $now = $this->clock->now();

        $doc = $this->unit(function () use ($id, $command, $now): Document {
            $doc = $this->lockedOrNotFound($id);
            $this->requireMayAct($doc);
            $this->requireLive($doc);

            $fields = $this->fieldsFrom($command, $doc->fields(), $now);
            $doc->edit($fields, $this->author, $now);

            $this->documents->update($doc);
            $this->persist($doc->releaseEvents());

            return $doc;
        });

        return $this->presenter->view($doc, $this->files->listFor($id), null, $this->author, $now);
    }

    public function changeStatus(string $id, string $status): DocumentView
    {
        $to  = $this->enumOf(DocumentStatus::class, $status, 'status');
        $now = $this->clock->now();

        $doc = $this->unit(function () use ($id, $to, $now): Document {
            $doc = $this->lockedOrNotFound($id);
            $this->requireMayAct($doc);
            $this->requireLive($doc);

            if ($doc->changeStatus($to, $this->author, $now)) {
                $this->documents->update($doc);
            }

            $this->persist($doc->releaseEvents());

            return $doc;
        });

        return $this->presenter->view($doc, $this->files->listFor($id), null, $this->author, $now);
    }

    public function assign(string $id, string $staffId): DocumentView
    {
        $staffId = trim($staffId);
        $name    = $this->assigneeName($staffId);
        $now     = $this->clock->now();

        $doc = $this->unit(function () use ($id, $staffId, $name, $now): Document {
            $doc = $this->lockedOrNotFound($id);
            $this->requireMayAct($doc);
            $this->requireLive($doc);

            $doc->assign($staffId, $name, $this->author, $now);

            $this->documents->update($doc);
            $this->persist($doc->releaseEvents());

            return $doc;
        });

        return $this->presenter->view($doc, $this->files->listFor($id), null, $this->author, $now);
    }

    public function addNote(string $id, string $text): DocumentView
    {
        $now = $this->clock->now();

        $doc = $this->unit(function () use ($id, $text, $now): Document {
            $doc = $this->lockedOrNotFound($id);
            $this->requireMayAct($doc);
            $this->requireLive($doc);

            $doc->addNote($text, $this->author, $now);
            $this->persist($doc->releaseEvents());

            return $doc;
        });

        return $this->presenter->view($doc, $this->files->listFor($id), null, $this->author, $now);
    }

    public function trash(string $id, string $reason): DocumentView
    {
        $now = $this->clock->now();

        $doc = $this->unit(function () use ($id, $reason, $now): Document {
            $doc = $this->lockedOrNotFound($id);
            $this->requireMayAct($doc);

            if ($doc->isTrashed()) {
                throw DocumentRefused::conflict('Document déjà dans la corbeille.', 'documents.already_trashed');
            }

            $doc->trash($reason, $this->author, $now);

            $this->documents->update($doc);
            $this->persist($doc->releaseEvents());

            return $doc;
        });

        return $this->presenter->view($doc, $this->files->listFor($id), null, $this->author, $now);
    }

    public function restore(string $id): DocumentView
    {
        $now = $this->clock->now();

        $doc = $this->unit(function () use ($id, $now): Document {
            $doc = $this->lockedOrNotFound($id);
            $this->requireMayAct($doc);

            if (!$doc->isTrashed()) {
                throw DocumentRefused::notFound('Document introuvable dans la corbeille.');
            }

            $doc->restore($this->author, $now);

            $this->documents->update($doc);
            $this->persist($doc->releaseEvents());

            return $doc;
        });

        return $this->presenter->view($doc, $this->files->listFor($id), null, $this->author, $now);
    }

    /**
     * Destroy a binned document, its scans, and its row. Administrator only.
     *
     * The bytes are removed AFTER the commit. The legacy removes them first
     * (`documents/api/action.php:166-174`), so a failed delete leaves a row whose scan is gone
     * and a `file` line that still promises it.
     */
    public function purge(string $id): void
    {
        if (!$this->author->isAdministrator()) {
            throw DocumentRefused::notAllowed("Réservé à l'administration principale.");
        }

        $now = $this->clock->now();

        $keys = $this->unit(function () use ($id, $now): array {
            $doc = $this->lockedOrNotFound($id);

            if (!$doc->isTrashed()) {
                throw DocumentRefused::invalid('Seul un document déjà dans la corbeille peut être détruit.');
            }

            $doc->purge($this->author, $now);
            $this->persist($doc->releaseEvents());

            $keys = $this->files->deleteFor($id);
            $this->documents->delete($id);

            return $keys;
        });

        $this->removeObjects($keys);
    }

    /** @param list<IncomingFile> $files @return list<FileView> */
    public function attachFiles(string $id, array $files): array
    {
        $prepared = $this->uploads->prepare($files);
        $now      = $this->clock->now();
        $written  = [];

        try {
            $rows = $this->unit(function () use ($id, $prepared, $now, &$written): array {
                $doc = $this->lockedOrNotFound($id);
                $this->requireMayAct($doc);
                $this->requireLive($doc);

                $fileRows = $this->attachInTransaction($doc, $prepared, $now, $written);
                $this->documents->update($doc);
                $this->persist($doc->releaseEvents());

                return $fileRows;
            });
        } catch (\Throwable $e) {
            $this->removeObjects($written);

            throw $e;
        }

        return array_map(fn (StoredFile $f): FileView => $this->presenter->fileView($f), $rows);
    }

    // ── Reads ───────────────────────────────────────────────────────────────

    public function documentOf(string $id): ?DocumentView
    {
        $doc = $this->documents->find($id);

        if ($doc === null) {
            return null;
        }

        return $this->presenter->view(
            $doc,
            $this->files->listFor($id),
            $this->log->entriesOf($id),
            $this->author,
            $this->clock->now(),
        );
    }

    public function listDocuments(DocumentFilter $filter): RegisterPageView
    {
        $today = $this->clock->now();
        $rows  = [];

        // One count per row: N+1, bounded by the 500-row clamp. Documented in docs/PORT.md §10.
        foreach ($this->documents->page($filter, $today) as $doc) {
            $rows[] = $this->presenter->view($doc, [], null, $this->author, $today, $this->files->countFor($doc->id));
        }

        return new RegisterPageView(
            documents: $rows,
            summary:   $this->documents->summary($today),
            total:     $this->documents->countMatching($filter, $today),
            offset:    DocumentFilter::clampOffset($filter->offset),
            limit:     DocumentFilter::clampLimit($filter->limit),
        );
    }

    /**
     * Authorise, log, then open a scan. See the class docblock.
     *
     * @param string|null $rangeHeader a raw `Range` header, or null for the whole file
     */
    public function openFile(string $fileId, ?string $rangeHeader = null): ReadableFile
    {
        $file = $this->files->find($fileId)
            ?? throw DocumentRefused::notFound('Introuvable');

        $doc = $this->documents->find($file->documentId)
            ?? throw DocumentRefused::notFound('Document introuvable.');

        if (!Access::mayReadFiles($doc, $this->author)) {
            throw DocumentRefused::notAllowed('Document confidentiel');
        }

        return $this->serve(
            $file,
            $rangeHeader,
            function () use ($doc, $fileId): void {
                $now = $this->clock->now();

                $this->unit(function () use ($doc, $fileId, $now): void {
                    $doc->recordRead($fileId, $this->author, $now);
                    $this->persist($doc->releaseEvents());
                });
            },
        );
    }

    /**
     * Shared by the register and by person documents: check the bytes exist,
     * record the read, then describe the stream. Returns what the controller
     * needs to send it.
     *
     * @param \Closure():void $recordRead
     */
    public function serve(StoredFile $file, ?string $rangeHeader, \Closure $recordRead): ReadableFile
    {
        if (!$this->storage->exists($file->storedName)) {
            throw DocumentRefused::notFound('Fichier absent du stockage.');
        }

        try {
            $recordRead();
        } catch (DocumentRefused $e) {
            throw $e;
        } catch (\Throwable $e) {
            // The class name only: a message may carry SQL, and SQL may carry a value.
            $this->logger->error('documents.read_log_failed', ['exception' => $e::class]);

            throw DocumentRefused::unavailable(
                'Le journal d’accès ne peut pas être écrit : le fichier n’est pas ouvert.',
            );
        }

        return $this->stream($file, $rangeHeader);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * Describe the stream for a stored file. A range is honoured only when the
     * bound storage can serve one (`RangeReadableStorage`); otherwise the whole
     * object is opened, and the caller is told so (`partial = false`).
     */
    private function stream(StoredFile $file, ?string $rangeHeader): ReadableFile
    {
        $inline = AttachmentPolicy::isInline($file->mime);

        if ($this->storage instanceof RangeReadableStorage) {
            $total = $this->storage->size($file->storedName);
            $range = ByteRange::parse($rangeHeader, $total);

            if ($range !== null) {
                return new ReadableFile(
                    stream:       $this->storage->readRange($file->storedName, $range->start, $range->length()),
                    mime:         $file->mime,
                    downloadName: UploadGate::cleanName($file->originalName),
                    total:        $total,
                    length:       $range->length(),
                    start:        $range->start,
                    partial:      true,
                    inline:       $inline,
                );
            }

            return new ReadableFile(
                stream:       $this->storage->readStream($file->storedName),
                mime:         $file->mime,
                downloadName: UploadGate::cleanName($file->originalName),
                total:        $total,
                length:       $total,
                start:        0,
                partial:      false,
                inline:       $inline,
            );
        }

        return new ReadableFile(
            stream:       $this->storage->readStream($file->storedName),
            mime:         $file->mime,
            downloadName: UploadGate::cleanName($file->originalName),
            total:        $file->sizeBytes,
            length:       $file->sizeBytes,
            start:        0,
            partial:      false,
            inline:       $inline,
        );
    }

    /**
     * Store the bytes of each prepared file and record its row, inside the
     * caller's transaction. Returns the rows; appends each storage key to
     * `$written` so a failure can remove them.
     *
     * @param list<array{stream: mixed, mime: string, ext: string, size: int, name: string}> $prepared
     * @param list<string> $written
     * @return list<StoredFile>
     */
    private function attachInTransaction(Document $doc, array $prepared, \DateTimeImmutable $now, array &$written): array
    {
        $rows = [];

        foreach ($prepared as $p) {
            $key = $this->storage->storeStream($p['stream'], $this->ids->storageName($p['ext']), 'documents', 'private');
            $written[] = $key;

            $row = new StoredFile(
                fileId:       $this->ids->handle('FIL'),
                documentId:   $doc->id,
                storedName:   $key,
                originalName: $p['name'],
                mime:         $p['mime'],
                sizeBytes:    $p['size'],
                uploadedBy:   $this->author->id,
                createdAt:    $now->format('Y-m-d H:i:s'),
            );

            $this->files->insert($row);
            $rows[] = $row;
        }

        if ($rows !== []) {
            $doc->recordAttachments(count($rows), $this->author, $now);
            $this->persist($doc->releaseEvents());
        }

        return $rows;
    }

    private function removeObjects(array $keys): void
    {
        foreach ($keys as $key) {
            try {
                $this->storage->delete($key);
            } catch (\Throwable $e) {
                // A key is never logged: it is the storage's own name for a scan.
                $this->logger->error('documents.storage_delete_failed', ['exception' => $e::class]);
            }
        }
    }

    /** @return string the assignee's name, '' when no catalogue can say */
    private function assigneeName(string $staffId): string
    {
        if ($staffId === '') {
            return '';
        }

        if ($this->staff->isActive($staffId) === false) {
            throw DocumentRefused::invalid('Destinataire interne introuvable ou inactif.', ['field' => 'assigned_to']);
        }

        return $this->staff->nameOf($staffId) ?? '';
    }

    private function fieldsFrom(RegisterDocumentCommand $c, ?DocumentFields $current, \DateTimeImmutable $now): DocumentFields
    {
        try {
            return DocumentFields::of(
                subject:       $c->subject,
                direction:     $this->enumOf(Direction::class, $c->direction, 'direction'),
                type:          $c->docType,
                channel:       $this->enumOf(Channel::class, $c->channel, 'channel'),
                description:   $c->description,
                partyName:     $c->partyName,
                partyOrg:      $c->partyOrg,
                partyContact:  $c->partyContact,
                department:    $c->department,
                assignedTo:    $c->assignedTo,
                assignedName:  $this->assigneeName($c->assignedTo),
                docDate:       $c->docDate,
                // Blank on an edit keeps the day it arrived. The legacy overwrote it
                // with today (documents/api/save.php:129), so editing a letter a week later moved it.
                receivedOn:    ($c->receivedOn ?? '') !== '' ? $c->receivedOn : ($current?->receivedOn->format('Y-m-d') ?? $now->format('Y-m-d')),
                dueDate:       $c->dueDate,
                priority:      $this->enumOf(Priority::class, $c->priority, 'priority'),
                confidential:  $c->confidential,
                status:        $this->enumOf(DocumentStatus::class, $c->status, 'status'),
                requiresReply: $c->requiresReply,
                tags:          $c->tags,
                note:          $c->note,
            );
        } catch (\DomainException $e) {
            throw DocumentRefused::invalid($e->getMessage());
        }
    }

    /**
     * @template T of \BackedEnum
     * @param class-string<T> $enum
     * @return T
     */
    private function enumOf(string $enum, string $raw, string $field): \BackedEnum
    {
        $value = $enum::tryFrom(trim($raw));

        if ($value === null) {
            throw DocumentRefused::invalid("Valeur inconnue pour le champ « {$field} ».", ['field' => $field]);
        }

        return $value;
    }

    private function lockedOrNotFound(string $id): Document
    {
        return $this->documents->findForUpdate($id)
            ?? throw DocumentRefused::notFound('Document introuvable.');
    }

    private function requireMayAct(Document $doc): void
    {
        if (!Access::mayAct($doc, $this->author)) {
            throw DocumentRefused::notAllowed('Document confidentiel — action réservée à la direction.');
        }
    }

    private function requireLive(Document $doc): void
    {
        if ($doc->isTrashed()) {
            throw DocumentRefused::conflict('Document dans la corbeille : restaurez-le avant de le modifier.', 'documents.trashed');
        }
    }

    /** @param list<\Plugins\SchoolDocuments\Domain\Register\Events\DocumentLoggedDomainEvent> $events */
    private function persist(array $events): void
    {
        foreach ($events as $event) {
            $this->collector->collect($event);
            $this->log->append($event);
        }
    }

    /**
     * Begin, run, commit, release the buffer. On ANY failure: roll back, discard
     * the buffer, and translate what the caller is allowed to see.
     *
     * @template T
     * @param \Closure():T $work
     * @return T
     */
    private function unit(\Closure $work): mixed
    {
        $this->collector->beginCollection();
        $this->transaction->begin();

        try {
            $result = $work();

            $this->transaction->commit();
            $this->collector->release();

            return $result;
        } catch (\Throwable $e) {
            $this->transaction->rollback();
            $this->collector->discard();

            throw $this->translate($e);
        }
    }

    private function translate(\Throwable $e): \Throwable
    {
        if ($e instanceof DocumentRefused) {
            return $e;
        }

        if ($e instanceof IntegrityViolation) {
            return DocumentRefused::conflict(
                'Ce numéro de référence vient d’être attribué. Réessayez.',
                'documents.reference_taken',
            );
        }

        if ($e instanceof \DomainException || $e instanceof \InvalidArgumentException) {
            return DocumentRefused::invalid($e->getMessage());
        }

        return $e;
    }

}
