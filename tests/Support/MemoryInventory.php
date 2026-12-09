<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Support;

use Plugins\SchoolDocuments\Application\Contracts\StoredObjectInventory;

/** A storage listing, built from a {@see MemoryStorage}'s own keys. */
final class MemoryInventory implements StoredObjectInventory
{
    public function __construct(private readonly MemoryStorage $storage) {}

    /** @return iterable<string> */
    public function keys(): iterable
    {
        return array_keys($this->storage->objects);
    }
}
