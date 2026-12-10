# Docker stack — setup & operations

> Scope: running and operating this stack — setup, deploy, rotation, tuning,
> troubleshooting. For editing the files under `docker/` themselves, see
> `docker-internals.md`. For sizing memory/CPU on a real host and tuning the
> bundled databases, see `docker-tuning.md`. For running on a server
> (readiness, the bundled PostgreSQL and MariaDB tiers, backups), see
> `docker-server.md`. For picking a database engine/driver, see `database.md`
> (all beside this file).

All operations that start, stop, build, or exec into a service go through
the wrapper — never `docker compose` directly. Read-only inspection of an
already-running container by name (`docker ps`, `docker logs <container>`,
`docker inspect`) doesn't need it — it only needs the container name, not
the wrapper's env wiring:

```bash
./docker_manage.sh -e <instance> [-b|--bind] [-m|--manager-bind] <docker compose args...>
```

`<instance>` selects the env files, secret files, project name, and published
ports, so multiple instances coexist without cross-talk. You pick the name —
lowercase `[a-z0-9_-]`, matching the basename of your files in
`docker/env/<instance>.*` — and the wrapper aborts on anything else.

## Your own instance

Every instance needs its own non-committed env files and secrets.
`docker/env/` and `docker/secrets/` already ignore everything except the
`sample.*` templates, so anything you create below is never committed.
Pick an instance name (`<instance>` — your username, or `local`):

```bash
cp docker/env/sample.env         docker/env/<instance>.env          # docker overrides (non-secret)
cp docker/env/sample.docker.env  docker/env/<instance>.docker.env   # infra / compose interpolation
cp docker/env/sample.priv.env    docker/env/<instance>.priv.env     # secrets (mounted, not env)
chmod 600 docker/env/<instance>.priv.env

# base non-secret config (shared with a non-docker CI_ENV=<instance> run) — copy
# only if you don't already have it; for dev/prod instances you usually do
[ -f .env.<instance> ] || cp .env.sample .env.<instance>

openssl rand -hex 24 > docker/secrets/<instance>.valkey_password
openssl rand -hex 24 > docker/secrets/<instance>.db_password
openssl rand -hex 24 > docker/secrets/<instance>.db_root_password   # only needed for a bundled db profile (mysql/mariadb/postgres)
chmod 600 docker/secrets/<instance>.*
```

Copy those same values into `<instance>.priv.env`: the valkey password goes in
`LIB_REDIS_PASSWORD` and the `auth=` param of `CF_SESS_SAVE_PATH`; the DB
password goes in `DB_PASS`. The template ships `CF_ENCRYPTION_KEY` blank;
generate one and set it there too:

```bash
./docker_manage.sh -e <instance> run --rm cli -c "bash /var/www/html/bin/cli_run.sh manager/tools/generate_enc_key"
```

The key's length follows the cipher, `CF_ENCRYPTION_CIPHER` in
`.env.<instance>`: `aes-128` (the default) takes 32 hex chars, `aes-256` takes
64 and is the recommendation for production (`.env.sample.prod`). With no
argument the tool sizes the key for the configured cipher; `generate_enc_key
aes-256` or `generate_enc_key 32` sizes it otherwise, so it also generates
other secrets. Once `CF_ENCRYPTION_CIPHER` is set, a key shorter than its
cipher needs stops the app with an error; without it OpenSSL silently pads
the short key with zeros, so `aes-256` would run on a 128-bit key. That error
also stops the tool when it reads the cipher (no argument, or a cipher name);
a byte count (`generate_enc_key 32`) skips the config, so it always works.

Choose before the instance holds data. Ciphertext carries no cipher marker,
so changing the cipher or the key later leaves everything encrypted under the
old setting unreadable (`decrypt()` returns `false`) until it is
re-encrypted. Use the key only through the Encryption library: code that
feeds `encryption_key` straight to `hash_hmac` or `openssl_*` bypasses its
key derivation, and should keep a separate secret instead.

The **base** non-secret config lives in `.env.<instance>` at the app root
(the same file a non-docker `CI_ENV=<instance>` run loads) and is the single
source of the framework's base values — the `[ -f … ] || cp` line above
creates it from `.env.sample` only if you don't already have one.
`docker_manage.sh` requires it and aborts if it's missing. `<instance>.env`
above carries **only** the docker overrides, layered on top of the base by
compose (last wins).

Set `CF_HOST` in `.env.<instance>` to the host you browse the instance on
(`localhost:<HTTP_PORT>`, no scheme) when you need absolute links: mail, API
image URLs, anything built from the CLI. Unset, generated links are
root-relative.

> Write secret files with `printf`/`openssl` (no trailing newline). The
> consumers strip a trailing newline anyway, but keeping them clean avoids
> surprises.

The scaffold names its images `manager/app` and `manager/app-nginx`
(`IMAGE_REPO`, `IMAGE_REPO_NGINX` in `<instance>.docker.env`). Projects that
share a Docker host must each set their own, or the first `build` retags the
other project's images.

### The four env files

Split by who consumes each variable — not by "secret vs non-secret" alone:

| File | Who reads it | Injected into containers? | Visible in `docker inspect`? |
|---|---|---|---|
| `.env.<instance>` (app root) | The PHP app (`mgr_env`/`getenv`); base non-secret values, single source (= root `.env.sample`) | **Yes** — loaded FIRST via `env_file:` | Yes (non-secret by design) |
| `<instance>.docker.env` | compose interpolation and `docker_manage.sh` only (ports, image tags, build args, `mem_limit`/`cpus`, bind-mount source paths) | **No** | N/A (never enters a container) |
| `<instance>.env` | The PHP app and `docker/php/entrypoint.sh`; docker OVERRIDES only | **Yes** — loaded AFTER the base, so it wins | Yes (non-secret by design) |
| `<instance>.priv.env` | The PHP app, via the bind-mounted `/var/www/html/.env.priv` **file** (not process env) | Mounted as a file | **No** |

`docker_manage.sh` requires all four (the base `.env.<instance>`,
`<instance>.docker.env`, `<instance>.env`, and the secrets) to exist and
aborts loudly if any is missing.
Before adding a new variable to any of these files, read the "Env var
placement" decision tree in `docker-internals.md`.

## Profile matrix

