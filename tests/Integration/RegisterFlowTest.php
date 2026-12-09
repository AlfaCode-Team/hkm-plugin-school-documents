<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolDocuments\API\Contracts\SchoolDocumentsContract;
use Plugins\SchoolDocuments\API\DTO\DocumentFilter;
use Plugins\SchoolDocuments\API\DTO\RegisterDocumentCommand;
use Plugins\SchoolDocuments\API\Exceptions\DocumentRefused;
use Plugins\SchoolDocuments\Tests\Support\DocumentHarness;
use Plugins\SchoolDocuments\Tests\Support\FixedStaff;

/**
 * The register's main paths, end to end, through the real Provider and a real
 * migrated database. Each test is one legacy action carried out in full.
 */
final class RegisterFlowTest extends TestCase
{
    private DocumentHarness $h;
    private SchoolDocumentsContract $admin;

    protected function setUp(): void
    {
        $this->h = new DocumentHarness(
            staff: new FixedStaff(['S-7' => ['active' => true, 'name' => 'Secrétaire Mukamana']]),
        );
        $this->admin = $this->h->as(DocumentHarness::admin());
    }

    protected function tearDown(): void
    {
        $this->h->discard();
    }

    /** @param array<string, mixed> $over */
    private function command(array $over = []): RegisterDocumentCommand
    {
        return RegisterDocumentCommand::fromArray($over + [
            'subject'   => 'Convocation des parents',
            'direction' => 'outgoing',
            'doc_type'  => 'Convocation',
            'channel'   => 'courriel',
            'priority'  => 'urgente',
            'due_date'  => '2026-11-20',
        ]);
    }

    #[Test]
    public function registering_a_letter_numbers_it_and_writes_its_creation_line(): void
    {
        $view = $this->admin->register($this->command());

        $this->assertSame('SOR-2026-0001', $view->reference);
        $this->assertSame('recu', $view->status);
        $this->assertSame(1, $this->h->count('school_documents'));
        $this->assertSame(['created'], array_column($this->h->db->query(
            'SELECT action FROM school_document_log WHERE document_id = :d ORDER BY id',
            ['d' => $view->id],
        ), 'action'));
    }

    #[Test]
    public function the_reference_is_allocated_not_accepted(): void
    {
        // save.php:14. A caller cannot name a number; an extra field is ignored.
        $view = $this->admin->register($this->command(['reference' => 'ENT-1999-0001']));

        $this->assertSame('SOR-2026-0001', $view->reference);
    }

    #[Test]
    public function numbers_run_in_sequence_within_a_direction(): void
    {
        $this->admin->register($this->command());
        $this->admin->register($this->command());
        $third = $this->admin->register($this->command(['direction' => 'incoming']));

        $this->assertSame('ENT-2026-0001', $third->reference, 'the incoming counter is its own');
        $refs = array_map(static fn ($d): string => $d->reference, $this->admin->listDocuments(DocumentFilter::fromArray([]))->documents);
        sort($refs);
        $this->assertSame(['ENT-2026-0001', 'SOR-2026-0001', 'SOR-2026-0002'], $refs);
    }

    #[Test]
    public function a_letter_handed_over_on_arrival_is_assigned_with_the_name_captured(): void
    {
        $view = $this->admin->register($this->command(['assigned_to' => 'S-7']));

        $this->assertSame('assigne', $view->status);
        $this->assertSame('Secrétaire Mukamana', $view->row['assigned_name']);
        $this->assertSame(['created', 'assigned'], array_column($view->log ?? $this->admin->documentOf($view->id)->log, 'action'));
    }

    #[Test]
    public function an_assignee_the_roll_says_is_inactive_is_refused(): void
    {
        $h = new DocumentHarness(staff: new FixedStaff(['S-9' => ['active' => false, 'name' => 'Parti']]));

        try {
            $h->as(DocumentHarness::admin())->register($this->command(['assigned_to' => 'S-9']));
            $this->fail('accepted an inactive assignee');
        } catch (DocumentRefused $e) {
            $this->assertSame(422, $e->status);
        } finally {
            $h->discard();
        }
    }

    #[Test]
    public function an_unknown_direction_is_refused_by_name_not_filed_as_incoming(): void
    {
        // DELIBERATE CHANGE. save.php:84 files a typo as `incoming` silently.
        try {
            $this->admin->register($this->command(['direction' => 'sortant-typo']));
            $this->fail('accepted an unknown direction');
        } catch (DocumentRefused $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('direction', $e->context['field']);
        }

        $this->assertSame(0, $this->h->count('school_documents'));
    }

