# Porting `school.documents`

The account of what was ported from the legacy Elimu documents code, what was
not, what the port cannot fix, and every decision that looks wrong and is not.

**Status: ported, not deployed.** 312 tests (107 unit, 205 integration), 1 702
assertions, all green. 61 defects injected one at a time: 58 caught, one
equivalent, two declared survivors (see §12).

| | |
|---|---|
| Legacy source | `public/documents/` (`_doc_lib.php`, `api/{_guard,save,action,file,detail,list}.php`), `public/db.php` (`document_register_tables`), `public/{register_student,register_teacher,insert_staff,update_staff,delete_student,delete_teacher,delete_staff,get_teacher,get_staff,functions}.php`, `public/inscriptionniste/get_staff_detail.php`, `public/student_documents.php` (a mock page, see §1) |
| Tables | `school_documents`, `school_document_files`, `school_document_log`, `school_document_counters`, `person_documents` (collapses three legacy tables) |
| Requires | `database.management`, `storage.local`, `school.directory` |
| Emits | nothing |
| Env vars | none |

**The legacy code is the specification and it cannot be run.** There is no
dump of the production database, and the port was checked against the legacy
by reading it, by the `LegacyClaimsTest` oracle (§11), and by the tests here.
Nothing here has run against the production data or the production engine.

---

## 1. The scaffold's table list was partly wrong

The scaffold named seven tables and four sources. Measured against the tree:

| Scaffold name | What it actually is |
|---|---|
| `school_documents` | a table, created by `db.php` (`document_register_tables`, the `CREATE TABLE` at `public/db.php:532`) |
| `school_document_files` | a table, `db.php` |
| `school_document_log` | a table, `db.php`. It is the **change** history. It is not a read log (§3) |
| `school_document_counters` | a table, `db.php` |
| `student_documents`, `teacher_documents`, `staff_documents` | three tables with **no DDL anywhere** in the legacy tree. Reconstructed from the statements that use them (§2) |
| `documents/` | a folder: the register's PHP |
| `student_documents.php` | **a file, not a table, and not a feature.** It is a static HTML page with three hard-coded sample images and the name "John Doe". It runs no SQL. Nothing is ported from it |

**The scaffold also said the tables had no DDL.** That is true for the three
person tables and false for the four register tables. `db.php` creates them,
and the reconstruction in `2026_11_12_000101`–`000104` is a transcription with
the differences listed in each migration.

---

## 2. Four `*_documents` tables: one fact, or four?

The brief asked whether `school_documents`, `student_documents`,
`teacher_documents` and `staff_documents` are the same fact in four shapes.
**They are not.** Two facts:

- **`school_documents`** is a register of letters: a number (`ENT-2026-0042`),
  a workflow (`recu` → `traite` → `clos`), a bin, and a history. It is not an
  attachment to anyone.
- **`student_documents`, `teacher_documents`, `staff_documents`** are one fact:
  a file attached to a person. Their statements are the same shape in every
  file that touches them (`register_student.php:452`, `register_teacher.php:431`,
  `insert_staff.php:333`, `update_staff.php:391`; reads at `get_teacher.php:42`,
  `functions.php:71`, `get_staff.php:67`, `get_staff_detail.php:43`; deletes at
  `delete_student.php:39`, `delete_teacher.php:16`, `delete_staff.php:41`).

So the three person tables **collapse** to `person_documents` with an
`owner_kind` (`student`, `teacher`, `staff`). The register stays separate,
because folding a child's birth certificate into a register would give it a
reference number, a workflow and a bin it does not need.

The three person tables differ in ways that are **defects, not design**:

- The owner key. A student is inserted as `(int) $pdo->lastInsertId()`
  (`register_student.php:448`) and deleted by a **string**, `$student_uniqid`
  (`delete_student.php:30`). See §5.
- The folder. Pupil files go to `assets/uploads/documents`
  (`register_student.php:273`), staff files to `assets/uploads/document`
  (singular, `insert_staff.php` and `update_staff.php`). Migrating the bytes
  means mapping both.

---

## 3. The access log — and the read the legacy never logged

The scaffold promised "an access log". The legacy's `school_document_log` is a
**change** history. `_doc_lib.php:132-156` (`doc_log()`) writes a line for
created, edited, assigned, status, file, note, trashed, restored. **No legacy
statement records a read.** `documents/api/file.php` serves a scan and writes
nothing; `detail.php` shows the history and writes nothing. So "who read this
letter" was not answerable in the legacy at all, and `LegacyClaimsTest`
asserts that absence.