| Profile | Service | Purpose | Prod? |
|---|---|---|---|
| _(core)_ | `php`, `nginx`, `valkey-state`, `valkey-cache` | Always on | Yes |
| _(core)_ | `init` | One-shot: owns the log volume to `APP_USER`, then exits | Yes |
| _(core)_ | `nginx-init` | One-shot: renders nginx's runtime config (proxy trust) into a volume nginx mounts read-only, then exits | Yes |
| `ws` | `ws` | WebSocket server (internal :9008, published via nginx :8080) | Yes |
| `cron` | `cron` | supercronic runs `docker/cron/crontab` | Yes |
| `mysql` | `mysql` | MySQL 8 — use when parity with a MySQL 8 server matters | No — dev/local only |
| `mariadb` | `mariadb` | MariaDB — supported for small server instances, no MySQL 8 server parity; a managed database at scale | Yes, small sites |
| `postgres` | `postgres` | PostgreSQL — supported for small server instances; a managed database at scale | Yes, small sites |
| `cli` | `cli` | Interactive shell / one-off commands | As needed |
| `tools` | `tools` | composer / PHPStan / PHPUnit — the only supported way to run them, host tree bind-mounted in; exists only through its addon (below) | No — dev only |

Production uses one of two database tiers: an **external** managed database
(`DB_HOST=<managed endpoint>`, no db profile), recommended at scale; or, for
small sites, a bundled `postgres` or `mariadb` service with its data
protected from `down -v` and backed up, set up per `docker-server.md`.
`mysql` remains dev/local only.

The bundled databases start with exact (case- and accent-sensitive)
defaults: `mysql` and `mariadb` set `--collation-server` to the exact values
of `database.md`'s engine table, and `postgres` initializes with an ICU `und`
locale (`POSTGRES_INITDB_ARGS`), because the image's own libc default sorts
by code point. Both reach a new data volume only. An existing volume keeps
its server default; on PostgreSQL, changing a cluster's default is a dump and
restore into a fresh volume. Valkey ports are **never** published; only nginx
publishes `HTTP_PORT` (→ :80) and `WS_PORT` (→ :8080), through the ports
addon (`docker/docker-compose.ports.yml`) that `docker_manage.sh` includes
while either key is set in `<instance>.docker.env`. Delete both and nothing
is published. A proxy container then reaches nginx over a network of its
own, added to nginx's `networks:`, never over `appnet` or `frontnet`: both
reach FPM on `php:9000` (`docker-server.md`, "Server readiness").

## Build and run

**Sandboxed or firewalled environments:** the image build downloads from
Docker Hub, the Alpine package mirrors, GitHub (`pie.phar`, supercronic), and
(vendor stage) Packagist. PIE also resolves the two extensions through
Packagist/GitHub. Sandbox network policies commonly block one of these by
default, which makes the build fail slowly and confusingly. Check
connectivity first; if anything is blocked, stop and ask the operator to
allow the domain instead of retrying the build.

The signal is the response **body**, not the HTTP status code: a policy block
returns a body starting `Blocked by network policy`. Any other response — 200,
301, 403, 404 — means the request reached the real destination, so the path is
open. (A bare `GET /` to Packagist, the Docker registry, or a CDN routinely
answers 403/404 while being perfectly reachable — that is NOT a block, so do
not key the check on the status code.)

```bash
for host in dl-cdn.alpinelinux.org github.com repo.packagist.org \
            api.github.com registry-1.docker.io auth.docker.io \
            production.cloudflare.docker.com; do
    body="$(curl -sS --max-time 10 "https://${host}/" 2>/dev/null)" \
        && ! grep -q "Blocked by network policy" <<<"$body" \
        && echo "OK      ${host}" || echo "BLOCKED ${host}"
done
```

The image bakes `application/`, so code added after the build, a new module
included, does not appear until a rebuild or until the stack runs with `-b`
(see "Live-code dev modes").

```bash
# Local development: full stack incl. a local DB. ws/cron are server-only —
# leave them off, rarely needed in dev.
./docker_manage.sh -e <instance> build
./docker_manage.sh -e <instance> --profile <mysql|mariadb|postgres> up -d
./docker_manage.sh -e <instance> run --rm cli -c "bash /var/www/html/bin/cli_run.sh manager/tools/migrate"

# Server / deployment mode: ws + cron enabled; DB external/managed, or add
# --profile postgres for the bundled tier (docker-server.md).
./docker_manage.sh -e <instance> build
./docker_manage.sh -e <instance> --profile ws --profile cron up -d
```

> **Build-time GitHub API rate limits (optional token).** `composer install`
> during `build` needs no credentials — a GitHub token only helps avoid the
> *unauthenticated* API rate limit (60 req/hr per IP) in repeated or CI
> builds. If you hit rate-limit failures, pass one via
> `docker buildx build --secret id=composer_auth,src=auth.json` — the
> Dockerfile's matching optional secret mount is ignored when absent.

## Deploy procedure

Both images are built and tagged together with the **same `IMAGE_TAG`**; the
nginx image bakes `public/` from the PHP image, so they must never drift —
always deploy the pair.

```bash
# 1. Build both targets (php-app + nginx-app) at IMAGE_TAG (from the env-file).
./docker_manage.sh -e <instance> build

# 2. Bring up core (init, php, nginx, valkey-state, valkey-cache) + server profiles.
./docker_manage.sh -e <instance> --profile ws --profile cron up -d

# 3. First run only: migrate (or set RUN_MIGRATIONS=true on ONE instance).
./docker_manage.sh -e <instance> exec php bash /var/www/html/bin/cli_run.sh manager/tools/migrate

# 4. Deploy new code: rebuild at a new tag, up -d, then reload FPM (below).
```

### OPcache reload — the standard deploy step

`opcache.validate_timestamps=0` is baked into every image, so PHP never
re-reads changed files. After deploying new code you **must** reset OPcache
by reloading the FPM master:

```bash
./docker_manage.sh -e <instance> exec php kill -USR2 1
```

`SIGUSR2` gracefully reloads the FPM master (finishes in-flight requests) and
clears OPcache. In a rebuild-and-replace deploy, recreating the `php`
container achieves the same thing. (This is also a debugging trap — see
Troubleshooting below.)

### Crontab changes

`docker/cron/crontab` is bind-mounted into the `cron` container, not baked
into the image, so editing it on the server needs no rebuild. Supercronic
doesn't watch the file, and a `SIGUSR2` reload isn't enough: most editors
and `git pull` replace the file, and the container keeps reading the old
one. Recreate the service after every edit:

```bash
./docker_manage.sh -e <instance> --profile cron up -d --force-recreate cron
```

