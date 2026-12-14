# How the framework attaches, boots, and resolves classes

> Scope: how a project attaches `ixaya/manager` (`MGRPATH`, the package
> autoload, module locations, the optional bootstrap hook), how
> `system/third_party/MX/` loads once CodeIgniter boots, and how a
> `MGR_*` class resolves to the project's own `MY_`/`APP_` subclass.

How a project attaches `ixaya/manager` (`MGRPATH`, the package autoload,
module locations, the optional bootstrap hook); how `system/third_party/MX/`
gets loaded once CodeIgniter boots and why `MGR_Config` mirrors itself into
the global `$CFG`; and how a `MGR_*` class resolves to the project's own
`MY_`/`APP_` subclass.

## How a project attaches the framework

`public/index.php` is copied once from `sample/public/` and defines two
constants before CodeIgniter boots, each validated with a 503 exit if the
directory doesn't resolve:

- `MGRPATH` — the absolute path to `vendor/ixaya/manager/system/`. Every
  require, autoload entry, and config include below resolves through this
  constant; nothing in a project may hardcode a framework path of its own.
- `APPMGRPATH` — the same location expressed relative to `APPPATH`, because
  MX's module and hook loaders take paths relative to `APPPATH`/
  `APPPATH/controllers/`, not absolute ones. Those relative paths are
  resolved through `application/controllers/`, so that directory must exist
  (it can stay empty): with it missing, `…/controllers/../modules/…` does not
  resolve and every route, package modules included, returns 404.

`application/config/autoload.php` pulls the package in:
`$autoload['packages'] = [MGRPATH . 'package']`, so everything under
`system/package/` (helpers, libraries, models, config) autoloads exactly
like a project's own `application/` tree. `application/config/config.php`
additionally sets `$config['modules_locations']` to add
`MGRPATH . 'package/modules/' => '../' . APPMGRPATH . 'package/modules/'`,
so MX's `Modules::autoload()`/`Modules::find()` resolve `manager/*` module
controllers (`system/package/modules/manager/`) the same way they resolve
`application/modules/*`.

The package's own first-party modules (`modules/` at the package root, i.e.
`vendor/ixaya/manager/modules/`) are the third location, and it is not set in
config: `MGR_Bootstrap::locations()`, a `pre_system` hook, registers it before
the router is built with an offset computed from `APPPATH/controllers/`. Order
is the project's `application/modules/`, then `modules/`, then
`system/package/modules/` — a project can shadow a first-party module, and a
first-party module shadows the package's own. The module registry
(`MGR_Module_lib`) adds the same two framework locations on its own, so
`modules verify` sees them with the hooks off.

Eight of the project's own config files pull in a framework-owned base the
same way: each `include`s (or, for `config.php`/`database.php`, is
scaffolded starting with an `include`) the framework's own copy under
`MGRPATH . 'config/'` first, then adds or overrides only what the project
owns — `constants.php` and `hooks.php` (framework-defined constants,
`EXIT_*` codes, and any hook registrations the framework ships), `config.php`
(`modules_locations`+`BRANDPATH`, `enable_hooks`, `subclass_prefix`, the
log-path unification), `database.php` (`mgr_apply_pdo_dsn()`), and the five
`path()`-only library configs — `lib_mailing.php`, `lib_jwt.php`,
`lib_sendgrid.php`, `lib_amazon_aws.php`, `mimes.php` (see mgr-helpers-libraries
for why these five have no per-key merge and must be include-first instead).

Optional: `MGR_Bootstrap` (`system/hooks/MGR_Bootstrap.php`) carries three
hooks, all shipped commented out in `hooks.php`. `locations()` on `pre_system`
registers the package's `modules/` as a module location (see above) —
`pre_system`, because MX resolves the request inside the router's constructor,
before `pre_controller` runs. `init()` on `pre_controller` force-loads `MGR_*`
libraries before any controller runs — for the rare case where a library is
needed from inside a base controller constructor or another hook, where
lazy-loading via `$this->load->library()` would be too late. `modules()` on
`post_controller_constructor` runs the module registry.

## Load chain

CI3's own `subclass_prefix` mechanism (`application/config/config.php`,
`$config['subclass_prefix'] = 'MY_'`) is the only thing that pulls MX code
in — there is no single entry point:

