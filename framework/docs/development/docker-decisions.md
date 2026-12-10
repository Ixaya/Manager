# Docker stack — design decisions

> Scope: this repo's Docker design rationale — decisions, evidence,
> revisit conditions. For running or editing the stack itself, see
> `docker.md` (beside this file), which points at the shipped docs.

One-time rationale with evidence, kept compact. The operational and
stack-editing docs ship with the stack itself — see
`sample/docs/development/docker.md` and `docker-internals.md`;
`framework/docs/development/docker.md` explains the split.

**Lockstep images.**
Decision: nginx bakes `public/` from the PHP image at the same `IMAGE_TAG`;
both are always built and deployed as a pair.
Why: no shared code volume, no drift between served assets and running code.
Cost: you always deploy the pair, even for a static-asset-only change.
Revisit when: never, unless the static-asset deploy cadence needs to
decouple from the app deploy cadence badly enough to justify a shared
volume's added complexity.

**Builder-stage split — no composer in the runtime image.**
Decision: the Dockerfile is five stages — `php-base` (PHP + extensions,
built once and shared), `vendor-builder` (the only stage with composer;
installs `vendor/` from `composer.json`/`composer.lock`), `php-app` (runtime:
`COPY --from=vendor-builder vendor` + app code from the build context, no
composer, no manifests), plus `supercronic-bin` and `nginx-app`.
Why: a reference-sample runtime image should carry no build tooling. Isolating
composer to a discarded builder stage keeps the composer binary — and its
download cache — out of the runtime, and means an app-code change never
invalidates the dependency-install layer. `vendor-builder` descends from
`php-base` (not a bare `composer` image) so composer's platform checks run
against the exact extension set the runtime ships.
Evidence: application code is outside composer's autoload scope
(`composer.json` has no `autoload` section; the app loads via CI's MX loader),
verified by a classmap diff — 38,332 entries byte-identical with
`application/` present or absent — so the previous second
`composer dump-autoload` was a no-op and was removed. Runtime image
681MB→567MB after the split.
Cost: two extra stages to reason about; both descend from `php-base`, so
never collapse them back (that reintroduces composer + its cache into runtime
and doubles the extension build).
Revisit when: never, unless composer itself becomes a runtime dependency
(it is not — the app uses the generated autoloader, which is self-contained).

**Dev tooling (PHPStan/PHPUnit) runs in the `vendor-builder` stage — no
separate testing image, no prod/dev mode switch.**
Decision: `composer.json` carries `phpstan/phpstan` + `phpunit/phpunit` +
`friendsofphp/php-cs-fixer` in `require-dev` (PHPUnit as `^12 || ^13` — 12
needs PHP 8.3 and 13 needs 8.4, so the OR keeps `composer install` working
at the framework's 8.3 floor; 11 is dropped because PHPUnit runs only on
developer machines, never on a server); a profile-gated `tools` compose
service reuses the
`vendor-builder` build target and mounts the project tree at `/work`. The
service lives in the `docker-compose.tools.yml` addon, not the base file
(see "Server-safe base compose" below).
Why: fidelity — the tools run under the exact PHP + extension set the runtime
ships, so composer's platform checks and PHPStan's analysis match reality; a
separate testing Dockerfile would duplicate those decisions and drift.
Prod-image safety needs no mode flag because three independent guarantees
already hold: `composer install --no-dev` is hard-coded in the only stage
that runs composer; the runtime image contains no composer; and the build
context never copies a host `vendor/` (explicit COPY list).
Evidence: with dev packages present in `composer.lock`, a rebuilt
`vendor-builder` image contains neither `vendor/phpstan` nor
`vendor/phpunit` (verified 2026-07); `docker compose run` targets the
profile-gated service without `--profile`, so `docker_manage.sh` passes no
profile flag for it.
Cost: dev `vendor/` lives in the host tree (root-owned writes on Linux
hosts); a persistent named volume (`composer-cache`, declared in the addon)
for composer's cache.
Revisit when: CI needs static analysis without building `php-base`'s
extension set — then derive a slim stage `FROM` the same base rather than
writing a second Dockerfile.

**Path B — Valkey cache/queues/pub-sub share one connection with cache.**
Decision: `LIB_REDIS_*` (cache + queues + pub-sub) → `valkey-cache`
(allkeys-lru); sessions alone → `valkey-state` (noeviction, AOF).
Why: cache, queues, and pub-sub all resolve the same `redis.php` connection
in the read-only `ixaya/manager` package; splitting them needs a second
connection there, which is out of scope for this repo. The cache adapter's
Redis connection cannot be pointed at a different host than `LIB_REDIS_*`
using only `application/config` — there is no cache-specific host key, no
`application/config/redis.php`/`cache.php` override in this repo, and the CI
cache-redis driver, the framework's queue/pub-sub methods, and the WebSocket
subscriber all read the same `config['redis']`. Sessions are independently
routable via a separate PHP save_path unrelated to `redis.php`, so they
already live on `valkey-state`. `LIB_REDIS` goes to the **LRU** instance, not
noeviction, because a full cache on a `noeviction` store would make **all**
writes fail (OOM) — worse than evictable queues; pub/sub needs no persistence.
Evidence: `vendor/ixaya/manager/system/package/config/redis.php:5-11`,
`vendor/nielbuys/framework/system/libraries/Cache/drivers/Cache_redis.php:130-167`,
`vendor/ixaya/manager/system/libraries/MGR/Cache/drivers/Cache_redis.php:45-56`,
`vendor/ixaya/manager/system/libraries/MGR_Websocket_lib.php:166-185`,
`application/config/config.php:402-403` (session save_path).
Cost: queue entries riding `LIB_REDIS` are evictable under memory pressure.
Revisit when: `ixaya/manager` adds a second Redis connection
(`LIB_REDIS_STATE_*`) — then migrate queues/pub-sub to `valkey-state` db2
(Path A) and this repo just adds the new connection's env vars.

**Concurrency sizing — nginx waiting room vs. FPM execution slots.**
Decision: `worker_connections 1024` (per worker), `worker_rlimit_nofile 4096`
with a matching nginx `ulimits.nofile` (8192) in `docker-compose.yml`;
`PHP_PM_MAX_CHILDREN` stays 20 dev / ~50 prod.
Why: two independent populations, sized separately. WebSockets proxy to the
`ws` service (`conf.d/ws.conf`), never to PHP-FPM — they hold an nginx
connection slot + ~2 FDs each for up to 3600s (they accumulate), but consume
zero FPM children. PHP requests are brief (1–3s) and are the only thing that
sizes `pm.max_children`. Reference workload: an internal portal of ~100–200
users, ~50 concurrent, worst case ~200 each holding one WebSocket. nginx must
absorb ~200 sticky WS + an HTTP burst; 1024/worker covers that even on a
single-core container (`auto` → 1 worker). FPM only sees the brief PHP
concurrency (a few dozen at peak), so ~50 is ample — WebSockets add nothing.
nginx cannot raise its own hard FD limit without `CAP_SYS_RESOURCE`, so the
container ceiling is pinned in compose (`ulimits.nofile`) rather than left to
the host default; raise it and `worker_rlimit_nofile` together.
Evidence: prod baseline (Apache mpm_event) caps at `MaxRequestWorkers 150` and
has never logged `pm.max_children` exhaustion; measured FD hard limits there are
524288, so 4096 takes effect for real. The previous `4096`/`65535` were copied
defaults ~100× the real workload; 65535 also exceeds locked-down sandbox NOFILE
ceilings, producing a harmless startup `[alert]`.
Cost: a spike beyond ~1024 concurrent per worker would queue in the TCP
backlog rather than being served immediately.
Revisit when: concurrent WebSocket clients approach `worker_connections`, the
portal opens to the public, or the `ws` service's own connection ceiling
becomes the binding limit before nginx's.

**Session password param is `auth=`, not `password=`.**
Decision: `CF_SESS_SAVE_PATH` uses `...&auth=<pw>` (see
`sample/docs/development/docker.md`, "Session save_path", for the exact
form).
Why: the CI3 redis session driver's parser only recognizes `auth=` and
requires the timeout as `<int>.<int>` — a literal `...&password=<pw>` form
would connect without auth and fail against a password-protected Valkey.
Evidence: `vendor/nielbuys/framework/system/libraries/Session/drivers/Session_redis_driver.php:137-148`.
Revisit when: never, unless the vendor driver's parser changes.

**Valkey is never network-exposed — with a pre-planned delta if that
changes.**
Decision: no Valkey port is ever published; only nginx publishes ports
(`HTTP_PORT`, `WS_PORT`, through the ports addon). Enforced by the compose
files (no `ports:` on either valkey service).
Why: the only consumers are the app containers on the instance's private
network; exposure adds attack surface with zero current benefit.
Revisit when: a same-VPC consumer needs direct access. The pre-planned
delta, in order:
1. Valkey must not run as root, and its password must not be visible in
   argv/`docker top` — a network-reachable store running as root with its
   password in argv is a different risk class. (Argv exposure is already
   closed — see `sample/docs/development/docker-internals.md`,
   `docker/valkey/entrypoint.sh`.)
2. Expose cache and state separately — and question exposing state at
   all: whoever holds `valkey-state`'s password holds every user session.
   If the need is a shared cache/queue, publish ONLY `valkey-cache`.
3. Compose `ports:` must bind the specific private interface
   (`"<vpc-ip>:<port>:6379"`, distinct host ports per instance) — never a
   bare port (= 0.0.0.0). The new vars are compose-interpolation-only →
   `<instance>.docker.env`, per `docker-internals.md` "Env var placement".
4. Replace the single `requirepass` god-user with ACL users per consumer;
   remote users get dangerous commands removed (`-@admin`, no
   `FLUSHALL`/`FLUSHDB`/`CONFIG`/`DEBUG`/`SHUTDOWN`/`KEYS`). The ACL file
   is a new secret → `docker/secrets/<instance>.*` pattern, mode 600.
5. Decide TLS-in-VPC consciously: Valkey supports native TLS (`tls-port`,
   cert mounts, disable the plain port); plaintext inside a VPC is a
   defensible policy call — record whichever is chosen here.
6. Security-group/firewall scoping to exact client CIDRs; re-evaluate
   idle `timeout` for remote clients (pub/sub subscribers stay exempt);
   and update IN THE SAME CHANGE: the compose header comment ("This file
   publishes no ports…"), the shipped docker.md's "Valkey ports are never
   published" line
   and its rotation procedure (the password now travels to other
   hosts).

**Server-safe base compose: `tools` and nginx's published ports are addon
files, selected from `docker.env` keys.**
Decision: `docker-compose.yml` carries only what a server runs.
`docker-compose.tools.yml` (the `tools` service) and
`docker-compose.ports.yml` (nginx's `ports:`) are added by `docker_manage.sh`
when `TOOLS_BIND_PATH`, or `HTTP_PORT`/`WS_PORT`, is non-empty in
`<instance>.docker.env` (last occurrence, as compose reads it). No flag: the
dev flow is unchanged, and a wrapper-run server without a proxy keeps
publishing.
Why: a server may run a single copy of the base file through tooling that
accepts one file. With `tools` in it, the default bind `${TOOLS_BIND_PATH:-..}`
resolved, in a layout with the compose file directly in the project
directory, to the directory holding every project — mounted into a root
container that anyone allowed to `up` a listed service could start. With
`ports:` in it, a proxy-fronted server had to edit its copy; `PUBLISH_IP`
narrows the bind, but the need is no published port at all, so several
instances share a host without coordinating ports.
Rejected: a wrapper flag (changes every dev command); the database services
as an addon (profiles already make them optional; the defect was the `:?`
guards, see the `DB_USER` entry below); `include:` (unconditional, a `:?`
still fires through it); flattening with `config --no-interpolate`
(normalizes the file, so no hand-reviewable copy).
Evidence: Docker Compose v5.5.1, sandbox — an instance with both keys
renders byte-identical to the previous single file, every profile active;
the base file alone, without the ports/tools/database keys, renders with no
`tools` and no nginx `ports`. A running instance brought up with the split
files kept php, nginx and both Valkeys running (no recreate); only a service
whose own config changed is recreated.
Cost: an instance `docker.env` copied before the template carried
`TOOLS_BIND_PATH` loses `tools` until the key is added (the wrapper prints a
note); anything running compose without the wrapper gets neither addon.
Revisit when: a server-side tool can pass more than one compose file.

**WebSocket deps promoted from the framework's `require-dev` to this app's
`require`.**
Decision: `composer.json` directly requires `amphp/redis`,
`amphp/websocket-server`, `amphp/log`, `adhocore/jwt`.
Why: `ixaya/manager` declares them in `require-dev`, so a `composer install
--no-dev` build (this image's build) never installs them — the `ws` profile
would fatal with "class not found" otherwise. Confirmed via `composer.lock`
having zero `packages-dev`.
Cost: this app now tracks four dependency versions that conceptually belong
to the framework.
Revisit when: `ixaya/manager` promotes these to its own `require` — then
drop them from this app's `composer.json` and let the framework bring them
transitively.

**Extensions beyond the original spec list.**
Decision: `gd`, `mbstring`, `zip` are installed even though the original
spec didn't list them.
Why: `phpspreadsheet`/`pkpass`/`zipstream` (already-used app dependencies)
hard-require them — composer's platform check fails the build without them.
Revisit when: never, unless those app dependencies are dropped.

**FPM pool and `memory_limit` read from the environment at start, not baked.**
Decision: `www.conf` and `10-app.ini` ship as plain files with PHP's
`${VAR:-default}` placeholders (`PHP_PM_MODE`, `PHP_PM_MAX_CHILDREN`,
`PHP_MEMORY_LIMIT`); compose sets them per service, and the entrypoint
validates them and derives the spare counts. Replaces a build-time render
of the pool (2026-10).
Why: the build-time render rested on a false premise — that a runtime pool
needs a writable rootfs. PHP and FPM expand the placeholders themselves, so
nothing is written at start and `php` keeps its read-only rootfs. It also
means one image serves every instance, which matters when images are built
off the server and pulled: a pulled image could not be resized at all.
Rejected: rendering the pool into a world-writable tmpfs at start (a
writable config dir, and `sed` on unvalidated values).
Cost: an empty value doesn't fall back to the default (verified on 8.4), so
compose always passes `${VAR:-default}` and each default lives in both
compose and the file.
Revisit when: a knob is needed that PHP's placeholder syntax can't express.

**`DB_NAME`/`DB_USER`: no fallback value in compose; the postgres wrapper refuses them empty, the mariadb healthcheck reports them, mysql accepts it.**
Decision: `docker-compose.yml` passes `${DB_NAME:-}`/`${DB_USER:-}` to the
bundled db services: empty when unset, never a fallback identifier. The
`postgres` entrypoint refuses any server start with `DB_USER` or
`POSTGRES_DB` empty, and its healthcheck reads both from the container's own
environment. The `mariadb` service still starts, and its healthcheck fails
with `DB_USER or DB_NAME is empty`.
Why: a fallback identifier (formerly `${DB_USER:-ixaya}`) let the
provisioned user silently diverge from the intended `DB_USER`. The
`${VAR:?...}` form that replaced it failed differently: compose validates
every service's variables at load, inactive profiles included, so a stack
with no bundled database had to carry dummy `DB_NAME`/`DB_USER` values to
start at all. Rejected: the db services as an addon file (see "Server-safe
base compose" above).
Accepted: mysql has no wrapper and no check. With the profile active and
either value empty, the container starts healthy without creating the
database or user; MySQL's entrypoint logs one `[Warn]` (`MYSQL_PASSWORD
specified, but missing MYSQL_USER`). MariaDB creates what it can and says so
through its health: with `DB_NAME` empty the user exists with `USAGE` only
and there is no database; with `DB_USER` empty the database exists and there
is no user.
The app-side check below does not cover that case: it reads the app
environment (base `.env.<instance>` + `<instance>.env`), while these values
reach the db services through compose interpolation (`<instance>.docker.env`
+ `<instance>.env`). On an instance whose `DB_*` live in the base for an
external database, starting `--profile mysql`/`mariadb` brings up a server
with no app database or user while the app keeps using the external one,
silently on both sides; on mariadb the container is `unhealthy`, on mysql
nothing says so. MySQL is dev/local only.
Evidence: Docker Compose v5.5.1, sandbox — the base file renders with no
`DB_NAME`/`DB_USER` anywhere, where the `:?` form aborted on all seven
references. Postgres with either value empty exits `FATAL` before touching
the volume (a fresh volume stays empty; restored, the same volume
initializes normally), and an existing cluster restarts with "Skipping
initialization" and turns healthy under the container-env healthcheck.
MySQL 8.4 and MariaDB 12.3 with both unset: healthy before the MariaDB check
changed, no app database, no app user. MariaDB 12.3.3 through the shipped
service with `DB_NAME` empty, `DB_USER` empty and `db_password` empty, each
alone: `unhealthy` with the reason in `docker inspect`, and the user and
database as described above.
Revisit when: mysql gains a wrapper for another reason (give it the same
check), or the framework ships a MariaDB initdb hook (add a root wrapper and
an init marker as `postgres` has; a hook's partial failure leaves the app
role logging in, which the check alone doesn't see).

**The app's own DB identifiers are required-or-fail — the app-side
counterpart of the compose identifiers above.**
Decision: `MGR_Env_lib::get_required()` (+ `mgr_env_required()` helper)
throws a `RuntimeException` naming the missing key and pointing at
`manager/tools/env_check`; `database.php` uses it for `DB_USER` and
`DB_NAME`. `DB_HOST` keeps its `localhost` default (a legitimate universal
convention); `DB_PASS` keeps `''` (an empty password is a real
configuration, and its absence is one `env_check` away).
Why not `''` as the default: an empty username/database doesn't fail loud —
with `db_debug` off (production) the connect failure leaves
`conn_id === false` silently and every request 500s with empty logs (the
exact `... on false` trap a docker smoke test burned a session on), and an
empty `database` even connects successfully before failing confusingly on
the first query. A silent `'root'` was worse still: it can *succeed* as the
wrong identity on a dev box.
Evidence: throw fires when CI loads the DB config — after `MY_Exceptions`
is wired for web requests, so it renders as a real error, not another
silent 500. Verified live: stack boots normally with `DB_USER` set; with it
unset the request dies with the named-key message.
Cost: none for existing consumers — `sample/` ships to new projects only;
the helper is additive.
Revisit when: never — this is the steady-state form.

**Env scope split: `env_file:` loads the whole file.**
Decision: `<instance>.docker.env` (compose/build-arg/wrapper-only vars) is
intentionally never referenced by any service's `env_file:` — see the
"Env files" table in the shipped docker.md.
Why: `env_file:` has no way to load a subset of a file, so keeping
build/wrapper-only vars out of `<instance>.env` entirely is the only way to keep
them out of the container's real process environment (and thus out of
`docker exec ... env`/`docker inspect`).
Revisit when: a var currently in `.docker.env` ever needs to become
sensitive (a credential). At that point it doesn't move to `.env` — it
moves to `.priv.env` (the secrets file), following the same rule as every
other secret. If a var currently in `.docker.env` ever needs to be read by
the app or an in-container script, re-run the classification check in
`docker-internals.md` ("Env var placement") before moving it — don't assume
the reverse move is symmetric with the forward one.

**`sample.env`'s bundled-service groups own only their service's keys; no
top-level `DB_DRIVER` pin.**
Decision: `DB_DRIVER` sits in the bundled-database block beside
`DB_HOST`/`DB_PORT`, and `LIB_REDIS_PORT`/`LIB_REDIS_SOCKET_TYPE` in the
bundled-Valkey group beside `LIB_REDIS_HOST`. An instance on an external
service deletes the group, and the base env decides.
Why: a tool that fills a new environment's base from a legacy `.env` carried
the legacy native driver into it. A `DB_DRIVER` pinned at the top of
`sample.env` stopped that, but cost a two-line edit for PostgreSQL, a trap
where only the top line was changed, and an explanation in three docs — a
remedy that needs its own fix sits at the wrong layer. The leak is the fill
tool's, and the tool is where it is fixed (it skips the keys the scaffold
owns).
Cost: docker no longer forces PDO on an external-database instance; that
instance's base `DB_DRIVER` applies.
Revisit when: a key's docker value must hold whatever the deployment and it
is not a bundled service's address — then pin it in "Docker specific", as
`CF_LOG_PATH` is.

**HSTS/CSP/rate limiting ownership: not nginx, in either environment.**
Decision: `nginx` in this repo never sets `Strict-Transport-Security`,
`Content-Security-Policy`, or rate limits. Production: owned by the edge
proxy/CDN — TLS is terminated there, not in this stack, making it the
natural place for TLS-dependent policy.
Local dev: there's no edge layer at all (nginx is the only hop), but the
question is moot regardless — HSTS is a browser directive that's only
honored over an actual HTTPS connection, and local dev is plain HTTP by
construction, so nothing would set it even if this repo wanted to. Rate
limiting has the same "nothing to protect against locally" shape.
Why: "the other layer does it" is exactly how a header ends up owned by
nobody — naming the layer explicitly here closes that gap without adding
config that has no effect in dev and would duplicate the edge in prod.
Note CSP is not quite the same shape as HSTS: it applies over plain HTTP
too (no TLS-only gate), and this repo does serve real HTML via the
`admin`/`frontend` app modules — so if a CSP is ever defined at the edge,
verifying it doesn't break those pages will eventually need testing
somewhere content actually renders, not just a header-presence check.
Revisit when: the edge layer's CSP (if/when defined) needs verification
against real page content — that's a real testing gap this decision
doesn't close, just correctly assigns elsewhere.

**`-m`/`--manager-bind`: a scoped exception to "never bind `vendor/`",
independent of `-b`.**
Decision: a second opt-in override, `docker-compose.manager-bind.yml`, binds
`${MANAGER_BIND_PATH}/system` (a host `ixaya/manager` checkout) over
`vendor/ixaya/manager/system`, read-only, on `php`/`ws`/`cron` — mirroring
`-b`'s shape but as a fully independent flag with its own required var, not
a mode of `-b`.
Why: the existing `-b`/`--bind` workflow exists to test
`application/`/`public/` changes live; there was no equivalent for testing
`ixaya/manager` framework changes without a `composer.lock` bump/publish/
tag cycle. `vendor/` is off-limits by the hard rule in `docker-internals.md`
because
that rule assumes composer-classmap-based loading that can silently go
stale — but `ixaya/manager`'s own `composer.json` declares no `autoload`
section, and a repo-wide grep found zero PSR-4 `namespace` declarations
under `system/`: it loads via the same CI3/MX path-convention discovery as
`application/`, so the classmap-staleness risk the hard rule guards against
doesn't apply to this one package. Kept as an independent flag (not `-m`
implying `-b`, not `-b` implying `-m`) because the more common real-world
use of `-m` alone is a consuming project isolating a suspected framework
bug by mounting their own `vendor/ixaya/manager` checkout — they may not be
running `-b` at all, and forcing `CODE_BIND_PATH` to also be set for that
case would be exactly the kind of silent, unrelated coupling this stack's
fail-loud design otherwise avoids. `-b -m` together (either order) is fully
supported for the self-testing case (one checkout, both vars pointed at
it) — verified the merged compose config resolves both mounts cleanly, and
that the duplicated `99-dev-opcache.ini` mount both files independently
carry (needed so `-m` gets live-reload standalone) is deduplicated by
Compose itself (identical source+target → one mount, confirmed via
`docker compose config` on `php`/`ws`/`cron`, both flag orders), not a
conflict.
Evidence: `composer.json` (repo root, no `autoload` key);
`grep -rl '^namespace ' system --include=*.php` (zero matches);
`docker/docker-compose.manager-bind.yml`; `docker_manage.sh`'s
`-m`/`--manager-bind` parsing; `docker-internals.md` "Hard rules" carve-out.
Cost: a second vendor-adjacent exception to reason about, narrowly scoped
to this one package/directory — do not extend the pattern to another
vendor package without re-checking that package has no composer autoload
section and no PSR-4 namespaces first.
Revisit when: `ixaya/manager` ever adopts a composer `autoload` section or
PSR-4 namespaces — at that point this override needs a `dump-autoload`
step (or a rebuild boundary, like `-b`'s classmap caveat) or it will
silently fail to pick up new classes while bound.

**Docker docs ship with the stack — root keeps only decisions.**
Decision: the operate doc (`sample/docs/development/docker.md`) and the
stack-editing doc (`sample/docs/development/docker-internals.md`) live in
`sample/` and ship to every consuming project; framework-side only
`docker-decisions.md` (rationale + evidence) and the `docker.md` pointer
remain, as flat files under `framework/docs/development/`. Reference
direction is one-way: root docs may deep-link into `sample/…`; shipped docs
must never reference framework-root `framework/docs/` or `framework/docs/workspace/` (those
paths don't exist in a consuming project). Guard:
`grep -rn 'docker-decisions' sample/` must stay empty — same for any other
framework-side doc name (`docs/workspace` mentions inside
`sample/docs/documentation.md` are the project's own convention, not
framework paths).
Why: the previous split was by where the writing happened, not by audience —
operational knowledge (rotation, OPcache reload, tuning, troubleshooting)
accumulated in root files consumers never receive, and new consumer-relevant
notes kept landing there by default. Consumers also develop the stack (it
lives in their tree), so the editing conventions ship too; only evidence
dossiers and internal context stay framework-side, since consuming projects
grow their own decisions.
Evidence: during the split, four stale imports from the stack's origin
project surfaced and were removed — the SVN hard rule ("this repo is
Subversion" — false here), the SVN_COMMANDS.md references, the already-fixed
supercronic-amd64 verification gap, and a missing-but-referenced
`bin/supercronic-checksums.sh` (now `bin/pin-checksums.sh`; recreated,
verified it reproduces the
Dockerfile's existing pins from aptible's published SHA1s).
Cost: two docs to keep scoped (each carries a scope header naming its
audience); rationale is deliberately NOT duplicated into shipped files
beyond one-line whys.
Revisit when: a consuming project needs deep rationale routinely — then
consider shipping a condensed decisions extract, not a link.

**Docker is the only supported development path — never a bare host command.**
Decision: `composer`, PHPStan, php-cs-fixer, and the PHPUnit suite always run
through the stack — `docker_manage.sh ... run --rm tools <command>`, or the
`-b`/`-m` bound runtime services — never as a bare host command positioned as
an equal or fallback alternative. This holds regardless of whether the host
happens to have a working PHP install.
Scope: binds `framework/docs/development/` and `system/skills/`, where the reader is
guaranteed this repo's or the sample's Docker stack. Root guides may adopt
it by choice; a root document describing an environment this repo doesn't
control is judged on its own terms.
Why: a bare host run substitutes whatever PHP version and extension set the
developer's machine happens to have for the exact ones the stack pins — a
missing extension `.so` (ImageMagick) or a host PHP outside the framework's
8.3 floor / 8.4-era style reproduces a host artifact, not a framework bug, and
wastes a debugging session on the wrong layer.
Evidence: the corpus's five host-first sites (`sample/AGENTS.md`'s `composer
install`/`vendor/bin/phpstan analyse`/PHPUnit paragraph, `README.md`'s
PHPUnit note, `sample/docs/development/docker.md`'s `tools` row) now state
Docker as the sole path, not a fallback.
Cost: none — the `tools` service already exists for exactly this; the change
is presentational, not new tooling.
Revisit when: never — a future exception needs its own documented rationale,
not a silently reappearing bare command.

**A framework-dev instance should default to Postgres; MySQL/MariaDB are
parity-testing only.**
Decision: when bootstrapping an instance for framework development (not a
consuming project — see `sample/docs/development/docker.md`'s setup section
for the generic copy-from-`sample.*` steps), default it to `--profile
postgres` / `DB_DRIVER=pdo/pgsql`. The templates ship PostgreSQL's values
(2026-10-15), so copying them to
`<instance>.env`/`<instance>.docker.env`/`<instance>.priv.env` and
`.env.sample` to `.env.<instance>` is enough; no override is needed. Bring
up MySQL/MariaDB only for the cross-engine matrix pass
(`framework-workflow.md`'s "Cross-engine verification"), never as the
everyday instance; switching an instance means its block's whole `DB_*`
row.
Why: this has been this repo's own dev/test default since Docker's
introduction for 2.0, independent of the separate PDO-vs-native driver
decision — that later change only picked which protocol reaches Postgres,
not the engine choice itself. Consuming projects now default to it too
(`framework/docs/design/07-database-drivers/decisions.md`, 2026-10-15
entry), so this repo's daily driver matches what a new project starts on.
Evidence: this repo's own `local` instance already runs this way
(`local.env`'s `DB_DRIVER=pdo/pgsql` / `DB_HOST=postgres`, verified
2026-08-09) — this entry makes it an intentional, documented default
instead of tribal state in one gitignored file.
Cost: none — instance env files are gitignored and per-repo; a project's
own instance env is unaffected either way.
Revisit when: recreating a deleted instance env — default it back to
`--profile postgres` / `DB_DRIVER=pdo/pgsql`, not MySQL, unless a specific
session needs the MySQL/MariaDB matrix profiles instead.

**`mariadb` healthcheck uses `mariadb-admin`, not `mysqladmin`.**
Decision: the `mariadb` service's healthcheck runs `mariadb-admin ping`
instead of `mysqladmin ping`.
Why: the pinned `mariadb:12.3.2` image does not ship `mysqladmin` as a
compatibility alias for `mariadb-admin` — the healthcheck copied the
`mysql` service's command verbatim when the stack was introduced
(`8369804`, 2026-07-11) and was never live-verified against a real
`mariadb` container afterward. It went undetected because this repo's own
dev instance defaults to Postgres and the cross-engine matrix "in practice
... does not [run MariaDB] every time" (`framework-workflow.md`) — a fresh
project setup exercising the `mariadb` profile for the first time is what
surfaced it.
Evidence: live-verified 2026-08-24 on a throwaway instance — confirmed
`mysqladmin` absent and `mariadb-admin` present in the pinned image, and
the container reports `healthy` with the new command.
Revisit when: never, unless the pinned `mariadb` image tag changes and
needs re-verifying.
Superseded 2026-09-23: the check is now the image's own
`healthcheck.sh --connect --innodb_initialized`, with
`MARIADB_AUTO_UPGRADE=1`. A credential-less `mariadb-admin ping` reports
alive but logs `Access denied for user 'root'@'127.0.0.1'` on every run —
~8.6k warning lines/day per instance at the 10s interval, burying real
warnings. `healthcheck.sh` authenticates as the image's USAGE-only
`healthcheck` user, which the entrypoint creates only at init or, on an
older datadir, when `MARIADB_AUTO_UPGRADE` is set — without it, a volume
from before the user existed would stay unhealthy. Verified live: zero
`Access denied` lines; with the user and `.my-healthcheck.cnf` removed, a
restart recreated both and came back healthy. Cost of the flag: a series
bump now runs `mariadb-upgrade` on start (system tables backed up first).
Superseded 2026-11-07: the check is a login as the app role,
`DB_USER` to `DB_NAME` over TCP, `select 1`, with the password from
`/run/secrets/db_password` in `MYSQL_PWD`; it fails with a one-line reason
when `DB_USER` or `DB_NAME` is empty. The image's `healthcheck.sh` passed on
every half-initialized shape (an empty `db_password`: no app user; a kill
mid-initialization: an unhealthy instance whose `root` has an empty password;
an empty `DB_NAME`: no database), because it exercises none of the app's
credentials. A login tests what the app needs: the user, the password, the
database and the grant. TCP, so the entrypoint's socket-only temporary server
never counts as healthy. Stderr stays un-redirected so `docker inspect` shows
why. The check no longer uses the image's `healthcheck` user;
`MARIADB_AUTO_UPGRADE` stays for the upgrade itself (see the entry below).
Rejected: a guard-only root wrapper; a wrapper with an init marker and a
final initdb hook (the Postgres shape: the image creates the limited app user
itself, so there is no hook to hang the marker's removal on); the image's
check unchanged; a `docker_manage.sh` preflight (never reaches a server's
flattened compose).
Cost: it flags, it does not refuse; and it takes a connection slot (the
"healthy under connection exhaustion" entry).
Evidence: MariaDB 12.3.3 through the shipped service, sandbox: healthy on a
good instance; `unhealthy` with the reason for an empty `DB_NAME`, an empty
`DB_USER`, an empty `db_password`, a kill mid-initialization, a rotated
secret, a revoked grant and a dropped database; not healthy while the
initialization server is socket-only (`ERROR 2002`).
Revisit when: the framework ships a MariaDB initdb hook (root wrapper plus
init marker).

**MariaDB's `root` logs in only from inside the container: `MARIADB_ROOT_HOST: localhost`.**
Decision: the shared `mariadb` service sets `MARIADB_ROOT_HOST` to the
literal `localhost`, local dev included. A new data directory gets
`root@localhost` only; logins through `docker exec`, `bin/db-backup.sh` and
the app user are unaffected. A data directory created before also has
`root@'%'`: `docker-server.md` documents a one-time `DROP USER` over the
socket, and a throwaway local volume can `down -v` instead.
Why: the image's default creates `root@'%'`, so any container on `appnet`
could log in with the root password. No application container mounts the
root secret, but a safe default shouldn't rest on that, and one environment
line closes it.
Evidence: sandbox, through the shipped service: only `root@localhost`; a
sibling container refused (`ERROR 1045`), the app role logged in from it,
`docker exec` login, the dump and the restore (over the socket) worked, root
over `-h127.0.0.1` inside the container is refused. A data directory created
by the previous compose file: `root@'%'` present and open to a sibling, still
so after switching to the new file, closed by the `DROP USER`, and the drop
survived a restart.
Rejected: a `${MARIADB_ROOT_HOST:-localhost}` knob (no caller); servers only
(the base compose must be safe on its own); leaving `%` (not the safe default).
Cost: no TCP login for `root`, even from loopback inside the container;
nothing documented uses that form.
Revisit when: something needs a remote `root`.

**PostgreSQL's `postgres` logs in only from inside the container: a reject rule in `pg_hba.conf`.**
Decision: `initdb/20-superuser-local-only.sh` inserts `host all postgres all
reject` ahead of the image's catch-all `host all all all scram-sha-256`,
local dev included. A new cluster refuses the superuser over TCP except from
loopback; the socket, `docker exec`, `bin/db-backup.sh` and the app role are
unaffected. A cluster created before keeps accepting it: `docker-server.md`
documents running the same script by hand, then `pg_reload_conf()`, and a
throwaway local volume can `down -v` instead.
Why: parity with MariaDB's `root` (the entry above). The image's catch-all
admits the superuser from any container on `appnet` that has the root
password. No application container mounts it, but a safe default shouldn't
rest on that.
Evidence: sandbox, `postgres:18.6-alpine3.24`, through the shipped service.
A fresh cluster: the hook ran between `10-` and `99-`, the init marker
cleared, healthy; a sibling container refused as `postgres` (`pg_hba.conf
rejects connection`) with either password, the app role accepted from it and
refused with the root password; `docker exec` login, loopback TCP inside the
container, the dump and the restore drill worked. A cluster created by the
previous compose file: open to a sibling, still so on the new file, closed by
the script run as root (the file stayed `postgres:postgres 0600`) plus
`pg_reload_conf()`, a second run changed nothing, still closed after a
restart. With no catch-all line the script exits 1, executed or sourced.
Rejected: a mounted `hba_file` (closes an existing cluster on its next
restart, but ships a full copy of the image's rules, silently ignores hand
edits to `$PGDATA/pg_hba.conf`, and an unreadable mount stops every start);
`ALTER ROLE postgres PASSWORD NULL` (a later `\password postgres` silently
reopens it, and `pg_hba_file_rules` doesn't show it); `listen_addresses` on
loopback (the app connects over TCP); a knob (no caller); servers only (the
base compose must be safe on its own).
Cost: no TCP login for `postgres` from outside the container. The hook
depends on the form of the image's catch-all line, and fails the first
initialization when that changes.
Revisit when: something needs a remote superuser.

**`MARIADB_AUTO_UPGRADE` stays `"1"`; a series bump is dump-first, and rollback is a restore.**
Decision: the flag stays on, servers and local. The first start after a
series bump backs up the `mysql` system schema and runs `mariadb-upgrade`.
`docker-server.md` carries the rule: a patch bump needs nothing; before a
series bump, a dump whose footer and header are checked; putting the old pin
back is never a rollback; the rollback is a restore into an empty data
directory with the old pin.
Why: with `0` the server starts on the old system tables with one `Note`
line and nobody is told. The upgrade unit is the series (`x.y`), not the
leading number: 11.4 → 11.8 ran `mariadb-upgrade` under one number. A series
downgrade is accepted without a warning and is writable, so "put the old pin
back", right for PostgreSQL, would silently corrupt a MariaDB site's
assumptions.
Evidence: 11.4 → 11.8 and 11.8.9 → 12.3.3 ran the upgrade (a
`system_mysql_backup_<old>.sql.zst` in the data directory, `Major version
upgrade detected`, `mariadb_upgrade_info` updated), table and routine
fingerprints identical; through the shipped service with `MARIADB_ROOT_HOST`
and the flag together. The older image on the upgraded data directory came
up healthy and accepted a write. Rollback by restore gave
identical fingerprints. 12.3.2 → 12.3.3 through the shipped service: `MariaDB
upgrade not required`, nothing on disk changed. `MARIADB_AUTO_UPGRADE=0`
on a series bump: one `Note`, nothing upgraded (older image build).
Rejected: `"0"` plus a manual step (the server runs on old system tables
until someone remembers); an environment knob (no caller); a wrapper that
refuses a bump without a dump (no wrapper, see the healthcheck entry).
Wording: "series bump", never "version bump" or "major bump", for MariaDB.
Cost: the `system_mysql_backup_*` file stays in the data directory, owned by
the `mysql` user (uid 999 on the host) and readable by anyone who can reach
the directory.
Revisit when: a pin change alters `mariadb-upgrade` or the entrypoint's
version comparison (it compares `major.minor` only); a kill in the middle of
`mariadb-upgrade` is untested.

**The MariaDB backup tag is the constant `mariadb`.**
Decision: the dump is `<db>-mariadb-<UTC stamp>.sql.zst`. No version is read
or parsed from the container.
Why: the retention pool is per database and tag, so the tag decides what
counts as the same history. A bump leaves no leftover pool, and PostgreSQL's
glob and its `pg<major>` tag are untouched. MariaDB's versioning is not
consistent enough to encode in a name, and the exact server version is in the
dump's own header (`-- Server version`, `-- MariaDB dump`). The image's
environment has no major variable, only the full `MARIADB_VERSION`.
Evidence: dumps of a seeded schema covering the builder's column shapes at
their edges, restored both ways between 11.8.9 and 12.3.3 with the target's
own client: identical row and schema dumps, 25 value probes equal, the
trigger fires. One series step, a hand-built schema, small data.
Rejected: `mariadb<major>` (11.4 → 11.8 ran the upgrade under one number);
`mariadb<major.minor>` (a leftover pool per bump, and no restore need shown);
the full version (a pool of one file); a change to the retention glob
(touches PostgreSQL and weakens the exact-stamp guarantee).
Revisit when: a cross-series restore failure shows up; a version in the tag
only starts a new pool.

**The database healthchecks go `unhealthy` while `max_connections` is used up, and that stays.**
Decision: the `postgres` and `mariadb` checks need a real login as `DB_USER`,
so they fail when every slot is taken (`ERROR 1040 Too many connections` on
MariaDB). `docker-server.md` states it for both. No grant and no reserved
connection is added.
Why: a server at its limit is not healthy, even if it still answers some
clients. Nothing in the stack acts on unhealthy; if something ever does (a
second server, a host tool), that is the behaviour wanted. A host tool that
restarts unhealthy containers would bounce the database under load, which is
the one thing the sentence warns about.
Evidence: MariaDB 12.3.3 through the shipped service, sandbox: 40 app-role
clients against `max_connections` 30: `unhealthy` while saturated, the check's
output `ERROR 1040 (08004): Too many connections`, no restart, no OOM kill;
healthy again after the sessions ended. On a real host the default-tier load
runs left the container `unhealthy` the same way.
Rejected: treating `ERROR 1040` as alive (reports healthy exactly when the
app cannot connect); a `CONNECTION ADMIN` grant (the check no longer uses the
image's `healthcheck` user, and the app role must not get it); a reserved
admin connection (a new port, user and secret).
Revisit when: something starts acting on container health.

**Runtime identity is one compose `user:`; a one-shot `init` service is the
only root step.**
Decision: `php`, `ws`, `cron` and `cli` all start as
`${APP_USER:-www-data}:${APP_GROUP:-www-data}` from `x-app-image`. The FPM
pool carries no `user`/`group`, so its master runs unprivileged too (the
build's `php-fpm -t -R` exists only because that build step is root). A core
`init` service (php-app image, `user: "0:0"`, `network_mode: none`,
`read_only`, mounting only `manager-logs`) creates `app/cli/cron` and
`find … -exec chown`s entries not already owned by the identity; the four
services `depends_on` it with `service_completed_successfully`. Bind mounts
are never touched — their ownership is the host's. This replaces the 2.3.6
design (identity as a build arg rendered into the pool, a root FPM master,
`docker_manage.sh` injecting `-u` on `exec`/`run`, and `entrypoint.sh`
chowning logs after a root migrate).
Why: the case the knob exists for is storage shared with things outside the
stack under a fixed, already-assigned uid (a legacy NFS/EFS tree), often
with several instances per host needing different uids. A build arg meant
one image per identity, a rebuild per change, and a named user added to the
image — FPM rejects `user = #1001`. A runtime identity takes a number with
no passwd entry, one image serves every instance, and no long-running
process is root.
Rejected: gid 0 via `group_add` plus a setgid `2775` log root (the
arbitrary-uid pattern) — puts every service in group root to avoid one
short root step. The wrapper's `-u` injection — it only fired when
`exec`/`run` was the first argument, so any compose flag before it (e.g.
`--profile ws exec php …`) silently ran as root; compose `user:` applies in
every argument order. User-namespace remapping / rootless Docker —
host-level, not shippable; `userns-remap` maps every container by one fixed
offset, so it cannot land an instance on a specific legacy host uid, and
rootless complicates the `mem_limit`/`cpus`/`cgroup_parent` sizing; worth a
doc mention as host hardening only. `cap_drop: [ALL]` — non-root processes
already hold `CapEff 0` and `no-new-privileges` blocks gaining any, so the
gain is only the bounding set. A blanket `chown -R` in `init` — it rewrites
every entry's ctime on every `up`; measured on 50k files: first run
`chown -R` ~85 ms vs `find` ~118 ms, steady state ~78 ms vs ~47 ms with no
writes.
Evidence: live-verified 2026-09-23 on a throwaway instance. Default: FPM
master, workers, `ws`, `cron` all `www-data`. `APP_USER=1234` with no passwd
entry and no rebuild: all healthy, `GET /` 200, `log_check` passes,
`RUN_MIGRATIONS=true` migrates as 1234. `nobody:nobody` (a name already in
the image) works without rebuild. A log volume left by the 2.3.6 stack is
reowned by `init`; a fresh one comes up `1234:1234`. `APP_USER=nosuchuser`:
`init` exits 1 (`find: unknown user`) and `php` stays `Created`. `run --rm
cli` runs `init` first. Not verifiable in that sandbox: host-side ownership
of bind mounts.
Cost: `init` runs on every `up` and shows as an exited container. A project
upgrading from 2.3.6 ports the sample files once and rebuilds; a named user
it added to its Dockerfile keeps working, and a leftover `ARG APP_USER` is
inert.
Revisit when: a service gains a mount that must be writable by the app
identity but isn't a bind mount — it joins `init`'s mounts, not `group_add`.

**nginx runs entirely non-root as `101:${APP_GROUP}`.**
Decision: the `nginx-app` image sets `USER 101` and compose sets
`user: "101:${APP_GROUP:-www-data}"`; no `user` directive, its pid in
`/tmp`, a `/var/cache/nginx:uid=101,mode=0700` tmpfs, and `--chmod=644` on
its config `COPY`s, so it reads media through the app's group without being
its owner. The mount stays `:ro`.
Why: with a root master, the worker switch calls `initgroups()`, which
resets the extra groups to `/etc/group`'s entries for `nginx`. That drops
any group Docker adds, so a group-readable media tree 403'd. Without a root
master the switch never runs. `USER 101` is in the image so that a compose
file without `user:` (an unreconciled server file, a bare `docker run`)
fails loudly instead of starting a root master again.
Trade-off, accepted: master and workers now share a uid. A compromised worker
could rewrite `real_ip.conf` (its tmpfs is 101's) and signal a reload, or,
where the host's Yama `ptrace_scope` is 0, attach to the master. Under a
root master it could do neither. In exchange the container has no root
process and `CapEff 0`, where the master used to hold Docker's default
capabilities. The default (unset `APP_GROUP`) moves from root master plus
`101:101` workers to `101:82` throughout, with the same trade-off. The
rewrite is closed by `nginx-init` (next entry); the attach is a host
setting, `ptrace_scope` 1 or higher, which nginx warns about at start.
Rejected: `group_add` (it works now that no root master calls
`initgroups()`, but adds a second key where `user:` already carries the
group, as for the app services). nginx as `APP_USER` (owner identity on
storage it only reads). `user nginx <group>;` under a root master (resolves
names only, so a numeric `APP_GROUP` would need an `/etc/group` entry baked
per identity; not run). Host-side ACLs on the media tree (per-server setup,
not checkable by the framework). `cap_drop: [ALL]`, on the same grounds as
for the app services above; revisiting it for every non-root service is
open as its own proposal.
Evidence: live-verified 2026-10-28. Master and workers `Uid 101`, `Gid 82`,
`Groups 82`, `CapEff 0`; `ip_unprivileged_port_start` 0, `:80` and `:8080`
listening; healthy; no `user`-directive warning. Media root `1234:82 0750`:
a `0640` file 200, `0600` 403. An app-written upload 200; the WebSocket vhost
answers `101 Switching Protocols`; `APP_GROUP=1234` (numeric, no entry in the
image) healthy with gid 1234. With `USER 101`, the same checks again, plus:
without `user:` master and workers run `101:101`, `CapEff 0`. New image on
the old compose exits 1 on `real_ip.conf.tmp: Permission denied`; the old
image on the new compose exits 1 on `open() "/var/run/nginx.pid" failed (30:
Read-only file system)`. On macOS file sharing a `0600` file serves 200, so
the media boundary was checked on Linux: `0640` 200 and `0600` 403 whether
the owner is `1234` or the app's `82`, and both 403 as `101:101`.
Revisit when: nginx needs another writable path. It must be 101's, so give
it a tmpfs with the `uid` option or put it under `/tmp`.

**nginx's runtime config is rendered by `nginx-init`, and nginx mounts it
`:ro`.**
Decision: a core one-shot `nginx-init` (nginx image, uid 101,
`network_mode: none`, `read_only`) runs `nginx-runtime.sh render` on every
`up`, writing `real_ip.conf` and its inputs into the disk-backed named
volume `nginx-runtime`. nginx mounts it `:ro` at `/etc/nginx/runtime` and
`depends_on` it with `service_completed_successfully`. nginx's entrypoint
runs `nginx-runtime.sh check`, which exits 1 when there is no render or
its inputs differ from nginx's own environment. Both services take the
variables from the anchor `x-nginx-runtime-env`. A second hook warns when
the host's `ptrace_scope` is 0 or Yama is absent.
Why: with master and workers on one uid, the render in a 101-owned tmpfs
was writable by any worker. It is included in `http {}`, so a rewrite and
reload changed routing and logging for all traffic, persisted, and logged
nothing at the shipped level. The kernel enforces `:ro` for every uid. The
check exists because moving the render out of nginx creates a way to run
stale config: an edit applied with `up -d --no-deps nginx` skips
`nginx-init`. Refusing the start makes that loud, where a doc note would
not.
Rejected: `depends_on: restart: true` to restart nginx after a re-render
(unverified, and it leaves `--no-deps` serving stale config). A root
entrypoint that renders, then drops to 101 with `setpriv` (no staleness,
but root at every start, reverses `USER 101`, keeps `SETUID`/`SETGID`). A
root master with workers on another uid (also closes the ptrace path, but
a long-running uid 0 process, and numeric `APP_GROUP` breaks again).
Baking the list at build (undoes one image per topology). A tmpfs-backed
volume (not needed; content is not secret). Refusing to start at
`ptrace_scope` 0 (dev VMs often have no Yama).
Evidence: live-verified 2026-10-28 (`local`, Compose v5.5.1). `nginx-init`
exits 0; the new volume comes up `101:101` from the image directory; nginx
healthy, `/`, `/nginx-health` 200, WebSocket `101`. Writes to
`/etc/nginx/runtime` from nginx: `Read-only file system`. The render is
byte-identical to the old `15-real-ip.sh` for three entries and a custom
header; `*` and `X;evil` still exit 1. An edit applied with `--no-deps
nginx`: nginx restart-loops on the stale-render error; the same edit with
`up -d` re-renders and starts; a plain `restart nginx` passes. The new
image without the volume exits 1 on `no render`; the previous image on the
new compose still starts, rendering into its own tmpfs. Compose re-runs a
completed one-shot on every `up`, even with no config change. Ptrace
access, probed through `/proc/<pid>/mem` with Yama absent: a uid-101
process in the nginx container reads the master's memory; uid 101 against
the php-fpm master (uid 82) gets `Permission denied`. Not checked on a host
running AppArmor.
Revisit when: a new runtime-adjustable nginx setting appears. It goes in
`nginx-runtime.sh`, its `inputs` and the anchor, never in an entrypoint
script that writes inside nginx's container.

**`cli_run.sh` sets `umask 022` itself.**
Decision: `docker/php/bin/cli_run.sh` runs `umask 022` before exec'ing PHP.
Why: `docker exec` processes inherit the Docker daemon's umask, not the
container's. Where `dockerd` runs with umask 0, every file an exec'd CLI
command writes — including into `private/`/`media/` bind mounts — comes out
`0666`, writable by any host user. Neither compose nor the entrypoint reaches
an `exec`'d process; the CLI runner is the one path every framework command
takes. Ad-hoc `exec … sh` shells remain the daemon's.
Evidence: live-verified 2026-09-24 on a daemon with umask 0 (services and
`run` still `0022`): via `exec … cli_run.sh`, PHP's umask, a log file, a
`private/` file and an async-style `>>` redirect went `0000`/`666` →
`0022`/`644`. A systemd-managed host showed `0022` for `exec` already.
Cost: none.
Revisit when: never.

**One database container per instance, never a shared server.**
Decision: each instance keeps its own bundled DB container, credentials, and
volume; the tuning work sizes that model rather than consolidating it.
Why: an instance is initialized with its own database and password by
design, so its data and config move with it as one unit; and a misbehaving
site (a query that blows its memory budget) takes down only its own
database — the kernel OOM-kills inside the container that hit its cap.
Evidence: live OOM tests confined every kill to the container under load;
neighbours were untouched. The guarantee is conditional: it holds only
while the sum of caps fits the host (otherwise the host-wide OOM killer
picks any container), and it covers memory only — disk I/O and CPU credits
stay shared (a capped MySQL spilled 2.6 GB of temp tables to disk).
Cost: every instance pays its engine's fixed floor — measured idle, tuned:
MySQL ~155 MiB, MariaDB ~70, Postgres ~20–30. MySQL's floor barely moves
with its buffer pool, which makes it the expensive engine to multiply.
Revisit when: an engine's fixed floor times the instance count stops
fitting the hosts projects actually run on.

**Database engines are sized from `docker.env` flags, fitting inside their
cap — not left at stock defaults under a cap.**
Decision: each DB service's `command:` carries its sized knobs from
`docker.env` (buffer pool/shared buffers, `max_connections`, per-session
temp memory, `performance_schema`), next to its `mem_limit`; `memswap_limit`
equals `mem_limit` on every service. Defaults: MySQL 512m, MariaDB and
Postgres 640m, `max_connections` 30; MySQL `performance_schema` off and
binlog disabled; MariaDB `tmp_table_size` 4M; Postgres parallel query off,
`shm_size` 128m.
Why: no engine reads its cgroup limit, so a cap over stock settings is a
kill threshold, not a tuning — stock MySQL (`temptable_max_ram` 1G) can
outgrow its whole cap by itself. `max_connections` is the lever that makes
"concurrent sessions × per-session peak" finite, and past it clients get a
refused connection instead of the server being killed.
Evidence: 30 concurrent GROUP BY + ORDER BY sessions over ~450 MB: MariaDB
and Postgres were OOM-killed at 384m and 512m (stock per-session settings
and tuned ones alike), clean at 640m; MySQL peaked at 457 MiB inside 512m.
Temp-table spills produced dirty page-cache bursts up to ~90 MiB charged to
the container, which is why a cap sized from anonymous memory alone failed
by timing. Stock MySQL idled at 453 MiB, 224 of it `performance_schema`;
tuned, 162. Details and the small-host tier in the shipped
`docker-tuning.md`.
Cost: `performance_schema` diagnostics are off until re-enabled; MySQL
point-in-time recovery from binlogs is unavailable on the bundled profile
(dev-only by design).
Revisit when: a pinned database image tag changes (re-run the load test in
the shipped `docker-tuning.md`), or MariaDB's cgroup memory-pressure
feature (it logs "memory.pressure not writable" in a stock container)
becomes usable and can replace static sizing. Making PostgreSQL a server
tier didn't trigger a re-run: the sizing is per cap, and a server budgets
its instances with the worksheet.
Amended 2026-11-07, for MariaDB on the 12.3.3 pin (re-run as the entry asks):
640m with 30 sessions ran clean (peak anonymous memory 478 and 447 MiB in a
sandbox with 16 KiB pages; 438 and 422 MiB on a 2-CPU, 4 KiB-page arm64 host)
and the 384m small tier ran clean (332 and 298 MiB; 223 and 208 MiB on that
host, transparent huge pages off); 256m was killed. The "OOM-killed at 512m"
claim for MariaDB did not reproduce: on that host 512m survived one burst (421
MiB anonymous, after a restart, transparent huge pages off), and the
default-load run at 384m was killed. The harder condition (right after a bulk
load) was not run at 512m, so the default stays 640m. PostgreSQL's numbers
were not re-run.

**Fleet cap via `cgroup_parent`, opt-in and empty by default.**
Decision: every service merges an `x-fleet` fragment setting
`cgroup_parent: ${CGROUP_PARENT:-}`; the host owns the parent (a systemd
slice with `MemoryMax`) and its size.
Why: on a host shared with unrelated services, per-container caps only
protect those services if every cap on the box sums below available RAM.
One parent limit bounds the whole fleet however many instances it holds.
Evidence: empty value verified as Docker's default placement; a set value
applied to every service (`docker inspect` → `HostConfig.CgroupParent`).
The systemd-slice path is not exercised here — the dev sandbox runs the
`cgroupfs` driver.
Revisit when: verified on a systemd-driver host; record the result here.

**One healthcheck interval for every service, no dev/prod split.**
Decision: every healthcheck uses `interval: ${HEALTHCHECK_INTERVAL:-30s}`
and `retries: 3` (previously 10s for Valkey and the databases, 30s
elsewhere, databases at 10 retries; `PHP_HEALTHCHECK_INTERVAL` renamed).
FPM excludes `/ping` from its access log (`access.suppress_path`).
Why: outside Swarm nothing restarts an unhealthy container, so the
steady-state interval only decides how soon `docker ps` or an external
monitor sees trouble — 30s × 3 retries ≈ 90s. Startup ordering doesn't
depend on it: Docker probes every 5s during `start_period` regardless. The
one real dev/prod difference was log noise (an FPM access line per `/ping`,
~2.9k/day at 30s), fixed at the source instead of by stretching the
interval.
Evidence: probes measured at 20–65 ms wall each; ws/cron healthy 6s after
start on a 30s interval, php 5s after start on 300s. With
`HEALTHCHECK_INTERVAL=5s`, five php probes produced zero `/ping` log lines
while normal requests still logged. Host-side exec CPU not measured (daemon
runs outside the dev sandbox).
Revisit when: a deployment runs a monitor that acts on health status and
needs faster detection — shorten that host's `HEALTHCHECK_INTERVAL`, don't
fork the defaults.

**Valkey is part of the core set, not a profile.**
Decision: `valkey-state` and `valkey-cache` stay core services that `php`
waits on; the framework does not ship a Valkey-less shape.
Why: removing them is not a compose-only change — the cache must move to
`CACHE_ADAPTER=file` and sessions to the database driver, which is an app
configuration decision a project makes for itself. Projects on a tight
memory budget do exactly that, editing their own compose; `docker-tuning.md`
names it as one of the levers for fitting several instances on one host.
Revisit when: several projects carry the same Valkey-less edit, making a
supported profile cheaper than the drift.

**App log retention — a `manager/tools` command, not logrotate.**
Decision: `manager/tools/log_prune` owns retention for `app/` (gzip aged
daily files, delete aged archives) and `cli/` (copytruncate oversized job
logs) by default; `streams=app` opts a project out of the `cli/` half for
one that prefers logrotate there instead.
Why: `app/` files are dated, so they need age-based pruning, which
logrotate fits poorly; a `manager/tools` command reaches every project on
`composer update` with no shim, runs on bare hosts too, and the sample's
PHPUnit suite can cover it. Rejected: a dedicated sidecar container (one
more container per instance on the hosts least able to afford it); host
logrotate against the Docker volume path (couples to
`/var/lib/docker/volumes/…`, root on the host, unshippable — host cron
*triggering the command through compose* is a different thing and is the
shipped Docker-no-cron-profile path); retention inside `MGR_Log` itself
(blocked on the same core-override adoption gap the `correlation-id`
proposal names, and the `cli/` cap would only fire at job spawn anyway); a
log driver instead of files (trades disk for retention and breaks
`log_check`).
Cost: a second retention mechanism to know about alongside the bare-host
logrotate template, which still exists for `cli/`/`cron/` (never both on
`cli/`) — `docker.md`'s "Retention" section covers the split.
Revisit when: `MGR_Log` gets a subclass seam — then reconsider (D) as a
cheaper, framework-layer alternative to a separate CLI command.
Refined 2026-09-23: the two stages that **delete** data (`app/` gz
delete-after, `cli/` archive `keep`) default to `0` (off) in
`system/package/config/lib_log_prune.php`'s own fallback; compress-after and
max-size stay real defaults since they're non-destructive. Why: this
fallback is the only layer that reaches an *existing* project on a bare
`composer update` with no file reconciliation and no doc read — unlike the
Docker files, the sample crontab line, or `sample/.env.sample`, all of
which need a deliberate copy step first. `sample/.env.sample` still ships
the recommended 30/3 for a project that's copied it. Considered and
rejected: defaulting every stage to `0` (makes the nightly job an inert
no-op until configured, defeating its purpose, and non-destructive stages
don't need the same caution); defaulting `dry_run` to `1` instead (protects
a curious manual invocation but not an unattended cron line copied verbatim
from the docs, which passes no arguments — the two delete stages needed
their own off-switch regardless).
Refined 2026-10-06: `log_prune` gained a fourth stream, `api`, which deletes
`api_log` rows older than `MGR_LOG_PRUNE_API_DELETE_AFTER_DAYS` — the third
delete stage, `0` (off) in the package for the same reason as the other two;
`sample/.env.sample` recommends 60, longer than `app/`/`cli/`'s 30/3 because
`api_log` is also the security record of which `uri` received which request,
reviewed over a two-to-three-month horizon, where the file logs are debug
logs. Decision: delete by primary-key range in 10 000-id chunks, with
`time < cutoff` repeated per chunk. Rejected: one `DELETE … WHERE time < ?`
(unbounded lock and binlog/WAL on a multi-GB first run), `DELETE … LIMIT`
(not portable across the four engines), archive-then-delete (an open design:
the `transient-table-archival` proposal), and an automatic `OPTIMIZE`/`VACUUM
FULL` after a prune (locks or rewrites the table under a live API — documented
as a manual step instead). The original `api_log` migration also gained an
`add_index` on `time` rather than a `_v2`: a named exception to
`mgr-migrations`' never-edit rule, because the framework has no optional
migrations, the plain `CREATE INDEX` on PostgreSQL blocks every REST insert on
a large table, and the stage does not need the index. Cost: fresh and existing
installs differ on that one index (a later `_v2` `add_index` would be a no-op
on fresh installs, so it can be promoted if that stops being acceptable), and
`log_prune` now spans files and a database table — the nightly run opens the
REST DB group, skipped when the threshold is 0.

**Pin report: upstream release dates for the hold window, Docker Hub push only as fallback.**
Decision: `bin/docker-pin-report.php` lists each repository's tags in one
registry call and dates each shown version from endoflife.date when it is
that cycle's latest patch, else from the upstream GitHub release, else from
Docker Hub's `tag_last_pushed` (marked `HOLD?`). Release channels come from
`docker-library/official-images`, support windows from endoflife.date.
Runs in the `tools` service.
Why: Docker Hub exposes no first-release date and every rebuild moves the
push date — the first run showed PHP 8.5.11 as pushed 0 days ago.
endoflife.date lags (it still listed PHP 8.4.25 as latest the day after
8.4.26 shipped), hence the GitHub fallback. Series levels alone missed
MySQL's `lts` (9.7.2) behind `innovation` (26.7.0); channels close that.
The paginated Hub tag API would need ~19 pages for php's fpm-alpine variant
alone.
Cost: a per-image `UPSTREAM` map to maintain; for MySQL and PostgreSQL the
endoflife.date date matches the git tag, which can precede general
availability and under-hold.
Revisit when: Docker Hub exposes a tag creation date, or a pin moves to a
registry other than Docker Hub (the report skips those).

**Extensions install through PIE, not PECL.**
Decision: `redis` and `msgpack` install with a SHA256-pinned `pie.phar` and
exact-version `pie install phpredis/phpredis:6.3.0` /
`msgpack/msgpack-php:3.0.1`; `docker-php-ext-enable` is gone and `libtool`
joins the build-only packages.
Why: `pecl.php.net` was the sole download source and returned HTTP 500 during
an outage, which only shows on a build with no layer cache. PIE resolves the
same packages through Packagist and GitHub. A throwaway build showed PIE
writes the same `docker-php-ext-*.ini` enable files itself, handles the
`v`-prefixed msgpack tag transparently, and warns when `libtool` is missing.
`pie.phar` is one arch-agnostic artifact, so one SHA256 and no per-arch case.
Cost: the build needs `github.com` and Packagist. Accepted: verified on arm64
only; amd64 had no emulation in the sandbox, so it is checked on an
amd64-capable machine before release.
Revisit when: amd64 is verified, or PIE changes how it places extensions.

**Pin checksums come from one script; PIE trusts an immutable release's digest.**
Decision: `bin/pin-checksums.sh <supercronic|pie> <version>` prints a
paste-ready block and never edits a file. The pin report also reads
`pie install vendor/package:X.Y.Z` lines from Packagist, matching only that
exact shape.
Why: supercronic's SHA256 is anchored to aptible's author-published SHA1.
php/pie publishes no such hash, but its releases are GitHub immutable
releases, so the release digest cannot change after publication; the script
refuses a non-immutable release and requires the download to match the
digest. Rejected: `gh attestation verify` (a new host dependency), and
parsing `pie install` constraints or ranges (no caller needs them).
Cost: an immutable release vouches for the bytes GitHub holds, not for what
the project published first; the pie pin is weaker than the supercronic one.
Revisit when: PIE publishes a signature or hash of its own, or a second
`pie install` shape appears in the Dockerfile.

**`valkey-state` sized `2 × maxmemory + 64m`, verified per host by a profiler; 128mb by default.**
Decision: `VALKEY_STATE_MEM_LIMIT ≥ 2 × VALKEY_STATE_MAXMEMORY + 64m`, shipped
as 128mb / 320m, with `bin/valkey-profile.sh` to verify a pairing — or a
tighter one — on the host that runs it.
Why: every AOF rewrite and RDB save forks; with writes running from the
fork's start, the copy reached the whole dataset at 32, 128 and 256mb alike
(reference host, `cpus: 0.5`), so the peak is ~2× the dataset plus 10–25 MiB
whatever the host's speed. 256mb / 384m was OOM-killed on every run; 256mb /
512m survived at a 5% margin. 256mb had no recorded rationale, and the
service holds only sessions (default TTL 24 minutes). A script rather than
a table because page size, THP, overcommit and cgroup accounting differ per
host (the reference is an arm64 VM with 16 KiB pages), and a project short of
RAM can prove a cap below the rule — 32mb passed at 96m against the rule's
128m. An earlier `docker exec` sampler, every 0.3 s, missed the ~0.2 s spike
and read about half the peak; the profiler samples every 50 ms from an
uncapped sibling and cross-checks against `aof_last_cow_size`. Raising or
disabling `auto-aof-rewrite-*` didn't lower the peak: one rewrite reaches it.
Cost: the fixed 64m over-provisions small tiers; a bash + python3 host
script that tracks the compose shape it reads. A project that outgrows
128mb gets a 500 on every request that starts a session, not degraded
sessions: CI3's redis driver takes its session lock with a `SET` that
`noeviction` refuses, and phpredis throws uncaught. Watching `used_memory`
is what prevents it.
Revisit when: queues move to `valkey-state` — Path B's own revisit
condition, a second Redis connection enabling Path A. Queue entries can't be
evicted and can back up, so the dataset stops being bounded by the session
TTL.

**The bundled PostgreSQL and MariaDB are production tiers for small sites; a managed database stays the recommendation at scale.**
Decision: the `postgres` and `mariadb` services are supported on server
instances, each with its data protected from `down -v`, a non-superuser app
role, and a host-side backup script. MySQL stays dev/local only until it gets
the same treatment. The shipped `docker-server.md` carries the procedure.
Why: small sites where a managed instance per site costs more than it
warrants already fit the one-container-per-instance model; what was
missing was everything production needs around it, and none of that
depends on scale.
Evidence: each mechanism was checked in a sandbox (Engine 29.7, Compose
5.5.0) and the ownership- and mode-dependent parts again on a real Linux
host (Engine 29.8, Compose 5.5.1): data protection, the role and its
password, migrations including the builder's plpgsql trigger pair running
as the role, backups with an upload through a write-only credential, and a
restore drill. A full stack deployed on that host ran end to end, through
migrations, login and a backup upload. For MariaDB (12.3.3): the same
mechanisms in a sandbox (Engine 29.9, Compose 5.6) through the shipped
service: first start, the app role's grants, migrations, the sample suite, the
backup script, the healthcheck against each failed-initialization shape, the
existing-data-directory step, a series bump with rollback by restore and a
patch bump. On a real Linux host (Engine 29.9, Compose 5.6), the shipped
service started from a scratch copy of the compose file showed data
protection under a locked parent, file-backed secrets read by the shipped
healthcheck, the backup script as root with root-owned files, `root` only as
`root@localhost`, the restore drill and the startup noise; a purpose-built
compose file carrying the service's environment, flags and caps showed the
load tiers.
Cost: whoever runs the server owns scheduling, off-host storage and
alerting; the framework ships requirements and recommendations only. Every
deploy that recreates the whole stack restarts the database. A MariaDB dump
is consistent for InnoDB tables only.
Revisit when: the first production deploy of either engine shows a gap the
end-to-end run didn't, or MySQL joins the tier (it plugs into the same
label, layout and engine seam).

**No point-in-time recovery on the bundled tier.**
Decision: the worst-case loss is everything written since the last good
dump. PostgreSQL has no WAL archiving built and MariaDB runs with its binary
log off; the docs say so.
Why: the tier targets small sites, and a dump interval is a loss window
those sites can state and accept. For MySQL the equivalent question is the
binlog (disabled for sizing, see above); it belongs with MySQL's own server
work.
Evidence: MariaDB 12.3.3 through the shipped service, sandbox: `log_bin`
OFF, `SHOW BINARY LOGS` refused ("You are not using binary logging"); the
compose file passes no binary-log flag, so this is the image default.
Cost: a site that can't lose a day needs a shorter dump interval or the
managed tier.
Revisit when: a site needs a loss window shorter than any practical dump
interval, or MySQL joins the tier.

**Data protection: bind paths behind a variable, locked at the parent.**
Decision: `${POSTGRES_DATA:-postgres-data}` and
`${VALKEY_STATE_DATA:-valkey-state-data}`; unset or empty keeps today's
named volumes, a server points both at `data/…` and makes `data/` itself
`root:root 0700`, leaving the per-engine directories to Docker.
Why: `down -v` deletes named volumes, and a bind path is the one thing it
never touches. Rejected: `external: true` — Compose picks what `down -v`
deletes by its project label, so a compose-created volume adopted as
external is still deleted, and `volume prune -a` removes an unused external
volume; a fixed `name:` volume has the same problem.
Evidence: on a real host, `0700` on the bind path itself stopped Postgres
from starting. The image's entrypoint creates `PGDATA` as root, then
re-runs itself as `postgres`, and that second pass has to traverse the
mount root to reach `PGDATA` two levels down. Valkey never hit it, because
its entrypoint chowns its own mount root. Docker's own `root:root 0755` for
a missing bind path works, and the locked parent still keeps every
non-root host user out.
Cost: the server creates one directory before the first `up`; through
`docker_manage.sh`, every instance of a checkout resolves relative paths
against the same `docker/`, so the documented value carries the instance
name.
Revisit when: never, unless Compose gains a volume that `down -v` skips.

**A server copy of the compose file removes the profile from `postgres`; pinning profiles and override files were rejected.**
Decision: a deployment that runs a copy of the compose file with its own
tooling deletes `profiles: [postgres]` in the copy.
Why: `COMPOSE_PROFILES` works only until something runs compose with a
`--profile` flag, which replaces it rather than adding to it; an override
file is ignored once `-f` is explicit. Both were checked on Compose 5.5.0
with scratch files. A deployment may call compose with a single `-f` and no
profile flags, so neither can be relied on.
Cost: the copy diverges from the shipped file by one line, which every
re-sync has to carry.
Revisit when: Compose makes profile flags additive.

**The app role: an init hook creates a non-superuser database owner, and a root wrapper supplies its password.**
Decision: `POSTGRES_USER` is the superuser `postgres` (from
`db_root_password`); `initdb/10-app-role.sh` creates `DB_USER` as
`LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE`, owning the database so it
keeps `CREATE` on `public` (PostgreSQL 15+ revokes it from non-owners).
`postgres/entrypoint.sh` reads `db_password` as root and hands it over in
an environment variable the image unsets before the server starts; a
marker refuses any cluster whose init never finished.
Why: the image makes `POSTGRES_USER` a superuser, so the app ran as one.
Rejected: a migration-time step, a per-`up` one-shot, a manual `psql`
step, a dedicated schema owner, and reading the secret inside the hook —
the hook runs as `postgres`, so the secret would have to be readable by
that uid, tying host modes to the image and handing it the app password.
The marker exists because the image doesn't clean up a half-initialized
cluster: after a failed hook it starts healthy without the role. And an
unreadable secret read through psql's ``\set pw `cat …` `` becomes an empty
string, `CREATE ROLE` then succeeds with no password, and psql exits 0 even
with `ON_ERROR_STOP` — so the password's presence is checked twice, in the
wrapper and in the hook.
Evidence: sandbox and real host — role `rolsuper = f` with a password,
every secret `root:root 0600`, 0 password occurrences in the server's
environment or logs (including with every statement logger on), the
builder's function and trigger created and fired as the role. A major-bump
rollback (18.6 → 19beta4 → 18.6) restarts the old cluster.
Cost: roles and untrusted extensions (pgvector among them) need
`psql -U postgres`. A cluster initialized before this keeps its app user as
superuser and has no `postgres` role until it is recreated; there is no
switch-over. Accepted: the marker is written before the image's own pre-init
checks, so their errors also show the "never finished" message; the
password sits in the temporary init server's environment while it runs.
Revisit when: the image runs init hooks as root, or ships a supported
non-superuser bootstrap.

**Backups: a host job that discovers labelled containers, not a sidecar or an app-side job.**
Decision: `bin/db-backup.sh` dumps every running `mgr.backup=<engine>`
container (`pg_dump -Fc -Z0` piped to host `zstd`, `.partial` then
rename), keeps the newest N good dumps by the filename's stamp, and
optionally uploads each new dump. The label, the `backups/<engine>/`
layout and the filename are a contract across framework versions.
Why: the framework owns a correct dump; when it runs and where copies go
belong to whoever runs the server. Rejected: a sidecar with a sleep loop
or `crond`; an app-side cron with an S3 library (the app image carries
`libpq`, not `pg_dump`); dumping onto a bind mount from inside the
container (page cache charged to the database's cap, an uncompressed peak
on disk, and `70:70 0644` dumps any host user can read); `-Fp` and `-Fd`
(`-Fc` keeps owners and allows `--clean` and selective restore); a
configurable host uid; age-based retention; an in-script staleness check;
a generic upload hook, `aws s3 sync` and date folders.
Evidence: sandbox and real host — dumps `0600` in `0700` directories,
retention keeping the newest, a `pipefail` kill leaving only `.partial`,
an upload under a write-only credential including multipart, and
`pg_restore` from the stream into a scratch database with owners kept.
Two independent reviews hardened it against hostile labels (path checks
through a pinned working directory, `DB_BACKUP_ALLOWED_ROOT`) and one site
aborting the rest.
Cost: off-host storage, scheduling and alerting are the server's job.
Accepted: stopped containers are skipped without a log line; there is no
`fsync` before the rename; stacks run from one directory pool retention
for a shared database name.
Revisit when: an engine's dump can't stream to stdout, or the contract has
to change (a breaking change with an upgrade entry).

**Major-version bumps: a documented dump-and-restore rule, no guard of our own.**
Decision: minor bumps are safe; a major bump is dump, stop, move the data
directory aside, bump, start empty, restore. The image's own upgrade check
is the guard.
Why: a new major on old data is refused, not corrupted: the container
exits with a `pg_upgrade` message and restart-loops, the data untouched,
and the old pin starts it again. Rejected: a preflight guard of our own, an
automatic dump before every deploy, and a major-version flag in the pin
report.
Evidence: 18.6 → 19beta4 on the same volume, sandbox — refusal, then a
clean 18.6 restart; an 18.6 dump restored into a fresh 19beta4 cluster.
The entrypoint is byte-identical between those two images.
Cost: a major bump is a short outage and a manual restore. The wrapper
mirrors three details of the image's entrypoint; the shipped
`docker-internals.md` lists them for a re-check on every major.
Revisit when: 19.0 is released (re-check the entrypoint against the
wrapper before the pin moves), or the image gains an in-place upgrade path.

**nginx is on `frontnet` only, shared with `php` and `ws`.**

Decision: nginx joins one network, `frontnet`; `php` and `ws` join both
`frontnet` and `appnet`; every other service stays on `appnet`. A proxy
container reaches nginx through a network of its own added to nginx, never
`appnet` or `frontnet`.

Why: nginx is the only internet-facing application service and requires
direct access to `php` and `ws`. Those hops are therefore part of the
accepted application trust boundary. nginx has no reason to reach the
database or Valkey services directly, so `frontnet` removes that unnecessary
network path. Internal services that require application resources remain on
`appnet`.

Evidence: FPM does not provide a suitable authentication boundary for the
nginx → PHP FastCGI hop. `listen.allowed_clients` requires IPv4 literals,
which are unsuitable for dynamic Docker addressing. Live-verified 2026-10-29
on postgres, with and without `ws`: from nginx, neither Valkey service nor
the database resolves, while `php:9000` and `ws:9008` connect and the app
and WebSocket vhosts answer; `php` and `cron` retain their Valkey and
database access.

Cost: a second network to keep in sync across compose copies; proxies attach
through their own network.

Revisit when: the nginx → PHP trust boundary can be further restricted
without relying on container IP addresses, or another service becomes
internet-facing.

**The scaffold's base image moves to PHP 8.5; 8.6 waits.**
Decision: `sample/docker/Dockerfile` builds on `php:8.5.x-fpm-alpine3.x`,
and `opcache` joins `docker-php-ext-install` only when `PHP_VERSION_ID <
80500`. The `^8.3` floor does not move, 8.4 stays supported (no framework
code depends on the pin), and the move is optional for projects, framed so in
the upgrade notes. 8.6 is parked.
Why: 8.4 leaves active support on 2026-12-31. A scaffold on the newest
verified series keeps its pins current for every project that follows it;
a project that stays on 8.4 owns its own `8.4.x` bumps. 8.5 builds opcache
into the binary, so the unconditional install broke the build; a version test
keeps 8.3 and 8.4 building from the same file.
Evidence (2026-11-20, latest patch of each series, PostgreSQL unless noted):
the sample suite (172 tests), 285 GET probes and 23 CLI probes on 8.5.13 match
8.4.28; 8.3.37 passes the suite and matches 8.4 apart from the documented
PostgreSQL emulation difference; MySQL, MariaDB and the native `mysqli`/
`postgre` drivers pass the suite on 8.5; WebSocket relay, spreadsheet, S3 and
JWT smoke checks show no deprecations. Fixes landed in the framework:
`finfo_close()` ×2, `curl_close()` and a now-dead `imageflip()` guard. The CI3
base guards its own 8.5 deprecations behind `PHP_VERSION_ID`. Deprecations
are invisible outside `APP_ENV=local`, where they become a 500: the bootstrap
masks them in every other environment, so a run that captures them swaps the
handler after boot (see `framework-workflow.md`).
8.6.0 (released 2026-11-19) needed no framework change but three image
changes: the official image is ZTS-only, `phpredis` 6.3.0 and `msgpack-php`
3.0.1 do not compile (their development branches do), and GD links
`libwebpdemux` and `libwebpmux`, which the runtime `apk` list lacks. With
those worked around, the suite, probes, WebSocket relay and session cookies
matched 8.5.
Cost: new projects bootstrap on 8.5 and meet its `local`-only deprecations in
their own code; existing projects are untouched until they reconcile.
Revisit when: `phpredis` and `msgpack` tag releases that build on 8.6, or 8.4
approaches its EOL (2028-12-31) with projects still pinned to it.

**The `application/` and `public/` `COPY`s set `--chmod=u=rwX,go=rX`.**
Decision: in the `php-app` stage both tree `COPY`s carry `--chmod=u=rwX,go=rX`.
The `nginx-app` stage takes `public/` through `COPY --from=php-app`, which
keeps modes, so it inherits the result.
Why: a `COPY` takes the build context's mode as-is, and a checkout whose files
are `0600` (a tool that resets modes, a restrictive umask) bakes files the
runtime identity cannot read, in the php image and, for `public/`, in the
nginx image (uid 101). The symbolic form is the one that works on a tree:
`X` gives directories the execute bit and adds none to a file that lacks it.
Rejected: `644` (strips `x` from every subdirectory), `755` (makes every file
executable), a `RUN chmod -R` after the `COPY` (stores the tree twice, once
per layer), `--chown` (sets the owner, not the mode).
Evidence: live-verified 2026-12-04, BuildKit with the floating
`dockerfile:1` frontend. A `0600` file and a `0700` directory planted in each
tree baked as `600`/`700` before the change and as `644`/`755` after, in the
php image (both trees) and the nginx image (`public/`); the runtime identities
read them after.
Cost: group and other write bits are dropped from baked files, and a file
that was executable in the context keeps `x`. An image built from a project's
own Dockerfile keeps the old modes until the project adds the flag.
Revisit when: the frontend stops accepting symbolic modes in `--chmod`.

**The image owns the php healthcheck; compose sets only its timing.**
Decision: the `php-app` image ships `docker/php/healthcheck.sh` as
`/usr/local/bin/healthcheck.sh`, and the Dockerfile `HEALTHCHECK` calls it in
exec form. The compose `php` `healthcheck:` carries only `interval`,
`timeout`, `retries` and `start_period`. The script runs `cgi-fcgi` with an
empty environment and, on failure, prints its exit code and the first 300
bytes of its output, which Docker keeps in `.State.Health.Log`. No automated
regression check: the sample suite cannot reach a Docker healthcheck.
Why: `cgi-fcgi` forwards its environment to FPM as FastCGI params, and FPM
closes the connection once those pass about 8 KB, so the check must not
depend on how much configuration the container carries. With one copy of the
test, a compose file cannot drift from the image, and an older image paired
with a newer compose file still runs its own test.
Evidence: live-verified 2026-12-10, PHP 8.5, Compose v5.8.0. In a throwaway
container with the environment padded, the previous inline check failed from
about 8 KB (`fcgi_get_params()` in FPM's `main/fastcgi.c` rejects a pair that
does not end inside its record); the script passed at every size through
32 KB. A `healthcheck:` with timing keys only renders no `test`, and the
container's `Config.Healthcheck.Test` is the image's with compose's interval.
Other Compose versions not run.
Revisit when: `healthcheck.sh` changes. Re-run the padded-environment check
through 32 KB, and keep pass/fail at "FPM answers `/ping`": nginx, ws and cron
wait on php being healthy, so checking a dependency there would turn that
dependency's blip into a refused start on the next recreate.

**A security release may break the one-Alpine-version rule; the pin follows the tag the vendor publishes.**
Decision: both valkey services pin `8.1.13-alpine3.25` while php, nginx and
postgres stay on `alpine3.24`. The one-Alpine-version rule in `docker.md` holds
for routine bumps and yields to a security release published on a different
Alpine.
Why: valkey publishes no `8.1.13-alpine3.24`, and nginx had no `alpine3.25`
tag, so waiting to move together would leave the fix unapplied.
Evidence: Docker Hub tag listings 2026-12-10; `bin/valkey-profile.sh` PASS on
the 3.25 image (peak 249 MiB, margin 71 MiB).
Revisit when: nginx publishes an `alpine3.25` tag. Move every image together
then and drop the mismatch.
