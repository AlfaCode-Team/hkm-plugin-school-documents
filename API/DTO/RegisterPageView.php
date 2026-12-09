<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\API\DTO;

/**
 * One page of the register: rows, the KPI strip, and where this page sits in
 * the whole filtered set.
 *
 * `total` is the number of rows the FILTER matches, not the page. A pager needs
 * it to know whether a next page exists, and it is a second query by design
 * (see {@see \Plugins\SchoolDocuments\Infrastructure\Persistence\DocumentRepository::countMatching()}).
 * `limit` and `offset` are the clamped window that was actually read.
 */
final readonly class RegisterPageView
{
    /**
     * @param list<DocumentView> $documents
     * @param array<string, int> $summary
     */
    public function __construct(
        public array $documents,
        public array $summary,
        public int $total,
        public int $offset,
        public int $limit,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'documents' => array_map(static fn (DocumentView $d): array => $d->toArray(), $this->documents),
            'count'     => count($this->documents),
            'total'     => $this->total,
            'offset'    => $this->offset,
            'limit'     => $this->limit,
            'summary'   => $this->summary,
        ];
    }
}
