<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * THE REGISTER OF LETTERS — `school_documents`.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * THE DDL EXISTS. THE SCAFFOLD SAID IT DID NOT.
 * ════════════════════════════════════════════════════════════════════════════
 *
 * `docs/PORT.md` §1 records that the scaffold described this table as one of
 * the ~50 with no DDL anywhere in the legacy tree. It is wrong: the register's
 * four tables are created by `elimu_migration_steps()['document_register_tables']`
 * in `public/db.php`, which is the DDL this migration reconstructs. The
 * columns below are the legacy's, with one difference: its `ENUM(...)` columns
 * are `VARCHAR` here, because SQLite has no enum and a `CHECK` compiles
 * differently on each engine. The closed sets are enforced in the Domain,
 * where they can carry the reason a value is refused.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * WHAT WAS NOT REPRODUCED
 * ════════════════════════════════════════════════════════════════════════════
 *
 *   `reply_ref`   — declared at public/db.php:556 and read or written by NO statement
 *                   in the legacy tree. A column nothing uses is not carried.
 *   `school_id`   — one school per DATABASE. The legacy unique key
 *                   `uq_doc_reference (school_id, reference)` becomes
 *                   `UNIQUE(reference)`, which is the same guarantee here.
 *   `FULLTEXT`    — `ft_doc_search` (`public/db.php:574`) is MySQL-only, and the legacy
 *                   list deliberately searches with LIKE, so nothing reads it.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * THE REFERENCE IS THE GUARD, NOT THE COUNTER
 * ════════════════════════════════════════════════════════════════════════════
 *
 * `UNIQUE(reference)` is what refuses a duplicate number. The counter that
 * allocates it is a convenience; if anything ever computed the same number
 * twice, this index is the one that says no. `NumberingFlowTest` proves it by
 * bypassing the allocator.
 */
return new class implements MigrationInterface {
    public function up(SchemaBuilderInterface $schema): void
    {
        $schema->create('school_documents', function ($table): void {
            $table->id();

            // The public handle a row is cited by (`DOC` + 14 hex). Random, so
            // it cannot be guessed from the reference; unique because the API
            // addresses rows by it.
            $table->string('document_id', 24);

            // ENT-2026-0042 — allocated, never accepted from the caller
            // (documents/api/save.php:14). NOT NULL: an empty reference would sit in the
            // unique index as a single shared value.
            $table->string('reference', 64);

            // `incoming` | `outgoing` | `internal` — closed in the Domain.
            $table->string('direction', 12)->default('incoming');
            $table->string('doc_type', 64)->default('Courrier');

            // `physique` | `courriel` | `main_propre` | `poste` | `coursier` | `fax` | `autre`
            $table->string('channel', 16)->default('physique');

            $table->string('subject', 255);
            $table->text('description')->nullable();

            $table->string('party_name', 255)->default('');
            $table->string('party_org', 255)->default('');
            $table->string('party_contact', 255)->default('');
            $table->string('department', 128)->default('');

            // The staff id the document is handed to. `assigned_name` is
            // captured AT ASSIGNMENT (documents/api/save.php:100), so the register still
            // reads after a rename or a departure.
            $table->string('assigned_to', 64)->default('');
            $table->string('assigned_name', 255)->default('');

            $table->date('doc_date')->nullable();
            $table->date('received_on')->nullable();
            $table->date('due_date')->nullable();

            // Stamped when the document reaches a terminal status, cleared
            // when it leaves one (documents/api/action.php:46-48). Written from the injected
            // clock, never NOW() — see docs/PORT.md §4.
            $table->dateTime('closed_at')->nullable();

            // `normale` | `importante` | `urgente`
            $table->string('priority', 12)->default('normale');
            $table->boolean('confidential')->default(false);

            // `recu` | `en_cours` | `assigne` | `traite` | `archive` | `clos`
            $table->string('status', 16)->default('recu');
            $table->boolean('requires_reply')->default(false);

            $table->string('tags', 255)->default('');
            $table->text('note')->nullable();

            $table->string('recorded_by', 64)->default('');
            $table->string('recorded_by_name', 255)->default('');

            // `live` | `trashed`. A bin, not a delete: `purge` is the only path
            // that removes a row, and only from the bin (documents/api/action.php:154-157).
            $table->string('record_state', 10)->default('live');
            $table->dateTime('trashed_at')->nullable();
            $table->string('trashed_by', 64)->nullable();
            $table->text('trash_reason')->nullable();

            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['document_id'], 'uq_document_id');
            $table->unique(['reference'], 'uq_doc_reference');

            // The register's default view: live rows in one status.
            $table->index(['record_state', 'status'], 'idx_doc_state');
            $table->index(['direction'], 'idx_doc_direction');
            $table->index(['assigned_to'], 'idx_doc_assigned');
            $table->index(['due_date'], 'idx_doc_due');
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropIfExists('school_documents');
    }
};
