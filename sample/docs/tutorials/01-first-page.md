# Up and running: serve your first page

Get a project built on `ixaya/manager` answering HTTP on your own machine, in
five steps.

## Before you start

- PHP 8.3 or newer, with the PDO driver of the database you will use.
- Composer.
- A database you can reach: PostgreSQL by default; MySQL and MariaDB are
  supported. The comment above the database block in `.env.sample` has the
  values for each engine, and this tutorial fills in the PostgreSQL row.

Run every command from your project's root directory — the one that will hold
`application/`. Docker is not needed for any of it: the full stack (web
server, PHP service, bundled database, test and analysis tools) is what
`system/docs/setup.md` in the package sets up, and this tutorial stops long
before that.

## 1. Install the package

```bash
composer require ixaya/manager
```

Composer creates `composer.json`, locks the package, and installs it:

```text
./composer.json has been created
Running composer update ixaya/manager
Loading composer repositories with package information
Updating dependencies
Lock file operations: 2 installs, 0 updates, 0 removals
  - Locking ixaya/manager (2.4.3)
...
Using version ^2.4 for ixaya/manager
```

## 2. Scaffold your project

```bash
cp -r vendor/ixaya/manager/sample/. .
```

```text
$ ls -1
AGENTS.md
application
bin
composer.json
composer.json.sample
composer.lock
docker
docker_manage.sh
docs
phpstan-bootstrap.php
phpstan.neon
phpunit.xml
private
public
tests
vendor
```

That is a whole project: `application/` is where your code goes, `public/` is
the entry point and the static files, `bin/` holds the command-line wrappers,
`docs/` is this documentation set, and `docker/` is the stack. The package's
`composer.json.sample` arrives as a template, so the copy never overwrites the
`composer.json` step 1 created.

## 3. Point the command-line wrapper at your project

`bin/cli_run.sh` ships with the paths of the deployment it was written for.
Set the two variables at the top of the file to your own:

```text
php_bin="$(command -v php)"
public_path=public
```

```bash
bash bin/cli_run.sh manager/health_checks
```

```text
running
```

`public_path` is relative on purpose: the wrapper is run from the project
root, which is where every command in this documentation set is run from.
Call the scripts as `bash bin/cli_run.sh ...` — a Composer install that
extracts archives without the executable bit leaves them non-executable, and
`bash` sidesteps that.

## 4. Configure the environment

```bash
cp .env.sample .env
cp .env.sample.priv .env.priv
```

In `.env`, set `APP_ENV=local` (it shows error detail in the response; never
use it on an instance other people can reach) and fill the `DB_*` block with
your connection:

```text
APP_ENV=local
DB_HOST=127.0.0.1
DB_PORT=<your database port>
DB_NAME=<your database name>
DB_USER=<your database user>
```

Leave the engine keys as they are for PostgreSQL. For MySQL or MariaDB, copy
the whole engine row from the `.env.sample` comment instead — the character
set keys differ per engine and the wrong one fails on the first migration.

In `.env.priv`, set `DB_PASS` to that user's password and `CF_ENCRYPTION_KEY`
to 32 hex characters (the length `aes-128`, the cipher `.env` ships, needs).
The framework generates one:

```bash
bash bin/cli_run.sh manager/tools/generate_enc_key
```

```text
<32 hex characters>
```

Both files hold credentials, and neither is versioned: the scaffold's
`.gitignore` ignores `.env*` except the `.sample` templates. Only the key
names are shown here, never a value:

```text
$ grep -oE "^[A-Z_]+" .env.priv
CF_ENCRYPTION_KEY
DB_PASS
```

## 5. Create the schema and serve it

The framework stores REST request logs and sessions in the database, so an
empty schema answers the first request with a database error. Create it, then
start the server:

```bash
bash bin/cli_run.sh manager/tools/migrate
```

```text
[ ok ] vendor:ixaya:manager:system:package:modules:manager:default -> 20261118120000
```

```bash
sh bin/server.sh
```

```text
[Wed Dec  9 07:46:35 2026] PHP 8.5.8 Development Server (http://127.0.0.1:8000) started
```

It listens on `127.0.0.1:8000` by default; `sh bin/server.sh 127.0.0.1:8080`
moves it, and the PHP version in the banner is whichever one you installed.
Leave it running — `Ctrl+C` stops it — and open a second terminal:

```bash
curl -sS -i http://127.0.0.1:8000/
```

```text
HTTP/1.1 200 OK
Host: 127.0.0.1:8000
Date: Wed, 09 Dec 2026 07:46:38 GMT
Connection: close
X-Powered-By: PHP/8.5.8
Content-Type: application/json; charset=utf-8

{"status":1,"message":"API running"}
```

A 200 with a body from your own project, routed through the framework: the
scaffold's home route is an unauthenticated health endpoint, which is exactly
what a first check needs. Your own page is the next tutorial.

## What you just learned

- A project is a Composer package plus a one-time copy of the package's
  `sample/` — framework code stays in `vendor/` and upgrades with it.
- Configuration is environment files (`.env` and `.env.priv`), not code: the
  application reads every value through the `mgr_env*()` helpers, so the same
  files work on a laptop and in a container.
- The framework needs its schema before it needs anything else; `migrate` is
  how it gets created and how it stays current.
- `bin/server.sh` is the shortest way to a running instance on a host;
  `bin/cli_run.sh` is the shortest way to run one of its commands.

## Next

**Your first module** — `02-first-module.md`: a controller and a view of your
own, reachable over HTTP and from the command line.

## Reference

- The package's `system/docs/setup.md` — the complete path, Docker stack
  included.
- `docs/architecture/environment.md` — where each configuration value comes
  from and which source wins.
- `docs/development/database.md` — the per-engine values and what changes
  when you switch engines.
