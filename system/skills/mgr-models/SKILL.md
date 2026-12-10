---
name: mgr-models
description: Use when creating or editing a model, or writing any database query (select, insert, update, delete, joins, dynamic filters) in this codebase. Teaches the MY_Model / APP_Model_Dyn API of the ixaya/manager framework — instead of raw $this->db queries or vanilla CI3 model code.
---

# Manager Models (MY_Model / APP_Model_Dyn)

> **Prerequisite:** this skill assumes `mgr-code-style` is loaded — invoke it
> before writing any code. It owns naming, typing, PHPDoc, and the comments
> policy; this skill only covers models and database queries.

Every model extends `MY_Model` (alias of `MGR_Model`, which extends
`CI_Model`). Never query `$this->db` directly from controllers, and never
hand-write SQL when a model method exists. The base model handles connection
selection, tenant scoping, soft deletes, and `last_update` stamping
automatically — raw queries bypass all of it.

Source of truth (only read if something here is insufficient):
- `vendor/ixaya/manager/system/core/MGR/Model.php` — base model
- `vendor/ixaya/manager/system/core/MGR_Model_Dyn.php` — dynamic query model
- `application/core/MY_Model.php`, `application/core/APP_Model_Dyn.php` — app
  aliases (empty subclasses)
- Canonical example:
  `vendor/ixaya/manager/sample/application/modules/admin/models/User.php` (the
  vendor sample is the reference — models inside `application/` may predate
  current conventions)

## Creating a model

File: `application/modules/{module}/models/{Name}.php` — singular class name,
maps to a snake_case table (auto-generated as `strtolower(get_class($this))`
if `table_name` not set).

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Invoice extends MY_Model
{
    public function __construct()
    {
        // Overrides go BEFORE parent::__construct() — the parent connects immediately.
        //$this->connection_name = 'reports'; // non-default DB group
        //$this->table_name = 'invoices_v2';  // default: lowercase class name
        //$this->primary_key = 'uuid';        // default: 'id'
        //$this->override_column = 'client_id'; // tenant scoping (see below)
        //$this->soft_delete = true;
        //$this->save_history = true;
        //$this->lazy_connect = true;         // defer DB connect until first use

        parent::__construct();
    }
}
```

Load from controllers with the module prefix:
`$this->load->model('admin/invoice');` then use as
`$this->invoice->get_all()`.

Don't name a model after a REST verb (`get`, `post`, `put`, `delete`): in a
REST controller `$this->post` would be the model while `$this->post('title')`
reads a body field. No runtime error, but it invites mistakes — name it
`article`/`blog_post` instead.

On a `soft_delete` table every read adds `WHERE deleted=0`, and nothing reads
the soft-deleted rows. A foreign key still counts them: a soft-deleted child
blocks deleting its parent, and a `count_all()` guard before the delete passes
and the delete then fails. Count them with a bound `query()`.

## Configuration properties

| Property | Default | Effect |
|---|---|---|
| `$table_name` | lowercase class name | Target table |
| `$primary_key` | `'id'` | Used by `get()`, `update()`, `delete()` |
| `$connection_name` | `''` (main handle) | DB group from `database.php`, via `database_cache()`. `''` is the main handle, shared with REST and Ion Auth; any group name — even `'default'` — gets its own handle and server session |
| `$database_name` | `''` | `db_select()` on the group's shared handle — switches it for every user of the group (no-op on PostgreSQL); prefer a separate group |
| `$soft_delete` | `false` | `delete()` sets `deleted=1, enabled=0` instead of DELETE; all reads add `WHERE deleted=0` |
| `$save_history` | `false` | Audit trail |
| `$use_last_update` | `true` | Every write stamps `last_update = now` |
| `$override_column` / `$override_id` | `null` | Tenant scoping: all reads/writes get `WHERE table.col = id`; inserts get the column added. `override_id` falls back to `$_SESSION[$override_column]`. `set_override($id)` always applies an explicit `$id`, even if already resolved — reuse the instance to switch tenants. `del_override(false)` clears the id but keeps `$override_column` |
| `$lazy_connect` | `false` | Skip connect in constructor; methods call `check_connect()` |
| `$legacy_mode` | `false` | Single-row reads return objects instead of arrays — never enable in new code |

Rows are returned as **associative arrays** (`row_array()` /
`result_array()`), not objects.

Handles are cached per loader for the whole process; avoid `MX_Controller`,
whose cloned loader has its own cache, so every MX controller opens its own
sessions.

The handle cache sends PHP's timezone offset to the session. After boot,
change the timezone only with `mgr_date_default_timezone_set()`, which
re-sends it to every open handle; a raw `date_default_timezone_set()` is not
corrected inside a Model already holding its handle. A DSN-string
`connection_name` gets it once. An offset the server rejects throws
(MariaDB accepts -12:59 … +13:00 only).

## Read methods

All return `?array`. For a single row, `null` means no such row. For a list,
`null` means the **query failed to execute** (bad column, bad table,
constraint) and `[]` means it ran and matched nothing — never conflate the
two; `count_all()` is `?int` on the same contract, where `0` is a genuinely
empty table. `$fields` is a comma-separated select list or array; `null`
= `SELECT *`. `$limit` accepts `int`, `'10'`, or `[limit, offset]`.

`db_debug` (`application/config/database.php`) decides whether a failed query
stops the request or returns `null`; the shipped config turns it on only
under `local`, so always write the `null` check.

```php
get(int|string $id, $fields = null): ?array
get_where(array $where, $fields = null): ?array
by_hash(string $hash, string $field = 'hash'): ?array
get_min_max(string $field, array $where = [], ?string $field_alias = null): ?array
    // returns ['min_{field}' => ..., 'max_{field}' => ...]; a qualified or quoted
    // $field needs an explicit $field_alias