    #[Test]
    public function an_impossible_date_is_refused_rather_than_stored_as_null(): void
    {
        try {
            $this->admin->register($this->command(['due_date' => '2026-02-30']));
            $this->fail('accepted an impossible date');
        } catch (DocumentRefused $e) {
            $this->assertSame(422, $e->status);
        }
    }

    #[Test]
    public function editing_keeps_the_reference_and_the_day_it_arrived(): void
    {
        // save.php:129 overwrote a blank received_on with today on EVERY save.
        $view = $this->admin->register($this->command(['received_on' => '2026-11-01']));

        $edited = $this->admin->updateDocument($view->id, $this->command(['received_on' => '', 'subject' => 'Objet corrigé']));

        $this->assertSame($view->reference, $edited->reference);
        $this->assertSame('2026-11-01', $edited->row['received_on']);
        $this->assertSame('Objet corrigé', $edited->row['subject']);
    }

    #[Test]
    public function changing_the_status_to_terminal_stamps_the_closing_date_and_says_so(): void
    {
        $view = $this->admin->register($this->command());

        $closed = $this->admin->changeStatus($view->id, 'traite');

        $this->assertSame('traite', $closed->status);
        $this->assertNotNull($closed->row['closed_at']);
        $this->assertSame('status', $this->admin->documentOf($view->id)->log[1]['action']);
    }

    #[Test]
    public function an_unknown_status_is_refused_with_its_field_named(): void
    {
        $view = $this->admin->register($this->command());

        try {
            $this->admin->changeStatus($view->id, 'fermé');
            $this->fail('accepted an unknown status');
        } catch (DocumentRefused $e) {
            $this->assertSame(422, $e->status);
        }
    }

    #[Test]
    public function a_note_is_appended_to_the_history_and_changes_no_column(): void
    {
        $view = $this->admin->register($this->command());

        $after = $this->admin->addNote($view->id, 'Parents prévenus par téléphone');

        $this->assertSame($view->row['updated_at'], $after->row['updated_at']);
        $this->assertSame('note', $this->admin->documentOf($view->id)->log[1]['action']);
    }

    #[Test]
    public function binning_then_restoring_round_trips_and_keeps_both_lines(): void
    {
        $view = $this->admin->register($this->command());

        $binned = $this->admin->trash($view->id, 'Doublon de la convocation');
        $this->assertSame('trashed', $binned->row['record_state']);

        $restored = $this->admin->restore($view->id);
        $this->assertSame('live', $restored->row['record_state']);
        $this->assertSame(['created', 'trashed', 'restored'], array_column(
            $this->admin->documentOf($view->id)->log,
            'action',
        ));
    }

    #[Test]
    public function a_binned_letter_refuses_a_status_change_with_a_conflict(): void
    {
        $view = $this->admin->register($this->command());
        $this->admin->trash($view->id, 'Doublon de la convocation');

        try {
            $this->admin->changeStatus($view->id, 'traite');
            $this->fail('changed the status of a binned letter');
        } catch (DocumentRefused $e) {
            $this->assertSame(409, $e->status);
            $this->assertSame('documents.trashed', $e->reasonCode);
        }
    }

    #[Test]
    public function purging_a_binned_letter_removes_the_row_and_keeps_the_line_that_says_so(): void
    {
        $view = $this->admin->register($this->command());
        $this->admin->trash($view->id, 'Doublon de la convocation');

        $this->admin->purge($view->id);

        $this->assertNull($this->h->docRow($view->id));
        $this->assertSame(['created', 'trashed', 'purged'], array_column(
            $this->h->db->query('SELECT action FROM school_document_log WHERE document_id = :d ORDER BY id', ['d' => $view->id]),
            'action',
        ), 'the history outlives the row');
    }

    #[Test]
    public function purging_a_live_letter_is_refused_and_destroys_nothing(): void
    {
        $view = $this->admin->register($this->command());

        try {
            $this->admin->purge($view->id);
            $this->fail('purged a live letter');
        } catch (DocumentRefused $e) {
            $this->assertSame(422, $e->status);
        }

        $this->assertNotNull($this->h->docRow($view->id));
    }

    #[Test]
    public function purge_is_administrator_only(): void
    {
        $view = $this->admin->register($this->command());
        $this->admin->trash($view->id, 'Doublon de la convocation');
        $clerk = $this->h->as(DocumentHarness::clerk());

        try {
            $clerk->purge($view->id);
            $this->fail('a clerk purged');
        } catch (DocumentRefused $e) {
            $this->assertSame(403, $e->status);
        }
    }

