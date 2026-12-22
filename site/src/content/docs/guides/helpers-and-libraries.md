---
title: "Helpers and libraries"
description: "The utility functions and libraries the framework already ships, how to load them by name, and how to override one for a project."
lang: en
nav_label: "Helpers and libraries"
order: 6
group: guides
---

# Helpers and libraries

Before writing a formatting rule, an environment lookup, a file path or an upload handler, check what the package
already ships: helpers are global `mgr_*` functions, libraries are classes loaded by an unprefixed name, and both
resolve exactly like project code. Most of the utility work in an application is a call to something that exists.

## When to use this

Use this when a value comes from the environment, when a date or a time zone has to be normalized, when a file is
stored, served or detected, when a request value has to become a record id, when a query needs a function that works
on more than one database engine, or when an upload, a token, an email or a background command is on the path.

Use it also when a shipped library has to behave differently for one project or one module — that is an override, and
there is one sanctioned shape per scope.

Do not reach for it when the logic belongs to one model or one controller: a rule that reads two columns of the same
row is the model's. A helper is for something the whole application would otherwise duplicate.

## Steps

### 1. Look in the map before writing the function

Helpers live in `system/package/helpers/manager_{name}_helper.php`. The name in the middle is what you load.

| Helper | What it gives you |
|---|---|
| `manager_helper` | `mgr_provided()`, `mgr_generate_hash()`, `mgr_validate_id()`, `mgr_build_limit_page()`, `mgr_build_order_by()`, `mgr_cache_key()`, `mgr_process_exception()` |
| `manager_env_helper` | `mgr_env()` and the typed readers `mgr_env_bool/int/float/array/json` |
| `manager_time_helper` | `mgr_create_date_time()`, `mgr_format_date_time_iso()`, `mgr_format_date_time_sql()`, `mgr_to_unix()`, `mgr_get_date_option()` |
| `manager_timezone_helper` | `mgr_date_default_timezone_set()`, `mgr_get_now_date_time()`, `mgr_get_now_date_time_sql_format()`, `mgr_get_time_zone_offset()` |
| `manager_file_helper` | `mgr_file_path()`, `mgr_private_file_path()`, `mgr_version_suffix()`, `mgr_is_s3_path()`, `mgr_is_allowed_file_name()` |
| `manager_mime_helper` | `mgr_file_extension()`, `mgr_detect_mime_from_file()`, `mgr_detect_mime_from_data()` |
| `manager_db_driver` | `MgrDriver` and its `fromCI()`, `isMysqlFamily()`, `supportsUnsigned()` |
| `manager_db_function` | `MgrFunctionType`, `mgr_build_function()`, `mgr_build_field_select()`, `mgr_is_sql_identifier()` |

### 2. Load only what is not autoloaded

`sample/application/config/autoload.php` loads `manager_helper`, `manager_file_helper`, `manager_mime_helper`,
`manager_timezone_helper`, `manager_db_driver` and `manager_db_function` on every request; `manager_env_helper` is
required at boot by `public/index.php`. The rest are loaded by the name in the middle:

```php
$this->load->helper('manager_time');
```

The package resolves as a package path — `$autoload['packages'] = [MGRPATH . 'package']` in the same file — which is
why a shipped helper loads like one of the application's own.

### 3. Read configuration through `mgr_env()`

```php
$adapter = mgr_env('CACHE_ADAPTER', 'file');   // mgr_env($key, $default, $strict = true)
$debug   = mgr_env_bool('APP_DEBUG', false);
```

`mgr_env()` and its typed siblings are the only way configuration reaches code: never `getenv()` and never `$_ENV`.
Files under `system/package/config/` come in two shapes and the override differs. An array file such as `cache.php`
layers — put only the keys you change in a same-named file under `application/config/`, and the project wins per key.
A loose-variable file such as `lib_jwt.php` is included whole with no per-key merge, so the project file starts with
`include MGRPATH . 'config/lib_jwt.php';` and then sets only its own fields; `sample/application/config/lib_jwt.php`
is that shape.

### 4. Take request values through the shared checks

```php
$id = mgr_validate_id($this->input->get('id'));   // int >= 1, or null
if ($id === null) {
    $this->response(['status' => 0, 'message' => 'Invalid id.'], REST_Controller::HTTP_BAD_REQUEST);
}

[$limit, $offset] = mgr_build_limit_page($limit, $page);
$order_by = mgr_build_order_by($column, $direction, ['name', 'created_on']);
if ($order_by === null) {
    $this->response(['status' => 0, 'message' => 'Unsupported order.'], REST_Controller::HTTP_BAD_REQUEST);
}
```

`mgr_provided()` is the "has a usable value" test for a parameter: `null`, `''` and `[]` are absent, while `0`, `'0'`
and `false` are values the caller meant to send, which `empty()` would swallow. `mgr_validate_order_by()` is the same
allowed-column check on its own, for validating before the query is built.

### 5. Keep dates, paths and identifiers on the helper

