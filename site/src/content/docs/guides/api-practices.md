---
title: "API practices"
description: "The error contract as this repository defines it, how change travels across releases, pagination that stays stable, and writes that survive a retry."
lang: en
nav_label: "API practices"
order: 12
group: guides
minutes: 16
---

# API practices

The rules an endpoint follows once there is more than one of them: one failure contract, one way to change a
response without breaking a client, pagination that does not repeat a row, and writes that survive being
retried.

## When to use this

Read it before the second endpoint, and before any change to a response that a client already parses. The rules
here are not stylistic — each one exists because the alternative already failed once in this codebase, which is
why they are stated with their reason.

## Steps

### Follow the error contract exactly

A response body your controller writes has three keys and no others:

| Key | Always present | What it is |
|---|---|---|
| `status` | yes | `1` when the request did what was asked, `0` when it did not. Integers, never booleans |
| `message` | on a failure | human text, safe to show a user |
| `response` | on a success | the payload, always an object or an array |
| `error` | never with `response` | the controller's own structured detail: which fields failed, which record conflicted |

That is the body of an action. The framework also answers **before** any action runs — invalid key, unknown
method, key over its limit, unsupported protocol — and those bodies are built from two configuration keys instead
of being written by you: `rest_status_field_name` and `rest_message_field_name`
(`system/package/config/rest.php:65,75`). Shipped, they are `status` and `error`, so a refusal from the base class
carries `status` as the boolean `false` and its text as a **string under `error`**
(`system/third_party/REST_Controller.php:671-675, 690-694`). The group/level gate splits the difference: it writes
`status` and `message` literally, with `0` rather than `false`
(`system/core/MGR_Rest_Controller.php:236-244`).

So a client must accept `error` in both shapes — an object when your controller put its detail there, a string when
the framework refused the call — and must not require `status` to be an integer, because the two framework paths
disagree on that. This is a defect in the framework's surface, not a convention worth copying: write `1`/`0` as
integers, and do not add a third spelling of your own.

Leave both keys at their shipped values. Neither one renames anything your controller writes — those bodies are
literal — only the base class's own refusals, so changing them produces a third spelling of the same failure
rather than a consistent rename.

The **kind** of failure is the HTTP status code, and never a second tier in the body. The two must agree: `1` with
a 2xx, `0` with a 4xx or 5xx. Proxies, APM, monitoring and retry libraries read the status line and are blind to
the body, so a failure answered with `200` is invisible to every one of them.

The `-1` tier is retired. It is not emitted anywhere in the framework, and a client must not branch on it.

The reason this is a contract and not a preference: the three-tier `status` this framework once documented was
unlearnable as written and disagreed with itself across the library, the framework and all four shipped
controllers — a field duplicating `status`, the reserved `error` key reused for a message, two names for the
payload wrapper, three value shapes under one key, HTTP codes that did not track the body. The single binary tier
plus the HTTP code is what replaced it.

### Change a response by adding, never by reshaping

This framework does **not** put a version in the URL. There is no version segment in the routing convention and no
configuration key that introduces one, so a client has nothing to pin; the discipline has to be in what you change.

That is why the list envelope keeps its extra data as siblings:

```php
$this->response([
    'status'   => 1,
    'response' => ['invoices' => $rows, 'total' => $total, 'filtered' => $filtered],
], REST_Controller::HTTP_OK);
```

A later addition joins as another sibling key, so an existing client that reads `invoices` keeps working. A rename,
a nested move or a type change is a breaking change, and the framework itself treats its own this way: when the
disclosed error envelope was reshaped and the `-1` tier retired, both landed in a release note —
`system/docs/upgrading/2.3.0.md` — with the customer-facing consequence spelled out and a command to find the
affected code:

```bash
grep -rn "'status' *=> *-1" application/
grep -rn -B2 -A2 "'status' *=> *0" application/ | grep -n "HTTP_OK"
```

The matching convention for a project is the same file: a behaviour change that a client can observe belongs in
the project's own upgrade note, with the grep that finds the callers. And note which clients hurt most when one is
missed: a mobile app cannot be redeployed with the API, so an unannounced break strands every installed copy.

### Paginate from one helper, and finish the sort

```php
$p = $this->build_list_params(default_order_by: 'create_date', default_order: 'DESC', default_limit: 25);
// ['page' => int, 'limit' => int, 'search' => string, 'order' => 'ASC'|'DESC', 'order_by' => string]
```

It reads `page`, `limit`, `search_query`, `order`, `order_by` from the query string and falls back instead of
erroring: a non-numeric page becomes `1`, an order other than `ASC` or `DESC` becomes the default.

Two things it deliberately does **not** do, and both are yours:

- **It does not cap `limit`.** A caller can ask for every row in the table. Cap it in the controller before it
  reaches the model.
- **It does not validate `order_by`.** The helper's own contract says so: the column is a raw SQL fragment.
  Validate it against an allow-list with `mgr_build_order_by()`, which returns `null` — not a substituted default —
  for a column outside the list, so check for `null`.

The rows carry `total` (ignores the search) and `filtered` (what the search matched) as siblings. Keep them:
a client drawing "1-25 of 4,312" needs both, and `filtered` is what tells it whether the search narrowed anything.

**Append a unique column to the sort unless it already leads.** Rows tied on the sort value have no defined order
between pages, so a row can appear on two pages or on none. `create_date DESC, id DESC` is stable;
`create_date DESC` alone is not.

### Make a write survive a retry

