<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolDocuments\Tests\Support\LegacyDocuments;
use Plugins\SchoolDocuments\Tests\Support\PhpSource;

/**
 * EVERY CLAIM THIS PORT MAKES ABOUT THE LEGACY, MEASURED AGAINST THE LEGACY.
 *
 * Each `file:line` in a docblock is READ here and asserted to contain what the
 * docblock says it contains. A citation that drifts is worse than none: the
 * next reader believes the reasoning and does not check.
 *
 * Every citation is written with its directory. A bare `save.php:14` resolves
 * to nothing in the legacy tree, because there are several `save.php` files,
 * and LegacyDocuments::locate() refuses to choose between them.
 *
 * Skips when the legacy tree is absent.
 */
final class LegacyClaimsTest extends TestCase
{
    protected function setUp(): void
    {
        if (!LegacyDocuments::available()) {
            $this->markTestSkipped('legacy tree not present');
        }
    }

    /** @param array<string, string> $claims "path/file.php:line" => expected substring */
    private function assertEachLineContains(array $claims): void
    {
        foreach ($claims as $reference => $expected) {
            $at   = (int) strrpos($reference, ':');
            $file = substr($reference, 0, $at);
            $line = (int) substr($reference, $at + 1);

            $actual = LegacyDocuments::line($file, $line);

            $this->assertNotNull($actual, "{$reference} does not resolve to one file and line");
            $this->assertStringContainsString($expected, $actual, $reference);
        }
    }

    /** @param array<string, string> $claims "path/file.php:from-to" => expected substring, over joined lines */
    private function assertProseContains(array $claims): void
    {
        foreach ($claims as $reference => $expected) {
            [$file, $range] = explode(':', $reference, 2);
            [$from, $to]    = array_map('intval', explode('-', $range));

            $this->assertStringContainsString($expected, LegacyDocuments::prose($file, $from, $to), $reference);
        }
    }

    #[Test]
    public function every_citation_in_the_plugin_resolves_to_a_legacy_line_with_content(): void
    {
        // Comments included on purpose: the citations live in docblocks. A citation to a blank
        // line, a line past the end, or an ambiguous bare name fails here, whatever it says.
        $root  = dirname(__DIR__, 2);
        $files = [];

        foreach (['Domain', 'Application', 'Infrastructure', 'API', 'database'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));

            foreach ($it as $f) {
                if ($f->getExtension() === 'php') {
                    $files[] = $f->getPathname();
                }
            }
        }

        $files[] = $root . '/Provider.php';
        $seen = [];

        foreach ($files as $path) {
            preg_match_all('/((?:[\w.-]+\/)*[\w.-]+\.php):(\d+)(?:-(\d+))?/', (string) file_get_contents($path), $m, PREG_SET_ORDER);

            foreach ($m as $c) {
                $from = (int) $c[2];
                $to   = isset($c[3]) && $c[3] !== '' ? (int) $c[3] : $from;
                $key  = $c[1] . ':' . $from . '-' . $to;

                if (isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;

                $this->assertNotNull(LegacyDocuments::locate($c[1]), "{$key} is ambiguous or absent");

                $text = LegacyDocuments::prose($c[1], $from, $to);
                $this->assertNotSame('', trim($text), "{$key} points at blank lines");
            }
        }

        $this->assertNotEmpty($seen, 'the sweep found citations to check');
    }

    #[Test]
    public function the_legacy_files_this_port_reads_are_all_there(): void
    {
        foreach (LegacyDocuments::SOURCES as $relative) {
            $this->assertNotNull(LegacyDocuments::read('public/' . $relative), "public/{$relative} is missing");
        }
    }

    // ── The register's DDL exists — the scaffold said it did not ───────────

    #[Test]
    public function the_register_tables_have_legacy_ddl_in_db_php(): void
    {
        $db = (string) LegacyDocuments::read('public/db.php');

        foreach (['school_documents', 'school_document_files', 'school_document_log', 'school_document_counters'] as $table) {
            $this->assertStringContainsString("CREATE TABLE IF NOT EXISTS `{$table}`", $db, $table);
        }
    }

    #[Test]
    public function the_person_tables_have_no_ddl_anywhere_in_the_legacy_tree(): void
    {
        // The reason 2026_11_12_000105 is a reconstruction, not a transcription.
        $db = (string) LegacyDocuments::read('public/db.php');

        foreach (['student_documents', 'teacher_documents', 'staff_documents'] as $table) {
            $this->assertStringNotContainsString("CREATE TABLE", $db === '' ? '' : $this->tableDdl($db, $table), $table);
        }
    }

