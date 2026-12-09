<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\StoragePort;

/**
 * An in-memory {@see StoragePort}, with the failures a real store has.
 *
 * It exists because the suite must prove what happens when storage refuses a
 * write, a delete, or a read — and a real adapter cannot be made to do that on
 * demand. Every method records what it was asked, so a test can assert that a
 * refused read never opened a stream.
 *
 * `$readStreamCalls` is the evidence for the "the log comes before the bytes"
 * decision: a read whose log line cannot be written must leave this at zero.
 */
class MemoryStorage implements StoragePort
{
    /** @var array<string, string> key => bytes */
    public array $objects = [];

    public int $readStreamCalls = 0;

    public int $readRangeCalls = 0;

    /** @var list<string> keys handed to delete(), in order */
    public array $deleted = [];

    /** Fail the next delete() call. */
    public bool $failNextDelete = false;

    /** Fail every storeStream() call. */
    public bool $failStore = false;

    /** Every key passed to storeStream(), in order. */
    public array $storedKeys = [];

    public function store(string $contents, string $filename, string $path = '', string $visibility = 'private'): string
    {
        $key = trim($path, '/') === '' ? $filename : trim($path, '/') . '/' . $filename;
        $this->objects[$key] = $contents;

        return $key;
    }

    public function storeStream($resource, string $filename, string $path = '', string $visibility = 'private'): string
    {
        if ($this->failStore) {
            throw new \RuntimeException('storage refused the write');
        }

        $bytes = stream_get_contents($resource);
        $key   = trim($path, '/') === '' ? $filename : trim($path, '/') . '/' . $filename;

        $this->objects[$key] = $bytes === false ? '' : $bytes;
        $this->storedKeys[] = $key;

        return $key;
    }

    public function get(string $path): string
    {
        return $this->objects[$path] ?? throw new \RuntimeException('not found');
    }

    public function readStream(string $path)
    {
        $this->readStreamCalls++;

        $handle = fopen('php://memory', 'r+');
        fwrite($handle, $this->get($path));
        rewind($handle);

        return $handle;
    }

    public function temporaryUrl(string $path, int $expiresInSeconds = 3600): string
    {
        return 'memory://' . $path;
    }

    public function exists(string $path): bool
    {
        return array_key_exists($path, $this->objects);
    }

    public function delete(string $path): bool
    {
        $this->deleted[] = $path;

        if ($this->failNextDelete) {
            $this->failNextDelete = false;

            throw new \RuntimeException('storage refused the delete');
        }

        unset($this->objects[$path]);

        return true;
    }
}
