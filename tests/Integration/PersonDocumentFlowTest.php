<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolDocuments\API\Contracts\SchoolDocumentsContract;
use Plugins\SchoolDocuments\API\Exceptions\DocumentRefused;
use Plugins\SchoolDocuments\Tests\Support\DocumentHarness;
use Plugins\SchoolDocuments\Tests\Support\FixedOwners;
use Plugins\SchoolDocuments\Tests\Support\MemoryStorage;
use Plugins\SchoolDocuments\Tests\Support\RangeMemoryStorage;

/**
 * Files on record for a pupil, teacher or member of staff.
 *
 * The legacy has no read rule, no removal rule, and no cascade. These tests pin
 * the decisions this port makes instead, each of which is in docs/PORT.md §7.
 */
final class PersonDocumentFlowTest extends TestCase
{
    private DocumentHarness $h;
    private SchoolDocumentsContract $admin;

    protected function setUp(): void
    {
        $this->h = new DocumentHarness(
            storage: new RangeMemoryStorage(),
            owners: new FixedOwners(['student:E-1' => true, 'teacher:T-1' => true, 'student:E-999' => false]),
        );
        $this->admin = $this->h->as(DocumentHarness::admin());
    }

    protected function tearDown(): void
    {
        $this->h->discard();
    }

    #[Test]
    public function a_file_is_attached_to_an_owner_on_the_roll_and_listed_oldest_first(): void
    {
        $this->admin->attachPersonFiles('student', 'E-1', [DocumentHarness::upload(DocumentHarness::pdf('acte'), 'acte.pdf')]);
        $this->admin->attachPersonFiles('student', 'E-1', [DocumentHarness::upload(DocumentHarness::png(), 'photo.png')]);

        $files = $this->admin->personFilesOf('student', 'E-1');

        $this->assertCount(2, $files);
        $this->assertSame(['acte.pdf', 'photo.png'], array_map(static fn ($f) => $f->toArray()['original_name'], $files));
    }

    #[Test]
    public function an_owner_the_roll_says_is_unknown_is_refused_and_nothing_is_stored(): void
    {
        // The legacy writes the row against whatever id it holds (register_student.php:452).
        try {
            $this->admin->attachPersonFiles('student', 'E-999', [DocumentHarness::upload(DocumentHarness::pdf())]);
            $this->fail('attached a file to nobody');
        } catch (DocumentRefused $e) {
            $this->assertSame(422, $e->status);
        }

        $this->assertSame([], $this->h->storage->storedKeys);
    }

    #[Test]
    public function an_owner_no_catalogue_can_confirm_is_accepted_and_the_report_counts_it(): void
    {
        // The unverified answer: accepted, counted, not refused.
        $this->admin->attachPersonFiles('teacher', 'T-UNKNOWN', [DocumentHarness::upload(DocumentHarness::pdf())]);

        $this->assertCount(1, $this->admin->personFilesOf('teacher', 'T-UNKNOWN'));
        $this->assertSame(1, $this->admin->dataQualityReport()['dossier_non_verifiable']);
    }

    #[Test]
    public function an_unknown_owner_kind_is_refused_by_name(): void
    {
        try {
            $this->admin->personFilesOf('parent', 'P-1');
            $this->fail('accepted a parent as an owner kind');
        } catch (DocumentRefused $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('owner_kind', $e->context['field']);
        }
    }

    #[Test]
    public function a_padded_owner_id_is_trimmed_so_it_matches_the_one_on_record(): void
    {
        $this->admin->attachPersonFiles('student', '  E-1 ', [DocumentHarness::upload(DocumentHarness::pdf())]);

        $this->assertCount(1, $this->admin->personFilesOf('student', 'E-1'));
    }

    #[Test]
    public function reading_a_pupils_file_records_a_line_under_the_person_document_id(): void
    {
        // The read of a child's document is the read that most needs a trail.
        $file = $this->admin->attachPersonFiles('student', 'E-1', [DocumentHarness::upload(DocumentHarness::pdf('acte'))])[0];

        $read = $this->admin->openPersonFile($file->fileId);

        $this->assertSame("%PDF-1.4\nacte\n%%EOF", stream_get_contents($read->stream));
        $line = $this->h->db->queryOne(
            "SELECT document_id, action, to_value FROM school_document_log WHERE action = 'read'",
            [],
        );
        $this->assertSame($file->fileId, $line['document_id']);
        $this->assertSame($file->fileId, $line['to_value']);
    }

