<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Infrastructure\Http;

/**
 * A `Content-Disposition` header that is safe for any filename.
 *
 * The name is the uploader's, and it goes into a header. RFC 6266 gives two
 * forms: a quoted ASCII `filename` for old clients, and `filename*` in UTF-8
 * for everyone else. Both are built here from a name already stripped of
 * control characters and quotes, so a name cannot end the header early.
 *
 * The legacy (`documents/api/file.php:60-65`) strips CR, LF and `"` and nothing else, so a
 * name with a semicolon or a non-ASCII letter reaches the header unencoded.
 */
final class Disposition
{
    public static function build(string $type, string $name): string
    {
        $ascii = preg_replace('/[^\x20-\x7E]/', '_', $name) ?? 'document';
        $ascii = str_replace(['\\', '"', ';'], '_', $ascii);

        return $type
            . '; filename="' . $ascii . '"'
            . "; filename*=UTF-8''" . rawurlencode($name);
    }
}
