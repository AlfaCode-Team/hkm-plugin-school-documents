<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Application\Support;

/**
 * Makes the handles this plugin hands out, and the storage names its bytes are
 * written under.
 *
 * `$bytes` is the random source. The default is `random_bytes`; a test passes
 * a counting source so a sequence is deterministic. It is injected rather than
 * a static so two services in one process do not share a sequence.
 *
 * Storage names are random (not the upload's name, not sequential): the legacy
 * wrote `doc_YYYYMMDD_HHMMSS_<10 hex>.<ext>` (documents/api/save.php:66), which is guessable
 * to the second, and reached the web root by a folder the server serves.
 */
final class Identifiers
{
    /** @var \Closure(int): string */
    private \Closure $bytes;

    /** @param (\Closure(int): string)|null $bytes */
    public function __construct(?\Closure $bytes = null)
    {
        $this->bytes = $bytes ?? static fn (int $n): string => random_bytes($n);
    }

    /** `DOC`, `FIL` or `PER` followed by fourteen hex characters. */
    public function handle(string $prefix): string
    {
        if (!in_array($prefix, ['DOC', 'FIL', 'PER'], true)) {
            throw new \InvalidArgumentException('Préfixe d’identifiant inconnu.');
        }

        return $prefix . strtoupper(bin2hex(($this->bytes)(7)));
    }

    /** `<16 hex>.<ext>`. The extension comes from the DETECTED type, never the name. */
    public function storageName(string $extension): string
    {
        return strtolower(bin2hex(($this->bytes)(8))) . '.' . $extension;
    }
}
