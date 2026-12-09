<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Application\Contracts;

/**
 * IS THIS STAFF MEMBER ON THE ROLL, AND WHAT ARE THEY CALLED — as the register
 * needs to know before a letter is handed to them.
 *
 * Owned by `school.directory`, which this plugin does not import. The legacy
 * asks `staff` directly (`documents/api/save.php:105`, `documents/api/action.php:74`) and refuses an unknown
 * or inactive member with 422 ("Destinataire interne introuvable ou inactif").
 *
 * THREE ANSWERS, AND THE THIRD IS NOT A FAILURE:
 *   true   — active. The name is captured at assignment.
 *   false  — known and not active. The assignment is refused, as the legacy does.
 *   null   — nobody can say. The assignment is accepted WITHOUT a name, and the
 *            data-quality report counts it. See docs/PORT.md §3.
 */
interface StaffRecognition
{
    public function isActive(string $staffId): ?bool;

    /** The display name, or null when no catalogue can say. */
    public function nameOf(string $staffId): ?string;
}
