<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolDocuments\API\DTO\DocumentFilter;
use Plugins\SchoolDocuments\Application\Support\IntegrityViolation;
use Plugins\SchoolDocuments\Domain\Files\StoredFile;
use Plugins\SchoolDocuments\Domain\People\OwnerKind;
use Plugins\SchoolDocuments\Domain\People\PersonDocument;
use Plugins\SchoolDocuments\Domain\Register\Direction;
use Plugins\SchoolDocuments\Domain\Register\Document;
use Plugins\SchoolDocuments\Domain\Register\DocumentFields;
use Plugins\SchoolDocuments\Domain\Register\DocumentStatus;
use Plugins\SchoolDocuments\Domain\Shared\Author;
use Plugins\SchoolDocuments\Infrastructure\Persistence\CounterRepository;
use Plugins\SchoolDocuments\Infrastructure\Persistence\DataQualityRepository;
use Plugins\SchoolDocuments\Infrastructure\Persistence\DocumentRepository;
use Plugins\SchoolDocuments\Infrastructure\Persistence\FileRepository;
use Plugins\SchoolDocuments\Infrastructure\Persistence\LogRepository;
use Plugins\SchoolDocuments\Infrastructure\Persistence\PersonDocumentRepository;
use Plugins\SchoolDocuments\Infrastructure\Persistence\RowLocking;
use Plugins\SchoolDocuments\Tests\Support\DocumentHarness;

/**
 * Every repository method runs against the REAL migrated schema, and the schema
 * is checked against what the code declares.
 *
 * A column that a repository names and the migration does not create fails
 * here with the engine's own message, not in production with a 500. A unique
 * constraint is proven by an INSERT the engine must refuse, not by reading the
 * migration and believing it.
 */
final class SchemaFidelityTest extends TestCase
{
    private DocumentHarness $h;

    /** @var array<string, list<string>> the columns each migration declares */
    private const COLUMNS = [
        'school_documents' => [
            'id', 'document_id', 'reference', 'direction', 'doc_type', 'channel', 'subject', 'description',
            'party_name', 'party_org', 'party_contact', 'department', 'assigned_to', 'assigned_name',
            'doc_date', 'received_on', 'due_date', 'closed_at', 'priority', 'confidential', 'status',
            'requires_reply', 'tags', 'note', 'recorded_by', 'recorded_by_name', 'record_state',
            'trashed_at', 'trashed_by', 'trash_reason', 'created_at', 'updated_at',
        ],
        'school_document_files' => [
            'id', 'file_id', 'document_id', 'stored_name', 'original_name', 'mime', 'size_bytes',
            'uploaded_by', 'created_at',
        ],
        'school_document_log' => [
            'id', 'document_id', 'action', 'detail', 'from_value', 'to_value', 'actor_id', 'actor_name', 'created_at',
        ],
        'school_document_counters' => ['id', 'year', 'prefix', 'last_no'],
        'person_documents' => [
            'id', 'person_document_id', 'owner_kind', 'owner_id', 'stored_name', 'original_name', 'mime',
            'size_bytes', 'uploaded_by', 'created_at',
        ],
    ];

    /** @var array<string, list<string>> the indexes each migration declares, by name */
    private const INDEXES = [
        'school_documents' => ['uq_document_id', 'uq_doc_reference', 'idx_doc_state', 'idx_doc_direction', 'idx_doc_assigned', 'idx_doc_due'],
        'school_document_files' => ['uq_file_id', 'idx_docfile'],
        'school_document_log' => ['idx_doclog'],
        'school_document_counters' => ['uq_counter_year_prefix'],
        'person_documents' => ['uq_person_document_id', 'idx_person_owner'],
    ];

    protected function setUp(): void
    {
        $this->h = new DocumentHarness();
    }

    protected function tearDown(): void
    {
        $this->h->discard();
    }

    /** @return list<string> */
    private function columnsOf(string $table): array
    {
        return array_map(
            static fn (array $r): string => (string) $r['name'],
            $this->h->db->query('PRAGMA table_info(' . $table . ')', []),
        );
    }

    /** @return list<string> */
    private function indexesOf(string $table): array
    {
        return array_map(
            static fn (array $r): string => (string) $r['name'],
            $this->h->db->query('PRAGMA index_list(' . $table . ')', []),
        );
    }

