<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Domain\Register;

/**
 * WHERE A DOCUMENT IS IN ITS WORKFLOW.
 *
 * Order matters: it is the sequence the register walks. `documents/_doc_lib.php`
 * lines 50-60 (`doc_statuses()`) is the legacy list, and the six cases here are
 * the same six values, the same labels and the same order.
 *
 * TERMINAL and OPEN are the two questions the register asks about a status, and
 * the legacy answers them inline in SQL in six places (`status NOT IN
 * ('traite','clos','archive')`). Here they are answered once.
 */
enum DocumentStatus: string
{
    case Recu = 'recu';
    case EnCours = 'en_cours';
    case Assigne = 'assigne';
    case Traite = 'traite';
    case Archive = 'archive';
    case Clos = 'clos';

    /** Done with: reaching one stamps the closing date. */
    public function isTerminal(): bool
    {
        return match ($this) {
            self::Traite, self::Archive, self::Clos => true,
            default => false,
        };
    }

    /** Still somebody's problem. The "open" KPI and the overdue test. */
    public function isOpen(): bool
    {
        return !$this->isTerminal();
    }

    public function label(): string
    {
        return match ($this) {
            self::Recu     => 'Reçu',
            self::EnCours  => 'En cours',
            self::Assigne  => 'Assigné',
            self::Traite   => 'Traité',
            self::Clos     => 'Clos',
            self::Archive  => 'Archivé',
        };
    }
}