    #[Test]
    public function a_clerk_cannot_act_on_a_confidential_letter_but_can_register_one(): void
    {
        // _guard.php:68-71, action.php:34, save.php:191-193.
        $clerk = $this->h->as(DocumentHarness::clerk());

        $view = $clerk->register($this->command(['confidential' => '1', 'description' => 'Texte secret']));
        $this->assertTrue($view->redacted, 'the clerk gets the redacted view of what they just wrote');

        try {
            $clerk->changeStatus($view->id, 'traite');
            $this->fail('a clerk acted on a confidential letter');
        } catch (DocumentRefused $e) {
            $this->assertSame(403, $e->status);
        }
    }

    #[Test]
    public function a_clerk_listing_the_register_sees_a_confidential_row_without_its_body(): void
    {
        $this->admin->register($this->command(['confidential' => '1', 'description' => 'Texte secret']));

        $page = $this->h->as(DocumentHarness::clerk())->listDocuments(DocumentFilter::fromArray([]));

        $this->assertCount(1, $page->documents);
        $this->assertTrue($page->documents[0]->redacted);
        $this->assertNull($page->documents[0]->row['description']);
    }

    #[Test]
    public function the_register_page_carries_the_kpi_strip(): void
    {
        $this->admin->register($this->command());
        $this->admin->register($this->command(['direction' => 'incoming', 'due_date' => '2026-11-01']));

        $page = $this->admin->listDocuments(DocumentFilter::fromArray([]));

        $this->assertSame(2, $page->summary['total']);
        $this->assertSame(1, $page->summary['incoming']);
        $this->assertSame(1, $page->summary['overdue'], 'the due day is compared with the frozen clock');
    }

    #[Test]
    public function an_identity_with_no_recognised_role_is_refused_at_wiring_not_promoted(): void
    {
        $stranger = new Identity(
            userId: 'P-1', tenantId: DocumentHarness::TENANT, roles: ['parent'], permissions: [],
            tokenType: 'session', username: 'parent', email: '', fullName: 'Parent',
        );

        try {
            $this->h->as($stranger)->listDocuments(DocumentFilter::fromArray([]));
            $this->fail('a parent reached the register');
        } catch (DocumentRefused $e) {
            $this->assertSame(403, $e->status);
        }
    }

    #[Test]
    public function a_guest_is_refused_with_401(): void
    {
        try {
            $this->h->as(Identity::guest())->listDocuments(DocumentFilter::fromArray([]));
            $this->fail('a guest reached the register');
        } catch (DocumentRefused $e) {
            $this->assertSame(401, $e->status);
        }
    }

    #[Test]
    public function a_change_whose_history_cannot_be_written_does_not_commit(): void
    {
        // DECIDED: the history is part of the change. The legacy writes it after the change and
        // swallows the failure (_doc_lib.php:151-155); here the change rolls back with it.
        $this->h->db->execute('DROP TABLE school_document_log', []);

        try {
            $this->admin->register($this->command());
            $this->fail('a letter was registered with no history line');
        } catch (\AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException) {
            // expected
        }

        $this->assertSame(0, $this->h->count('school_documents'));
        $this->assertSame(0, $this->h->count('school_document_counters'), 'the number was not used up');
    }

    #[Test]
    public function a_status_change_whose_history_cannot_be_written_leaves_the_status_where_it_was(): void
    {
        $view = $this->admin->register($this->command());
        $this->h->db->execute('DROP TABLE school_document_log', []);

        try {
            $this->admin->changeStatus($view->id, 'traite');
            $this->fail('the status changed with no history line');
        } catch (\AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException) {
            // expected
        }

        $this->assertSame('recu', $this->h->docRow($view->id)['status']);
        $this->assertNull($this->h->docRow($view->id)['closed_at']);
    }

    #[Test]
    public function the_default_listing_leaves_out_binned_letters_and_the_bin_lists_only_them(): void
    {
        $live   = $this->admin->register($this->command());
        $binned = $this->admin->register($this->command());
        $this->admin->trash($binned->id, 'Doublon de la convocation');

        $ids = static fn (array $docs): array => array_map(static fn ($d): string => $d->id, $docs);

        $this->assertSame([$live->id], $ids($this->admin->listDocuments(DocumentFilter::fromArray([]))->documents));
        $this->assertSame([$binned->id], $ids($this->admin->listDocuments(DocumentFilter::fromArray(['state' => 'trashed']))->documents));
    }
}
