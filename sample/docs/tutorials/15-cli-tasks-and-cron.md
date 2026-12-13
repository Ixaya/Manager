# CLI tasks and cron, one module at a time

A scheduled task is not a script in a folder: it is a controller the same
framework routes, with the same database and the same configuration as the web
request that shares its module — plus an exit code a scheduler can read.

This assumes `02-first-module.md` (a module with a controller) and
`07-background-jobs.md` (a CLI controller and the wrapper).

## What the command line changes, and what it does not

- **It changes the base class.** A CLI controller extends `APP_Cli_Controller`,
  whose constructor refuses HTTP before anything else loads. The same URI over
  HTTP answers `403`, not `200` with a stray job run.
- **It changes how args arrive.** URI segments bind positionally to the method's
  parameters: `reports/crons_reports/sync 3 1` is
  `sync(string $days = '7', string $fail = '0')` with `3` and `1`. There is no
  way to skip a middle argument, so an optional parameter needs a real sentinel
  value (`'all'`, `'0'`), not `null` meaning "not supplied".
- **It changes what failure looks like.** Results go to stdout with
  `echo … . PHP_EOL`; a failure has to be *thrown*, because an echoed error
  followed by `return` exits `0` and a scheduler sees success.
- **It changes nothing else.** Same `application/`, same models, same `.env`,
  same `vendor/`. That is the point: the task and the endpoint that shares its
  library are one code path with two entries.

## 1. A module with a manifest

A feature area is a module: a directory under `application/modules/` with its
controllers, and a `module.json` at the root that says what it is.

`application/modules/reports/module.json`:

```json
{
	"name": "reports",
	"contract": 1,
	"version": "0.1.0",
	"manager": "^2.5",
	"title": "Reports",
	"description": "A command-line task that syncs one tenant's report cache.",
	"license": "MIT"
}
```

