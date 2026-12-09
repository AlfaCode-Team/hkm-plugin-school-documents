<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The migration split for hkm-plugin-school-documents: which tables are per-school and which are
 * platform-wide.
 *
 *   TENANT        database/tenant-template ONLY.
 *                 A school's rows live in that school's database, so its table
 *                 is created there and nowhere else.
 *
 *   CENTRAL ONLY  database/migrations ONLY.
 *                 Platform-wide state that no single school owns.
 *
 * A tenant migration in database/migrations also creates that table in the
 * CENTRAL database: an empty second copy of every school's table that no code
 * reads and that a reader would take for live data. Those two directories are
 * not interchangeable, and this test pins which file lives where. See
 * docs/PORT.md.
 */
final class MigrationParityTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../database';

    /** Per-school: tenant-template only. */
    private const TENANT_TABLES = ['2026_11_12_000101_create_school_documents_table.php', '2026_11_12_000102_create_school_document_files_table.php', '2026_11_12_000103_create_school_document_log_table.php', '2026_11_12_000104_create_school_document_counters_table.php', '2026_11_12_000105_create_person_documents_table.php'];

    /** Platform-wide: database/migrations only. */
    private const CENTRAL_ONLY = [];

    /** @return list<string> */
    private function names(string $dir): array
    {
        return array_map('basename', glob(self::ROOT . '/' . $dir . '/*.php') ?: []);
    }

    public function test_the_central_directory_holds_exactly_the_central_only_tables(): void
    {
        self::assertSame(
            self::CENTRAL_ONLY,
            $this->names('migrations'),
            'database/migrations is applied to the CENTRAL database; a tenant table there is a stray copy',
        );
    }

    public function test_the_tenant_template_holds_exactly_the_per_school_tables(): void
    {
        self::assertSame(
            self::TENANT_TABLES,
            $this->names('tenant-template'),
            'database/tenant-template is applied to EVERY tenant database; it holds the per-school tables only',
        );
    }

    /**
     * THE REGRESSION THIS TEST EXISTS TO STOP. Re-adding a tenant migration to
     * the central directory fails here, by name.
     */
    public function test_no_tenant_migration_appears_in_the_central_directory(): void
    {
        self::assertSame(
            [],
            array_values(array_intersect(self::TENANT_TABLES, $this->names('migrations'))),
            'a per-school table is in database/migrations, so it would be created in the CENTRAL database',
        );
    }

    public function test_a_central_only_migration_is_not_in_the_tenant_template(): void
    {
        self::assertSame(
            [],
            array_values(array_intersect(self::CENTRAL_ONLY, $this->names('tenant-template'))),
            'a platform-wide migration is in database/tenant-template, so it would be created in EVERY tenant database',
        );
    }

    /**
     * No per-school migration declares a tenant discriminator. With one school
     * per database the connection IS the discriminator.
     */
    public function test_no_tenant_migration_declares_a_tenant_column(): void
    {
        $offenders = [];
        foreach (glob(self::ROOT . '/tenant-template/*.php') ?: [] as $file) {
            if (preg_match(
                "/\\(\\s*\\[?\\s*'(school_id|tenant_id)'/",
                (string) file_get_contents($file),
            ) === 1) {
                $offenders[] = basename($file);
            }
        }
        self::assertSame([], $offenders, 'a per-school migration declares a tenant column');
    }

    /** A migration with no down() is a one-way door. */
    public function test_every_migration_has_a_down(): void
    {
        foreach (glob(self::ROOT . '/{migrations,tenant-template}/*.php', GLOB_BRACE) ?: [] as $file) {
            $src = (string) file_get_contents($file);

            self::assertStringContainsString('public function down(', $src, basename($file));
            self::assertStringContainsString('dropIfExists(', $src, basename($file));
        }
    }
}
