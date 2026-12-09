<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Support;

use Plugins\SchoolDocuments\Application\Contracts\StaffRecognition;

/**
 * A staff roll the test writes down. Unlisted ids answer `null`, which is the
 * port's "nobody can say" — the same answer the unwired default gives, so a
 * test of the unlisted case is a test of the default's behaviour too.
 */
final class FixedStaff implements StaffRecognition
{
    /** @param array<string, array{active: bool, name: string}> $roll */
    public function __construct(private array $roll = []) {}

    public function isActive(string $staffId): ?bool
    {
        return isset($this->roll[$staffId]) ? $this->roll[$staffId]['active'] : null;
    }

    public function nameOf(string $staffId): ?string
    {
        return $this->roll[$staffId]['name'] ?? null;
    }
}
