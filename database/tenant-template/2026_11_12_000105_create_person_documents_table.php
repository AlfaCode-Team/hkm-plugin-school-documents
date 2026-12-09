<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * A FILE ATTACHED TO A PERSON — `person_documents`.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * THREE LEGACY TABLES, ONE FACT
 * ════════════════════════════════════════════════════════════════════════════
 *
 * `student_documents`, `teacher_documents` and `staff_documents` each hold a
 * `(owner, document_path)` pair and nothing else the code reads. Their writes
 * and reads are the same shape in every file that touches them:
 *
 *   student_documents  public/register_student.php:452  public/delete_student.php:30,39
 *   teacher_documents  public/register_teacher.php:431  public/get_teacher.php:42, public/functions.php:71
 *   staff_documents    public/insert_staff.php:333      public/update_staff.php:369,387,391
 *                      public/delete_staff.php:31,41    public/get_staff.php:67
 *
 * They differ in the owner's key — and that difference is itself a bug, not a
 * design (docs/PORT.md §5): a student's owner is inserted as the integer
 * `lastInsertId()` (public/register_student.php:448) and deleted by the string
 * `student_uniqid` (public/delete_student.php:30). They also differ in the folder the
 * bytes land in (`assets/uploads/documents` for pupils, `…/document` for
 * staff). None of that is a difference in the FACT, so the three collapse into
 * one table with an owner kind.
 *
 * NO DDL EXISTS for any of the three in the legacy tree. The columns below are
 * the ones the statements above reference, and nothing more.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * WHY THIS IS NOT A REGISTER DOCUMENT
 * ════════════════════════════════════════════════════════════════════════════
 *
 * `school_documents` is a register of letters with a number, a workflow and a
 * bin. A birth certificate handed in at enrolment is none of those. Folding it
 * into the register would hand a pupil's file a reference number and a status
 * it does not need, and put it in the bin on a clerk's whim.
 */
return new class implements MigrationInterface {
    public function up(SchemaBuilderInterface $schema): void
    {
        $schema->create('person_documents', function ($table): void {
            $table->id();

            // `PER` + 14 hex. The handle a read is asked for, and the id the
            // access log records a read under.
            $table->string('person_document_id', 24);

            // `student`, `teacher` or `staff`. Closed in the Domain.
            $table->string('owner_kind', 12);

            // The public id of the person in `school.people`. A string in every
            // case: the legacy stores a student as an integer on insert and
            // looks it up by a string on delete, which is docs/PORT.md §5.
            $table->string('owner_id', 64);

            // The StoragePort key (was `document_path`, a bare file name).
            $table->string('stored_name', 255);
            $table->string('original_name', 255)->default('');
            $table->string('mime', 128)->default('');
            $table->integer('size_bytes')->default(0);
            $table->string('uploaded_by', 64)->default('');
            $table->dateTime('created_at');

            $table->unique(['person_document_id'], 'uq_person_document_id');

            // "Everything on file for this person" — the read every profile makes.
            $table->index(['owner_kind', 'owner_id'], 'idx_person_owner');
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropIfExists('person_documents');
    }
};
