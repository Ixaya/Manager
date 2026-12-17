# Module contract v1

> Scope: what a module declares in `module.json`, what the registry checks, and
> how a project switches the registry on. Consumer-facing: read this before
> publishing a module or installing a third-party one.

A module is a self-contained HMVC directory. Until v1 the directory *was* the
registration: if it was there, it routed and it migrated. The contract adds one
file — `module.json` — and a registry that decides what is active.

**Everything here is opt-in.** With the registry off (the default), a project
behaves exactly as it did before this file existed.

## The manifest

`module.json` sits at the module root, beside `controllers/`:

```json
{
	"name": "verify",
	"contract": 1,
	"version": "0.4.0",
	"manager": "^2.5",
	"title": "Identity verification",
	"description": "Vision, comparison and liveness ports with swappable connectors.",
	"license": "Apache-2.0",
	"provides": {
		"vision":   ["deterministic", "compatible_api"],
		"matcher":  ["deterministic"]
	},
	"tables": ["kyc_"]
}
```

| Field | Required | Rule |
|---|---|---|
| `name` | yes | `[a-z][a-z0-9_]{1,40}`, identical to the directory name. It is the key for routes and migrations |
| `contract` | yes | Integer. The version of *this* contract the module expects. Today `1` |
| `version` | yes¹ | `MAJOR.MINOR.PATCH` of the module |
| `manager` | yes¹ | Version constraint of the framework package, e.g. `"^2.5"`. Supports `^`, `~`, `=`, `<`, `<=`, `>`, `>=`, `X.Y.*`, `\|\|` for OR and space/comma for AND |
| `title` | yes | Human-readable name, at most 60 characters |
| `description` | yes | One sentence, at most 160 characters |
| `license` | yes | SPDX identifier (`MIT`, `Apache-2.0`, …) |
| `requires` | no | `{module: constraint}`. v1 checks the module is installed and its declared version satisfies; it does not resolve transitively |
| `provides` | no | `{port: [connection ids]}`. Each port needs `contracts/{port}.php` |
| `tables` | no | Table-name prefixes the module owns (`["kyc_"]`) |
| `entrypoint` | no | Bare class name in the module's `libraries/`. The registry constructs it once, when the module is enabled |

**JSON, not PHP.** Reading a manifest must never execute a third party's code.

**Unknown fields are errors, not ignored.** A misspelled optional field would
otherwise disable a feature silently, which is the publisher's mistake to see,
not the installer's to debug.

¹ Required of every module. There is no shorter field list: a first-party module
is a Composer package with its own release cadence — see §2.1.

## 2.1 — First-party and third-party modules

The split is about ownership, not about rules. Both kinds are packages published
as `ixaya-manager-module`, both declare the same fields, and neither may touch
`system/`. What differs is who publishes it and where the source lives.