### Crontab Time Zone
Cron schedules are UTC: the image has no tzdata, so a TZ set on it is silently
ignored. For jobs pinned to local business hours in a DST zone (UTC entries
drift an hour twice a year): add tzdata to the php-app image, then
`TZ: ${CRON_TZ:-UTC}` on the cron service only — never PHP, whose timezone
also sets the DB session's. Jobs near the DST switch (~1–3am) can skip or repeat.

## Live-code dev modes (`-b`, `-m`)

`-b` bind-mounts a host checkout's `application/` (read-only) over the baked
image code so edits apply without rebuilds; `-m` does the same for an
`ixaya/manager` checkout's `system/` over the vendor copy. Both also mount a
dev-only ini that sets `opcache.validate_timestamps=1`, so edits apply on the
next request — no reload needed. Set the source paths in
`docker/env/<instance>.docker.env`:

- `CODE_BIND_PATH` (`-b`) — path containing `application/`
- `MANAGER_BIND_PATH` (`-m`) — path containing a manager checkout's `system/`

Relative values resolve against `docker/`, never your shell's cwd — `..` is
this app's root. Absolute paths also work. `docker_manage.sh` verifies the
resolved path before starting anything. `public/`, `vendor/`, and `bin/` are
never bound — an `index.php` or composer change needs a rebuild.

```bash
./docker_manage.sh -e <instance> -b up -d        # app code live
./docker_manage.sh -e <instance> -b -m up -d     # app + framework live
```

The two flags are independent and only cover their own layer: `-b` surfaces
`application/` changes, `-m` surfaces `system/` changes. Editing one layer
without its flag is a **silent no-op** — the container keeps serving the baked
copy. This bites hardest with migrations: add a file under
`application/modules/<m>/migrations/` while running `-m` only and
`manager/tools/plan` reports `pending:0` as if the file didn't exist. Pass both
flags whenever you're editing both layers.

**Never used for prod instances.** Production always runs the baked,
immutable image; the bind modes exist only to shorten the dev loop.

### Multi-dev shared checkout

For a shared integration box, the expected host tree is a git checkout owned
by one deploy user, group-readable (the app identity — `www-data`, uid 82
on Alpine, unless overridden via `APP_USER`/`APP_GROUP` — only needs
**read**), updated only via `git pull` on a shared integration branch — no
sftp, no manual copies. Give each developer (or each integration checkout)
its own instance so `-b` sessions never collide: unique
`HTTP_PORT`/`WS_PORT` in `<name>.docker.env` (when it publishes), unique
`DB_NAME` in `<name>.env`, and `CODE_BIND_PATH` pointing at that checkout.

### Rebuild boundary

- **Needs a rebuild:** `composer.json`/`composer.lock` changes, and any new
  class that relies on the composer classmap rather than CI3/MX's own
  module-path discovery.
- **Does NOT need a rebuild:** CI3 module controllers/models/views under
  `application/` — MX resolves these by file path convention at request
  time. Edit and refresh; that's it.

## Static analysis & unit tests (`tools` service)

PHPStan/PHPUnit/php-cs-fixer run through the `tools` service — the image's own
`vendor-builder` stage (composer plus the exact runtime PHP and extensions),
with the project tree mounted at `/work`. Dev dependencies land in the host
tree's `vendor/`; baked images never contain them (the build's
`composer install --no-dev` plus a runtime image with no composer at all).

The service lives in its own addon file, `docker/docker-compose.tools.yml`,
which `docker_manage.sh` adds only while `TOOLS_BIND_PATH` is non-empty in
`<instance>.docker.env` (the template sets `..`, the project root). Without
the key the service does not exist and compose answers `no such service:
tools` — the wrapper prints a note saying why. That is the intended state on
a server: the base compose file never mounts a host tree into a container.

Writing the tests themselves — the base classes, fixtures, and the DB-free vs
DB-backed choice — is covered in `testing.md`; this section is only how to run
them.

```bash
./docker_manage.sh -e <instance> --profile tools build tools   # once, and after Dockerfile changes
./docker_manage.sh -e <instance> run --rm tools composer install
./docker_manage.sh -e <instance> run --rm tools vendor/bin/phpstan analyse
./docker_manage.sh -e <instance> run --rm tools vendor/bin/phpunit
./docker_manage.sh -e <instance> run --rm tools vendor/bin/php-cs-fixer check --diff
```

`run` targets the profile-gated service directly — no `--profile tools`
needed — and `up` never starts it. `run` joins `appnet`, so
DB-backed tests reach the db/valkey services with no extra wiring. On Linux
hosts composer's writes (`vendor/`, an updated `composer.lock`) come out
root-owned — `chown` them back if that gets in your workflow's way.

### DB-backed unit tests

The suite runs in the `testing` environment: the committed `.env.testing`
holds the profile-independent config, and the gitignored `.env.testing.priv`
holds the DB block (`DB_HOST`/`DB_PORT`/`DB_DRIVER`/`DB_NAME`/`DB_USER`/
`DB_PASS`/`DB_CHAR_SET`/`DB_COLLATION`/`DB_COLLATION_CI` or `DB_LOCALE_CI`) —
more than just the password, because
`DB_HOST`/`DB_DRIVER` depend on which local DB profile (mysql/mariadb/postgres)
is active, and switching profiles shouldn't mean editing a tracked file. Copy
`.env.sample.testing.priv` to `.env.testing.priv` and uncomment the block for
your profile. Tests hit the instance's normal dev DB with namespaced,
self-cleaning fixtures.

The schema must exist. If the full stack has already run its migrations,
nothing to do; with only the db service up, migrate through the tools
service using the same testing env the tests will use:

```bash
./docker_manage.sh -e <instance> --profile postgres up -d postgres   # or your db profile
./docker_manage.sh -e <instance> run --rm -e CI_ENV=testing -e REQUEST_METHOD=GET \
    tools php -f public/index.php manager/tools/migrate
./docker_manage.sh -e <instance> run --rm tools vendor/bin/phpunit --testdox
```

One gotcha: single-file runs need absolute paths (`vendor/bin/phpunit
/work/tests/unit/auth/LoginTest.php`) because the CLI boot chdir()s to
`public/`.

> **Test error visibility.** `.env.testing` sets `APP_ENV=local`, so PHP
> errors surface in the PHPUnit output. Set `APP_ENV=testing` there (or pass
> `-e APP_ENV=testing`, which process env outranks) to silence them.

