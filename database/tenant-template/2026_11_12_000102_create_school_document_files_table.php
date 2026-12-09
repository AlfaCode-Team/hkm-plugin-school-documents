<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * THE SCANS OF A REGISTER DOCUMENT — `school_document_files`.
 *
 * Reconstructed from `public/db.php` (the `document_register_tables` step) and
 * from the statements that read and write it: `documents/api/save.php` inserts,
 * `documents/api/file.php` joins it to the register, `documents/api/action.php`
 * deletes on purge, `documents/api/detail.php` lists it.
 *
 * `stored_name` holds the KEY the bytes were written under in `StoragePort`,
 * not a filesystem path. The legacy kept a bare file name under a web-served
 * folder; here the key has no meaning outside the storage adapter, and the
 * request never supplies any part of it.
 */
return new class implements MigrationInterface {
    public function up(SchemaBuilderInterface $schema): void
    {
        $schema->create('school_document_files', function ($table): void {
            $table->id();

            // `FIL` + 14 hex. The handle `file.php` is asked for.
            $table->string('file_id', 24);

            // The register row this hangs off. Not a foreign key: `purge` deletes
            // the files explicitly, after the commit (docs/PORT.md §6).
            $table->string('document_id', 24);

            // The StoragePort key, generated here from random bytes.
            $table->string('stored_name', 255);

            // The uploader's name. Shown and sent back in Content-Disposition,
            // never used to build a key.
            $table->string('original_name', 255)->default('');
            $table->string('mime', 128)->default('');
            $table->integer('size_bytes')->default(0);
            $table->string('uploaded_by', 64)->default('');
            $table->dateTime('created_at');

            $table->unique(['file_id'], 'uq_file_id');
            $table->index(['document_id'], 'idx_docfile');
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropIfExists('school_document_files');
    }
};
