# Changelog

All notable changes to this plugin are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [0.1.0] — 2026-12-09
### Added

- The `school.documents` port from the legacy Elimu documents code: a register of
  letters with numbered references, a workflow, an assignee, a bin and a history;
  scans; and files on record for pupils, teachers and staff.
- Five per-school tables, shipped in `database/tenant-template` only: `school_documents`,
  `school_document_files`, `school_document_log`, `school_document_counters`,
  `person_documents`.
- `SchoolDocumentsContract` with 18 methods, and 17 routes under `/api/documents`.
- An access log of reads: every scan and every person file read is recorded, and
  is refused when the record cannot be written.
- `GET /data-quality`: counts of wrong or unverifiable data, zeroes omitted.
- Narrow ports for staff and owner recognition, with unverified defaults that are
  counted rather than assumed.

### Changed — behaviour that differs from the legacy, deliberately

- Per-school tables are no longer created in the central database. The migrations were shipped in both `database/migrations` and `database/tenant-template`, so every per-school table was also created centrally, where no school's data belongs. Per-school tables now ship in `database/tenant-template` only, and `database/migrations` holds nothing but a `.gitkeep`. `MigrationParityTest` pins the split and fails if a tenant table reappears in `database/migrations`.

- The `RequestConnection` and `TransactionManager` were bound with `bind()`, not `singleton()`. Under the Database plugin's transient `DatabasePort` each resolution opened a new PDO, so a repository and the transaction manager could hold different connections and a rollback undid nothing. Both are now `singleton()`. `ContractWiringTest::the_connection_is_SHARED_even_when_the_port_binding_is_transient` pins it.

- **Unknown direction, status, priority or channel is refused by field name.**
  The legacy coerces each to a default silently.
- **Impossible dates are refused, not stored as NULL.**
- **A blank date of receipt keeps its value on edit.** The legacy writes today.
- **A letter created or edited straight into a terminal status gets its closing
  date.** The legacy stamps it only on the status action.
- **A binned letter refuses edit, assignment, note, attachment and status change.**
  The legacy allows them. Restore and purge remain.
- **A binned letter's scans are readable by the administrator only.**
- **A change and its history line are written in one transaction.** A failed
  history write rolls the change back. The legacy swallows the failure.
- **A read of a scan is logged, and is refused if the log cannot be written.** The
  legacy logs no reads at all.
- **Purge keeps the history.** The legacy deletes the document's log lines.
- **Purge removes the bytes after the commit.** The legacy removes them before.
- **A batch of attachments is refused whole, naming the failing index.** The
  legacy keeps the good files and reports a count.
- **The history's note text and bin reason are blanked for a non-administrator on
  a confidential letter.**
- **Downloads of an inline PDF carry a `sandbox` Content-Security-Policy**, and
  `Content-Disposition` is RFC 6266 encoded.
- **Ranges are served when the bound storage can serve them.**
- **An unknown role is refused, not promoted to administrator.**
- **Person-file removal is administrator-only, and removing a person removes their
  files.** The legacy has no rule, and leaves the files on disk.
- **A person's file can be attached only to an owner the roll does not refuse.**
- **The numbering counter uses three portable statements** instead of
  `ON DUPLICATE KEY UPDATE`.
- **The register list orders by `CASE`, not `FIELD()`**, so it runs on every engine.

### Not reproduced

- `reply_ref` — declared in the legacy DDL, used by no statement.
- `FULLTEXT ft_doc_search` — MySQL-only, and the legacy's search uses `LIKE`.
- `school_id` on every row — one school per database.
- The literal `ADMIN` as an author id, and the session reads of `$_SESSION`.
- The reception desk's special path. A reception login is treated as staff.
- The department list and the assignee picker (UI reference data, `school.directory`'s).
- The runtime `CREATE TABLE` on first request (`_doc_lib.php:193-221`). Migrations
  replace it.
- `student_documents.php`, a static mock page with sample data.
- Pupil, teacher and staff files served directly from `assets/uploads/`.

### Known limitations

- Not run on MySQL or PostgreSQL. The integration suite runs on SQLite.
- `FOR UPDATE` on a register read is emitted on MySQL only, and is not exercised.
- Scans are not sanitised. PDF JavaScript and office macros remain a residual risk.
- An orphaned stored object cannot be found without a `StoredObjectInventory`.
- A reference whose counter row is missing entirely is not reported.
- Person files are readable by any identified staff member. There is no
  permission model.
- The register list makes one count query per row, bounded at 500 rows.
- The `student_id` column type in the legacy's production database is unknown, so
  the legacy's pupil-document deletion may have deleted another child's files.
  See `docs/PORT.md` §5.