## First login on a fresh database

Migrations seed one admin user whose factory password is unusable until
claimed. Claim it once and store what it prints:

```bash
./docker_manage.sh -e <instance> exec php bash /var/www/html/bin/cli_run.sh manager/tools/claim_admin
```

The password prints once and cannot be shown again: write it into
`docker/env/<instance>.agent.env` (gitignored; template:
`docker/env/sample.agent.env`) as the command prints it, never into committed
files, and never filter or redact the output first. Then
log in through the normal auth endpoint to obtain an `api_key` for
`X-API-KEY` requests. The command refuses once the account is claimed;
details and invariants live in the `mgr-auth` skill (Bootstrap section).

CLI commands inside the running stack — always via `bin/cli_run.sh`, never
plain `php`:

```bash
./docker_manage.sh -e <instance> exec php bash /var/www/html/bin/cli_run.sh manager/health_checks
./docker_manage.sh -e <instance> logs -f php
```

## Valkey topology

Two Valkey instances per app instance:

| Instance | Holds | Policy | Persistence | Volume |
|---|---|---|---|---|
| `valkey-state` | **sessions** (db1) | `noeviction` | AOF (+RDB) | yes |
| `valkey-cache` | **cache + queues + pub/sub** (`LIB_REDIS`, db2) | `allkeys-lru` | none | no |

Sessions are durable (users must not be logged out on restart); the cache
side is evictable by design — a full cache on a `noeviction` store would make
**all** writes fail, so `LIB_REDIS` deliberately lives on the LRU instance.
Accepted tradeoff: queue entries riding `LIB_REDIS` are evictable under
memory pressure.

### Session save_path — required form

The CI3 redis session driver parses the password from **`auth=`** (not
`password=`) and the timeout only as `<int>.<int>`:

```
CF_SESS_SAVE_PATH=tcp://valkey-state:6379?timeout=10.0&prefix=mgr_session&database=1&auth=<valkey pw>
```

## Secrets layout & rotation

| What | Where | Reaches the app how | In `docker inspect`? |
|---|---|---|---|
| App credentials (`LIB_REDIS_PASSWORD`, `CF_SESS_SAVE_PATH`, `DB_PASS`, `CF_ENCRYPTION_KEY`, API keys) | `docker/env/<instance>.priv.env` (mode 600) | bind-mounted `ro` to `/var/www/html/.env.priv` | **No** |
| Non-secret config the app/entrypoint reads (incl. `DB_USER` — an identifier, not a secret) | `docker/env/<instance>.env` | `--env-file` + `env_file:` | Yes (no secrets here) |
| Docker-infrastructure-only config (ports, tags, build args, limits) | `docker/env/<instance>.docker.env` | `--env-file` interpolation only | N/A |
| Valkey server password | `docker/secrets/<instance>.valkey_password` | compose secret → `--requirepass` via entrypoint | **No** |
| DB passwords (bundled db profiles) | `docker/secrets/<instance>.db_password`, `.db_root_password` | compose secrets → `*_FILE` env | **No** |

No secret is ever in an image layer, a compose env-file, or `docker inspect`.

**Rotate the Valkey password** — update **both** files, then restart:

1. `printf 'NEW' > docker/secrets/<instance>.valkey_password`
2. In `docker/env/<instance>.priv.env`, set `LIB_REDIS_PASSWORD=NEW` **and** the
   `auth=` in `CF_SESS_SAVE_PATH=…auth=NEW`.
3. `./docker_manage.sh -e <instance> up -d` (recreates affected containers).
   Existing session keys survive on valkey-state (AOF).

**Rotate the DB password** — update `docker/secrets/<instance>.db_password`
**and**
`DB_PASS` in `.priv.env`, alter the DB user, then `up -d`.

On PostgreSQL the secret is read only when the cluster is first created, so
changing the file alone changes nothing. Set the new password as the
superuser first — interactively, so it stays off argv and out of the log —
then update both files and `up -d`:

```bash
./docker_manage.sh -e <instance> --profile postgres exec postgres psql -U postgres -c "\password <DB_USER>"
```

The superuser's own password works the same way (`\password postgres`).
Socket connections inside the container use `trust`, so an admin session
never needs it.

## Updating image pins

Every base image, the database images, the supercronic release, `pie.phar`
and the two PIE extensions are
pinned to an exact version. Never pick a new one from memory or by browsing
tag pages; run the pin report, which reads the pins from
`docker/Dockerfile` and the compose files, queries Docker Hub, GitHub and
Packagist, and never edits a file:

```bash
./docker_manage.sh -e <instance> run --rm -T [-e GITHUB_TOKEN] tools php bin/docker-pin-report.php [--hold-days=7]
```

For each pin it prints the pin itself, the newest tag at every series level
(`8.4.x`, `8.x`, `newest`) within the pin's own variant, and the newest tag
of any other release channel an official image publishes (`lts`, `stable`,
`innovation`…). Each line carries its release date and the series' support
window (LTS, end of active support, EOL) from endoflife.date. Floating tags
are listed but not compared. Exit code 1 means a lookup failed and that pin
was not compared. GitHub allows 60 unauthenticated requests an hour; export
a token as `GITHUB_TOKEN` on the host and pass `-e GITHUB_TOKEN` to lift it.
A newly pinned image needs an entry in the script's `UPSTREAM` map, or its
dates fall back to Docker Hub's push date.

Acting on it:

- **Wait out the hold window: no release younger than 7 days — the pin
  included.** Critical regressions surface in the first days after a
  release. `HOLD` is a confirmed upstream release date inside the window;
  while the pin itself is on hold, `previous` names the fallback in its
  series. `HOLD?` means no upstream date was found and Docker Hub's last
  push stood in — official images are rebuilt on every base-image update,
  so confirm the release date by hand. For MySQL and PostgreSQL the date
  matches the git tag, which can precede general availability.
- **Plan series moves by support window.** A series showing `active
  support ENDED` gets security fixes only; move before its EOL. The
  scaffold's PHP pin follows the newest series the framework has been
  verified on; a project on an older series the framework still supports
  (the `^8.3` floor) keeps its own pin and is the one to bump its patch
  releases, with nothing else to change.
- **The series level sets the review.** Inside the pin's own series
  (`8.4.x`) is routine; a newer minor or major needs its changelog read
  first.
