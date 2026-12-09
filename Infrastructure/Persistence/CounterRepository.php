<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\SchoolDocuments\Domain\Register\Direction;

/**
 * Issues the next register number for a year and a direction.
 *
 * MUST RUN INSIDE THE CALLER'S TRANSACTION. The row it writes stays locked
 * until that transaction ends, so two registrations cannot be handed the same
 * number. The same is true of the legacy's `documents/_doc_lib.php:108-112`, which does
 * it in one `INSERT … ON DUPLICATE KEY UPDATE` — the comment there says "FOR
 * UPDATE", which it is not, but the outcome holds on InnoDB (see
 * `2026_11_12_000104` for the measurement).
 *
 * THREE PORTABLE STATEMENTS, NOT ONE:
 *   1. insert the row at zero if absent            ({@see DatabasePort::upsert()}, insert-only)
 *   2. add one to it                               (a relative UPDATE)
 *   3. read back the value this transaction wrote  (sees its own write)
 * A repository may not hand-write `ON DUPLICATE KEY` (CLAUDE.md), and `upsert()`
 * cannot express `last_no + 1`. So the increment is an UPDATE.
 *
 * THE GUARD IS NOT THIS CLASS. If this ever handed out a number twice, the
 * UNIQUE index on `school_documents.reference` would refuse the second
 * INSERT, and the registration would roll back. `NumberingFlowTest` proves it
 * by bypassing this class.
 */
final class CounterRepository
{
    public function __construct(private readonly DatabasePort $db) {}

    public function allocate(int $year, Direction $direction): int
    {
        $prefix = $direction->prefix();

        try {
            $this->db->upsert(
                'school_document_counters',
                ['year' => $year, 'prefix' => $prefix, 'last_no' => 0],
                ['year', 'prefix'],
                [],
            );

            $this->db->execute(
                'UPDATE school_document_counters SET last_no = last_no + 1 WHERE year = :y AND prefix = :p',
                ['y' => $year, 'p' => $prefix],
            );

            $row = $this->db->queryOne(
                'SELECT last_no FROM school_document_counters WHERE year = :y AND prefix = :p',
                ['y' => $year, 'p' => $prefix],
            );
        } catch (\PDOException $e) {
            throw new RepositoryException(
                'Impossible d’attribuer un numéro de référence.',
                layer: 'repository.counters',
                previous: $e,
            );
        }

        if ($row === null || (int) $row['last_no'] < 1) {
            throw new RepositoryException(
                'Le compteur de référence est absent après son attribution.',
                layer: 'repository.counters',
            );
        }

        return (int) $row['last_no'];
    }

    /**
     * Every counter row, for the report that checks no counter lags the
     * references already issued.
     *
     * @return list<array{year: int, prefix: string, last_no: int}>
     */
    public function all(): array
    {
        try {
            $rows = $this->db->query('SELECT year, prefix, last_no FROM school_document_counters', []);
        } catch (\PDOException $e) {
            throw new RepositoryException('Échec de la lecture des compteurs.', layer: 'repository.counters', previous: $e);
        }

        return array_map(
            static fn (array $r): array => [
                'year'    => (int) $r['year'],
                'prefix'  => (string) $r['prefix'],
                'last_no' => (int) $r['last_no'],
            ],
            $rows,
        );
    }
}
