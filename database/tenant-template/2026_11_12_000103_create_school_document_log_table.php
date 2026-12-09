<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * THE ACCESS LOG — `school_document_log`.
 *
 * Reconstructed from `public/db.php` (`document_register_tables`) and from its
 * writers: `documents/_doc_lib.php` `doc_log()` and `documents/api/action.php`.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * WHAT THE LEGACY LOGGED, AND WHAT IT DID NOT
 * ════════════════════════════════════════════════════════════════════════════
 *
 * The legacy log records CHANGES: created, edited, assigned, status, file,
 * note, trashed, restored. It does NOT record reads. `documents/api/file.php`
 * serves a scan and writes nothing; `detail.php` shows the history and writes
 * nothing. So "who read this letter" was not answerable in the legacy at all.
 *
 * This port adds one action, `read`, for every file served. `to_value` carries
 * the FILE id so a read is traceable to the exact scan; the log never carries a
 * storage key, a path, or document content.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * ONE TABLE, TWO OWNERS
 * ════════════════════════════════════════════════════════════════════════════
 *
 * `document_id` is either a register document (`DOC…`) or a person's document
 * (`PER…`, see `person_documents`). Reads of a child's birth certificate are
 * the reads that most need a trail, and they have no register row to hang off,
 * so both kinds share this table rather than each growing a log.
 */
return new class implements MigrationInterface {
    public function up(SchemaBuilderInterface $schema): void
    {
        $schema->create('school_document_log', function ($table): void {
            $table->id();

            // `DOC…` for a register document, `PER…` for a person's document.
            $table->string('document_id', 24);

            // `created`, `edited`, `assigned`, `status`, `file`, `note`,
            // `trashed`, `restored`, `purged`, and `read` (this port).
            $table->string('action', 32);
            $table->string('detail', 500)->default('');
            $table->string('from_value', 128)->default('');
            $table->string('to_value', 128)->default('');
            $table->string('actor_id', 64)->default('');
            $table->string('actor_name', 255)->default('');
            $table->dateTime('created_at');

            // "The history of this document, in order" — what detail.php reads.
            $table->index(['document_id', 'id'], 'idx_doclog');
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropIfExists('school_document_log');
    }
};