- **Databases stay on an LTS series, never innovation/rolling** — a
  rolling series stops getting fixes when the next one ships. The `lts`
  alias names only the newest LTS, so an older still-supported LTS series
  reports `channel: none`. When production runs a managed database, the
  dev profile follows that server's engine version instead. A series bump
  (PostgreSQL 18 → 19, MariaDB 11.8 → 12.3) changes the on-disk data:
  PostgreSQL needs `pg_upgrade` or a dump/restore; MariaDB's first start
  after the bump runs `mariadb-upgrade`, and putting the old pin back is not
  a rollback (`docker-server.md`). A patch bump leaves the on-disk format alone.
  After any database tag change, re-run the load test in `docker-tuning.md`.
- **nginx stays on `stable`** (even minor), not `mainline` (odd).
- **Valkey:** profile the candidate before moving the pin —
  `bin/valkey-profile.sh -e <instance> --image valkey/valkey:<tag>` (see
  `docker-tuning.md`, "Load-testing a tier").
- **One Alpine version across images.** The report's last line flags a
  mismatch; bump them together. A security release published only on another
  Alpine is the exception: pin the vendor's tag.
- **Supercronic:** change the version in the Dockerfile's download URL,
  then regenerate the checksums per "Build gotchas" in
  `docker-internals.md`.
- **`pie.phar` and the extensions:** change the version in the Dockerfile's
  download URL and run `bin/pin-checksums.sh pie <version>` for the new
  SHA256; bump the `pie install` versions in the same step, then confirm
  with `php --ri <name>` in the built image.
- `composer:2` floats deliberately — it only runs in the discarded
  builder stage.

### Picking up base-image security fixes

Pins are tags, not digests, so upstream can republish the same tag with
patched OS packages (an Alpine library or binary) while the
version does not move. The pin report compares versions and stays silent
then, and nothing in `docker/Dockerfile` changes. The fix arrives by
rebuilding:

```bash
./docker_manage.sh -e <instance> build --pull --no-cache
```

`--pull` re-resolves each base tag to the registry's current image, which
is where the patched packages come from; `--no-cache` stops a cached layer
from keeping the old ones. A plain `build` reuses the local base image and
changes nothing.

Confirm the fixed version landed, for each image you publish and on the
architecture you publish it for (substitute the package the advisory
names):

```bash
./docker_manage.sh -e <instance> run --rm --no-deps --entrypoint sh php -c 'apk list --installed | grep -i "<package>"'
./docker_manage.sh -e <instance> run --rm --no-deps --entrypoint sh nginx -c 'apk list --installed | grep -i "<package>"'
```

Compare the printed version with the advisory's fixed version. If it is
still the old one, the official image has not been rebuilt yet. Waiting is
the default. To ship sooner, bridge the gap in `docker/Dockerfile` with a
temporary upgrade of just that package, in each stage that carries it
(`php-base`, and `nginx-app` before its `USER` line):

```dockerfile
RUN apk upgrade --no-cache <package>
```

Alpine's stable branch usually has the fix before the official image is
rebuilt. Rebuild and run the check above. Remove the line once the base
catches up: left in, it is a stale workaround that no longer does anything
and hides which image actually carries the fix.

Digest pinning is not used here: it would freeze the image at one build and
block exactly this fix. A project not bound to the framework's release
cadence may digest-pin its own copy and take on refreshing the digest.

## Resource limits & tuning

Every service has `mem_limit` + `cpus` (env-overridable in
`<instance>.docker.env`), and `memswap_limit` equal to `mem_limit`, so a cap is
hard even on a host with swap. Budgeting several instances on one host, how
each database engine is sized to fit its cap, and the fleet-wide cap are in
`docker-tuning.md` (server-readiness items: `docker-server.md`); this section
covers the PHP and nginx side.

FPM defaults to `pm=dynamic` (`PHP_PM_MODE=ondemand` frees idle workers)
with `pm.max_children` from `PHP_PM_MAX_CHILDREN` (20 dev / 50 prod
reference). PHP's `memory_limit` comes from `PHP_MEMORY_LIMIT` for the `php`
service and `PHP_CLI_MEMORY_LIMIT` for `ws`/`cron`/`cli` (256M each). All
four apply on recreate (`up -d --force-recreate php`), no rebuild. A CLI job
started from `php` — an async job, `RUN_MIGRATIONS`, or `exec php …
cli_run.sh` — inherits the `php` value, not the CLI one. The entrypoint
refuses to start `php` or `ws` on an invalid value; `cron`/`cli` don't run
it, so `php` logs a warning about a bad `PHP_CLI_MEMORY_LIMIT` at start.

Request body size is a project requirement, not a server knob, so it stays
baked: nginx's `client_max_body_size` and PHP's
`upload_max_filesize`/`post_max_size` (32M) are one setting in two files.
Size them to the project's real uploads, change both together, and rebuild
— the smaller one wins.

Size `PHP_MEM_LIMIT` from **measured** average worker RSS, not from PHP's
`memory_limit` (256M is a per-request ceiling, not a sizing input):
roughly `PHP_PM_MAX_CHILDREN × avg_RSS × 1.3 + OPcache shared memory
(128 MB)`. Reference: this stack measures ~32–34 MB per worker, making the
shipped `1024m` comfortable for 20 workers.

nginx's connection numbers are sized for the reference workload of ~200
long-lived WebSocket clients plus brief HTTP bursts — see the comments in
`docker/nginx/nginx.conf` (`worker_connections`, `worker_rlimit_nofile`) and
raise the compose `ulimits.nofile` together with `worker_rlimit_nofile` if
you ever increase them. WebSockets hold an nginx connection slot for their
whole lifetime but consume **zero** FPM children — they proxy to the `ws`
service, never to PHP-FPM — so size `PHP_PM_MAX_CHILDREN` from brief PHP
request concurrency only.

**Host prerequisites (production):** two Valkey-related kernel settings live
on the HOST (not container-settable) and Valkey warns at startup if missing:
`vm.overcommit_memory = 1` (via `/etc/sysctl.conf` + `sysctl`) and
transparent huge pages disabled.

## Runtime identity (APP_USER/APP_GROUP)

`php`, `ws`, `cron` and `cli` all run as `APP_USER:APP_GROUP` from the
instance's `docker.env` (default `www-data:www-data`, uid/gid 82 on this
Alpine base), set once as a compose `user:`. It is read at container
start, not build time: changing it needs no rebuild, just `up -d`, which
recreates the affected services. Nothing in these containers runs as root —
the FPM pool has no `user`/`group` of its own, so its master runs as the
identity too — and every `exec`/`run` inherits it without a `-u` flag.

