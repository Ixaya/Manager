---
title: Support matrix
description: The database engines, authentication methods and runtime requirements this framework implements, with the file and line each row comes from.
lang: en
order: 60
nav_label: Support
slug: docs/support
---

# Support matrix

Every row on this page was read from the repository at `master` (`1f5e1cc`), and
each one carries the file and line it comes from. Nothing here is listed because
it is desirable or because a competing product has it: if a value does not appear
in the code, it is not on this page.

Two different questions get two different columns below, because they are not the
same question:

- **Accepted** — the code turns a configuration value into that engine or method.
- **Exercised** — the project's own test pass actually runs it.

A page that collapses both into "supported" is advertising, not documentation.

## Database engines

The normalisation lives in one file: `MgrDriver::fromCI()` turns the driver string
a connection is configured with into a five-case enum.

| Engine | Driver values that resolve to it | Exercised by the suite | Source |
|---|---|---|---|
| PostgreSQL | `postgre` · `pgsql` | Yes — every release, on `pdo/pgsql` and on native `postgre` | `system/package/helpers/manager_db_driver_helper.php:48` and `:58` |
| MySQL | `mysqli` · `mysql` · `mariadb` (folded into MySQL by default) | Yes — every release, on `pdo/mysql` and on native `mysqli` | `system/package/helpers/manager_db_driver_helper.php:47` and `:56` |
| MariaDB | `mariadb` (only when not folded — `unifyMysql: false`) | Yes — every release, as `pdo/mysql` | `system/package/helpers/manager_db_driver_helper.php:57` |
| SQL Server | `sqlsrv` · `mssql` · `dblib` | **No routine pass.** Accepted by the enums; not exercised by the suite | `system/package/helpers/manager_db_driver_helper.php:49` and `:59` |
| SQLite | `sqlite3` · `sqlite` | **No routine pass.** Accepted by the enums; not exercised by the suite | `system/package/helpers/manager_db_driver_helper.php:50` and `:60` |

The enum cases themselves: `system/package/helpers/manager_db_driver_helper.php:17-23`.

### How a driver value is resolved

`fromCI()` takes the connection's `dbdriver`, plus two optional arguments
(`system/package/helpers/manager_db_driver_helper.php:39-43`):

1. **PDO connections are resolved through the subdriver.** A PDO connection
   reports `pdo` as its `dbdriver` and the real engine as its `subdriver`; the
   helper swaps the latter in before matching, at
   `system/package/helpers/manager_db_driver_helper.php:41-43`. So the value a
   project sets is `pdo/pgsql`, `pdo/mysql` or `pdo/sqlite`, and native
   connections set `postgre` or `mysqli`
   (`sample/docs/development/database.md:19-21`).
2. **MariaDB folding is on by default.** With `unifyMysql` at its default `true`,
   `mariadb` resolves to the MySQL case, because the two share virtually all SQL
   syntax (`system/package/helpers/manager_db_driver_helper.php:31-33`, `:45-52`).
   Pass `false` only when a difference between them matters
   (`:55-62`).

Executed against the repository's own helper, with the two folding modes side by
side:

```text
raw CI dbdriver   | unified  | not unified
'mysqli'          | mysqli   | mysqli
'mysql'           | mysqli   | mysqli
'mariadb'         | mysqli   | mariadb
'postgre'         | postgre  | postgre
'pgsql'           | postgre  | postgre
'sqlsrv'          | sqlsrv   | sqlsrv
'mssql'           | sqlsrv   | sqlsrv
'dblib'           | sqlsrv   | sqlsrv
'sqlite3'         | sqlite3  | sqlite3
'sqlite'          | sqlite3  | sqlite3
```

Two behaviours that table cannot show, and that a `DB_DRIVER` typo runs into:

- **`postgres` is not a recognised value.** Only `postgre` and `pgsql` are
  (`system/package/helpers/manager_db_driver_helper.php:48`). `postgres` falls
  into the catch-all `default` arm.
