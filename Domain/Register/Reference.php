<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Domain\Register;

/**
 * A register number: `ENT-2026-0042`.
 *
 * GENERATED, NEVER ACCEPTED (documents/api/save.php:14). The legacy `sprintf('%s-%d-%04d', …)`
 * at `documents/_doc_lib.php:123` is reproduced exactly, including the padding
 * to four digits — a 10 000th letter reads `ENT-2026-10000`, which still sorts
 * by the year, and is not truncated.
 */
final readonly class Reference
{
    private const PATTERN = '/^(ENT|SOR|INT)-(\d{4})-(\d{4,})$/';

    private function __construct(public string $value) {}

    /** @throws \DomainException */
    public static function of(Direction $direction, int $year, int $number): self
    {
        if ($year < 2000 || $year > 9999) {
            throw new \DomainException('Année de référence hors plage.');
        }

        if ($number < 1) {
            throw new \DomainException('Un numéro de référence commence à 1.');
        }

        return new self(sprintf('%s-%d-%04d', $direction->prefix(), $year, $number));
    }

    /** @throws \DomainException */
    public static function fromString(string $raw): self
    {
        if (preg_match(self::PATTERN, $raw) !== 1) {
            throw new \DomainException('Référence mal formée.');
        }

        return new self($raw);
    }

    /** @return array{prefix: string, year: int, number: int} */
    public function parts(): array
    {
        preg_match(self::PATTERN, $this->value, $m);

        return ['prefix' => $m[1], 'year' => (int) $m[2], 'number' => (int) $m[3]];
    }

    public function value(): string
    {
        return $this->value;
    }
}