Override it only when your storage is shared with something outside this
stack that already owns files under a different, fixed uid/gid (a
network mount also written by processes outside the containers, for
example), where reowning that storage isn't an option and the container's
identity has to match instead. Either form works:

- **Numeric** (`APP_USER=1001`, `APP_GROUP=1001`) — needs no user entry in
  the image. `HOME` is `/` and `log_check` reports `no passwd entry
  (uid 1001)` — cosmetic only.
- **Named** — the name must already exist in the image, so a custom one
  means adding it in your own Dockerfile, before the `php-app` stage. A
  custom named `APP_GROUP` must be added to the `nginx-app` stage too,
  since nginx runs with the same group; a numeric one needs neither.

**The `init` service** is the stack's only root step. It runs before the
four services on every `up` (and before every `run --rm cli`), creates the
log subdirectories on the `manager-logs` volume and chowns any entry not
already owned by the identity, then exits. It mounts nothing else, so it
never touches bind mounts, secrets or `.env.priv`. If it fails — typically a
named `APP_USER` the image doesn't know — the four services are created but
never started; `docker logs <instance>-init-1` says why.

**Bind mounts are yours to own.** `MEDIA_PATH` and `PRIVATE_PATH` (and any
other host directory you mount) must already be owned by — or writable for —
that uid/gid on the host; nothing in the stack chowns host storage, since
doing so is exactly what breaks a shared legacy mount. `<instance>.priv.env`
is a bind mount too: the `chmod 600` in "Your own instance" works only while
`APP_USER` owns the file; otherwise make it `root:<APP_GID>`, mode `0640`.

