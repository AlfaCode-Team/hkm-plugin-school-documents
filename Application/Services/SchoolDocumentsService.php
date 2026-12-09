<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Application\Services;

use Plugins\SchoolDocuments\API\Contracts\SchoolDocumentsContract;
use Plugins\SchoolDocuments\API\DTO\DocumentFilter;
use Plugins\SchoolDocuments\API\DTO\DocumentView;
use Plugins\SchoolDocuments\API\DTO\FileView;
use Plugins\SchoolDocuments\API\DTO\IncomingFile;
use Plugins\SchoolDocuments\API\DTO\PersonFileView;
use Plugins\SchoolDocuments\API\DTO\ReadableFile;
use Plugins\SchoolDocuments\API\DTO\RegisterDocumentCommand;
use Plugins\SchoolDocuments\API\DTO\RegisterPageView;
use Plugins\SchoolDocuments\API\Exceptions\DocumentRefused;
use Plugins\SchoolDocuments\Domain\People\OwnerKind;

/**
 * The published contract, implemented by delegation.
 *
 * It holds no logic of its own. The register is {@see DocumentService}; person
 * documents are {@see PersonDocumentService}; the health report is
 * {@see DataQualityService}. Splitting them keeps each rule in one place, and
 * this class keeps the contract's surface in one place.
 *
 * Bound per request in `Provider::register()`, so every service it holds was
 * constructed with the signed-in author.
 */
final class SchoolDocumentsService implements SchoolDocumentsContract
{
    public function __construct(
        private readonly DocumentService $documents,
        private readonly PersonDocumentService $people,
        private readonly DataQualityService $quality,
    ) {}

    public function register(RegisterDocumentCommand $command, array $files = []): DocumentView
    {
        return $this->documents->register($command, $files);
    }

    public function updateDocument(string $id, RegisterDocumentCommand $command): DocumentView
    {
        return $this->documents->update($id, $command);
    }

    public function changeStatus(string $id, string $status): DocumentView
    {
        return $this->documents->changeStatus($id, $status);
    }

    public function assign(string $id, string $staffId): DocumentView
    {
        return $this->documents->assign($id, $staffId);
    }

    public function addNote(string $id, string $text): DocumentView
    {
        return $this->documents->addNote($id, $text);
    }

    public function trash(string $id, string $reason): DocumentView
    {
        return $this->documents->trash($id, $reason);
    }

    public function restore(string $id): DocumentView
    {
        return $this->documents->restore($id);
    }

    public function purge(string $id): void
    {
        $this->documents->purge($id);
    }

    public function attachFiles(string $id, array $files): array
    {
        return $this->documents->attachFiles($id, $files);
    }

    public function documentOf(string $id): ?DocumentView
    {
        return $this->documents->documentOf($id);
    }

    public function listDocuments(DocumentFilter $filter): RegisterPageView
    {
        return $this->documents->listDocuments($filter);
    }

    public function openFile(string $fileId, ?string $rangeHeader = null): ReadableFile
    {
        return $this->documents->openFile($fileId, $rangeHeader);
    }

    public function personFilesOf(string $ownerKind, string $ownerId): array
    {
        return $this->people->listFor($this->kind($ownerKind), $ownerId);
    }

    public function attachPersonFiles(string $ownerKind, string $ownerId, array $files): array
    {
        return $this->people->attach($this->kind($ownerKind), $ownerId, $files);
    }

    public function openPersonFile(string $fileId, ?string $rangeHeader = null): ReadableFile
    {
        return $this->people->open($fileId, $rangeHeader);
    }

    public function removePersonFile(string $fileId): void
    {
        $this->people->remove($fileId);
    }

    public function forgetOwner(string $ownerKind, string $ownerId): int
    {
        return $this->people->forgetOwner($this->kind($ownerKind), $ownerId);
    }

    public function dataQualityReport(): array
    {
        return $this->quality->report();
    }

    private function kind(string $raw): OwnerKind
    {
        return OwnerKind::tryFrom(trim($raw))
            ?? throw DocumentRefused::invalid('Type de personne inconnu (élève, enseignant ou personnel).', ['field' => 'owner_kind']);
    }
}
