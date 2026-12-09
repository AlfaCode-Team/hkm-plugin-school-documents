<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\SchoolDocuments\Domain\Register\Reference;

/**
 * The checks the DATABASE can answer on its own: counts of rows that should not
 * exist. The checks that need a port (is this file still in storage, is this
 * staff member still active) are answered by the service, which has the port.
 *
 * Each check is written so that it fires on its own row and on nothing else —
 * `DataQualityTest` plants one bad row per check and asserts exactly that key.
 *
 * Zeroes are omitted by the caller, so a clean database reports nothing.
 */
final class DataQualityRepository
{
    public function __construct(private readonly DatabasePort $db) {}

    /** @return array<string, int> check name => rows that fail it, zeroes removed */
    public function sqlChecks(): array
    {
        $checks = [
            // A letter with no register number cannot be cited.
            'sans_reference' =>
                "SELECT COUNT(*) AS n FROM school_documents WHERE reference = ''",

            // A finished letter with no closing date shows as overdue forever.
            'cloture_sans_date' =>
                "SELECT COUNT(*) AS n FROM school_documents
                 WHERE status IN ('traite', 'archive', 'clos') AND closed_at IS NULL",

            // A reopened letter that still carries its old closing date.
            'ouvert_avec_date_de_cloture' =>
                "SELECT COUNT(*) AS n FROM school_documents
                 WHERE status IN ('recu', 'en_cours', 'assigne') AND closed_at IS NOT NULL",

            // A letter whose history does not start with its creation. The legacy
            // swallows the history write (documents/_doc_lib.php:151-155), so this is how
            // that failure becomes visible.
            'sans_trace_de_creation' =>
                "SELECT COUNT(*) AS n FROM school_documents d
                 WHERE NOT EXISTS (
                    SELECT 1 FROM school_document_log l
                    WHERE l.document_id = d.document_id AND l.action = 'created')",

            // A scan whose letter is gone: a row nothing can reach through the register.
            'fichier_sans_document' =>
                "SELECT COUNT(*) AS n FROM school_document_files f
                 WHERE NOT EXISTS (
                    SELECT 1 FROM school_documents d WHERE d.document_id = f.document_id)",

            // A zero-byte scan was stored, which is a failed upload recorded as a success.
            'fichier_de_taille_nulle' =>
                'SELECT COUNT(*) AS n FROM school_document_files WHERE size_bytes = 0',

            // Handed to somebody, and the name was never captured.
            'affectation_sans_nom' =>
                "SELECT COUNT(*) AS n FROM school_documents WHERE assigned_to <> '' AND assigned_name = ''",

            // A person row that points at nothing.
            'personne_sans_fichier' =>
                "SELECT COUNT(*) AS n FROM person_documents WHERE stored_name = ''",
        ];

        $out = [];

        foreach ($checks as $name => $sql) {
            $n = $this->count($sql);

            if ($n > 0) {
                $out[$name] = $n;
            }
        }

        return $out;
    }

    /**
     * A counter that lags the references already issued would hand out a number
     * that is already taken, and the UNIQUE index would refuse it. The check
     * finds the lag before the refusal does.
     *
     * @param list<array{year: int, prefix: string, last_no: int}> $counters
     */
    public function counterLag(array $counters): int
    {
        try {
            $refs = $this->db->query('SELECT reference FROM school_documents', []);
        } catch (\PDOException $e) {
            throw new RepositoryException('Échec de la lecture des références.', layer: 'repository.quality', previous: $e);
        }

        $highest = [];

        foreach ($refs as $row) {
            if (preg_match('/^(ENT|SOR|INT)-(\d{4})-(\d{4,})$/', (string) $row['reference']) !== 1) {
                continue;
            }

            $p   = Reference::fromString((string) $row['reference'])->parts();
            $key = $p['prefix'] . '|' . $p['year'];

            $highest[$key] = max($highest[$key] ?? 0, $p['number']);
        }

        $lag = 0;

        foreach ($counters as $c) {
            $key = $c['prefix'] . '|' . $c['year'];

            if (($highest[$key] ?? 0) > $c['last_no']) {
                $lag++;
            }
        }

        return $lag;
    }

    /** @return list<string> the stored keys of every register file and person file */
    public function storedKeys(): array
    {
        try {
            $rows = $this->db->query(
                'SELECT stored_name FROM school_document_files
                 UNION ALL
                 SELECT stored_name FROM person_documents',
                [],
            );
        } catch (\PDOException $e) {
            throw new RepositoryException('Échec de la lecture des fichiers.', layer: 'repository.quality', previous: $e);
        }

        return array_map(static fn (array $r): string => (string) $r['stored_name'], $rows);
    }


    /**
     * Documents per assignee, for the staff check. Grouped in SQL so a school
     * with thousands of letters costs one query, not one per letter.
     *
     * @return array<string, int> staff id => documents assigned to them
     */
    public function assignedCounts(): array
    {
        try {
            $rows = $this->db->query(
                "SELECT assigned_to, COUNT(*) AS n FROM school_documents
                 WHERE assigned_to <> '' GROUP BY assigned_to",
                [],
            );
        } catch (\PDOException $e) {
            throw new RepositoryException('Échec de la lecture des affectations.', layer: 'repository.quality', previous: $e);
        }

        $out = [];

        foreach ($rows as $r) {
            $out[(string) $r['assigned_to']] = (int) $r['n'];
        }

        return $out;
    }

    /**
     * Person files per owner, for the roll check.
     *
     * @return list<array{kind: string, id: string, n: int}>
     */
    public function ownerCounts(): array
    {
        try {
            $rows = $this->db->query(
                'SELECT owner_kind, owner_id, COUNT(*) AS n FROM person_documents GROUP BY owner_kind, owner_id',
                [],
            );
        } catch (\PDOException $e) {
            throw new RepositoryException('Échec de la lecture des dossiers.', layer: 'repository.quality', previous: $e);
        }

        return array_map(
            static fn (array $r): array => ['kind' => (string) $r['owner_kind'], 'id' => (string) $r['owner_id'], 'n' => (int) $r['n']],
            $rows,
        );
    }
    private function count(string $sql): int
    {
        try {
            $row = $this->db->queryOne($sql, []);
        } catch (\PDOException $e) {
            throw new RepositoryException('Échec d’un contrôle de qualité.', layer: 'repository.quality', previous: $e);
        }

        return (int) ($row['n'] ?? 0);
    }
}