**nginx reads media through `APP_GROUP`.** nginx runs unprivileged as
uid 101 (the image's `nginx` user, set by the image itself) with
`APP_GROUP` as its group, set by its own compose `user:`. Nothing in it
runs as root, so there is no root master to reset the workers' groups. It
binds `:80` through Docker's per-container unprivileged-port setting,
which a container under `network_mode: host` doesn't get, so nginx can't
run on the host network. nginx is never the owner, and its
media mount stays read-only. Uploads the app writes are world-readable
(`0644` files, `0755` directories), so the default needs nothing. A tree
kept from other users works as long as it is group-readable: a `0750`
media root with `0640` files serves. A file only its owner can read
(`0600`) returns 403. The root's mode alone keeps app-written `0755`/`0644`
entries from host users outside the group, since they can't traverse it.

**`docker exec` takes the daemon's umask, not the container's.** Services
and `run` get `0022`, but an `exec`'d process inherits whatever umask
`dockerd` was started with. The image's `bin/cli_run.sh` sets `022` itself,
so framework CLI commands are covered; an ad-hoc `exec … sh` is not. Check
once per host — expect `0022`, and fix it where `dockerd` is started if
not:

```bash
./docker_manage.sh -e <instance> exec php sh -c umask
```

**User-namespace remapping** (`userns-remap`, rootless Docker) is host-level
hardening against a container escape, not a substitute for `APP_USER`:
every container on the daemon shifts by one fixed offset, so it cannot map
an instance onto a specific legacy host uid, and every bind-mounted
directory must be reowned into the remapped range.

## Logging

`CF_LOG_THRESHOLD` (see `docs/architecture/environment.md` for how env vars
resolve):

| Value | Use |
|---|---|
| 1 | Production — errors only |
| 2 | Dev default — errors + debug, skips per-request INFO/ALL boilerplate |
| 4 | Temporary — bump while chasing a bug, revert after |

### Retention — `manager/tools/log_prune`

Nothing rotates `/var/log/manager/{app,cli}` on its own: `app/` grows one
dated file per day forever, `cli/` appends to one file per async job
forever. The `api_log` table (one row per REST call) grows forever too.
`manager/tools/log_prune [streams=all] [dry_run=0]` gzips aged `app/`
files, deletes aged gz archives, copytruncates oversized `cli/` job logs,
and deletes `api_log` rows older than a cutoff (`streams`: `all` | `app` |
`cli` | `api`; `dry_run=1` prints the plan and changes nothing). `cron/` is
never touched — supercronic writes to stdout, which the compose `json-file`
driver already bounds.

Defaults (`system/package/config/lib_log_prune.php`, overridable via `mgr_env`):
`app/` compress after 7 days, `cli/` rotate at 50 MB — both non-destructive
(gzip in place / archive-then-truncate), so both default on. The three
stages that actually **delete** data — `app/` gz delete-after, `cli/`
archive `keep` and `api_log` rows (`MGR_LOG_PRUNE_API_DELETE_AFTER_DAYS`) —
default to **0 (off)** in the package itself, so a bare `composer update`
with no env changes never starts deleting an existing project's logs;
`sample/.env.sample` ships the recommended values (delete after 30, keep 3,
`api_log` 60) for a project that's copied it. Any threshold at `0` turns that
stage off — e.g. `MGR_LOG_PRUNE_CLI_MAX_SIZE_MB=0` if a project runs its own
`cli/` archive pipeline and only wants `log_prune` handling `app/`
(`streams=app` does the same from the command line, and leaves `cli/`
untouched; `streams=api` runs only the table stage).

Scheduling — same command everywhere, only the scheduler differs:

| Install | Line |
|---|---|
| Docker, `--profile cron` | already in `docker/cron/crontab` |
| Docker, no cron profile (small servers) | host crontab: `15 3 * * * /srv/<site>/docker_manage.sh -e <instance> exec -T php bash /var/www/html/bin/cli_run.sh manager/tools/log_prune` |
| Bare host | crontab as the app user: `15 3 * * * /home/<user>/app/bin/cli_run.sh manager/tools/log_prune` |

The bare-host `bin/linux/logrotate.conf` template still covers `cli/`
(`copytruncate`, since a detached job holds the file open) and `cron/`
(`create`, since each cron invocation opens the file fresh) — it never
covered `app/`, which `log_prune` fits better anyway (dated files need
age-based pruning, not size-based rotation). Never run both `log_prune`
and logrotate against `cli/` on the same install — either `log_prune`
(`streams=all`) alone, or logrotate for `cli/` plus `log_prune app`.

#### `api_log` — database retention

`streams=api` deletes `api_log` rows whose `time` is older than
`MGR_LOG_PRUNE_API_DELETE_AFTER_DAYS` days (0, the package default, turns
the stage off; `sample/.env.sample` recommends 60). It reads the table and
connection from `rest_logs_table` / `rest_database_group`, so a project that
renamed either needs no change. Unlike `app/` and `cli/`, which are debug
logs, `api_log` is also the record of which `uri` received which GET/POST —
size the window to how far back you review it.

Rows go in primary-key-range chunks of 10 000, never one large `DELETE`, so a
first run on a multi-GB table holds no long lock and writes bounded
binlog/WAL; a chunk that fails stops the stage and the next night resumes.
Run `log_prune api 1` first to see the row count. Expect a first run on a
large table to take a while, and run it off-peak.

**Deleted rows do not shrink the table on disk.** The space is reused by the
table but not returned to the operating system. Reclaiming it rewrites the
table, so it is a manual, deliberate step — `log_prune` never runs it:

| Engine | Command | Cost |
|---|---|---|
| MySQL / MariaDB (InnoDB) | `OPTIMIZE TABLE api_log;` | rebuilds the table; needs free disk for the copy |
| PostgreSQL | autovacuum makes the space reusable but returns none; `VACUUM FULL api_log;` returns it | takes an `ACCESS EXCLUSIVE` lock — every REST call's insert waits — and needs free disk for the rewrite |
| SQLite | `VACUUM;` | rewrites the whole database file and locks it |

InnoDB answers `OPTIMIZE TABLE` with `Table does not support optimize, doing
recreate + analyze instead` and status `OK` — the normal path, not an error.
With the bundled containers:

```bash
./docker_manage.sh -e <instance> --profile postgres exec postgres psql -U postgres -d <DB_NAME> -c 'VACUUM FULL api_log;'
./docker_manage.sh -e <instance> exec -T mariadb sh -c 'MYSQL_PWD="$(cat /run/secrets/db_root_password)" mariadb -uroot <DB_NAME> -e "OPTIMIZE TABLE api_log"'
```

On a `mysql` profile the service and client are both `mysql`. Use your
`rest_logs_table` if it is not `api_log`, and schedule the PostgreSQL one for
a maintenance window.

**Optional `time` index.** New installs get an index on `time` from the
original migration. Existing projects do not: the prune does not need it
(it finds the expired id range, then deletes by primary key), and adding one
is your call. To add it, write a migration of your own
(`manager/tools/migration_file`) whose `up()` is
`$this->add_index(table: 'api_log', columns: ['time']);` and `down()` is
`$this->drop_index(table: 'api_log', columns: ['time']);`. `add_index` is
idempotent, so it is also safe on an install that already has the index. On a
large PostgreSQL table, build it first without blocking inserts —
`CREATE INDEX CONCURRENTLY api_log_time_idx ON api_log (time);` — then run
the migration, which finds it by name and does nothing (the MySQL/MariaDB
name is `time`).

## Agent access & smoke-test module

Procedure only — credential values live in `docker/env/<instance>.agent.env`
(gitignored, mode 600; template `docker/env/sample.agent.env`). On a fresh
database run `manager/tools/claim_admin` first (see "First login" above).

1. Source `<instance>.agent.env` for `AGENT_BASE_URL`, `AGENT_USERNAME`,
   `AGENT_PASSWORD`.
2. Log in through the app's **normal** auth endpoint with those credentials.
   The response includes an `api_key`.
3. Send it as the `X-API-KEY` header on subsequent requests.

There is no separate token mechanism for agents — this is the same login →
API-key flow any client goes through.

`docker/php/smoke/` holds a thin CI3 module (`smoke`) of live-wiring probes
(`GET /smoke/async` dispatches a real async CLI job; `GET /smoke/whoami`
proves the full login → X-API-KEY chain). Probes only — no assertions,
fixtures, or reporting. Auth is the normal API-key
auth above, never a bypass, and every controller refuses with a logged 403
unless `ENVIRONMENT` is `local`, so the instance needs `APP_ENV=local` in
its env file. Two ways to use it:

```bash
# Baked into a local image (INCLUDE_SMOKE_MODULE=true, local images only):
./docker_manage.sh -e local build && ./docker_manage.sh -e local up -d

# Hand-copied for a -b instance (no rebuild needed):
cp -r docker/php/smoke/* application/modules/smoke/
```

With the flag `false` (the default), the module never enters an image layer
at all. `application/modules/smoke/` is gitignored specifically so the
hand-copy never gets committed — remove the directory when done.

## Troubleshooting

### Config behaves as if a value never loaded

Check what the app actually resolves — `.priv.env` values are invisible to
`printenv` by design (they reach the app as a mounted file, not process
env), and env files use last-key-wins so an empty-looking section proves
nothing:

```bash
./docker_manage.sh -e <instance> exec php bash /var/www/html/bin/cli_run.sh manager/tools/env_check
```

It reports per key which source won (process env, `$_ENV`, `.env.priv`,
`.env`) — values are never printed. Pass a key name to check a single key.

### Silent 500 with empty logs — the pre-logger fatal

**A failing bare `GET /` is a finding, not a wrong URL.** In the default
setup `/` routes to a REST controller, and every REST request runs the full
stack before any controller logic: bootstrap, routing, auth machinery, and a
DB **write** (the api_log insert). So a bare `/` is a legitimate end-to-end
health probe — it surfaces a dead DB connection or missing schema
immediately. If `/` 500s, do NOT go hunting for the "correct" entry point;
the failure is app-wide and path-hunting just produces identical 500s.

The visibility ladder for a failing request, in order:

1. `docker logs <instance>-php-1` — PHP `error_log` → container stderr.
2. `/var/log/manager/{app,cli,cron}` in-container — the app's own log.
3. `application/logs/` — CI3's default location (normally unused here).

**All three empty does NOT mean no error.** Two different causes, and they
need opposite responses — separate them first:

```bash
./docker_manage.sh -e <instance> exec php bash /var/www/html/bin/cli_run.sh manager/tools/log_check
```

If it reports the log cannot be appended to, logging itself is broken and
every channel above is meaningless: CI opens the file with a silenced
`fopen()` and `log_message()` discards the result, so nothing reports it. The
usual cause is a command run with an explicit `-u root` creating a
root-owned `log-<date>.log` that php-fpm (running as `APP_USER`/`APP_GROUP`
— `www-data` by default) then cannot write — fix it by re-running `init`,
which reowns the volume without restarting anything else:
`./docker_manage.sh -e <instance> up -d init`. Run `log_check` itself as the
app identity — `exec` into `php`/`ws`/`cron`/`cli` does so automatically, so
this only bites under an explicit `-u root` (see `mgr-docker-ops`): root
appends to anything and will report success on the exact state that is
failing.

If it reports the writes land, the failure happens *before* the app's logging
subsystem initializes, so nothing can record it. Don't keep re-checking the
same channels; escalate instead:

1. Flip `display_errors`/`display_startup_errors` on (`local` instance only).
   If the body is STILL empty, the error handler itself is failing too — go
   straight to step 3.
2. Enable `db_debug` on the DB config so connection failures surface.
3. Use the silent-fatal probe (see the `mgr-live-probes` skill,
   `references/silent-fatal-probe.md`) — a try/catch + shutdown-function
   wrapper that forces out both catchable throwables and true fatals.

**Known signature: `Call to a member function ... on false` deep in the
query builder** (`real_escape_string() on false`, `result_array() on
false`). This always means the same thing: the DB **connection** itself
never succeeded, and with `db_debug` off the connect failure was swallowed —
`conn_id` stays `false` and the first query fatals with this misleading
TypeError instead of a clean "could not connect". Don't chase the query
builder. Check what the app resolves for the DB credentials
(`manager/tools/env_check` — no key = framework must-haves, includes all
`DB_*`), then `db_debug`. A docker smoke test burned a full debug session
tracing this exact signature to a `DB_PASS` that silently resolved to null.

**The line to grep for a dead DB is `Unable to connect to the database`** —
written by the driver on every failed connect, in both environments and
regardless of `db_debug`. It repeats once per connection the request opens,
then the request dies on the *derived* error, which is what the last line
shows. An unresolvable `DB_HOST` on a plain login, production, verbatim:

```
ERROR - <ts> --> Severity: Warning --> mysqli::real_connect(): php_network_getaddresses: getaddrinfo for <host> failed: Name has no usable address …/mysqli_driver.php 211
ERROR - <ts> --> Unable to connect to the database
ERROR - <ts> --> Severity: error --> Exception: Call to a member function real_escape_string() on false …/mysqli_driver.php 401
```

Postgres writes the same three, with `pg_connect(): … could not translate host
name` and `Exception: pg_escape_literal(): Argument #1 ($connection) must be of
type PgSql\Connection, false given …/postgre_driver.php 318`. Search the
*second* line, not the third: the third is engine- and call-site-specific,
while the second is the actual cause and is identical everywhere.

The client gets `500` with `{"status":0,"message":"An unexpected error
occurred."}` in production, and the driver's own `pg_connect()` /
`real_connect()` message under `local`.

**A 500 under `local` whose message says `… is deprecated since 8.x`.**
Not a framework fault. `local` reports every severity, deprecations
included, and the error handler renders any reported error as a `500` and
stops the request; the other environments mask deprecations. The message
names the function and the line, and the fix is the replacement it names.
It shows up when a project moves to a newer PHP series.

**Known signature: `Cannot modify header information — headers already
sent`.** Not a header problem. It means output was already written, which in
practice means the request ran away: an infinite loop, a runaway query, or
building something large (an Excel export) past the memory limit. The line
names the symptom and never the cause — look for what produced output before
it, at the file and line the *first* output came from, which the message
reports in parentheses.

**A production 500 with an empty body.** Two paths answer with no body at all,
by accepted trade-off: an exception thrown in a **controller constructor**, and
a true **fatal** (memory exhaustion). CI's own handlers own both and render
only when `display_errors` is on, so production gets a body-less 500 rather
than the usual `{"status":0,"message":"An unexpected error occurred."}`.
**Both are logged** — go to the app log for the cause; nothing else needs
diagnosing.

The same fatal under `local` is the more confusing one: it answers HTTP
**200** with an HTML `Fatal error` dump, and the app log holds only the
`Cannot modify header information` line above. The actual cause is on container
stderr only (`docker logs <instance>-php-1`).

`opcache.validate_timestamps=0` is baked into every image. If you edit a PHP
file and re-test WITHOUT `-b`/`-m` mode active, PHP still serves the old
bytecode — until the FPM master reloads (`kill -USR2 1`) or the container is
recreated from a rebuilt image. Easy to misread as "my fix didn't work".
Before trusting a negative test result, check: was this container running
before the edit, and is the relevant bind mode active? Under `-b`/`-m` the
dev ini enables timestamp validation, so edits apply on the next request and
this confusion can't happen.

### Host cron calling into a Docker instance

For an instance that doesn't run the `cron` profile (see "Retention" above
for the worked example, `manager/tools/log_prune`), scheduling from the
host's own crontab:

