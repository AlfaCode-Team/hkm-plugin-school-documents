<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolDocuments\Application\Support\Identifiers;
use Plugins\SchoolDocuments\Infrastructure\Http\Disposition;

/** The two small helpers the edges depend on: handles and the Content-Disposition header. */
final class SupportTest extends TestCase
{
    #[Test]
    public function a_handle_carries_its_prefix_and_fourteen_hex_characters(): void
    {
        $ids = new Identifiers(static fn (int $n): string => str_repeat("\xAB", $n));

        $this->assertSame('DOCABABABABABABAB', $ids->handle('DOC'), '3 prefix characters and 14 hex');
        $this->assertSame(17, strlen($ids->handle('FIL')));
    }

    #[Test]
    public function a_handle_with_an_unknown_prefix_is_refused_by_the_generator(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new Identifiers())->handle('XXX');
    }

    #[Test]
    public function a_storage_name_is_random_and_takes_the_detected_extension(): void
    {
        $ids = new Identifiers(static fn (int $n): string => str_repeat("\x01", $n));

        $this->assertSame('0101010101010101.pdf', $ids->storageName('pdf'));
    }

    #[Test]
    public function a_disposition_is_safe_for_a_name_with_quotes_semicolons_and_accents(): void
    {
        $header = Disposition::build('attachment', 'rapport "final"; é.pdf');

        $this->assertStringStartsWith('attachment; filename="', $header);
        $this->assertStringNotContainsString('"final"', $header, 'quotes do not end the quoted name');
        $this->assertStringContainsString("filename*=UTF-8''", $header);
        $this->assertStringContainsString(rawurlencode('é'), $header);
    }

    #[Test]
    public function a_disposition_fallback_is_plain_ascii(): void
    {
        $header = Disposition::build('inline', 'é.pdf');

        $this->assertMatchesRegularExpression('/filename="[\x20-\x7E]*"/', $header);
    }
}