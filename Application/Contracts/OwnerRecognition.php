<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Application\Contracts;

use Plugins\SchoolDocuments\Domain\People\OwnerKind;

/**
 * IS THIS PERSON ON THE ROLL — before a file is put on record for them.
 *
 * Owned by `school.people`. The legacy does not check at all: `register_student.php`
 * writes the document row against whatever id it holds, and `delete_student.php`
 * deletes by an id of another type entirely (docs/PORT.md §5).
 *
 * Same three answers as {@see StaffRecognition}: true, false (refused), null
 * (accepted and counted as unverified).
 */
interface OwnerRecognition
{
    public function isOnRoll(OwnerKind $kind, string $ownerId): ?bool;
}
