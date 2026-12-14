# First-party modules

Every directory here is a module **shipped with the framework**: install
`ixaya/manager` and this tree arrives as `vendor/ixaya/manager/modules/`.
Consuming projects keep their own modules in `application/modules/`; a module
owned by somebody else is linked from its own repository, never hosted here.

The manifest, the five rules and the whole field table are in
[`framework/docs/modules/contract-v1.md`](../framework/docs/modules/contract-v1.md)
— repository documentation only, `framework/` is not part of the Composer
artifact, so that link resolves in this checkout and nowhere else.

## A directory here is a module, with two rules of its own

The layout is the one in the contract (`controllers/`, `models/`, `views/`,
`libraries/`, `contracts/`, `migrations/{conn}/`, `module.json`). On top of it,
being first-party changes two things in the manifest:

| Field | Third-party | First-party (here, or `system/package/modules/`) |
|---|---|---|
| `version` | required, the module's own `MAJOR.MINOR.PATCH` | not declared: it is the framework's version |
| `manager` | required, the framework release it needs | not declared: it comes from the release tag |
| the other required fields (`name`, `contract`, `title`, `description`, `license`) | required | required |
| `requires`, `provides`, `tables`, `entrypoint` | optional | optional |

A first-party module has no release cycle of its own, so `modules verify` does
not demand those two fields and `modules list` reports the framework's version
for it. Declaring them is still accepted and honoured — `version` for what
`requires` sees, `manager` as a constraint checked against the installed
release — but it is redundant, and every first-party manifest in this
repository inherits them.

## The one standing permission, and its price

A first-party module **may** modify `system/` — it ships with the framework, so
the framework is not a boundary it crosses. The price is that the change is a
release-visible one: the same change carries its entry in
`system/docs/upgrading/<version>.md` (for an unreleased change,
`system/docs/upgrading/next.md`), written for the project that upgrades and
finds the behavior changed. A `system/` change without that entry is a review
rejection, not a documented exception. Third-party modules never get this: they
touch the framework through its documented surface, or they do not run.

## How the path is resolved

`modules verify` and `modules list` read this directory on their own — the
registry knows the framework's own locations, so a build can gate on
`manager/tools modules verify` with the hooks off.

Routing is a different matter: MX resolves the request when the router is
constructed, before `pre_controller` runs. The location therefore has to be
registered by `MGR_Bootstrap::locations()`, on `pre_system`:

```php
$hook['pre_system'][] = [
	'class'    => 'MGR_Bootstrap',
	'function' => 'locations',
	'filename' => 'MGR_Bootstrap.php',
	'filepath' => APPMGRPATH . 'hooks/',
];
```

With that registration the router resolves `modules/{name}/controllers/`, and a
module here is reachable at the same `/{module}/{controller}/{method}` route as
any other — sitting after the project's `application/modules/` (a project can
shadow a first-party module) and before the package's own
`system/package/modules/`.

## What ships, and what does not

`.gitattributes` decides the artifact: `modules/` travels (it is not
`export-ignore`d, and no release may exclude it), while `framework/` and
`extras/` do not. `system/package/modules/` is not a copy of this tree: it
holds `manager`, the framework's own module, which is `system/` code. Nothing
is copied between the two by hand, and the build has no step that duplicates a
module into `system/package/modules/` — a module lives in exactly one of them.