get_all($fields = null, array $where = [], $limit = null, ?string $order_by = null, ?string $group_by = null): ?array
get_all_join($fields, $where, $limit, $order_by, $group_by,
             ?string $join_table = null, ?string $join_where = null, string $join_method = 'left'): ?array
get_all_like($fields, array $where, ...): ?array      // WHERE col LIKE %val%
get_all_or_like($fields, array $where, ...): ?array   // OR LIKE
get_all_like_ci($fields, array $where, ...): ?array   // case-insensitive LIKE on exact columns
get_all_or_like_ci($fields, array $where, ...): ?array
get_all_in(string $field, array $values, $fields = null, $limit = null, ...): ?array
get_all_updated(string $last_update, $fields = null, array $where = [], ...): ?array
    // rows where last_update > $last_update — for sync/polling

count_all(?array $where = null): ?int
```

`$where` uses CI3 query-builder syntax: `['status' => 1, 'amount >' => 100]`.
Never pass user input into `$order_by` / `$group_by` / `$fields` — they are
raw SQL fragments (use `mgr_build_order_by()` from `manager_helper` to
validate against an allowed-columns list; it returns `null` — not a
substituted default — for a column outside that list, so the caller must
check for `null` before using the result).

`['col' => null]` renders `IS NULL` and `['col !=' => null]` `IS NOT NULL`, in
`get_all`, `update_where` and the dynamic `EQUAL` clause.

**Expressions are not quoted.** The query builder leaves any string
containing `(` as written, so `COUNT(user.id)` fails on PostgreSQL with
`syntax error at or near "."` (`user` is reserved). Build the column with
`build_column()` (Utilities; example in `references/expressions.md`).

**Case-insensitive search follows the column, and the model picks.** `like`
never changes. A column declared `case_insensitive` (see the migrations skill)
already matches case-insensitively, so search it with `get_all_like()` /
`LIKE` (PostgreSQL needs 18+ for that). An exact column that needs a
case-insensitive search uses `get_all_like_ci()` / `LIKE_CI`. Never use a `_ci`
search on a declared-CI column: `ILIKE` errors on it in PostgreSQL. Both kinds
can share one OR group in `get_all_dynamic()`. No `_ci` search or `%x%` uses
an index; only plain `LIKE 'x%'` on an indexed CI-declared column does, on
MySQL/MariaDB (PostgreSQL seeks `=` only).

## Write methods

```php
insert(array $data): int|string|bool           // insert_id or false
insert_bulk(array $rows): int                  // affected rows
update(array $data, int|string|array $id): bool   // array $id => WHERE IN
update_where(array $data, array $where): bool     // refuses empty $where
upsert(array $data, int|string|null $id = null): int|string|bool
    // null $id => insert; an $id that exists => update, returns it;
    // an $id that does NOT exist => false, and no row is created under it
upsert_where(array $data, array $where, array $insert_data = []): int|string|bool
    // row matching $where exists => update; else insert(data + where + insert_data)
upsert_atomic(array $data, array|string $conflict_target): int|string|bool
    // one statement, insert-or-merge on the named unique key — safe under concurrent
    // callers. Postgres only; throws RuntimeException on every other driver
replace(array $data): int|string|bool
    // REPLACE INTO: one statement, delete-then-insert whatever row conflicts on a
    // primary/unique key. MySQL/MariaDB/SQLite only; throws RuntimeException on
    // every other driver
replace_pk(array $data): bool
    // deletes whatever row holds $data's primary key, then inserts $data — needs
    // the primary key present in $data, throws InvalidArgumentException without it
delete(int|string $id): bool                   // soft or hard per $soft_delete
delete_where(array $where): bool               // refuses empty $where
```

Note `create_date` is NOT set automatically — set it explicitly on insert
(`$data['create_date'] = date('Y-m-d H:i:s');`), matching existing
controllers.

**Affected rows.** `update_where()` and `delete_where()` return `true` when
nothing matched. For compare-and-set, read `affected_rows()` inside the model
right after the write, with the claim's own predicate in `$where`
(`used_at IS NULL`), so a concurrent second updater matches 0:
`return $this->update_where($data, $where) && $this->affected_rows() === 1;`.
The count is valid only right after an update or delete that returned `true`,
not after a refused empty `$where`, a failed query or `insert()`. A changed
row is 1 and zero matches is 0. A write of identical values is 0 on
MySQL/MariaDB (rows changed) and 1 on PostgreSQL (rows matched), unless it
also changes `last_update`. Verified on PostgreSQL, MariaDB and MySQL under
`pdo/*`; SQLite and SQL Server unverified. No update or delete method filters
soft-deleted rows: on a `soft_delete` table add `deleted => 0` to the `$where`
of `update_where()` / `delete_where()`.

**A returned primary key carries the driver's fetch type.** Every method
above that returns an id re-derives it through a real query, so it matches
what `get()` returns for that column — `int` under a `pdo/<engine>` driver,
`string` under `mysqli`/`postgre`. Never compare one against a typed literal
(`$id === 135`) and never cast just one side; cast both, or compare against
a value from the same source. Loose `==` is not the escape hatch — PHP
compares numeric strings as numbers, so `'007' == '7'` is true.

**`upsert_atomic()` and `replace()` are race-safe; `upsert()`, `upsert_where()`,
and `replace_pk()` are not.** The first two are single atomic statements;
the other three read then write, so two racing callers can both find the row
missing and both insert. Fine when one request owns the row; a queue worker
or webhook receiver needs `upsert_atomic()` or `replace()`.

`replace()` and `replace_pk()` both discard the old row, so a column missing
from `$data` comes back empty; `upsert_atomic()` merges, so an omitted column
keeps its value.

## Sync methods (external-source imports: time trackers, invoicing APIs, bank feeds…)

```php
sync_update_insert(array $data, array $where, bool $insert = true, bool $add_sync = false,
                   bool $add_import = true, array $extra_data = [], bool &$modified = false): int|string|false
    // Diff-aware upsert keyed by $where — writes only changed columns, returns the PK.
    // $add_import stamps import_date; $add_sync flags sync_enabled=1; $modified reports a
    // real column change — an $add_sync-only touch on an up-to-date row leaves it false.
sync_update(int|string $id, array $data, bool $timestamp = true, ?array $row = null, int $default_count = 0): bool
    // Diff-aware update; pass the current $row to skip no-op writes.
sync_update_enabled(int|string|null $id, int $status): bool  // set sync_enabled flag ($id null = all rows)
sync_commit_enabled(): bool  // enabled = sync_enabled, deleted binarized from it (0 vs nonzero) — commit a sync pass; sync_enabled may exceed 1 for multi-stage progress
```

Both diff loops compare via loose `!=`, which breaks on TIMESTAMPTZ columns:
Postgres/SQL-Server echo them back offset-suffixed (`...+00`) while the app
writes naive strings, so an unchanged value still looks changed. Declare
`protected array $sync_timestamp_columns = ['create_date', ...];` on a model
that syncs any timestamp-shaped column — those keys are then diffed as
instants (via `mgr_format_date_time_sql()`) instead of raw strings. Opt-in
only; empty by default.

## Utilities

```php
query(string $query, ?array $arguments = null): array|int|false  // last resort; ? placeholders; one statement per call. SELECT => rows, write => affected_rows
empty_row(?array $properties = null, bool $include_id = true): array   // blank row from table columns (for create forms)
empty_object(...): object
get_hash(int $length = 13): string
get_unique_hash(int $length = 13, string $field = 'hash'): ?string    // retries until unused in $field
clean_string(string $text): string             // accent-strip + snake-safe identifier
debug_query(bool $return = false): ?string     // last executed SQL
affected_rows(): int                           // protected; rows the last write changed or matched (see Affected rows)
set_override(int|string|null $id = null): void / set_override_column(string $column_name) / del_override(bool $reset_column = true)
reconnect_database(string $connection_name, string $database_name, bool $generate_table_name = false): void
build_column(string $name): string             // protected; `col`, `table.col`, `*` or `table.*` quoted by the driver, else InvalidArgumentException (an already-quoted name included)
build_function(MgrFunctionType $function, array $args = []): string   // protected; cross-driver SQL function
build_field_select(string $name, MgrFunctionType $function, array $args = []): string   // protected; "FN(args) AS name", $args defaults to [$name]
```

`build_column()` checks syntax, not permission: a column chosen from request
input still needs an allow-list. Use the builders instead of writing
MySQL-only expressions in `$fields`. `MgrFunctionType` has `Count`, `Sum`,
`Min` and `Max` beside the date and math cases. `SUM` of an integer is
`bigint` on PostgreSQL and `DECIMAL` on MySQL, so cast the result. The alias
after `AS` is not quoted.

Raw SQL is one statement per call. On the `pdo/*` drivers a second statement
in the string fails (`false`, with the error logged), so send each statement
as its own `query()` call; they share the handle's session.

## Dynamic queries — APP_Model_Dyn

When a query needs runtime-composed filters or joins (search screens, report
builders), extend `APP_Model_Dyn` instead of building SQL strings. It extends
`MY_Model`, so everything above still applies.

```php
class Report extends APP_Model_Dyn { ... }
```

### get_all_dynamic

```php
get_all_dynamic($fields = null, array $where = [], array $join = [],
                $limit = null, ?string $order_by = null, ?string $group_by = null): ?array
```

`$where` is keyed by `MGR_Model_Dyn_clause` constants:

| Clause | SQL |
|---|---|
| `EQUAL` / `OR_EQUAL` | `col = value` (escaped) |
| `LIKE` / `OR_LIKE` | `col LIKE %value%` |
| `LIKE_CI` / `OR_LIKE_CI` | case-insensitive `col LIKE %value%` on an exact column; `where` only, throws in a join `on:` |
| `WHERE_IN` / `OR_WHERE_IN` | `col IN (...)` — **throws on empty list** |
| `GROUP` / `OR_GROUP` | parenthesized group of inner clauses |
| `EQUAL_COL` / `OR_EQUAL_COL` | col = value (escaped), same as EQUAL — column=column only inside a join's `on:` |

Two formats, mixable — assoc (one entry per kind) or list (repeats allowed):

```php
$where = [
    MGR_Model_Dyn_clause::EQUAL => ['invoice.status' => 1],
    MGR_Model_Dyn_clause::GROUP => [
        MGR_Model_Dyn_clause::LIKE     => ['client.name' => $search],
        MGR_Model_Dyn_clause::OR_LIKE  => ['invoice.folio' => $search],
    ],
];
// or list format to repeat a kind:
$where = [
    [MGR_Model_Dyn_clause::GROUP => [...]],
    [MGR_Model_Dyn_clause::GROUP => [...]],
];
```

### Joins

```php
$joins = [
    $this->build_join(
        table: 'client',
        type: MGR_Model_Dyn_join_type::Left,   // Inner | Left | Right | Join
        on: [MGR_Model_Dyn_clause::EQUAL_COL => ['client.id' => 'invoice.client_id']],
    ),
];
$rows = $this->get_all_dynamic(
    fields: 'invoice.*, client.name',
    where: $where,
    join: $joins,
    limit: [25, 0],
    order_by: 'invoice.create_date DESC',
);
```

Identifiers are regex-validated and throw on anything unsafe; unknown clause
kinds throw instead of being silently dropped. A join may be aliased:
`build_join(table: 'user AS admin', ...)`.

Gotchas:
- Mixed AND/OR in a join ON clause is emitted flat (SQL precedence applies) —
  split into separate joins if you need grouping.
- `FULL`/`CROSS` join types don't exist (CI3 silently degrades them).

### Canonical list-endpoint pattern (`get_list`)

The controller passes `build_list_params()` output straight in; the model
returns `['data' => rows, 'total' => n, 'filtered' => n]` (`total` ignores
the search). Append a unique column to the `ORDER BY` unless it already
leads: rows tied on the sort value can repeat or vanish between pages. The
full model is in `references/list-endpoint.md`; its controller half is the
mgr-rest-controller skill's `references/full-example.md`.

## Anti-patterns

```php
// WRONG — raw db access in a controller
$q = $this->db->query("SELECT * FROM invoice WHERE client_id = $id");

// WRONG — string-concatenated dynamic SQL
$sql = "SELECT * FROM invoice WHERE 1=1" . ($status ? " AND status = $status" : "");

// WRONG — a returned primary key is typed by the driver's fetch mode, so
// this is true on one driver and false on another
if ($this->invoice->insert($data) === '135') { ... }

// WRONG — count_all() is ?int; null (query failed) > 0 is false, so a
// failed query silently reads the same as "no matching rows"
if ($this->invoice->count_all(['folio' => $folio]) > 0) { ... }

// RIGHT
$this->load->model('billing/invoice');
$rows = $this->invoice->get_all(where: ['status' => $status]);

$id = $this->invoice->insert($data);
if ((string) $id === (string) $expected_id) { ... }

$count = $this->invoice->count_all(['folio' => $folio]);
if ($count === null) {
    // a failed query — handle/log it, never let it silently mean "0 rows"
}
```
