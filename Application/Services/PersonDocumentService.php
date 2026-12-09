<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Events\DomainEventCollector;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\LoggerPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\StoragePort;
use Plugins\SchoolDocuments\API\DTO\IncomingFile;
use Plugins\SchoolDocuments\API\DTO\PersonFileView;
use Plugins\SchoolDocuments\API\DTO\ReadableFile;
use Plugins\SchoolDocuments\API\Exceptions\DocumentRefused;
use Plugins\SchoolDocuments\Application\Contracts\OwnerRecognition;
use Plugins\SchoolDocuments\Application\Support\DocumentPresenter;
use Plugins\SchoolDocuments\Application\Support\Identifiers;
use Plugins\SchoolDocuments\Application\Support\IntegrityViolation;
use Plugins\SchoolDocuments\Application\Support\UploadGate;
use Plugins\SchoolDocuments\Domain\Files\StoredFile;
use Plugins\SchoolDocuments\Domain\People\OwnerKind;
use Plugins\SchoolDocuments\Domain\People\PersonDocument;
use Plugins\SchoolDocuments\Domain\Register\Events\DocumentLoggedDomainEvent;
use Plugins\SchoolDocuments\Domain\Shared\Author;
use Plugins\SchoolDocuments\Infrastructure\Persistence\LogRepository;
use Plugins\SchoolDocuments\Infrastructure\Persistence\PersonDocumentRepository;

/**
 * Files on record for a pupil, a teacher or a member of staff.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * WHAT THE LEGACY DID, AND WHAT THIS DOES INSTEAD
 * ════════════════════════════════════════════════════════════════════════════
 *
 * Nothing checked who could read these. The scans sit under `assets/uploads/`,
 * which the web server serves to anyone who has the name
 * (`public/register_student.php:273` writes them there; the legacy documents module
 * says so itself, in `documents/api/save.php:22-24`). Here every read goes
 * through {@see openPersonFile()}, is authorised, and is logged.
 *
 * DELETION IS A CASCADE. `public/delete_teacher.php:16` removes the teacher's row and
 * leaves the files on disk; `public/delete_student.php:30-39` removes the rows by an
 * id of the wrong type and so removes nothing it meant to (docs/PORT.md §5).
 * {@see forgetOwner()} removes a person's rows and their bytes together, and the
 * bytes only after the commit.
 *
 * WHO MAY DO WHAT. Attaching needs an identified author, and the author is
 * always admin or staff by construction. Removing is the administrator's: a
 * birth certificate is not deleted on a clerk's click. The legacy has no rule
 * here at all, so both halves are a decision (docs/PORT.md §7).
 */
final class PersonDocumentService
{
    public function __construct(
        private readonly PersonDocumentRepository $people,
        private readonly LogRepository $log,
        private readonly OwnerRecognition $owners,
        private readonly StoragePort $storage,
        private readonly TransactionManager $transaction,
        private readonly DomainEventCollector $collector,
        private readonly ClockPort $clock,
        private readonly Identifiers $ids,
        private readonly DocumentPresenter $presenter,
        private readonly UploadGate $uploads,
        private readonly DocumentService $documents,
        private readonly LoggerPort $logger,
        private readonly Author $author,
    ) {}

    /** @return list<PersonFileView> */
    public function listFor(OwnerKind $kind, string $ownerId): array
    {
        return array_map(
            fn (PersonDocument $p): PersonFileView => $this->presenter->personView($p),
            $this->people->listFor($kind, trim($ownerId)),
        );
    }

