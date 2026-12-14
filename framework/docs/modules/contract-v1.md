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
| `version` | yes | `MAJOR.MINOR.PATCH` of the module |
| `manager` | yes | Version constraint of the framework package, e.g. `"^2.5"`. Supports `^`, `~`, `=`, `<`, `<=`, `>`, `>=`, `X.Y.*`, `\|\|` for OR and space/comma for AND |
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
   `final readonly` value objects.
2. A config map of its own — `{module}/config/{port}.php` — `port => [id => class]`
   with neutral ids.
3. A lazy resolver that does not load a class until `make()`, and throws naming
   port and id instead of returning null.

The registry checks that each `provides` port has its interface file. The ids are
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

`verify` exits non-zero when any manifest fails, so it works as a CI gate: an
invalid module breaks the build, not the deployment.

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
