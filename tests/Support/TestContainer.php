<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Support;

use Psr\Container\ContainerInterface;

/**
 * The smallest PSR-11 container `EventBus` will accept.
 *
 * `EventBus::__construct()` requires one — it resolves listeners through it so
 * a listener with constructor arguments can be autowired — and the integration
 * suite does not build a kernel. A map is enough: it holds the recording
 * listener, and `get()` on anything else throws, which is what a container
 * should do rather than returning null.
 */
final class TestContainer implements ContainerInterface
{
    /** @param array<string, object> $entries */
    public function __construct(private array $entries = []) {}

    public function set(string $id, object $entry): void
    {
        $this->entries[$id] = $entry;
    }

    public function get(string $id): object
    {
        return $this->entries[$id] ?? throw new class ("No entry for {$id}.")
            extends \RuntimeException implements \Psr\Container\NotFoundExceptionInterface {};
    }

    public function has(string $id): bool
    {
        return isset($this->entries[$id]);
    }
}
