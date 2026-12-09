<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\SchoolDocuments\API\Contracts\SchoolDocumentsContract;
use Plugins\SchoolDocuments\API\Exceptions\DocumentRefused;
use Plugins\SchoolDocuments\Infrastructure\Http\StreamedFile;

/** One scan of a register document — `documents/api/file.php`. */
final class FileController
{
    public function __construct(private readonly SchoolDocumentsContract $docs) {}

    public function show(Request $request, string $fileId): Response
    {
        try {
            return StreamedFile::respond(
                $this->docs->openFile($fileId, $request->header('Range')),
                $request->boolean('dl'),
            );
        } catch (DocumentRefused $e) {
            return Response::json(['error' => $e->toArray()], $e->status);
        }
    }
}
