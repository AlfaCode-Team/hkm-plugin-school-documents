<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Domain\People;

/**
 * Whose file a person document is.
 *
 * The three legacy tables (`student_documents`, `teacher_documents`,
 * `staff_documents`) collapse to one, with this as the discriminator. See the
 * migration `2026_11_12_000105` for the evidence that they are one fact.
 */
enum OwnerKind: string
{
    case Student = 'student';
    case Teacher = 'teacher';
    case Staff = 'staff';

    public function label(): string
    {
        return match ($this) {
            self::Student => 'Élève',
            self::Teacher => 'Enseignant',
            self::Staff   => 'Personnel',
        };
    }
}
