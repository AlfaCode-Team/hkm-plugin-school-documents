<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * THE NUMBERING COUNTERS — `school_document_counters`.
 *
 * Reconstructed from `public/db.php` (`document_register_tables`) and from
 * `documents/_doc_lib.php` `doc_next_reference()`, which is the only reader and
 * writer.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * WHAT THE LEGACY DOES, MEASURED AGAINST ITS OWN COMMENTS
 * ════════════════════════════════════════════════════════════════════════════
 *
 * The legacy comment at `documents/_doc_lib.php:94-97` says the counter row is "locked
 * with FOR UPDATE before it is read". There is no `FOR UPDATE` in the function.
 * What it runs is an upsert:
 *
 *     INSERT … ON DUPLICATE KEY UPDATE last_no = LAST_INSERT_ID(last_no + 1)
 *
 * On InnoDB that statement takes an exclusive row lock on the counter, held
 * until the caller commits, so two registrations in one school cannot read the
 * same `last_no`. The legacy's numbering is therefore sound on the engine it
 * runs on, and the comment is wrong about the mechanism, not the outcome.
 *
 * The port cannot use that statement: a repository may not hand-write
 * `ON DUPLICATE KEY` (CLAUDE.md, the portable `DatabasePort::upsert()` rule),
 * and `upsert()` cannot express `last_no + 1`. So the allocator is three
 * portable statements in the caller's transaction — insert-if-absent, a
 * relative `UPDATE`, a read of the value it wrote — and the UNIQUE index on
 * `school_documents.reference` remains the guard against a duplicate number.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * ONE SCHOOL PER DATABASE
 * ════════════════════════════════════════════════════════════════════════════
 *
 * The legacy keys this on `(school_id, year, prefix)`. The `school_id` column
 * is gone; `UNIQUE(year, prefix)` is the same key for a database that holds one
 * school.
 */
return new class implements MigrationInterface {
    public function up(SchemaBuilderInterface $schema): void
    {
        $schema->create('school_document_counters', function ($table): void {
            $table->id();

            // The calendar year the number belongs to. From the injected clock,
            // not the database's (`documents/_doc_lib.php:103` uses PHP's date()).
            $table->unsignedInteger('year');

            // `ENT`, `SOR` or `INT`.
            $table->string('prefix', 8);

            // The last number issued for this year and prefix.
            $table->unsignedInteger('last_no')->default(0);

            $table->unique(['year', 'prefix'], 'uq_counter_year_prefix');
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropIfExists('school_document_counters');
    }
};
