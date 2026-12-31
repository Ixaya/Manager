---
name: mgr-rest-controller
description: Use when creating or editing a REST API endpoint (controllers under modules/*/controllers/api/), handling API authentication, or returning JSON responses in this codebase. Teaches the APP_Rest_Controller conventions — auth_override ordering, group/level gating, response envelope — instead of vanilla CI3 controllers or hand-rolled JSON output.
---

# Manager REST Controllers (APP_Rest_Controller)

> **Prerequisite:** this skill assumes `mgr-code-style` is loaded — invoke it
> before writing any code. It owns naming, typing, PHPDoc, and the comments
> policy; this skill only covers REST endpoints and API auth.

API endpoints extend `APP_Rest_Controller` (alias chain: `MGR_Rest_Controller`
→ `REST_Controller`, a CI3 REST library fork). Auth, HTTP-verb routing, and
output formatting are handled by the base — never `echo json_encode()` or
check API keys by hand.

Source of truth (only read if something here is insufficient):
- `vendor/ixaya/manager/system/core/MGR_Rest_Controller.php` — auth gating,
  helpers
- `vendor/ixaya/manager/system/third_party/REST_Controller.php` — key
  validation, response(), HTTP constants
- `vendor/ixaya/manager/system/package/config/rest.php` — REST config (header
  name, key table…)
- `vendor/ixaya/manager/system/package/models/Rest_key_model.php` — API key
  issuance/lifecycle
- `vendor/ixaya/manager/system/package/models/Rest_user_group.php` —
  `validate_group()` / `get_highest_level()`'s real implementation
- `vendor/ixaya/manager/system/libraries/MGR_Permission_lib.php` — how a
  `permission` slug resolves
- `vendor/ixaya/manager/system/core/MGR/Exceptions.php` — content-negotiated
  error rendering
- `application/core/APP_Rest_Controller.php`,
  `application/core/APP_API_Model.php` — app aliases
- Canonical example:
  `vendor/ixaya/manager/sample/application/modules/admin/controllers/api/Sysusers.php`
  (newer than controllers already in `application/`)

`REST_Controller` extends `MY_Controller`, so API controllers inherit
the framework controller helpers too — `upload_image()`, `upload_file()`,
`put_file()`, `get_file_base64()`, `display_file()`, `display_image()`. They are `protected`:
call them as `$this->…` from your own actions.

## Placement and routing

File: `application/modules/{module}/controllers/api/{Name}.php` — reached at
`/{module}/api/{name}/{method}`. Method names are `{action}_{http_verb}`:

```
index_get      GET  /module/api/name
show_get       GET  /module/api/name/show?id=1
create_post    POST /module/api/name/create
update_post    POST /module/api/name/update
delete_post    POST /module/api/name/delete
```

The codebase convention is GET for reads and POST for everything else (not
PUT/DELETE verbs).

**Controller class names are plural** (`Examples`, `Cards`, `Suppliers`) —
never the model's own singular name: a `Card` model and a `Card` controller
in the same module is a same-name class collision, not just a style miss.

## Response language

A caller picks the language of Ion Auth and other framework messages with the
`X-Language` header (a name listed in `MGR_LANGUAGES`, such as `spanish`);
anything else is ignored. `REST_LANGUAGE` pins the REST controller's own
messages; unset, they follow the header too (a locale a project adds to
`MGR_LANGUAGES` then needs its own `rest_controller_lang.php`). A cross-origin
frontend must have `X-Language` in `REST_ALLOWED_CORS_HEADERS` when it
overrides that list.
Resolution and the override seam: `mgr-web-controllers` ("Request language").

## Authentication

By default every request must carry a valid API key in the `X-API-KEY` header
(config `rest_key_name`), checked against the keys table **in the
constructor**. A valid key sets `$this->_apiuser`, and `MGR_Rest_Controller`
then populates:

- `$this->user_id` — the key's user
- `$this->logged_in_level` — highest Ion Auth group level of that user
- stamps `last_api_date` / `last_api_os` on the `user` row

Keys, logging and `$this->rest->db` use `rest_database_group` (`rest.php`,
default `''`: the main handle Models and Ion Auth share; any group name, even
`'default'`, opens a separate session). To serve REST from another handle,
override `_load_rest_database()`. `rest_time_zone` (`MGR_REST_TIME_ZONE`)
takes a zone identifier, never an offset.

**What `api_log` records of the key.** A logged request writes the matched key
row's `user_key.id` to `api_log.key_id` and `''` to `api_log.api_key`, never the
key. `key_id` is `NULL` when no key row identified
the caller: no key, an unknown or revoked key (see "Issuing API keys"), or an
`auth_override` other than `'allow'`, which skips the key lookup. It has the type
of `user_key.id`, so `api_log.key_id = user_key.id` joins without a cast on any
engine; the caller is `user_key.user_id`. Run `migrate` before serving traffic on
a release that ships `Manager_api_log_v2`, since every logged insert names
`key_id`. A project with its own `rest_logs_table` adds the column (nullable,
same type as `user_key.id`) and an index if it queries the log by key; the
package adds none, and never rewrites existing rows. To change what a row
records, override `_log_key_columns(): array` in `APP_Rest_Controller` (default
`['api_key' => '', 'key_id' => …]`; keep `api_key`, which is `NOT NULL`), never
by writing to the log table from an action. The limits table
(`rest_enable_limits`) is separate and keyed by the key itself.

**What `api_log` records of the parameters.** `api_log.params` holds the
request's parameters (the `rest_logs_params_mode` sources, `get,post` by
default) as JSON, with the value of every protected name replaced by `***`. A
name matches without regard to case, at any depth of a nested payload (an
object, a list of objects, a form array), and its whole value is replaced
whatever it holds (`''`, `null`, `0`, an array). Only names present in the
request are marked. Integer list indexes are walked into, never matched. The
marker is fixed, and rows written before a name was protected are not rewritten.

The protected names are the union of four layers. Each only adds: none removes a
name another lists.

1. **The floor**: the configured `rest_key_name`, `authorization` and `cookie`.
   It is code, not config, so a project's `rest.php` cannot drop it. Extend it in
   `APP_Rest_Controller`, which is also where to protect any other field the API
   key can arrive in:

   ```php
   protected function _log_protected_floor(): array
   {
       return [...parent::_log_protected_floor(), 'x-device-token'];
   }
   ```

2. **The project list**, `rest_logs_params_protected` (env
   `REST_LOGS_PARAMS_PROTECTED`, default `password`): names every endpoint of the
   application shares. The env value replaces the default rather than extending it.
3. **`$this->methods['*']['log_protect']`**: names for every action of one
   controller.
4. **`$this->methods[<controller method>]['log_protect']`**: names for one action,
   keyed like `auth_override` and `group_methods` by the method that runs
   (`{segment}_{verb}`, or `index_{verb}` when the action does not exist). Only
   `'*'` and that key are read, not the deprecated `methods['index']` shapes.

Layers 3 and 4 take a string or a list. They belong in `$this->methods` with the
other `REST_Controller` switches, not in `$this->group_methods`, set in the
constructor before `parent::__construct()`:

```php
public function __construct()
{
    $this->methods['*']['log_protect'] = 'email';                              // every action of this controller
    $this->methods['password_post']['log_protect'] = ['old_password', 'code']; // this action only
    parent::__construct();
}
```

Declare a name where it is sensitive instead of listing it globally: `email` in
the project list is redacted on every endpoint, in `log_protect` only on the ones
that take it. A secret an endpoint takes under a name the floor and the project
list do not cover (a reset code, a current password, a token) belongs in that
controller's `log_protect`. It is the sibling of the `log` switch
(`$this->methods['x_post']['log'] = false` stops logging an action), but `log`
reads the method key only, with no `'*'`.

Request headers are logged too when `rest_logs_params_mode` is `[]` (log all) or
lists `head`, and are redacted by the same rule. A request that `REST_Controller`
rejects before the action (an invalid key, a key without access) is logged and
redacted the same way, with `log_protect` resolved for the method the URL names.

If the prompt doesn't specify, the endpoint is **authenticated** — that's the
default and it needs no configuration:

```php
class Report extends APP_Rest_Controller
{
    public function __construct()
    {
        parent::__construct(); // API key required — nothing to set
    }
}
```

`auth_override = 'none'` is only for endpoints that are *intentionally* public
(login, registration, device pairing) — see `references/public-endpoint.md`.

### Rule 1 — auth overrides go BEFORE parent::__construct()

The parent constructor runs the key check immediately; overrides set after it
are dead code.

```php
class Login extends APP_Rest_Controller
{
    public function __construct()
    {
        $this->methods['*']['auth_override'] = 'none'; // intentionally public — BEFORE parent
        parent::__construct();
    }
}
```

`auth_override` values: `'none'`, `'allow'`, `'basic'`, `'digest'`,
`'session'`, `'whitelist'`. Scope per method with the key of the controller
method that runs, `{segment}_{verb}` — the same key `group_methods` uses:
`$this->methods['index_get']['auth_override'] = 'none';`. The key follows the
dispatch, not the raw URL: `/users.json` resolves to `users_get`, and `/123`
to `index_get` when `123_get` doesn't exist.

The older shapes `methods['index']` and `methods['index']['get']` still work
but are deprecated. They match the suffix-stripped URL segment, so
`methods['index']` covers `/` and `/index` but not `/123`. When both shapes
are set for a request, the resolved key wins.

**`'none'` vs `'allow'`.** Both make the endpoint public; only `'allow'` still
identifies the caller. `'none'` skips the key lookup entirely — `$_apiuser` is
never set, so `process_api_user()` never runs and `user_id` /
`logged_in_level` stay empty. `'allow'` reads `X-API-KEY` and looks it up: an
absent, unknown or revoked key still passes as anonymous, but a valid one
populates `user_id`, `logged_in_level` and the `last_api_date` stamp. Use
`'allow'` for one endpoint that serves anonymous callers and personalizes for
authenticated ones, instead of shipping a public endpoint plus an
authenticated twin.

### Rule 2 — permission gating via group_methods

`_remap()` checks these before any action runs, responding 401 to **any**
caller who doesn't satisfy them — identified or not.

```php
public function __construct()
{
    $this->group_methods['*']['level'] = LEVEL_ADMIN;      // min Ion Auth group level
    // $this->group_methods['*']['group'] = GROUP_ADMIN;   // or named group
    // $this->group_methods['delete_post']['level'] = LEVEL_ADMIN; // per segment_verb
    parent::__construct();
}
```

Per-method keys resolve like `auth_override`'s: to the method that runs, so
`/locked.json` and (for `index_get`) `/123` hit the same entry as `/locked`.

If both `level` and `group` are set, passing **either** grants access.
Constants (`LEVEL_ADMIN` = 10, `GROUP_ADMIN` = 'admin', `GROUP_ADMIN_ID`,
`GROUP_MEMBER_ID`, …) live in `application/config/constants.php`.

**`permission` — a slug `permission_lib` decides.** An entry may declare a
string `permission`, per method or under `'*'`. The route then asks
`permission_lib` (see mgr-helpers-libraries) instead of running the plain
gate, and the same entry's `level` / `group` apply, with the either-axis
rule, only when no provider decides:

```php
$this->group_methods['*']['permission'] = 'reports.view';
$this->group_methods['*']['level'] = LEVEL_ADMIN; // only when no provider decides
```

Two entries answer 401 and log `error`: a `permission` no provider decides
on an entry with neither `level` nor `group` (logged for an identified
caller only), and a `permission` that is not a string (a list, an int).

Each key falls back to `'*'` independently: overriding `level` alone still
inherits `'*'`'s `group` and `permission`. A `null` falls back like an
absent key, and for `permission` so do `''` and `[]`. Three values opt a
method out of their own axis only — `level = 0`, `group = 'none'`,
`permission = 'none'` — so `none` is never a usable slug. Under a `'*'`
`permission`, a method declaring only `level = 0` and `group = 'none'`
still goes through `permission_lib`, and is denied unless a provider allows
it; add `permission = 'none'` for the plain gate. Pair the off-values with
`auth_override` (Rule 1) to also drop the key requirement.

Manual checks inside a method: `$this->validate_level($level)`,
`$this->validate_group($group)`, `$this->validate_access($level, $group)`.

### Rule 3 — load libraries in the method that uses them

The constructor runs on every request to the controller; loading libraries
there taxes endpoints that don't need them. Load libraries AND models at point
of use.

```php
public function report_get()
{
    $this->load->library('async_exec_lib'); // here, not in __construct
}
```

### Issuing API keys (login/registration/device-pairing endpoints)

Clients obtain their `X-API-KEY` through `Rest_key_model` — never write to the
key table directly. Typical flow after `$this->ion_auth->login()` succeeds:

```php
$this->load->model('rest_key_model');
$key = $this->rest_key_model->get_user_key($user_id, $device_uuid);  // newest usable key, or a newly issued one
if (empty($key)) {
    $key = $this->rest_key_model->add_key(['user_id' => $user_id], $level, true, $device_uuid);
}
// also available: regenerate_key($old_key), suspend_key($key),
//                 set_key_level($key, $level), delete_key($key), delete_user_key($user_id)
```

A key is revoked, and answers as an unknown key, while its `level` is 0 or
its `activated` column is 0 (`suspend_key()` sets both; NULL counts as
active), while its user is deactivated, and once its user row is gone.
`set_key_level()` alone does not restore a suspended key, since `activated`
stays 0. New keys are stored with `activated = 1`, so a project key table
needs that column. Deactivation keeps the key, so reactivating the user
restores it; Ion Auth's `delete_user()` deletes the user's keys.
`regenerate_key()` issues the new key to the same user and device, at the old
key's level, and suspends the old one. `get_user_key()` returns the newest
usable key and issues one when none is left, so a suspended key does not block
a user who can log in; to cut off a user, deactivate them.

Password reset goes through `$this->ion_auth->reset_password_with_code()`,
never a path reachable with an identity alone (rules: mgr-auth).

## Request input

```php
$this->get('key')      // query string        $this->post('key')   // form/JSON body
$this->put('key')      $this->delete('key')   $this->query('key')  // any of the above
// all support ($key = null) to fetch everything, and an $xss_clean flag
```

Pagination/search params, validated with sane fallbacks:

```php
$p = $this->build_list_params(default_order_by: 'id', default_order: 'ASC', default_limit: 10);
// => ['page' => int, 'limit' => int, 'search' => string, 'order' => 'ASC'|'DESC', 'order_by' => string]
// reads GET params: page, limit, search_query, order, order_by
```

Client platform: `$this->get_platform()` (0 web / 1 iOS / 2 Android),
`$this->add_agent_data($data)` adds `os_kind` + `user_agent` to a write
payload.

## Responses

`$this->response($data, $http_code)` serializes (JSON by default) and
**exits** — code after it never runs, so a guard clause needs neither
`return` nor `else`: `if (!$valid) { $this->response(...); }`, then the rest
of the method unindented.

Envelope: `status` answers only "did the request do what was asked?" —
`1`/`0` as **integers**, not JSON booleans; the kind of failure is the HTTP
code, never a second tier in the body. `message` = human text; `response` =
success payload, always an object/array — wrap a single value under a named
key (`['id' => $new_id]`), never a bare scalar or bool:

```php
$this->response(['status' => 1, 'message' => 'User created successfully.', 'response' => ['id' => $new_id]], REST_Controller::HTTP_OK);
// validation / missing input
$this->response(['status' => 0, 'message' => 'No data provided, please try again.'], REST_Controller::HTTP_BAD_REQUEST);
// resource not found
$this->response(['status' => 0, 'message' => 'The user ID not found.'], REST_Controller::HTTP_NOT_FOUND);
// validation failure with structured detail the frontend needs to act on
$this->response(['status' => 0, 'message' => 'Some fields are invalid.', 'error' => ['fields' => ['email', 'password']]], REST_Controller::HTTP_BAD_REQUEST);
// auth failure (emitted by the framework): ['status' => 0, 'message' => 'User not authorized'] + HTTP 401 (text follows the response language)
// missing or invalid key (emitted by REST_Controller): ['status' => false, 'error' => 'Invalid API key …'] + HTTP 403
```

Match the HTTP code to the failure with the `REST_Controller::HTTP_*`
constants (`HTTP_OK`, `HTTP_BAD_REQUEST`, `HTTP_NOT_FOUND`,
`HTTP_UNAUTHORIZED`, `HTTP_INTERNAL_SERVER_ERROR`, …), never bare ints.

**`status` and the HTTP class must agree** — `1` with a 2xx, `0` with a 4xx or
5xx. Everything below the envelope (proxies, APM, monitoring, retry libraries)
reads the status line and is blind to the body, so a failure answered with
HTTP 200 is invisible to all of them.

A `-1` tier for framework/exception errors is **retired**; don't emit it or
branch on it.

**A list response** keeps the rows under a descriptive key, with `total`
(ignores the search) and `filtered` (what it matched) as snake_case siblings
in `response`: `['users' => $rows, 'total' => $total, 'filtered' => $filtered]`.
Extra data later joins as another sibling, so existing keys never reshape.

**`error` — a controller's own space for production-safe failure detail.**
Optional, an object, present only when a failure needs to hand the frontend
more than free text can carry — which fields failed validation, which record
conflicted. Populate it only with data you deliberately chose to expose: it
is exactly as safe in production as `message`. Never put framework internals
(`class`/`file`/`line`) in it, and don't invent shapes an endpoint doesn't
need. `error` and `response` are mutually exclusive on one body.

### Uncaught errors already return JSON

`MGR_Exceptions` renders uncaught exceptions, PHP errors and 404s as JSON, a
5xx always as HTTP 500 with the detail logged. Outside `local`
(`should_disclose_details()` false — `display_errors` off, not `ENVIRONMENT`)
the body is only `{status: 0, message: 'An unexpected error occurred.'}`;
`local` adds a framework-built internals `error` object. 4xx is never
suppressed. A controller-*constructor* exception or a true fatal returns a
body-less 500 in production. Full shapes: `references/error-rendering.md`.

**Only catch a throwable you expect and can recover from** (a friendlier
message, cleanup, a specific HTTP code). Trace the call chain first: if
nothing in it can throw, a `try/catch` reimplements a worse dispatch
boundary — leaking `$e->getMessage()`, skipping the disclosure gate, merging
business failures with real exceptions. When something genuinely can throw,
catch `Exception`, respond with the specific code, and log with
`mgr_process_exception($e)`. CLI-visible logging inside API code:
`$this->print_log($object)` (timestamped, class-tagged).

**Tracing for `throw` is not tracing for failure.** A `?array`/`?int`/`bool`
return signals failure itself — `null` from `count_all()`/`get_all*` is a
failed query, `false` from Ion Auth `update()`/`activate()` a failed write.
Unchecked, a real failure answers `status: 1` HTTP 200. Check it and respond
`status: 0` with the matching code. The one departure: on a payload of
several independent values (a dashboard of counts), one `null` may flow
through so the rest still renders — say so in a comment at the call site.

### Response caching (expensive list endpoints)

Key the cache on the `build_list_params()` output with `mgr_cache_key()`,
answer a hit directly, and save the built response on a miss — the pattern is
in `references/full-example.md`. TTLs, serialization and the bypass-IP
behaviour are in mgr-cache-websockets; the response must still be correct
when the cache misses.

## API models

Models that need to know the calling user extend `APP_Api_Model` (a `MY_Model`
with `public $user_id`; see mgr-models for the model API itself). Wire them
with:

```php
$this->setup_model('billing/invoice', 'invoice');
// loads the model if needed and injects $this->user_id when the model is an API model
```

Plain `$this->load->model('module/name')` is fine for models that don't need
user context.

## Full example

Building a controller from scratch: `references/full-example.md`.

## Anti-patterns

```php
// WRONG — override after parent: key check already ran, endpoint stays locked
public function __construct()
{
    parent::__construct();
    $this->methods['*']['auth_override'] = 'none';
}

// WRONG — hand-rolled output: skips content negotiation and doesn't exit
echo json_encode(['ok' => true]);

// WRONG — bare status code and ad-hoc envelope
$this->response(['success' => true], 200);

// WRONG — nothing here can throw (count_all() returns ?int, never throws);
// this only reimplements a worse version of what the dispatch boundary
// already provides for free
try {
    $count = $this->user->count_all();
    $this->response(['status' => 1, 'response' => ['count' => $count]], REST_Controller::HTTP_OK);
} catch (Exception $e) {
    $this->response(['status' => 0, 'message' => $e->getMessage()], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
}

// RIGHT — no try/catch needed, but the nullable return still needs its own
// check: count_all() signals a failed query with null, not an exception
$count = $this->user->count_all();
if ($count === null) {
    $this->response(['status' => 0, 'message' => 'Failed to load dashboard data.'], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
}
$this->response(['status' => 1, 'response' => ['count' => $count]], REST_Controller::HTTP_OK);

// RIGHT
$this->methods['*']['auth_override'] = 'none';   // BEFORE parent::__construct()
$this->response(['status' => 1, 'response' => $data], REST_Controller::HTTP_OK);
```
