<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Application\Contracts;

/**
 * OPTIONAL. Every storage key the adapter currently holds.
 *
 * `StoragePort` has no listing method, so from the port alone a stored object
 * that no row points at cannot be seen. The data-quality report needs this to
 * count it. A project whose storage can list binds an implementation; one that
 * cannot leaves it unbound, and the report then says so instead of reporting a
 * clean store it never checked (docs/PORT.md §2).
 */
interface StoredObjectInventory
{
    /** @return iterable<string> */
    public function keys(): iterable;
}
