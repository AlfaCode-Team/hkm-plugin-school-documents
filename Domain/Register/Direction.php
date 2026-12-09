<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Domain\Register;

/**
 * Incoming, outgoing or internal. The direction chooses the reference prefix.
 *
 * `documents/_doc_lib.php:64-68` (`doc_directions()`): ENT, SOR, INT.
 */
enum Direction: string
{
    case Incoming = 'incoming';
    case Outgoing = 'outgoing';
    case Internal = 'internal';

    public function prefix(): string
    {
        return match ($this) {
            self::Incoming => 'ENT',
            self::Outgoing => 'SOR',
            self::Internal => 'INT',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Incoming => 'Entrant',
            self::Outgoing => 'Sortant',
            self::Internal => 'Interne',
        };
    }
}
