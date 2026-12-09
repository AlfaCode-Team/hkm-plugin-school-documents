<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolDocuments\Domain\Register\Document;
use Plugins\SchoolDocuments\Domain\Register\DocumentFields;
use Plugins\SchoolDocuments\Domain\Register\DocumentStatus;
use Plugins\SchoolDocuments\Domain\Register\Events\DocumentLoggedDomainEvent;
use Plugins\SchoolDocuments\Domain\Shared\Author;

/**
 * The register's rules, on the entity, with no database.
 *
 * Every rule here answers a branch of `documents/api/action.php` or
 * `save.php`. Where the port deliberately differs from the legacy, the test
 * names the difference, so reversing it reads as reversing a decision.
 */
final class DocumentTest extends TestCase
{
    private \DateTimeImmutable $at;

    protected function setUp(): void
    {
        $this->at = new \DateTimeImmutable('2026-11-12 09:00:00');
    }

    private function admin(): Author
    {
        return Author::of('admin', 'A-1', 'Directeur');
    }

    private function clerk(): Author
    {
        return Author::of('staff', 'S-7', 'Secrétaire');
    }

    /** @param array<string, mixed> $over */
    private function fields(array $over = []): DocumentFields
    {
        return DocumentFields::of(
            subject:     $over['subject'] ?? 'Facture fournisseur',
            direction:   $over['direction'] ?? \Plugins\SchoolDocuments\Domain\Register\Direction::Incoming,
            status:      $over['status'] ?? DocumentStatus::Recu,
            assignedTo:  $over['assignedTo'] ?? '',
            assignedName: $over['assignedName'] ?? '',
            receivedOn:  '2026-11-12',
            dueDate:     $over['dueDate'] ?? null,
            confidential: $over['confidential'] ?? false,
        );
    }

    private function fresh(array $over = []): Document
    {
        return Document::register('DOC0123456789ABCD', 'ENT-2026-0001', $this->fields($over), $this->admin(), $this->at);
    }

    /** @return list<string> */
    private function actions(Document $doc): array
    {
        return array_map(static fn (DocumentLoggedDomainEvent $e): string => $e->action, $doc->releaseEvents());
    }

    // ── Registration ────────────────────────────────────────────────────────

    #[Test]
    public function a_new_letter_records_one_creation_line(): void
    {
        $doc = $this->fresh();

        $this->assertSame(['created'], $this->actions($doc));
        $this->assertSame(DocumentStatus::Recu, $doc->fields()->status);
    }

    #[Test]
    public function a_letter_handed_over_on_arrival_is_assigned_and_says_so(): void
    {
        // save.php:111-113 — the status follows the name beside it.
        $doc = $this->fresh(['assignedTo' => 'S-7', 'assignedName' => 'Secrétaire']);

        $this->assertSame(DocumentStatus::Assigne, $doc->fields()->status);
        $this->assertSame(['created', 'assigned'], $this->actions($doc));
    }

    #[Test]
    public function a_letter_created_already_terminal_is_closed_at_once(): void
    {
        // DELIBERATE CHANGE. save.php:150-170 writes `status` with no `closed_at`,
        // so a letter created straight into `traite` shows as overdue for ever.
        $doc = $this->fresh(['status' => DocumentStatus::Traite]);

        $this->assertNotNull($doc->closedAt());
        $this->assertEquals($this->at, $doc->closedAt());
    }

    #[Test]
    public function an_open_letter_has_no_closing_date(): void
    {
        $this->assertNull($this->fresh()->closedAt());
    }

    // ── Status ──────────────────────────────────────────────────────────────

    #[Test]
    public function reaching_a_terminal_status_stamps_the_closing_date(): void
    {
        $doc = $this->fresh();

        $this->assertTrue($doc->changeStatus(DocumentStatus::Traite, $this->admin(), $this->at));
        $this->assertEquals($this->at, $doc->closedAt());
    }

    #[Test]
    public function leaving_a_terminal_status_clears_the_closing_date(): void
    {
        // action.php:46-48 — a reopened letter must not carry a stale closing date.
        $doc = $this->fresh();
        $doc->changeStatus(DocumentStatus::Clos, $this->admin(), $this->at);

        $doc->changeStatus(DocumentStatus::EnCours, $this->admin(), $this->at);

        $this->assertNull($doc->closedAt());
    }

    #[Test]
    public function a_status_change_to_the_same_status_records_nothing(): void
    {
        // action.php:44 answers "Statut inchangé." and writes no line.
        $doc = $this->fresh();
        $doc->releaseEvents();

        $this->assertFalse($doc->changeStatus(DocumentStatus::Recu, $this->admin(), $this->at));
        $this->assertSame([], $doc->releaseEvents());
    }

