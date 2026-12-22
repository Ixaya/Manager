---
title: "Models and database access"
description: "One base class for every table: connection selection, tenant scoping, soft deletes, write stamps, and a failure signal that separates no rows from a bad query."
lang: en
nav_label: "Models"
order: 2
group: guides
minutes: 18
---

# Models and database access

Every table access goes through a model that extends `MY_Model`, so connection selection, tenant scoping, soft
deletes and the `last_update` stamp happen in one place instead of in each controller.

## When to use this

Use it whenever an application reads or writes a table: a screen, an endpoint, a cron job or a CLI command. The
base class is where the safe defaults live, and a query written directly against `$this->db` from a controller
bypasses all of them.

Two cases leave this page: changing the schema (that is [schema changes](/docs/guides/migrations)), and a
report that genuinely needs a hand-written statement — those still belong in a model, through `query()`.

## Steps

### Create the model file

One file per table, singular class name, in the module that owns the data:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Invoice extends MY_Model
{
    public function __construct()
    {
        // Overrides go BEFORE parent::__construct(): the parent connects immediately.
        //$this->connection_name = 'reports';   // a non-default database group
        //$this->table_name      = 'invoices';  // default: the lowercase class name
        //$this->primary_key     = 'uuid';      // default: 'id'
        //$this->soft_delete     = true;
        //$this->save_history    = true;

        parent::__construct();
    }
}
```

The file lives at `application/modules/{module}/models/{Name}.php`. With no `table_name` the table name is the
lowercase class name, so `Invoice` reads `invoice`.

Do not name a model after an HTTP verb (`get`, `post`, `put`, `delete`). Inside a REST controller `$this->post`
would be the model while `$this->post('title')` reads a body field; `Article` is a better name than `Get`.

### Set only the properties the table needs

| Property | Default | What it changes |
|---|---|---|
| `$table_name` | lowercase class name | the target table |
| `$primary_key` | `'id'` | what `get()`, `update()` and `delete()` key on |
| `$connection_name` | `''`, the main handle | a database group from `database.php`; any name, even `'default'`, opens its own session |
| `$soft_delete` | `false` | `delete()` writes `deleted = 1, enabled = 0` instead of removing the row, and reads add `WHERE deleted = 0` |
| `$save_history` | `false` | keeps an audit trail of writes |
| `$use_last_update` | `true` | stamps `last_update` on every write |
| `$override_column` / `$override_id` | `null` | tenant scoping: every read and write gains `WHERE table.col = id`, and inserts get the column added |
| `$lazy_connect` | `false` | defers the connection to first use |

Rows come back as associative arrays, never objects, and `$legacy_mode` — the switch that would return objects —
is not for new code.

The main handle (`''`) is the one REST and authentication already use. A separate group is not free: it opens
another server session, so a model that only reads its own tables does not need one.

### Load it with its module

```php
$this->load->model('billing/invoice');   // becomes $this->invoice
$rows = $this->invoice->get_all();
```

`$this->load->model(['invoice', 'invoice_line'])` loads several at once. A model loaded through `$this->load`
needs a `@property` tag on the class docblock, which is how static analysis resolves the magic property.

### Read with the failure signal intact

```php
get(int|string $id, $fields = null): ?array
get_where(array $where, $fields = null): ?array
get_all($fields = null, array $where = [], $limit = null, ?string $order_by = null, ?string $group_by = null): ?array
count_all(?array $where = null): ?int
```

`$where` uses the query-builder array syntax: `['status' => 1, 'amount >' => 100]`. A `null` value renders
`IS NULL` and `'col !=' => null` renders `IS NOT NULL`. `$limit` accepts an integer, a numeric string, or
`[limit, offset]`.

The return value carries two different facts, and conflating them is the most expensive mistake on this page.
For a single row, `null` means no such row. For a list, `null` means **the query did not run** — a bad column, a
missing table, a constraint — while `[]` means it ran and matched nothing. `count_all()` is `?int` on the same
contract, with `0` for a genuinely empty table.

### Write

```php
insert(array $data): int|string|bool                 // the new primary key, or false
insert_bulk(array $rows): int                        // affected rows
update(array $data, int|string|array $id): bool      // an array $id means WHERE IN
update_where(array $data, array $where): bool        // refuses an empty $where
upsert(array $data, int|string|null $id = null): int|string|bool
upsert_where(array $data, array $where, array $insert_data = []): int|string|bool
upsert_atomic(array $data, array|string $conflict_target): int|string|bool
replace(array $data): int|string|bool
delete(int|string $id): bool
delete_where(array $where): bool                     // refuses an empty $where
```

`create_date` is **not** set for you: assign it on insert (`$data['create_date'] = date('Y-m-d H:i:s');`), the way
the shipped controllers do.

Pick the upsert by who else may be writing the same row. `upsert_atomic()` and `replace()` are single
statements, so two racing callers cannot both insert; `upsert()`, `upsert_where()` and `replace_pk()` read and
then write, so they are fine when one request owns the row and wrong for a queue worker or a webhook receiver.
The atomic pair is engine-specific on purpose: `upsert_atomic()` throws on every driver but PostgreSQL, and
`replace()` on every driver but MySQL, MariaDB and SQLite. `replace()` also discards the old row, so any column
missing from `$data` comes back empty; `upsert_atomic()` merges and keeps it.

### Read `affected_rows()` when the write has to be a decision

`update_where()` and `delete_where()` answer `true` when nothing matched, which is not the same as "I changed a
row". A compare-and-set needs the count, read inside the model right after the write, with the claim's own
predicate in `$where`:

```php
// a concurrent second updater matches 0 rows, so this returns true only for the winner
return $this->update_where(['used_at' => $now, 'enabled' => 0], ['used_at' => null, 'id' => $id]) && $this->affected_rows() === 1;
```

That count is only meaningful right after an update or delete that returned `true`. A write of identical values
counts 0 rows on MySQL and MariaDB (rows changed) and 1 on PostgreSQL (rows matched), unless it also moves
`last_update`. No write method filters soft-deleted rows on its own: on a `soft_delete` table add
`'deleted' => 0` to the `$where`.

### Compose filters at runtime with the dynamic model

A search screen or a report builder does not need string concatenation. Extend `APP_Model_Dyn` — it is a
`MY_Model`, so everything above still applies — and key the filters by clause:

```php
class Report extends APP_Model_Dyn {}

