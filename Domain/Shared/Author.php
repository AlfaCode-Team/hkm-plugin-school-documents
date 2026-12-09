<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Domain\Shared;

/**
 * WHO REGISTERED, CHANGED, READ OR REMOVED A DOCUMENT.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * THE LEGACY'S ACTOR IS A SESSION VALUE, AND A DEFAULT WHEN IT IS MISSING
 * ════════════════════════════════════════════════════════════════════════════
 *
 * `documents/api/_guard.php:56-60` takes the actor from `$_SESSION`, and for the
 * school admin writes the literal `'ADMIN'` as the id (`documents/api/_guard.php:60`), with the
 * display name read from `schools.admin_fullname`. A log line reading `ADMIN`
 * says which role acted and nothing about which person.
 *
 * Here the actor is the kernel `Identity`, turned into this value by
 * `Provider::authorFrom()`, which THROWS on a guest and on any role it does not
 * recognise. It does not default an unknown role to the administrator. The
 * grading port's `Provider` did the latter, and it is listed in that module's
 * `docs/PORT.md` as the thing not to copy.
 *
 * Two kinds: `admin` (the head, who may read and act on confidential documents)
 * and `staff` (a clerk, reception, or any other identified member of staff).
 */
final readonly class Author
{
    /** @var list<string> */
    public const KINDS = ['admin', 'staff'];

    private function __construct(
        public string $kind,
        public string $id,
        public string $name,
    ) {}

    /** @throws \InvalidArgumentException */
    public static function of(string $kind, string $id, string $name = ''): self
    {
        $k = strtolower(trim($kind));
        $i = trim($id);

        if (in_array($k, ['system', 'school', 'import', 'device'], true)) {
            throw new \InvalidArgumentException(
                'Une action sur un document est faite par une personne, pas par un traitement automatique.',
            );
        }

        if (!in_array($k, self::KINDS, true)) {
            throw new \InvalidArgumentException("Type d’auteur inconnu : « {$kind} ».");
        }

        if ($i === '') {
            throw new \InvalidArgumentException('L’identifiant de l’auteur est requis.');
        }

        if (mb_strlen($i) > 64) {
            throw new \InvalidArgumentException('Identifiant d’auteur trop long (64 caractères au maximum).');
        }

        $n = trim($name) !== '' ? trim($name) : $i;

        return new self($k, $i, mb_substr($n, 0, 255));
    }

    public function isAdministrator(): bool
    {
        return $this->kind === 'admin';
    }
}
