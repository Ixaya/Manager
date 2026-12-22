---
title: "Schema changes and migrations"
description: "Typed columns that translate across engines, versioned per module, and a dry run before anything runs: how a table is created, altered and rolled back."
lang: en
nav_label: "Migrations"
order: 3
group: guides
minutes: 20
---

# Schema changes and migrations

A migration declares columns with semantic types and the framework translates them for each engine, so one file
creates the same table on PostgreSQL, MySQL, MariaDB, SQL Server and SQLite.

## When to use this

Use it for every schema change: a new table, a column, an index, a foreign key, a type change. Which means a new
table always starts here, and never in a database client — a change made by hand is a change no other environment
receives.

Nothing else belongs in a migration. Data belongs in a seed, and a query belongs in a model: the migration runs
against the connection being migrated, and that connection is not the one your models hold.

## Steps

### Create the file with the machinery, not by hand

```bash
bin/cli_run.sh manager/tools/migration_file Billing_invoice billing default
```

It prints a `cat > … <<'MGR_EOF'` command to paste into your own shell — a container cannot persist a write into
the project tree — with the file path, the class name and the version derived for you. A first migration on a
table arrives pre-filled with the id and the two timestamps; a later one arrives empty, deliberately, because a
fabricated sample would silently succeed against an existing table.

What it produces follows two rules worth knowing:

```
application/modules/{module}/migrations/{connection}/{YmdHis}_{Name}.php
```

The name is module-qualified — a `billing` module's `invoice` table is `Billing_invoice` — so two modules never
claim the same class name, and the version is the timestamp, so ordering is the file name. The class is
`Migration_{Name}` with only the first word capitalised.

A hidden directory, `application/database/migrations/`, holds app-level migrations from older projects. It is
frozen history: do not add to it and never renumber it.

### Declare columns with `field()`

```php
<?php

class Migration_Billing_invoice extends MGR_Migration_builder
{
    public function up()
    {
        $this->dbforge->add_field([
            ...$this->field_id('id'),
            ...$this->field(name: 'folio', type: MgrFieldType::VarChar, constraint: 32, unique: true),
            ...$this->field(name: 'total', type: MgrFieldType::Decimal, precision: 12, scale: 2, default: 0),
            ...$this->field(name: 'enabled', type: MgrFieldType::SmallInt, unsigned: true, default: 1),
            ...$this->field(name: 'deleted', type: MgrFieldType::SmallInt, unsigned: true, default: 0),
            ...$this->field(name: 'create_date', type: MgrFieldType::Timestamp, nullable: true),
            ...$this->field(name: 'last_update', type: MgrFieldType::Timestamp, nullable: true),
        ]);

        $this->dbforge->add_key('id', true);
        $this->dbforge->create_table('invoice');

        // last_update moves on every UPDATE; create_date only defaults on INSERT
        $this->modify_field_timestamp(table: 'invoice', column: 'last_update');
        $this->modify_field_timestamp(table: 'invoice', column: 'create_date', on_update: false);
    }

    public function down()
    {
        $this->modify_field_timestamp(table: 'invoice', column: 'last_update', on_update: false, default: false);
        $this->dbforge->drop_table('invoice');
    }
}
```

`field()` returns a one-entry array, which is why the specs are spread into the array the forge takes. The type
comes from `MgrFieldType`: `TinyInt SmallInt Int BigInt Decimal Float Double Char VarChar Text MediumText
LongText Blob MediumBlob LongBlob Bool Date Time DateTime Timestamp Year Json Uuid Enum`. Pick the meaning and let
the builder map it — `Json` becomes JSONB on PostgreSQL, `Uuid` the native type, `Timestamp` the SQL Server type
whose own `TIMESTAMP` keyword is a row version counter rather than a date.

An invalid combination throws while the migration is being built, before any DDL is sent.

Two rules that save a rewrite of an applied migration:

- **`Bool` is for boolean semantics, and `0`/`1` flags are `SmallInt`.** PostgreSQL `BOOLEAN` does not cast an
  integer on insert, and that includes the `enabled` + `deleted` pair a soft-deleting model needs.
