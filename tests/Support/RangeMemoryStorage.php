<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\RangeReadableStorage;

/**
 * A {@see MemoryStorage} that can also serve a range — the capability the
 * kernel makes OPTIONAL, so a test can cover both the capable and the plain
 * storage without a second fake drifting from the first.
 */
final class RangeMemoryStorage extends MemoryStorage implements RangeReadableStorage
{
    public function size(string $path): int
    {
        return strlen($this->get($path));
    }

    public function readRange(string $path, int $offset, ?int $length = null)
    {
        $this->readRangeCalls++;

        $bytes  = $this->get($path);
        $slice  = $length === null ? substr($bytes, $offset) : substr($bytes, $offset, $length);
        $handle = fopen('php://memory', 'r+');
        fwrite($handle, $slice);
        rewind($handle);

        return $handle;
    }
}
