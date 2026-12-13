# Putting it in production: images and migrations

The deploy has two halves and they can disagree. The image carries the code; the
database carries the schema the code expects — and the failure everybody ships at
least once is a container that is newer than its database.

This assumes `03-first-migration.md` (a module migration) and
`15-cli-tasks-and-cron.md` (the wrapper and exit codes).

## What "production" changes

Nothing in the code, and everything in the order:

| In development | In production |
|---|---|
| source mounted into the container, edits live | code baked into an image, immutable per release |
| database container started by hand, migrated when convenient | database is a service with its own lifecycle and backups |
| the wrapper runs from your shell | the scheduler and the deploy run it as the app user |
| a failing query shows the error | a failing query is a `500` in a log you have to find |

The framework's part of that is small and strict: **migrations run as a step of
the deploy, before the new code takes traffic**. Everything else is the
platform's job.

## 1. The stack, through its wrapper

One script is the entry point for every container operation, because a raw
compose command silently skips the per-instance environment wiring:

```bash
./docker_manage.sh -e <instance> build
./docker_manage.sh -e <instance> --profile postgres up -d
./docker_manage.sh -e <instance> exec php bash /var/www/html/bin/cli_run.sh manager/tools/migrate
```

Read that as three decisions:

- **`-e <instance>`** picks the environment files. An instance is a complete,
  separate stack — its own database, its own ports, its own secrets files. A
  command under the wrong instance name is not an error: it operates on a
  different stack and exits `0`, which is why `docker ps -a` (containers are
  `<instance>-*`) is the check before believing anything.
- **`--profile <engine>`** adds the database container. The service that runs
  PHP does not own a database; the application reaches one over the network,
  exactly as it will in production.
- **`exec php bash …/cli_run.sh`** runs the command as the app identity
  (`APP_USER:APP_GROUP`), not as root. A root-run command leaves root-owned files
  the app can then neither write nor read — silently, because the framework's
  log writer is silenced on failure. The one root step is the `init` service,
  and `manager/tools/log_check` is how you find out it did not run:

```bash
./docker_manage.sh -e <instance> exec php bash /var/www/html/bin/cli_run.sh manager/tools/log_check
```

The `-b` (bind the app source) and `-m` (bind the framework's `system/` over the
vendored copy) flags exist for development only. In production the code comes
from the image; a bind flag in a production stack means you are running something
that is not the artifact you built.

## 2. The migration step, in the right order

Three commands, and they mean three different things:

```bash
bash bin/cli_run.sh manager/tools/plan        # read, applies nothing
bash bin/cli_run.sh manager/tools/migrate     # apply, forward only
bash bin/cli_run.sh manager/tools/version_list modules:auth default   # read back
```

`plan` is the deploy's dry run. One line per target — the application directory
plus every module that owns migrations, the package's own included — with the
recorded version, the newest one on disk, and the count pending:

```text
vendor:ixaya:manager:system:package:modules:manager:default current:20261207120000 latest:20261207120000 pending:0
application:default      current:- latest:- pending:0
modules:auth:default     current:20261213000002 latest:20261213000003 pending:1
```

`pending:1` on the last line is the whole reason the deploy has a migration step.
Now the failure it prevents, reproduced: the code that reads the new column is
already in place and the database is one migration behind.

```bash
bash bin/cli_run.sh auth/schema_probe/severity
```

```text
**ERROR(500)**
status: 0
message: ERROR: column "severity" does not exist
error[heading]: A Database Error Occurred
error[errno]:
error[file]: modules/auth/controllers/Schema_probe.php
error[line]: 15
error[query]: SELECT "id", "severity"
FROM "note"
ORDER BY "id" ASC
```

Exit `1`, and in a container that becomes an error log line and a `500` for
whoever called the endpoint. The same command after `migrate`:

```text
[ ok ] vendor:ixaya:manager:system:package:modules:manager:default -> 20261207120000
[ ok ] modules:auth:default -> 20261213000003
```

```text
rows=4
note 1 severity=0
note 2 severity=0
note 4 severity=0
note 5 severity=0
```

Two properties of `migrate` matter when it runs unattended:

- It is **forward only** unless you explicitly ask for a downgrade: an exact
  version below the target's current one runs `down()` and is refused unless you
  also pass `confirm_downgrade=1`.
- It prints each `[FAIL] …` to stderr and **exits `1` after running the remaining
  targets** — so a deploy has to check the exit code, not just look for output.
  A `[WARN] … not found` is stdout and exit `0`.

## 3. The check after the deploy

Four commands. Each answers a question you cannot answer from the container list:

```bash
bash bin/cli_run.sh manager/tools/plan
```

```text
vendor:ixaya:manager:system:package:modules:manager:default current:20261207120000 latest:20261207120000 pending:0
application:default      current:- latest:- pending:0
modules:auth:default     current:20261213000003 latest:20261213000003 pending:0
```

All three `pending:0`, and `current` equal to `latest` — the schema the image
expects is the schema the database has.

```bash
bash bin/cli_run.sh manager/tools/version_list modules:auth default
```

```text
20261213000001_Auth_user_client_id.php
20261213000002_Auth_note.php
20261213000003_Auth_note_severity.php (current)
```

One line per file, and `(current)` on the one the database is at. That marker is
the answer to "did it really run" — a migration that failed leaves the version
where it was.

```bash
bash bin/cli_run.sh manager/tools/env_check DB_DRIVER
```