- **`Enum` is enforced on MySQL only.** Every other engine gets a plain string column that accepts anything, so
  the constraint you think you have does not exist there. Use `VarChar` and validate in application code unless
  the table is MySQL by design.

`down()` reverses `up()`. When `up()` created an auto-updating timestamp, `down()` clears it **before** dropping
the table: on PostgreSQL that helper installs a trigger function, and `DROP TABLE` removes the trigger but leaves
the function behind.

### Alter an existing column instead of replacing it

```php
$this->dbforge->add_column('invoice', [
    ...$this->field(name: 'paid_at', type: MgrFieldType::Timestamp, nullable: true),
]);
$this->dbforge->modify_column('invoice', [
    ...$this->field(name: 'folio', type: MgrFieldType::VarChar, constraint: 64, unique: true),
    ...$this->field(name: 'due_date', type: MgrFieldType::Timestamp, nullable: true, new_name: 'payment_due_date'),
]);
$this->dbforge->drop_column('invoice', 'legacy_note');

$this->add_index(table: 'invoice', columns: ['client_id', 'status']);
$this->drop_index(table: 'invoice', columns: ['folio'], unique: true);
```

Dropping and re-adding a column also "changes" its type — on an empty table it even works. It destroys the data
on a populated one and hides the intent, so `modify_column()` is the only way to change a type, a length or a
default. A rename is `new_name` on the same call.

Restating a column re-declares its nullability: omitting `nullable:` means `NOT NULL`. Tightening a nullable
column fails while any row still holds `NULL`, and a `default` in the same call does not backfill it — update
those rows first, then `assert_no_nulls(table:, columns:)` before the change.

The index helpers derive one name per platform, which is why they exist instead of raw `add_key()` strings:
PostgreSQL gets `{table}_{columns}_idx` and `{table}_{columns}_key`, SQL Server `{table}_{columns}` and
`{table}_{columns}_key`, MySQL and MariaDB `{columns}` for both. `drop_index()` needs the `unique` flag the
index was created with, or it looks for the plain name and returns `false`.

Before adding a unique on a populated table, call `assert_no_duplicates(table:, column:, case_insensitive:)`.
It throws with the ids of the duplicate groups — never their values — which is the difference between a clear
failure and the engine's own message after a half-applied change.

### Foreign keys and composite primary keys

```php
$this->add_foreign_key(
    table: 'invoice_line', column: 'invoice_id',
    ref_table: 'invoice', ref_column: 'id',
    on_delete: 'CASCADE',
);
$this->add_primary_key(table: 'user_client', columns: ['user_id', 'client_identifier']);
```

These run after both tables exist; there is no create-time form. On a populated table, `assert_no_orphans(table:,
column:, ref_table:)` first: it names the rows whose value points nowhere, instead of letting the engine reject
the key. The helpers throw on SQLite, which needs a recreate-table dance this builder does not implement.

A composite key goes **alongside** the `id` column, never instead of it: models address a row by one scalar id.
The order of calls for that move, and for restoring an auto-increment column, matters — MySQL rejects the wrong
one outright.

### Run the dry run, then the migration

```bash
bin/cli_run.sh manager/tools/plan
bin/cli_run.sh manager/tools/migrate
bin/cli_run.sh manager/tools/version_list
```

| Command | What it does |
|---|---|
| `manager/tools/plan` | current, latest and pending version per target — writes nothing |
| `manager/tools/migrate` | everything forward, on every connection configured for migrations |
| `manager/tools/migrate latest {module_key}` | one target forward to its own latest; never runs `down()` |
| `manager/tools/migrate {version} {module_key} [1]` | one target to an exact version; a downgrade runs `down()` and is refused unless the third argument is `1` |
| `manager/tools/version_list` | the recorded versions per target |
| `manager/tools/version_set {version} {app\|module:key} {conn}` | records a version **without running it**, for adopting a database that already has the schema |