$where = [
    MGR_Model_Dyn_clause::EQUAL => ['invoice.status' => 1],
    MGR_Model_Dyn_clause::GROUP => [
        MGR_Model_Dyn_clause::LIKE    => ['client.name' => $search],
        MGR_Model_Dyn_clause::OR_LIKE => ['invoice.folio' => $search],
    ],
];

$joins = [
    $this->build_join(
        table: 'client',
        type: MGR_Model_Dyn_join_type::Left,
        on: [MGR_Model_Dyn_clause::EQUAL_COL => ['client.id' => 'invoice.client_id']],
    ),
];

$rows = $this->get_all_dynamic(fields: 'invoice.*, client.name', where: $where, join: $joins, limit: [25, 0]);
```

Identifiers are validated and throw on anything unsafe, and an unknown clause throws instead of being dropped
silently. `WHERE_IN` throws on an empty list, so filter the list first. `FULL` and `CROSS` join types do not
exist.

### Treat a returned key as the driver's type

Every method that returns a primary key re-derives it through a real query, so its PHP type follows the driver:
`int` under a `pdo/<engine>` driver, `string` under the native ones. Never compare one against a typed literal
(`$id === 135`) and never cast a single side; cast both, or compare against a value that came from the same
source.

## How to check it works

`debug_query()` returns the last statement the model executed, which is the fastest way to confirm what the base
class added to it:

```php
$rows = $this->invoice->get_all(where: ['status' => 1]);
log_message('debug', (string) $this->invoice->debug_query());
```

Read it for the two things the base adds on its own: the `deleted = 0` clause on a `soft_delete` table and the
tenant predicate when `$override_column` is set. Then exercise the failure signal: ask for a column that does
not exist and confirm the list call answers `null`, not `[]` — that difference is what makes a broken query
visible instead of an empty screen.

A soft delete is observable in three places: the row is gone from `get_all()`, it is still in the table (a
`query()` for the id returns it), and its `last_update` moved.

## Common errors

| What you see | Why it happens | What to change |
|---|---|---|
| an empty screen and no log line | a failed list query read as "no rows" | check `=== null` before using a list or a count |
| `null` from `count_all()` compared with `> 0` | the failed query and the empty table collapse to the same answer | test for `null` itself, then compare the number |
| the tenant column has no effect on reads | `$override_column` set after `parent::__construct()` | set it in the constructor before the parent call |
| one row came back when the write changed nothing | `update_where()` answers `true` on zero matches | read `affected_rows()` when the write is a decision |
| a `soft_delete` table keeps updating deleted rows | the write methods do not filter `deleted` | add `'deleted' => 0` to the `$where` |
| `syntax error at or near "."` on PostgreSQL | an expression in `$fields`, which the builder leaves unquoted | build the column with `build_column()` |
| a row inserted twice under load | `upsert()` or `replace_pk()` read before writing | use `upsert_atomic()` or `replace()` |
| `RuntimeException` from `upsert_atomic()` | the engine is not PostgreSQL | use `upsert_where()`, or `replace()` where it is supported |
| `$id === 135` is false with the right row | the key came back as a string from the driver | compare both sides as the same type |
| a sort column from the request reaches `$order_by` | it is a raw SQL fragment | validate it with `mgr_build_order_by()` and handle its `null` |

## Next

[Schema changes](/docs/guides/migrations) creates the table and the typed columns this model reads. The endpoint
that serves a paginated list is [REST endpoints](/docs/guides/rest-endpoints), whose model half takes
`build_list_params()` output straight in. The full API of the base class, method by method, is
`system/core/MGR/Model.php` in the package.
