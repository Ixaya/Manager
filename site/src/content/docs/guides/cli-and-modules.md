---
title: CLI commands, background jobs and modules
description: How a Manager project runs terminal commands, cron jobs and background work, and how feature code is organised into modules that load each other.
lang: en
nav_label: CLI and modules
order: 8
group: guides
---

# CLI commands, background jobs and modules

A terminal command, a cron job and a background task are all the same thing here: a controller dispatched
through the framework's single entry point by the `cli_run.sh` script in the project's `bin/` directory.
Feature code lives in modules, each self-contained, and one module can load another's models and libraries by
naming it.

## When to use this

Use it when adding a command an operator runs by hand, a cron job, a fire-and-forget background task, a new
module, or a model or library load that crosses module boundaries.

Do not use it for HTTP endpoints (that is the REST guide), for schema changes (migrations and scaffolding
commands already exist in the `manager/tools` controller), or for status endpoints — `manager/health_checks`
already covers those in both CLI and API form.

## Steps

### Extend the CLI base class

A CLI controller extends `APP_Cli_Controller`, which is `sample/application/core/APP_Cli_Controller.php` in
the scaffold; a project scaffolded before that file existed has none in `application/core/` and gets it
copied from there. It is a thin extension of `MGR_Cli_Controller`
(`system/core/MGR_Cli_Controller.php`), which refuses HTTP in its constructor and applies the dispatch guard
from `system/core/MGR/Controller/Dispatch_guard.php`.

Never extend a web controller base and hand-write the client check: that form answers a request over HTTP as
if it were a normal page.

### Call the parent constructor first

```php
public function __construct()
{
    parent::__construct();  // first: it refuses HTTP before anything loads

    $this->load->library('reports/report_lib');  // cross-module load: {module}/{lib}
}
```

Nothing may run before `parent::__construct()`: the refusal is the point of the base class. Libraries and
models that the command uses are loaded here or at the point of use, and each one loaded through
`$this->load` needs a `@property` tag on the class docblock, which is how static analysis resolves the magic
property.

### Write the command as a method

URI segments bind positionally to method arguments: `manager/tools/migrate 20240101000000 reports` calls
`Tools::migrate('20240101000000', 'reports')`. Because of that, a parameter's default is only reachable by
omitting every parameter after it — there is no way to skip a middle argument and still supply a later one.
Give an optional parameter a real sentinel default (`string $module_key = 'all'`) instead of `?Type = null`
for "not supplied", and reserve `?Type` for a value that genuinely means something distinct once resolved.

The contrast is real: `Tools::migrate(string $version = 'latest', string $module_key = 'all', string
$confirm_downgrade = '0')` in `system/package/modules/manager/controllers/Tools.php` against
`MGR_Migration_module_lib::migrate_target(string $conn, ?string $key, ?string $version = null, bool
$confirm_downgrade = false)` in `system/libraries/MGR_Migration_module_lib.php`, where `null` means "the
application target" and "this target's own latest".

### Write results to stdout and fail by throwing

Results go to stdout with `echo ... . PHP_EOL`; a CLI controller renders no view and returns no response
object. A failure is thrown, or raised through `show_error()`: it reaches stderr with exit status 1, which is
what a scheduler or a wrapper script checks. `system/core/MGR/Exceptions.php` writes the CLI error block to
stderr and calls `exit(1)`.

An echoed error followed by `return` exits 0 — a success as far as the caller is concerned, whatever the text
says.

### Schedule a cron job

A cron job is the same controller pattern in the `cron` module, named `Crons_{name}`, invoked by the system
scheduler through the same script. The scaffold's cron controller,
`sample/application/modules/cron/controllers/Crons_example.php`, carries the crontab entry as a `//crontab:`
comment above the method — the same `cli_run.sh` call with `nice`, and the job's output appended to a log file
— so the schedule travels with the code.

An incremental job keeps a checkpoint between runs instead of scanning everything again: that file reads and
writes `example_last_sync` and `example_last_id` through `manager_option` (`get_value()` and `save_value()` in
`system/models/MGR_Manager_option.php`, and `delete()` from `MGR_Model`, which resolves the option `key` as
its primary key), and a `force_restart` argument deletes both keys to resync from the beginning.

### Dispatch background work through the library

```php
$this->load->library('async_exec_lib');   // load at point of use

$this->async_exec_lib->cli_run_uri('manager/tools/plan');                // run a controller URI
$this->async_exec_lib->cli_run_uri('reports/sync/full', [$client_id]);   // with arguments
$this->async_exec_lib->cli_run_lib('reports', 'report_lib', 'build', $id);
```

