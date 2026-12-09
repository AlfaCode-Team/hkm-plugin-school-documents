<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Domain\Register;

/**
 * `documents/api/save.php:90` accepts exactly these three.
 *
 * The legacy coerces anything else to `normale` without a word (documents/api/save.php:90),
 * so a typed `urgnte` files as an ordinary letter and nobody is told. This port
 * refuses it instead, naming the field — see docs/PORT.md §4.
 */
enum Priority: string
{
    case Normale = 'normale';
    case Importante = 'importante';
    case Urgente = 'urgente';
}
