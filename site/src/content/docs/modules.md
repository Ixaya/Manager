---
title: Module catalogue
description: The four modules that ship today, where each one lives, and the only two origins a module can come from — read from master at f43b360.
lang: en
nav_label: Module catalogue
group: reference
order: 2
---

# Module catalogue

Four modules ship today: one inside the package and three in the scaffold. Every
row below was read from the repository at `master` (`f43b360`), and a module that
is not in a directory there is not on this page.

## Where the first-party modules are written

The modules that are published separately are written in one repository,
[Ixaya/manager-modules](https://github.com/Ixaya/manager-modules): one directory
per module under `packages/<name>/`, and the directory name is the module name.
`Ixaya/manager-module-<name>` is not where you write — it is a **generated
mirror**, rebuilt by the split from `packages/<name>/` on every push to `main`.
Read it, never write it.

[`packages/demo`](https://github.com/Ixaya/manager-modules/tree/main/packages/demo)
is the shortest honest reference for the contract: one route, one migration with
its reverse, one permission and two language files.
[Adding a module, releasing it and what the split
produces](/docs/modules/monorepo) is the procedure, with the commands.

## What a module is

A module is a directory that holds the subdirectories it needs — `controllers/`,
with a nested `controllers/api/` for endpoints that answer JSON; `models/`,
`views/`, `libraries/`, `helpers/`, `language/`, `config/`; and
`migrations/{connection}/` when it owns tables. Nothing else is required: no
registration file, no entry in the project's route file.

Routing is by path: `/{module}/{controller}/{method}`, and a controller under
`controllers/api/` answers at `/{module}/api/{controller}/{method}`. The first
segment is the module. One module reaches another's classes by prefixing that
name — `$this->load->model('admin/user')` is the `User` model inside `admin`.

## The two origins of a module

A module reaches a project in one of exactly two ways.

| Origin | Where it lives | What names the module |
|---|---|---|
| Own module of the project | `application/modules/<name>/` | the directory name |
| Acquired module | wherever Composer installed the package | the `name` field of its `module.json` |

**Own modules** are versioned by the project's own repository: the project writes
them, and the scaffold carries three of them.

**Acquired modules** are ordinary Composer packages. Their type is
`ixaya-manager-module`, and no installer plugin takes part, so nothing rewrites the
install path: Composer leaves the package where it put it. That directory is not
declared anywhere — it is resolved from Composer's own installed-package
metadata, `Composer\InstalledVersions::getInstalledPackagesByType('ixaya-manager-module')`
for which packages are modules and `getInstallPath()` for where each one is.
Hardcoding `vendor/` is not allowed, because a path repository, a mirror or a
Composer plugin is free to move it.

The directory name cannot be the identity there: `vendor/ixaya/manager-module-demo/`
is the module `demo`. That is why an acquired module is named by its manifest
while a module in place is named by its directory. An acquired module is
installed if and only if it is in the project's `composer.lock`.

A project module shadows an acquired one of the same name.

The framework's repository hosts one module of its own, `manager`, at
`system/package/modules/manager/`, and it reaches a project inside the
`ixaya/manager` package, under `vendor/ixaya/manager/`. No module is ever written
into the framework's tree.

<!-- verify: the Composer-metadata resolution is the owner's decision of
2026-12-14. It is measured with a real composer require of a package of this
type on a local install (v0.1.2, installed under vendor/ixaya/), not on a
published module: Packagist returns no package of the type yet, and the
framework's loader does not resolve a vendor directory today, so the paragraph
states the rule a module is resolved by, not a route that already answers. -->

## The four modules that ship today

| Module | Where it lives | What it does | Pieces |
|---|---|---|---|
| [manager](https://github.com/Ixaya/Manager/tree/master/system/package/modules/manager) | `system/package/modules/` | the framework's own module: the command line for migrations and maintenance, health checks, WebSocket server | `controllers/Tools.php`, `controllers/Health_checks.php`, `controllers/api/Health_checks.php`, `controllers/Websockets.php`, `migrations/default/` |
| [admin](https://github.com/Ixaya/Manager/tree/master/sample/application/modules/admin) | `sample/application/modules/` | the scaffold's administration API: dashboard, login attempts, system users | `api/Dashboard.php`, `api/Login_attempts.php`, `api/Sysusers.php`, `models/` |
| [auth](https://github.com/Ixaya/Manager/tree/master/sample/application/modules/auth) | `sample/application/modules/` | login, profile and the authentication mailer | `api/Login.php`, `api/Profile.php`, `libraries/`, `models/` |
| [cron](https://github.com/Ixaya/Manager/tree/master/sample/application/modules/cron) | `sample/application/modules/` | the worked example of a scheduled task | `controllers/Crons_example.php` |

Three of the four live in `sample/`, which a project copies once; `manager` ships
inside the package and reaches a project through `composer require`.

What each one is, beyond the filenames. `Tools.php` is a command-line controller
and refuses to run anywhere else: `plan` and `migrate` for the migrations,
`version_list` and `version_set`, `migration_file` and `model_file` to scaffold a
new file, `cli_exec`, `claim_admin`, `env_check`, `log_check` and `log_prune`,
`generate_enc_key`. The two `Health_checks` controllers answer a liveness
question, one on a page and one over the API; `Websockets.php` is a command-line
controller that starts the socket server (`serve`) and issues links
(`generate_link`), not an HTTP route; and `migrations/default/` holds the twenty
migrations that create the package's own tables.

The two scaffold modules that are not an example are gated by group level: all
three `admin` endpoints require `LEVEL_ADMIN`, `Profile` requires `LEVEL_MEMBER`,
and `Login` is the one that answers without a credential. `Crons_example` loads a
model named `example` that does not ship, on purpose: the example stops with
*Unable to locate the model* until the project writes it.

## Published modules

Every module in this section is published as its own package, with its own
version and release, and each one is installable today:

```
composer require ixaya/manager-module-demo
composer require ixaya/manager-module-wiki
composer require ixaya/manager-module-rbac
composer require ixaya/manager-module-passkeys
```

| Package | Version | Repository | What it does |
|---|---|---|---|
| `ixaya/manager-module-demo` | `0.1.5` | [Ixaya/manager-module-demo](https://github.com/Ixaya/manager-module-demo) | the worked example of the contract: one route, one migration with its reverse, one permission, ES/EN, clean removal |
| `ixaya/manager-module-wiki` | `0.4.0` | [Ixaya/manager-module-wiki](https://github.com/Ixaya/manager-module-wiki) | a wiki: hierarchical Markdown pages, append-only revisions with rollback and diff, full-text search on the database engine, `[[wikilinks]]` with backlinks, per-page attachments |
| `ixaya/manager-module-rbac` | `0.2.1` | [Ixaya/manager-module-rbac](https://github.com/Ixaya/manager-module-rbac) | permissions layered over the existing user, group and user_group tables: role grants and per-user allow/deny exceptions |
| `ixaya/manager-module-passkeys` | `0.1.3` | [Ixaya/manager-module-passkeys](https://github.com/Ixaya/manager-module-passkeys) | register a passkey once, then sign in with it — with or without a username — as a second factor or as the primary login |

They all declare `"type": "ixaya-manager-module"`, and that type is the query
the registry uses: `packagist.org/packages/list.json?type=ixaya-manager-module`
returns every published module — the table above is the answer today. The type
is a package-manager namespace, not a name we chose for looks — it is what makes
a package discoverable as a Manager module without colliding with the fifteen
unrelated packages already published under `codeigniter-module`.

## What does not exist

- **A module directory in the framework's repository.** Besides `manager` in the
  package there is none, and none is planned: a first-party module is a Composer
  package as well (`Ixaya/manager-module-<name>`), with its own version and its
  own release.
- **A catalogue of third-party modules.** The registry is Packagist filtered by
  `type=ixaya-manager-module`, and today it returns every package published under
  that type, and no others. This page lists what the package and the scaffold
  carry, plus what is published separately.
- **A search box of its own.** Use the site search (<kbd>/</kbd>) to find a module
  by name, a route, or a table prefix: it indexes this page along with the rest of
  the documentation.

## Where to go next

- [Your first module](/tutorials/02-first-module) — building one end to end:
  layout, controller, view, and the same module called from the command line.
- [Module contract v1](/modules/contract) — the manifest a module declares and
  the rules a package is held to.
- [How it works](/how-it-works) — how the package attaches to a project and how
  a request resolves to a module.
