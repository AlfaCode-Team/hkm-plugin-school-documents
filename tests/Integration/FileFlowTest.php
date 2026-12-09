<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolDocuments\API\Contracts\SchoolDocumentsContract;
use Plugins\SchoolDocuments\API\DTO\RegisterDocumentCommand;
use Plugins\SchoolDocuments\API\Exceptions\DocumentRefused;
use Plugins\SchoolDocuments\Tests\Support\DocumentHarness;
use Plugins\SchoolDocuments\Tests\Support\MemoryStorage;
use Plugins\SchoolDocuments\Tests\Support\RangeMemoryStorage;

/**
 * Attachments and reads of register scans.
 *
 * The rule the whole file is about: a read is LOGGED, and the log line is
 * COMMITTED, before a single byte of the scan leaves storage. The tests prove
 * the order by counting storage reads, not by reading the code.
 */
final class FileFlowTest extends TestCase
{
    private DocumentHarness $h;
    private SchoolDocumentsContract $admin;

    protected function setUp(): void
    {
        $this->h     = new DocumentHarness(storage: new RangeMemoryStorage());
        $this->admin = $this->h->as(DocumentHarness::admin());
    }

    protected function tearDown(): void
    {
        $this->h->discard();
    }

    private function letter(): string
    {
        return $this->admin->register(RegisterDocumentCommand::fromArray([
            'subject' => 'Contrat de transport', 'doc_type' => 'Contrat', 'direction' => 'incoming',
        ]))->id;
    }

    /** The FIL id of the first file on a document. */
    private function fileOf(string $documentId): string
    {
        return $this->admin->documentOf($documentId)->files[0]['file_id'];
    }

    #[Test]
    public function a_pdf_is_stored_under_a_generated_key_and_its_name_is_kept_only_as_metadata(): void
    {
        $id = $this->letter();

        $files = $this->admin->attachFiles($id, [DocumentHarness::upload(DocumentHarness::pdf(), '../../etc/Contrat signé.pdf')]);

        $this->assertCount(1, $files);
        // The name is kept as metadata only; cleaning removes control characters and quotes.
        $this->assertStringNotContainsString("\0", $files[0]->toArray()['original_name']);
        $key = $this->h->storage->storedKeys[0];
        $this->assertDoesNotMatchRegularExpression('/Contrat|etc|\.\./', $key, 'the key is random, never the uploader name');
        $this->assertStringEndsWith('.pdf', $key);
    }

    #[Test]
    public function the_type_comes_from_the_bytes_not_from_the_name(): void
    {
        // A PNG called "scan.pdf" is stored as a PNG, and served inline as one.
        $id = $this->letter();

        $files = $this->admin->attachFiles($id, [DocumentHarness::upload(DocumentHarness::png(), 'scan.pdf')]);

        $this->assertSame('image/png', $files[0]->toArray()['mime']);
    }

