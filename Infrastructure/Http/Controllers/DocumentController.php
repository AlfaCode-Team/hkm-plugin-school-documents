<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\SchoolDocuments\API\Contracts\SchoolDocumentsContract;
use Plugins\SchoolDocuments\API\DTO\DocumentFilter;
use Plugins\SchoolDocuments\API\DTO\IncomingFile;
use Plugins\SchoolDocuments\API\DTO\RegisterDocumentCommand;
use Plugins\SchoolDocuments\API\Exceptions\DocumentRefused;
use Plugins\SchoolDocuments\Infrastructure\Http\UploadStreams;

/**
 * The register — `documents/api/list.php`, `save.php`, `action.php` and
 * `detail.php`, as one controller.
 *
 * `action.php` takes an `action` field and branches on it. Here each action is
 * its own route, so a verb in the URL says what the request does.
 */
final class DocumentController
{
    public function __construct(private readonly SchoolDocumentsContract $docs) {}

    public function index(Request $request): Response
    {
        return $this->guard(fn (): Response => Response::json(
            $this->docs->listDocuments(DocumentFilter::fromArray($request->all()))->toArray(),
        ));
    }

    public function store(Request $request): Response
    {
        return $this->guard(function () use ($request): Response {
            $files = UploadStreams::fromRequest($request, 'files');

            try {
                return Response::json(
                    $this->docs->register(RegisterDocumentCommand::fromArray($request->all()), $files)->toArray(),
                    201,
                );
            } finally {
                UploadStreams::closeAll($files);
            }
        });
    }

    public function show(Request $request, string $id): Response
    {
        return $this->guard(function () use ($id): Response {
            $doc = $this->docs->documentOf($id);

            return $doc === null
                ? Response::json(['error' => ['code' => 'documents.not_found', 'message' => 'Document introuvable.']], 404)
                : Response::json($doc->toArray());
        });
    }

    public function update(Request $request, string $id): Response
    {
        return $this->guard(fn (): Response => Response::json(
            $this->docs->updateDocument($id, RegisterDocumentCommand::fromArray($request->all()))->toArray(),
        ));
    }

    public function status(Request $request, string $id): Response
    {
        return $this->guard(fn (): Response => Response::json(
            $this->docs->changeStatus($id, (string) ($request->all()['status'] ?? ''))->toArray(),
        ));
    }

    public function assign(Request $request, string $id): Response
    {
        return $this->guard(fn (): Response => Response::json(
            $this->docs->assign($id, (string) ($request->all()['assigned_to'] ?? ''))->toArray(),
        ));
    }

    public function note(Request $request, string $id): Response
    {
        return $this->guard(fn (): Response => Response::json(
            $this->docs->addNote($id, (string) ($request->all()['note'] ?? ''))->toArray(),
        ));
    }

    public function trash(Request $request, string $id): Response
    {
        return $this->guard(fn (): Response => Response::json(
            $this->docs->trash($id, (string) ($request->all()['reason'] ?? ''))->toArray(),
        ));
    }

    public function restore(Request $request, string $id): Response
    {
        return $this->guard(fn (): Response => Response::json($this->docs->restore($id)->toArray()));
    }

    public function purge(Request $request, string $id): Response
    {
        return $this->guard(function () use ($id): Response {
            $this->docs->purge($id);

            return Response::empty(204);
        });
    }

    public function attach(Request $request, string $id): Response
    {
        return $this->guard(function () use ($request, $id): Response {
            $files = UploadStreams::fromRequest($request, 'files');

            try {
                return Response::json(
                    ['files' => array_map(static fn (object $f): array => $f->toArray(), $this->docs->attachFiles($id, $files))],
                    201,
                );
            } finally {
                UploadStreams::closeAll($files);
            }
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
