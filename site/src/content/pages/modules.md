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

## Catalogue

The package ships one module: `manager`, which carries the command-line tools, the migration runner, the
seeds, the health checks and the WebSocket service. It lives at
`vendor/ixaya/manager/system/package/modules/manager/` and routes like any other module.

There are no third-party module packages listed here yet. When there are, each one will appear with the
version and the license declared in its manifest, because that is what the catalogue can verify.

<!-- gate(t_17cb4e00): the registry described above is contract v1 and is not implemented as of 2026-12-09
(no application/config/modules.php in sample/, no module.json anywhere in the tree). This page is the
entrance copy: do not publish it until `modules verify` exists and the config line works as written. -->
