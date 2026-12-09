<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\API\Contracts;

use Plugins\SchoolDocuments\API\DTO\DocumentFilter;
use Plugins\SchoolDocuments\API\DTO\DocumentView;
use Plugins\SchoolDocuments\API\DTO\FileView;
use Plugins\SchoolDocuments\API\DTO\IncomingFile;
use Plugins\SchoolDocuments\API\DTO\PersonFileView;
use Plugins\SchoolDocuments\API\DTO\ReadableFile;
use Plugins\SchoolDocuments\API\DTO\RegisterPageView;
use Plugins\SchoolDocuments\API\DTO\RegisterDocumentCommand;

/**
 * Published contract for `school.documents`.
 *
 * Two registers of documents in one place, which the legacy keeps apart on
 * purpose and so does this contract:
 *
 *   — THE REGISTER of letters, bills and circulars, with a reference number,
 *     a workflow, a bin and a history (`school_documents`).
 *   — PERSON DOCUMENTS, the files on record for a pupil, a teacher or a member
 *     of staff (`person_documents`). No number, no workflow.
 *
 * The author of every call is the signed-in person, bound once per request by
 * `Provider::register()`. No method takes an actor argument, so a caller cannot
 * name somebody else as the one who acted.
 *
 * @see docs/PORT.md for what each method refuses and why.
 */
interface SchoolDocumentsContract
{
    // ── The register ────────────────────────────────────────────────────────

    /**
     * Register a new document. Files may be attached in the same call, as the
     * legacy's save.php does; they are stored in the same transaction.
     *
     * @param list<IncomingFile> $files
     */
    public function register(RegisterDocumentCommand $command, array $files = []): DocumentView;

    /** Replace the editable fields. The reference and the id never change. */
    public function updateDocument(string $id, RegisterDocumentCommand $command): DocumentView;

    /** Move the document along the workflow. `$status` is one of the six values. */
    public function changeStatus(string $id, string $status): DocumentView;

    /** Hand the document to a staff member; an empty id takes the assignment back. */
    public function assign(string $id, string $staffId): DocumentView;

    /** A dated remark in the history. Changes no column. */
    public function addNote(string $id, string $text): DocumentView;

    /** Move to the bin. The reason is required. */
    public function trash(string $id, string $reason): DocumentView;

    /** Bring a binned document back. */
    public function restore(string $id): DocumentView;

    /** Destroy a binned document and its files. Administrator only. */
    public function purge(string $id): void;

    /**
     * Attach files to an existing document.
     *
     * @param list<IncomingFile> $files
     * @return list<FileView>
     */
    public function attachFiles(string $id, array $files): array;

    /** One document, with its files and its full history. Null when absent. */
    public function documentOf(string $id): ?DocumentView;

    /** The register's first page and its headline figures. */
    public function listDocuments(DocumentFilter $filter): RegisterPageView;

    /**
     * Open a scan for reading. The read is recorded in the access log FIRST; if
     * that cannot be written the scan is not opened.
     *
     * @param string|null $rangeHeader a raw `Range` header, or null for the whole file
     */
    public function openFile(string $fileId, ?string $rangeHeader = null): ReadableFile;

    // ── Person documents ───────────────────────────────────────────────────

    /** @return list<PersonFileView> */
    public function personFilesOf(string $ownerKind, string $ownerId): array;

    /**
     * @param list<IncomingFile> $files
     * @return list<PersonFileView>
     */
    public function attachPersonFiles(string $ownerKind, string $ownerId, array $files): array;

    /** @param string|null $rangeHeader see {@see openFile()} */
    public function openPersonFile(string $fileId, ?string $rangeHeader = null): ReadableFile;

    /** Remove one person's file. Administrator only. */
    public function removePersonFile(string $fileId): void;

    /**
     * Remove every file on record for a person who has been deleted elsewhere.
     * Returns how many were removed. Administrator only.
     */
    public function forgetOwner(string $ownerKind, string $ownerId): int;

    // ── Health ──────────────────────────────────────────────────────────────

    /**
     * Counts of data that is wrong or cannot be verified. A clean database
     * returns an empty array: zeroes are omitted.
     *
     * @return array<string, int|bool>
     */
    public function dataQualityReport(): array;
}
