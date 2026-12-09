<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolDocuments\Domain\Register\Channel;
use Plugins\SchoolDocuments\Domain\Register\Direction;
use Plugins\SchoolDocuments\Domain\Register\DocumentStatus;
use Plugins\SchoolDocuments\Domain\Register\Priority;
use Plugins\SchoolDocuments\Domain\Register\Reference;

/**
 * The closed sets and the reference grammar. The legacy keeps each of these in
 * a PHP array (`_doc_lib.php:33-68`) and answers "is this terminal?" inline in
 * SQL in six places. Here each answer is written once, and this suite pins it.
 */
final class DomainRulesTest extends TestCase
{
    #[Test]
    public function the_six_statuses_keep_the_legacy_values_and_order(): void
    {
        $this->assertSame(
            ['recu', 'en_cours', 'assigne', 'traite', 'archive', 'clos'],
            array_map(static fn (DocumentStatus $s): string => $s->value, DocumentStatus::cases()),
        );
    }

    #[Test]
    public function terminal_and_open_are_complementary_and_match_the_legacy_sql(): void
    {
        // `list.php:92` and `_doc_lib.php:178` agree: the three settled statuses.
        foreach (DocumentStatus::cases() as $status) {
            $this->assertNotSame($status->isTerminal(), $status->isOpen(), $status->value);
        }

        $this->assertSame(
            ['traite', 'archive', 'clos'],
            array_values(array_map(
                static fn (DocumentStatus $s): string => $s->value,
                array_filter(DocumentStatus::cases(), static fn (DocumentStatus $s): bool => $s->isTerminal()),
            )),
        );
    }

    #[Test]
    public function the_three_directions_carry_the_legacy_reference_prefixes(): void
    {
        $this->assertSame('ENT', Direction::Incoming->prefix());
        $this->assertSame('SOR', Direction::Outgoing->prefix());
        $this->assertSame('INT', Direction::Internal->prefix());
    }

    #[Test]
    public function the_seven_channels_and_three_priorities_are_the_legacy_sets(): void
    {
        $this->assertCount(7, Channel::cases());
        $this->assertSame(['normale', 'importante', 'urgente'], array_map(
            static fn (Priority $p): string => $p->value,
            Priority::cases(),
        ));
    }

    #[Test]
    public function a_reference_is_direction_year_and_a_four_digit_padded_number(): void
    {
        $this->assertSame('ENT-2026-0042', Reference::of(Direction::Incoming, 2026, 42)->value);
        $this->assertSame('SOR-2026-0001', Reference::of(Direction::Outgoing, 2026, 1)->value);
    }

    #[Test]
    public function the_number_is_not_truncated_past_four_digits(): void
    {
        // `sprintf('%04d')` pads and never cuts (`_doc_lib.php:123`).
        $this->assertSame('INT-2026-10000', Reference::of(Direction::Internal, 2026, 10000)->value);
    }

    #[Test]
    #[DataProvider('malformedReferences')]
    public function a_malformed_reference_is_refused(string $raw): void
    {
        $this->expectException(\DomainException::class);

        Reference::fromString($raw);
    }

    /** @return iterable<string, array{string}> */
    public static function malformedReferences(): iterable
    {
        yield 'lowercase prefix' => ['ent-2026-0001'];
        yield 'unknown prefix' => ['XXX-2026-0001'];
        yield 'two-digit year' => ['ENT-26-0001'];
        yield 'no number' => ['ENT-2026-'];
        yield 'trailing text' => ['ENT-2026-0001 '];
    }

    #[Test]
    public function a_reference_parses_back_into_its_parts(): void
    {
        $this->assertSame(
            ['prefix' => 'SOR', 'year' => 2026, 'number' => 7],
            Reference::fromString('SOR-2026-0007')->parts(),
        );
    }

    #[Test]
    public function a_reference_cannot_start_at_zero(): void
    {
        $this->expectException(\DomainException::class);

        Reference::of(Direction::Incoming, 2026, 0);
    }
}
