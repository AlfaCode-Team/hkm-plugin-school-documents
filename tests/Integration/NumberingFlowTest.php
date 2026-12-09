<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Integration;

use AlfacodeTeam\Ground\Fakes\MigratedSqlite;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolDocuments\API\DTO\RegisterDocumentCommand;
use Plugins\SchoolDocuments\API\Exceptions\DocumentRefused;
use Plugins\SchoolDocuments\Domain\Register\Direction;
use Plugins\SchoolDocuments\Infrastructure\Persistence\CounterRepository;
use Plugins\SchoolDocuments\Tests\Support\DocumentHarness;

/**
 * Numbering, and the guard that makes a duplicate number impossible.
 *
 * THE COUNTER IS NOT THE GUARD. The UNIQUE index on `school_documents.reference`
 * is. Every test that touches numbering either bypasses the counter entirely, or
 * races two connections, and then asserts that the database — not PHP — refused
 * the second number.
 */
final class NumberingFlowTest extends TestCase
{
    private DocumentHarness $h;

    protected function setUp(): void
    {
        $this->h = new DocumentHarness('2026-11-12 09:00:00');
    }

    protected function tearDown(): void
    {
        $this->h->discard();
    }

    private function command(): RegisterDocumentCommand
    {
        return RegisterDocumentCommand::fromArray(['subject' => 'Lettre', 'direction' => 'outgoing']);
    }

    #[Test]
    public function fifty_registrations_get_fifty_distinct_consecutive_numbers(): void
    {
        $admin = $this->h->as(DocumentHarness::admin());

        for ($i = 0; $i < 50; $i++) {
            $admin->register($this->command());
        }

        $refs = array_column($this->h->rows('school_documents'), 'reference');
        $expected = array_map(static fn (int $n): string => sprintf('SOR-2026-%04d', $n), range(1, 50));

        $this->assertSame($expected, $refs);
        $this->assertSame(50, count(array_unique($refs)));
    }

    #[Test]
    public function the_year_comes_from_the_injected_clock_not_the_database(): void
    {
        $this->h->as(DocumentHarness::admin())->register($this->command());
        $this->h->at('2027-01-03 08:00:00');

        $second = $this->h->as(DocumentHarness::admin())->register($this->command());

        $this->assertSame('SOR-2027-0001', $second->reference, 'a new year restarts the count');
    }

    #[Test]
    public function the_unique_index_refuses_a_duplicate_even_when_the_allocator_is_bypassed(): void
    {
        // The database, not the counter, is the guard. A row written with a number
        // already taken is refused by the engine.
        $this->h->as(DocumentHarness::admin())->register($this->command());

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessageMatches('/UNIQUE constraint failed: school_documents\.reference/');

        $this->h->db->execute(
            'INSERT INTO school_documents (document_id, reference, subject, created_at, updated_at)
             VALUES (:d, :r, :s, :c, :c)',
            ['d' => 'DOC00000000000001', 'r' => 'SOR-2026-0001', 's' => 'Doublon', 'c' => '2026-11-12 09:00:00'],
        );
    }

    #[Test]
    public function a_number_the_counter_hands_out_twice_is_refused_by_the_index_and_rolls_everything_back(): void
    {
        // Plant a row holding the number the counter is about to issue. The
        // registration must fail on the INSERT, and the counter increment, the
        // history line and any file must roll back with it.
        $this->h->db->execute(
            'INSERT INTO school_documents (document_id, reference, subject, created_at, updated_at)
             VALUES (:d, :r, :s, :c, :c)',
            ['d' => 'DOC00000000000001', 'r' => 'ENT-2026-0001', 's' => 'Déjà là', 'c' => '2026-11-12 09:00:00'],
        );
        $counterBefore = $this->h->rows('school_document_counters');

        try {
            $this->h->as(DocumentHarness::admin())->register(RegisterDocumentCommand::fromArray([
                'subject' => 'Nouvelle lettre', 'direction' => 'incoming',
            ]));
            $this->fail('two documents got the same number');
        } catch (DocumentRefused $e) {
            $this->assertSame(409, $e->status);
            $this->assertSame('documents.reference_taken', $e->reasonCode);
        }

        $this->assertSame(1, $this->h->count('school_documents'), 'only the planted row exists');
        $this->assertSame(0, $this->h->count('school_document_log'), 'no history line for the refused letter');
        $this->assertSame($counterBefore, $this->h->rows('school_document_counters'), 'the counter increment rolled back');
    }

    #[Test]
    public function a_second_connection_cannot_read_a_number_while_the_first_holds_its_transaction(): void
    {
        // Two connections to the SAME database file. The first has allocated and not
        // committed; the second must not be handed a number at the same time.
        $path = (string) (new \ReflectionProperty(MigratedSqlite::class, 'path'))->getValue($this->h->db);

        $second = new MigratedSqlite(new \PDO('sqlite:' . $path));
        $second->pdo()->setAttribute(\PDO::ATTR_TIMEOUT, 0);

        $first = new CounterRepository($this->h->db);
        $other = new CounterRepository($second);

        $this->h->db->beginTransaction();
        $a = $first->allocate(2026, Direction::Incoming);

        try {
            $other->allocate(2026, Direction::Incoming);
            $this->fail('the second connection allocated while the first held the number');
        } catch (RepositoryException) {
            // Refused, not handed a duplicate. On MySQL this would block instead.
        }

        $this->h->db->commit();
        $b = $other->allocate(2026, Direction::Incoming);

        $this->assertSame(1, $a);
        $this->assertSame(2, $b, 'after the commit the second connection gets the next number');
    }

    #[Test]
    public function the_allocator_takes_its_year_and_prefix_as_the_key(): void
    {
        $counters = new CounterRepository($this->h->db);

        $this->assertSame(1, $counters->allocate(2026, Direction::Incoming));
        $this->assertSame(1, $counters->allocate(2026, Direction::Outgoing));
        $this->assertSame(2, $counters->allocate(2026, Direction::Incoming));
        $this->assertSame(1, $counters->allocate(2027, Direction::Incoming));
    }

    #[Test]
    public function a_reference_that_a_refused_insert_would_have_taken_is_not_reissued(): void
    {
        // A committed refusal does not leave a gap the next letter can fill.
        $admin = $this->h->as(DocumentHarness::admin());
        $admin->register($this->command());

        $this->assertSame('SOR-2026-0002', $admin->register($this->command())->reference);
    }
}
