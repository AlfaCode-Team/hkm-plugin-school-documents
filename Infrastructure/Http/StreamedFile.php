<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Infrastructure\Http;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\SchoolDocuments\API\DTO\ReadableFile;

/**
 * Sends an authorised, logged, open stream as an HTTP response.
 *
 * ACTIVE CONTENT IS NEVER SERVED FROM THIS ORIGIN. A PDF opened inline can run
 * script in the page's own origin in some viewers, so it is served with a
 * `Content-Security-Policy: sandbox` that removes script and forms. A type that
 * is not on the inline list is served as an attachment with `nosniff`, so the
 * browser cannot decide it is HTML.
 *
 * A range answer is 206 with `Content-Range`, and only when the storage said it
 * could serve one (`ReadableFile::$partial`). Otherwise the whole object is sent
 * as 200, which RFC 9110 allows for a server that does not honour ranges.
 */
final class StreamedFile
{
    public static function respond(ReadableFile $file, bool $download): Response
    {
        $inline  = $file->inline && !$download;
        $headers = [
            'Content-Type'           => $file->mime,
            'Content-Length'         => (string) $file->length,
            'Content-Disposition'    => Disposition::build($inline ? 'inline' : 'attachment', $file->downloadName),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-store',
            'Accept-Ranges'          => $file->partial ? 'bytes' : 'none',
        ];

        if ($file->mime === 'application/pdf') {
            $headers['Content-Security-Policy'] = 'sandbox';
        }

        if ($file->partial) {
            $headers['Content-Range'] = sprintf(
                'bytes %d-%d/%d',
                $file->start,
                $file->start + $file->length - 1,
                $file->total,
            );
        }

        $stream = $file->stream;

        return Response::stream(
            static function () use ($stream): void {
                while (!feof($stream)) {
                    $chunk = fread($stream, 65536);

                    if ($chunk === false || $chunk === '') {
                        break;
                    }

                    echo $chunk;
                }

                fclose($stream);
            },
            $file->partial ? 206 : 200,
            $headers,
        );
    }
}
