<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolDocuments\Domain\Files\AttachmentPolicy;
use Plugins\SchoolDocuments\Domain\Files\ByteRange;
use Plugins\SchoolDocuments\Domain\People\OwnerKind;
use Plugins\SchoolDocuments\Domain\People\PersonDocument;

/** What may be attached, how it is served back, and how a range is read. */
final class FilesTest extends TestCase
{
    #[Test]
    public function the_legacy_allow_list_maps_each_detected_type_to_its_extension(): void
    {
        // save.php:43-55.
        $this->assertSame('pdf', AttachmentPolicy::assess('application/pdf', 100));
        $this->assertSame('jpg', AttachmentPolicy::assess('image/jpeg', 100));
        $this->assertSame('docx', AttachmentPolicy::assess(
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            100,
        ));
    }

    #[Test]
    #[DataProvider('refusedTypes')]
    public function a_type_off_the_list_is_refused_and_named(string $mime): void
    {
        // SVG and HTML are the two that matter: served from this origin, they run script.
        try {
            AttachmentPolicy::assess($mime, 100);
            $this->fail("accepted {$mime}");
        } catch (\DomainException $e) {
            $this->assertStringContainsString($mime, $e->getMessage(), 'the refusal names the TYPE');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function refusedTypes(): iterable
    {
        yield 'svg' => ['image/svg+xml'];
        yield 'html' => ['text/html'];
        yield 'php' => ['application/x-httpd-php'];
        yield 'octet stream' => ['application/octet-stream'];
    }

    #[Test]
    public function an_empty_file_is_refused(): void
    {
        $this->expectException(\DomainException::class);

        AttachmentPolicy::assess('application/pdf', 0);
    }

    #[Test]
    public function a_file_over_twelve_megabytes_is_refused_without_naming_its_contents(): void
    {
        // save.php:27 — DOC_MAX_BYTES.
        try {
            AttachmentPolicy::assess('application/pdf', AttachmentPolicy::MAX_BYTES + 1);
            $this->fail('accepted an oversize file');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('12 Mo', $e->getMessage());
        }
    }

    #[Test]
    public function a_file_of_exactly_the_cap_is_accepted(): void
    {
        $this->assertSame('pdf', AttachmentPolicy::assess('application/pdf', AttachmentPolicy::MAX_BYTES));
    }

    #[Test]
    public function the_cap_on_files_per_request_is_ten(): void
    {
        $this->assertSame(10, AttachmentPolicy::MAX_FILES); // save.php:26
    }

    #[Test]
    public function only_the_five_safe_images_and_pdf_open_inline(): void
    {
        // file.php:56. Everything else is an attachment.
        foreach (['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'] as $mime) {
            $this->assertTrue(AttachmentPolicy::isInline($mime), $mime);
        }

        $this->assertFalse(AttachmentPolicy::isInline('image/tiff'));
        $this->assertFalse(AttachmentPolicy::isInline('application/msword'));
        $this->assertFalse(AttachmentPolicy::isInline('text/plain'));
    }

    // ── ByteRange ───────────────────────────────────────────────────────────

    #[Test]
    public function a_closed_range_is_read_exactly(): void
    {
        $r = ByteRange::parse('bytes=0-99', 1000);

        $this->assertNotNull($r);
        $this->assertSame(0, $r->start);
        $this->assertSame(100, $r->length());
    }

    #[Test]
    public function an_open_range_runs_to_the_end(): void
    {
        $r = ByteRange::parse('bytes=900-', 1000);

        $this->assertSame(900, $r->start);
        $this->assertSame(100, $r->length());
    }

    #[Test]
    public function a_suffix_range_reads_the_last_bytes(): void
    {
        $r = ByteRange::parse('bytes=-50', 1000);

        $this->assertSame(950, $r->start);
        $this->assertSame(50, $r->length());
    }

    #[Test]
    public function an_end_past_the_object_is_clamped(): void
    {
        $r = ByteRange::parse('bytes=900-5000', 1000);

        $this->assertSame(100, $r->length());
    }

    #[Test]
    #[DataProvider('unhonouredRanges')]
    public function a_range_that_cannot_be_honoured_answers_the_whole_object(?string $header, int $size): void
    {
        // The port answers the whole object rather than a 416; see ByteRange's docblock.
        $this->assertNull(ByteRange::parse($header, $size));
    }

    /** @return iterable<string, array{?string, int}> */
    public static function unhonouredRanges(): iterable
    {
        yield 'no header' => [null, 1000];
        yield 'empty object' => ['bytes=0-1', 0];
        yield 'multi range' => ['bytes=0-1,5-9', 1000];
        yield 'not bytes' => ['items=0-1', 1000];
        yield 'start past end' => ['bytes=2000-', 1000];
        yield 'inverted' => ['bytes=50-10', 1000];
        yield 'empty suffix' => ['bytes=-0', 1000];
        yield 'bare dash' => ['bytes=-', 1000];
    }

    // ── PersonDocument and OwnerKind ────────────────────────────────────────

    #[Test]
    public function the_three_owner_kinds_are_the_three_legacy_tables(): void
    {
        $this->assertSame(['student', 'teacher', 'staff'], array_map(
            static fn (OwnerKind $k): string => $k->value,
            OwnerKind::cases(),
        ));
    }

    #[Test]
    public function a_person_document_needs_an_owner_id(): void
    {
        $this->expectException(\DomainException::class);

        PersonDocument::attach(
            'PER0123456789ABCD', OwnerKind::Student, '   ', 'k.pdf', 'acte.pdf', 'application/pdf', 10, 'A-1',
            new \DateTimeImmutable('2026-11-12'),
        );
    }

    #[Test]
    public function an_owner_id_longer_than_the_column_is_refused(): void
    {
        $this->expectException(\DomainException::class);

        PersonDocument::attach(
            'PER0123456789ABCD', OwnerKind::Student, str_repeat('x', 65), 'k.pdf', 'acte.pdf',
            'application/pdf', 10, 'A-1', new \DateTimeImmutable('2026-11-12'),
        );
    }

    #[Test]
    public function the_original_name_is_cut_to_the_column_width(): void
    {
        $d = PersonDocument::attach(
            'PER0123456789ABCD', OwnerKind::Teacher, '123456', 'k.pdf', str_repeat('a', 400) . '.pdf',
            'application/pdf', 10, 'A-1', new \DateTimeImmutable('2026-11-12'),
        );

        $this->assertSame(255, mb_strlen($d->originalName));
    }
}
