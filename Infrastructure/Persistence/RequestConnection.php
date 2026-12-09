<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;

/**
 * The ONE DatabasePort this request uses, held so that everything shares it.
 *
 * The Database plugin binds `DatabasePort` TRANSIENT: each `make()` is a new
 * PDO handle. A provider that resolves the port twice gets two connections, and
 * a transaction on one does not cover writes made through the other — `begin()`
 * succeeds, the INSERTs run outside it, `rollback()` rolls back nothing.
 *
 * SHARING THE PORT AMONG THE REPOSITORIES IS NOT ENOUGH. The kernel's
 * `OnDemandLoader` builds the `TransactionManager` from the CORE container
 * (docs/PORT.md §4), so {@see \Plugins\SchoolDocuments\Provider::register()} rebinds
 * it onto this connection.
 *
 * The legacy has the same shape of gap: only `documents/api/save.php:144` and `documents/api/action.php:164`
 * open a transaction. `status`, `assign`, `note`, `trash` and `restore`
 * (`documents/api/action.php:39-152`) run in autocommit, so the row UPDATE and its history
 * line (`doc_log()`, which swallows its own failure) can disagree. The port
 * keeps the change and its line in one transaction.
 *
 * REQUEST-SCOPED. Bound in the ModuleContainer and discarded on `reset()`. A
 * connection held in the CoreContainer leaks across requests under OpenSwoole,
 * which under database-per-school means writing one school's register into
 * another school's database.
 */
final readonly class RequestConnection
{
    public function __construct(public DatabasePort $db) {}
}