`system/libraries/MGR_Async_exec_lib.php` spawns a detached process through the project's CLI entry script,
escapes each argument individually, and appends both streams to a per-job log file under the CLI log
directory; `cli_run_lib()` routes through the `manager/tools/cli_exec` command. Do not hand-build an `exec()`
or `shell_exec()` line with a redirection: escaping, logging and the correct PHP binary are what the library
is for.

### Lay out a module

Each module under the project's `application/modules/{name}/` is self-contained, and holds only the
directories it needs: `controllers/` (with `controllers/api/` for REST endpoints), `models/`, `views/`,
`libraries/`, `helpers/`, `language/`, `config/` and `migrations/{connection}/`, the last versioned
independently per connection. Add language files per locale directory (`english`, `spanish`, `japanese`) when
the module has UI text; the locale list comes from `MGR_LANGUAGES`, read in
`system/package/config/manager.php`.

### Load across modules

```php
$this->load->model('admin/user');          // -> $this->user
$this->load->model(['user', 'user_key']);  // same-module or app-level, several at once
$this->load->library('reports/report_lib');

Modules::run('module/controller/method', $args);  // embed another module's controller output (rare)
```

Routing is `/{module}/{controller}/{method}`, and a controller under `controllers/api/` adds the `api`
segment: `/{module}/api/{controller}/{method}`. Package modules are registered as an extra module location in
`system/config/config.php` under `modules_locations`, which is why `manager` is reachable the same way as a
project module — and why a project module of the same name can shadow it.

### Read the command list before writing a new command

The framework ships exactly one module, `manager`, holding the tools, the migrations runner, seeds, health
checks and the WebSocket server. Its command list, with each command's required `<arg>`, optional `[arg]` and
a one-line description, is printed at runtime by `manager/tools/help`; read that instead of any prose
enumeration, including this page. Everything else under `application/modules/` belongs to the project.

## How to check it works

Run `bin/cli_run.sh manager/tools/help`. The project's `bin/` script and its Docker management script are the
scaffold's `sample/bin/cli_run.sh` and `sample/docker_manage.sh`, copied to the project root; the observation
is the header line

```text
Available commands (php index.php manager/tools/<command>) — <arg> required, [arg] optional
```

followed by one line per command: the invocation padded to a fixed width, then its description. A command
that is unknown, non-public, underscore-prefixed, or named after an inherited controller method is not
dispatched at all — the request ends with a 404 written to stderr and exit status 1. A command that throws
writes the CLI error block to stderr and exits 1 as well, while a command that succeeds writes only its own
result to stdout.

<!-- verify: the dispatch, 404 and exit-status behaviour of a live CLI run; no PHP runtime in this environment -->

In the container stack the same call is run through the project's Docker management script:

```bash
./docker_manage.sh -e <instance> exec php bash /var/www/html/bin/cli_run.sh manager/tools/help
```

<!-- verify: the docker_manage.sh invocation and its output; Docker is not available in this environment -->

## Common errors

| What you see | Why it happens | What to change |
|---|---|---|
| a CLI URI answers `200` over HTTP | the controller extends a web base and ends with an `exit()` string | extend `APP_Cli_Controller` |
| an exception prints nothing, and the wrapper reports success | the class has no dispatch guard | extend `APP_Cli_Controller`, or `use MGR_Controller_Dispatch_guard;` after requiring `system/core/MGR/Controller/Dispatch_guard.php` |
| an exception thrown in the constructor prints nothing | the constructor runs before dispatch, outside the guard | validate inside the command method instead |
| the guard stops working in a subclass | the subclass defines its own `_remap()` | delete it; only the nearest `_remap()` is dispatched |
| `ERROR: ...` on stdout with exit status 0 | `echo` followed by `return` reports success | throw, or call `show_error()` |
| a `404` on stderr for a method you know exists | the method is underscore-prefixed, non-public, or inherited from the base controller | rename it, or raise its visibility |
| an argument never arrives as supplied | positional binding, a skipped middle argument | give the parameter a sentinel default |

## Next

`/docs/guides/migrations` continues with the migration and scaffolding commands this page told you not to
reinvent, and `/docs/guides/cache-and-websockets` covers the WebSocket server that ships in the same `manager`
module. The repository document behind the migration commands is `framework/docs/modules/migrations.md`.