Inside the Docker stack the same commands go through the project's wrapper:

```bash
./docker_manage.sh -e <instance> exec php bash /var/www/html/bin/cli_run.sh manager/tools/plan
```

Targets are discovered, not listed: the app directory plus every module with a `migrations/{connection}/`
directory, package modules included. `plan` labels each one with the key to pass. Per connection the order is the
package's own migrations, then the app directory, then the other modules by key — so a project migration may alter
a package table on a fresh install, but may not assume another project module ran first.

### Bracket the steps that must all land

PostgreSQL rolls DDL back inside a transaction; MySQL and MariaDB commit each statement implicitly. A migration
whose steps are only meaningful together uses the builder's pair, which is a transaction on PostgreSQL and a
no-op elsewhere:

```php
$this->start_ddl_transaction();
// modify_column / add_index steps
$this->end_ddl_transaction();
```

Call the pair in `down()` too. On the engines that cannot roll back, make every step idempotent and re-run
`migrate` after fixing the cause: the recorded version only advances once `up()` returns.

### Never edit a migration that has run

Version tracking is keyed by timestamp alone, so an edited file is a file some environment already applied and
another one will never re-read. The exceptions are narrow: a pure rename of the file and its class together, a
refactor that emits byte-identical DDL, a fix confined to `down()`, or adding a non-unique index nothing in the
code depends on to the table's create migration. Anything else is a new migration.

## How to check it works

Run `manager/tools/plan` before and after: the pending list for the target you touched must be empty the second
time, and `version_list` must show the new timestamp marked as the current version for that module.

Then look at the schema the engine actually received, not at your file:

```sql
SELECT column_name, data_type, is_nullable, column_default
FROM information_schema.columns WHERE table_name = 'invoice' ORDER BY ordinal_position;
```

The three things worth confirming there: `enabled` and `deleted` are integer columns with defaults (not booleans),
`total` kept its scale, and `folio` carries a unique constraint under the derived name. On a table with a
timestamp helper applied, an `UPDATE` that changes any other column must move `last_update` on its own — that is
the trigger working, and the fastest way to notice a helper that was never called.

Finally, run `down()` once on a scratch database and then `migrate` again. A `down()` that only looks symmetric is
the most common defect this page can hand you.

## Common errors

| What you see | Why it happens | What to change |
|---|---|---|
| `InvalidArgumentException` while the migration builds | an invalid type or flag combination | fix the `field()` call; the DDL never ran |
| `column "x" is of type boolean but expression is of type integer` | `Bool` used for a `0`/`1` flag | declare the column `SmallInt` |
| an `Enum` column accepts anything on PostgreSQL | the constraint only exists on MySQL | use `VarChar` and validate in code |
| a downgrade is refused with `[FAIL]` | `migrate` to an older version without the confirmation argument | pass `1` as the third argument, deliberately |
| `migrate` exits 1 while a `[WARN] … not found` line stays on stdout | a missing target is a warning, not a failure | read the exit code and the failing line separately |
| a type change fails with "cannot be cast automatically" | a cross-family change on PostgreSQL | use `modify_column_cast()` with one column's spec |
| data disappeared while "changing" a column | drop-then-add instead of `modify_column()` | restore from backup, then modify in place |
| a unique or foreign key fails on a populated table | existing duplicates or orphans | run `assert_no_duplicates()` / `assert_no_orphans()` and clean the rows first |
| an inert `set_{table}_{column}()` function keeps showing up | `down()` dropped the table before clearing the trigger | reverse `modify_field_timestamp()` first |
| a second statement in one `query()` fails under a pdo driver | the prepared protocol allows one statement per call | one `query()` per statement |

## Next

[Models and database access](/docs/guides/models) is the code that reads the table you just created — including the
`enabled`/`deleted` pair a soft-deleting model expects. Skeleton and connection setup are in
[Start](/start); the per-engine translation matrix and the cross-engine quirks are in
`system/libraries/MGR_Migration_builder.php` and `sample/docs/development/database.md`.
