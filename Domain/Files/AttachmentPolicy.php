<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Domain\Files;

/**
 * What may be attached, and how it may be served back.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * THE TYPE IS WHAT THE BYTES SAY, NOT WHAT THE NAME SAYS
 * ════════════════════════════════════════════════════════════════════════════
 *
 * `documents/api/save.php:37-75` detects the type with `finfo` on the stored
 * upload and derives the extension from THAT (documents/api/save.php:62-66), never from the
 * browser's name. The legacy `uploadFile()` for pupils and staff
 * (`public/register_student.php:87-101`, `public/insert_staff.php:60`) trusts the NAME's
 * extension alone. This policy keeps the first and refuses the second.
 *
 * The allow-list is the legacy's (documents/api/save.php:43-55). The office types stay
 * because the register receives them; they are served as ATTACHMENTS, never
 * inline (`Inline()`), and they can still carry macros. See docs/PORT.md §8.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * WHAT IS NOT HERE
 * ════════════════════════════════════════════════════════════════════════════
 *
 * No SVG, no HTML, no XML, no JavaScript: none of them is on the list, so none
 * is served from this origin. A content sniffer that rewrites bytes belongs to
 * `FileSanitizerPort`, which needs the whole file in memory and is not bound by
 * this plugin (docs/PORT.md §8).
 */
final class AttachmentPolicy
{
    public const MAX_BYTES = 12 * 1024 * 1024;   // documents/api/save.php:27, 12 MB per file
    public const MAX_FILES = 10;                 // documents/api/save.php:26

    /** How many leading bytes the type is decided from. */
    public const SNIFF_BYTES = 8192;

    /** @var array<string, string> detected MIME type => stored extension (documents/api/save.php:43-55) */
    private const EXTENSIONS = [
        'application/pdf'                                                         => 'pdf',
        'image/jpeg'                                                              => 'jpg',
        'image/png'                                                               => 'png',
        'image/webp'                                                              => 'webp',
        'image/gif'                                                               => 'gif',
        'image/tiff'                                                              => 'tif',
        'application/msword'                                                      => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel'                                                => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'       => 'xlsx',
        'text/plain'                                                              => 'txt',
    ];

    /**
     * Served with `Content-Disposition: inline` (save.php's documents/api/file.php:56). The
     * PDF is here because clerks check scans in the browser; the controller
     * adds a sandbox policy to it.
     *
     * @var list<string>
     */
    private const INLINE = [
        'application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif',
    ];

    /**
     * Refuse by TYPE or SIZE, never by content. The message names the detected
     * type, which is the thing the policy decides on.
     *
     * @throws \DomainException
     */
    public static function assess(string $detectedMime, int $size): string
    {
        if ($size <= 0) {
            throw new \DomainException('Fichier vide.');
        }

        if ($size > self::MAX_BYTES) {
            throw new \DomainException('Fichier trop volumineux (12 Mo au maximum).');
        }

        if (!isset(self::EXTENSIONS[$detectedMime])) {
            throw new \DomainException("Type de fichier non admis : « {$detectedMime} ».");
        }

        return self::EXTENSIONS[$detectedMime];
    }

    public static function isInline(string $mime): bool
    {
        return in_array($mime, self::INLINE, true);
    }

    /** @return list<string> */
    public static function acceptedTypes(): array
    {
        return array_keys(self::EXTENSIONS);
    }
}
