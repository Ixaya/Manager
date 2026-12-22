---
title: "Use case: your own module, packaged and versioned"
description: "A feature that arrives as one directory: its own controllers, models, migrations and views, versioned per connection, and nothing added to the framework."
lang: en
nav_label: "Own module"
order: 3
group: use-cases
minutes: 7
---

# Use case: your own module, packaged and versioned

A feature area — billing, inventory, a customer portal — that travels as one directory: copy it in, migrate, and it
routes, renders and migrates itself without touching framework code.

## What you touch, in order

1. **The directory.** `application/modules/{name}/`, holding only the subdirectories the feature actually needs:
   `controllers/` (plus `controllers/api/`), `models/`, `views/`, `libraries/`, `helpers/`, `language/`, `config/`
   and `migrations/{connection}/`. [CLI and modules](/docs/guides/cli-and-modules).
2. **The migrations.** One file per concern under `migrations/{connection}/`, created with the scaffolding command so
   the version and the module-qualified class name are derived, not typed.
   [Schema changes and migrations](/docs/guides/migrations).
3. **The models.** Singular class names, one per table, with the connection named only when the table lives in
   another database group. [Models and database access](/docs/guides/models).
4. **The controllers.** Web pages under `controllers/`, endpoints under `controllers/api/`, commands under a CLI
   controller — three front doors into the same module, each with its own base class.
   [Pages, views and forms](/docs/guides/pages-and-forms) and [REST endpoints](/docs/guides/rest-endpoints).
5. **The shared code.** A library or a helper inside the module is loaded by `{module}/{name}`, so nothing has to be
   copied to `application/libraries/`. [Helpers and libraries](/docs/guides/helpers-and-libraries).
6. **The verification.** A probe module against a running instance, then `manager/tools/plan` to confirm the module's
   migrations are discovered as a target of their own.
   [Live probes](/docs/guides/probes) and [CLI and modules](/docs/guides/cli-and-modules).

## What you do not need

- **A manifest, a registry, or an installer.** A module today is a directory with a conventional layout: it is
  discovered by its migration directory and routed by its location. A declarative module manifest that a tool could
  read without executing code is a plan, not shipped behaviour — nothing in this case depends on it, and this page
  will not pretend otherwise.
- **A version number inside the module.** Migrations are versioned per module in the migration table, keyed by the
  timestamp in the file name. Shipping a module means shipping its migrations in order; there is no second version
  to keep in sync.
- **An edit to the framework.** A module that needs different behaviour from a package class subclasses it in its own
  `libraries/` or `models/`, the same seam a project uses.
- **A copy of the framework's tables.** A module may alter a package table from its own migration on a fresh
  install, because package migrations run first on each connection.
- **A separate repository to start.** One directory is the unit. Extracting it into a package later is a move, not a
  rewrite, and the package's own module arrives through the same mechanism: a directory registered in
  `modules_locations`, which is why it routes exactly like yours.

One thing to decide early rather than late: **the module's name is a namespace.** A project module that carries the
name of a package module wins the route, and two modules naming a class the same way collide. The
module-qualified naming rule for migrations — `{Module}_{table}` — exists for that reason.

## Next

Open [CLI and modules](/docs/guides/cli-and-modules) for the layout and the discovery rules, then
[Schema changes and migrations](/docs/guides/migrations) for the first file the module needs.