```php
mgr_date_default_timezone_set('America/Mexico_City');
$now = mgr_get_now_date_time_sql_format('America/Mexico_City');   // 'Y-m-d H:i:s'
$key = mgr_generate_hash(32);
```

After boot, `mgr_date_default_timezone_set()` is the time zone call: it also re-sends the new offset to the cached
database handles, and a string that is not a zone identifier is logged and ignored rather than applied. Storage paths
come from `mgr_file_path()` and `mgr_private_file_path()`; `mgr_version_suffix()` returns `?v=<hex time>` for a link
to a file stored under a fixed name; `mgr_is_s3_path()` answers true only when `s3/` is the first segment of a storage
URI, so `media/s3/…` is a local path.

### 6. Write SQL that runs on the configured engine

```php
$driver = MgrDriver::fromCI($this->db->dbdriver, subdriver: $this->db->subdriver ?? null);
$unix   = mgr_build_function(MgrFunctionType::FromUnixtime, $driver, ['created_on']);

if (!$driver->isMysqlFamily()) {
    // engine-specific branch
}
```

`MgrFunctionType` covers the cross-engine functions — `FromUnixtime`, `ToUnixtime`, `Now`, `DateFormat`, `Round`,
`Coalesce`, `Count` and the rest — and `mgr_build_function()` renders the right SQL per engine.
`mgr_is_sql_identifier()` validates a column or `table.column` name from configuration before it reaches SQL.

### 7. Load a library by its unprefixed name

```php
$this->load->library('upload_lib');

$file = $this->upload_lib->upload_file('media/logos', null, 'userfile', null, true, $error);
```

The class in `system/package/libraries/` is a thin alias; the implementation is `MGR_Upload_lib` in `system/libraries/`,
which is where the signatures are. Load in the method that uses the library, not in the constructor.

| Library | What it is for |
|---|---|
| `async_exec_lib` | Fire-and-forget background execution of a controller URI |
| `upload_lib` | Uploads, generated files, thumbnails, serving and deleting a stored file |
| `attachment_lib` | Uploads tied to a database record, one row per model and name |
| `amazon_aws_lib` | Object storage: put, get, presigned URL, copy, delete |
| `jwt_lib` | `generate_token()` and `decode_token()`, keyed by config profile |
| `mailing_lib` | Themed email through the active transport profile |
| `websocket_lib` | The socket server and the signed client URL |

### 8. Override one the sanctioned way

A package helper function is wrapped in `if (!function_exists(...))`, so declaring the same function first wins.
Create `application/helpers/manager_file_helper.php`, declare only the function you are changing, and the package's
other functions still load. A `MY_manager_file_helper.php` file is never consulted here.

For a library, pick the scope. Application-wide, under a name of your own: a subclass of the `MGR_*` class, loaded by
that name. Project-wide, in place of the alias for every caller: the subclass named after the alias, which is what
`sample/application/libraries/Upload_lib.php` does — `class Upload_lib extends MGR_Upload_lib`, with the base file
required first. Per module: `application/modules/{module}/libraries/{Name}.php`, loaded from outside as
`{module}/{name}`; the sample's `Auth_mailing` extends `MGR_Mailing_lib` that way. Never a `MY_` file named after the
alias.

## How to check it works

Confirm the name exists before typing it:

```bash
grep -rn 'function mgr_build_limit_page' system/package/helpers/
```

One line comes back, `system/package/helpers/manager_helper.php`, and that path is the answer to "where does this
live". The same command with your override's name and `application/helpers/` shows your declaration in place of it.

An override is in force when your declaration comes first and the package copy still ships every function it defines:
a second `grep -c 'if (!function_exists'` over the package file shows the count unchanged. If the package function
still runs, your file is in the wrong place, not mis-declared.

## Common errors

| What you see | Why it happens | What to change |
|---|---|---|
| Your helper function never runs | It was declared in `MY_manager_{name}_helper.php`, a name the package helpers never take | Declare it in `application/helpers/manager_{name}_helper.php` |
| A library override is ignored | The file is `MY_`-prefixed and named after the alias | Name the class after the alias, or load it under your own name |
| An order-by column silently does nothing | `mgr_build_order_by()` returned `null` for a column outside the allowed list | Check for `null` and reject the request |
| Totals differ between environments | MySQL-only SQL in shared code | `MgrFunctionType` through `mgr_build_function()` |
| Times are off by the local offset | `date_default_timezone_set()` called after boot | `mgr_date_default_timezone_set()`, which also updates the database handles |
| A project config file breaks every other key | Loose-variable config overridden without the `include` | Start it with `include MGRPATH . 'config/<file>.php';` |

## Next

Continue with [Code style](/docs/guides/code-style) for the naming and typing these functions are called with, then
[Models](/docs/guides/models) for `build_field_select()` and the query helpers that use `MgrFunctionType`.

The full catalog is the directory itself: `system/package/helpers/` for the functions, `system/libraries/` for the
`MGR_*` implementations behind every alias.
