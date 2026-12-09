<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\SchoolDocuments\API\Contracts\SchoolDocumentsContract;

/** The counts of wrong or unverifiable data. An empty `checks` object is a clean store. */
final class DataQualityController
{
    public function __construct(private readonly SchoolDocumentsContract $docs) {}

    public function report(Request $request): Response
    {
        return Response::json(['checks' => (object) $this->docs->dataQualityReport()]);
    }
}