This port adds one action, `read`, written for every scan served, and for every
person file served. Its `to_value` is the **file id**. Neither a storage key
nor a path nor content reaches the log.

### The decisions about failure

Three different failure behaviours were chosen on purpose, and they differ:

| Write | When the history cannot be written | Reason |
|---|---|---|
| A change (register, edit, status, assign, note, bin, attach) | **the change rolls back** | the history *is* the register's actual value (`action.php:14-15`). A change with no line is a change nobody can account for. The legacy writes after the change and swallows the failure (`_doc_lib.php:151-155`). `CorrectionRepository` in `school.grading` makes the same call for the same reason |
| A read of a scan | **the scan is not opened; the request is refused with 503** | a child's document read with no trace is exactly what the log exists to prevent. Refusing costs a clerk a retry. The read is committed **before** the storage port is asked for a byte (`FileFlowTest::a_read_whose_line_cannot_be_written_does_not_open_the_scan` counts `readStreamCalls`) |
| A person-file read | same as a scan | same reason |

`school.biometrics` swallows its audit write, and the reason there is that a
school whose audit store is down must still take attendance. Nothing here is a
gate on the school's day: a clerk waiting for a letter loses a minute. So the
reason for swallowing does not apply, and the port does not swallow.

---

## 4. Decisions where the port differs from the legacy, deliberately

Each is a test. Reversing one fails that test.

- **Unknown enum values are refused, by field name.** `save.php:84`, `:87`,
  `:90`, `:93` coerce an unknown direction, status, priority or channel to a
  default silently. A letter typed `urgnte` is filed as an ordinary letter.
  Refused with 422 naming the field (`RegisterFlowTest::an_unknown_direction…`).
- **Impossible dates are refused, not stored as NULL** (`save.php:95-97`).
- **A blank date of receipt keeps its value on edit.** `save.php:129` writes
  today over it on every save, so editing a letter a week later moves the day
  it arrived.
- **A letter created or edited straight into a terminal status is closed at
  once.** `save.php:150-170` and `:196-206` write `status` without `closed_at`,
  so such a letter shows overdue for ever. Only the status action
  (`action.php:46-48`) stamps the date in the legacy.
- **A binned letter refuses every action except restore and purge.**
  `action.php:39-111` checks only the row exists and the confidentiality flag,
  so a binned letter could be closed. `Document::requireLive()`.
- **A binned letter's scans are readable by the administrator only.**
  `file.php:27-35` does not look at `record_state`.
- **A batch of files is refused whole, naming the index.** `save.php:241-242`
  keeps the good files and drops the bad one, and the response reports how many
  were kept. A clerk cannot tell which vanished.
- **The history's note text and bin reason are blanked for a non-administrator
  on a confidential letter.** `detail.php:39-41` says the history "is never
  redacted". That is right for who acted and when, and wrong for the text of a
  note a clerk could not read on the letter itself. The fact and the author stay
  visible (`PresenterTest`).
- **Purge keeps the history.** `action.php:178-179` deletes the document's log
  lines with the document. Here the row, its scans and its bytes are removed,
  and the log stays, ending with a `purged` line. Reason: the log is the only
  record of who read a child's file (§3). **Open question for the user (§10):**
  the kept log also keeps note texts and bin reasons of a purged letter.
- **Files are written inside the transaction and removed if it fails.**
  `save.php:241` writes the bytes outside any rollback, so a failed commit leaves
  orphan bytes. `DocumentService::register` removes what it wrote before
  rethrowing.
- **Purge removes the bytes after the commit.** `action.php:166-174` unlinks the
  scans **before** the `DELETE`, so a failed delete leaves a row whose scan is
  gone.
- **Person-file removal and the cascade are administrator-only, and the cascade
  removes the bytes.** `delete_teacher.php:16` removes the row and leaves the
  file; `delete_student.php` removes rows it may not own (§5). The legacy has no
  rule for any of this. A clerk may attach a person file, and an unknown person
  is refused at attach time when the roll says so.
- **An unknown role is refused, never promoted.** `grading`'s `Provider` maps an
  unrecognised role to `admin`. Here `Provider::authorFrom()` refuses it with 403.
- **The counter is three portable statements, not `ON DUPLICATE KEY UPDATE`.**
  See §6.