`version` is the module's own `MAJOR.MINOR.PATCH` and `manager` the framework
release it needs — both are required for a module that lives in a project (a
module shipped by the framework omits them, because it inherits its release's).
`manager/tools modules list` reads the manifests it can see and
`manager/tools modules verify reports` checks the one you name:

```bash
bash bin/cli_run.sh manager/tools/modules list
```

```text
Module registry: OFF — nothing is enforced (5 module(s) in the module locations)

  admin            1.0.0    contract 1   invalid    …/application/modules/admin
  auth             1.0.0    contract 1   invalid    …/application/modules/auth
  cron             1.0.0    contract 1   invalid    …/application/modules/cron
  manager          2.4.3    contract 1   unchecked  …/vendor/ixaya/manager/system/package/modules/manager
  reports          0.1.0    contract 1   invalid    …/application/modules/reports
```

```bash
bash bin/cli_run.sh manager/tools/modules verify reports
```

```text
[FAIL] reports: manager: requires '^2.5', installed framework is 2.4.3

1 error(s), 0 warning(s) over 5 module(s)
```

Read both lines, because they say different things. The registry is **OFF** —
nothing is enforced until the project turns it on, so a module is active because
its directory exists. And the `[FAIL]` is about versions, not about the
manifest's shape: this project's installed metadata says `2.4.3` while the
manifest asks for `^2.5`. That mismatch is what `modules list` calls `invalid`
on every module here, and it is the check working — see "What I could not verify
here".

## 2. The task

The work lives in a library so a request can reuse it, and the controller is a
thin, loud wrapper:

`application/modules/reports/controllers/Crons_reports.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * One tenant's report sync, as a task the scheduler runs.
 *
 * @property Reports_sync_lib $reports_sync_lib
 */
class Crons_reports extends APP_Cli_Controller
{
	public function __construct()
	{
		parent::__construct();

		$this->load->library('reports/reports_sync_lib');
	}

	/**
	 * @param string $days How far back to look; a real value, never null.
	 * @param string $fail '1' makes this run fail on purpose — the exit code drill.
	 */
	public function sync(string $days = '7', string $fail = '0'): void
	{
		$days = (int) $days;

		echo date('Y-m-d H:i:s') . ' reports/crons_reports/sync started (days=' . $days . ')' . PHP_EOL;

		if ($fail === '1') {
			throw new RuntimeException('reports/crons_reports/sync: the report source refused the request');
		}

		$synced = $this->reports_sync_lib->sync_all($days);

		echo date('Y-m-d H:i:s') . ' reports/crons_reports/sync finished: ' . $synced . ' report(s)' . PHP_EOL;
	}
}
```

`application/modules/reports/libraries/Reports_sync_lib.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * The work the scheduled task does, in a library so a request can reuse it.
 */
class Reports_sync_lib
{
	/**
	 * @param int $days How far back to look.
	 * @return int Number of reports touched.
	 */
	public function sync_all(int $days): int
	{
		$CI = &get_instance();
		$CI->load->database();

		$since = date('Y-m-d H:i:s', time() - ($days * 86400));

		$CI->db->where('create_date >=', $since);

		return (int) $CI->db->count_all_results('note');
	}
}
```

Two details are not decoration. `parent::__construct()` runs first, so the HTTP
refusal happens before a model or a library is loaded. And the library loads the
database itself: a CLI process has no request that loaded it, and
`$CI->db` on an unloaded connection is the most common way a task that works in
the browser dies in the scheduler. (Tutorial 17 gives `sync_all()` a tenant
argument and a test that proves it — the two-line change it shows.)

## 3. Success and failure, as the shell sees them

```bash
bash bin/cli_run.sh reports/crons_reports/sync 3
```

```text
2026-12-13 01:43:08 reports/crons_reports/sync started (days=3)
2026-12-13 01:43:08 reports/crons_reports/sync finished: 4 report(s)
```

```bash
echo $?
```

```text
0
```

```bash
bash bin/cli_run.sh reports/crons_reports/sync 3 1
```

```text
2026-12-13 01:43:08 reports/crons_reports/sync started (days=3)
**ERROR(500)**
status: 0
message: reports/crons_reports/sync: the report source refused the request
error[class]: RuntimeException
error[file]: application/modules/reports/controllers/Crons_reports.php
error[line]: 30
```

```bash
echo $?
```

```text
1
```

That block is the dispatch guard: the exception is logged, written to stderr
with its class, file and line, and the process exits `1`. It holds in production
too, where PHP's own error display is off and CI3's handler would print nothing —
which is exactly why an uncaught exception is the right way to fail here and an
`echo 'ERROR: …'` is not.

## 4. The same URI, over HTTP

```bash
curl -sS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8000/reports/crons_reports/sync
```

```text
403
```

`403`, not `200`, and no work done. The refusal comes from the base class's
constructor (`is_cli()`), routed through the framework's exception handler, so it
is a forbidden request rather than a server error — and it is not logged as one.
The dispatch guard trait is a separate piece: it wraps the call and hands the
exception to `MGR_Exceptions`, which writes `**ERROR(500)**` to stderr and exits
`1`. It never checks `is_cli()`, so a task that extends `CI_Controller` and uses
the trait merely *looks* like a task: it still answers over HTTP with the web
user's identity, and anyone with the URL runs it. Keeping another parent means
putting the `is_cli()` check in your own constructor — that is what
`manager/tools` does.

## 5. The scheduler runs one line

A cron entry is the wrapper, the URI, and a log file per job:

```text
*/15 * * * * /bin/nice -n 10 /srv/app/bin/cli_run.sh reports/crons_reports/sync 3 >> /srv/app/application/logs/crons/reports_sync.log 2>&1
```

Run the same line by hand, so the first execution is not a surprise at 3 a.m.:

```bash
bash bin/cli_run.sh reports/crons_reports/sync 3 >> application/logs/crons/reports_sync.log 2>&1
echo $?
```

```text
0
```

```bash
cat application/logs/crons/reports_sync.log
```

```text
2026-12-13 01:43:09 reports/crons_reports/sync started (days=3)
2026-12-13 01:43:09 reports/crons_reports/sync finished: 4 report(s)
```

The `>>` is deliberate: appending keeps the last runs, and `2>&1` puts the
failure block in the same file as the progress lines. A scheduler that only
mails on non-zero exit is a scheduler that reads the exit code — so the exit code
is the contract.

## How to check it

One run, two answers. Make the task fail on purpose and confirm both channels
agree:

```bash
bash bin/cli_run.sh reports/crons_reports/sync 3 1 >/dev/null 2>&1; echo "exit=$?"
```

```text
exit=1
```

Pass condition: `1`. If that prints `0`, the failure is being swallowed — an
`echo` instead of a throw, a caught exception, or a `return` — and every
monitor you build on top of this job is blind. The mirror image is the success
run, which must print `0`:

```bash
bash bin/cli_run.sh reports/crons_reports/sync 3 >/dev/null 2>&1; echo "exit=$?"
```

```text
exit=0
```

## 6. What the framework already gives you

Before writing a command, read the list it prints:

```bash
bash bin/cli_run.sh manager/tools/help
```

```text
Available commands (php index.php manager/tools/<command>) — <arg> required, [arg] optional

  migrate [version=latest] [module_key=all] [confirm_downgrade]  Run pending migrations. module_key=all (default) runs every target forward; a specific module_key with version=latest (default) runs only that target, forward to its own latest — never down(). An exact version below that target's current one runs down() instead — refused unless confirm_downgrade=1.
  migrate_database [connection] [module_key=all] [version=latest] [confirm_downgrade] Run migrations on one database connection only. See migrate for module_key/version/confirm_downgrade.
  plan                                                           Per-module migration status: current/latest/pending per database, plus skipped when a project lists migrations to skip.
  version_list [module_key=all] [database=default]               List recorded migration versions (or one module's migration files).
  version_set <version> [module_key=app] [database]              Force the recorded migration version without running migrations.
  migration_file <name> <module> [database] [force_modification] Print a `cat > ... <<'MGR_EOF'` command that writes an auto-versioned migration file (_v{n} if the name already exists in that module) — paste it into a host shell. force_modification=1 starts a table with pre-tool history at _v2 instead of a fresh create.
  migration_path <name> <module> [database] [force_modification] Print the auto-versioned name + destination path for a migration, as JSON. See migration_file for force_modification.
  model_file <name> <module> [table]                             Print a `cat > ... <<'MGR_EOF'` command that writes a new MY_Model skeleton in the given module, optionally overriding $table_name — paste it into a host shell.
  generate_enc_key [cipher|bytes]                                Generate a random hex key: sized for the configured cipher (default), for a cipher name, or an explicit byte count.
  claim_admin                                                    One-shot: rotate the seeded admin's factory password and print the new one.
  env_check [key]                                                Per-key env source report (values never printed). No key = framework must-haves.
  log_check                                                      Log destination report: path, ownership and whether appends actually succeed.
  log_prune [streams=all] [dry_run=0]                            Retention for the app's own logs: gzip aged app/ files, delete aged gz archives, copytruncate oversized cli/ job logs, delete aged api_log rows. streams: all (default) | app | cli | api. dry_run=1 prints the plan and changes nothing.
  cli_exec <module> <library> <function> [identifier]            Run a library call in-process (async_exec_lib dispatch target).
  modules [action=list] [module=all] [--lint]                    Module registry: list every module with its version, contract and state, or verify the manifests against the contract (--lint adds the class-name isolation lint). Exits non-zero when a manifest fails.
  message [name]                                                 Smoke-test echo.
  help                                                           This list.

```

Several of those exist because somebody reinvented them badly: `env_check`
(says where a value came from, never the value), `log_check` (whether the log
directory can actually be appended to), `plan` (what would run, without running
it). Extend `manager/health_checks` rather than writing another status endpoint,
and use `async_exec_lib` rather than `exec()` when a request must start a task:
it escapes the arguments, detaches the process and writes one log file per job.

## Common errors

**The task works in the browser and dies in cron.** A CLI process has no request
to have loaded things. Load the database (`$CI->load->database()`) and any
library explicitly; do not assume the autoload list of a web request.

**An argument arrives empty or the wrong one binds.** Segments bind
positionally. `reports/crons_reports/sync 1` sets `$days`, not `$fail`; to reach
the second argument you must pass the first.

**The job reports success and did nothing.** An echoed error followed by
`return` exits `0`. Throw, or `show_error()`, and let the guard set the code.

**`403` from a browser on the task's URL.** That is the base class working. A
scheduler calls it through `bin/cli_run.sh`, never over HTTP.

**The crontab entry runs but the log is empty.** The wrapper's `php_bin` and
`public_path` still point at the paths of the machine it shipped from; a cron
job's working directory is not your project root, so `public_path` has to be
absolute. Run `command -v php` and paste the absolute path in, or set
`public_path` from `$0` as `07-background-jobs.md` shows.

**`modules verify` fails on a fresh checkout.** The installed metadata and the
manifest disagree — see below. Fix the install, not the manifest.

## What I could not verify here

- **A passing `modules verify`.** This run used a working tree of the framework
  copied over the vendor directory of a project whose installed metadata still
  says `2.4.3`, so every manifest asking for `^2.5` reports
  `[FAIL] … requires '^2.5', installed framework is 2.4.3`. The check itself ran
  and reported truthfully; what was not reproduced is the green case, which
  needs an install from the release the manifest names.
- **A real crontab.** No scheduler is installed in this container: the entry
  above was run by hand in the exact form cron would use (appending to a log
  file, exit code captured).

## What you just learned

- A task is a controller: `APP_Cli_Controller` refuses HTTP in its constructor
  and turns an exception into stderr plus exit `1`.
- Arguments arrive positionally from URI segments, so optional parameters need
  sentinel defaults.
- Success and failure are exit codes, not printed words; an echoed error that
  returns exits `0` and blinds every monitor.
- Cron runs the same wrapper and URI a shell does, with an absolute
  `public_path` and one log file per job; the first run should be done by hand.
- `manager/tools/help` is the inventory of what already exists — read it before
  writing a command.

## Next

**Putting it in production: images and migrations** — `16-production-images-and-migrations.md`:
the container stack, the migration step that runs before traffic, and what to
check when a deploy lands on an older schema.

## Reference

- The `mgr-cli-modules` skill — CLI controllers, background dispatch, module
  layout, cross-module loading.
- `system/core/MGR_Cli_Controller.php` — the HTTP refusal and the dispatch
  guard.
- `system/libraries/MGR_Async_exec_lib.php` — `cli_run_uri()` and
  `cli_run_lib()`.
- `system/package/modules/manager/controllers/Tools.php` — the reference
  commands, including `help`.
- `sample/application/modules/cron/controllers/Crons_example.php` — the cron
  shape with its crontab line.
