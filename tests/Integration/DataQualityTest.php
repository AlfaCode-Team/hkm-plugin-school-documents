<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolDocuments\API\DTO\RegisterDocumentCommand;
use Plugins\SchoolDocuments\Tests\Support\DocumentHarness;
use Plugins\SchoolDocuments\Tests\Support\FixedOwners;
use Plugins\SchoolDocuments\Tests\Support\FixedStaff;

/**
 * Each check fires on its own bad row and on nothing else.
 *
 * The baseline is a clean register with every port able to answer. A check is
 * tested by planting ONE fault and asserting the report holds exactly that key.
 * A check that also fires on the fault of another check is a check that cannot
 * tell them apart, and a school would fix the wrong thing.
 */
final class DataQualityTest extends TestCase
{
    /** @param array<string, bool> $staff @param array<string, bool> $owners */
    private function harness(array $staff = ['S-7' => true], array $owners = ['student:E-1' => true], bool $inventory = true): DocumentHarness
    {
        $staffRoll = [];

        foreach ($staff as $id => $active) {
            $staffRoll[$id] = ['active' => $active, 'name' => 'Nom ' . $id];
        }

        return new DocumentHarness(
            staff: new FixedStaff($staffRoll),
            owners: new FixedOwners($owners),
            withInventory: $inventory,
        );
    }

    /** A clean letter for the baseline, through the real service. Returns its id. */
    private function baseLetter(DocumentHarness $h): string
    {
        return $h->as(DocumentHarness::admin())->register(RegisterDocumentCommand::fromArray([
            'subject' => 'Lettre de base', 'direction' => 'incoming',
        ]))->id;
    }

    #[Test]
    public function a_clean_register_reports_nothing(): void
    {
        $h = $this->harness();
        $this->baseLetter($h);

        $this->assertSame([], $h->as(DocumentHarness::admin())->dataQualityReport());

        $h->discard();
    }

