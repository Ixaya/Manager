---
title: "REST endpoints"
description: "Controllers under controllers/api/, an API key checked before your code runs, permission gating by group, and one response envelope for every answer."
lang: en
nav_label: "REST endpoints"
order: 4
group: guides
minutes: 22
---

# REST endpoints

An endpoint extends `APP_Rest_Controller` and answers through one envelope, so authentication, HTTP-verb routing,
content negotiation and the shape of a failure are decided once instead of in each action.

## When to use this

Use it for anything a client other than a browser session calls: a mobile app, a dashboard, a partner
integration, a browser page reading JSON. It is also the right home for a small in-page endpoint that today might
be a JSON response from a web controller.

It is not the place for pages — those are [pages and forms](/docs/guides/pages-and-forms) — and not for a shell
command, which is [CLI and modules](/docs/guides/cli-and-modules).

## Steps

### Place the file where routing expects it

```
application/modules/{module}/controllers/api/{Name}.php
```

reached at `/{module}/api/{name}/{method}`. The `api` path segment is what makes it an endpoint instead of a page.

Actions are named `{action}_{http_verb}`:

```
index_get       GET  /billing/api/invoices
show_get        GET  /billing/api/invoices/show?id=1
create_post     POST /billing/api/invoices/create
update_post     POST /billing/api/invoices/update
delete_post     POST /billing/api/invoices/delete
```

Reads are `GET`; everything that changes something is `POST`. `PUT` and `DELETE` verbs are not used.

Name the controller in the plural — `Invoices`, not `Invoice`. A `Invoice` model and an `Invoice` controller in the
same module are two classes with one name, which is a collision, not a style preference.

### Let the base class check the key

```php
class Invoices extends APP_Rest_Controller
{
    public function __construct()
    {
        parent::__construct();   // the key check runs here
    }

    public function index_get(): void
    {
        // ...
    }
}
```

By default every request must carry a valid key in the `X-API-KEY` header, checked against the keys table inside
the constructor. That single step also fills in the caller: `$this->user_id` is the key's user and
`$this->logged_in_level` its highest group level, and the user row gets `last_api_date` stamped.

The first credential comes from the one-shot claim on a fresh install:

```bash
bin/cli_run.sh manager/tools/claim_admin
```

It prints an identity and a generated password once, and only while the seeded admin still carries its factory
hash. Keep it in a gitignored file. Never seed a user or a key with raw SQL, and never write the factory password
into a document.

Clients then get their own key from the model that owns the key table — never by inserting into it:

```php
$this->load->model('rest_key_model');
$key = $this->rest_key_model->get_user_key($user_id, $device_uuid);   // newest usable key, or a new one
if (empty($key)) {
    $key = $this->rest_key_model->add_key(['user_id' => $user_id], $level, true, $device_uuid);
}
```

### Make an endpoint public on purpose, before the parent call

```php
public function __construct()
{
    $this->methods['*']['auth_override'] = 'none';   // BEFORE parent::__construct()
    parent::__construct();
}
```

The order is the whole rule. The parent constructor detects the key and reads the override, so an override set
after it is dead code and the endpoint stays locked. Scope it to one action with the key of the method that runs:
`$this->methods['index_get']['auth_override'] = 'none';`.

Two values make an endpoint public, and they are not the same thing:

- **`'none'`** skips the key lookup entirely. Nothing is identified, so `user_id` and `logged_in_level` stay empty.
- **`'allow'`** still reads and looks up the header. An absent, unknown or revoked key passes as anonymous, but a
  valid one identifies the caller.

Use `'allow'` for one endpoint that serves anonymous callers and personalizes for signed-in ones, instead of
shipping a public endpoint and an authenticated twin.

Login, registration and device pairing are the only legitimate `'none'` endpoints. Password reset goes through the
library's own code-based redemption, never through a path reachable with an email alone.

### Gate by group or level

```php
public function __construct()
{
    $this->group_methods['*']['level'] = LEVEL_ADMIN;   // minimum group level
    // $this->group_methods['*']['group'] = GROUP_ADMIN; // or a named group
    parent::__construct();
}
```