- **Downloads carry a Content-Security-Policy sandbox for PDF and an RFC 6266
  `Content-Disposition`.** `file.php:56`, `:60-65` serve an inline PDF from this
  origin with no CSP and a name that is stripped of CR, LF and quotes only.
  `StreamedFile`, `Disposition`.
- **Ranges are served when the bound storage can serve them.** The legacy has
  no ranges. `RangeReadableStorage` is checked with `instanceof`, and a plain
  `StoragePort` answers the whole object (`partial = false`).
- **The listing order is portable.** `list.php:93` uses `FIELD(...)`, which is
  MySQL-only. The `CASE` form gives the same order everywhere.
- **Unbound staff and owner ports answer "nobody can say", and are counted.**
  See §7.

---

## 5. The student identifier defect

`register_student.php:448` writes `(int) $pdo->lastInsertId()` into
`student_documents.student_id`. `delete_student.php:30` and `:39` select and
delete by `$student_uniqid`, a string such as `65a1f0c2e4b19.12345678`.

Which one the port believes depends on a column type **that has no DDL**:

- If `student_id` is `INT`, MySQL compares `'65a1f0c2e4b19.12345678'` as the
  number `65`. The `DELETE` then removes **student number 65's documents** and
  unlinks their files. That is another child's file, destroyed when a different
  child is deleted.
- If `student_id` is `VARCHAR`, the delete matches nothing. The rows and the
  bytes of a deleted pupil remain.

Both are real possibilities and this port cannot tell which applies. The port's
own `person_documents.owner_id` is a `VARCHAR(64)` in every case. **Check the
production column type before migrating these rows** (§10). The assertions that
pin the mismatch are in `LegacyClaimsTest::a_student_is_inserted_as_an_integer…`.

---

## 6. The numbering counter

`_doc_lib.php:94-97` says the counter row is "locked with FOR UPDATE before it
is read". There is no `FOR UPDATE` in the function. It runs:

```sql
INSERT … ON DUPLICATE KEY UPDATE last_no = LAST_INSERT_ID(last_no + 1)
```

On InnoDB that takes an exclusive row lock held until commit, so two
registrations in one school cannot read the same number. **The legacy is sound
on its own engine; the comment describes the wrong mechanism.**
`LegacyClaimsTest::the_counter_comment_claims_a_lock_the_function_does_not_take`
pins both halves.

The port cannot write `ON DUPLICATE KEY` (the portable-upsert rule), and
`DatabasePort::upsert()` cannot express `last_no + 1`. So `CounterRepository`
does three statements inside the caller's transaction: insert zero if absent
(`upsert` insert-only), `UPDATE … SET last_no = last_no + 1`, read back. The
row stays locked until commit.

**The guard is not the counter. It is `UNIQUE(reference)`.** If the counter
ever gave out a number twice, the second `INSERT` is refused by the engine and
the registration rolls back. `NumberingFlowTest` proves it by planting the
number the counter is about to issue
(`a_number_the_counter_hands_out_twice_is_refused_by_the_index_and_rolls_everything_back`),
and by calling the database directly
(`the_unique_index_refuses_a_duplicate_even_when_the_allocator_is_bypassed`).

A second connection cannot read a number while the first holds its
transaction: `a_second_connection_cannot_read_a_number_while_the_first_holds_its_transaction`
races two PDO handles on one SQLite file. **On MySQL that second allocation
would block rather than refuse. The test asserts refusal, which is the SQLite
behaviour; the MySQL behaviour is not run.**

---

## 7. Ports this module does not own

Three ports, none imported from another module. Each has a narrow interface in
`Application/Contracts/` and a default bound only when nothing else is bound
(`$container->has()`), so a project's adapter survives.

| Port | Answers | Unbound default | Why |
|---|---|---|---|
| `StaffRecognition` | `isActive(id): ?bool`, `nameOf(id): ?string` | `UnverifiedStaff`: `null` to both | An assignment is accepted with **no name**, counted as `affectation_non_verifiable`. A 503 would stop the whole register to protect a data-quality check. Refusing every assignment is the same mistake smaller |
| `OwnerRecognition` | `isOnRoll(kind, id): ?bool` | `UnverifiedOwners`: `null` | The legacy does not check the owner at all. A file is accepted and counted as `dossier_non_verifiable` |
| `StoredObjectInventory` | `keys(): iterable<string>` | **not bound** | `StoragePort` has no listing. Unbound, the report says `inventaire_non_fourni` instead of a clean store nobody listed |

