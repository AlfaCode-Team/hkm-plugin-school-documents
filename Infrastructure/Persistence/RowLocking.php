<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DriverAware;

/**
 * The one piece of driver-specific SQL this plugin needs: a row lock on a read.
 *
 * WHY IT MATTERS HERE. Every register action reads a document, decides what it
 * may do from the row it read (`status`, `record_state`, `confidential`), and
 * writes. Without a lock, two clerks acting on one letter at once both read
 * `recu` and both write `en_cours`, and the second write silently wins. The
 * legacy has no lock: `documents/api/action.php:27` reads, `:50-54` writes, unconditionally.
 *
 * SQLITE RETURNS '' DELIBERATELY: it serialises writers at the database level,
 * so the transaction already gives the guarantee. Emitting the clause there is
 * a syntax error; emitting nothing on MySQL is a silent race.
 *
 * `driver()` is the optional {@see DriverAware} capability, reached through an
 * instanceof check and never assumed. An adapter that does not advertise one
 * gets the MySQL form, because that is what the application deploys on.
 */
final readonly class RowLocking
{
    private function __construct(public string $driver) {}

    public static function for(DatabasePort $db): self
    {
        return new self($db instanceof DriverAware ? $db->driver() : 'mysql');
    }

    public function forUpdate(): string
    {
        return match ($this->driver) {
            'sqlite' => '',
            default  => ' FOR UPDATE',
        };
    }
}
