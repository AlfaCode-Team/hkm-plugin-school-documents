# hkm-plugin-school-documents

> Solves **`school.documents`** · namespace **`Plugins\SchoolDocuments\`** · on-demand GDA module
> Family: Elimu / school domain

School letters with numbered references, a workflow and a bin; and files on record for pupils, teachers and staff. Every read of a scan is logged.

## Status

Ported and tested, **not deployed**. 306 tests, 1 688 assertions. `docs/PORT.md`
is the account: what was ported, what was not, what the port cannot fix, and the
decisions that look wrong and are not.

## What it does

**The register** (`school_documents`): a letter, bill or circular, with a
reference (`ENT-2026-0042`, `SOR-…`, `INT-…`) allocated by the server, a
workflow (`recu` → `en_cours` → `assigne` → `traite` → `archive` / `clos`), an
assignee, a due date, a confidential flag, a bin with a mandatory reason, and a
history that records every change.

**Scans** (`school_document_files`): up to ten files per request, twelve
megabytes each, types checked from the bytes. Stored through `StoragePort`
under generated keys.

**Person documents** (`person_documents`): files on record for a pupil, a
teacher or a member of staff. Collapsed from three legacy tables.

**The access log** (`school_document_log`): every change, and every read of a
scan. A read is logged before the bytes leave, and is refused if the log cannot
be written.

## Where it comes from

| | |
|---|---|
| Legacy source | `public/documents/` in the ElimuSystem tree, `public/db.php` (`document_register_tables`), and the person-file writers in `public/*.php` |
| Legacy tables | the four register tables (DDL in `db.php`), and the three person tables (no DDL) |

The legacy cannot be run: the database was built by hand and there is no dump.
Every behaviour here is read from source, and `LegacyClaimsTest` checks the
citations against the legacy tree.

## Requires

- `database.management` — a `DatabasePort`
- `storage.local` — a `StoragePort`
- `school.directory` — asked, through a port, whether an assignee is active

Declared as module **domains**, never as port or contract class names. An
unknown domain fails the boot.

Optional, bound by the project, with a safe default when absent:

- `StaffRecognition` — answers for `school.directory`. Unbound: assignments are accepted without a name and counted.
- `OwnerRecognition` — answers for `school.people`. Unbound: person files are accepted and counted.
- `StoredObjectInventory` — lists the storage's keys, so orphaned bytes can be counted. Unbound: the report says so.
- `ClockPort` — the day and time every behaviour uses. Unbound: the system clock.

## Using it

```jsonc
// the consumer's module.json / proj.json
{ "requires": ["school.documents"] }
```

```php
use Plugins\SchoolDocuments\API\Contracts\SchoolDocumentsContract;

$docs = $container->make(SchoolDocumentsContract::class);

$view = $docs->register(RegisterDocumentCommand::fromArray([
    'subject' => 'Convocation des parents',
    'direction' => 'outgoing',
    'priority' => 'urgente',
    'due_date' => '2026-11-20',
]));
```

The contract takes no author argument. The author is the signed-in person,
bound once per request by the Provider.

## Routes

Prefix `/api/documents`, all behind the `auth` filter.

| Method | Path | Does |
|---|---|---|
| GET | `/` | the register's first page and its figures |
| POST | `/` | register a letter (multipart, with optional `files[]`) |
| GET | `/{id}` | one letter, its files and its history |
| PUT | `/{id}` | edit |
| DELETE | `/{id}` | purge a binned letter (administrator) |
| POST | `/{id}/status` · `/assign` · `/notes` · `/trash` · `/restore` | the workflow actions |
| POST | `/{id}/files` | attach files |
| GET | `/files/{fileId}` | read a scan (`?dl=1` to download) |
| GET | `/persons/{ownerKind}/{ownerId}/files` | list a person's files |
| POST | `/persons/{ownerKind}/{ownerId}/files` | attach to a person |
| GET | `/person-files/{fileId}` | read a person's file |
| DELETE | `/person-files/{fileId}` | remove a person's file (administrator) |
| GET | `/data-quality` | counts of wrong or unverifiable data |

`ownerKind` is `student`, `teacher` or `staff`, enforced by the route.

## Tables

| Table | Holds |
|---|---|
| `school_documents` | the register |
| `school_document_files` | scans of a register letter |
| `school_document_log` | the history and the access log |
| `school_document_counters` | the numbering counters, per year and direction |
| `person_documents` | files on record for pupils, teachers and staff |

There is no `school_id` column anywhere. One school per database.

## Installing

```bash
hkm plugins enable SchoolDocuments <project>
```

Then run the migrations: `database/tenant-template/` in each school's database.
`database/migrations/` is empty for this plugin; a test pins that split.

## Tests

```bash
/opt/homebrew/bin/php /Users/user/Documents/HKMCODE/PHP/vendor/bin/phpunit
```

| Suite | Tests | Assertions | What |
|---|---|---|---|
| unit | 101 | 182 | the Domain and the pure Application code, no database |
| integration | 205 | 1 506 | a real migrated SQLite database, the real Provider |

The integration suite runs on SQLite. It does not exercise MySQL row locks.
The legacy-claims suite skips when the ElimuSystem tree is absent.