Three answers, and the third is not failure: `true` (a fact), `false` (refused,
as the legacy refuses an inactive assignee at `action.php:74`), and `null`
("nobody can say"). `null` is the honest answer when nothing is wired, and it
is never presented as `true`.

**The adapters** for when `school.directory` and `school.people` exist:

```php
// In the project's bootstrap, or the directory plugin's Provider.
$container->bind(
    \Plugins\SchoolDocuments\Application\Contracts\StaffRecognition::class,
    fn ($c) => new class ($c->make(\Plugins\SchoolDirectory\API\Contracts\StaffDirectoryContract::class))
        implements \Plugins\SchoolDocuments\Application\Contracts\StaffRecognition {
        public function __construct(private $directory) {}

        public function isActive(string $staffId): ?bool
        {
            $member = $this->directory->memberOf($staffId);

            return $member === null ? false : $member->isActive();
        }

        public function nameOf(string $staffId): ?string
        {
            return $this->directory->memberOf($staffId)?->displayName();
        }
    },
);

$container->bind(
    \Plugins\SchoolDocuments\Application\Contracts\OwnerRecognition::class,
    fn ($c) => new class ($c->make(\Plugins\SchoolPeople\API\Contracts\PeopleContract::class))
        implements \Plugins\SchoolDocuments\Application\Contracts\OwnerRecognition {
        public function __construct(private $people) {}

        public function isOnRoll(\Plugins\SchoolDocuments\Domain\People\OwnerKind $kind, string $ownerId): ?bool
        {
            return $this->people->exists($kind->value, $ownerId);
        }
    },
);
```

The class names `StaffDirectoryContract`, `PeopleContract`, `memberOf`,
`isActive`, `displayName` and `exists` are **placeholders**. Neither plugin's
contract was read, and they must be checked against those plugins' own
`API/Contracts/` before this compiles. `CLAUDE.md` forbids writing a plugin's
API from memory.

The inventory, for a storage that can list:

```php
$container->bind(
    \Plugins\SchoolDocuments\Application\Contracts\StoredObjectInventory::class,
    fn ($c) => new class ($c->make(\AlfacodeTeam\PhpServicePlatform\Kernel\Ports\StoragePort::class))
        implements \Plugins\SchoolDocuments\Application\Contracts\StoredObjectInventory {
        public function __construct(private $storage) {}

        public function keys(): iterable
        {
            // The adapter's own listing. A StoragePort has none, so this is adapter-specific.
            yield from $this->storage->listKeys('documents');
            yield from $this->storage->listKeys('personnes');
        }
    },
);
```

`listKeys()` is not on the kernel port. It must be a method of the project's
adapter, which is why the sample is a sketch.

---

## 8. What this port cannot fix from here

- **Orphaned bytes are only partly visible.** A byte that no row points at can
  only be found through the inventory in §7. Without it, the report counts the
  reverse case (a row whose bytes are gone) and says nothing about the bytes.
- **Scans are not sanitised.** `FileSanitizerPort` takes the whole file as a
  string, so it cannot run on a streamed 12 MB scan without loading it. The
  kernel's own docs say a consumer serving files to other users should treat an
  unbound sanitiser as a deployment error. This port does not bind one and
  serves PDF in a sandbox. **PDF JavaScript and office macros are the residual
  risk.** The office types (`doc`, `docx`, `xls`, `xlsx`) are kept because the
  legacy accepted them, and they are served as attachments, never inline.
- **Storage keys are random, but the storage adapter decides the layout.** The
  port asks for `documents/<16 hex>.<ext>` and `personnes/<kind>/<16 hex>.<ext>`.
  A project whose adapter serves a folder directly re-creates the legacy
  exposure in §9.
- **The `school.directory` answer for an assignee who left is not checked at
  the moment of reading.** Only at assignment, and in the report.
- **Uploads come from the Symfony request bag.** `Request::file()` returns one
  file; there is no kernel accessor for `files[]`. `Infrastructure/Http/UploadStreams.php`
  reads `$request->files->all()` directly. Remove that line when the kernel has
  the accessor.
- **The count of `affectation_non_verifiable` cannot say which assignment.** It
  counts documents, not people.
- **A reference with no counter row is not reported.** The report checks that a
  counter does not lag the references it has issued. A reference whose counter
  row is missing entirely is not flagged.
- **Person documents are readable by any identified staff member.** There is no
  permission model in this plugin. The legacy had none either. A school that
  wants a teacher to see only their own pupils' files needs a rule that does not
  exist yet.
