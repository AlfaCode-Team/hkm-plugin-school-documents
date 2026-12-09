<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Application\Support;

use Plugins\SchoolDocuments\API\DTO\IncomingFile;
use Plugins\SchoolDocuments\API\Exceptions\DocumentRefused;
use Plugins\SchoolDocuments\Domain\Files\AttachmentPolicy;

/**
 * Every upload check, in one place, for both the register and person documents.
 *
 * Nothing reaches storage until EVERY file in a batch has passed: count, size,
 * and the type the bytes declare. The legacy skips a refused file and reports
 * how many were kept (`documents/api/save.php:241-242`), so a clerk attaching three scans and
 * getting two saved has no way to tell which one vanished. A refused batch
 * names the index of the file and the reason, and stores nothing.
 *
 * `rewind()` is applied to the UPLOAD stream only, after the prefix is read for
 * its type. The storage stream is never sought (docs/PORT.md §2).
 */
final class UploadGate
{
    /**
     * @param list<IncomingFile> $files
     * @return list<array{stream: mixed, mime: string, ext: string, size: int, name: string}>
     */
    public function prepare(array $files): array
    {
        if (count($files) > AttachmentPolicy::MAX_FILES) {
            throw DocumentRefused::invalid('Trop de fichiers (10 au maximum).', ['count' => count($files)]);
        }

        $out = [];

        foreach ($files as $i => $f) {
            if (!is_resource($f->stream)) {
                throw DocumentRefused::invalid('Fichier illisible.', ['index' => $i]);
            }

            $mime = $this->sniff($f->stream, $i);

            try {
                $ext = AttachmentPolicy::assess($mime, $f->declaredSize);
            } catch (\DomainException $e) {
                throw DocumentRefused::invalid($e->getMessage(), ['index' => $i]);
            }

            $out[] = [
                'stream' => $f->stream,
                'mime'   => $mime,
                'ext'    => $ext,
                'size'   => $f->declaredSize,
                'name'   => self::cleanName($f->clientName),
            ];
        }

        return $out;
    }

    /** Strip control characters and quotes: the name is shown back and put in a header. */
    public static function cleanName(string $name): string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F"\\\\]/u', '', $name) ?? '';
        $clean = trim($clean);

        return $clean === '' ? 'document' : mb_substr($clean, 0, 255);
    }

    /** The type the BYTES declare (documents/api/save.php:62). */
    private function sniff(mixed $stream, int $index): string
    {
        if (!class_exists(\finfo::class)) {
            throw new \RuntimeException('L’extension fileinfo est indisponible.');
        }

        if (!(bool) (stream_get_meta_data($stream)['seekable'] ?? false)) {
            throw DocumentRefused::invalid('Fichier non rembobinable.', ['index' => $index]);
        }

        $prefix = fread($stream, AttachmentPolicy::SNIFF_BYTES);
        rewind($stream);

        $mime = $prefix === false ? '' : (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($prefix);

        return $mime === '' ? 'application/octet-stream' : $mime;
    }
}
