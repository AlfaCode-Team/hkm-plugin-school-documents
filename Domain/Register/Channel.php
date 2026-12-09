<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Domain\Register;

/**
 * How a document physically travelled. `documents/_doc_lib.php:33-44`.
 */
enum Channel: string
{
    case Physique = 'physique';
    case Courriel = 'courriel';
    case MainPropre = 'main_propre';
    case Poste = 'poste';
    case Coursier = 'coursier';
    case Fax = 'fax';
    case Autre = 'autre';

    public function label(): string
    {
        return match ($this) {
            self::Physique   => 'Remis en main / physique',
            self::Courriel   => 'Courriel',
            self::MainPropre => 'Main propre',
            self::Poste      => 'Poste',
            self::Coursier   => 'Coursier',
            self::Fax        => 'Fax',
            self::Autre      => 'Autre',
        };
    }
}
