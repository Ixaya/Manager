# Your first table and its migration

Give the `hello` module a table of its own, created and versioned by a
migration that runs unchanged on PostgreSQL and on MariaDB.

This assumes `02-first-module.md`: the `hello` module with its controller and
view.

## Where a migration lives

```text
application/modules/{module}/migrations/{connection}/{YmdHis}_{Name}.php
```

A migration belongs to the module that owns the table, in the directory of the
connection it runs on (`default`, the group configured in
`application/config/database.php`). A project created before modules owned
their tables may also carry app-level migrations under
`application/database/migrations/`: those are frozen history — what is already
applied there stays, and new migrations never go in.

Two names come from that rule, and neither is yours to invent: the file's
timestamp orders it, and the class name carries the module — a `message` table
owned by `hello` is `Migration_Hello_message`, so two modules can both have a
`message` table without fighting over one class name.

## 1. Generate the file

```bash
bash bin/cli_run.sh manager/tools/migration_file message hello default
```

The command writes nothing itself. It prints a shell command that does, so the
file is created by your own shell — under the Docker stack's live-code bind a
process inside a container cannot persist a write to `application/`:

```text
mkdir -p application/modules/hello/migrations/default && cat > application/modules/hello/migrations/default/20261209014638_Hello_message.php <<'MGR_EOF'
<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Migration_Hello_message extends MGR_Migration_builder {
	protected $table_name = 'message';
	public function up() {
		$this->dbforge->add_field([
			...$this->field_id('id'),
			...$this->field(name: 'create_date', type: MgrFieldType::Timestamp, nullable: true),
			...$this->field(name: 'last_update', type: MgrFieldType::Timestamp, nullable: true),
		]);

		$this->dbforge->add_key('id', true);
		$this->dbforge->create_table($this->table_name);

		$this->modify_field_timestamp(table: $this->table_name, column: 'last_update');
		$this->modify_field_timestamp(table: $this->table_name, column: 'create_date', on_update: false);
	}

	public function down() {
		$this->dbforge->drop_table($this->table_name);
	}

}
MGR_EOF
```

Paste it into your shell. The timestamp is the moment you ran the command; the
rest of the name is fixed. What you get is a create migration that already
carries the columns the scaffold gives a new table — an `id` primary key,
`create_date` stamped on insert, and `last_update` restamped on every update:
a trigger on PostgreSQL, the column's `ON UPDATE` attribute on MySQL and
MariaDB.

```text
$ ls application/modules/hello/migrations/default
20261209014638_Hello_message.php
```

## 2. Add the column your table needs

The skeleton is a table with no data of its own yet. Add one column inside the
`add_field()` array:

```php
...$this->field(name: 'body', type: MgrFieldType::VarChar, constraint: 255),
```

The file, with your column in place:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Migration_Hello_message extends MGR_Migration_builder {
	protected $table_name = 'message';
	public function up() {
		$this->dbforge->add_field([
			...$this->field_id('id'),
			...$this->field(name: 'body', type: MgrFieldType::VarChar, constraint: 255),
			...$this->field(name: 'create_date', type: MgrFieldType::Timestamp, nullable: true),
			...$this->field(name: 'last_update', type: MgrFieldType::Timestamp, nullable: true),
		]);

		$this->dbforge->add_key('id', true);
		$this->dbforge->create_table($this->table_name);

		$this->modify_field_timestamp(table: $this->table_name, column: 'last_update');
		$this->modify_field_timestamp(table: $this->table_name, column: 'create_date', on_update: false);
	}

	public function down() {
		$this->dbforge->drop_table($this->table_name);
	}

}
```

`MgrFieldType::VarChar` is a name for a kind of column, not for a database
type: the builder turns it into `character varying(255)` on PostgreSQL and
`varchar(255)` on MySQL and MariaDB. That indirection is the whole reason
`MGR_Migration_builder` exists, so no engine name appears in a migration.
Omitting `nullable:` means NOT NULL on create and on modify alike.

## 3. Look before you apply

```bash
bash bin/cli_run.sh manager/tools/plan
```

```text
vendor:ixaya:manager:system:package:modules:manager:default current:20261118120000 latest:20261118120000 pending:0
application:default      current:- latest:- pending:0
modules:hello:default    current:- latest:20261209014638 pending:1
       hint: if already applied -> tools version_set 20261209014638 modules:hello default
```

`plan` reads and reports; it applies nothing. Each line is a target — one
published row per module and connection — with the version recorded as
current, the newest version on disk, and how many are pending. Your module is
`modules:hello`, and the label is the argument the other commands take.

## 4. Apply it

```bash
bash bin/cli_run.sh manager/tools/migrate
```

```text
[ ok ] vendor:ixaya:manager:system:package:modules:manager:default -> 20261118120000
[ ok ] modules:hello:default -> 20261209014638
```

`migrate` runs every target forward. The package resource is reported again
because it is still on the list, but nothing ran for it: it was already
current.

## 5. Confirm the recorded version

```bash
bash bin/cli_run.sh manager/tools/version_list modules:hello default
```

```text
20261209014638_Hello_message.php (current)
```

One line per migration file in that directory, and `(current)` on the one the
database is at. That marker is the answer to "did it actually run" — a
migration that failed leaves the version where it was.

## 6. The same file, on a second engine

Nothing in that file mentions a database engine, so a second one is a
configuration change, not a code change. On a MariaDB instance, create an
empty database for the project, copy the MariaDB row of the `.env.sample`
comment into `.env` (port, `DB_DRIVER=pdo/mysql`, `utf8mb4`, and the two
`utf8mb4_uca1400_nopad_as_*` collations), and run the same two commands:

```bash
bash bin/cli_run.sh manager/tools/migrate
```

```text
[ ok ] vendor:ixaya:manager:system:package:modules:manager:default -> 20261118120000
[ ok ] modules:hello:default -> 20261209014638
```

```bash
bash bin/cli_run.sh manager/tools/version_list modules:hello default
```

```text
20261209014638_Hello_message.php (current)
```

The table differs where the engines do: `id` is `bigint` on PostgreSQL and
`int unsigned` with auto-increment on MariaDB, and `body` is
`character varying(255)` against `varchar(255)`. The migration says neither.
The MariaDB side above ran on 11.4.9.

## What you just learned

- A migration is a PHP class in the module that owns the table, ordered by its
  file's timestamp and named after module and table.
- Columns are declared by meaning (`MgrFieldType`), and the builder emits the
  engine's SQL — one file, every engine the project runs on.
- `plan` is the dry run, `migrate` applies, `version_list` proves it landed:
  the `(current)` marker is the record, kept per module and per connection so
  two modules can advance independently.
- `down()` reverses `up()`, and an applied migration is never edited — a
  change is a new migration beside it.

## Next

The module has a page and a table. What it does not have is a way for another
program to read or write that table: that is a REST endpoint over an
`APP_Rest_Controller`, behind an API key. The package's
`system/docs/setup.md`, "Claim the seeded admin account", is how you obtain a
first key, and the `mgr-rest-controller` and `mgr-auth` skills are the contract
for the endpoint itself.

## Reference

- The `mgr-migrations` skill — the builder in full: typed fields, indexes,
  foreign keys, key surgery, multi-step migrations.
- The package's `system/docs/setup.md`, "Run migrations" — the same commands
  in the Docker stack, plus the version-override paths for adopting an
  existing database.
- `docs/development/database.md` — the per-engine values, case sensitivity,
  and the cross-engine quirks worth knowing before switching.
