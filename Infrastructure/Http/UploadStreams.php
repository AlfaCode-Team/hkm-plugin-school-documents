<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Infrastructure\Http;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\UploadedFile;
use Plugins\SchoolDocuments\API\DTO\IncomingFile;
use Plugins\SchoolDocuments\API\Exceptions\DocumentRefused;

/**
 * Turns an HTTP upload into the stream the contract takes.
 *
 * THIS IS THE ONLY PLACE IN THE PLUGIN THAT OPENS A FILE, and it opens one
 * path only: the upload's own temporary file, as PHP's multipart handler named
 * it. It never opens a path from the request, and it never opens a stored key.
 * The guardrail sweep pins that.
 *
 * KERNEL GAP, STATED: `Request::file()` returns ONE file, and the kernel exposes
 * no accessor for an array field (`files[]`). This reads the request's file bag
 * for that key directly. Remove this line when the kernel grows the accessor.
 */
final class UploadStreams
{
    /** @return list<IncomingFile> */
    public static function fromRequest(Request $request, string $key): array
    {
        $raw = $request->files->all()[$key] ?? [];

        if ($raw instanceof UploadedFile) {
            $raw = [$raw];
        }

        if (!is_array($raw)) {
            return [];
        }

        $out = [];

        foreach ($raw as $file) {
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                self::closeAll($out);

                throw DocumentRefused::invalid('Téléversement incomplet ou invalide.');
            }

            $handle = fopen($file->tempPath(), 'rb');

            if ($handle === false) {
                self::closeAll($out);

                throw DocumentRefused::invalid('Fichier illisible.');
            }

            $out[] = new IncomingFile($handle, $file->clientName(), $file->size());
        }

        return $out;
    }

    /** @param list<IncomingFile> $files */
    public static function closeAll(array $files): void
    {
        foreach ($files as $f) {
            if (is_resource($f->stream)) {
                fclose($f->stream);
            }
        }
    }
}
