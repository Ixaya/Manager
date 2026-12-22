# Manager — by [Ixaya](https://www.ixaya.com)

HMVC CodeIgniter 3 based Framework for creating backends

## About this package

**Ixaya Manager** extends CodeIgniter 3 with HMVC module loading, a typed base model, a REST framework with API-key auth, and a cross-engine migration builder.

The framework is **always consumed as a Composer dependency**: your project bootstraps once from the included scaffold, and from then on the framework lives in `vendor/ixaya/manager` and upgrades with `composer update`. Framework code is never copied into or edited inside a project — see `docs/development/upgrading.md` in your project to learn how to update your project's files after an upgrade.

### Features

- CodeIgniter base upgradeable through Composer
- HMVC, organize your code into self-contained modules, each with its own controllers, models and views
- Modern, typed PHP (8.3+) codebase — enums, `match`, named parameters, readonly value objects
- Support for MySQL/MariaDB, PostgreSQL and SQL Server
- Different Database connection/technology per Model. (you can have a model that loads a Database from Postgres and another Model that loads a Database from MySQL)
- Typed base model (`MY_Model`) with soft deletes, audit history, tenant scoping, and a dynamic query builder
- REST framework with API-key auth, group/level permissions, and content-negotiated JSON errors
- Cross-engine migration builder — one migration runs on MySQL/MariaDB, PostgreSQL and SQL Server
- Per-module migration versioning with plan/dry-run tooling
- Redis-augmented cache (lists, sets, hashes, pub/sub) and a WebSocket server for real-time notifications
- Login protected Admin module
- Examples to create a REST API
- Agent skills included (`system/skills/`) so coding agents follow the framework conventions
- Framework-level exception handling: uncaught errors return proper JSON responses with the right HTTP status and CORS headers
- Application code kept outside the public web root

---

## How to Install

This is the quick version. If you want a more in depth guide follow `system/docs/setup.md` instead, which covers this setup in full.

**Requirements:** Docker is mandatory to run the stack; PHP 8.3+ and Composer
are needed only to install the package.

### 1. Install via Composer

```bash
composer require ixaya/manager
```

### 2. Scaffold your project (one time)

Copy the sample application structure from the package into your project root. This is a one-time bootstrap — it copies your application's starting structure (controllers, models, views, config, and entry points), not the framework itself:

```bash
cp -r vendor/ixaya/manager/sample/. .
```

This gives you a complete working structure — controllers, models, views, config, and entry points — ready to customize. The sample ships `composer.json.sample`, a template, so this never overwrites your own `composer.json`; integrate its `require-dev` block into yours, then run `composer update` (not `install`).

### 3. Configure environment

```bash
cp .env.sample .env
cp .env.sample.priv .env.priv
```

Open both files and fill in the required fields:

- `.env` — general settings: app name, base URL, environment, database credentials, cache, mail.
- `.env.priv` — sensitive secrets: API keys, tokens, private credentials. **Never commit this file.**

This pair is what a bare-host run reads. The Docker path does not read it: the
stack takes its configuration from per-instance files (`.env.local`,
`docker/env/local.*`), created as described in the scaffolded
`docs/development/docker.md`.

### 4. Run it