    /**
     * @return iterable<string, array{string, \Closure(DocumentHarness, string): void, array<string, mixed>}>
     *   name => [the check's key, the fault to plant, harness options]
     */
    public static function faults(): iterable
    {
        yield 'sans_reference' => ['sans_reference', static function (DocumentHarness $h, string $id): void {
            $h->db->execute("UPDATE school_documents SET reference = '' WHERE document_id = :d", ['d' => $id]);
        }, []];

        yield 'cloture_sans_date' => ['cloture_sans_date', static function (DocumentHarness $h, string $id): void {
            $h->db->execute("UPDATE school_documents SET status = 'clos' WHERE document_id = :d", ['d' => $id]);
        }, []];

        yield 'ouvert_avec_date_de_cloture' => ['ouvert_avec_date_de_cloture', static function (DocumentHarness $h, string $id): void {
            $h->db->execute("UPDATE school_documents SET closed_at = '2026-11-12 09:00:00' WHERE document_id = :d", ['d' => $id]);
        }, []];

        yield 'sans_trace_de_creation' => ['sans_trace_de_creation', static function (DocumentHarness $h, string $id): void {
            $h->db->execute("INSERT INTO school_documents (document_id, reference, subject, created_at, updated_at)
                VALUES ('DOC00000000000099', 'SOR-2026-0001', 'Sans journal', '2026-11-12 09:00:00', '2026-11-12 09:00:00')", []);
        }, []];

        yield 'fichier_sans_document' => ['fichier_sans_document', static function (DocumentHarness $h, string $id): void {
            $h->storage->objects['orphelin.pdf'] = 'x';
            $h->db->execute("INSERT INTO school_document_files (file_id, document_id, stored_name, size_bytes, created_at)
                VALUES ('FIL00000000000099', 'DOC00000000000098', 'orphelin.pdf', 10, '2026-11-12 09:00:00')", []);
        }, []];

        yield 'fichier_de_taille_nulle' => ['fichier_de_taille_nulle', static function (DocumentHarness $h, string $id): void {
            $h->storage->objects['vide.pdf'] = '';
            $h->db->execute("INSERT INTO school_document_files (file_id, document_id, stored_name, size_bytes, created_at)
                VALUES ('FIL00000000000099', :d, 'vide.pdf', 0, '2026-11-12 09:00:00')", ['d' => $id]);
        }, []];

        yield 'affectation_sans_nom' => ['affectation_sans_nom', static function (DocumentHarness $h, string $id): void {
            $h->db->execute("UPDATE school_documents SET assigned_to = 'S-7', assigned_name = '' WHERE document_id = :d", ['d' => $id]);
        }, []];

        yield 'personne_sans_fichier' => ['personne_sans_fichier', static function (DocumentHarness $h, string $id): void {
            // The stored name is empty, so the storage key '' must exist for the storage check to pass.
            $h->storage->objects[''] = 'x';
            $h->db->execute("INSERT INTO person_documents (person_document_id, owner_kind, owner_id, stored_name, created_at)
                VALUES ('PER00000000000099', 'student', 'E-1', '', '2026-11-12 09:00:00')", []);
        }, []];

        yield 'compteur_en_retard' => ['compteur_en_retard', static function (DocumentHarness $h, string $id): void {
            $h->db->execute("UPDATE school_document_counters SET last_no = 0", []);
        }, []];

        yield 'pieces_absentes_du_stockage' => ['pieces_absentes_du_stockage', static function (DocumentHarness $h, string $id): void {
            $h->db->execute("INSERT INTO school_document_files (file_id, document_id, stored_name, size_bytes, created_at)
                VALUES ('FIL00000000000099', :d, 'disparu.pdf', 10, '2026-11-12 09:00:00')", ['d' => $id]);
        }, []];

        yield 'objets_orphelins' => ['objets_orphelins', static function (DocumentHarness $h, string $id): void {
            $h->storage->objects['perdu.pdf'] = 'x';
        }, []];

        yield 'inventaire_non_fourni' => ['inventaire_non_fourni', static function (DocumentHarness $h, string $id): void {
        }, ['inventory' => false]];

        yield 'affectation_a_personne_inactive' => ['affectation_a_personne_inactive', static function (DocumentHarness $h, string $id): void {
            $h->db->execute("UPDATE school_documents SET assigned_to = 'S-9', assigned_name = 'Parti' WHERE document_id = :d", ['d' => $id]);
        }, ['staff' => ['S-7' => true, 'S-9' => false]]];

        yield 'affectation_non_verifiable' => ['affectation_non_verifiable', static function (DocumentHarness $h, string $id): void {
            $h->db->execute("UPDATE school_documents SET assigned_to = 'S-8', assigned_name = 'Inconnu' WHERE document_id = :d", ['d' => $id]);
        }, []];

        yield 'dossier_de_personne_inconnue' => ['dossier_de_personne_inconnue', static function (DocumentHarness $h, string $id): void {
            $h->storage->objects['dossier.pdf'] = 'x';
            $h->db->execute("INSERT INTO person_documents (person_document_id, owner_kind, owner_id, stored_name, created_at)
                VALUES ('PER00000000000099', 'student', 'E-9', 'dossier.pdf', '2026-11-12 09:00:00')", []);
        }, ['owners' => ['student:E-1' => true, 'student:E-9' => false]]];

        yield 'dossier_non_verifiable' => ['dossier_non_verifiable', static function (DocumentHarness $h, string $id): void {
            $h->storage->objects['dossier.pdf'] = 'x';
            $h->db->execute("INSERT INTO person_documents (person_document_id, owner_kind, owner_id, stored_name, created_at)
                VALUES ('PER00000000000099', 'student', 'E-8', 'dossier.pdf', '2026-11-12 09:00:00')", []);
        }, []];
    }

    #[Test]
    #[DataProvider('faults')]
    public function each_check_fires_on_its_own_fault_and_on_nothing_else(string $key, \Closure $plant, array $options): void
    {
        $h = $this->harness(
            staff: $options['staff'] ?? ['S-7' => true],
            owners: $options['owners'] ?? ['student:E-1' => true],
            inventory: $options['inventory'] ?? true,
        );
        $id = $this->baseLetter($h);

        $plant($h, $id);
        $report = $h->as(DocumentHarness::admin())->dataQualityReport();

        $this->assertSame([$key], array_keys($report), 'the report holds exactly the planted fault');

        $h->discard();
    }

    #[Test]
    public function a_counter_that_lags_is_reported_with_the_count_of_lagging_counters(): void
    {
        $h = $this->harness();
        $this->baseLetter($h);
        $h->db->execute("UPDATE school_document_counters SET last_no = 0", []);

        $this->assertSame(1, $h->as(DocumentHarness::admin())->dataQualityReport()['compteur_en_retard']);

        $h->discard();
    }

    #[Test]
    public function a_count_is_reported_as_a_number_not_as_a_boolean(): void
    {
        $h = $this->harness();
        $id = $this->baseLetter($h);
        $h->db->execute("UPDATE school_documents SET reference = '' WHERE document_id = :d", ['d' => $id]);

        $this->assertSame(1, $h->as(DocumentHarness::admin())->dataQualityReport()['sans_reference']);

        $h->discard();
    }
}