- **The catch-all is MySQL, not an error.** An unknown or empty driver string
  resolves to MySQL silently (`system/package/helpers/manager_db_driver_helper.php:51`
  and `:61`). A misspelled engine does not fail loudly; it connects as MySQL —
  or fails to connect while claiming to be MySQL.

### What the repository claims, and what the suite covers

The package description advertises more than the test pass verifies, and both
statements are in the repository:

- The feature list claims "MySQL/MariaDB, PostgreSQL, SQL Server, SQLite, or any
  database supported by CodeIgniter 3" (`README.md:16`), and that one migration
  runs on all four (`README.md:20`).
- The engine tiers the project actually works to
  (`AGENTS.md:121-131`): PostgreSQL, MariaDB and MySQL on PDO **must work** and are
  verified before a release, both on PDO and on their native drivers; **SQLite and
  SQL Server are "supported through those same enums, without a routine test
  pass"**, and a gap there is fixed when its fix can be derived without a live run
  and recorded as unverified on that engine (`AGENTS.md:129-131`).
- The routine pass is run by hand, per engine, with a Docker profile:
  `--profile postgres`, `--profile mariadb`, `--profile mysql`
  (`framework/docs/development/framework-workflow.md:222-230`). The matrix is one
  run per *engine*, not per driver — native drivers get their own pass at release
  (`framework/docs/development/framework-workflow.md:232-242`). There is no CI
  workflow in the repository that runs it: `.github/` carries `SECURITY.md` only.
- The compose stack ships those three engines and nothing else
  (`sample/docker/docker-compose.yml:387`, `sample/docker/docker-compose.yml:440`,
  `sample/docker/docker-compose.yml:506`), and the image installs
  `pdo_mysql` and `pdo_pgsql` only — no SQLite and no SQL Server subdriver
  (`sample/docker/Dockerfile:47`). SQL Server is excluded deliberately, because the
  only buildable subdriver cannot complete the framework's own migrations
  (`framework/docs/development/database.md:10-25`), and its compose profile was
  removed. SQLite reaches the code through `pdo/sqlite` where that extension is
  present (`sample/docs/development/database.md:245-253`) — it is not in the
  shipped image.
- The suite is written for more than one engine and says so: individual tests
  branch on the resolved driver, and three `tests/unit/migrations` cases explicitly
  skip an assertion on SQLite and SQL Server — two on both engines, the third on
  SQL Server alone
  (`sample/tests/unit/migrations/NullabilityDefaultTest.php:101`,
  `sample/tests/unit/migrations/ApiLogKeyColumnTest.php:19`,
  `sample/tests/unit/migrations/CaseInsensitiveColumnsTest.php:33`).

**Read the table above with that in mind.** SQL Server and SQLite resolve through
the same enum and the suite carries their branch, but they are simply not part of
the pass that runs before a release. If your project runs on either of them, you
are the routine pass.

## Authentication

The stack is Ion Auth 4.0.3 (`system/package/config/ion_auth.php:8`) backported to
CodeIgniter 3, with the upstream files kept as the `BE_` fork and all Manager
behaviour in thin `MGR_` subclasses, so upstream merges stay clean
(`system/skills/mgr-auth/SKILL.md:18-25`). Configuration is one file,
`system/package/config/ion_auth.php`, and most knobs are overridable from the
environment with an `AUTH_*` key.

Defaults in the table are what the code produces when the variable is unset —
verified by loading the config file itself, not by reading its comments. A row
whose switch reads `none` has no enable/disable key: the capability is
unconditional, and the row records the setting that governs it instead.

