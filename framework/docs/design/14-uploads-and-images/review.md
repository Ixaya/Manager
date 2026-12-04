# Uploads and images — validation record

## How it was verified

Throwaway probes on the Docker stack, PHP 8.4.27, through real API keys, on
the final tree:

- Attachments: `pdo/*` against PostgreSQL 18.6, MariaDB 12.3.3 and MySQL
  8.4.11, strict and empty `sql_mode`, `db_debug` off and on: identical.
- Real S3 (`aws/aws-sdk-php` 3.403.2): 55 pass, 5 dry-only skips, nothing
  left in the bucket; dry run 60 of 60. The S3 read paths of
  `display_image()` and `get_file_base64()` ran against a real bucket.
- Local images through the sample's REST endpoints: 33 cases, the ceiling's
  worst case, EXIF orientation 1–8 all upright, two uploads in one request.
- The scaffold image build: WebP and `exif` add 871,575 bytes.
- PHPStan level 5 and php-cs-fixer clean.

## Not covered

- Native drivers (`postgre`, `mysqli`); SQLite and SQL Server.
- The S3 thumbnail resize against CI's real `Image_lib`.
- A stack without a WebP encoder; a real legacy `.doc`/`.xls`; a file
  detected as `image/svg`; `show_flashdata` mode.
- Consuming-project overrides of the `upload_image()` signatures and readers
  of `attachment_id` `false`.

## Attachment storage (2026-11)

Probes through real API keys on the `local` stack, then the final tree:

- Migration `Manager_attachment_v3` and the generalized duplicate check on
  `pdo/*`: PostgreSQL 18.7, MySQL 8.4.13 and MariaDB 12.3.3 — forward,
  indexes, a refused run with the group count and ids, dedupe, downgrade
  and the key refusing a stale concurrent insert (`23505`, `1062`, `1062`):
  identical across the three.
- Failure paths (a failed re-upload keeps the earlier row and file; a
  forced stage failure; a throwing error handler; a long name) on the
  stack, with and without `db_debug`.
- S3: the dry harness 49 of 49 and the shared upload harness 66 of 66; a
  real bucket on PHP 8.5.13, 50 cases, 48 of 49 identical to the dry run
  (the one difference is the SDK's own wording for a missing key) plus the
  raw copy and delete case; nothing left behind.
- php-cs-fixer 0 of 493 files, PHPStan level 5 clean.

Not covered:

- The query plan of the lookup on the key's prefix, and the PostgreSQL
  lock held while the unique index builds on a large table.
- A name enumeration beyond ASCII and three characters under a
  case-insensitive collation; accent variants are documented, not handled.

## Reading and serving (2026-12)

Probes through real API keys on the `local` stack, PostgreSQL 18.7 `pdo/pgsql`,
one tree for the whole batch (content hash recomputed before,
between and after the runs):

- Read rule: `index.php`, `/index.php`, `index.php?x=1`, `index.PHP`,
  `.htaccess`, `media/.gitignore`, the three `..` forms and two directories
  answer `null` / 404 in every read method with no PHP warning; `media/…` and
  `private/…` files read. One `error` line per refusal.
- Serving: 40 cases (zip, pdf, png default against `inline`; page types always
  `octet-stream`; empty file with length 0; unreadable file 404); download
  names with `"`, `%`, CR/LF and non-ASCII; through nginx `Content-Length`
  exact, chunked with `Content-Encoding: gzip` when the client asks for gzip.
- `Attachment_lib`: reflection lists 0 private and 5 `final`; a subclass reaches
  `fit_title()`; a failing private store (unwritable directory) returns `null`
  with `$error` set.
- `add_to_group_by_name()` on PostgreSQL, MariaDB 12.3.3 and MySQL 8.4.13
  (`pdo/mysql`): identical answers (1; 0 for an unknown or newline-bearing name,
  logged JSON-encoded; 0 for no user). The name match is case-sensitive on all
  three.
- The scaffold's registration action answers 403 with the fixed body and adds no
  row, with and without `extras`.
- Gates: php-cs-fixer 0 of 494, PHPStan level 5 clean, sample suite 184 tests
  with the 2 MySQL-only skips.

Not covered: every S3 branch of the five read methods (no SDK in the sample);
the native `postgre`/`mysqli` drivers; MariaDB and MySQL for anything except
`add_to_group_by_name()`; SQLite and SQL Server; a `mgr_file_path()` override
that maps a new root; a subclass overriding `fit_title()` through a real upload;
`nosniff` and client behavior behind a web server other than the sample's;
consuming-project call sites of the changed methods (unknown count).
