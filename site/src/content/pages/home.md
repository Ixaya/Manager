---
title: "Manager — an HMVC framework for PHP backends"
description: "An HMVC framework for PHP 8.3 or newer: self-contained modules, a typed base model, REST endpoints with API keys, and one migration for several engines."
lang: en
nav_label: "Overview"
order: 1
---

# An HMVC framework for PHP backends

Manager is a PHP framework for building backends and complete sites. You organise the application in
HMVC modules, model your data with a typed base model, expose REST endpoints behind API keys, and write
each migration once for the database engines you support.

It is a Composer package. A project requires it, scaffolds once from the starter application it ships,
and upgrades with `composer update`. Framework code is never copied into the project.

PHP 8.3 or newer · HMVC modules · Composer · MIT licensed

[Start](/start) · [How it works](/how-it-works)

## What you get

### Modules that own their code

A module is a directory with its own controllers, models, views, libraries, config and migrations. Routes
follow the path, `/{module}/{controller}/{method}`, and the same controller answers from the web and
from the CLI, so a scheduled job and a page share one code path.

### A typed base model

The base model carries soft deletes, audit history, tenant scoping and a dynamic query builder. Your model
extends it, so those capabilities arrive with the class, not with a copy-paste you have to keep in
sync.

### REST endpoints with API keys

REST controllers answer with content-negotiated JSON. API keys carry groups and levels, and an uncaught
error still leaves the framework as a JSON body with the matching HTTP status and CORS headers, not as an
HTML stack trace in a client's log.

### One migration, several engines

A migration is written against the framework's field and function enums, and the builder emits the SQL for
the engine you are connected to. Versioning is per module and per connection, so two modules can own their
own tables and advance independently.

> **How far engine support goes.** PostgreSQL, MariaDB and MySQL on `pdo/*` must work: a small change is
> checked on PostgreSQL, and all three are checked before a release. SQLite and SQL Server are supported
> through the same enums, without a routine test pass; a gap that can be fixed without a live run is fixed,
> and recorded as unverified on that engine.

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

## Maintained by Ixaya

Manager is maintained by Ixaya. The source is at [github.com/Ixaya/Manager](https://github.com/Ixaya/Manager),
releases are tagged, the package is MIT licensed, and the technical documentation ships inside the package
under `system/docs/`, so the pages you read there describe the version you installed.