- `load_class('Config', 'core')` (CodeIgniter.php, runs first) →
  `application/core/MY_Config.php` → `MGR/Config.php` → `MX/Config.php`.
- `load_class('Router', 'core', ...)` (runs after Config) →
  `MY_Router.php` → `MGR/Router.php` → `MX/Router.php`, which itself
  `require_once`s `Modules.php` — this is where module autoloading
  (`spl_autoload_register('Modules::autoload')`) and `Modules::$locations`
  get set up. It is `require_once` because `MGR_Bootstrap::locations()` may
  have loaded that class already, at `pre_system`.
- `load_class('Loader', 'core')` (called lazily from inside the real
  controller's own `__construct()`) → `MY_Loader.php` → `MGR/Loader.php` →
  `MX/Loader.php`, whose bottom-of-file guard
  (`class_exists('CI', false) or require .../Ci.php`) is what defines the
  standalone `class CI` and fires `new CI()` — the only place `CI::$APP`
  gets set in a real boot.

`MX/Base.php` and `MX/Controller.php` are **not** part of this chain and
are unreachable in this fork: `MGR_Controller` extends `CI_Controller`
directly, never `MX_Controller`, so nothing ever requires `Controller.php`
(the only file that requires `Base.php`). Both `Base.php` and `Ci.php`
declare `class CI`, but they can never collide — only `Ci.php` is ever
actually loaded.

## Class resolution: `MGR_*` → package alias → `MY_`/`APP_`

A `MGR_*` class resolves to the class a project actually instantiates
through one of two shapes, depending on whether it's a core CI class or a
library.

**Core classes** (`Model`, `Controller`, `Rest_Controller`,
`Site_Controller`, `Cli_Controller`, `Model_Dyn`) go straight from the
framework class to the project's subclass, with no intermediate alias file.
CI3's own `subclass_prefix` mechanism
(`$config['subclass_prefix'] = 'MY_'`, set in `application/config/config.php`)
loads `MY_Model`/`MY_Controller` by name; the `APP_*` classes are found by
MX's autoloader, which looks only in `application/core/`. Either way the
file simply `extend`s the `MGR_*` base directly —
`MY_Model extends MGR_Model` (`system/core/MGR/Model.php`),
`MY_Controller extends MGR_Controller`, `APP_Rest_Controller extends
MGR_Rest_Controller`, `APP_Site_Controller extends MGR_Site_Controller`,
`APP_Cli_Controller extends MGR_Cli_Controller`, `APP_Model_Dyn extends
MGR_Model_Dyn`. All six project-side files live in `application/core/`, so
framework code must never extend an `APP_*` class a project may not have
yet: a project scaffolded before it existed fails with "Class not found".

**Libraries** add one more link: `MGR_X_lib` (the real code, in
`system/libraries/`) is extended by an unprefixed alias `X_lib` in
`system/package/libraries/` — a thin shim (`class Jwt_lib extends
MGR_Jwt_lib {}`) that autoloads via the package path
(`$autoload['packages'] = [MGRPATH . 'package']`) so CI resolves `X_lib` by
its bare name. A project that needs to customize further subclasses that
unprefixed alias under a name of its own choosing —
`Frontend_mailing extends MGR_Mailing_lib` is the shipped example — and
loads it by that name, not the alias's. **Not** via `MY_`-prefixing:
`MX_Loader::library()` resolves a package-provided library through
`Modules::find()`/`_ci_library_paths` before CI3's `subclass_prefix`
handling is ever reached (that handling lives only inside
`_ci_load_stock_library()`, gated on the class existing under `BASEPATH`),
so a `MY_X_lib.php` for a package library is silently never loaded.
`MY_`-prefixed subclassing (`MY_Migration`, `MY_Cache`) is that separate,
CI3-*stock*-library-only mechanism — nothing to do with package overrides;
see "Package resource override precedence" below. The auth stack is the
fullest instance of the package-library shape: `BE_Ion_auth`
(upstream-tracked fork) → `MGR_Ion_auth` (library subclass, the code) →
`Ion_auth` (unprefixed package alias) → a project's own subclass, if it
has one.

Either way, the chain is why `AGENTS.md`'s "never break the alias chain"
rule exists: renaming a public method or changing a signature on any
`MGR_*` class breaks every project subclass sitting on top of it, and
nothing in the resolution mechanism itself would catch that at build time.

**Database forges** resolve through `MGR_Loader::dbforge()`, not through
either shape; see "Database forges" below.

## Database forges

CI3's own `CI_Loader::dbforge()` hardcodes the vendor forge file and its
`CI_DB_<driver>[_<subdriver>]_forge` class, with no subclass hook, and MX does
not override it. The framework override asks the vendor loader for its forge,
derives `MGR_DB_<rest>` from that class name, and builds
`system/core/MGR/Forge/MGR_DB_<rest>.php` on the same connection when the file
exists; otherwise the vendor forge is used.

Every supported driver has a subclass there: `MGR_DB_postgre_forge`,
`MGR_DB_pdo_pgsql_forge`, `MGR_DB_mysqli_forge`, `MGR_DB_pdo_mysql_forge`,
`MGR_DB_sqlsrv_forge`, `MGR_DB_pdo_sqlsrv_forge` and `MGR_DB_pdo_dblib_forge`.
Each is an empty class that extends its vendor forge and `use`s its family's
trait. The SQLite drivers have none, so they get the vendor forge.

| Trait | Used by | Owns |
|---|---|---|
| `MGR_DB_forge_common` | every family trait | `index_name()` default (`{t}_{cols}`, `_key` for unique), `truncate_identifier()` (the one hash cut), `_process_indexes()` (the vendor `add_key()` loop, named by `index_name()`), and `_alter_table()`'s column-change skeleton and its `_prepare_change()` / `_change_statements()` hooks; abstract `index_uniqueness()`, `_identifier_limit()`, `_unique_statement()` |
| `MGR_DB_pgsql_forge_family` | `postgre`, `pdo/pgsql` | `index_name()` (`_idx`/`_key`, exact case, cut by `pg_object_name()`, a copy of the engine's own truncation), limit 63, `index_uniqueness()` on `pg_index`, `unsigned` widening, `auto_increment` as an identity (a CHANGE adds the identity after the vendor statements through `_change_statements()`), and a `_prepare_change()` that refuses a `SERIAL`/`BIGSERIAL` type and adds `USING` for `cast`; the unique is `ADD CONSTRAINT` |
| `MGR_DB_mysql_forge_family` | `mysqli`, `pdo/mysql` | `index_name()` (`{cols}`), limit 64, `index_uniqueness()` on `information_schema.statistics`, the vendor inline-`KEY` loop named by `index_name()`; the unique is `ADD UNIQUE INDEX` |
| `MGR_DB_sqlsrv_forge_family` | `sqlsrv`, `pdo/sqlsrv`, `pdo/dblib` | limit 128, `index_uniqueness()` on `sys.indexes`, `unsigned` widening, the existing column name for the unique (the vendor never renames there); the unique is `CREATE UNIQUE INDEX` |

A method a family trait defines overrides the one from the common trait it
`use`s, including when the common trait's own code calls it. Each subclass
`require_once`s its family trait, which `require_once`s the common one.

The column-change skeleton runs only on `modify_column()`: it calls the
`_prepare_change()` hook, builds the vendor statement from a copy of the fields
without the inline `UNIQUE`, then for each `unique` field asks
`index_uniqueness()` for the derived name and appends `_unique_statement()` if
nothing holds it. Every throw inside it calls `_reset()` first, because
`modify_column()` resets only after `_alter_table()` returns and the dbforge
is shared.

`MGR_Migration_builder` depends on the subclass. It takes every index name,
FK/PK name truncation, PostgreSQL sequence name and index lookup from
`$this->dbforge` (`index_name()`, `truncate_identifier()`, `pg_object_name()`,
`index_uniqueness()`), so it fails with a PHP `Error` where the vendor forge
is loaded: `add_index()` and `drop_index()` on SQLite (whose key helpers throw
before naming anything), and every helper that derives a name or looks an
index up in a project whose `MY_Loader` does not extend `MGR_Loader`. These
Forge methods take the table exactly as given; unlike the Forge's own
`create_table()` or `modify_column()`, they apply no `dbprefix`.

A forge-level fix for one engine is a method on its family trait; a fix for
an engine with no subclass yet is one new file in the directory.

## Package resource override precedence

`$autoload['packages'] = [MGRPATH . 'package']` autoloads six resource
types from `system/package/`: config, libraries, models, helpers, views,
language. `MGR_Loader::add_package_path()` registers the package as a
**fallback** location for all six, not a higher-priority overlay — so a
project's own file always wins when both exist. The override *route*
differs by kind, and `MY_` is narrower than it looks:

| kind | route |
|---|---|
| core classes (`system/core/`) | `MY_` prefix in `application/core/`, via `subclass_prefix` / `load_class()` — `APPPATH`-only, unrelated to package resources. |
| CI3 *stock* libraries (`Migration`, `Cache`) | `MY_` prefix in `application/libraries/`, via `_ci_load_stock_library()` — this is why `MY_Migration`/`MY_Cache` carry the prefix; nothing to do with package override. |
| package libraries | a subclass in `application/libraries/`, `extends MGR_<Name>` — a subclass, not a copy, so it keeps inheriting framework updates. Under the alias's own name (`Upload_lib extends MGR_Upload_lib`, the sample's) it overrides the package library project-wide: every `load->library()` of that name, the controller proxies and other package libraries included. Under a name of your own it is the smaller seam, reached only by code that loads that name; `Frontend_mailing extends MGR_Mailing_lib` is this pattern in use. **Not** `MY_`-prefixed — see "Class resolution" above. |
| package models | same shape as package libraries: `application/models/<Name>.php extends MGR_<Name>`. Every package model is shimmed this way (`system/models/MGR_<Name>.php` + a package alias), including the three vendored third-party ones (`Format`, `Seeder`, `Rest_key_model`, under `system/third_party/`). |
| views | whole-file replacement — a single template is not a collection of items to override piecemeal. |
| config, helpers, language | **per item**, not whole-file: a project file declares only what it changes, and every layer still loads. Config and language are last-wins (later assignment overwrites); helpers are first-wins (`function_exists()` guards, so `APPPATH` must load *before* the package). |

**Package helper functions must be `function_exists()`-guarded** (all 63
across `system/package/helpers/` are) — without that, loading both the
package's and a project's copy of the same helper file fatals with
`Cannot redeclare`. The `MY_<helper>` extension branch is deliberately
**not** the override route for a package helper: it hardcodes a
`BASEPATH`-relative path and hard-errors when a package helper doesn't
live there, which is correct — a project overriding one function of a
package helper just declares that one function, same filename, under
`application/helpers/`.

Full rationale, the rejected alternatives (a unified locations-based
resolver, config-file shims, `MY_`-for-package-libraries), and the
resource-name-collision hazard this creates are in
`framework/docs/design/09-package-resource-overrides/decisions.md`.

## How MGR_Model composes optional capabilities via traits

Not every method on `MGR_Model` is a first-class citizen of the class body.
Methods every model uses (`get`/`update`/`delete`/`get_all*` and their
internal helpers) stay declared directly on the class; a specialized
capability group that most models never touch — for example the `sync_*`
family, for importing from an external source — lives in its own PHP trait
instead, so reading `Model.php` top to bottom shows what a typical model
actually uses.

A group earns its own trait when it is a coherent capability a model either
wants entirely or not at all, and it is big enough that its absence makes
`Model.php` meaningfully easier to read. Splitting one method out, or
splitting by "these feel related", buys a file and costs a lookup. When in
doubt it stays on the class — this is a readability seam, not a design
boundary, and nothing about the framework depends on where a method lives.

Mechanics:

- Each capability trait is its own file under `system/core/MGR/Model/`
  (e.g. `Model/Sync.php` → `trait MGR_Model_Sync`), carrying the same
  `BASEPATH` guard as every other framework file.
- `Model.php` pulls a trait in with an explicit
  `require MGRPATH . 'core/MGR/Model/Sync.php';` directly below its own
  `BASEPATH` guard, then composes it with `use MGR_Model_Sync;` as the
  first line of the class body. The explicit `require` is necessary:
  nothing scans `system/core/MGR/` or its subdirectories the way
  `MY_Model.php`'s single `require MGRPATH . "core/MGR/Model.php";` pulls
  in `MGR_Model` itself — a trait file left unrequired is simply never
  loaded.
- A composed method is indistinguishable at runtime from one declared
  directly on `MGR_Model`: `$this`, protected properties, and calls to
  other `MGR_Model` methods all resolve normally from inside a trait, so a
  capability's own `MgrDriver::match()`-style per-engine branching can live
  entirely inside its trait, self-contained.

Overriding from a project needs no trait-aware syntax. A trait's methods are
compiled into the class that `use`s it, so from a project's
`MY_Model`/`APP_Model_Dyn` subclass a trait-provided method behaves exactly
like one declared on `MGR_Model` — redeclare it to override, and `parent::`
still reaches the trait's implementation. The alias-chain rule is unaffected:
the public surface a subclass sees is identical either way, which also means
moving a method into a trait is not a breaking change, and moving one back is
not either.

The cost is a lookup: a method absent from `Model.php` means checking the
class's `use` list and following into `Model/<Trait>.php`.

## Why MX keeps its own `CI::$APP` / global `$CFG`, not `get_instance()`

CI3's native way to reach the super-object is
`CI_Controller::get_instance()` — but that only helps from an *instance*
method. MX's own module machinery (`Modules::load()`, `Modules::run()`,
`Modules::find()`, `Modules::autoload()`) is entirely **static**, with no
`$this` to call it from, so MX rolled its own static handle (`CI::$APP`)
and, for `Config`/`Lang` specifically, grabs the PHP globals directly via
`global $CFG, $LANG;`.

