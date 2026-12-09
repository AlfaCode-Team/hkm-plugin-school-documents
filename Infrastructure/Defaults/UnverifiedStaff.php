<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Infrastructure\Defaults;

use Plugins\SchoolDocuments\Application\Contracts\StaffRecognition;

/**
 * The default {@see StaffRecognition}, bound only when nothing else is.
 *
 * It answers "nobody can say" to everything. That is the honest answer for a
 * deployment whose `school.directory` adapter is not wired, and the register
 * keeps working: an assignment is accepted with no name, and the data-quality
 * report counts it as `affectation_non_verifiable`.
 *
 * It does NOT refuse. A 503 here would stop the whole register, including
 * registering a letter nobody needs to assign, for a check that is a
 * data-quality concern. Refusing every assignment would be the same mistake
 * at a smaller scale. See docs/PORT.md §3.
 */
final readonly class UnverifiedStaff implements StaffRecognition
{
    public function isActive(string $staffId): ?bool
    {
        return null;
    }

    public function nameOf(string $staffId): ?string
    {
        return null;
    }
}
