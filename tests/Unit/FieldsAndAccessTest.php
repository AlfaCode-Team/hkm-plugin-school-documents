<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolDocuments\Domain\Register\Access;
use Plugins\SchoolDocuments\Domain\Register\Direction;
use Plugins\SchoolDocuments\Domain\Register\Document;
use Plugins\SchoolDocuments\Domain\Register\DocumentFields;
use Plugins\SchoolDocuments\Domain\Register\DocumentStatus;
use Plugins\SchoolDocuments\Domain\Shared\Author;
use Plugins\SchoolDocuments\Domain\Shared\Identifier;

/**
 * Field validation (refused by NAME, not coerced), the confidentiality matrix,
 * the author's kinds, and the public handles.
 */
final class FieldsAndAccessTest extends TestCase
{
    private \DateTimeImmutable $at;

    protected function setUp(): void
    {
        $this->at = new \DateTimeImmutable('2026-11-12 09:00:00');
    }

    // ── DocumentFields ─────────────────────────────────────────────────────

    #[Test]
    public function a_blank_subject_is_refused(): void
    {
        // save.php:81 — "L'objet du document est requis."
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('L’objet du document est requis.');

        DocumentFields::of(subject: '   ');
    }

    #[Test]
    public function an_impossible_date_is_refused_by_field_name(): void
    {
        // The legacy turns this into NULL silently (save.php:95-97).
        try {
            DocumentFields::of(subject: 'Objet', dueDate: '2026-02-30', receivedOn: '2026-11-12');
            $this->fail('expected a refusal');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('due_date', $e->getMessage());
        }
    }

    #[Test]
    public function a_date_that_is_not_iso_is_refused(): void
    {
        $this->expectException(\DomainException::class);

        DocumentFields::of(subject: 'Objet', receivedOn: '12/11/2026');
    }

    #[Test]
    public function the_day_of_receipt_is_required(): void
    {
        // It is supplied by the service from the clock, never defaulted here.
        $this->expectException(\DomainException::class);

        DocumentFields::of(subject: 'Objet');
    }

    #[Test]
    public function a_long_subject_is_cut_not_refused(): void
    {
        // The legacy truncates text (save.php:120); a long party name is harmless.
        $f = DocumentFields::of(subject: str_repeat('é', 300), receivedOn: '2026-11-12');

        $this->assertSame(255, mb_strlen($f->subject));
    }

    #[Test]
    public function a_blank_type_falls_back_to_courrier(): void
    {
        // save.php:118: `?: 'Courrier'`.
        $f = DocumentFields::of(subject: 'Objet', type: '  ', receivedOn: '2026-11-12');

        $this->assertSame('Courrier', $f->type);
    }

    #[Test]
    public function a_partial_change_keeps_every_other_field(): void
    {
        $f = DocumentFields::of(subject: 'Objet', receivedOn: '2026-11-12', partyName: 'Dupont');

        $g = $f->with(status: DocumentStatus::Traite);

        $this->assertSame('Dupont', $g->partyName);
        $this->assertSame(DocumentStatus::Traite, $g->status);
    }

    // ── Access ──────────────────────────────────────────────────────────────

    private function document(bool $confidential, bool $trashed = false): Document
    {
        $doc = Document::register(
            'DOC0123456789ABCD',
            'ENT-2026-0001',
            DocumentFields::of(subject: 'Objet', receivedOn: '2026-11-12', confidential: $confidential),
            Author::of('admin', 'A-1'),
            $this->at,
        );

        if ($trashed) {
            $doc->trash('Doublon de la lettre', Author::of('admin', 'A-1'), $this->at);
        }

        return $doc;
    }

    #[Test]
    public function an_administrator_reads_and_acts_on_everything(): void
    {
        $admin = Author::of('admin', 'A-1');
        $doc   = $this->document(confidential: true);

        $this->assertTrue(Access::mayReadContents($doc, $admin));
        $this->assertTrue(Access::mayAct($doc, $admin));
        $this->assertTrue(Access::mayReadFiles($doc, $admin));
    }

    #[Test]
    public function a_clerk_sees_a_confidential_letter_exists_but_not_what_it_says(): void
    {
        // _guard.php:68-71. The row is visible; its contents are not.
        $clerk = Author::of('staff', 'S-7');
        $doc   = $this->document(confidential: true);

        $this->assertFalse(Access::mayReadContents($doc, $clerk));
        $this->assertFalse(Access::mayAct($doc, $clerk));
        $this->assertFalse(Access::mayReadFiles($doc, $clerk));
    }

    #[Test]
    public function a_clerk_acts_on_an_ordinary_letter(): void
    {
        $clerk = Author::of('staff', 'S-7');
        $doc   = $this->document(confidential: false);

        $this->assertTrue(Access::mayAct($doc, $clerk));
        $this->assertTrue(Access::mayReadFiles($doc, $clerk));
    }

    #[Test]
    public function a_clerk_cannot_read_the_scans_of_a_binned_letter_even_when_it_is_not_confidential(): void
    {
        // DELIBERATE: file.php's query ignores record_state entirely. The bin is the admin's room.
        $clerk = Author::of('staff', 'S-7');
        $doc   = $this->document(confidential: false, trashed: true);

        $this->assertTrue(Access::mayReadContents($doc, $clerk));
        $this->assertFalse(Access::mayReadFiles($doc, $clerk));
        $this->assertTrue(Access::mayReadFiles($doc, Author::of('admin', 'A-1')));
    }

    // ── Author ──────────────────────────────────────────────────────────────

    #[Test]
    public function an_author_is_an_admin_or_a_staff_member(): void
    {
        $this->assertSame('admin', Author::of('admin', 'A-1')->kind);
        $this->assertSame('staff', Author::of('STAFF', 'S-1')->kind);
        $this->assertTrue(Author::of('admin', 'A-1')->isAdministrator());
        $this->assertFalse(Author::of('staff', 'S-1')->isAdministrator());
    }

    #[Test]
    #[DataProvider('institutionalAuthors')]
    public function an_institution_or_a_machine_is_never_an_author(string $kind): void
    {
        // A register line says who did it. "school" says nobody did (CLAUDE.md).
        // The MESSAGE is asserted, not just the class: an unknown kind is refused too, with a different reason.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('personne');

        Author::of($kind, 'X');
    }

    /** @return iterable<string, array{string}> */
    public static function institutionalAuthors(): iterable
    {
        yield 'school' => ['school'];
        yield 'system' => ['system'];
        yield 'import' => ['import'];
        yield 'device' => ['device'];
    }

    #[Test]
    public function an_unknown_kind_is_refused_rather_than_promoted(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Author::of('parent', 'P-1');
    }

    #[Test]
    public function an_author_name_falls_back_to_the_id(): void
    {
        $this->assertSame('S-7', Author::of('staff', 'S-7')->name);
    }

    // ── Identifiers ─────────────────────────────────────────────────────────

    #[Test]
    public function a_handle_is_a_known_prefix_and_fourteen_hex_characters(): void
    {
        $this->assertTrue(Identifier::isWellFormed('DOC0123456789ABCD'));
        $this->assertTrue(Identifier::isWellFormed('fil0123456789abcd'));
        $this->assertFalse(Identifier::isWellFormed('XXX0123456789ABCD'));
        $this->assertFalse(Identifier::isWellFormed('DOC0123456789ABC'));
        $this->assertFalse(Identifier::isWellFormed('DOC../../etc/passwd'));
    }

    #[Test]
    public function a_malformed_handle_is_refused_on_parse(): void
    {
        $this->expectException(\DomainException::class);

        Identifier::fromString('../../../etc/passwd');
    }
}
