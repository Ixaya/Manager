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
