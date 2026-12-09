<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Application\Support;

use Plugins\SchoolDocuments\API\DTO\DocumentView;
use Plugins\SchoolDocuments\API\DTO\FileView;
use Plugins\SchoolDocuments\API\DTO\PersonFileView;
use Plugins\SchoolDocuments\Domain\Files\StoredFile;
use Plugins\SchoolDocuments\Domain\People\PersonDocument;
use Plugins\SchoolDocuments\Domain\Register\Access;
use Plugins\SchoolDocuments\Domain\Register\Document;
use Plugins\SchoolDocuments\Domain\Shared\Author;

/**
 * Turns the domain into the shapes that leave the service.
 *
 * REDACTION HAPPENS HERE, WHERE THE ROW LEAVES, so no caller can forget it.
 * `documents/api/_guard.php:87-97` blanks a confidential document's description, note, party
 * contact and files for a non-administrator. Two more things are blanked here
 * that the legacy did not blank:
 *
 *   — the history's `note` and `trashed` lines. `documents/api/detail.php:39-41` says the
 *     history "is never redacted", and that is right for who was told what and
 *     when. It is wrong for the TEXT of a note on a confidential letter, which
 *     a non-administrator could not have read on the letter itself.
 *   — the reason a confidential letter was binned, for the same reason.
 *
 * Who did what, when, and to what status stays visible, so the trail still
 * reads. Only the sentences a clerk was never meant to see are removed.
 */
final class DocumentPresenter
{
    /**
     * @param list<StoredFile> $files
     * @param list<array<string, mixed>>|null $log
     */
    public function view(
        Document $doc,
        array $files,
        ?array $log,
        Author $by,
        \DateTimeImmutable $today,
        ?int $fileCount = null,
    ): DocumentView {
        $f        = $doc->fields();
        $redacted = !Access::mayReadContents($doc, $by);

        $row = [
            'document_id'      => $doc->id,
            'reference'        => $doc->reference,
            'direction'        => $f->direction->value,
            'doc_type'         => $f->type,
            'channel'          => $f->channel->value,
            'subject'          => $f->subject,
            'description'      => $redacted ? null : $f->description,
            'party_name'       => $f->partyName,
            'party_org'        => $f->partyOrg,
            'party_contact'    => $redacted ? '' : $f->partyContact,
            'department'       => $f->department,
            'assigned_to'      => $f->assignedTo,
            'assigned_name'    => $f->assignedName,
            'doc_date'         => $f->docDate?->format('Y-m-d'),
            'received_on'      => $f->receivedOn->format('Y-m-d'),
            'due_date'         => $f->dueDate?->format('Y-m-d'),
            'closed_at'        => $doc->closedAt()?->format('Y-m-d H:i:s'),
            'priority'         => $f->priority->value,
            'confidential'     => $f->confidential ? 1 : 0,
            'status'           => $f->status->value,
            'status_label'     => $f->status->label(),
            'requires_reply'   => $f->requiresReply ? 1 : 0,
            'tags'             => $f->tags,
            'note'             => $redacted ? null : $f->note,
            'recorded_by_name' => $doc->recordedByName(),
            'record_state'     => $doc->isTrashed() ? 'trashed' : 'live',
            'trashed_at'       => $doc->trashedAt()?->format('Y-m-d H:i:s'),
            'trash_reason'     => $redacted ? null : $doc->trashReason(),
            'created_at'       => $doc->createdAt()->format('Y-m-d H:i:s'),
            'updated_at'       => $doc->updatedAt()->format('Y-m-d H:i:s'),
            'is_overdue'       => $doc->isOverdue($today) ? 1 : 0,
            'file_count'       => $fileCount ?? count($files),
            'redacted'         => $redacted ? 1 : 0,
        ];

        $fileViews = $redacted ? [] : array_map(
            fn (StoredFile $file): array => $this->fileView($file)->toArray(),
            $files,
        );

        return new DocumentView(
            id:       $doc->id,
            reference: $doc->reference,
            status:   $f->status->value,
            redacted: $redacted,
            row:      $row,
            files:    $fileViews,
            log:      $log === null ? null : $this->history($log, $redacted),
        );
    }

    public function fileView(StoredFile $f): FileView
    {
        return new FileView(
            fileId:       $f->fileId,
            originalName: $f->originalName,
            mime:         $f->mime,
            sizeBytes:    $f->sizeBytes,
            createdAt:    $f->createdAt,
        );
    }

    public function personView(PersonDocument $p): PersonFileView
    {
        return new PersonFileView(
            fileId:       $p->id,
            ownerKind:    $p->owner->value,
            ownerId:      $p->ownerId,
            originalName: $p->originalName,
            mime:         $p->mime,
            sizeBytes:    $p->size,
            createdAt:    $p->createdAt->format('Y-m-d H:i:s'),
        );
    }

    /**
     * @param list<array<string, mixed>> $log
     * @return list<array<string, mixed>>
     */
    private function history(array $log, bool $redacted): array
    {
        if (!$redacted) {
            return $log;
        }

        return array_map(static function (array $line): array {
            if (in_array($line['action'], ['note', 'trashed'], true)) {
                $line['detail'] = '';
            }

            return $line;
        }, $log);
    }
}