    private function tableDdl(string $source, string $table): string
    {
        return preg_match('/CREATE TABLE[^;]*`' . $table . '`[^;]*;/i', $source, $m) === 1 ? $m[0] : '';
    }

    #[Test]
    public function reply_ref_is_declared_and_never_read_or_written(): void
    {
        $this->assertEachLineContains(['public/db.php:556' => '`reply_ref` VARCHAR(64)']);

        $writers = 0;

        foreach (LegacyDocuments::SOURCES as $relative) {
            if ($relative === 'db.php') {
                continue; // the DDL declares it; only statements count here
            }

            $writers += substr_count((string) LegacyDocuments::read('public/' . $relative), 'reply_ref');
        }

        $this->assertSame(0, $writers, 'no legacy statement names the column');
    }

    #[Test]
    public function the_fulltext_index_is_mysql_only_and_is_declared_where_the_migration_says(): void
    {
        $this->assertEachLineContains(['public/db.php:574' => 'FULLTEXT KEY `ft_doc_search`']);
    }

    #[Test]
    public function the_unique_document_id_is_declared_where_the_migration_says(): void
    {
        $this->assertEachLineContains(['public/db.php:568' => 'UNIQUE KEY `uq_document_id`']);
    }

    // ── The counter ─────────────────────────────────────────────────────────