    #[Test]
    public function a_status_change_records_both_ends_of_the_move(): void
    {
        $doc = $this->fresh();
        $doc->releaseEvents();

        $doc->changeStatus(DocumentStatus::EnCours, $this->admin(), $this->at);

        $events = $doc->releaseEvents();
        $this->assertSame('status', $events[0]->action);
        $this->assertSame('recu', $events[0]->from);
        $this->assertSame('en_cours', $events[0]->to);
    }

    // ── Assignment ──────────────────────────────────────────────────────────

    #[Test]
    public function handing_over_a_new_letter_moves_it_to_assigned(): void
    {
        $doc = $this->fresh();

        $doc->assign('S-7', 'Secrétaire', $this->admin(), $this->at);

        $this->assertSame(DocumentStatus::Assigne, $doc->fields()->status);
        $this->assertSame('S-7', $doc->fields()->assignedTo);
    }

    #[Test]
    public function taking_the_assignment_back_from_an_assigned_letter_returns_it_to_in_progress(): void
    {
        // action.php:84-85 — "taking the assignment back puts it there again".
        $doc = $this->fresh(['assignedTo' => 'S-7', 'assignedName' => 'Secrétaire']);

        $doc->assign('', '', $this->admin(), $this->at);

        $this->assertSame(DocumentStatus::EnCours, $doc->fields()->status);
        $this->assertSame('', $doc->fields()->assignedName);
    }

    #[Test]
    public function reassigning_a_letter_already_closed_leaves_its_status_alone(): void
    {
        $doc = $this->fresh(['status' => DocumentStatus::Traite]);

        $doc->assign('S-7', 'Secrétaire', $this->admin(), $this->at);

        $this->assertSame(DocumentStatus::Traite, $doc->fields()->status);
    }

    // ── Edit ────────────────────────────────────────────────────────────────

    #[Test]
    public function an_edit_always_records_a_line_and_adds_assignment_and_status_lines_when_they_moved(): void
    {
        $doc = $this->fresh();
        $doc->releaseEvents();

        $doc->edit($this->fields(['status' => DocumentStatus::Traite, 'assignedTo' => 'S-7', 'assignedName' => 'Secrétaire']),
            $this->admin(), $this->at);

        $this->assertSame(['assigned', 'status', 'edited'], array_map(
            static fn (DocumentLoggedDomainEvent $e): string => $e->action,
            $doc->releaseEvents(),
        ));
    }

    #[Test]
    public function an_edit_that_moves_status_to_terminal_stamps_the_closing_date(): void
    {
        // save.php:196-206 wrote `status` and left `closed_at` alone. Here the
        // edit path applies the same rule the status action does.
        $doc = $this->fresh();

        $doc->edit($this->fields(['status' => DocumentStatus::Clos]), $this->admin(), $this->at);

        $this->assertEquals($this->at, $doc->closedAt());
    }

    // ── Notes, attachments ──────────────────────────────────────────────────

    #[Test]
    public function a_note_shorter_than_two_characters_is_refused(): void
    {
        $this->expectException(\DomainException::class);

        $this->fresh()->addNote(' a ', $this->admin(), $this->at);
    }

    #[Test]
    public function a_note_is_recorded_with_its_text_and_changes_no_column(): void
    {
        $doc = $this->fresh();
        $updated = $doc->updatedAt();
        $doc->releaseEvents();

        $doc->addNote('Appel passé au fournisseur', $this->admin(), $this->at);

        $events = $doc->releaseEvents();
        $this->assertSame('note', $events[0]->action);
        $this->assertSame('Appel passé au fournisseur', $events[0]->detail);
        $this->assertEquals($updated, $doc->updatedAt());
    }

    #[Test]
    public function attaching_nothing_records_nothing(): void
    {
        $doc = $this->fresh();
        $doc->releaseEvents();

        $doc->recordAttachments(0, $this->admin(), $this->at);

        $this->assertSame([], $doc->releaseEvents());
    }

    #[Test]
    public function attaching_files_records_the_count_as_the_line_value(): void
    {
        // save.php:257-260 — the count, not the names, is what the history keeps.
        $doc = $this->fresh();
        $doc->releaseEvents();

        $doc->recordAttachments(3, $this->admin(), $this->at);

        $events = $doc->releaseEvents();
        $this->assertSame('file', $events[0]->action);
        $this->assertSame('3', $events[0]->to);
    }

    // ── The bin ─────────────────────────────────────────────────────────────

    #[Test]
    public function the_bin_needs_a_reason_of_at_least_five_characters(): void
    {
        // action.php:116-118.
        $this->expectException(\DomainException::class);

        $this->fresh()->trash('oups', $this->admin(), $this->at);
    }

    #[Test]
    public function binning_records_who_when_and_why(): void
    {
        $doc = $this->fresh();

        $doc->trash('Doublon de la lettre 0042', $this->admin(), $this->at);

        $this->assertTrue($doc->isTrashed());
        $this->assertSame('A-1', $doc->trashedBy());
        $this->assertSame('Doublon de la lettre 0042', $doc->trashReason());
    }

