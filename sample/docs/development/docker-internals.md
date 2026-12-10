# Docker stack — internals (for anyone editing files under `docker/`)

> Scope: conventions, hard rules, and earned gotchas for *developing* the
> stack — editing the Dockerfile, compose files, configs, or
> `docker_manage.sh`. For running and operating it, see `docker.md`.

## Comment style — files under `docker/` and `docker_manage.sh`

Comments in these files are written for the person implementing/running the
stack — configuring it, deploying it, debugging it live — not for someone
redesigning it. State the value, the constraint, and what breaks if it's set
wrong.

**Discovery runs one direction: this file points at the config file, never
the other way around.** A comment inside a `docker/` config/build file must
never say "see docker-internals.md" or point to any doc. If a comment feels
like it needs that pointer, the content belongs here instead.

- **1–2 lines per comment.** Up to **4 lines** for a misconfiguration
  warning stated as a direct constraint/consequence ("must stay above X, or
  Y breaks"), not a design justification.
- **Nothing gets deleted outright — it moves.** When trimming a config-file
  comment, confirm the removed knowledge is captured here in an entry that
  leads with the exact file path, so it's findable by searching for the file.
- No history (dates, session labels, "the operator decided X"), and never
  address a comment to an LLM/agent.

## File map

| Path | What it is |
|---|---|
| `docker-compose.yml` | Core services + all profiles. The only compose file loaded unconditionally. |
| `docker-compose.dev-bind.yml` | Opt-in override, only loaded with `-b`/`--bind`. See "Never bind" below before touching it. |
| `docker-compose.manager-bind.yml` | Opt-in override, only loaded with `-m`/`--manager-bind`. Same caution. |
| `docker-compose.tools.yml` | Addon: the `tools` service and its `composer-cache` volume. Loaded by `docker_manage.sh` only while `TOOLS_BIND_PATH` is non-empty in `<instance>.docker.env`. |
| `docker-compose.ports.yml` | Addon: nginx's published ports. Loaded only while `HTTP_PORT` or `WS_PORT` is non-empty in `<instance>.docker.env`; the base file publishes nothing. |
| `docker_manage.sh` (repo root) | The only supported entrypoint — computes per-instance file paths the compose file depends on. |
| `env/sample.docker.env`, `env/sample.env`, `env/sample.priv.env`, `env/sample.agent.env` | The four committed templates (short comments by design — per-var background lives in "Env template notes" below). Every other file under `env/` is a per-instance, ignored instantiation. |
| `postgres/entrypoint.sh`, `postgres/initdb/` | The `postgres` service's root wrapper and its init hooks — see "`docker/postgres/entrypoint.sh`" below before touching either. |
| `nginx/bin/nginx-runtime.sh`, `nginx/docker-entrypoint.d/` | nginx's runtime config: the script renders it in the `nginx-init` service and checks it in nginx's entrypoint hooks, which also warn on the host's ptrace scope — see "`docker/nginx/bin/nginx-runtime.sh`" below. |
| `bin/db-backup.sh` (repo root) | Host-side backup of every labelled database container — see "`bin/db-backup.sh`" below. |
| `php/smoke/` | The smoke-test module's **committed source**. Never ignored anywhere — if you ever see an ignore rule that would catch it, that's a bug; stop and report it. |

### Which Compose mechanism for what

The base `docker-compose.yml` must stay safe to run on its own: a server may
run a copy of it with no other file. Pick the mechanism by what has to be
optional:

- **Profile** — an optional service chosen per run. Compose interpolates and
  validates the whole model at load, before profiles pick what starts, so an
  inactive service's `${VAR:?…}` still aborts. Don't put `:?` on a
  profile-gated service's variables: default them and validate inside the
  container (the postgres wrapper does).
- **Addon file** — a per-deployment difference whose absence must be total
  (`tools`, published ports, the `-b`/`-m` code binds). `docker_manage.sh`
  passes every file with an explicit `-f`, which also turns off Compose's
  automatic `docker-compose.override.yml`; selecting an addon by a
  `docker.env` key is this stack's own layer.
- **`include:`** — assembles a model from modules, unconditionally; a `:?`
  error still fires through it. Not a way to make something optional.
- **Anchors / `extends`** — reuse. Anchors are file-local, so an addon
  restates what it needs.
- **`config --no-interpolate`** — can flatten several files and keeps
  `${VAR}`, but normalizes the result (adds `name:`, sorts keys, drops
  comments and anchors), so a hand-reviewable copy of the file is lost.

## Hard rules

- **Never bind `vendor/` or `bin/` in the `-b`/`--bind` override
  (`docker-compose.dev-bind.yml`).** `vendor/` is composer-managed,
  read-only, and the override's design assumes it can't drift from what's
  baked into the image. `bin/` must keep the image's Alpine-corrected
  `docker/php/bin/cli_run.sh` (see "the ONLY cli_run.sh" below) — binding
  the repo's `bin/` over it silently reintroduces a path bug that only
  manifests on Alpine, so it looks fine locally and fails in the container.
  - **Narrow, deliberate exception:** `docker-compose.manager-bind.yml`
    binds `vendor/ixaya/manager/system` specifically — nothing else under
    `vendor/`, never `bin/`. This is safe *only* because `ixaya/manager`
    declares no composer `autoload` section and nothing under `system/`
    uses a PSR-4 namespace — it's loaded by CI3/MX path-convention
    discovery exactly like `application/`, so there's no classmap to go
    stale. Do not extend this pattern to any other vendor package without
    re-verifying that same autoload-free precondition — an
    autoload/namespace-based package would silently break on new classes
    while bound.
  - **The `tools` service is not an exception either.** It mounts the whole
    project tree (`vendor/` and `bin/` included) at `/work` — a
    build/analysis sandbox, never a runtime service; the bind rules above
    protect the runtime services' `/var/www/html`, which `tools` never
    touches. It lives in `docker-compose.tools.yml`, never in the base file:
    its bind has no default, so a base file run on its own (a server's copy)
    can never mount a host tree.
- **`docker-compose.dev-bind.yml`/`docker-compose.manager-bind.yml` must
  bind every service that uses `*app-image`, including one-off `cli`, not
  just the long-running `php`/`ws`/`cron`.** `cli` was left out of both
  files from the original commit that introduced them — a plain oversight,
  never a deliberate exclusion (no design note anywhere scopes these files
  to long-running services only). It went unnoticed because `cli` still
  boots fine against the baked image; it just silently serves stale
  `application/`/`vendor/ixaya/manager/system` instead of your `-b`/`-m`
  checkout. This is exactly the path `docker.md`'s `migrate`/`claim_admin`
  instructions run (`run --rm cli`), and it's also the only way to see a
  `.dockerignore`d module like `probes/` at all — that module never enters
  a build context, so a rebuild can't compensate for a missing bind either.
  If you ever add another service on `*app-image`, bind it here too.
- **Never patch `vendor/`.** It's composer-managed; a local patch is
  silently discarded on the next `composer install`/rebuild. Fixes belong in
  the app layer (`application/`, a version bump, or an upstream issue).
- **`RUN_MIGRATIONS`/`WAIT_FOR_DB` reach containers ONLY via the explicit
  `environment:` block in `docker-compose.yml`**, not via the bulk
  `env_file:` load — `entrypoint.sh` reads them from the container's real
  process environment, and that block is what puts them there even though
  both vars live in `<instance>.docker.env`. **Never remove that block** without
  moving both vars into `<instance>.env`, or the entrypoint's checks silently
  stop
  working.
- **The app identity is compose-only: one `user:` on `*app-image`, no build
  arg, no pool `user`/`group`.** A new service on `*app-image` inherits it;
  never give one its own `user:`, and never re-add `user =`/`group =` to the
  pool — a non-root FPM master can't switch users anyway. The build
  runs `php-fpm -t -R` only because that step is root and FPM refuses to
  validate a user-less pool as root.
- **`init` is the only root step, and it mounts only `manager-logs`.** Every
  service on `*app-image` must `depends_on` it with
  `service_completed_successfully`, or it can start against an unowned
  volume (`entrypoint.sh` then dies on the unwritable log dir). Don't mount
  bind sources, secrets or `.env.priv` into it: it runs as root, and host
  storage ownership is deliberately the operator's. A new volume the app
  must write to joins `init`'s mounts and its `find … chown`.
- **`WEBSOCKET_PORT` is dual-consumer and must stay in `<instance>.env`, never
  `<instance>.docker.env`.** It's read by the PHP app itself (the ws server's
  actual bind port) *and* by compose at render time for the `ws`
  healthcheck. Moving it to `.docker.env` silently breaks the app's bind
  port while the healthcheck still renders fine — the app-level breakage
  goes unnoticed until the ws service fails to bind.
- **Every service merges `<<: [*security, *fleet]`, and `memswap_limit`
  repeats its own `mem_limit` expression exactly** (same variable, same
  default). A new service that only merges `*security` silently escapes the
  `CGROUP_PARENT` fleet cap; a `memswap_limit` that drifts from `mem_limit`
  either lets swap extend the cap or makes compose reject the service
  (`memswap_limit` below `mem_limit`).
- **Database tuning lives in the service's `command:` flags, sized from
  `docker.env`** — the same idiom as Valkey's `--maxmemory`. The engines
  never read their cgroup limit, so every sized flag must still fit inside
  that service's `*_MEM_LIMIT`; change the two together.
  `docker-tuning.md` has the sizing model and the measured defaults.
  The postgres `command:` must start with `postgres` (or a `-` flag): any
  other first word replaces the server, and the image's entrypoint skips
  its init logic.
- **Never set `CF_LOG_PATH` in any `docker/env/*.env` file.** Docker uses
  `MGR_LOG_PATH` exclusively (unified root, `manager-logs` volume at
  `/var/log/manager`); `CF_LOG_PATH` is legacy/on-prem-only. `config.php`
  gives `CF_LOG_PATH` precedence when both are set, so reintroducing it
  wouldn't error — it would silently pin the framework log to a
  non-mounted path while `cli/` continues on the unified root, splitting
  the streams without warning.

## Secrets audit — the standing definition (do BOTH layers)

Whenever a change touches how a secret reaches a container (compose
`secrets:`/`environment:`, a `command:`/entrypoint argument, an env file, or
the Dockerfile), verify no credential leaks — **both ways**. Grep for the
actual credential **values** (read them from `docker/secrets/<instance>.*` and
`docker/env/<instance>.priv.env`), not just the words `password`/`secret`,
across
every running `<instance>-*` container:

- **Layer A — `docker inspect`.** The value must appear nowhere; only secret
  *file paths* (`/run/secrets/…`, bind-mount `Source`) are acceptable.
- **Layer B — `docker top <container>` AND host `ps aux`.** The value must
  not appear in any process's argv either.

Layer B is not optional and easy to forget: an inspect-only audit passes
while a password sits in plain `ps` output — exactly how a Valkey
`--requirepass <pw>` argv leak once survived several audits. "Both layers,
values not names" is the definition of a passing secrets audit.

**A check that errors reads as clean.** `docker top <c> -eo args` fails
("Couldn't find PID field") — piped into `grep -q`, every value "passes".
Use plain `docker top <c>` or `-eo pid,args`, and make each layer prove it
can see something first: grep a string that must be there (the server's own
process name) before trusting an empty result for the secret values. Count
the values you audit, too — a count lower than the secrets you meant to check
is how a skipped one shows up. Secrets generated inside a container (the
MariaDB image's healthcheck password in `/var/lib/mysql/.my-healthcheck.cnf`)
belong in the value list alongside the files.

## Env var placement — check before adding any new var

Every instance has a base file plus three per-instance files, split by
actual consumer, not by "feels secret or not". The rule:

1. **Does the PHP app read it** (`mgr_env`/`getenv` anywhere under
   `application/` or the vendor framework)? → the base `.env.<instance>` for its
   normal value; put it in `<instance>.env` ONLY when docker needs a value that
   differs from that base (overrides load last and win).
2. **Does a script running INSIDE a container read it** (currently only
   `docker/php/entrypoint.sh`)? → `<instance>.env`. (`entrypoint.sh` sees
   everything `env_file:` bulk-loads, which is now the base `.env.<instance>`
   and `<instance>.env`.)
3. **Is it ONLY ever referenced as `${VAR}` inside the compose files or by
   `docker_manage.sh` itself** (ports, image tags, build args,
   `mem_limit`/`cpus`, bind-mount source paths)? → `<instance>.docker.env`.
4. **Is it a credential** (anything that would be bad in `docker inspect`)?
   → `<instance>.priv.env`, regardless of 1–3.

**Before moving or reclassifying an existing var**, grep every `${VAR...}`
in the compose files against where it's actually defined across all four
file types — compose interpolation can only read `--env-file`-supplied
files, never the bind-mounted priv file, and a var that's interpolated but
defined only in `.priv.env` silently resolves empty.

**Diagnosing env from inside a container: use `manager/tools/env_check`
(or `mgr_env()`), never `printenv`/`getenv`** — see Troubleshooting in
`docker.md`.

### Env template notes (background stripped from the template comments)

The `env/sample.*` templates deliberately carry only short comments; the
per-var background lives here.

`sample.env` — the ONLY file that is both passed to compose via `--env-file`
AND injected into php/ws/cron/cli via `env_file:`. Its values ARE visible in
`docker inspect` — by design; it's the non-secret file.

Layout: docker OVERRIDES only. The base non-secret config is NOT restated
here — it comes from `../.env.<instance>` (a copy of root `.env.sample`),
which compose loads FIRST in the `env_file:` list; this file loads AFTER and
its keys win. Root `.env.sample` is the single source of base values, so the
two can never drift (this replaced an earlier full mirror that did drift).

- **"Docker specific"** — keys whose value ALWAYS differs in docker
  (`MGR_LOG_PATH`, `CACHE_ADAPTER=redis`, `CF_SESS_DRIVER=redis`,
  `WEBSOCKET_*`, instance identity). Includes
  **`CF_LOG_PATH=`** cemented empty: docker must be empty (it logs under
  `MGR_LOG_PATH`) and a project's base is not guaranteed to leave it empty,
  so docker asserts it rather than trusting the base. Never "fix" these to
  match the root sample.
- **"Docker deployment-dependent"** — groups valid only with a bundled
  service: the `LIB_REDIS_*` group (bundled `valkey-cache`) and the `DB_*`
  block (bundled db profile, the engine's driver, charset and collation
  keys included). An instance on an external Valkey/Redis or an
  external/managed DB deletes the matching group and sets those keys in the
  base `../.env.<instance>`.

Refreshing after the root sample changes needs NO action here — the base is
loaded from `../.env.<instance>`, not copied in. Only add a key to this file
when docker's value must differ from that base.

- `MGR_LOG_PATH` — unified root for all Manager log streams; the app
  derives `app/` and `cli/` subdirs from it; the entrypoint creates both on
  boot. Trailing slash required.
- `DB_*` — the bundled engine's full key set, in the `DB_*` block: host,
  port, `DB_DRIVER` (`pdo/pgsql`, or `pdo/mysql` also for MariaDB), charset
  and the three collation/locale keys. Empty values there still override
  the base. With the block deleted for an external database, the base's
  values apply. The image also ships the native `mysqli`/`postgre`
  extensions — see database.md for the trade-off.
- `LIB_REDIS_HOST`/`LIB_REDIS_PORT`/`LIB_REDIS_SOCKET_TYPE` — the bundled
  `valkey-cache`'s address: its port is fixed by its config, and no socket
  is mounted.
- `CACHE_ADAPTER` — MUST stay `redis` so cache/queues/pub-sub all use the
  LIB_REDIS connection (they share one connection by design — the cache
  adapter cannot be pointed at a different host than `LIB_REDIS_*`).

`sample.docker.env`:

- `PHP_PM_MAX_CHILDREN` — runtime, takes effect on recreate; 20 dev / 50
  prod reference. The entrypoint derives start/spares from it. Size
  `PHP_MEM_LIMIT` from MEASURED worker RSS (`docker.md` tuning section).
- `HEALTHCHECK_INTERVAL` — steady-state interval for every service's
  healthcheck; takes effect on recreate, no rebuild. Docker probes every 5s
  during each `start_period` regardless, so `depends_on: service_healthy`
  ordering doesn't slow down with a longer interval, and outside Swarm
  nothing restarts an unhealthy container — the status only feeds
  `docker ps` and any external monitor. FPM keeps `/ping` out of its access
  log (`access.suppress_path`), so the interval carries no log cost.
- `PHP_PM_MODE` — runtime, `dynamic` or `ondemand`; anything else and the
  entrypoint refuses to start `php`. The derived start/spare values apply
  to `dynamic` only.
- `PHP_MEMORY_LIMIT` (`php`) / `PHP_CLI_MEMORY_LIMIT` (`ws`, `cron`, `cli`)
  — runtime, PHP's `memory_limit`. Compose passes the CLI value to the
  three CLI services as `PHP_MEMORY_LIMIT`, which `10-app.ini` reads, and
  to `php` under its own name only so its entrypoint can warn about it.
- `NGINX_NOFILE` — container FD ceiling; must stay ≥ nginx.conf
  `worker_rlimit_nofile`, raise both together.
- `HTTP_PORT`/`WS_PORT` — select the ports addon: either one non-empty
  includes it, and its `:?` guards then require both. Both deleted means
  nginx publishes nothing.
- `PUBLISH_IP` — only read by the ports addon. Empty binds the published
  ports on every interface; the compose `${PUBLISH_IP:+${PUBLISH_IP}:}` form
  drops the prefix entirely when empty, which is what keeps the
  all-interfaces default.
- `NGINX_TRUSTED_PROXIES`/`NGINX_REAL_IP_HEADER` — reach `nginx-init` and
  nginx only through the compose anchor `x-nginx-runtime-env`, both
  defaulted empty there; the header's `X-Forwarded-For` default lives in
  `nginx-runtime.sh` (section below), not compose. Runtime, not build args:
  `up -d` to apply.
- `CGROUP_PARENT` — empty = Docker's default placement. A slice name under
  the `systemd` cgroup driver, a path under `cgroupfs`.
- `MYSQL_*`/`MARIADB_*`/`POSTGRES_*` limits and engine knobs — bundled db
  profiles; sized together, see `docker-tuning.md`.
  `MARIADB_TMP_TABLE_SIZE` feeds both `tmp_table_size` and
  `max_heap_table_size`.
- `VALKEY_*_MAXMEMORY` — passed as a `command:` argument, not env.
- `MEDIA_PATH`/`PRIVATE_PATH` — host bind-mount SOURCE paths; the container
  only ever sees the fixed TARGET.
- `POSTGRES_DATA`/`VALKEY_STATE_DATA`/`MARIADB_DATA` — the same, for the
  three stateful services; empty falls back to the named volume
  (`${VAR:-name}` treats empty as unset). Relative paths resolve against
  `docker/`, which every instance of one checkout shares — hence the
  instance name in the documented server value.
- `RUN_MIGRATIONS` — set `true` on exactly ONE php instance to migrate on
  boot.
- `INCLUDE_SMOKE_MODULE` — build arg; local images only.
- `TOOLS_BIND_PATH` — selects the tools addon as well as being its bind
  source: empty or absent, `docker_manage.sh` leaves the addon out and the
  `tools` service does not exist. `TOOLS_MEM_LIMIT`/`TOOLS_CPUS` only apply
  while it is included.

`sample.priv.env` — the `MUST equal docker/secrets/<instance>.*` pairings are
load-bearing: `LIB_REDIS_PASSWORD` ↔ `<instance>.valkey_password`, `DB_PASS` ↔
`<instance>.db_password`. `CF_SESS_SAVE_PATH` embeds the same Valkey password
via
`auth=` — the CI3 redis session driver parses `auth=` (NOT `password=`) and
requires timeout in `<int>.<int>` form. `DB_USER` is deliberately NOT here
(identifier, not a secret — and compose interpolation for
`MYSQL_USER`/`POSTGRES_USER` can only read `--env-file`-supplied files,
never the bind-mounted priv file).

`sample.agent.env` — consumed entirely OUTSIDE docker by whoever drives the
smoke-test endpoints. Instance copies are mode 600 and ignored, like every
other secret-bearing file here.

## Build gotchas (things that have already broken once)

- **Restricting nginx's PHP location to `index.php` alone isn't enough —
  any other `.php` under `public/` must also be explicitly denied.** Without
  a `deny all` catch-all, an unmatched `.php` falls through to `location /`'s
  `try_files` and gets served as a downloadable static file — raw source.
- **`supercronic`'s download URL must use `${TARGETARCH}`**, not a hardcoded
  arch. `TARGETARCH` is populated automatically by BuildKit; declare
  `ARG TARGETARCH` in the stage before using it.
- **The supercronic download is verified against a per-arch `sha256sum` pin,
  and the pins are generated only by `bin/pin-checksums.sh supercronic`** —
  never by hand, from memory, or by copying GitHub's asset digest. The
  provenance chain matters: aptible publishes only a **SHA1** per arch in
  the release notes (author-authored, independent of the asset bytes), and
  GitHub's SHA256 `digest` is *computed from the asset bytes* — it
  self-heals if a hijacked token swaps the binary, so it's not an
  independent attestation. The script (1) reads aptible's SHA1 from the
  release notes, (2) downloads and verifies against that SHA1, (3) computes
  the SHA256 of the *verified* binary. To bump: change the version in the
  Dockerfile's download URL, run `bin/pin-checksums.sh supercronic <version>`,
  paste its printed `case` block over the pins. The script is a
  host/maintenance tool — NOT part of the image build; the repo-root `bin/`
  is never copied into any image.
- **Extension versions (`redis`, `msgpack`) are pinned, not
  latest, and installed with a SHA256-pinned `pie.phar`** (bump steps in the
  Dockerfile comment). The `pie.phar` pin is generated by
  `bin/pin-checksums.sh pie <version>`: php/pie publishes no author-side
  hash, so the script instead requires a GitHub *immutable* release (assets
  cannot be swapped after publication) and a download matching its digest —
  the one case where the release's own digest is acceptable. Read running
  versions empirically from a built image
  (`php -r 'echo phpversion("redis");'`) before bumping — never guess.
- **`opcache` is installed only below PHP 8.5.** From 8.5 it is built
  into the binary and always loaded, and `docker-php-ext-install opcache`
  fails the build; the Dockerfile's extension step appends it only when
  `PHP_VERSION_ID < 80500`.
- **Composer runs only in the `vendor-builder` stage; the runtime `php-app`
  stage has no composer.** Both descend from `php-base`. Never collapse
  this back into a single stage — that reintroduces the composer binary and
  its cache (~114MB) into the runtime image.
- **`www.conf` and `10-app.ini` read their tunables as `${VAR:-default}`,
  and an empty value does not fall back.** FPM refuses an empty
  `pm.max_children`; PHP warns on an empty or invalid `memory_limit` and
  runs at 128M. So compose always passes `${VAR:-default}` (never empty),
  the default lives in both compose and the file — change both — and the
  entrypoint validates the memory format, which PHP itself only warns on.
- **The `conf.d/` and `fpm.d/` `COPY`s carry `--chmod=644`**, and so do
  nginx's `nginx.conf` and `conf.d/`. A `COPY`
  takes the build context's file mode, so a checkout made under umask 077
  bakes `0600` files the app identity can't read — and PHP skips an
  unreadable scanned ini without a warning (non-root nginx refuses to
  start instead). `644` on a directory `COPY` is
  safe only while the source holds no subdirectories (they'd lose `x`); the
  `application/` and `public/` trees use `--chmod=u=rwX,go=rX` instead, where
  `X` gives every directory the execute bit and leaves a file's as it was.
- **nginx is never root, so every path it writes is uid 101's.** The image
  sets `USER 101`; compose's `user:` keeps that uid and sets the group. A
  tmpfs keeps the mode of the image directory it covers but is always
  owned by root, so a `chown` in the Dockerfile doesn't reach it: hence the
  `uid=101,mode=0700` option on `/var/cache/nginx`. The pid file lives in
  `/tmp`, the one `1777` tmpfs. A new write path needs the same.
- **Request body size is one setting in two files.** nginx.conf's
  `client_max_body_size` and `10-app.ini`'s
  `upload_max_filesize`/`post_max_size` stay baked: change them together
  and rebuild, or the smaller one wins.
- **`.dockerignore`'s `docker/` allowlist is scoped to exactly the subdirs
  the Dockerfile `COPY`s** (`docker/php/`, `docker/nginx/`). Never widen it
  to a blanket `!docker/` — that reintroduces `docker/secrets/` and
  `docker/env/*.priv.env` into the build context.
- **Server data never enters the build context.** `private/` is not
  allowlisted and `public/media/` is excluded: both are bind-mounted at
  runtime (`PRIVATE_PATH`, `MEDIA_PATH`), and `COPY public/` would otherwise
  bake a checkout's uploads into both images. A service that touches either
  store needs its mount — `cron` runs its jobs in-process, so it mounts both.
- **`sockets` needs `linux-headers`** in the build-deps virtual package —
  without it `docker-php-ext-install sockets` fails on base Alpine.
- **The stock `nginx` image ships its own `default.conf`** with a `:80`
  server block that shadows a custom vhost on the same port. Always
  `RUN rm -f /etc/nginx/conf.d/default.conf` before `COPY`-ing custom
  `conf.d/` files.
- **Busybox `wget` in Alpine resolves `localhost` to `::1` (IPv6) first.**
  Any healthcheck against a service that only binds IPv4 must use
  `127.0.0.1` explicitly.
- **Application code is NOT in composer's autoload scope; there is no
  `dump-autoload` step in the build.** The app loads via CI's MX loader.
  Do not reintroduce `composer dump-autoload` after copying `application/`
  "so the module is picked up" — it never was.
- **macOS's case-insensitive filesystem hides Linux path-casing bugs.** A
  `require` with the wrong case can work on a Mac and fail with "Failed to
  open stream" only in the (Linux) container.
- **`docker/php/bin/cli_run.sh` is the ONLY `cli_run.sh` in the image; the
  repo-root `bin/` is not copied at all.** The docker copy has
  Alpine-correct paths (`/bin/nice`, `/usr/local/bin/php`). To change CLI
  invocation behavior inside a container, edit `docker/php/bin/cli_run.sh`;
  editing the repo's `bin/cli_run.sh` has no effect on any container.
- **`php-base` activates `php.ini-production` before `conf.d/` loads.**
  Concretely: `zend.exception_ignore_args` defaults Off upstream — an
  uncaught exception's logged trace would include full function arguments
  (e.g. a password through `login($email, $password)`). Production ini
  turns it On. If the `RUN mv` line is ever removed, this protection
  silently regresses.
- **`docker-compose.yml`'s `php` healthcheck sets only the timing; the test
  is the image's `HEALTHCHECK` (`docker/php/healthcheck.sh`).** The compose
  override exists only to make interval/timeout/retries configurable without
  a rebuild; with no `test:` it inherits the image's. A `test:` added there
  replaces the image's check: change the script, not compose.
- **`docker/php/fpm.d/www.conf`'s `request_terminate_timeout`
  must stay above `docker/nginx/conf.d/app.conf`'s `fastcgi_read_timeout`**
  (65s vs 60s). `max_execution_time` only counts CPU time — a worker
  blocked on slow I/O runs past it; `request_terminate_timeout` is the real
  backstop, and it must exceed nginx's timeout so nginx gives up first.
- **`docker/nginx/nginx.conf`'s `worker_shutdown_timeout 30s` forces WS
  clients to reconnect ~30s after a reload.** WS connections are held open
  up to 3600s; without this, a reload leaves the old worker generation
  alive for the longest connection's lifetime — up to an hour of doubled
  workers.
- **`docker/php/fpm.d/www.conf`'s `access.format` reads
  `%{REQUEST_URI}e`/`%{REMOTE_ADDR}e`, never `%r`/`%R`.** nginx rewrites
  every URL to `/index.php?/<path>`, which leaves FPM's own `%r` empty for
  every request, and `%R` is always the nginx container. Both env values
  come from `fastcgi_params` — keep that include in `app.conf`'s PHP
  location or the log goes blank again.
- **Dev-only PHP conf.d overrides live in `docker/php/conf.d.dev/`, never
  `docker/php/conf.d/`.** The Dockerfile bakes `conf.d/` wholesale into
  every image; a dev-only ini placed there once got baked into prod-shaped
  builds because it loaded alphabetically last. `conf.d.dev/` is never
  `COPY`'d — only reached via the `-b`/`-m` bind-mounts — so a file there
  is structurally guaranteed to reach a container only in a dev mode.

## REST controllers in the smoke-test module

The general constructor-order rule (set
`$this->methods[...]['auth_override']` **before** `parent::__construct()`,
which runs the auth check immediately) is owned by the
`mgr-rest-controller` skill — read it before editing any REST controller.

The docker-specific extension, used by the smoke-test module
(`docker/php/smoke/controllers/`): a controller that must run only in some
environments checks an allow-list of them (smoke allows `local` alone)
**AFTER** `parent::__construct()` — in addition to the normal auth check,
never instead of it. Never test for `production` alone.

## `docker/valkey/entrypoint.sh` — password rendering and the root-start assumption

The password is rendered into a tmpfs config file (`include <real conf>` +
`requirepass`) rather than passed as `--requirepass` on the command line,
because `docker top`/host `ps` can read process argv even though `docker
inspect` and compose's `command:` stay clean. `valkey-server` also rejects
two positional config-file arguments outright, which is why an `include`
directive is used.

The script assumes the container always starts as root: it needs root to
read the secret file and to `chown` a fresh named volume, then drops to the
stock image's non-root `valkey` user via the same `chown`+`setpriv`
sequence. If compose ever adds a `user:` override on these services, both
steps start failing and fresh-volume ownership needs a different fix —
don't add `user:` to `valkey-state`/`valkey-cache` without revisiting this
script first.

## `docker/nginx/bin/nginx-runtime.sh` — nginx's runtime config

The trust list is a per-deployment topology fact, so it is rendered at
start rather than baked: one image serves every topology, and fixing the
list is a recreate, not a rebuild. The `nginx-init` one-shot runs the
script's `render` mode on every `up`. It writes `real_ip.conf` (`.tmp` then
`mv`) into the `nginx-runtime` volume, and then the inputs it was made from.
nginx mounts that volume read-only at `/etc/nginx/runtime`, and
`nginx.conf` includes the file from there.

nginx runs as the same uid 101 that wrote the volume, so the `:ro` mount
is the only thing that keeps a compromised worker from rewriting what
nginx loads; a 101-owned tmpfs inside nginx would not. Any new runtime
setting goes in this script and its volume, never in an entrypoint script
that writes inside nginx's own container.

The render always writes `real_ip_header` and `real_ip_recursive on`, and one
`set_real_ip_from` per entry — with no entries nothing is trusted, and the
headers are ignored. It also writes `geo $realip_remote_addr
$from_trusted_proxy` from the same entries, which `nginx.conf` uses to honor
`X-Forwarded-Proto` only from a listed peer. It is keyed on
`$realip_remote_addr`, the TCP peer: `$remote_addr` is already the
substituted client address, so a trusted proxy forwarding any client would
fail the check. `app.conf` and `ws.conf` blank `X-Forwarded-Proto` and
`Front-End-Https` toward PHP and the WebSocket server, since CI3's
`is_https()` would otherwise trust the raw headers from any peer.

**The `check` mode refuses a stale render.**
`docker-entrypoint.d/15-runtime-check.sh` runs it before nginx starts. It
exits 1 when the volume has no render, or
when the recorded inputs differ from nginx's own environment. Both services
take the variables from the compose anchor `x-nginx-runtime-env`, so an
edit recreates nginx, and `up` re-runs `nginx-init` first. The case it
catches is `up -d --no-deps nginx` after an edit, which skips the render.
A plain restart passes, since the inputs still match. The input list lives
only in the script, so render and check can't drift. Adding a variable
means adding it to the script's `inputs` and to the anchor.

`docker-entrypoint.d/16-ptrace-scope.sh` warns when the host's
`kernel.yama.ptrace_scope` is `0` or Yama is absent. Master and workers
share a uid, so there a compromised worker can attach to the master,
which the `:ro` mount doesn't stop. It warns rather than refuses because
dev VMs often have no Yama at all.

What it depends on in the stock image's `/docker-entrypoint.sh` — re-check
on an nginx bump:

- The scripts run only when the command's first word is `nginx` or
  `nginx-debug`. Any other command skips the check and the warning, and
  nginx (if started some other way) loads whatever the volume holds.
- A script without the exec bit is skipped with "Ignoring …, not
  executable", hence `COPY --chmod=755`. A checkout's file modes never
  matter.
- The scripts run inside a `find | sort | while` pipe under `set -e`; the
  script's `exit 1` stops the container before nginx starts. The stock
  `15-local-resolvers.envsh` shares the prefix; the names differ, so no
  clash.

Choices the code can't explain:

- **The volume is a disk-backed named volume, owned by 101 through the
  image.** A new named volume takes the owner of the image directory it
  mounts over, which is why the Dockerfile creates `/etc/nginx/runtime` as
  `101`. That differs from a tmpfs, which always comes up root-owned.
  Its content isn't secret; it survives `down`, and `nginx-init` rewrites it
  on every `up`.
- **The header default (`X-Forwarded-For`) lives in the script, not
  compose.** Compose passes `${NGINX_REAL_IP_HEADER:-}`. A server running
  its own compose copy without the `NGINX_*` variables then still starts —
  trusting no proxy — instead of failing. Never
  move the default into compose alone, and never make an empty header
  fatal. nginx's own default would be `X-Real-IP`: on a multi-hop chain an
  inner hop's `X-Real-IP` is the previous hop.
- **Validation is a charset check, fatal on failure**
  (`[0-9a-fA-F:./]` per entry, `[0-9A-Za-z_-]` for the header); nginx
  re-validates the addresses itself at start. `set -f` keeps an entry like
  `*` from expanding to file names before the check.
- **CI3's `proxy_ips` stays `''`** (`application/config/config.php`).
  nginx already substituted `REMOTE_ADDR`; setting it too would make CI3
  re-parse forwarded headers PHP should never trust.
- **`app.conf` has no `/status`/`/ping` location.** An `allow` list there
  matches the substituted address: with trust-none behind a proxy, every
  external client arrives from the proxy's private address, and a
  single-value header from an edge that doesn't overwrite it can claim
  `127.0.0.1`. FPM serves its status only when `SCRIPT_NAME` equals the
  pool's `pm.status_path`, and the PHP location always sends `/index.php`,
  so nothing else reaches it. How a server enables monitoring is in
  `docker-server.md`.

## `docker/postgres/entrypoint.sh` — the root wrapper and the init marker

The image's own entrypoint runs the `initdb/` hooks after dropping to its
`postgres` user, so a hook reading `db_password` itself needs the secret
readable by that user — tying host file modes to the image's uid and
handing the app password to the database process. The wrapper runs as root
instead: on a fresh cluster it reads the secret, exports it as
`POSTGRES_APP_PASSWORD`, and `exec`s the image's entrypoint unchanged. That
entrypoint unsets every `POSTGRES_*` before it starts the real server, so
the password never reaches the running server's environment. An existing
cluster never reads the secret at all.

`initdb/10-app-role.sh` creates `DB_USER` as a plain role that owns the
database, so the app never connects as the superuser. It reads the password
with `\getenv` inside psql (never argv), and sets every statement-logging
setting off for that one session first: a failed or logged `CREATE ROLE`
would otherwise print the password. It refuses outright when the variable
is unset, which means the wrapper was bypassed.

`initdb/20-superuser-local-only.sh` inserts `host all <POSTGRES_USER> all
reject` ahead of the `host all all all scram-sha-256` line the image appends
to `pg_hba.conf` before it runs the hooks, so the superuser logs in over the
socket or loopback only. It finds that line by its `host all all all ` prefix
and fails the init when there isn't exactly one. **Re-check on every pin
change** that the image still appends the line in that form
(`pg_setup_hba_conf` in `docker-entrypoint.sh`); a changed form stops every
new site's first initialization rather than leaving it open.

**The init marker.** The image doesn't clean up a half-initialized data
directory: after a failed hook, the next start logs "Skipping
initialization" and comes up healthy without the app role. So the wrapper
writes `/var/lib/postgresql/.mgr-init/init-incomplete` (inside the volume,
outside `PGDATA`) before a fresh init, `initdb/99-init-complete.sh` removes
it as the last hook, and any start that finds it refuses. Every other hook
must sort between `10-` and `99-`. The healthcheck also requires the marker
to be gone, and a symlinked marker or marker directory is refused rather
than followed.

**Required identifiers.** The compose file defaults `DB_NAME`/`DB_USER` to
empty: compose validates every service's variables at load, inactive
profiles included, and a stack without this profile must not need them. The
wrapper makes the check instead — any server start with `DB_USER` or
`POSTGRES_DB` empty refuses before touching the volume, where a fresh init
would otherwise fail at `CREATE ROLE` and leave the marker behind. The
healthcheck reads both from the container's own environment for the same
reason.

**What it mirrors from the image — re-check on every major bump.** The
wrapper depends on three things in the image's `docker-entrypoint.sh`;
before a new Postgres major lands, diff that script against them:

- **The server-start test.** A flag-first `$1` gets `postgres` prepended;
  anything else, or `--help`/`--version`/`--describe-config`, is passed
  straight through with no secret read and no marker (so `run postgres env`
  and `--version` stay harmless). This is also why the service's `command:`
  must start with `postgres` or a flag.
- **The old-data paths.** On an empty `PGDATA`, the wrapper looks where the
  image's own upgrade check looks (`/var/lib/postgresql`, `…/data`,
  `…/*/docker`). Data there means another major's cluster: the wrapper
  hands over unmarked, so the image refuses with its `pg_upgrade` message on
  every start and putting the old pin back still starts that cluster. A
  marker written here would have survived the rollback and refused the old
  pin too.
- **The fresh-cluster test** — `$PGDATA/PG_VERSION` absent or empty, with
  `PGDATA` at the image default. Never set `PGDATA`: the image's upgrade
  check only works at the default.

## The `mariadb` service — no wrapper, an app-role healthcheck

The service uses the image's entrypoint as it is and mounts no script or
hook. What the PostgreSQL wrapper and its init marker do there, the
healthcheck alone does here: it flags a first initialization that went wrong
and does not refuse it. The image creates the limited app user itself, so
there is no hook to hang a marker's removal on.

The check logs in as `DB_USER` to `DB_NAME` and runs `select 1`. What it
depends on:

- **`$$MARIADB_USER`/`$$MARIADB_DATABASE` come from the container's own
  environment** (the entrypoint leaves them set); compose's `$$` makes the
  shell see `$`. Empty, the check exits 1 with a one-line reason on stderr.
- **The password** is read from `/run/secrets/db_password` as root (the
  healthcheck runs as the container's user, which is root: the entrypoint
  drops to `mysql` only for the server) and is passed as `MYSQL_PWD` on the
  one command, never argv.
- **TCP (`-h127.0.0.1`) on purpose:** the entrypoint's temporary server is
  socket-only, so an initialization in progress never reads as healthy.
- **Stderr is not redirected:** Docker keeps the last output of each run,
  and `docker inspect` shows why a check failed. Only the `select 1` result
  goes to `/dev/null`.
- **The database is the client's default schema**, so a missing grant
  (`ERROR 1044`) and a missing database (`ERROR 1049`) fail the check too.
- **It takes a connection slot**, so it fails while `max_connections` is
  used up (`docker-server.md`, "MariaDB known limits").

It does not use the image's `healthcheck` user. `MARIADB_AUTO_UPGRADE=1`
still makes the entrypoint create that user and `.my-healthcheck.cnf`, so the
secrets-audit note about that file stays true.

`MARIADB_ROOT_HOST: localhost` applies at initialization only. An existing
data directory keeps `root@'%'` until the one-time `DROP USER` in
`docker-server.md`.

**Re-check on every pin change**, against the new image: the entrypoint still
leaves `MARIADB_USER`/`MARIADB_DATABASE` in the environment; the `mariadb`
client binary is still present; `MARIADB_ROOT_HOST` is still honored at
initialization; and `_check_if_upgrade_is_needed` still compares only
`major.minor`.

**If the framework ever ships a MariaDB initdb hook**, add a root wrapper
and an init marker as `postgres` has: a hook's partial failure leaves the app
role logging in, so the check alone no longer sees it.

## `bin/db-backup.sh` — the cross-version contract and the engine seam

One copy of the script serves every site on a host, whatever framework
version each site runs. Three things are therefore a contract between
versions, and changing any of them is a breaking change with an upgrade
entry: the `mgr.backup=<engine>` label, the `backups/<engine>/` layout
beside the compose file, and the filename
`<db>-<tag>-<UTC YYYYMMDDTHHMMSSZ>.<ext>.zst` (PostgreSQL: `pg<major>`,
`dump`; MariaDB: the constant `mariadb`, `sql`). A new engine adds to the
contract and changes nothing existing.

**Adding an engine** is a `dump_<engine>` function plus one `case` branch
that sets `db_name`, `tag`, `ext` and `dump_command`, and the compose side:
the service's `mgr.backup` label and a `${<ENGINE>_DATA:-<volume>}` mount.
Credentials come from the container's own `/run/secrets`, never argv:
PostgreSQL connects as its `postgres` user over the socket; MariaDB's dump
reads `db_root_password` inside a `sh -c` and hands it to `exec
mariadb-dump` as `MYSQL_PWD`. The branch reads the database name from the
container's env (`POSTGRES_DB`, `MARIADB_DATABASE`), not from the compose
file.

The tag is the retention pool's key (the glob is `<db>-<tag>-<stamp>`), so a
tag that changes starts a new pool. PostgreSQL takes its major from the
container's `PG_MAJOR` env, not the image reference, which a registry prefix
or digest would break. MariaDB's tag is a constant on purpose: its upgrade
unit is the series, which the image's env does not carry as a number, and the
exact server version is in the dump's own header.

Rules the script relies on — keep them when editing it:

- **Guard every fallible per-site step explicitly** (`|| { fail_site …;
  continue; }`). Under `set -e`, an unguarded failure aborts every
  remaining site. Wrapping the loop body in a function called as
  `site || fail` doesn't help: bash disables `set -e` inside a function
  called that way.
- **Write through the pinned working directory, never a path.** Each site's
  `backups/` and `backups/<engine>/` are entered with `cd` and checked
  (`pwd -P` equals the expected path, owned by the running user, mode
  `0700`); every write, rename and prune afterwards is relative, so a later
  rename or symlink swap can't redirect a root-owned write.
- **Retention sorts by the filename's stamp, never mtime** — an upload or
  copy touches mtime without changing when the dump ran — and matches the
  exact stamp shape, so a database whose name extends another's never
  shares its pool.
- **A dump is written to `.partial` and renamed only on success** under
  `pipefail`, so a failed dump can never count as a good one.
