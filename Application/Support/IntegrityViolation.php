<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Application\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;

/**
 * A UNIQUE or other integrity constraint refused a write.
 *
 * The repository translates the vendor's `\PDOException` into this, so the
 * service can say "that number is taken" (409) without knowing which engine
 * refused. It is the guard `UNIQUE(reference)` produces, surfaced as a status.
 */
final class IntegrityViolation extends RepositoryException {}