A first-party module is written in the monorepo
[Ixaya/manager-modules](https://github.com/Ixaya/manager-modules), in
`packages/<name>/`, and its own repository `Ixaya/manager-module-<name>` is a
**generated mirror** of that directory, produced by `git subtree split` — read it,
never write it. The contract does not change because of it: the manifest and the
rules of this document are the same for a module written in the monorepo and one
written anywhere else.

| | First-party | Third-party |
|---|---|---|
| Who owns it | Ixaya: written in `Ixaya/manager-modules` under `packages/<name>/`; `Ixaya/manager-module-<name>` is a generated mirror | somebody else; we do not host it |
| Where it lives | `packages/<name>/` of the monorepo; the mirror is published on Packagist as an `ixaya-manager-module` package, and `composer require` puts it in `vendor/` | the same |
| `version` | required — the module's own `MAJOR.MINOR.PATCH` | required — the module's own `MAJOR.MINOR.PATCH` |
| `manager` | required — the framework release the module needs | required — the framework release the module needs |
| `requires`/`provides`/`tables`/`entrypoint` | optional, as documented above | optional, as documented above |
| May modify `system/` | no | no |
| Release cadence | the module's own | the module's own |
| Who resolves a name collision | the project's copy in `application/modules/` wins over any package | the same |

### Where a module lives, and how it is distributed

There is no `modules/` directory at the root of this repository, and there will
not be one: whatever is committed here reaches the disk of every consumer of
`Ixaya/Manager` on `composer update`, registered or not. A module arrives only
when a project asks for it by name:

```
composer require ixaya/manager-module-<name>
```

The package is `"type": "ixaya-manager-module"` and stays where Composer put it —
`vendor/<vendor>/<package>/` — with no `composer/installers` and no plugin of
ours: Composer 2.1 answers both questions the registry asks, through its public
API.

- what is installed — `Composer\InstalledVersions::getInstalledPackagesByType('ixaya-manager-module')`
- where it is — `Composer\InstalledVersions::getInstallPath($name)`

The registry therefore resolves a path instead of assuming one, which keeps
`--prefer-source`, `path` repositories and mirrors working. There are two origins
for a module, and only two:

| origin | how it is discovered | who versions it |
|---|---|---|
| the project's own | a scan of `application/modules/` | the project's repository |
| acquired | `getInstalledPackagesByType` + `getInstallPath` | the project's `composer.lock` |

`system/package/modules/` holds the framework's own `manager` module. It is not an
origin for user modules, and nothing is copied into it.

A module is present if and only if it is in the project's `composer.lock`, so a
clean install reproduces it exactly. `modules verify` covers both origins. In a
checkout that does not define `MGR_VERSION`, the framework version is unknown and
the check reports itself instead of failing — a tagged release answers it:

```
$ bin/cli_run.sh manager/tools modules verify
0 error(s), 0 warning(s) over 4 module(s)
```

Declaring `version` or `manager` on a first-party module is accepted, not
rejected — the constraint is checked and the version is what `requires` sees —
but it is redundant and no manifest in this repository does it.

**The one standing permission.** A first-party module may change `system/`,
because it ships with the framework and the framework is not a boundary for it.
The price is that the change is release-visible: the same change carries an
entry in `system/docs/upgrading/<version>.md` describing what changes for a
project that upgrades. An unreleased change uses `system/docs/upgrading/next.md`
and is moved into the release's file when it ships. A `system/` change without
that entry is a refused change, not a documented exception. Third-party modules
never get this permission: they reach the framework through its documented
surface.

## Switching the registry on

`application/config/modules.php` in the project decides what is active:

```php
$config['modules_registry'] = true;

$config['modules'] = [
	'verify'  => ['enabled' => true],
	'manager' => ['enabled' => true],
];

$config['modules_strict'] = false;
```

Then register the framework hook — it ships commented out in
`application/config/hooks.php`:

```php
$hook['post_controller_constructor'][] = [
	'class'    => 'MGR_Bootstrap',
	'function' => 'modules',
	'filename' => 'MGR_Bootstrap.php',
	'filepath' => APPMGRPATH . 'hooks/',
];
```

`post_controller_constructor`, not `pre_controller`: CodeIgniter calls
`pre_controller` before it builds the controller, so there is no super-object to
load a library or read config from. This hook still runs before the requested
method, which is what the refusal needs.

The same class carries `init()`, the framework's older `pre_controller` hook
that force-loads the MGR libraries for a base controller's constructor; the
module registry is `modules()`. Enable either or both — `modules()` alone is
safe, and does nothing while `modules_registry` is false.

A third registration, `locations()` on `pre_system`, is what makes the
package's first-party modules route: it registers `modules/` as a module
location for the router (§2.1). It is `pre_system` and not `pre_controller`
because MX resolves the request inside the router's constructor. It changes
nothing for a project that leaves it unregistered, and `modules verify` does not
need it.

A project's settings resolve last-wins: `system/package/config/lib_module.php`
(framework defaults), then `application/config/modules.php`, then an item set at
the root of the config array (`$this->config->set_item('modules_registry', true)`),
which is the seam a test or a bootstrap uses.

`modules_strict` decides what a refused module answers: `false` (default) is a
404, `true` is a 503. Either way the refusal is logged with the module and the
reason, and the rest of the application keeps serving.

## The five rules

### R1 — Explicit registration, not presence

Only the modules listed in `application/config/modules.php` route and migrate.
A folder that is not listed answers 404 and its migrations never run. A module
that is listed but whose manifest is invalid never activates either, and the log
says why.

*Why:* installing a package must not be enough to start serving routes.
Discovering by presence fails open.

### R2 — Version and compatibility, declared and checked

For every listed module the registry checks four things:

1. `contract` is understood: `1` today. A module asking for `2` does not activate
   against a `1` framework.
2. `manager` is satisfied by the installed framework version.
3. Every `requires` entry names an installed module whose version satisfies.
4. `name` equals the directory name.

The installed version comes from `MGR_VERSION` when the project defines it, or
from Composer's installed package metadata. A development checkout
(`dev-master`) yields no stable version, so the `manager` check reports itself
as unverifiable instead of failing every module.

*Why two versions:* `contract` asks "does the framework understand my manifest
and my conventions" and changes only on a contract break. `manager` asks "which
release do I need". A module can need `^2.5` without the contract changing.

### R3 — Isolation

A module writes inside its own directory, creates tables only under the prefixes
it declares, and uses the stable surface documented in the framework's
architecture notes.

Mechanically checked (`modules verify --lint`): a module may not publish a class
whose name the framework already declares — that is how an unscrupulous
`class Upload_lib extends MGR_Upload_lib` replaces the library for the whole
application through package precedence — and may not publish a `MY_`/`APP_`
class, since those prefixes belong to `application/core/`.

Checked by review, not by the tool: writing outside the module, altering another
module's tables, and using `Modules::run()` on another module's controller
instead of going through its port.

### R4 — Data

Every table a module's migrations create must start with a prefix listed in
`tables`. A module that creates tables without declaring any prefix is an error.
Migrations stay where they are — `{module}/migrations/{conn}/`, versioned per
module in `migrations_path` — and the registry only filters which modules are
targets at all.

The prefix check is a regex heuristic over `create_table()` calls; it reads a
literal argument or the file's own `$table_name` property. It is a gate for the
obvious mistake, not a substitute for review.

### R5 — Extension through ports

A module that wants to be extensible publishes a port:

1. An interface in `{module}/contracts/{port}.php` (no namespaces, typed) and its
   `final readonly` value objects. The registry also accepts an interface named
   `{Port}_port` declared in any file under `contracts/` — the shape a module
   written before this contract already uses — so a port published as
   `contracts/Vision_port.php` counts for port `vision`.
2. A config map of its own — `{module}/config/{port}.php` — `port => [id => class]`
   with neutral ids.
3. A lazy resolver that does not load a class until `make()`, and throws naming
   port and id instead of returning null.

The registry checks that each `provides` port has its interface. The ids are
the module's own registry entries, and the framework does not instantiate them.

The two substitutes this replaces: subclassing a framework library under its
alias (R3), and reaching into another module's controller with `Modules::run()`.

## Verifying

```bash
bin/cli_run.sh manager/tools/modules list
bin/cli_run.sh manager/tools/modules verify
bin/cli_run.sh manager/tools/modules verify all --lint
```

`list` prints every module in the module locations with its version, contract
and state (`enabled`, `disabled`, `invalid`, or `unchecked` while the registry is
off). `verify` validates the manifests and rules R2, R4 and R5; `--lint` adds
R3's class-name checks. Both print `<module>: <field>: <reason>` per problem.

Both commands read three locations: the project's `application/modules/`, the
framework's `modules/` (the package's first-party modules, §2.1), and the
package's own `system/package/modules/`, in that order — plus any location the
project configures in `modules_locations`. The framework's two are known to the
registry itself, so both commands work with the bootstrap hooks off; that is
what makes `verify` usable as a build gate in a project that has not switched
the registry on.