- Use `exec -T php`, not `run cli` — `php` is already up and
  `compose exec` respects the service's `user:` (the app identity, never
  root); `run cli` starts a fresh container on every tick, re-runs `init`
  via `depends_on`, and fights the `cli` service's hard-coded `tty: true`.
- Pass `-T` — cron has no TTY to allocate.
- Absolute paths everywhere, and set `PATH=` in the crontab if `docker` is
  not on cron's default path.
- The crontab's owner needs Docker socket access — root-equivalent on this
  host, same as running `docker` directly.
- Unlike routing the job through host logrotate/cron against the volume
  path on disk, this runs the command in-container as the app identity
  through the normal volume mount — no host-side ownership to reconcile.

### Testing a profile service with different config — favor the whole stack

To test `ws` (or `cron`) with a temporarily different setting (e.g.
`WEBSOCKET_MAX_CON=1` for a capacity test), edit the instance's `.env`
directly — it's gitignored, so there's nothing to revert carefully, just
change it back when done — and bring the profile up normally:

```bash
./docker_manage.sh -e <instance> -b -m --profile ws up -d
```

Prefer this over a standalone `docker compose run` override of just that
one service. Running the whole stack exercises the real topology (nginx's
reverse proxy included) exactly as it runs in practice, so a wiring bug
between services doesn't go unnoticed because the test path skipped it.

A standalone one-off (`run --rm -e VAR=value ws`) also has a sharp edge:
`docker compose run` does not grant the service's default network alias —
only `up` does. The one-off container is invisible under the hostname `ws`,
so nginx's reverse proxy — which resolves its upstream by that exact
service name — fails every request with `Host not found` / `502`, even
though the container itself is healthy and reachable by its own container
name. `--use-aliases` works around it, but reaching for the whole-stack
approach above avoids the problem entirely instead of routing around it.
