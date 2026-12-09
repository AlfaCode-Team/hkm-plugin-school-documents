<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Infrastructure\Http\Pages;

use Plugins\SchoolDocuments\API\Contracts\SchoolDocumentsContract;
use Plugins\SchoolDocuments\API\DTO\DocumentFilter;
use Plugins\SchoolDocuments\API\DTO\DocumentView;
use Plugins\SchoolDocuments\API\Exceptions\DocumentRefused;
use Plugins\SchoolDocuments\Domain\Register\Direction;

/**
 * The props of the two register pages, built from the published contract.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHAT LEAVES THIS CLASS IS WHAT THE BROWSER GETS
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Pageflow serialises these arrays into the page object. Three rules follow,
 * each asserted in `DocumentPagesTest`:
 *
 *   — NO STORAGE PATH, EVER. A file is reached through its opaque id, via the
 *     route that authorises the read (`documents.files.show`). The storage key
 *     is not in any DTO this class reads, so it cannot be copied out of one.
 *   — A LIST ROW IS A WHITELIST. {@see LIST_FIELDS} names what a line of the
 *     register may show. The uploader's name, the free-text note, the
 *     description, the party's contact and the reason a letter was binned stay
 *     on the single-record read, which somebody asked for on purpose.
 *   — A REFUSAL IS NAMED, NOT RAISED. A stale link or a refused read renders
 *     the page with the reason, instead of an empty page that looks like a quiet
 *     register.
 *
 * Plain class, not the controller, so the fixture dump and the tests run the
 * same code the page receives.
 */
final class DocumentPages
{
    public const PAGE_SIZE = 25;

    /** The highest page a URL may ask for. Keeps the offset in range. */
    private const MAX_PAGE = 100000;

    /** Search text is cut here before it reaches a LIKE. */
    private const MAX_SEARCH = 100;

    /**
     * The fields a register LIST line may carry. Anything not named here stays
     * off the list. Deliberately absent: `recorded_by_name` (who registered it),
     * `description`, `note`, `trash_reason`, `party_contact`, `tags`,
     * `assigned_to` (the internal id), and every file path or key.
     */
    public const LIST_FIELDS = [
        'document_id', 'reference', 'direction', 'doc_type', 'subject',
        'party_name', 'party_org', 'assigned_name', 'received_on', 'due_date',
        'status', 'status_label', 'priority', 'confidential', 'redacted',
        'is_overdue', 'file_count',
    ];

    /** @var list<string> the values the `view` filter takes (see DocumentRepository::filterSql) */
    public const VIEWS = ['open', 'overdue', 'unassigned', 'urgent'];

    /**
     * @param \Closure(string, array<string, string>):string $route builds a path from a route NAME, so no
     *        link in a prop is a literal (`route()` in production; see the controller)
     */
    public function __construct(
        private readonly SchoolDocumentsContract $docs,
        private readonly \Closure $route,
    ) {}

    /**
     * The register: one page of rows, the KPI strip, and the filters the URL
     * asked for, echoed back so the controls show what was applied.
     *
     * @param array<string, mixed> $query the request's query string
     * @return array<string, mixed>
     */
    public function register(array $query): array
    {
        $kind   = $this->pick($query, 'kind', array_map(static fn (Direction $d): string => $d->value, Direction::cases()));
        $view   = $this->pick($query, 'view', self::VIEWS);
        $search = mb_substr($this->text($query, 'q'), 0, self::MAX_SEARCH);
        $page   = min(self::MAX_PAGE, max(1, (int) $this->text($query, 'page', '1')));

        $filter = new DocumentFilter(
            direction: $kind,
            view:      $view,
            search:    $search,
            limit:     self::PAGE_SIZE,
            offset:    ($page - 1) * self::PAGE_SIZE,
        );

        $filters = ['kind' => $kind, 'view' => $view, 'q' => $search];

        try {
            $result = $this->docs->listDocuments($filter);
        } catch (DocumentRefused $e) {
            // A refusal carries NO summary. Zeroes here would read as a quiet register.
            return $this->registerProps($filters, $page, null, null, $e->getMessage());
        }

        return $this->registerProps(
            $filters,
            $page,
            array_map(fn (DocumentView $d): array => $this->listRow($d), $result->documents),
            $result->summary,
            null,
            $result->total,
        );
    }

    /**
     * One document: its fields, its files as opaque links, and its full history.
     *
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        try {
            $doc = $this->docs->documentOf($id);
        } catch (DocumentRefused $e) {
            return $this->showProps(refusal: $e->getMessage());
        }

        if ($doc === null) {
            return $this->showProps(refusal: 'Ce document n’existe pas, ou il a été supprimé définitivement.');
        }

        return $this->showProps(
            document: $doc->row,
            redacted: $doc->redacted,
            files:    array_map(fn (array $f): array => $this->fileRow($f), $doc->files),
            log:      $doc->log ?? [],
            refusal:  null,
        );
    }

    /**
     * @param array<string, mixed> $filters
     * @param list<array<string, mixed>>|null $documents null when refused
     * @param array<string, int>|null $summary null when refused
     * @return array<string, mixed>
     */
    private function registerProps(array $filters, int $page, ?array $documents, ?array $summary, ?string $refusal, int $total = 0): array
    {
        $pageCount = max(1, (int) ceil($total / self::PAGE_SIZE));

        return [
            'summary'   => $summary,
            'documents' => $documents ?? [],
            'paging'    => [
                'page'        => $page,
                'perPage'     => self::PAGE_SIZE,
                'total'       => $total,
                'pageCount'   => $pageCount,
                'hasPrevious' => $page > 1,
                'hasNext'     => $page < $pageCount,
            ],
            'filters'   => $filters,
            'refusal'   => $refusal,
        ];
    }

    /**
     * @param array<string, mixed>|null $document
     * @param list<array<string, mixed>> $files
     * @param list<array<string, mixed>> $log
     * @return array<string, mixed>
     */
    private function showProps(?array $document = null, bool $redacted = false, array $files = [], array $log = [], ?string $refusal = null): array
    {
        return [
            'document'      => $document,
            'redacted'      => $redacted,
            'files'         => $files,
            'log'           => $log,
            'refusal'       => $refusal,
            'register_href' => ($this->route)('documents.page.register', []),
        ];
    }

    /** @return array<string, mixed> */
    private function listRow(DocumentView $d): array
    {
        return array_intersect_key($d->row, array_flip(self::LIST_FIELDS)) + [
            'href' => ($this->route)('documents.page.show', ['id' => (string) $d->row['document_id']]),
        ];
    }

    /**
     * A file as the page may show it. The metadata, and the link. The link is
     * built from the opaque id and nothing else.
     *
     * @param array<string, mixed> $f
     * @return array<string, mixed>
     */
    private function fileRow(array $f): array
    {
        return [
            'file_id'       => (string) $f['file_id'],
            'original_name' => (string) $f['original_name'],
            'mime'          => (string) $f['mime'],
            'size_bytes'    => (int) $f['size_bytes'],
            'created_at'    => (string) $f['created_at'],
            'href'          => ($this->route)('documents.files.show', ['fileId' => (string) $f['file_id']]),
        ];
    }

    /** @param array<string, mixed> $query @param list<string> $allowed */
    private function pick(array $query, string $key, array $allowed): string
    {
        $value = $this->text($query, $key);

        return in_array($value, $allowed, true) ? $value : '';
    }

    /** @param array<string, mixed> $query */
    private function text(array $query, string $key, string $default = ''): string
    {
        $raw = $query[$key] ?? null;

        return is_scalar($raw) ? trim((string) $raw) : $default;
    }
}
