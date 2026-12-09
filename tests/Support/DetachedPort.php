<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;

/**
 * A SECOND CONNECTION — the one the kernel builds the TransactionManager on.
 *
 * `OnDemandLoader:103` binds the manager with
 * `fn() => new TransactionManager($this->core->make(DatabasePort::class))`,
 * which reaches PAST the module container. Under the Database plugin's
 * TRANSIENT `DatabasePort` binding each `make()` is a NEW PDO handle, so the
 * manager brackets a connection the repositories never write through.
 *
 * This fake stands in for that handle in {@see
 * \Plugins\SchoolDocuments\Tests\Integration\ContractWiringTest}: it tracks its
 * own transaction state and touches no database at all, so a rollback taken on
 * it is provably decorative. A test that uses the REAL port here cannot tell
 * the rebind from its absence, which is how the first version of that test
 * passed with `Provider::register()`'s rebind deleted.
 *
 * Every query method throws: nothing in this plugin should ever read or write
 * through the manager's own handle, and if something does, the failure should
 * be loud rather than silently against the wrong connection.
 */
final class DetachedPort implements DatabasePort
{
    private bool $inTransaction = false;

    public int $begins = 0;

    /** @return array<int, array<string, mixed>> */
    public function query(string $sql, array $params = []): array
    {
        throw $this->unreachable();
    }

    /** @return array<string, mixed>|null */
    public function queryOne(string $sql, array $params = []): ?array
    {
        throw $this->unreachable();
    }

    public function execute(string $sql, array $params = []): int
    {
        throw $this->unreachable();
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string>         $conflictColumns
     * @param list<string>|null    $updateColumns
     */
    public function upsert(
        string $table,
        array $values,
        array $conflictColumns,
        ?array $updateColumns = null,
    ): int {
        throw $this->unreachable();
    }

    public function lastInsertId(?string $sequence = null): string
    {
        throw $this->unreachable();
    }

    public function beginTransaction(): void
    {
        $this->begins++;
        $this->inTransaction = true;
    }

    public function commit(): void
    {
        $this->inTransaction = false;
    }

    public function rollback(): void
    {
        $this->inTransaction = false;
    }

    public function inTransaction(): bool
    {
        return $this->inTransaction;
    }

    private function unreachable(): \RuntimeException
    {
        return new \RuntimeException(
            'DetachedPort was queried: something resolved the kernel\'s own '
            . 'DatabasePort instead of the module\'s RequestConnection.',
        );
    }
}