    #[Test]
    public function every_declared_column_exists_and_nothing_undeclared_does(): void
    {
        foreach (self::COLUMNS as $table => $declared) {
            $actual = $this->columnsOf($table);

            $this->assertSame([], array_values(array_diff($declared, $actual)), "{$table} is missing a column");
            $this->assertSame([], array_values(array_diff($actual, $declared)), "{$table} has a column no migration declares");
        }
    }

    #[Test]
    public function every_declared_index_exists(): void
    {
        foreach (self::INDEXES as $table => $declared) {
            $actual = $this->indexesOf($table);

            foreach ($declared as $name) {
                $this->assertContains($name, $actual, "{$table} is missing index {$name}");
            }
        }
    }

    #[Test]
    public function no_tenant_or_school_column_exists_anywhere(): void
    {
        // One school per DATABASE. A school_id column would be a row-scoping predicate by another name.
        foreach (array_keys(self::COLUMNS) as $table) {
            $this->assertNotContains('school_id', $this->columnsOf($table), $table);
            $this->assertNotContains('tenant_id', $this->columnsOf($table), $table);
        }
    }

    #[Test]
    public function the_database_refuses_a_duplicate_document_id(): void
    {
        $this->insertDocumentRow('DOC00000000000001', 'ENT-2026-0001');

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessageMatches('/UNIQUE constraint failed: school_documents\.document_id/');

        $this->insertDocumentRow('DOC00000000000001', 'ENT-2026-0002');
    }

    #[Test]
    public function the_database_refuses_a_duplicate_reference(): void
    {
        $this->insertDocumentRow('DOC00000000000001', 'ENT-2026-0001');

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessageMatches('/UNIQUE constraint failed: school_documents\.reference/');

        $this->insertDocumentRow('DOC00000000000002', 'ENT-2026-0001');
    }

    #[Test]
    public function the_database_refuses_a_duplicate_file_id(): void
    {
        $this->insertFileRow('FIL00000000000001');

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessageMatches('/UNIQUE constraint failed: school_document_files\.file_id/');

        $this->insertFileRow('FIL00000000000001');
    }

    #[Test]
    public function the_database_refuses_a_second_counter_for_the_same_year_and_prefix(): void
    {
        $this->h->db->execute("INSERT INTO school_document_counters (year, prefix, last_no) VALUES (2026, 'ENT', 1)", []);

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessageMatches('/UNIQUE constraint failed/');

        $this->h->db->execute("INSERT INTO school_document_counters (year, prefix, last_no) VALUES (2026, 'ENT', 2)", []);
    }

    #[Test]
    public function the_database_refuses_a_duplicate_person_document_id(): void
    {
        $this->insertPersonRow('PER00000000000001');

        $this->expectException(\PDOException::class);

        $this->insertPersonRow('PER00000000000001');
    }

    #[Test]
    public function a_repository_maps_a_duplicate_into_the_integrity_violation_the_service_understands(): void
    {
        $repo = new DocumentRepository($this->h->db, RowLocking::for($this->h->db));
        $doc  = $this->document('DOC00000000000001', 'ENT-2026-0001');
        $repo->insert($doc);

        $this->expectException(IntegrityViolation::class);

        $repo->insert($this->document('DOC00000000000002', 'ENT-2026-0001'));
    }

    #[Test]
    public function the_document_repository_round_trips_every_column(): void
    {
        $repo = new DocumentRepository($this->h->db, RowLocking::for($this->h->db));
        $doc  = Document::register(
            'DOC00000000000001',
            'SOR-2026-0001',
            DocumentFields::of(
                subject: 'Facture', direction: Direction::Outgoing, type: 'Facture', description: 'Détail',
                partyName: 'Dupont', partyOrg: 'Org', partyContact: '+257 1', department: 'Comptabilité',
                assignedTo: 'S-7', assignedName: 'Mukamana', docDate: '2026-11-01', receivedOn: '2026-11-02',
                dueDate: '2026-11-30', confidential: true, status: DocumentStatus::Assigne, requiresReply: true,
                tags: 'urgent,fiscal', note: 'Note',
            ),
            Author::of('admin', 'A-1', 'Directeur'),
            new \DateTimeImmutable('2026-11-12 09:00:00'),
        );
        $repo->insert($doc);

        $back = $repo->find('DOC00000000000001');

        $this->assertNotNull($back);
        $this->assertSame('SOR-2026-0001', $back->reference);
        $this->assertSame('Dupont', $back->fields()->partyName);
        $this->assertTrue($back->fields()->confidential);
        $this->assertTrue($back->fields()->requiresReply);
        $this->assertSame('2026-11-30', $back->fields()->dueDate?->format('Y-m-d'));
        $this->assertSame('Directeur', $back->recordedByName());
    }

