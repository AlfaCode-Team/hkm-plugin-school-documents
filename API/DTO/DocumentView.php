<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\API\DTO;

/**
 * One register document as a caller may see it.
 *
 * Built by the Application presenter, which REDACTS a confidential document for
 * a non-administrator: description, note, party contact and files are blanked,
 * and `redacted` is set (`documents/api/_guard.php:87-97`). Redaction happens where the row
 * leaves the service, so no caller can forget to apply it.
 *
 * `$row` uses the legacy's column names (`document_id`, `reference`, `status`…)
 * so a client written against `list.php` and `detail.php` reads the same keys.
 *
 * @phpstan-type Row array<string, mixed>
 */
final readonly class DocumentView
{
    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $files
     * @param list<array<string, mixed>>|null $log null in a list; the full history in a detail
     */
    public function __construct(
        public string $id,
        public string $reference,
        public string $status,
        public bool $redacted,
        public array $row,
        public array $files,
        public ?array $log,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $out = $this->row + ['files' => $this->files];

        if ($this->log !== null) {
            $out['log'] = $this->log;
        }

        return $out;
    }
}
