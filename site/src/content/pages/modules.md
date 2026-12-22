---
title: "Modules"
description: "What a module is in Manager, how a module package is installed and enabled, what the module contract guarantees, and which modules ship in the package today."
lang: en
nav_label: "Modules"
order: 5
---

# Modules

A module is the unit of code organisation in Manager. It is also the unit that can be published and
installed separately, provided it follows the module contract.

## What a module is

A module is a directory under a module location: `application/modules/{name}/` in your project, or the
package's own modules directory. It holds the directories it needs and nothing more: `controllers/`, with a
nested `controllers/api/` for endpoints that answer JSON; `models/`, `views/`, `libraries/`, `helpers/`,
`language/`, `config/`; and `migrations/{connection}/` when it owns tables.

<!-- figure(diagrams/module-anatomy.svg | A module takes the directories it needs. `module.json` is what contract v1 adds when it is packaged: first-party modules ship with Manager, third-party ones are installed with Composer and enabled in the project's module config.) -->

Routing comes from the path: `/{module}/{controller}/{method}`, and the `api` segment is inserted for
controllers under `controllers/api/`. One module loads another's classes by prefixing the module name:
`$this->load->model('admin/user')`, `$this->load->library('reports/report_lib')`. A module never needs a
global registry to find its neighbours.

## Install a module package

A module package is installed like any Composer package, and then enabled in one place:

```bash
composer require example/hello-module      # placeholder name: use the package you install
```

```php
// application/config/modules.php
$config['modules'] = [
    'hello' => ['enabled' => true],
];
```

Installing is not enabling. A module whose directory is present but which is not listed here does not route
and does not migrate; the registry is off by default, so an installed package cannot start serving paths on
its own.

## The contract

The contract is what a module may depend on and what it may touch: a manifest read without executing code,
declared versions for both the module and the framework line it needs, declared table prefixes, and a
stable surface that a package can use without being broken by a minor release.

[Read the module contract v1](/modules/contract)

## Design tokens

The values both front ends read, published as a package with no dependencies: one JSON file generates the
CSS custom properties and the TypeScript, so a colour changes once instead of twice.

| Package | Version | License | Install |
|---|---|---|---|
| `@ixaya/manager-design-tokens` | 0.1.0 | MIT | `npm install github:Ixaya/manager-design-tokens` |

*the visual contract shared by the Vue and the React UI* — the tables of this contract, and the contrast
pairs measured in both themes: [Design tokens](/docs/design-tokens).

## Templates

The front end is installed and swapped the same way, as an npm package rather than a Composer one.
A template declares the slots it offers, a module declares the slots it fills, and
`validate-template` stops a template's build when one of the seven required slots is missing — so a
module written for the default template does not go dark in the second one.

| Package | Version | License | Install |
|---|---|---|---|
| `@ixaya/manager-template-contract` | 0.1.0 | MIT | `npm install --save-dev @ixaya/manager-template-contract` |
| `@ixaya/manager-template-admin` | 0.1.0 | MIT | `npm install @ixaya/manager-template-admin` |
| `@ixaya/manager-template-site` | 0.1.0 | MIT | `npm install @ixaya/manager-template-site` |
| `@ixaya/manager-template-portal` | 0.1.0 | MIT | `npm install @ixaya/manager-template-portal` |

The catalogue of slots, how a template declares them and how to write a new one:
[Templates and the slot contract](/docs/templates). The default backoffice — what it asks the registry,
what it owes a module bundle, and what its build refuses:
[the default backoffice template](/docs/admin-template), running at
[/templates/admin/](/templates/admin/). The two surfaces that are not the backoffice, why
they are separate packages and what each build refuses:
[the public site and the customer area](/docs/templates-site-portal).

## Component set

The component set those screens are drawn with, published as an npm package like the template
contract. It exists in Vue 3 and in React 19: the same component names, the same props and the same
stylesheet, generated from the same tokens.

| Component set | Version | License | Install |
|---|---|---|---|
| `@ixaya/manager-ui-vue` | 0.1.0 | MIT | `npm install @ixaya/manager-ui-vue @ixaya/manager-design-tokens` |
| `@ixaya/manager-ui-react` | 0.1.0 | MIT | `npm install @ixaya/manager-ui-react @ixaya/manager-design-tokens` |

- Source: `Ixaya/manager-ui-vue` and `Ixaya/manager-ui-react`
- Tokens, shared by both: `@ixaya/manager-design-tokens` 0.1.0 (MIT)
- Vue documentation: <https://manager-ui-vue.pages.dev/#/docs> · React documentation: [/manager-ui-react/](/manager-ui-react/)
- Vue gallery: <https://manager-ui-vue.pages.dev> · React gallery: <https://manager-ui-react.pages.dev>
- Example screen: <https://manager-ui-vue.pages.dev/#/manager/module-screen> · <https://manager-ui-react.pages.dev/#/manager>
- Parity, measured: <https://manager-ui-react.pages.dev/#/compare>

## Catalogue

Every published module is installable today. Each row is read from the package
on Packagist, so the version and the license are the ones its manifest declares.

| Module | Version | License | What it does |
|---|---|---|---|
| `ixaya/manager` | see [the release](/docs) | MIT | the framework itself: command line, migration runner, health checks, WebSocket service |
| `ixaya/manager-module-demo` | **0.1.5** | MIT | the worked example of the contract: one route, one migration with its reverse, one permission, ES/EN strings, clean removal |
| `ixaya/manager-module-wiki` | **0.4.0** | MIT | a wiki: hierarchical Markdown pages, append-only revisions with rollback and diff, full-text search on the database engine, `[[wikilinks]]` with backlinks, per-page attachments |
| `ixaya/manager-module-rbac` | **0.2.1** | MIT | permissions layered over the existing user, group and user_group tables: role grants and per-user allow/deny exceptions |
| `ixaya/manager-module-passkeys` | **0.1.3** | MIT | register a passkey once, then sign in with it — with or without a username — as a second factor or as the primary login |

Install the one you want, then activate it:

```
composer require ixaya/manager-module-wiki
bash bin/cli_run.sh manager/tools modules list
bash bin/cli_run.sh manager/tools modules enable wiki
```

The modules are installed as ordinary Composer packages. They declare
`"type": "ixaya-manager-module"`, which is the key the registry uses to find
them — `packagist.org/packages/list.json?type=ixaya-manager-module` returns
every published module of that type — and they stay in `vendor/` with no
installer plugin, so nothing rewrites the tree.

After installing, activate one:

```
bash bin/cli_run.sh manager/tools modules list
bash bin/cli_run.sh manager/tools modules enable wiki
```

The full catalogue, with where each module lives and what it carries, is
[in the documentation](/docs/modules). To build your own from scratch, the
[module contract](/modules/contract) is the file you have to satisfy, and
[tutorial 2](/tutorials/02-first-module) walks through one end to end.
