<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use AlfacodeTeam\PhpServicePlatform\Kernel\Routing\UrlGenerator;
use Plugins\Pageflow\Http\PageflowResponder;
use Plugins\SchoolDocuments\API\Contracts\SchoolDocumentsContract;
use Plugins\SchoolDocuments\Infrastructure\Http\Pages\DocumentPages;

/**
 * Pageflow controller: the server half of `ui/admin/Pages/Documents/*`.
 *
 * Renders the FIRST PAINT only. Filtering and paging are query-string changes
 * the server re-renders, so a filtered link is shareable and the back button
 * works. Every other interaction is the plugin's JSON API under `/api/documents`.
 *
 * Every link in the props (a row, a file, the way back) is built by route name,
 * so the path comes from the route table and only an id is in it.
 */
final class DocumentFlowController
{
    public function __construct(
        private readonly PageflowResponder $pageflow,
        private readonly SchoolDocumentsContract $docs,
        private readonly UrlGenerator $urls,
    ) {}

    /** GET /documents — component "Documents/Register" on the admin surface. */
    public function register(Request $request): Response
    {
        return $this->pageflow->render(
            $request,
            'Documents/Register',
            'admin',
            $this->pages()->register($request->queryAll()),
        );
    }

    /** GET /documents/{id} — component "Documents/Show" on the admin surface. */
    public function show(Request $request, string $id): Response
    {
        return $this->pageflow->render($request, 'Documents/Show', 'admin', $this->pages()->show($id));
    }

    private function pages(): DocumentPages
    {
        return new DocumentPages(
            $this->docs,
            fn (string $name, array $params): string => $this->urls->route($name, $params),
        );
    }
}
