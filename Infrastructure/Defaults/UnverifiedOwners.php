<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Infrastructure\Defaults;

use Plugins\SchoolDocuments\Application\Contracts\OwnerRecognition;
use Plugins\SchoolDocuments\Domain\People\OwnerKind;

/**
 * The default {@see OwnerRecognition}: "nobody can say". A file is accepted for
 * a person nobody can confirm, and counted as `dossier_non_verifiable`.
 *
 * The legacy does not check the owner at all (`register_student.php` writes the
 * row against whatever id it holds), so this default is no weaker than the
 * legacy and says so in the report rather than in silence.
 */
final readonly class UnverifiedOwners implements OwnerRecognition
{
    public function isOnRoll(OwnerKind $kind, string $ownerId): ?bool
    {
        return null;
    }
}
