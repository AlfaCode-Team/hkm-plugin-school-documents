<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\API\DTO;

/**
 * The register's filters, as `documents/api/list.php` takes them. Every field
 * is optional; an empty string means "not filtered on".
 *
 * `limit` and `offset` are the page window. `limit` is clamped by
 * {@see clampLimit()}, which the repository and the service BOTH call, so the
 * page a caller is told about is the page that was actually read.
 */
final readonly class DocumentFilter
{
    /** The largest page the register will read in one query. */
    public const MAX_LIMIT = 500;

    public function __construct(
        public string $state = 'live',
        public string $direction = '',
        public string $status = '',
        public string $type = '',
        public string $priority = '',
        public string $assignedTo = '',
        public string $from = '',
        public string $to = '',
        public string $search = '',
        public string $view = '',
        public int $limit = 200,
        public int $offset = 0,
    ) {}

    /** @param array<string, mixed> $in */
    public static function fromArray(array $in): self
    {
        $s = static fn (string $k): string => is_scalar($in[$k] ?? null) ? trim((string) $in[$k]) : '';

        return new self(
            state:      $s('state') === 'trashed' ? 'trashed' : 'live',
            direction:  $s('direction'),
            status:     $s('status'),
            type:       $s('type'),
            priority:   $s('priority'),
            assignedTo: $s('assigned'),
            from:       $s('from'),
            to:         $s('to'),
            search:     $s('q'),
            view:       $s('view'),
            limit:      is_numeric($in['limit'] ?? null) ? (int) $in['limit'] : 200,
            offset:     is_numeric($in['offset'] ?? null) ? (int) $in['offset'] : 0,
        );
    }

    /** A page size in 1..MAX_LIMIT. The one clamp, shared. */
    public static function clampLimit(int $limit): int
    {
        return max(1, min(self::MAX_LIMIT, $limit));
    }

    /** A start row, never negative. */
    public static function clampOffset(int $offset): int
    {
        return max(0, $offset);
    }
}