| Capability | Switch | Default | Source |
|---|---|---|---|
| Login / logout, session mode | config `identity` — the `user` column the login matches | `username` | `system/package/config/ion_auth.php:55`; `system/third_party/BE/Ion_auth.php:314` |
| Sessionless login, for API clients | none — `disable_session()` per request | sessions on | `system/models/MGR_Ion_auth_model.php:30`; `system/third_party/BE/Ion_auth.php:68` |
| Per-request API key | config `rest_enable_keys`, header `rest_key_name` | `true`, `X-API-KEY` | `system/package/config/rest.php:295`, `system/package/config/rest.php:347` |
| Track failed logins | `AUTH_TRACK_LOGIN_ATTEMPTS` | `true` | `system/package/config/ion_auth.php:67` |
| Lockout scope: identity + IP pair | `AUTH_TRACK_LOGIN_IP` | `true` | `system/package/config/ion_auth.php:68` |
| Failed attempts before lockout | `AUTH_MAX_LOGIN_ATTEMPTS` | `3` | `system/package/config/ion_auth.php:69` |
| Lockout window, seconds | `AUTH_LOCKOUT_TIME` | `600` (minimum 60) | `system/package/config/ion_auth.php:70` |
| Password-reset code lifetime, seconds | `AUTH_FORGOT_PASSWORD_EXPIRATION` | `1800` | `system/package/config/ion_auth.php:74` |
| Remember-me / auto-login | config `rememberUsers` — no env key | `false` | `system/package/config/ion_auth.php:62` |
| Remember-me cookie lifetime, seconds | config `userExpire` | `1` | `system/package/config/ion_auth.php:63` |
| Remember-me cookie name | config `rememberCookieName` | `remember_code` | `system/package/config/ion_auth.php:85` |
| Registration needs e-mail activation | `AUTH_EMAIL_ACTIVATION` | `false` | `system/package/config/ion_auth.php:60` |
| Registration needs manual activation | `AUTH_MANUAL_ACTIVATION` | `true` | `system/package/config/ion_auth.php:61` |
| Default group for a new user | config `defaultGroup` | `members` | `system/package/config/ion_auth.php:53` |
| Administrator group | config `adminGroup` | `admin` | `system/package/config/ion_auth.php:54` |
| Session recheck against the database, seconds | `AUTH_RECHECK_TIMER` | `0` (off) | `system/package/config/ion_auth.php:78` |
| Tenant scope | `AUTH_IDENTITY_EXTRA_COLUMNS` must include `client_id` | `first_name,last_name,image_url` | `system/package/config/ion_auth.php:57` |
| Password hash algorithm | `AUTH_HASH_METHOD` | `argon2id` | `system/package/config/ion_auth.php:153` |
| bcrypt cost | `AUTH_BCRYPT_COST` | `12` | `system/package/config/ion_auth.php:156` |
| Argon2 parameters | `AUTH_ARGON2_MEMORY_COST`, `AUTH_ARGON2_TIME_COST`, `AUTH_ARGON2_THREADS` | `65536` KiB, `2`, `1` | `system/package/config/ion_auth.php:159-163` |
| Separate connection group for the auth tables | `AUTH_DB_CONNECTION` | unset → the default group | `system/package/config/ion_auth.php:56` |

### Session and sessionless are one switch, read per call

Session availability is re-checked at call time, not frozen in a constructor
(`system/third_party/BE/Ion_auth.php:68-73`), and `disable_session()` can be
turned off again within the same request
(`system/models/MGR_Ion_auth_model.php:30`). The consequence is visible in the
return type of `login()`: with sessions it answers `true` and stores the session;
without them it answers the sanitised user object and establishes no session and no
cookie (`system/third_party/BE/Ion_auth_model.php:861`).

That is the shape of the shipped API login endpoint — sessionless login, then an
API key for the client: `disable_session()` and `login()` at
`sample/application/modules/auth/controllers/api/Login.php:39-40`, the key handed
out at `:136-145`.

### Lockout

Attempts are always keyed on the identity; `trackLoginIpAddress` *additionally*
requires the same IP, so it only narrows lockout — a shared office IP cannot lock
out a team (`system/package/config/ion_auth.php:68`). The check runs before the
credentials query, so a locked-out attempt costs no password hash
(`system/third_party/BE/Ion_auth_model.php:870-882`), and the lockout expires on
its own after `lockoutTime`; there is no cleanup call to make
(`system/package/config/ion_auth.php:70`). Implementation:
`is_max_login_attempts_exceeded()` and `increase_login_attempts()` at
`system/third_party/BE/Ion_auth_model.php:1045` and `:1152`.

### Password reset and password change

