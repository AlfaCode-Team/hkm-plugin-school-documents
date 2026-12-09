<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Domain\Shared;

/**
 * The public handles this plugin hands out: `DOC`, `FIL` and `PER`, each
 * followed by fourteen hex characters.
 *
 * GENERATED, NEVER ACCEPTED. The legacy `doc_id()` (`documents/_doc_lib.php:86-89`) is
 * `prefix . strtoupper(bin2hex(random_bytes(7)))`, and this keeps that shape.
 * Random, not sequential: a sequential handle would let anyone with one valid
 * handle enumerate the register and the scans behind it.
 *
 * The Domain only VALIDATES a handle it is given. Generation needs a random
 * source, which lives in the Application layer ({@see \Plugins\SchoolDocuments\Application\Support\Identifiers})
 * so a test can make the sequence deterministic.
 */
final readonly class Identifier
{
    private const PATTERN = '/^(DOC|FIL|PER)[0-9A-F]{14}$/';

    private function __construct(public string $value) {}

    /** @throws \DomainException */
    public static function fromString(string $raw): self
    {
        $v = strtoupper(trim($raw));

        if (preg_match(self::PATTERN, $v) !== 1) {
            throw new \DomainException('Identifiant invalide.');
        }

        return new self($v);
    }

    public static function isWellFormed(string $raw): bool
    {
        return preg_match(self::PATTERN, strtoupper(trim($raw))) === 1;
    }

    public function value(): string
    {
        return $this->value;
    }
}
