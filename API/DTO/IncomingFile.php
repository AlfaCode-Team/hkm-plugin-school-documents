<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\API\DTO;

/**
 * One uploaded file, as the published contract receives it.
 *
 * A STREAM, NOT BYTES. A 12 MB scan held as a string is a 12 MB allocation per
 * request under PHP-FPM and a shared heap under OpenSwoole; the stream goes
 * straight to `StoragePort::storeStream()`. The stream must be SEEKABLE: the
 * type is decided from its first bytes, then it is rewound.
 *
 * `$clientName` is the uploader's name. It is stored and shown back, and it is
 * never used to build a storage key.
 */
final readonly class IncomingFile
{
    /** @param resource $stream */
    public function __construct(
        public mixed $stream,
        public string $clientName,
        public int $declaredSize,
    ) {}
}