A reset is issued as a one-time code and redeemed by
`reset_password_with_code()` (`system/libraries/MGR_Ion_auth.php:96`), which
validates the code and then reads the identity from the code's own user row — never
from request input. Issuance: `system/third_party/BE/Ion_auth_model.php:700`; the
code's lifetime is `AUTH_FORGOT_PASSWORD_EXPIRATION`
(`system/package/config/ion_auth.php:74`).

A signed-in user changes their own password with `change_password()`, which
verifies the current password (`system/third_party/BE/Ion_auth_model.php:559`);
`update()` does not.

### Remember-me is off, and it is not an env key

`rememberUsers` is a plain `false` in the config file with no environment
override, and `userExpire` is `1` second — the comment in the file calls that
"semi-disabled" (`system/package/config/ion_auth.php:62-64`). Auto-login is only
attempted when the flag is on (`system/third_party/BE/Ion_auth_model.php:911`). To
enable it, copy the config into the project and edit the copy; setting an
environment variable will not do it.

### User groups carry a level

Four tables, renamed from Ion Auth's defaults to the framework's singular names:
`user`, `group`, `user_group`, `login_attempt`
(`system/package/config/ion_auth.php:32-35`). Migrations seed two groups, `admin`
at level `10` and `members` at level `1`
(`system/package/modules/manager/migrations/default/20240827221946_Manager_ion_auth.php:95-106`),
and the REST layer turns the highest level of the caller's groups into
`logged_in_level` (`system/core/MGR_Rest_Controller.php:100-106`). Group writes go
through `add_to_group()` / `add_to_group_by_name()`, never raw inserts
(`system/libraries/MGR_Ion_auth.php:30`, `:47`).

### Multi-tenant scope: `client_id`

Tenancy is opt-in and it is one column away: add `client_id` to
`AUTH_IDENTITY_EXTRA_COLUMNS` (`system/package/config/ion_auth.php:57`). On login
the model mirrors the user row into the session (`set_session()`,
`system/models/MGR_Ion_auth_model.php:56`), the library reads it back with
`get_client_id()` — `null` in sessionless mode
(`system/libraries/MGR_Ion_auth.php:67-75`) — and logout and the deactivation
recheck clear it (`system/models/MGR_Ion_auth_model.php:142`). It is not a
tenant isolation layer by itself: it is a session value the application scopes its
queries with.

### The first credential is a one-shot CLI, not a SQL insert

Migrations seed one admin user whose factory password is unusable. The only way to
claim it is `manager/tools/claim_admin`
(`system/package/modules/manager/controllers/Tools.php:44` for its registration,
`system/package/modules/manager/controllers/Tools.php:488` for the command), which
prints the identity and a generated password once and refuses once the row no
longer carries the exact factory hash
(`system/package/modules/manager/controllers/Tools.php:488-530`). It takes no
password argument on purpose, so nothing lands in shell history or a process list.
The seeded row is in
`system/package/modules/manager/migrations/default/20240827221946_Manager_ion_auth.php:113-133`.

### API keys

A key is a 40-character value in a `user_key` row
(`system/package/config/rest.php:334`, `:270`;
`system/package/modules/manager/migrations/default/20200131201522_Manager_user_key.php:14`),
generated from the system CSPRNG
(`system/models/MGR_Rest_key_model.php:94-103`). `get_user_key()` returns the
user's newest usable key or issues one at level `1`
(`system/models/MGR_Rest_key_model.php:67-87`), and every access is re-validated
against the key row and the user on each request: a suspended key (level 0), a
deactivated key, or an inactive user is treated as an unknown key
(`system/core/MGR_Rest_Controller.php:47-68`). The key travels in `X-API-KEY`
(`system/package/config/rest.php:347`) and never in a log line
(`system/core/MGR_Rest_Controller.php:127-130`).

Note what is *not* enabled: the REST layer's own basic/digest/session login ships
off (`rest_auth` at `system/package/config/rest.php:113`), so key-based
identification is the API path, not HTTP Basic.

### Tokens for the WebSocket channel

