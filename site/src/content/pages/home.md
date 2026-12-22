---
title: "PHP 8.3 HMVC framework with API engines and agent skills built in."
description: "HMVC for PHP 8.3: server-rendered pages, REST controllers with an error contract, and 11 agent skills shipped in the package."
lang: en
nav_label: "Overview"
order: 1
---

# PHP 8.3 HMVC framework with API engines and agent skills built in.

Manager is three things in one package: pages a module renders on the server, REST controllers that
answer with a documented error contract, and eleven agent skills that ship with the code.

It is a Composer package. A project requires it, scaffolds once from the starter application it ships,
and upgrades with `composer update`. Framework code is never copied into the project.

PHP 8.3 or newer · HMVC modules · REST controllers · 11 agent skills · Composer · MIT licensed

[Start](/start) · [How it works](/how-it-works)

## What you get

### Modules that render on the server

A module is a directory with its own controllers, models, views, libraries, config and migrations.
The router resolves `/{module}/{controller}/{method}` with no route table to maintain, and the same
controller answers a page and a CLI command, so a view and a scheduled job share one code path.

The loader is where a page is assembled: `system/core/MGR/Loader.php` extends the HMVC loader, adds
the package as a fallback path behind the application's own files, and lets a module's `views/` render
it. The typed base model and the per-module migration builder are what those models and tables are
built from. [How it works](/how-it-works) follows one request from the front controller to that view,
then covers both.

### REST controllers with an error contract

Controllers under `controllers/api/` extend `MGR_Rest_Controller`. They answer content-negotiated
JSON, identify the caller with an API key that carries groups and levels, and send every uncaught
error down one failure path: a JSON body with the matching HTTP status and CORS headers. In
production that body is the same generic message for every 5xx, with no class name, file or line in
it, and a failed query is not reported as a success.

The code is `system/core/MGR_Rest_Controller.php`; the contract it implements, with the decisions
behind it, is `framework/docs/design/05-rest-error-contract/`. The [support matrix](/docs/support)
lists what the authentication and REST layers implement, row by row, with the file each row comes
from.

### Eleven agent skills in the package

The package carries eleven `SKILL.md` files under `system/skills/`, one per area: code style, models,
REST controllers, authentication, web controllers and views, migrations, helpers and libraries, cache
and websockets, CLI and modules, Docker operations, and live probes. Each one states the conventions
that area follows and the files they live in.

They travel with the code. The same `composer require` that installs the framework installs the
skills, so an agent working in your project reads the conventions of the version you pinned instead
of guessing at them. [Start](/start) is that install; the documentation tree publishes the same files
once a release is tagged.

## Four lines to install

```bash
composer require ixaya/manager
cp -r vendor/ixaya/manager/sample/. .
cp .env.sample .env.local
./docker_manage.sh -e local build && ./docker_manage.sh -e local --profile postgres up -d
```

The first three lines install the package, copy the starter application once, and place the base
environment file. The fourth builds the containers and starts the stack: it expects the instance env files
and secrets that [Start](/start) creates in step 3, and it does not create your schema; migrations are the
step after.

> **How far engine support goes.** PostgreSQL, MariaDB and MySQL on `pdo/*` must work: a small change is
> checked on PostgreSQL, and all three are checked before a release. SQLite and SQL Server are supported
> through the same field and function enums, without a routine test pass; a gap that can be fixed without a
> live run is fixed, and recorded as unverified on that engine.

## Modules you can install today

The framework is not the only thing on the shelf. Every module below is published
as its own package, with its own version and license, and each one installs with
one command:

| Module | Version | What you get |
|---|---|---|
| **Demo** — `ixaya/manager-module-demo` | 0.1.5 | the worked example of the contract: a route, a migration with its reverse, a permission, ES/EN strings, and a removal that leaves nothing behind |
| **Wiki** — `ixaya/manager-module-wiki` | 0.4.0 | hierarchical Markdown pages, append-only revisions with rollback and diff, full-text search on your own database engine, `[[wikilinks]]` with backlinks, per-page attachments |
| **RBAC** — `ixaya/manager-module-rbac` | 0.2.1 | permissions layered over the existing user, group and user_group tables: role grants and per-user allow/deny exceptions |
| **Passkeys** — `ixaya/manager-module-passkeys` | 0.1.3 | register a passkey once, then sign in with it — with or without a username — as a second factor or as the primary login |

```bash
composer require ixaya/manager-module-wiki
bash bin/cli_run.sh manager/tools modules enable wiki
```

A module is present only if it is in your `composer.lock`: nothing is injected
into your project behind your back, and nothing lands on disk that you did not
declare. The [catalogue](/modules) has the full list and the
[contract](/modules/contract) is what a module has to satisfy to get there.

## Maintained by Ixaya

Manager is maintained by Ixaya. The source is at [github.com/Ixaya/Manager](https://github.com/Ixaya/Manager),
releases are tagged, the package is MIT licensed, and the technical documentation ships inside the package
under `system/docs/`, so the pages you read there describe the version you installed.
