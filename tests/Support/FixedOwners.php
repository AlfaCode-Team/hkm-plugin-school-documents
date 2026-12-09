<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Support;

use Plugins\SchoolDocuments\Application\Contracts\OwnerRecognition;
use Plugins\SchoolDocuments\Domain\People\OwnerKind;

/** A list of people on the roll, keyed by `kind:id`. Unlisted answers `null`. */
final class FixedOwners implements OwnerRecognition
{
    /** @param array<string, bool> $roll `kind:id` => on the roll */
    public function __construct(private array $roll = []) {}

    public function isOnRoll(OwnerKind $kind, string $ownerId): ?bool
    {
        return $this->roll[$kind->value . ':' . $ownerId] ?? null;
    }
}
