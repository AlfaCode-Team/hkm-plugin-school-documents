<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolDocuments\API\Contracts\SchoolDocumentsContract;
use Plugins\SchoolDocuments\API\DTO\DocumentFilter;
use Plugins\SchoolDocuments\API\DTO\RegisterDocumentCommand;
use Plugins\SchoolDocuments\Tests\Support\DocumentHarness;

/**
 * The register's list, read against the REAL migrated schema
 * (`database/tenant-template`, through MigratedSqlite), the way the page reads it.
 *
 * What the page depends on, each pinned here:
 *   — paging: pages do not overlap, and `total` is the filter's count, not the page's
 *   — the window is clamped, and the clamped value is the one reported
 *   — a search term's `%` `_` `!` are text, not LIKE syntax (ESCAPE '!')
 *   — the kind (direction) and overdue filters select what they say
 */
final class RegisterReadModelTest extends TestCase
{
    private DocumentHarness $h;
    private SchoolDocumentsContract $admin;

    protected function setUp(): void
    {
        $this->h     = new DocumentHarness('2026-11-15 10:00:00');
        $this->admin = $this->h->as(DocumentHarness::admin());
    }

    protected function tearDown(): void
    {
        $this->h->discard();
    }

    /** @param array<string, string> $extra */
    private function letter(string $subject, string $direction = 'incoming', string $receivedOn = '2026-11-10', array $extra = []): string
    {
        return $this->admin->register(RegisterDocumentCommand::fromArray($extra + [
            'subject'     => $subject,
            'doc_type'    => 'Lettre',
            'direction'   => $direction,
            'received_on' => $receivedOn,
        ]))->id;
    }

    #[Test]
    public function pages_do_not_overlap_and_the_total_is_the_filters_count_not_the_pages(): void
    {
        // Five rows with the SAME received_on: the order is decided by the id
        // tiebreak alone, so an unstable ORDER BY would show up as a repeated
        // or missing row between two pages.
        for ($i = 1; $i <= 5; $i++) {
            $this->letter("Lettre {$i}");
        }

        $seen = [];

        foreach ([0, 2, 4] as $offset) {
            $page = $this->admin->listDocuments(new DocumentFilter(limit: 2, offset: $offset));

            $this->assertSame(5, $page->total, 'total is the whole filtered set, on every page');
            $this->assertSame($offset, $page->offset);

            foreach ($page->documents as $d) {
                $seen[] = $d->id;
            }
        }

        $this->assertCount(5, $seen);
        $this->assertCount(5, array_unique($seen), 'no row on two pages');
    }

    #[Test]
    public function the_window_is_clamped_and_the_clamped_window_is_the_one_reported(): void
    {
        $this->letter('Seule');

        $page = $this->admin->listDocuments(new DocumentFilter(limit: 99999, offset: -7));

        $this->assertSame(DocumentFilter::MAX_LIMIT, $page->limit, 'a huge limit is reported as the clamp');
        $this->assertSame(0, $page->offset, 'a negative offset is reported as 0');
        $this->assertCount(1, $page->documents);
    }

    #[Test]
    public function a_percent_sign_in_a_search_is_text_not_a_wildcard(): void
    {
        $this->letter('Budget 100% approuvé');
        $this->letter('Budget 1000 approuvé');

        $page = $this->admin->listDocuments(new DocumentFilter(search: '100%'));

        // Unescaped, "100%" becomes "%100%%" and matches BOTH rows.
        $this->assertSame(1, $page->total);
        $this->assertStringContainsString('100%', $page->documents[0]->row['subject']);
    }

    #[Test]
    public function an_underscore_in_a_search_is_text_not_a_single_character_wildcard(): void
    {
        $this->letter('Rapport_final');
        $this->letter('Rapport final');

        $page = $this->admin->listDocuments(new DocumentFilter(search: 'Rapport_final'));

        // Unescaped, "_" matches any one character, so BOTH rows would match.
        $this->assertSame(1, $page->total);
        $this->assertSame('Rapport_final', $page->documents[0]->row['subject']);
    }

    #[Test]
    public function an_exclamation_mark_in_a_search_is_text_because_it_is_the_escape_character(): void
    {
        $this->letter('Urgent!!');
        $this->letter('Urgent');

        $page = $this->admin->listDocuments(new DocumentFilter(search: '!'));

        $this->assertSame(1, $page->total);
        $this->assertSame('Urgent!!', $page->documents[0]->row['subject']);
    }

    #[Test]
    public function the_kind_filter_selects_by_direction(): void
    {
        $this->letter('Entrante', 'incoming');
        $this->letter('Sortante', 'outgoing');

        $page = $this->admin->listDocuments(new DocumentFilter(direction: 'outgoing'));

        $this->assertSame(1, $page->total);
        $this->assertSame('Sortante', $page->documents[0]->row['subject']);
    }

    #[Test]
    public function the_overdue_view_selects_only_open_letters_past_their_due_date(): void
    {
        $this->letter('En retard', 'incoming', '2026-11-01', ['due_date' => '2026-11-05']);
        $this->letter('Pas encore', 'incoming', '2026-11-01', ['due_date' => '2026-12-05']);
        $this->letter('Sans échéance', 'incoming', '2026-11-01');

        $page = $this->admin->listDocuments(new DocumentFilter(view: 'overdue'));

        $this->assertSame(1, $page->total);
        $this->assertSame('En retard', $page->documents[0]->row['subject']);
        $this->assertSame(1, $page->documents[0]->row['is_overdue']);
    }

    #[Test]
    public function the_summary_is_the_whole_register_on_every_page_not_the_page(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $this->letter("Lettre {$i}");
        }

        $page = $this->admin->listDocuments(new DocumentFilter(limit: 1, offset: 0));

        $this->assertCount(1, $page->documents);
        $this->assertSame(3, $page->summary['total']);
    }
}