    #[Test]
    public function update_binds_only_the_columns_it_names(): void
    {
        $repo = new DocumentRepository($this->h->db, RowLocking::for($this->h->db));
        $doc  = $this->document('DOC00000000000001', 'ENT-2026-0001');
        $repo->insert($doc);

        $locked = $repo->findForUpdate('DOC00000000000001');
        $locked->changeStatus(DocumentStatus::Clos, Author::of('admin', 'A-1'), new \DateTimeImmutable('2026-11-13 10:00:00'));
        $repo->update($locked);

        $this->assertSame('clos', $this->h->docRow('DOC00000000000001')['status']);
        $this->assertSame('2026-11-13 10:00:00', $this->h->docRow('DOC00000000000001')['closed_at']);
    }

    #[Test]
    public function delete_removes_only_a_binned_row(): void
    {
        $repo = new DocumentRepository($this->h->db, RowLocking::for($this->h->db));
        $doc  = $this->document('DOC00000000000001', 'ENT-2026-0001');
        $repo->insert($doc);

        $repo->delete('DOC00000000000001');

        $this->assertNotNull($this->h->docRow('DOC00000000000001'), 'a live row is not deleted by the purge statement');
    }

    #[Test]
    public function the_register_page_runs_every_filter_and_view_against_the_schema(): void
    {
        $repo  = new DocumentRepository($this->h->db, RowLocking::for($this->h->db));
        $today = new \DateTimeImmutable('2026-11-12 09:00:00');
        $repo->insert($this->document('DOC00000000000001', 'ENT-2026-0001'));

        $filters = [
            [],
            ['state' => 'trashed'],
            ['direction' => 'incoming'],
            ['status' => 'recu'],
            ['type' => 'Courrier'],
            ['priority' => 'normale'],
            ['assignedTo' => 'S-7'],
            ['from' => '2026-11-01', 'to' => '2026-11-30'],
            ['search' => 'Facture'],
            ['view' => 'open'],
            ['view' => 'unassigned'],
            ['view' => 'overdue'],
            ['view' => 'urgent'],
            ['limit' => 100000],
        ];

        foreach ($filters as $f) {
            $page = $repo->page(DocumentFilter::fromArray($f), $today);
            $this->assertIsArray($page);
        }

        $this->assertCount(1, $repo->page(DocumentFilter::fromArray(['search' => 'Facture']), $today));
        $this->assertSame(0, $repo->summary($today)['trashed']);
        $this->assertSame(1, $repo->summary($today)['total']);
    }

    #[Test]
    public function the_file_repository_runs_every_method_against_the_schema(): void
    {
        $repo = new FileRepository($this->h->db);
        $file = new StoredFile('FIL00000000000001', 'DOC00000000000001', 'k/abc.pdf', 'scan.pdf', 'application/pdf', 10, 'A-1', '2026-11-12 09:00:00');

        $repo->insert($file);

        $this->assertSame('k/abc.pdf', $repo->find('FIL00000000000001')?->storedName);
        $this->assertCount(1, $repo->listFor('DOC00000000000001'));
        $this->assertSame(1, $repo->countFor('DOC00000000000001'));
        $this->assertSame(['k/abc.pdf'], $repo->allStoredNames());
        $this->assertSame(['k/abc.pdf'], $repo->deleteFor('DOC00000000000001'));
        $this->assertSame(0, $repo->countFor('DOC00000000000001'));
    }

    #[Test]
    public function the_log_repository_appends_reads_and_detects_a_creation_line(): void
    {
        $repo  = new LogRepository($this->h->db);
        $event = new \Plugins\SchoolDocuments\Domain\Register\Events\DocumentLoggedDomainEvent(
            'DOC00000000000001', 'created', 'Document enregistré', '', 'ENT-2026-0001',
            Author::of('admin', 'A-1', 'Directeur'), new \DateTimeImmutable('2026-11-12 09:00:00'),
        );

        $repo->append($event);

        $this->assertTrue($repo->hasCreation('DOC00000000000001'));
        $this->assertFalse($repo->hasCreation('DOC00000000000009'));
        $this->assertSame(['created'], array_column($repo->entriesOf('DOC00000000000001'), 'action'));
    }

