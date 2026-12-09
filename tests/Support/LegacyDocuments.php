<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Support;

/**
 * THE LEGACY TREE AS AN ORACLE.
 *
 * Every claim this plugin makes about `documents/api/save.php`,
 * `public/db.php` or the person-document writers is a claim about a file on
 * disk, and a claim about a file is checkable. A docblock asserting "this
 * endpoint refuses a 0-byte file" fails a test the day someone changes the
 * legacy, which is the right failure: the finding would then be stale.
 *
 * Citations are resolved by SUFFIX against the whole tree, because the legacy
 * nests its files under `public/` at several depths. An ambiguous citation
 * resolves to null rather than to the first match, so the assertion cannot
 * depend on directory iteration order.
 *
 * SKIPS rather than fails when the legacy tree is absent: this plugin has to be
 * testable in a checkout with nothing beside it.
 */
final class LegacyDocuments
{
    public const ROOT = '/Users/user/Documents/HKMCODE/PROJECTS/ElimuSystem';

    /** Every legacy file this port reads. Each one is asserted to exist. */
    public const SOURCES = [
        'documents/_doc_lib.php',
        'documents/api/_guard.php',
        'documents/api/save.php',
        'documents/api/action.php',
        'documents/api/file.php',
        'documents/api/detail.php',
        'documents/api/list.php',
        'db.php',
        'register_student.php',
        'register_teacher.php',
        'insert_staff.php',
        'update_staff.php',
        'delete_student.php',
        'delete_teacher.php',
        'delete_staff.php',
        'get_teacher.php',
        'get_staff.php',
        'functions.php',
        'student_documents.php',
        'inscriptionniste/get_staff_detail.php',
    ];

    /** @var array<string, string>|null */
    private static ?array $index = null;

    public static function available(): bool
    {
        return is_dir(self::ROOT . '/public');
    }

    public static function read(string $relative): ?string
    {
        $path = self::ROOT . '/' . ltrim($relative, '/');

        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    /** Resolve a citation such as `save.php` or `api/save.php` to one path, relative to ROOT, or null. */
    public static function locate(string $citation): ?string
    {
        $needle = '/' . ltrim($citation, '/');
        $hits   = [];

        foreach (self::index() as $relative) {
            if (str_ends_with('/' . $relative, $needle)) {
                $hits[] = $relative;
            }
        }

        return count($hits) === 1 ? $hits[0] : null;
    }

    /** One line of a cited file, trimmed. Null when it cannot be resolved. */
    public static function line(string $citation, int $number): ?string
    {
        $path = self::locate($citation);

        if ($path === null) {
            return null;
        }

        $lines = file(self::ROOT . '/' . $path, FILE_IGNORE_NEW_LINES);

        if ($lines === false || !array_key_exists($number - 1, $lines)) {
            return null;
        }

        return trim($lines[$number - 1]);
    }

    /**
     * A RANGE of lines, joined and hard-wrap-collapsed. A claim about a sentence
     * is matched against the sentence, because the legacy's comments break
     * wherever the author's editor broke them.
     */
    public static function prose(string $citation, int $from, int $to): string
    {
        $path = self::locate($citation);

        if ($path === null) {
            return '';
        }

        $lines = file(self::ROOT . '/' . $path, FILE_IGNORE_NEW_LINES) ?: [];
        $slice = array_slice($lines, $from - 1, $to - $from + 1);

        return (string) preg_replace('/\s+/u', ' ', implode(' ', $slice));
    }

    /** @return list<string> every .php path in the tree, relative to ROOT */
    private static function index(): array
    {
        if (self::$index !== null) {
            return self::$index;
        }

        $out = [];

        if (is_dir(self::ROOT)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(self::ROOT, \FilesystemIterator::SKIP_DOTS),
            );

            /** @var \SplFileInfo $file */
            foreach ($it as $file) {
                if ($file->getExtension() === 'php') {
                    $out[] = substr($file->getPathname(), strlen(self::ROOT) + 1);
                }
            }
        }

        sort($out);

        return self::$index = $out;
    }
}