The check runs before the action and before the key is enforced, so a controller that declares it answers `401`
first — including to a caller with no key at all: `validate_group()` fails closed when nothing has identified the
caller, and `logged_in_level` stays empty without a key. A gated controller therefore never emits the `403` of the
previous section; its first answer is always the gate's own `401`.
If both `level` and `group` are set, either one grants access — the gate refuses only when both fail. A per-method
entry inherits the `'*'` entry it does not override, so overriding `level` alone keeps the shared `group`;
`level = 0` and `group = 'none'` are the two values that opt out completely.

Inside an action the same checks are available as `$this->validate_level()`, `$this->validate_group()` and
`$this->validate_access()`.

### Load libraries where you use them

The constructor runs on every request to the controller. A library or model loaded there is loaded for actions
that never touch it, so load at the point of use:

```php
public function report_get(): void
{
    $this->load->library('async_exec_lib');
}
```

### Read the request through the controller

```php
$this->get('key')       // query string
$this->post('key')      // form or JSON body
$this->put('key')
$this->delete('key')
$this->query('key')     // any of the above
```

Each accepts `null` to fetch everything, and a second flag to clean the value.

List parameters come from one helper, with fallbacks instead of errors:

```php
$p = $this->build_list_params(default_order_by: 'id', default_order: 'ASC', default_limit: 10);
// ['page' => int, 'limit' => int, 'search' => string, 'order' => 'ASC'|'DESC', 'order_by' => string]
```

It reads `page`, `limit`, `search_query`, `order` and `order_by` from the query string. `$this->get_platform()`
returns `0` web, `1` iOS or `2` Android for a caller that has to be told apart.

### Answer with `response()`

```php
$this->response(['status' => 1, 'message' => 'Invoice created.', 'response' => ['id' => $new_id]], REST_Controller::HTTP_OK);
```

`response()` serializes, sends and **exits**, so code after it never runs and a guard clause needs no `return`:

```php
if ($folio === '') {
    $this->response(['status' => 0, 'message' => 'No data provided, please try again.'], REST_Controller::HTTP_BAD_REQUEST);
}

// the rest of the method, unindented
```

Four rules make the envelope predictable:

- **`status` answers one question: did the request do what was asked?** `1` or `0`, as integers. The *kind* of
  failure is the HTTP code, never a second tier in the body. The old `-1` tier is retired: do not emit it and do
  not branch on it.
- **`status` and the HTTP class must agree.** `1` with a 2xx, `0` with a 4xx or 5xx. Proxies, monitoring, APM and
  retry libraries read the status line and never the body, so a failure answered with `200` is invisible to all of
  them.
- **`response` is the success payload, always an object or an array.** Wrap a single value under a name —
  `['id' => $new_id]` — never a bare scalar or a boolean.
- **Use the constants**, `REST_Controller::HTTP_OK`, `HTTP_BAD_REQUEST`, `HTTP_NOT_FOUND`, `HTTP_UNAUTHORIZED`,
  `HTTP_INTERNAL_SERVER_ERROR` and the rest, rather than bare integers.

A list keeps its rows under a descriptive key, with `total` (ignores the search) and `filtered` (what the search
matched) as siblings:

```php
$this->response([
    'status'   => 1,
    'response' => ['invoices' => $rows, 'total' => $total, 'filtered' => $filtered],
], REST_Controller::HTTP_OK);
```

Anything extra joins as another sibling later, so existing keys never change shape.

`error` is the controller's own space for detail a client can act on — which fields failed, which record
conflicted. It is optional, it is an object, and it is exactly as safe in production as `message` because you chose
what goes in it. Never put framework internals (class, file, line) in it, and never send `error` and `response`
in the same body.

The key is shared with the framework. `rest_message_field_name` ships as `error`, so the rejections the base class
writes before your action runs put their **text** under the same name your controller uses for an object. A client
has to accept both shapes; [API practices](/docs/guides/api-practices) spells out which paths emit which.

### Do not catch what cannot throw

An uncaught exception already comes back as JSON: the framework's exception handler renders it and logs it,
answering `500` with nothing but `{status: 0, message: 'An unexpected error occurred.'}` — unless the client is
allowed to see internals. That permission is not the environment: the handler discloses detail on the CLI or
whenever `display_errors` is on, which is what the shipped `local` block turns on, and suppresses it otherwise.
`ENVIRONMENT` is not the signal, so a project that turns `display_errors` on elsewhere does disclose. A `4xx` is
never suppressed, in any environment.