    #[Test]
    public function the_log_repository_truncates_a_detail_to_the_column_width(): void
    {
        $repo  = new LogRepository($this->h->db);
        $event = new \Plugins\SchoolDocuments\Domain\Register\Events\DocumentLoggedDomainEvent(
            'DOC00000000000001', 'note', str_repeat('n', 900), '', '',
            Author::of('admin', 'A-1'), new \DateTimeImmutable('2026-11-12 09:00:00'),
        );

        $repo->append($event);

        $this->assertSame(500, mb_strlen($repo->entriesOf('DOC00000000000001')[0]['detail']));
    }

    #[Test]
    public function the_counter_repository_allocates_and_lists_every_row(): void
    {
        $repo = new CounterRepository($this->h->db);

        $repo->allocate(2026, Direction::Incoming);
        $repo->allocate(2026, Direction::Incoming);

        $this->assertSame([['year' => 2026, 'prefix' => 'ENT', 'last_no' => 2]], $repo->all());
    }

    #[Test]
    public function the_person_repository_runs_every_method_against_the_schema(): void
    {
        $repo = new PersonDocumentRepository($this->h->db);
        $doc  = PersonDocument::attach(
            'PER00000000000001', OwnerKind::Student, 'E-1', 'k/p.pdf', 'acte.pdf', 'application/pdf', 10,
            'A-1', new \DateTimeImmutable('2026-11-12 09:00:00'),
        );

        $repo->insert($doc);

        $this->assertSame('E-1', $repo->find('PER00000000000001')?->ownerId);
        $this->assertCount(1, $repo->listFor(OwnerKind::Student, 'E-1'));
        $this->assertSame(['k/p.pdf'], $repo->allStoredNames());
        $repo->delete('PER00000000000001');
        $this->assertNull($repo->find('PER00000000000001'));
    }

    #[Test]
    public function the_data_quality_repository_runs_every_query_against_the_schema(): void
    {
        $quality = new DataQualityRepository($this->h->db);
        $this->h->db->execute("INSERT INTO school_document_counters (year, prefix, last_no) VALUES (2026, 'ENT', 0)", []);

        $this->assertSame([], $quality->sqlChecks());
        $this->assertSame(0, $quality->counterLag((new CounterRepository($this->h->db))->all()));
        $this->assertSame([], $quality->storedKeys());
        $this->assertSame([], $quality->assignedCounts());
        $this->assertSame([], $quality->ownerCounts());
    }

    #[Test]
    public function a_repository_error_is_translated_not_leaked_as_a_vendor_exception(): void
    {
        $repo = new FileRepository($this->h->db);
        $this->h->db->execute('DROP TABLE school_document_files', []);

        try {
            $repo->listFor('DOC00000000000001');
            $this->fail('a dropped table read without error');
        } catch (RepositoryException $e) {
            $this->assertInstanceOf(\PDOException::class, $e->getPrevious());
        }
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function document(string $id, string $reference): Document
    {
        return Document::register(
            $id,
            $reference,
            DocumentFields::of(subject: 'Facture', receivedOn: '2026-11-12', partyName: 'Dupont'),
            Author::of('admin', 'A-1', 'Directeur'),
            new \DateTimeImmutable('2026-11-12 09:00:00'),
        );
    }

    private function insertDocumentRow(string $id, string $reference): void
    {
        $this->h->db->execute(
            'INSERT INTO school_documents (document_id, reference, subject, created_at, updated_at)
             VALUES (:d, :r, :s, :c, :c)',
            ['d' => $id, 'r' => $reference, 's' => 'Objet', 'c' => '2026-11-12 09:00:00'],
        );
    }

    private function insertFileRow(string $fileId): void
    {
        $this->h->db->execute(
            'INSERT INTO school_document_files (file_id, document_id, stored_name, created_at)
             VALUES (:f, :d, :s, :c)',
            ['f' => $fileId, 'd' => 'DOC00000000000001', 's' => 'k.pdf', 'c' => '2026-11-12 09:00:00'],
        );
    }

    private function insertPersonRow(string $id): void
    {
        $this->h->db->execute(
            'INSERT INTO person_documents (person_document_id, owner_kind, owner_id, stored_name, created_at)
             VALUES (:i, :k, :o, :s, :c)',
            ['i' => $id, 'k' => 'student', 'o' => 'E-1', 's' => 'k.pdf', 'c' => '2026-11-12 09:00:00'],
        );
    }
}
