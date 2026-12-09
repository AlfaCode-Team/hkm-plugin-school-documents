<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Domain\Register;

use Plugins\SchoolDocuments\Domain\Shared\Author;

/**
 * Who may see or act on a register document.
 *
 * `documents/api/_guard.php:68-71`: only the school admin reads a confidential
 * document's contents. "Everyone else sees that it exists — hiding the row
 * entirely would let a clerk register the same letter twice — but not what it
 * says." Both halves are kept: a non-admin lists and creates, and is refused
 * every action and every file of a confidential document.
 *
 * READING FILES OF A BINNED DOCUMENT is admin-only here. The legacy's
 * `documents/api/file.php` query (lines 27-35) does not look at `record_state` at all, so a
 * scan of a trashed confidential letter stayed readable to anyone who could
 * read the register. The bin is the admin's room; this follows it.
 */
final class Access
{
    /** Contents, and the body of a confidential document. */
    public static function mayReadContents(Document $doc, Author $by): bool
    {
        return !$doc->fields()->confidential || $by->isAdministrator();
    }

    /** Act on the document: edit, assign, annotate, status, bin, restore. */
    public static function mayAct(Document $doc, Author $by): bool
    {
        return self::mayReadContents($doc, $by);
    }

    /** Read a scan. Stricter than contents: a binned document's files are the admin's. */
    public static function mayReadFiles(Document $doc, Author $by): bool
    {
        if ($doc->isTrashed() && !$by->isAdministrator()) {
            return false;
        }

        return self::mayReadContents($doc, $by);
    }
}