So a `try/catch` around a call that cannot throw only reimplements a worse version of that: it leaks the raw
message to the client and skips the disclosure gate. The catch you do need is not for exceptions at all — it is
for the nullable returns that signal failure:

```php
$count = $this->invoice->count_all();
if ($count === null) {   // a failed query, not an empty table
    $this->response(['status' => 0, 'message' => 'Failed to load the dashboard.'], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
}
```

When something genuinely can throw, catch `Exception`, answer the specific code and log through
`mgr_process_exception($e)`.

### Keep secrets out of the request log

A logged request stores the messed parameters as JSON, with the value of every protected name replaced by `***` —
at any depth, whatever the value holds. The protected names are the union of four layers that only add: the
configured key header name, `authorization` and `cookie` as a floor in code; the project list
(`REST_LOGS_PARAMS_PROTECTED`, `password` by default); `$this->methods['*']['log_protect']` for a whole
controller; and `$this->methods['{method}_{verb}']['log_protect']` for one action.

Declare a secret where it is sensitive. A reset code, a current password or a device token belongs in that
controller's `log_protect`, set in the constructor before the parent call:

```php
$this->methods['password_post']['log_protect'] = ['old_password', 'code'];
```

## How to check it works

Three requests, in this order, because they prove three different things:

1. **With a valid key, the happy path:** `200` and `status: 1` with the payload under `response`.
2. **Without the header:** `403`, not `401`, with the framework's own body —
   `{"status":false,"error":"Invalid API key "}`. That body comes from the key check itself: it answers
   `HTTP_FORBIDDEN`, writes the text under `error` (the shipped `rest_message_field_name`) with `status` as the
   boolean `false`, and the trailing space is the empty key landing on the `%s` of the language line. This is the
   default case, because a new endpoint declares no gate. It is the framework refusing an unauthenticated call,
   not evidence that authentication works — which is why step 1 exists.
3. **With a valid key that does not clear the controller's gate:** `401`, written by the gate rather than by the
   key check — `{"status":0,"message":"User level not authorized"}` for `group_methods` with a `level`,
   `...User group not authorized...` with a `group`, and `...User not authorized...` when both axes are declared.
   The gate writes `status` and `message` literally instead of the configured field names, and `0` instead of
   `false`, so the two rejection paths do not share a body. A client that hardcodes one of them breaks on the other.

Then break something on purpose: pass a column that does not exist in `order_by` and confirm the answer is a `4xx`
with `status: 0`, not a `200` carrying an empty list. A failure that answers `200` is the defect this envelope
exists to prevent.

## Common errors

| What you see | Why it happens | What to change |
|---|---|---|
| every request is refused with `403` although the override is set | the override runs after `parent::__construct()` | move it before |
| a public endpoint still rejects a request | `auth_override` was scoped to a key that does not resolve | key it by the method that runs, `{action}_{verb}` |
| `user_id` is empty on a public endpoint | `'none'` skips the lookup | use `'allow'`, which identifies when a key is present |
| code after `response()` still executes | `response()` exits — the code was inside another branch | return early, or drop the `else` |
| the body says failure and the status line says `200` | the HTTP code was not passed | pass the matching constant |
| `success: true` in the body | an ad-hoc envelope | the keys are `status`, `message`, `response` |
| a bare string arrives where the client expects an object | a scalar was passed as `response` | wrap it: `['id' => $id]` |
| the raw exception message reaches a client | a `try/catch` around code that cannot throw | drop the catch, or answer the specific code and log |
| a non-empty response with an empty list | `null` was checked with `empty()` | compare with `=== null` |
| a password or token appears in the request log | the name is not protected | add it to the matching `log_protect` |
| `405` on a `PUT` or `DELETE` | only `GET` and `POST` are used | rename the action to `{action}_post` |

## Next

[API practices](/docs/guides/api-practices) takes the envelope further: versioning, pagination, idempotency and
what must never reach an endpoint. The model behind a list endpoint is
[models and database access](/docs/guides/models), and the authentication flow around the key lives in
[authentication](/docs/guides/auth). The shipped reference controller, action by action, is
`sample/application/modules/admin/controllers/api/Sysusers.php`.