`CI::$APP` is not a second controller instance — it's a reference to the
exact same object as `CI_Controller::$instance` (assignment, not a clone).
Once a controller exists, `CI::$APP` and `get_instance()` are
interchangeable. The global-`$CFG` grab is not redundant with
`get_instance()->config`, though: `Modules.php`'s own fallback check runs
while the `Router` class is loading, before any controller exists yet —
`get_instance()` would have nothing to return at that point.

## The PHPUnit gotcha

`Modules.php`'s fallback:

```php
if (! $CFG instanceof MX_Config) {
    require_once dirname(__FILE__) . '/Config.php';
    $CFG = new MX_Config();
}
```

only exists because CI3's own bootstrap line —
`$CFG =& load_class('Config', 'core');` in `CodeIgniter.php` — has **no**
`global` keyword. In a normal top-level boot that's fine, because the
script itself runs at true global scope. But `tests/Bootstrap.php` reaches
`CodeIgniter.php` through a chain of `require`s triggered from inside
PHPUnit's own bootstrap-loading method — a function scope — so that bare
assignment lands in a local variable, not `$GLOBALS['CFG']`. `Modules.php`
and `Ci.php`, by contrast, explicitly write `global $CFG;`, which always
binds to the true global regardless of nesting. So under PHPUnit, the real
`$CFG` never got set from CI3's side, `Modules.php`'s `instanceof` check
sees an unset global, and creates a bare `MX_Config` that's missing every
manager-added method (`path()`, `read()`).

Confirmed empirically: instrumenting the fallback with a log line showed it
firing on every PHPUnit run and never on a normal web request or CLI
command — consistent with the scope analysis above.

In practice the blast radius was narrow (the poisoned global `$CFG` is
only ever read by `Modules.php` itself, via `->item('modules_locations')`,
which exists on plain `MX_Config` too — `get_instance()->config` and
`CI::$APP->config` resolve through CI3's own `load_class()` cache, a
function-static that isn't affected by the same scope-nesting problem, so
they stayed correctly `MY_Config` throughout). But it was real, reproducible
drift, not just a theoretical concern.

## The fix

`MGR_Config::__construct()` mirrors `$this` into the true global `$CFG` the
moment CI3 constructs it, using `global $CFG; $CFG = $this;` inside the
method body — which, unlike CodeIgniter.php's bare assignment, always binds
to `$GLOBALS['CFG']` regardless of what scope the constructor call is nested
in. By the time `Modules.php`'s check runs, `$CFG` is already the real
`MY_Config`/`MGR_Config` instance, so the fallback never fires. Verified by
re-running the same log-line instrumentation after the fix: zero fallback
hits across repeated PHPUnit runs, web requests, and CLI commands.