```text
DB_DRIVER                            source=.env         set=yes len=7
```

Which file won for that key, never the value. This is how you find the classic
production bug: a variable set in the wrong file, shadowed by a later one, or
present but empty — with the value printed nowhere, which is why it is safe to
run in a room full of people.

```bash
bash bin/cli_run.sh manager/tools/log_check
```

```text
running as       <app user> (uid …)
directory        …/application/logs/app/
threshold        2
directory state  owner=… group=… mode=0755 writable=yes
today's file     …/application/logs/app/log-<date>.log
file state       owner=… group=… mode=0644 writable=yes
append test      ok

[ ok ] log writes land for this user.
```

`append test ok` is the only proof that an empty log means "nothing happened"
rather than "writes are being dropped". Run it after every deploy that changes
the app identity or the volume ownership.

## 4. Rolling back, when you have to

A migration that ran is a schema you now depend on. Downgrading is possible and
deliberate:

```bash
bash bin/cli_run.sh manager/tools/migrate 20261213000002 modules:auth 1
```

The third argument is `confirm_downgrade`; without it the command refuses. Two
rules keep this survivable:

- **`down()` has to be real.** A `down()` that drops a table is a data loss
  decision, not a rollback. Write the inverse of `up()`, and guard the destructive
  case (the migrations skill's "Guarding a table's down()").
- **Multi-step changes need the DDL transaction pair.**
  `start_ddl_transaction()` / `end_ddl_transaction()` roll the whole sequence back
  on engines that roll DDL back, and are a no-op elsewhere, so the code has no
  engine branch. On MySQL and MariaDB nothing rolls back — each step has to be
  idempotent, and you re-run `migrate` after fixing the cause.

`version_set` completes the toolbox: it records a version **without running** the
migration, which is how you adopt a database that already has the schema (a
restored dump, a shared platform). Use it after the fact, never instead of the
migration.

## How to check it

Before you let the new image take traffic, one command decides whether the deploy
is safe:

```bash
bash bin/cli_run.sh manager/tools/plan; echo "exit=$?"
```

Pass condition: every line ends with `pending:0`, and the exit code is `0`. Any
`pending:1` means the step was skipped — and the first request that touches the
new column will answer `500 … column "…" does not exist`, which is exactly the
error in step 2. Running this as a gate is cheaper than reading it in an
incident.

## Common errors

**The container is newer than the database.** The migration step ran after the
new code took traffic, or did not run. Gate the deploy on `plan` showing
`pending:0`.

**`migrate` printed a `[FAIL]` and the deploy continued.** The command exits `1`
after running the remaining targets; a deploy script that ignores the exit code
ships a half-migrated schema.

**A `500` whose query names a column that exists in your working copy.** The
image and the source tree you are reading are not the same artifact. Check
`plan` and `version_list` inside the container.

**An empty application log after a deploy.** Root-owned files from a root-run
command. `manager/tools/log_check` reports the failing append; re-run `init` to
re-own the volume.

**A config value that "never loads".** `printenv` cannot see the private env
file, and an instance's env file is fixed into the container at creation time —
edit it and you must recreate the service, not restart it. `env_check` says which
source won.

**A migration that passes locally and fails in the deploy.** It reads something
the deploy does not have: a table another module creates (run order is by key,
not by dependency), or a credentials file that exists only on your machine.

## What I could not verify here

- **Everything that needs a container engine.** The worker this was run in has no
  Docker daemon:

  ```text
  $ docker info
  Server:
  ERROR: Cannot connect to the Docker daemon at unix:///var/run/docker.sock. Is the docker daemon running?
  ```

  So the image build, `docker_manage.sh -e … up -d`, `exec php …` as the app
  identity, `RUN_MIGRATIONS=true`, the `init` service and `log_check` inside a
  container were **not** exercised. The migration half — `plan`, `migrate`,
  `version_list`, `env_check`, `log_check`, and the "column does not exist"
  failure — was run for real against a database on the host, and the outputs
  above are from that run.
- **A real reverse proxy in front of the stack.** Timeouts, request size limits
  and log forwarding are platform configuration; nothing here exercised them.

## What you just learned

- A deploy is code plus schema; the image is immutable and the database is a
  service, so the migration step belongs before the new code takes traffic.
- `plan` reads and applies nothing, `migrate` applies forward and exits non-zero
  on any `[FAIL]`, `version_list` shows `(current)` on the version the database
  is actually at.
- The deploy check is `pending:0` everywhere plus exit `0` — a gate, not a
  report.
- `env_check` and `log_check` answer "which value won" and "are writes landing",
  the two questions an empty log cannot.
- `version_set` adopts an existing schema; it never replaces running the
  migration on a database that needs it.

## Next

**Testing your application: the suite you inherit** — `17-testing-the-sample-suite.md`:
the integration suite that ships with the scaffold, what it boots, and how to
add a test that fails before your fix.

## Reference

- The `mgr-docker-ops` skill — the wrapper, instances, profiles, bind flags,
  `exec` as the app identity, the three log channels and `log_check`.
- The `mgr-migrations` skill — the builder, `down()` guards, the DDL transaction
  pair, and the manager/tools command set.
- `sample/docs/development/docker.md` and `docker-server.md` — the stack in full,
  including the bundled databases and backups.
- `system/package/modules/manager/controllers/Tools.php` — `plan`, `migrate`,
  `version_list`, `version_set`, `env_check`, `log_check`.