A `POST` is not idempotent, and nothing in the request envelope makes it so: there is no idempotency key in the
framework's contract. Safety is therefore built into the write, one of three ways:

1. **A unique key in the schema** makes the duplicate impossible. Declare it at the column (`unique: true`) or as a
   composite index — that is the cheapest and the only one that also protects against two different clients.
2. **A single-statement upsert** when the row already exists: `upsert_atomic()` on PostgreSQL, `replace()` where
   the engine supports it. The read-then-write variants (the plain `upsert()`, `upsert_where()`, `replace_pk()`)
   are safe only when one request owns the row, because two racing callers can both find nothing and both insert.
3. **A compare-and-set on the write itself.** When the operation is a state transition — claim this, pay this,
   send this once — put the current state in the `$where` and require the count. The count is read inside the
   model: `affected_rows()` is `protected`, so a controller never sees it.

```php
// in the model
public function claim(int $id, string $now): bool
{
    return $this->update_where(['used_at' => $now], ['used_at' => null, 'id' => $id])
        && $this->affected_rows() === 1;
}
```

The controller gets a `bool` and answers `409` when it is `false`: the second caller matched zero rows, so nothing
was sent twice. `update_where()` alone answers `true` on zero matches, which is exactly the trap this pattern
closes. The count is only meaningful right after an update or delete that returned `true`, and it counts rows
changed on MySQL and MariaDB but rows matched on PostgreSQL.

A retry must never widen the effect of the original call. When a multi-step write cannot be atomic, the sample's
own design note takes the same position: bound the damage so a retry leaves a subset of what was asked, never more.

### Keep these out of an endpoint

- **Framework internals.** Class, file and line belong in the log, never in a body. Unless details are disclosed —
  the handler's own test, which is CLI or `display_errors` on, never `ENVIRONMENT` — the framework answers
  nothing but `{status: 0, message: 'An unexpected error occurred.'}`, and a controller must not undo that by
  leaking `$e->getMessage()`. With details on, the same handler emits `error` as an **object** holding the class,
  file and line, which is the other reason a client has to accept `error` in both shapes.
- **SQL text.** A query that fails under `db_debug` reaches the handler with the executed statement, and it is
  shown only where internals are disclosed. That is a diagnostic for the developer, and it must not be relayed to
  a client by a controller's own body.
- **The API key.** A logged request stores the matched key row's id, never the key itself, and the same rule
  applies to anything you add: an identifier, not the credential.
- **Secrets in the request log.** A reset code, a current password, a device token: declare the name in the
  endpoint's `log_protect` so the log keeps the name and drops the value.
- **A password field in any response.** Not in the payload, not inside `error`, not in a debug block.
- **A success payload on a failure, and `response` together with `error`.**
- **A bare scalar as `response`,** a boolean `status`, or a body without `status`.
- **A hand-rolled `echo json_encode(...)`.** It skips content negotiation, skips the exit and produces a second
  envelope nobody maintains.

## How to check it works

Read the contract off a live instance rather than a document. Four requests prove it:

1. **The success shape.** `status` is the integer `1`, the payload is an object under `response`, and the HTTP
   status is 2xx.
2. **The failure shape.** A request with a missing field answers `status` `0` and a 4xx; the same request with the
   header removed answers `403` with `{status: false, error: "Invalid API key "}` — and a controller that declares
   a gate answers `401` with `{status: 0, message: "..."}` instead. Both are the framework's own body, and the
   difference between them is the point.
3. **Pagination stability.** Request page 1 and page 2 with a sort that is not unique, then again with a unique
   column appended. The first pair can repeat a row between pages; the second pair cannot. That comparison is the
   check.
4. **Retry safety.** Send the same create request twice with the same unique value and confirm the second answer is
   a conflict or an update — never a second row.

Two greps over a project find the two classic defects before a client does:

```bash
grep -rn "json_encode" application/modules/*/controllers/api/     # a hand-rolled envelope
grep -rn "getMessage()" application/modules/*/controllers/api/    # a leaked exception message
```

## Common errors

| What you see | Why it happens | What to change |
|---|---|---|
| a client retried and created two rows | the write is not idempotent | a unique key, an atomic upsert, or a compare-and-set |
| the same row on two pages | the sort has ties | append a unique column to the order |
| one request returned the whole table | `build_list_params()` does not cap `limit` | cap it in the controller |
| a sort column from the request reached the query | `order_by` is a raw fragment | validate it with `mgr_build_order_by()` |
| `total` and `filtered` are always equal | the search was applied to both counts | `total` ignores the search |
| a client broke on a new field | an existing key changed shape | add a sibling key instead |
| a client on an installed mobile build broke on upgrade | a response changed with no upgrade note | document it in the project's upgrade note, with the grep |
| a failure with HTTP 200 | the code was not passed to `response()` | pass the matching constant |
| a client branched on `status === -1` and stopped matching | the tier is retired | branch on `1` / `0` and the HTTP code |
| the log holds a password | the name is not protected | add it to `log_protect` |

## Next

[REST endpoints](/docs/guides/rest-endpoints) is the mechanics these practices assume, [authentication](/docs/guides/auth)
is where the caller comes from, and [models and database access](/docs/guides/models) is where the compare-and-set
and the upserts live. The error contract's full record — what was in scope, what was decided and why, and what
remains open — is `framework/docs/design/05-rest-error-contract/`, with the client-visible consequences in
`system/docs/upgrading/2.3.0.md`.
