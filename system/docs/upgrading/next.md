# Upgrading to the next release

Changes between 2.x releases that alter behavior a project already depends on.
Everything else in a minor release is additive.

## The module contract is opt-in, and off

A module may now carry a `module.json` manifest, and a registry
(`MGR_Module_lib`) can make that manifest decide what routes and what migrates.
Nothing changes until the project asks for it: the registry reads
`application/config/modules.php`, and with no such file — or with
`$config['modules_registry'] = false`, its default — routing and migration
discovery behave exactly as before.

Files this adds:

- `system/libraries/MGR_Module_lib.php` — the registry.
- `system/package/libraries/Module_lib.php` — the unprefixed alias.
- `system/package/config/lib_module.php` — the framework defaults.
- `system/package/modules/manager/module.json` — the package module's manifest.
- `framework/docs/modules/contract-v1.md` — the consumer-facing contract (this
  repo only, not shipped).

Files the scaffold gains, for a project to copy only if it wants them:

- `sample/application/config/modules.php` — the registry's policy file, off.
- `sample/application/modules/{admin,auth,cron}/module.json` — the shipped
  modules' manifests.
- `sample/tests/unit/modules/` — 34 tests covering the registry, the hook, the
  migration filter and the CLI. `sample/phpunit.xml` gains a `Modules` testsuite
  so they run with the rest.

To adopt it: copy `application/config/modules.php`, write a `module.json` per
module, run `bin/cli_run.sh manager/tools modules verify`, then turn
`modules_registry` on and list the modules you need — including `manager`, the
framework's own package module. If you leave `manager` out, the registry refuses
the CLI tools too (they are routed into that module); switch `modules_registry`
off to get back in, add it, and switch it on again.
`framework/docs/modules/contract-v1.md` has the field table and the five rules.

## First-party modules moved to `modules/`

The framework's own modules now live in `modules/`, at the repository root, and
ship inside the package as `vendor/ixaya/manager/modules/`. There is no separate
modules repository, and a third-party module is linked from its own repository
instead of hosted here. `system/package/modules/` keeps only the framework's own
`manager` module; nothing is copied between the two trees.

What changes for a project that already exists:

- **Routing is opt-in, as before.** A module in the package's `modules/` routes
  only when the project registers the new hook — `MGR_Bootstrap::locations()` on
  `pre_system`, shipped commented out in `application/config/hooks.php` next to
  the other two. It is `pre_system`, not `pre_controller`: MX resolves the
  request inside the router's constructor, which runs before `pre_controller`.
  Without the registration nothing about routing changes.
- **`modules verify` and `modules list` now read `modules/` too**, whether the
  hook is registered or not — the registry knows the framework's own locations,
  so a build can gate on `manager/tools modules verify` before a project switches
  the registry on. A tree without `modules/` behaves exactly as before.
- **First-party manifests no longer declare `version` or `manager`**: their
  version is the framework's and `manager` comes from the release tag. The
  registry holds them to the shorter field list, so a first-party module without
  those two fields is valid instead of "required field missing". Third-party
  manifests still declare both. `system/package/modules/manager/module.json` is
  the worked example.
- **A first-party module may change `system/`**, on one condition: the same change
  adds its entry to the release's `system/docs/upgrading/<version>.md` (this file
  while unreleased). This is a documented rule, not an implicit permission.
- **`provides` accepts the interface either way**: `contracts/{port}.php`, or an
  interface `{Port}_port` declared in any file under `contracts/` — the shape a
  module written before the contract already uses. Nothing that verified before
  stops verifying; a module that failed only on the file name now passes.

`framework/docs/modules/contract-v1.md` §2.1 has the first-party/third-party
table, and `modules/README.md` states the convention where the modules are.

## Enabling the bootstrap hooks no longer fatals

`MGR_Bootstrap` carries three hooks, all shipped commented out in
`application/config/hooks.php`: `locations()` on `pre_system` registers the
package's `modules/` as a module location, `init()` on `pre_controller`
force-loads every `system/libraries/MGR_*.php`, and `modules()` on
`post_controller_constructor` runs the module registry (a no-op while
`modules_registry` is off). `pre_controller` is unusable for the registry:
CodeIgniter calls it before it builds the controller, so `get_instance()` is
still null there.

Three bugs in that path are fixed, because the module registry is switched on
through the same class:

- **Package library aliases used `require`, not `require_once`.** After the hook
  had force-loaded `MGR_Jwt_lib`, the first `$this->load->library('jwt_lib')`
  re-executed the alias's `require` and fataled with *Cannot redeclare class* —
  for all 15 aliases in `system/package/libraries/`. They now use `require_once`.
  Nothing changes for a project that never enabled the hook.
- **`MGR_Websocket_lib` declares a class implementing an amphp interface**, so the
  file cannot even be included without that optional integration installed. The
  hook now skips it when `Amp\Websocket\Server\WebsocketClientHandler` is absent,
  instead of dying at include time.
- **`modules()` says so when it is registered on the wrong hook** instead of
  failing on a null super-object.
- **`MX_Router` included `Modules.php` with `require`.** Any code that had to load
  the MX module class before the router did — which is what the `locations()`
  hook does at `pre_system` — made the router die with *Cannot redeclare class
  Modules*. It is `require_once` now. Nothing changes for a project that never
  loads that class first.

A project that enabled `init()` before this release was hitting the first bug as
soon as it loaded any package library by alias; it will now boot.

## New CLI command: `manager/tools modules`

`modules list` prints every module with its version, contract and state;
`modules verify [module] [--lint]` validates the manifests and exits non-zero
when one fails, so it can gate a build. See `framework/docs/modules/contract-v1.md`.