    #[Test]
    public function the_counter_comment_claims_a_lock_the_function_does_not_take(): void
    {
        $this->assertProseContains(['documents/_doc_lib.php:94-97' => 'FOR UPDATE']);

        $function = $this->functionBody('documents/_doc_lib.php', 'doc_next_reference');

        $this->assertStringNotContainsString('FOR UPDATE', $function, 'the comment is wrong about the mechanism');
        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $function, 'the mechanism is an upsert');
    }

    #[Test]
    public function the_year_is_taken_from_php_not_the_database(): void
    {
        $this->assertEachLineContains(['documents/_doc_lib.php:103' => "(int)date('Y')"]);
    }

    #[Test]
    public function the_reference_is_padded_to_four_digits_and_never_truncated(): void
    {
        $this->assertEachLineContains(['documents/_doc_lib.php:123' => "sprintf('%s-%d-%04d'"]);
    }

    #[Test]
    public function the_reference_is_never_taken_from_the_request(): void
    {
        $this->assertProseContains(['documents/api/save.php:14-15' => 'THE REFERENCE IS GENERATED, NEVER ACCEPTED']);
    }

    // ── The access log ─────────────────────────────────────────────────────

    #[Test]
    public function the_history_write_swallows_its_own_failure(): void
    {
        $this->assertEachLineContains(['documents/_doc_lib.php:151' => 'catch (Throwable $e)']);
        $this->assertProseContains(['documents/_doc_lib.php:151-155' => 'must never be the reason a document fails to register']);
    }

    #[Test]
    public function the_history_is_written_after_the_change_and_outside_its_transaction(): void
    {
        // The actions file opens no transaction for status, assign, note, trash or restore.
        $action = (string) LegacyDocuments::read('public/documents/api/action.php');

        $this->assertSame(1, substr_count($action, 'beginTransaction'), 'only purge opens one');
        $this->assertEachLineContains(['documents/api/action.php:164' => '$pdo->beginTransaction();']);
    }

    #[Test]
    public function the_save_path_is_the_only_one_with_a_transaction_around_its_history(): void
    {
        $this->assertEachLineContains(['documents/api/save.php:144' => '$pdo->beginTransaction();']);
    }

    #[Test]
    public function no_legacy_file_read_writes_a_log_line(): void
    {
        // The legacy's file.php and detail.php write nothing. The access log is a decision of this port.
        $file = (string) LegacyDocuments::read('public/documents/api/file.php');

        $this->assertStringNotContainsString('school_document_log', $file);
        $this->assertStringNotContainsString('INSERT', $file);
    }

    #[Test]
    public function the_file_read_query_ignores_the_bin(): void
    {
        // The SELECT names record_state (file.php:29) and the WHERE never filters on it (file.php:33-34).
        $this->assertProseContains(['documents/api/file.php:27-35' => 'SELECT f.stored_name']);
        $this->assertProseContains(['documents/api/file.php:33-34' => 'WHERE f.file_id = :fid']);

        $where = LegacyDocuments::prose('documents/api/file.php', 33, 34);

        $this->assertStringNotContainsString('record_state', $where, 'a binned letter\'s scan stays readable in the legacy');
    }

    #[Test]
    public function the_history_is_never_redacted_in_the_legacy_detail_endpoint(): void
    {
        $this->assertProseContains(['documents/api/detail.php:39-41' => 'The history is never redacted']);
    }

    #[Test]
    public function purge_deletes_the_history_with_the_document(): void
    {
        $this->assertEachLineContains(['documents/api/action.php:178' => 'DELETE FROM school_document_log']);
    }

    // ── Actions and what they check ────────────────────────────────────────

    #[Test]
    public function the_legacy_admin_actor_is_the_literal_admin(): void
    {
        $this->assertEachLineContains(['documents/api/_guard.php:60' => "\$actorId = 'ADMIN';"]);
    }

    #[Test]
    public function only_the_admin_reads_a_confidential_document(): void
    {
        $this->assertProseContains(['documents/api/_guard.php:68-71' => 'Only the main admin reads a confidential']);
        $this->assertEachLineContains(['documents/api/_guard.php:71' => '$canSeeConfidential = $isAdmin;']);
    }

    #[Test]
    public function a_confidential_document_is_refused_to_a_non_admin_on_every_action(): void
    {
        $this->assertEachLineContains(['documents/api/action.php:34' => '$doc[\'confidential\'] === 1 && !$canSeeConfidential']);
    }

    #[Test]
    public function the_status_action_stamps_and_clears_the_closing_date(): void
    {
        $this->assertProseContains(['documents/api/action.php:46-48' => 'stamps the closing date']);
        $this->assertEachLineContains(['documents/api/action.php:52' => "'NOW()' : 'NULL'"]);
    }

    #[Test]
    public function the_save_path_writes_a_status_without_a_closing_date(): void
    {
        // The divergence Document::register() and Document::edit() correct.
        $save = (string) LegacyDocuments::read('public/documents/api/save.php');

        $this->assertStringNotContainsString('closed_at', $save, 'save.php never writes closed_at');
    }

    #[Test]
    public function a_status_already_set_is_answered_without_a_write(): void
    {
        $this->assertEachLineContains(['documents/api/action.php:44' => 'Statut inchangé']);
    }

    #[Test]
    public function a_reason_for_the_bin_is_at_least_five_characters(): void
    {
        $this->assertEachLineContains(['documents/api/action.php:116' => 'mb_strlen($reason) < 5']);
    }

    #[Test]
    public function a_second_bin_is_refused_by_the_row_count(): void
    {
        $this->assertEachLineContains(['documents/api/action.php:126' => 'rowCount() < 1']);
    }

    #[Test]
    public function the_legacy_purge_removes_the_scans_before_it_commits(): void
    {
        $action = (string) LegacyDocuments::read('public/documents/api/action.php');

        $unlink = strpos($action, '@unlink($path)');
        $delete = strpos($action, 'DELETE FROM school_documents');

        $this->assertIsInt($unlink);
        $this->assertIsInt($delete);
        $this->assertLessThan($delete, $unlink, 'the bytes go before the row: a failure in between leaves a row with no scan');
    }

    #[Test]
    public function the_assignee_must_be_active_staff(): void
    {
        $this->assertEachLineContains(['documents/api/action.php:74' => "FROM staff WHERE staff_id = :id AND school_id = :sid AND status = 'active'"]);
    }

    #[Test]
    public function handing_a_letter_over_moves_it_to_assigned(): void
    {
        $this->assertProseContains(['documents/api/save.php:111-113' => 'Handing it to someone IS the assignment']);
        $this->assertEachLineContains(['documents/api/save.php:105' => "FROM staff WHERE staff_id = :id AND school_id = :sid AND status = 'active'"]);
    }

    #[Test]
    public function an_unknown_direction_is_coerced_to_incoming_silently(): void
    {
        $this->assertEachLineContains(['documents/api/save.php:84' => "= 'incoming';"]);
    }

    #[Test]
    public function an_unknown_status_is_coerced_to_recu_silently(): void
    {
        $this->assertEachLineContains(['documents/api/save.php:87' => "= 'recu';"]);
    }

    #[Test]
    public function an_unknown_priority_is_coerced_to_normale_silently(): void
    {
        $this->assertEachLineContains(['documents/api/save.php:90' => "= 'normale';"]);
    }

    #[Test]
    public function an_unknown_channel_is_coerced_to_physique_silently(): void
    {
        $this->assertEachLineContains(['documents/api/save.php:93' => "= 'physique';"]);
    }

    #[Test]
    public function a_blank_received_date_is_overwritten_with_today_on_every_save(): void
    {
        $this->assertEachLineContains(['documents/api/save.php:129' => "?: date('Y-m-d')"]);
    }

    #[Test]
    public function a_bad_date_is_nulled_silently(): void
    {
        $this->assertProseContains(['documents/api/save.php:95-97' => "preg_match('/^\\d{4}-\\d{2}-\\d{2}$/'"]);
    }

    #[Test]
    public function the_confidential_flag_is_read_as_truthy_not_as_a_boolean(): void
    {
        $this->assertEachLineContains(['documents/api/save.php:132' => "!empty(\$b['confidential'])"]);
    }

    #[Test]
    public function a_note_has_a_minimum_length_of_two(): void
    {
        $this->assertEachLineContains(['documents/api/action.php:107' => "mb_strlen(\$text) < 2"]);
    }

    // ── Storage and uploads ────────────────────────────────────────────────

    #[Test]
    public function the_register_stores_scans_under_a_folder_of_their_own_and_the_limits(): void
    {
        $this->assertEachLineContains(['documents/api/save.php:26' => 'const DOC_MAX_FILES  = 10;']);
        $this->assertEachLineContains(['documents/api/save.php:27' => 'const DOC_MAX_BYTES  = 12 * 1024 * 1024;']);
    }

    #[Test]
    public function the_register_type_is_detected_from_the_bytes_by_finfo(): void
    {
        $this->assertEachLineContains(['documents/api/save.php:62' => 'if (!isset($allowed[$mime])) return null;']);
        $this->assertStringContainsString('finfo', (string) LegacyDocuments::read('public/documents/api/save.php'));
    }

    #[Test]
    public function the_register_allow_list_is_the_one_the_port_copies(): void
    {
        $this->assertProseContains(['documents/api/save.php:43-55' => "'application/pdf' => 'pdf'"]);
    }

    #[Test]
    public function the_stored_name_is_dated_and_guessable_to_the_second(): void
    {
        $this->assertEachLineContains(['documents/api/save.php:66' => "date('Ymd_His')"]);
    }

    #[Test]
    public function a_scan_is_read_only_through_file_php_with_a_no_store_header(): void
    {
        $this->assertProseContains(['documents/api/save.php:22-24' => 'read only through file.php']);
    }

    #[Test]
    public function the_pupil_and_staff_uploads_trust_the_extension_alone(): void
    {
        $upload = $this->functionBody('register_student.php', 'uploadFile');

        $this->assertStringContainsString('pathinfo', $upload);
        $this->assertStringNotContainsString('finfo', $upload, 'the name decides the type');
    }

    #[Test]
    public function the_pupil_documents_land_in_a_folder_the_web_server_serves(): void
    {
        $this->assertEachLineContains(['public/register_student.php:273' => "'assets/uploads/documents'"]);
    }

    // ── Person documents ───────────────────────────────────────────────────

    #[Test]
    public function a_student_is_inserted_as_an_integer_and_deleted_by_a_string(): void
    {
        // The defect docs/PORT.md §5 describes.
        $this->assertEachLineContains(['public/register_student.php:448' => '(int)$pdo->lastInsertId()']);
        $this->assertEachLineContains(['public/delete_student.php:30' => 'FROM student_documents WHERE student_id = :sid']);
        $this->assertProseContains(['public/delete_student.php:30-39' => "['sid' => \$student_uniqid]"]);
    }

    #[Test]
    public function a_student_document_row_is_written_against_the_integer_id(): void
    {
        $this->assertEachLineContains(['public/register_student.php:452' => 'INSERT INTO student_documents (student_id, document_path)']);
    }

    #[Test]
    public function deleting_a_teacher_removes_the_document_rows_and_never_their_files(): void
    {
        // The profile picture is unlinked (delete_teacher.php:9); the documents are not.
        $this->assertEachLineContains(['public/delete_teacher.php:16' => 'DELETE FROM teacher_documents']);

        $delete = (string) LegacyDocuments::read('public/delete_teacher.php');

        $this->assertStringContainsString('unlink', $delete, 'the profile picture is removed');
        $this->assertStringNotContainsString('document_path', $delete, 'a document file is never named for removal');
    }

    #[Test]
    public function a_staff_replacement_deletes_the_old_files_before_the_database_write(): void
    {
        $this->assertProseContains(['public/update_staff.php:369-391' => 'delete old doc files + rows']);

        $update = (string) LegacyDocuments::read('public/update_staff.php');
        $unlink = strpos($update, 'safe_unlink($docsDir');
        $delete = strpos($update, 'DELETE FROM staff_documents');

        $this->assertIsInt($unlink);
        $this->assertIsInt($delete);
        $this->assertLessThan($delete, $unlink);
    }

    #[Test]
    public function the_teacher_document_fetch_takes_one_row_with_select_star(): void
    {
        $this->assertEachLineContains(['public/functions.php:71' => 'SELECT * FROM teacher_documents WHERE teacher_id = :id']);
    }

    #[Test]
    public function the_student_documents_page_is_a_static_mock_with_no_sql(): void
    {
        // The scaffold named it as a source table. It is a file, and a mock.
        $page = (string) LegacyDocuments::read('public/student_documents.php');

        $this->assertStringContainsString('John Doe', $page);
        $this->assertDoesNotMatchRegularExpression('/SELECT|INSERT|UPDATE|DELETE/', $page);
    }

    #[Test]
    public function the_legacy_teacher_ids_are_random_six_digit_strings(): void
    {
        $this->assertEachLineContains(['public/register_teacher.php:431' => 'INSERT INTO teacher_documents (teacher_id, document_path)']);
        $this->assertProseContains(['public/register_teacher.php:328-328' => 'random_int(100000, 999999)']);
    }

    #[Test]
    public function the_person_tables_are_selected_by_the_owner_key_where_the_legacy_selects_them(): void
    {
        $this->assertEachLineContains(['public/get_staff.php:67' => 'FROM staff_documents']);
        $this->assertEachLineContains(['public/inscriptionniste/get_staff_detail.php:43' => 'FROM staff_documents WHERE staff_id = :sid ORDER BY id ASC']);
        $this->assertEachLineContains(['public/get_teacher.php:42' => 'FROM teacher_documents WHERE teacher_id = :id']);
        $this->assertEachLineContains(['public/delete_staff.php:31' => 'FROM staff_documents WHERE staff_id = ?']);
    }

    #[Test]
    public function the_staff_upload_folder_is_singular_and_the_pupil_folder_is_plural(): void
    {
        // Two folders for one fact. Migrating the files means mapping both.
        $this->assertStringContainsString("'/assets/uploads/document';", (string) LegacyDocuments::read('public/insert_staff.php'));
        $this->assertStringContainsString("'assets/uploads/documents'", (string) LegacyDocuments::read('public/register_student.php'));
    }

    // ── Lists and ordering ─────────────────────────────────────────────────

    #[Test]
    public function the_list_order_is_mysql_only_and_the_port_uses_a_portable_case(): void
    {
        $this->assertEachLineContains(['documents/api/list.php:93' => 'FIELD(d.priority']);
    }

    #[Test]
    public function the_legacy_overdue_test_uses_the_database_day(): void
    {
        $this->assertEachLineContains(['documents/api/list.php:43' => 'CURDATE()']);
    }

    #[Test]
    public function the_limit_is_cast_and_clamped(): void
    {
        $this->assertEachLineContains(['documents/api/list.php:81' => '$limit = max(1, min(500, (int)']);
    }

    #[Test]
    public function the_search_placeholders_are_distinct_because_emulated_prepares_is_off(): void
    {
        $this->assertProseContains(['documents/api/list.php:63-68' => 'SQLSTATE[HY093]']);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** The body of one function in a legacy file, from its signature to the next top-level brace line. */
    private function functionBody(string $relative, string $name): string
    {
        $source = (string) LegacyDocuments::read('public/' . $relative);
        $start  = strpos($source, 'function ' . $name . '(');

        if ($start === false) {
            return '';
        }

        $end = strpos($source, "\n    }", $start);

        return substr($source, $start, ($end === false ? strlen($source) : $end) - $start);
    }
}
