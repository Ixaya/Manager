# Sample endpoints — validation record

## How it was verified

Throwaway probes on the Docker stack, through real API keys (users created
through the admin endpoints), on the final tree, PHP 8.5.13:

- `pdo/*` against PostgreSQL 18.7, MariaDB 12.3.3 and MySQL 8.4.13:
  identical results on all three for the role matrix (13 cases on create
  and on update), password change and lockout, the identity-column and
  whole-form checks, details and delete, registration with named fields, and
  the library guards.
- Library guards: `add_to_group()` refuses an unknown id and `0`, skips a
  repeat, and stores nothing in each case. `register()` drops the reserved
  columns; the returned id is the new row, grouped, activated, and logs in.
  A raw insert past the model is refused by the unique key and the foreign
  keys on each engine.
- Migrations: recorded in `07-database-drivers` (foreign-key migrations).
- Sample PHPUnit suite on the three engines: 188 tests, 0 failures; the
  skips are engine-gated by the tests themselves.
- PHPStan level 5 and php-cs-fixer clean.

A fix is accepted when the probe that found it now passes on every tier-1
engine and the suite stays green. The engines disagreed once: an id returned
by `register()` is a string on `pdo/mysql` and an int on `pdo/pgsql`, which
this work leaves as is.

## Not covered

- Native drivers (`postgre`, `mysqli`), SQL Server, SQLite (not supported)
  and PHP 8.3.
- S3 storage for the profile image removal in `delete_post()`.
- The two 500 branches (`count_by_user()` null, `delete_user()` false).
- A live `register_post()` past its default 403 (verified through a copy),
  and `identity` set to `email`.
- `db_debug` off on these controllers: a failed group query answers 400
  where 500 would be accurate.
- The migration matrix re-executed on the final tree (its code is identical
  to the tree that ran it).
