<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\API\DTO;

/**
 * A file the caller may stream, already authorised and already logged.
 *
 * `$stream` is open and owned by the caller, who must close it. `$length` is the
 * number of bytes the caller should send from it: for a range it is the range's
 * length, and the stream is positioned at the range's first byte. For a whole
 * object it is the object's size.
 *
 * `$partial` is true only when the bound storage could serve a range. A plain
 * `StoragePort` answers the whole object, and the controller then sends a 200.
 */
final readonly class ReadableFile
{
    /** @param resource $stream */
    public function __construct(
        public mixed $stream,
        public string $mime,
        public string $downloadName,
        public int $total,
        public int $length,
        public int $start,
        public bool $partial,
        public bool $inline,
    ) {}
}
