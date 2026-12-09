<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Support;

/**
 * This plugin's own source, for a guardrail sweep.
 *
 * `token_get_all()` strips comments the way the parser sees them, so a
 * guardrail measures the CODE. Found the hard way in `school.bulletin`, where
 * the first version of each sweep failed on its own prose, and again in
 * `school.biometrics`, where a regex for "a SQL keyword then a `$`" matched
 * `EnrolComm` + `and $c`.
 */
final class PhpSource
{
    /** @return list<string> absolute paths to every source file */
    public static function files(): array
    {
        $root = dirname(__DIR__, 2);
        $out  = [];

        foreach (['Domain', 'Application', 'Infrastructure', 'API'] as $dir) {
            if (!is_dir($root . '/' . $dir)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS),
            );

            /** @var \SplFileInfo $file */
            foreach ($iterator as $file) {
                if ($file->getExtension() === 'php') {
                    $out[] = $file->getPathname();
                }
            }
        }

        $out[] = $root . '/Provider.php';

        sort($out);

        return $out;
    }

    /** @return list<string> */
    public static function migrations(): array
    {
        $files = glob(dirname(__DIR__, 2) . '/database/tenant-template/*.php') ?: [];

        sort($files);

        return $files;
    }

    /** The file's code, with every comment and docblock replaced by a space. */
    public static function codeOf(string $path): string
    {
        return self::withoutComments((string) file_get_contents($path));
    }

    /**
     * Source with every comment and docblock replaced by a space.
     *
     * A CLAIM ABOUT CODE HAS TO BE MEASURED AGAINST CODE. Every docblock in
     * this plugin quotes the legacy it replaces — column names, file paths,
     * SQL fragments — so a sweep over the raw bytes fails on the documentation
     * it exists to encourage.
     */
    public static function withoutComments(string $source): string
    {
        $out = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                $out .= in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)
                    ? ' '
                    : $token[1];

                continue;
            }

            $out .= $token;
        }

        return $out;
    }

    /** Short path for an assertion message. */
    public static function label(string $path): string
    {
        return substr($path, strlen(dirname(__DIR__, 2)) + 1);
    }
}