- **The register list makes one count query per row** (`listDocuments`), bounded
  at 500 rows. A grouped query would be one statement.

---

## 9. What the legacy does that this does not reproduce

- **Scans served by the web server.** `register_student.php:273` writes pupil
  documents under `assets/uploads/documents`, served directly. The legacy's own
  register comment says so (`documents/api/save.php:22-24`). A child's birth
  certificate is one guessable URL away. The port stores nothing under the web
  root.
- **Upload type decided by the name's extension only.** `register_student.php:87-101`
  (`uploadFile()`), `insert_staff.php:60`. The register checks the bytes
  (`save.php:62`). The person path here checks the bytes too.
- **The literal `ADMIN` as an author id** (`_guard.php:60`). The port records the
  real person.
- **Session reads.** `_guard.php:18-24`. The port reads only the kernel `Identity`.
- **The reception desk's special path** (`_guard.php:39-50`). A reception login is
  mapped to the `staff` kind. Its own name on its own letters is not reproduced.
- **Reference data lists** (`doc_types`, `doc_departments`, `doc_channels`,
  `list.php:126-130`). They are UI pickers. Channels are in the Domain; types are
  free text here, as the legacy stores them; the department list is not ported.
- **The assignee picker** (`list.php:107-118`). That list is `school.directory`'s
  to serve.
- **`DDL on first request`.** `_doc_lib.php:193-221` creates the tables at runtime
  if missing, silently. Here they are migrations.
- **`reply_ref`** (`public/db.php:556`). Declared; never read or written by any
  statement. `LegacyClaimsTest::reply_ref_is_declared_and_never_read_or_written`.
- **`FULLTEXT ft_doc_search`** (`public/db.php:574`). MySQL-only. The legacy's
  search deliberately uses `LIKE`, so nothing reads the index.
- **`school_id`** on every row. One school per database.

---

## 10. Open questions and what the user has to decide

1. **The purge keeps the history.** The legacy deleted it with the document. The
   port keeps the lines, including note texts and bin reasons. A retention rule
   must say how long, and whether note texts are erased when a letter is purged.
2. **Which column type `student_id` really is** (§5). Check production before the
   person rows are migrated, and decide whether the orphaned or cross-deleted
   files need a manual review.
3. **Do clerks read person files?** The port says any identified staff member.
   That is a decision for the school, not the code.
4. **Does a read of a scan need the log, or only a change?** The port logs
   reads and refuses the read if the log cannot be written (§3). If the school
   does not want that, the change is one branch in `DocumentService::serve()`.

---

## 11. The citations

Every `file:line` in a docblock is resolved by `LegacyClaimsTest`. Each one
names its file **with its directory**. A bare `save.php:14` is ambiguous,
because several `save.php` files exist, and `LegacyDocuments::locate()` returns
null for an ambiguous name rather than choose. Writing this suite found and
corrected these errors:

- `action.php:14` for the cache remark is line 15 (`action.php:14-15` now).
- The FULLTEXT index is `public/db.php:574`, not 568.
- `save.php:26-27` cited for a 401 is a blank line; the message is in
  `documents/api/_guard.php:29`.
- The create and edit lines in `Document`'s docblock were `:150-170` and
  `:196-206`; the `INSERT` and `UPDATE` are at `save.php:151` and `:197`.
- `file.php`'s query selects `record_state` and never filters on it. An early
  assertion said the query did not mention it.
- A teacher's profile picture **is** unlinked by `delete_teacher.php`. The claim
  is that the teacher's documents are not.
- The staff folder is written as `'/assets/uploads/document'` with a leading
  slash inside `__DIR__ . '/…'`.

The sweep `every_citation_in_the_plugin_resolves_to_a_legacy_line_with_content`
reads every citation in the plugin's own files and fails on a blank line, a
line past the end, or an ambiguous name.

---

## 12. Falsifiability pass

61 mutations, one at a time, each reverting or weakening a decision in the
code. The runner restores the original bytes after each run and checksums every
source file before and after.

| Outcome | Count | Notes |
|---|---|---|
| caught | 58 | 55 in the first pass; 2 more on re-run after a no-match (their targets were not unique); 1 more after the author test was tightened to assert the message |
| survivor, equivalent | 1 | `ByteRange`: `$start >= $size` is redundant with `$start > $end`, since `$end` is clamped to `$size - 1`. The clause is kept as documentation |
| survivor, expected, declared | 2 | `FOR UPDATE` in `findForUpdate()` is emitted on MySQL only, and SQLite returns `''`. No test runs MySQL, so it is not exercised. Listing `ORDER BY id` on `person_documents` is redundant on SQLite, where rowid order matches insertion order |

