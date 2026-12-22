---
title: "How Manager works"
description: "How the package attaches to a project, how a framework class becomes your subclass, how a request travels, and how modules own their data."
lang: en
nav_label: "How it works"
order: 2
---

# How Manager works

Four mechanisms carry most of the framework's behaviour. The full account, with file names, load order and
the reasoning behind each seam, is the wiring document in the repository:
[`framework/docs/architecture/framework-wiring.md`](https://github.com/Ixaya/Manager/blob/master/framework/docs/architecture/framework-wiring.md).

## 1. The package attaches; the project stays yours

The project's front controller, `public/index.php`, is copied once from the starter application and defines
two constants before boot: `MGRPATH`, the absolute path to the framework's `system/` directory, and
`APPMGRPATH`, the same location expressed relative to `APPPATH` because module and hook loading resolve
relative paths. Both are checked: a path that does not resolve stops the boot with a 503 instead of
failing later inside a controller, and the `controllers/` directory must exist for the same reason even if
it stays empty.

Two config entries finish the attachment. `$autoload['packages']` adds the framework's package path, so its
helpers, libraries, models and config autoload exactly like a project's own tree. `$config['modules_locations']`
adds the package's modules directory, which is why the framework's own `manager` module routes like any
module you write.

The consequence is the point: nothing of the framework is copied into the project. `composer update` moves
the framework and the project inherits the change. What you copied once is your application, and it is
yours to edit.

<!-- figure(diagrams/framework-in-vendor.svg | The framework is installed into `vendor/ixaya/manager/` and loaded from there at boot. `application/` is the only tree you edit, and `composer update` moves the framework without touching it.) -->

## 2. A framework class resolves to yours

A framework class reaches your code through one of two shapes, depending on whether it is a core class or a
library.

Core classes go straight to your subclass: `MGR_Model` is loaded as `MY_Model` from `application/core/`
through the `MY_` subclass prefix, and the `APP_*` classes (`APP_Rest_Controller`, `APP_Cli_Controller`,
`APP_Model_Dyn`) are found by the module autoloader in the same directory. Each file just extends the
framework base.

Package libraries add one link. `MGR_Upload_lib` is extended by an unprefixed alias, `Upload_lib`, which
autoloads by its bare name; a project that needs different behaviour subclasses that alias under the alias's
name to override it application-wide, or under a name of its own so only the code that loads that name sees
the change.

This is why overriding here means subclassing rather than forking: your class keeps inheriting framework
fixes. It is also why the repository rule is *never break the alias chain* — renaming a public method on a
framework class breaks every subclass sitting on top of it, and nothing in the resolution mechanism catches
that at build time.

## 3. The life of a request

The router resolves `/{module}/{controller}/{method}` automatically. A controller under `controllers/api/`
adds the `api` segment: `/{module}/api/{controller}/{method}`. From there the path is ordinary: the
controller loads models and libraries, and answers with a view or with JSON.

<!-- figure(diagrams/request-lifecycle.svg | The life of one request: the router resolves the URL to a controller in a module, the controller loads the model and renders the view, and the answer leaves as a page or as JSON.) -->

The same path serves the CLI. `bin/cli_run.sh` is a thin wrapper that runs the project's front controller
with the PHP binary, so a command boots the same modules, config and autoloading as a web request. A
CLI-only controller refuses HTTP in its constructor with a 403, which keeps the two entry points from
drifting into two applications.

Uncaught errors are handled at framework level: the response is a JSON body with the matching HTTP status
and CORS headers, so a client receives a contract, not a rendered error page.

## 4. Modules own their data

A module is a directory under a module location. It has the subdirectories it needs (`controllers/`,
`models/`, `views/`, `libraries/`, `helpers/`, `language/`, `config/`), and, when it owns tables,
`migrations/{connection}/`.

Migrations are versioned per module and per connection: each module advances on its own and records its
version in the `migrations_path` table. Discovery has a fixed order, and it is not alphabetical: the modules
that ship inside the package come first because they own tables a project extends, then the application's
own migrations, then every other module. The tooling shows the plan before anything is applied:
`manager/tools plan`, then `migrate`, then `version_list`.

> **How far engine support goes.** PostgreSQL, MariaDB and MySQL on `pdo/*` must work: a small change is
> checked on PostgreSQL, and all three are checked before a release. SQLite and SQL Server are supported
> through the same field and function enums, without a routine test pass; a gap that can be fixed without a
> live run is fixed, and recorded as unverified on that engine.

## Where to go next

The wiring document is the reference for everything above and quotes the files it describes. If you want
the shortest route to a running project, take [Start](/start); if you want to see a module built end to
end, the [tutorials](/tutorials) build one step by step.
