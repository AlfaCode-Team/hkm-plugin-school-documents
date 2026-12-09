<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\SchoolDocuments\API\Contracts\SchoolDocumentsContract;
use Plugins\SchoolDocuments\API\DTO\IncomingFile;
use Plugins\SchoolDocuments\API\Exceptions\DocumentRefused;
use Plugins\SchoolDocuments\Infrastructure\Http\StreamedFile;
use Plugins\SchoolDocuments\Infrastructure\Http\UploadStreams;

/** Files on record for a pupil, teacher or member of staff. */
final class PersonDocumentController
{
    public function __construct(private readonly SchoolDocumentsContract $docs) {}

    public function index(Request $request, string $ownerKind, string $ownerId): Response
    {
        return $this->guard(fn (): Response => Response::json([
            'files' => array_map(static fn (object $f): array => $f->toArray(), $this->docs->personFilesOf($ownerKind, $ownerId)),
        ]));
    }

    public function store(Request $request, string $ownerKind, string $ownerId): Response
    {
        return $this->guard(function () use ($request, $ownerKind, $ownerId): Response {
            $files = UploadStreams::fromRequest($request, 'files');

            try {
                return Response::json([
                    'files' => array_map(static fn (object $f): array => $f->toArray(), $this->docs->attachPersonFiles($ownerKind, $ownerId, $files)),
                ], 201);
            } finally {
                UploadStreams::closeAll($files);
            }
        });
    }

    public function show(Request $request, string $fileId): Response
    {
        try {
            return StreamedFile::respond(
                $this->docs->openPersonFile($fileId, $request->header('Range')),
                $request->boolean('dl'),
            );
        } catch (DocumentRefused $e) {
            return Response::json(['error' => $e->toArray()], $e->status);
        }
    }

    public function destroy(Request $request, string $fileId): Response
    {
        return $this->guard(function () use ($fileId): Response {
            $this->docs->removePersonFile($fileId);

            return Response::empty(204);
        });
    }

    /** @param \Closure():Response $run */
    private function guard(\Closure $run): Response
    {
        try {
            return $run();
        } catch (DocumentRefused $e) {
            return Response::json(['error' => $e->toArray()], $e->status);
        }
    }
}