The first pass produced 61 outcomes: 55 caught, 2 no-match, 4 survivors. Of the
4 survivors, one was a real hole in a test (fixed, now caught), one is equivalent,
and two are declared above. The no-match outcomes were re-run with unique targets
and both were caught.

The gap analysis before the pass added tests for: a change whose history cannot
be written must not commit; the default register listing excludes binned
letters; edit, assignment, note and attachment are each refused on a binned
letter; the sandbox and `Content-Disposition` headers; the identifier prefix;
the administrator reads note text in the history.

---

## 13. Verification

```
/opt/homebrew/bin/php /Users/user/Documents/HKMCODE/PHP/vendor/bin/phpunit
  # 306 tests, 1688 assertions
  # unit        101 tests, 182 assertions — the Domain and the pure Application code
  # integration 205 tests, 1506 assertions — real migrated SQLite, the real Provider
```

| | |
|---|---|
| Source | Domain, Application, Infrastructure, API, Provider |
| Migrations | 5, per-school, in `database/tenant-template` only |
| Tables | 5 |
| Routes | 17 |
| Contract methods | 18 |
| Integration events | 0 |
| Env vars | 0 |
| Data-quality checks | 19 kinds (8 in SQL, 2 counters, 9 through ports) |
| Legacy citations | every one in the plugin resolved by `LegacyClaimsTest` |

---

## 14. What has NOT been verified

Stated plainly, because "type-checks clean" and "the suite is green" are not
evidence that the code works in production:

- **Not run on MySQL or PostgreSQL.** Every test runs on SQLite. The `FOR UPDATE`
  clause, the `upsert` on MySQL, `LIKE` collation, and the `CASE` ordering on a
  real engine are unexercised. The `DATETIME` precision on MySQL is not checked.
- **Not run through HTTP.** The controllers and `StreamedFile` were exercised at
  the `Response` object level. No real multipart upload reached the port, no
  PHP-FPM or OpenSwoole process ran, and the route parameter passing was checked
  by reflection, not by the kernel's `ExecuteStage`.
- **Not run against a real `StoragePort`.** `MemoryStorage` and
  `RangeMemoryStorage` are fakes. The range path has been exercised only against
  the fake that claims it. The behaviour of a real S3 or local adapter on
  `storeStream`, `readStream` and `delete` is assumed from the interface.
- **`finfo` was exercised on a PDF, a PNG, an SVG and a plain text sample.**
  Other types on the allow-list (`doc`, `docx`, `xls`, `xlsx`, `tiff`, `webp`,
  `gif`) have not been detected from real files.
- **The legacy was not run.** Every legacy claim is a claim about source text.
  A change in the production database schema, an installed trigger, or a
  `sql_mode` that changes the statements would not be caught.
- **The data-quality report has never run on a real database.**
- **The person-document migration from production has not been designed.** The
  owner-key mapping in §5 is unresolved.

---

## 15. Security findings

- **Child documents are served directly by the web server** (`register_student.php:273`,
  `delete_student.php:35`). A pupil's birth certificate or medical certificate is
  reachable by anyone who has or guesses its path. Random-ish names do not stop
  it. **This is the most serious finding.** Once the port is deployed, the legacy
  folder must be denied at the web server (not done here: outside the plugin).
- **A binned letter's scans stay readable** (`file.php:27-35`). Fixed here.
- **A non-administrator reads a confidential letter's note text through the
  history** (`detail.php:39-41`). Fixed here.
- **`delete_student.php` may delete another child's documents** if the column is
  `INT`. See §5. Needs a production check; no code change alone fixes it.
- **Purge unlinks before it commits** (`action.php:166-174`). Fixed here.
- **Inline PDF from this origin, with no content security policy** (`file.php:56`).
  Fixed here (sandbox).
- **Upload type trusted by the extension for pupil and staff files**
  (`register_student.php:87-101`). The register checks the bytes; the person path
  here checks the bytes.
- **No credential was read or needed.** This plugin reads no `config.php`, no
  environment variable, and no database password. The legacy `public/config.php`
  is not opened by the port, and nothing here indicates a secret to rotate.