`verify` exits non-zero when any manifest fails, so it works as a CI gate: an
invalid module breaks the build, not the deployment.

## How the modules ship

The Composer artifact is this git tree minus the paths `.gitattributes` marks
`export-ignore`. That file, not a hand-made copy step, decides what a consuming
project receives:

| Path | In the artifact | Why |
|---|---|---|
| `modules/` | yes | the first-party modules, and the only place they live |
| `system/` | yes | the framework, including `system/package/modules/manager` |
| `sample/` | yes | the scaffold a project copies once |
| `framework/` | no | documentation for this repository, not for the package |
| `extras/` | no | legacy CodeIgniter 3 examples |
| `.github/`, dev tooling, `next.md` | no | repository-only |

`modules/` is never `export-ignore`d: a release that drops it ships a framework
whose first-party modules do not exist. Check it before tagging:

```bash
git check-attr export-ignore modules        # modules: export-ignore: unspecified
bin/cli_run.sh manager/tools modules verify  # exit 0 over the shipped set
```

`system/package/modules/` is not generated from `modules/`. It holds the
framework's own module (`manager`: CLI tools, migrations runner, seeds, health
checks), which is `system/` code and lives where the CI package path already
looks. A module lives in exactly one of the two trees; nothing is copied from
one into the other, by hand or by a build step. A module that needs to be at the
package path is framework code and belongs in `system/package/modules/`; a
module that is product code belongs in `modules/` and ships at the package root,
where the registry and the bootstrap hook find it.

## What the manifest does not declare

- **Routes and URLs.** They follow the convention (`/{module}/{controller}/{method}`);
  declaring them would open a second routing system.
- **Permissions.** Those belong to the project, not to the module.
- **Composer dependencies.** They live in the package's `composer.json`;
  duplicating them here would create two sources of truth.
- **Hooks.** v1 has no per-module hooks — CodeIgniter's hooks are global per
  config file, and enabling them per module would mean reimplementing dispatch.
  A port covers the same need without touching the framework.

## Out of scope for v1

Sandboxing, signatures, a remote catalogue, transitive `requires` resolution,
per-module hooks, hot reload, and an administration UI. PHP runs a module in the
same process as the framework, so what this contract offers is a smaller surface
and an explicit decision by the installer — not process isolation.

## Migrating an existing project

Nothing happens until you turn the registry on. When you do, work module by
module: write the `module.json`, run `modules verify <module>`, list it, and
keep `modules_strict` off until the whole set is listed. A module you leave out
stops routing and migrating, so list the ones you need first — the framework's
own `manager` module included, because the CLI tools live in it. If you forget
it, `modules verify` refuses its own command (the request is routed into a
module you did not enable); turn `modules_registry` back off to get in, add
`manager` to the list, and turn it on again.