    /**
     * @param list<IncomingFile> $files
     * @return list<PersonFileView>
     */
    public function attach(OwnerKind $kind, string $ownerId, array $files): array
    {
        $ownerId = trim($ownerId);

        if ($this->owners->isOnRoll($kind, $ownerId) === false) {
            throw DocumentRefused::invalid('Ce propriétaire est inconnu ou inactif.', ['field' => 'owner_id']);
        }

        $prepared = $this->uploads->prepare($files);
        $now      = $this->clock->now();
        $written  = [];

        try {
            $rows = $this->unit(function () use ($kind, $ownerId, $prepared, $now, &$written): array {
                $rows = [];

                foreach ($prepared as $p) {
                    $key = $this->storage->storeStream(
                        $p['stream'],
                        $this->ids->storageName($p['ext']),
                        'personnes/' . $kind->value,
                        'private',
                    );
                    $written[] = $key;

                    $row = PersonDocument::attach(
                        id:           $this->ids->handle('PER'),
                        owner:        $kind,
                        ownerId:      $ownerId,
                        storedName:   $key,
                        originalName: $p['name'],
                        mime:         $p['mime'],
                        size:         $p['size'],
                        uploadedBy:   $this->author->id,
                        at:           $now,
                    );

                    $this->people->insert($row);
                    $this->recordLine($row->id, 'created', 'Pièce ajoutée au dossier', $now);
                    $rows[] = $row;
                }

                return $rows;
            });
        } catch (\Throwable $e) {
            $this->removeObjects($written);

            throw $e;
        }

        return array_map(fn (PersonDocument $p): PersonFileView => $this->presenter->personView($p), $rows);
    }

    /** @param string|null $rangeHeader see {@see DocumentService::openFile()} */
    public function open(string $fileId, ?string $rangeHeader = null): ReadableFile
    {
        $row = $this->people->find($fileId)
            ?? throw DocumentRefused::notFound('Introuvable');

        $stored = new StoredFile(
            fileId:       $row->id,
            documentId:   $row->id,
            storedName:   $row->storedName,
            originalName: $row->originalName,
            mime:         $row->mime,
            sizeBytes:    $row->size,
            uploadedBy:   $row->uploadedBy,
            createdAt:    $row->createdAt->format('Y-m-d H:i:s'),
        );

        return $this->documents->serve(
            $stored,
            $rangeHeader,
            function () use ($row): void {
                $now = $this->clock->now();

                $this->unit(function () use ($row, $now): void {
                    $this->recordLine($row->id, 'read', 'Fichier consulté', $now, $row->id);
                });
            },
        );
    }

    public function remove(string $fileId): void
    {
        $this->requireAdministrator();

        $now = $this->clock->now();

        $key = $this->unit(function () use ($fileId, $now): string {
            $row = $this->people->find($fileId)
                ?? throw DocumentRefused::notFound('Introuvable');

            $this->recordLine($row->id, 'removed', 'Pièce retirée du dossier', $now);
            $this->people->delete($row->id);

            return $row->storedName;
        });

        $this->removeObjects([$key]);
    }

    /** Every file for a person who has been deleted elsewhere. Returns the count removed. */
    public function forgetOwner(OwnerKind $kind, string $ownerId): int
    {
        $this->requireAdministrator();

        $ownerId = trim($ownerId);
        $now     = $this->clock->now();

        $keys = $this->unit(function () use ($kind, $ownerId, $now): array {
            $keys = [];

            foreach ($this->people->listFor($kind, $ownerId) as $row) {
                $this->recordLine($row->id, 'removed', 'Dossier de la personne supprimé', $now);
                $this->people->delete($row->id);
                $keys[] = $row->storedName;
            }

            return $keys;
        });

        $this->removeObjects($keys);

        return count($keys);
    }

    private function recordLine(string $documentId, string $action, string $detail, \DateTimeImmutable $at, string $to = ''): void
    {
        $event = new DocumentLoggedDomainEvent(
            documentId: $documentId,
            action:     $action,
            detail:     $detail,
            from:       '',
            to:         $to,
            by:         $this->author,
            occurredAt: $at,
        );

        $this->collector->collect($event);
        $this->log->append($event);
    }

    private function requireAdministrator(): void
    {
        if (!$this->author->isAdministrator()) {
            throw DocumentRefused::notAllowed("Réservé à l'administration principale.");
        }
    }

    private function removeObjects(array $keys): void
    {
        foreach ($keys as $key) {
            try {
                $this->storage->delete($key);
            } catch (\Throwable $e) {
                $this->logger->error('documents.storage_delete_failed', ['exception' => $e::class]);
            }
        }
    }

    /**
     * The same transaction discipline as {@see DocumentService}: begin, run,
     * commit, release; on failure roll back, discard, and translate.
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

            if ($e instanceof IntegrityViolation) {
                throw DocumentRefused::conflict('Ce fichier vient d’être enregistré. Réessayez.', 'documents.reference_taken');
            }

            throw $e;
        }
    }
}