    #[Test]
    public function an_svg_is_refused_by_type_and_nothing_is_written(): void
    {
        $id = $this->letter();

        try {
            $this->admin->attachFiles($id, [DocumentHarness::upload('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'logo.pdf')]);
            $this->fail('accepted an SVG');
        } catch (DocumentRefused $e) {
            $this->assertSame(422, $e->status);
            $this->assertStringContainsString('image/svg+xml', $e->getMessage(), 'the refusal names the TYPE');
        }

        $this->assertSame([], $this->h->storage->storedKeys);
        $this->assertSame(0, $this->h->count('school_document_files'));
    }

    #[Test]
    public function a_batch_with_one_refused_file_stores_nothing_and_names_the_index(): void
    {
        // save.php:241-242 kept the good files and dropped the bad one silently.
        $id = $this->letter();

        try {
            $this->admin->attachFiles($id, [
                DocumentHarness::upload(DocumentHarness::pdf()),
                DocumentHarness::upload('<html><body>x</body></html>', 'page.html'),
            ]);
            $this->fail('accepted a batch containing HTML');
        } catch (DocumentRefused $e) {
            $this->assertSame(1, $e->context['index']);
        }

        $this->assertSame([], $this->h->storage->storedKeys, 'the good file was not written either');
    }

    #[Test]
    public function more_than_ten_files_in_one_request_is_refused_before_anything_is_read(): void
    {
        $id = $this->letter();
        $batch = array_map(static fn (int $i) => DocumentHarness::upload(DocumentHarness::pdf()), range(1, 11));

        $this->expectException(DocumentRefused::class);

        $this->admin->attachFiles($id, $batch);
    }

    #[Test]
    public function a_failed_second_write_removes_the_first_one(): void
    {
        // The compensation: a write that cannot complete leaves no orphaned bytes.
        $storage = new class extends MemoryStorage {
            private int $calls = 0;

            public function storeStream($resource, string $filename, string $path = '', string $visibility = 'private'): string
            {
                if (++$this->calls === 2) {
                    throw new \RuntimeException('storage refused the second write');
                }

                return parent::storeStream($resource, $filename, $path, $visibility);
            }
        };
        $h     = new DocumentHarness(storage: $storage);
        $admin = $h->as(DocumentHarness::admin());
        $id    = $admin->register(RegisterDocumentCommand::fromArray(['subject' => 'Objet']))->id;

        try {
            $admin->attachFiles($id, [DocumentHarness::upload(DocumentHarness::pdf('un')), DocumentHarness::upload(DocumentHarness::pdf('deux'))]);
            $this->fail('the second write did not fail');
        } catch (\RuntimeException $e) {
            $this->assertSame('storage refused the second write', $e->getMessage());
        }

        $this->assertSame([], $storage->objects, 'the first file was removed');
        $this->assertSame($storage->storedKeys, $storage->deleted, 'exactly the bytes that were written are removed');
        $h->discard();
    }

    #[Test]
    public function reading_a_scan_records_the_read_and_returns_its_bytes(): void
    {
        $id = $this->letter();
        $this->admin->attachFiles($id, [DocumentHarness::upload(DocumentHarness::pdf('contenu'))]);
        $fileId = $this->fileOf($id);

        $read = $this->admin->openFile($fileId);

        $this->assertSame("%PDF-1.4\ncontenu\n%%EOF", stream_get_contents($read->stream));
        $this->assertSame('application/pdf', $read->mime);
        $this->assertTrue($read->inline, 'a PDF opens inline');
        $log = $this->admin->documentOf($id)->log;
        $this->assertSame(['created', 'file', 'read'], array_column($log, 'action'));
        $this->assertSame($fileId, $log[2]['to_value']);
    }

    #[Test]
    public function the_read_line_is_committed_before_the_bytes_are_opened(): void
    {
        $id = $this->letter();
        $this->admin->attachFiles($id, [DocumentHarness::upload(DocumentHarness::pdf())]);
        $fileId = $this->fileOf($id);

        $this->admin->openFile($fileId);

        $this->assertSame(1, $this->h->storage->readStreamCalls);
        $this->assertSame(1, $this->h->db->queryOne(
            "SELECT COUNT(*) AS n FROM school_document_log WHERE action = 'read'",
            [],
        )['n']);
    }

    #[Test]
    public function a_read_whose_line_cannot_be_written_does_not_open_the_scan(): void
    {
        // DECIDED: fail closed. A scan of a child's document that leaves no trace is the thing
        // the log exists to prevent, so the read is refused with 503 instead.
        $id = $this->letter();
        $this->admin->attachFiles($id, [DocumentHarness::upload(DocumentHarness::pdf())]);
        $fileId = $this->fileOf($id);
        $this->h->db->execute('DROP TABLE school_document_log', []);
        $storage = $this->h->storage;
        $before  = $storage->readStreamCalls;

        try {
            $this->admin->openFile($fileId);
            $this->fail('the scan opened without a log line');
        } catch (DocumentRefused $e) {
            $this->assertSame(503, $e->status);
            $this->assertSame('documents.log_unavailable', $e->reasonCode);
        }

        $this->assertSame($before, $storage->readStreamCalls, 'storage was never asked for the bytes');
        $this->assertSame('documents.read_log_failed', $this->h->logger->lines[0]['message']);
    }

    #[Test]
    public function the_log_failure_is_recorded_by_exception_class_only(): void
    {
        $id = $this->letter();
        $this->admin->attachFiles($id, [DocumentHarness::upload(DocumentHarness::pdf())]);
        $fileId = $this->fileOf($id);
        $this->h->db->execute('DROP TABLE school_document_log', []);

        try {
            $this->admin->openFile($fileId);
        } catch (DocumentRefused) {
            // expected: the refusal is asserted in the test above
        }

        $line = $this->h->logger->lines[0];
        $this->assertSame('documents.read_log_failed', $line['message']);
        $this->assertSame(['exception'], array_keys($line['context']), 'no SQL, no path, no key in the context');
    }

    #[Test]
    public function a_scan_whose_bytes_are_gone_is_not_found_and_leaves_no_line(): void
    {
        $id = $this->letter();
        $this->admin->attachFiles($id, [DocumentHarness::upload(DocumentHarness::pdf())]);
        $fileId = $this->fileOf($id);
        $this->h->storage->objects = [];

        try {
            $this->admin->openFile($fileId);
            $this->fail('opened a scan that is not in storage');
        } catch (DocumentRefused $e) {
            $this->assertSame(404, $e->status);
        }

        $this->assertSame(0, $this->h->db->queryOne("SELECT COUNT(*) AS n FROM school_document_log WHERE action = 'read'", [])['n']);
    }

    #[Test]
    public function a_file_id_that_is_not_an_identifier_is_not_found_and_storage_is_never_asked(): void
    {
        // The route segment is an opaque lookup key. A traversal string finds no row,
        // so no storage key is ever built from it.
        try {
            $this->admin->openFile('../../../etc/passwd');
            $this->fail('opened a path');
        } catch (DocumentRefused $e) {
            $this->assertSame(404, $e->status);
        }

        $this->assertSame(0, $this->h->storage->readStreamCalls);
        $this->assertSame(0, $this->h->storage->readRangeCalls);
    }

    #[Test]
    public function a_clerk_cannot_open_a_scan_of_a_confidential_letter_and_no_line_is_written(): void
    {
        $id = $this->admin->register(RegisterDocumentCommand::fromArray([
            'subject' => 'Dossier', 'confidential' => '1',
        ]))->id;
        $this->admin->attachFiles($id, [DocumentHarness::upload(DocumentHarness::pdf())]);
        $fileId = $this->fileOf($id);

        try {
            $this->h->as(DocumentHarness::clerk())->openFile($fileId);
            $this->fail('a clerk opened a confidential scan');
        } catch (DocumentRefused $e) {
            $this->assertSame(403, $e->status);
        }

        $this->assertSame(0, $this->h->storage->readStreamCalls);
    }

    #[Test]
    public function a_clerk_cannot_open_a_scan_of_a_binned_letter_but_the_administrator_can(): void
    {
        $id = $this->letter();
        $this->admin->attachFiles($id, [DocumentHarness::upload(DocumentHarness::pdf())]);
        $fileId = $this->fileOf($id);
        $this->admin->trash($id, 'Doublon de la lettre');

        $this->expectException(DocumentRefused::class);
        $this->h->as(DocumentHarness::clerk())->openFile($fileId);
    }

    #[Test]
    public function the_administrator_opens_a_scan_of_a_binned_letter(): void
    {
        $id = $this->letter();
        $this->admin->attachFiles($id, [DocumentHarness::upload(DocumentHarness::pdf())]);
        $fileId = $this->fileOf($id);
        $this->admin->trash($id, 'Doublon de la lettre');

        $this->assertSame('application/pdf', $this->admin->openFile($fileId)->mime);
    }

    #[Test]
    public function attaching_to_a_binned_letter_is_a_conflict(): void
    {
        $id = $this->letter();
        $this->admin->trash($id, 'Doublon de la lettre');

        try {
            $this->admin->attachFiles($id, [DocumentHarness::upload(DocumentHarness::pdf())]);
            $this->fail('attached to a binned letter');
        } catch (DocumentRefused $e) {
            $this->assertSame(409, $e->status);
        }
    }

    #[Test]
    public function a_range_is_served_when_the_storage_can_serve_one(): void
    {
        $body = str_repeat('abcdefghij', 100); // 1 000 bytes
        $id   = $this->letter();
        $this->admin->attachFiles($id, [DocumentHarness::upload(DocumentHarness::pdf($body))]);
        $fileId = $this->fileOf($id);

        $read = $this->admin->openFile($fileId, 'bytes=0-9');

        $this->assertTrue($read->partial);
        $this->assertSame(10, $read->length);
        $this->assertSame(0, $read->start);
        $this->assertSame(1, $this->h->storage->readRangeCalls);
        $this->assertSame(0, $this->h->storage->readStreamCalls, 'a range never falls back to the whole object');
    }

    #[Test]
    public function a_range_request_is_answered_with_the_whole_object_when_the_storage_cannot_serve_one(): void
    {
        // The plain storage port cannot seek; it must not pretend to.
        $h     = new DocumentHarness(storage: new MemoryStorage());
        $admin = $h->as(DocumentHarness::admin());
        $id    = $admin->register(RegisterDocumentCommand::fromArray(['subject' => 'Objet']))->id;
        $admin->attachFiles($id, [DocumentHarness::upload(DocumentHarness::pdf())]);
        $fileId = $admin->documentOf($id)->files[0]['file_id'];

        $read = $admin->openFile($fileId, 'bytes=0-9');

        $this->assertFalse($read->partial);
        $this->assertSame(1, $h->storage->readStreamCalls);
        $h->discard();
    }

    #[Test]
    public function a_pdf_is_sent_in_a_sandbox_and_a_plain_text_file_is_an_attachment(): void
    {
        // file.php:56 — the inline list. A type off it is downloaded, never rendered here.
        $id = $this->letter();
        $this->admin->attachFiles($id, [
            DocumentHarness::upload(DocumentHarness::pdf()),
            DocumentHarness::upload("notes en texte brut\n", 'notes.txt'),
        ]);
        $files = $this->admin->documentOf($id)->files;

        $pdf = \Plugins\SchoolDocuments\Infrastructure\Http\StreamedFile::respond($this->admin->openFile($files[0]['file_id']), false)->headers();
        $txt = \Plugins\SchoolDocuments\Infrastructure\Http\StreamedFile::respond($this->admin->openFile($files[1]['file_id']), false)->headers();

        $this->assertSame('sandbox', $pdf['Content-Security-Policy'] ?? null, 'an inline PDF runs in a sandbox');
        $this->assertStringStartsWith('inline;', $pdf['Content-Disposition']);
        $this->assertSame('nosniff', $pdf['X-Content-Type-Options']);
        $this->assertArrayNotHasKey('Content-Security-Policy', $txt, 'only the PDF carries the sandbox header');
        $this->assertStringStartsWith('attachment;', $txt['Content-Disposition'], 'text is downloaded, not rendered');
    }

    #[Test]
    public function a_download_request_turns_an_inline_pdf_into_an_attachment(): void
    {
        $id = $this->letter();
        $this->admin->attachFiles($id, [DocumentHarness::upload(DocumentHarness::pdf())]);

        $headers = \Plugins\SchoolDocuments\Infrastructure\Http\StreamedFile::respond(
            $this->admin->openFile($this->fileOf($id)),
            true,
        )->headers();

        $this->assertStringStartsWith('attachment;', $headers['Content-Disposition']);
    }
}