    #[Test]
    public function a_person_file_whose_line_cannot_be_written_is_not_opened(): void
    {
        $file = $this->admin->attachPersonFiles('student', 'E-1', [DocumentHarness::upload(DocumentHarness::pdf())])[0];
        $this->h->db->execute('DROP TABLE school_document_log', []);
        $before = $this->h->storage->readStreamCalls;

        try {
            $this->admin->openPersonFile($file->fileId);
            $this->fail('a child\'s file opened without a trail');
        } catch (DocumentRefused $e) {
            $this->assertSame(503, $e->status);
        }

        $this->assertSame($before, $this->h->storage->readStreamCalls);
    }

    #[Test]
    public function a_clerk_can_attach_but_cannot_remove(): void
    {
        $file  = $this->admin->attachPersonFiles('student', 'E-1', [DocumentHarness::upload(DocumentHarness::pdf())])[0];
        $clerk = $this->h->as(DocumentHarness::clerk());

        try {
            $clerk->removePersonFile($file->fileId);
            $this->fail('a clerk removed a child\'s document');
        } catch (DocumentRefused $e) {
            $this->assertSame(403, $e->status);
        }

        $this->assertCount(1, $this->admin->personFilesOf('student', 'E-1'));
    }

    #[Test]
    public function removing_a_file_deletes_its_bytes_after_the_row_and_keeps_the_line(): void
    {
        $file = $this->admin->attachPersonFiles('student', 'E-1', [DocumentHarness::upload(DocumentHarness::pdf())])[0];
        $key  = $this->h->storage->storedKeys[0];

        $this->admin->removePersonFile($file->fileId);

        $this->assertSame([], $this->admin->personFilesOf('student', 'E-1'));
        $this->assertSame([$key], $this->h->storage->deleted);
        $this->assertSame(['created', 'removed'], array_column(
            $this->h->db->query('SELECT action FROM school_document_log WHERE document_id = :d ORDER BY id', ['d' => $file->fileId]),
            'action',
        ));
    }

    #[Test]
    public function forgetting_a_deleted_person_removes_every_file_and_its_bytes(): void
    {
        // delete_teacher.php:16 removed the row and left the scan on disk.
        $this->admin->attachPersonFiles('teacher', 'T-1', [DocumentHarness::upload(DocumentHarness::pdf('a')), DocumentHarness::upload(DocumentHarness::pdf('b'))]);

        $removed = $this->admin->forgetOwner('teacher', 'T-1');

        $this->assertSame(2, $removed);
        $this->assertSame([], $this->admin->personFilesOf('teacher', 'T-1'));
        $this->assertCount(2, $this->h->storage->deleted);
        $this->assertSame([], $this->h->storage->objects);
    }

    #[Test]
    public function forgetting_a_person_is_administrator_only(): void
    {
        $this->admin->attachPersonFiles('teacher', 'T-1', [DocumentHarness::upload(DocumentHarness::pdf())]);

        $this->expectException(DocumentRefused::class);

        $this->h->as(DocumentHarness::clerk())->forgetOwner('teacher', 'T-1');
    }

    #[Test]
    public function a_storage_that_refuses_a_delete_does_not_undo_the_removal_and_names_no_key(): void
    {
        // The row is gone; the bytes are an orphan the data-quality report will count.
        $file = $this->admin->attachPersonFiles('student', 'E-1', [DocumentHarness::upload(DocumentHarness::pdf())])[0];
        $this->h->storage->failNextDelete = true;

        $this->admin->removePersonFile($file->fileId);

        $this->assertSame([], $this->admin->personFilesOf('student', 'E-1'));
        $line = $this->h->logger->lines[0];
        $this->assertSame('documents.storage_delete_failed', $line['message']);
        $this->assertSame(['exception'], array_keys($line['context']));
    }

    #[Test]
    public function a_plain_storage_port_is_the_one_that_cannot_serve_a_range_and_says_so(): void
    {
        $h     = new DocumentHarness(storage: new MemoryStorage(), owners: new FixedOwners(['student:E-1' => true]));
        $admin = $h->as(DocumentHarness::admin());
        $file  = $admin->attachPersonFiles('student', 'E-1', [DocumentHarness::upload(DocumentHarness::pdf())])[0];

        $this->assertFalse($admin->openPersonFile($file->fileId, 'bytes=0-3')->partial);
        $h->discard();
    }
}