    #[Test]
    public function a_binned_letter_cannot_be_binned_again(): void
    {
        // action.php:126 answers 409 when the UPDATE matches no live row.
        $doc = $this->fresh();
        $doc->trash('Doublon de la lettre', $this->admin(), $this->at);

        $this->expectException(\DomainException::class);

        $doc->trash('Doublon de la lettre', $this->admin(), $this->at);
    }

    #[Test]
    public function a_binned_letter_refuses_every_action_except_restore_and_purge(): void
    {
        // DELIBERATE CHANGE. action.php:39-111 does not look at record_state, so a
        // binned letter could be closed. Here it cannot.
        $doc = $this->fresh();
        $doc->trash('Doublon de la lettre', $this->admin(), $this->at);

        $this->expectException(\DomainException::class);

        $doc->changeStatus(DocumentStatus::Traite, $this->admin(), $this->at);
    }

    #[Test]
    public function restoring_clears_the_bin_fields(): void
    {
        $doc = $this->fresh();
        $doc->trash('Doublon de la lettre', $this->admin(), $this->at);

        $doc->restore($this->admin(), $this->at);

        $this->assertFalse($doc->isTrashed());
        $this->assertNull($doc->trashReason());
        $this->assertNull($doc->trashedBy());
    }

    #[Test]
    public function restoring_a_live_letter_is_refused(): void
    {
        $this->expectException(\DomainException::class);

        $this->fresh()->restore($this->admin(), $this->at);
    }

    #[Test]
    public function only_a_binned_letter_can_be_purged(): void
    {
        // action.php:160-162 — the only path that destroys anything.
        $this->expectException(\DomainException::class);

        $this->fresh()->purge($this->admin(), $this->at);
    }

    #[Test]
    public function purging_records_a_line_that_outlives_the_row(): void
    {
        $doc = $this->fresh();
        $doc->trash('Doublon de la lettre', $this->admin(), $this->at);
        $doc->releaseEvents();

        $doc->purge($this->admin(), $this->at);

        $this->assertSame('purged', $doc->releaseEvents()[0]->action);
    }

    // ── Overdue, events, reconstitution ─────────────────────────────────────

    #[Test]
    public function an_open_letter_past_its_due_day_is_overdue(): void
    {
        $doc = $this->fresh(['dueDate' => '2026-11-10']);

        $this->assertTrue($doc->isOverdue($this->at));
    }

    #[Test]
    public function a_letter_due_today_is_not_yet_overdue(): void
    {
        $doc = $this->fresh(['dueDate' => '2026-11-12']);

        $this->assertFalse($doc->isOverdue($this->at));
    }

    #[Test]
    public function a_settled_letter_is_never_overdue(): void
    {
        $doc = $this->fresh(['dueDate' => '2026-11-01', 'status' => DocumentStatus::Traite]);

        $this->assertFalse($doc->isOverdue($this->at));
    }

    #[Test]
    public function releasing_events_empties_the_buffer(): void
    {
        $doc = $this->fresh();

        $this->assertCount(1, $doc->releaseEvents());
        $this->assertSame([], $doc->releaseEvents());
    }

    #[Test]
    public function reconstitution_records_nothing(): void
    {
        // Reading a row back must not add a line to its history.
        $doc = Document::reconstitute(
            id: 'DOC0123456789ABCD',
            reference: 'ENT-2026-0001',
            fields: $this->fields(),
            recordedBy: 'A-1',
            recordedByName: 'Directeur',
            trashed: false,
            closedAt: null,
            trashedAt: null,
            trashedBy: null,
            trashReason: null,
            createdAt: $this->at,
            updatedAt: $this->at,
        );

        $this->assertSame([], $doc->releaseEvents());
    }

    #[Test]
    public function an_edit_an_assignment_and_a_note_are_refused_on_a_binned_letter(): void
    {
        // Each action is a separate branch that must check the bin, not only the status change.
        $doc = $this->fresh();
        $doc->trash('Doublon de la lettre', $this->admin(), $this->at);

        $refusals = [
            'edit' => fn () => $doc->edit($this->fields(), $this->admin(), $this->at),
            'assign' => fn () => $doc->assign('S-7', 'Secrétaire', $this->admin(), $this->at),
            'note' => fn () => $doc->addNote('Une note valable', $this->admin(), $this->at),
            'attach' => fn () => $doc->recordAttachments(1, $this->admin(), $this->at),
        ];

        $refused = 0;

        foreach ($refusals as $action => $run) {
            try {
                $run();
                $this->fail("{$action} was accepted on a binned letter");
            } catch (\DomainException) {
                $refused++;
            }
        }

        $this->assertSame(count($refusals), $refused);
    }
}