Docker is the supported way to run the stack: build it, start it with a
database profile, and migrate — the [Docker Setup](#docker-setup) section
below is the entry point, and `curl -sSi http://localhost:8080/` then answers
`200` with `{"status":1,"message":"API running"}`.

The scaffold also ships `bin/server.sh`, which boots the framework on a bare
host with PHP's built-in server and its router. Use it for a smoke check:
until migrations have run against a reachable database there is no schema, so
the framework answers a JSON error rather than a page.

```bash
bash bin/server.sh                 # php -S 127.0.0.1:8000 -t public/ -f bin/router.php
bash bin/server.sh 127.0.0.1:9000  # a different address/port
```

### Suggested packages

Depending on the features you need, install one or more of the following:

**Optional — core extensions:**

```bash
composer require aws/aws-sdk-php           # AWS S3, Textract, Bedrock integration
composer require phpoffice/phpspreadsheet  # Excel export/import
```

**Optional — WebSocket server:**

```bash
composer require amphp/websocket-server  # Built-in WebSocket server
composer require amphp/redis             # Redis-backed WebSocket scaling
composer require amphp/log               # Structured logging for async services
composer require adhocore/jwt            # WebSocket authentication
```

---

## Agent skills

The package ships its coding conventions as agent skills (open `SKILL.md` format, usable by any coding agent) in `system/skills/`. They cover the whole development surface — code style, database models, REST endpoints and auth, web controllers and theming, migrations, CLI and background jobs, helpers and libraries, caching and WebSockets, and live runtime testing — and each skill describes when to use it. The scaffold's `AGENTS.md` carries the per-skill routing table for agents working in your project.

Link them into your project (run from the project root; re-run after major framework updates):

```bash
for skill in vendor/ixaya/manager/system/skills/*/; do
  name=$(basename "$skill")
  rm -rf ".claude/skills/$name"
  ln -s "../../vendor/ixaya/manager/system/skills/$name" ".claude/skills/$name"
done
```

Project-wide agent instructions belong in your project's `AGENTS.md` (the cross-tool standard); tools that read `CLAUDE.md` can use a one-line `@AGENTS.md` import.

---

## PHP Validations

### PHP Static Code Analysis

Run using PHPStan:

**First time, install PHPStan:**

```bash
composer require --dev phpstan/phpstan
```

**Standard analysis:**

```bash
./vendor/bin/phpstan analyse
```

**With increased memory limit:**

```bash
./vendor/bin/phpstan analyse --memory-limit=512M
```

> **Tip:** Use the memory limit option if you encounter out-of-memory errors during analysis.

### PHP Unit Testing

Run using PHPUnit. For DB-backed suites, copy `.env.sample.testing.priv` to `.env.testing.priv` and fill in a DB profile first — review your project's documentation for the full setup.

**First time, install PHPUnit:**

```bash
composer require --dev phpunit/phpunit
```

**Run all tests:**

```bash
./vendor/bin/phpunit
```

**Run one testsuite (as named in phpunit.xml):**

```bash
./vendor/bin/phpunit --testsuite Auth
```

**Run a specific test file** (absolute path — the framework's CLI boot changes the working directory, so relative file arguments don't resolve):

```bash
./vendor/bin/phpunit "$PWD/tests/unit/auth/LoginTest.php"
```

**Run tests matching a class or method name:**

```bash
./vendor/bin/phpunit --filter LoginTest
./vendor/bin/phpunit --filter test_login_fails
```

> **Tip:** Use `--testdox` flag for readable test output, or `--stop-on-failure` to halt execution on the first failed test.
> **Note:** Run it through the docker `tools` service — see `docs/development/docker.md`. This is the supported path regardless of what's installed on the host.

### PHP Code Formatting

Fix using PHP CS Fixer

**First time, install PHP CS Fixer:**

```bash
composer require --dev php-cs-fixer/shim
```

**Fix code formatting:**

```bash
./vendor/bin/php-cs-fixer fix
```

**Dry run (preview changes without applying):**

```bash
./vendor/bin/php-cs-fixer fix --dry-run
```

**Dry run with diff (preview exact changes):**

```bash
./vendor/bin/php-cs-fixer fix --dry-run --diff
```

---

## Docker Setup

The scaffold ships a complete Docker stack under `docker/`: PHP-FPM + Nginx for the website, plus Valkey (cache/sessions), and optional WebSocket, cron, and database (MySQL/MariaDB/PostgreSQL) containers behind profiles.

All operations go through the wrapper script — never `docker compose` directly, since it wires the per-instance env files and secrets the compose file needs:

```bash
# Build the images
./docker_manage.sh -e <instance> build

# Development: full stack with a local database
./docker_manage.sh -e <instance> --profile <mysql|mariadb|postgres> up -d

# Server / deployment: WebSocket + cron enabled, database is external/managed
./docker_manage.sh -e <instance> --profile ws --profile cron up -d

# Useful commands
./docker_manage.sh -e <instance> logs -f php
./docker_manage.sh -e <instance> exec php bash /var/www/html/bin/cli_run.sh manager/health_checks
```

`<instance>` selects the env files, secrets, and published ports, so multiple instances can run side by side. First-time setup (creating your instance's env files, secrets, and picking a database engine) is documented in the scaffold's `docs/development/docker.md`.

---

## MsgPack Support

This package can use MsgPack for faster cache and payload serialization. While the native PHP MsgPack extension (installed via `pecl` or system packages) offers the best performance, not all servers have it available.

### Install the PHP MsgPack Fallback Library

Add the pure PHP implementation to your project, along the composer patcher:

```bash
composer require rybakit/msgpack
composer require cweagans/composer-patches
```

### Apply the PHP 8.1+ Compatibility Patch

Add the following configuration to your root `composer.json`:

```json
{
  ...
    "extra": {
        "patches": {
            "rybakit/msgpack": {
                "Fix PHP 8.1 chr() deprecation": "vendor/ixaya/manager/patches/msgpack-php81-fix.patch"
            }
        }
    }
  ...
}
```

### Apply the Changes

Run the following command to install dependencies and apply patches:

```bash
composer install
```

---

## Application Structure

### Project Setup

Create a root folder named `app` and upload the project inside it — on a server that is where the project lives, in place of `public_html` or similar. The framework follows an HMVC (Hierarchical Model-View-Controller) architecture based on CodeIgniter.

### Root Directory

```
app/
├── composer.json
├── application/
├── public/
├── private/
├── bin/
└── patches/
```

### Public Directory

The `public/` folder contains all publicly accessible files served by the web server.

```
public/
├── index.php                    # Application entry point (all HTTP + CLI requests)
├── media/                       # User-uploaded files
└── assets/                      # Static assets organized by module
    └── {module}/
        ├── js/                  # JavaScript files
        ├── css/                 # Stylesheets
        ├── images/              # Images
        └── videos/              # Video files
```

### Application Directory

The `application/` folder contains the core application code and global resources.

```
application/
├── cache/                       # Application cache
├── config/                      # Application configuration files
├── controllers/                 # Global controllers
├── core/                        # MY_/APP_ base classes (thin aliases of the framework's MGR_ classes)
├── database/
│   ├── migrations/{connection}/ # App-level migrations (legacy history — new migrations live in their module)
│   └── seeds/                   # Database seeds
├── helpers/                     # Global helper functions
├── hooks/                       # Global hooks
├── language/                    # Global language files
├── libraries/                   # Global libraries
├── models/                      # Global models
├── modules/                     # HMVC modules (see below)
├── third_party/                 # Third-party libraries
└── views/                       # Global views
```

### Modules (HMVC Structure)

The framework uses HMVC architecture, allowing you to organize code into self-contained modules. Each module can have its own MVC structure and resources.

```
application/modules/
└── {module}/
    ├── controllers/             # Module-specific controllers + controllers/api/ for REST endpoints
    ├── models/                  # Module-specific models
    ├── migrations/{connection}/ # Module-specific migrations, versioned independently per module
    ├── views/                   # Module-specific views
    ├── libraries/               # Module-specific libraries
    ├── helpers/                 # Module-specific helpers
    ├── language/                # Module-specific language files
    └── config/                  # Module-specific configuration
```

**Benefits of HMVC:**

- **Modularity**: Each module is self-contained and reusable
- **Organization**: Better code organization for large applications
- **Separation**: Modules can be developed and tested independently
- **Scalability**: Easy to add, remove, or replace modules

**Example Module Structure:**

```
application/modules/blog/
├── controllers/
│   ├── Blog.php                 # extends MY_Controller
│   └── api/
│       └── Posts.php            # extends APP_Rest_Controller
├── models/
│   └── Blog_post.php            # extends MY_Model
├── libraries/
│   └── Blog_lib.php
├── migrations/default/
│   └── 20260707120000_Blog_post.php  # extends MGR_Migration_builder
└── views/
    ├── index.php
    └── detail.php
```

### Additional Directories

- **`bin/`** - Command-line scripts and utilities
- **`private/`** - Private files not accessible via web
- **`patches/`** - Compatibility patches for dependencies