The real-time channel authenticates with a short-lived signed JWT: the link is
built per channel and carries the token
(`system/libraries/MGR_Websocket_lib.php:69-89`), signed with
`LIB_JWT_DEFAULT_SECRET` (algorithm `HS256`, expiry `600` seconds) from
`system/config/lib_jwt.php:8-10`.

### Not in this stack

Grepped for and absent from `system/`, `sample/` and `sample/tests/`, outside the
vendored REST controller: TOTP or any second factor, OAuth2/OIDC providers, SAML,
WebAuthn/passkeys, magic-link login and social sign-in. None of these are listed
above, because none of them are implemented.

**LDAP is the one method that is in the code but not usable as shipped.** The
vendored REST controller implements it
(`system/third_party/REST_Controller.php:1655`), selected through `rest_auth` and
`auth_source` (`system/package/config/rest.php:123` and
`system/package/config/rest.php:129`, which ship as `false` and `'ldap'`). Turning
it on needs three things this package does not provide by default: a configuration
group the controller loads by name and the package does not ship
(`system/third_party/REST_Controller.php:1664`), PHP's `ldap` extension, which the
image does not install (`sample/docker/Dockerfile:47`), and a `rest_auth` mode
other than the shipped `false` (`system/package/config/rest.php:113`). Manager's
own API path does not go through it: it identifies callers by API key.

## Requirements

**PHP 8.3 or newer.** The package requires `"php": "^8.3"` alongside its
CodeIgniter base package (`composer.json:21-22`), and 8.3 is the floor the code is
written for: 8.4- and 8.5-only features are explicitly out
(`AGENTS.md:119-120`). The shipped image builds on PHP 8.5
(`sample/docker/Dockerfile:20`); the constraint in `composer.json` is the contract,
the image is one implementation of it.

**Composer** for the initial install (`README.md:37-38`). After scaffolding,
Composer and the test tools run inside the Docker stack
(`system/docs/setup.md:16-19`), so no PHP extension has to exist on the host.

**PHP extensions.** `composer.json` declares no `ext-*` requirement — the require
block is PHP and one package (`composer.json:20-23`). What the supported runtime
actually installs is in the image: `mysqli`, `pgsql`, `pdo_mysql`, `pdo_pgsql`,
`pcntl`, `sockets`, `gd`, `exif`, `mbstring`, `zip`
(`sample/docker/Dockerfile:47`), `opcache` on PHP 8.5+
(`sample/docker/Dockerfile:48`), plus `redis` and `msgpack` installed through PIE
(`sample/docker/Dockerfile:58-59`). Two consequences worth stating plainly:

- There is **no `pdo_sqlite` and no SQL Server subdriver** in that list, which is
  the same fact the engine table above reports from the other side
  (`sample/docker/Dockerfile:47`).
- A host of your own needs at least the PDO subdriver for the engine you chose;
  everything else in that list is for the features that use it (images, zip,
  WebSockets, cache).

**A database you can reach**, and a schema in it. Create it with the framework's
own migration command, run through the project's Docker wrapper as the setup guide
documents it (`system/docs/setup.md:361-365`):

```bash
./docker_manage.sh -e local run --rm cli -c \
  "bash /var/www/html/bin/cli_run.sh manager/tools/migrate"
```

The command itself is the framework's CLI tool: `migrate` with an optional version
and module key, `migrate_database` for a single connection
(`system/package/modules/manager/controllers/Tools.php:35-36`, `:189`, `:208`).
Skipping it is not a broken install: the framework keeps REST request logs and
sessions in the database, and an unmigrated schema answers the first REST call with
a database error — the documented symptom is a bare `500` with an empty body
(`system/docs/setup.md:367-370`).

Then claim the seeded admin account, once
(`system/docs/setup.md:382-393`, `system/package/modules/manager/controllers/Tools.php:488`).

## How to check a row yourself

Each citation is a repo-relative `path:line` on `master`. To re-run the two things
that could drift silently — the driver mapping and the auth defaults — load the
repository's own files: the helper is a plain enum behind a `BASEPATH` guard, and
`ion_auth.php` resolves its values through `mgr_env*()` helpers, so both can be
executed against a stub environment layer without booting the framework. The
tables above were produced that way, not transcribed from the comments.
