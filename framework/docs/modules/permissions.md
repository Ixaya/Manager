# Permissions

> Scope: how `MGR_Permission_lib` resolves a permission slug, when its
> providers register, what it logs, and why it has this shape. For how to
> declare `permission` on a REST route, see the `mgr-rest-controller` skill
> (Rule 2); for `can()` and writing or registering a provider, the
> `mgr-helpers-libraries` skill and its `references/permission-providers.md`.
> This document doesn't repeat them.

## Overview

`permission_lib` answers one question: does this caller hold this slug?
Providers (`MGR_Permission_provider`) decide first. When none does, the
`group` / `level` the caller passes in `$context` decide, exactly as the
REST gate would. A project with no provider therefore gets the same answers
it gets from plain `group_methods` gating.

A REST route reaches the library through the `permission` key in
`group_methods`. `MGR_Rest_Controller::_remap()` resolves the key, and
`can_permission()` calls `can()` with the route's own `level` and `group`
as `$context`. A route without `permission` never loads the library.

## Resolution

`can($user_id, $slug, $context)`:

1. Every provider, in registration order. A `false` denies at once; so does
   a throw, logged with the provider's class. A `true` is remembered and the
   loop goes on, so a later deny still wins.
2. Any `true` grants, and the fallback is skipped.
3. Otherwise `legacy_can()`, the fallback: a `null` caller is denied before
   any query; `level` below 1 and `group` `'none'` mean no gate on that
   axis; with no axis left the call denies; otherwise either axis passing
   grants.

The fallback and `_remap()`'s plain gate must give the same answer for the
same `level` / `group`. Three things keep them equal; the first two carry a
keep-in-sync comment at their site in both files:

- the same sentinels (`level` 0, `group` `'none'`);
- the either-axis rule when both are declared;
- the same level. The gate reads `logged_in_level`, the maximum over Ion
  Auth's `get_users_groups()`. The fallback reads
  `Rest_user_group::get_highest_level()`, the highest non-null level over
  the same inner join.

On the route side, each `group_methods` key falls back to `'*'` on its own.
`permission` is resolved after `level` and `group`: the method's value, else
`'*'`'s (`null`, `''` and `[]` fall back); then `'none'` from either clears
it; then a value that is not a string denies. Only a non-empty string
reaches `permission_lib`.

## Registration lifecycle

- The library builds and registers the configured providers in its
  constructor, so registration happens on the first
  `load->library('permission_lib')` of a request, and only on requests that
  load it. No hook runs.
- The list comes from the protected `configured_providers()` (class =>
  file), which reads `lib_permission.php`'s `providers` through
  `config->read()`. The package file holds an empty list, and a project's
  `application/config/lib_permission.php` wins over it.
- A configured provider that cannot be built throws
  `InvalidArgumentException` from the constructor. On a REST route that is
  a logged 500 on every route that consults the library; routes without
  `permission` are unaffected.
- `register_provider()` appends after the configured providers for the
  rest of the request, with no dedupe.
- A source other than config (a module registry, a database table) feeds
  the list by overriding `configured_providers()`. The constructor and the
  combination rules stay as they are.

## Log levels

All at `error`, so they survive the default production threshold:

- `MGR_Permission_lib: provider <class> failed on '<slug>' — denied.` with
  the exception message, once per throwing call.
- `MGR_Permission_lib: neither a provider nor a group/level fallback
  resolves '<slug>' — denied.` on every undecided call for an identified
  caller. Each case that reaches it is a check that can never pass in that
  project: no provider for the slug, a method meant to be public under a
  `'*'` permission, or a module `can()` with no fallback on a project
  without that module's provider. A `null` caller is denied before this
  point and logs nothing.
- `MGR_Rest_Controller: group_methods permission for '<method>' is not a
  string — denied.` on every request to that route.

`_remap()`'s gate runs before `REST_Controller` rejects a missing or
unknown key. A keyless request to a permission route therefore reaches
`permission_lib` as a `null` caller: providers are asked, the fallback
denies without a query, and the undecided line is not written. The
non-string line and a broken provider config's 500 apply to keyless
requests too.

## Decisions

- **2026-12-30: named `permission_lib`, interface
  `MGR_Permission_provider`.** One word for the route key, the slug and the
  library. `access` was rejected because `REST_Controller` already uses it
  (`rest_enable_access`, `_check_access()`). The interface's path,
  `system/libraries/MGR_Permission_provider.php`, is a public contract:
  providers `require_once` it.
- **2026-12-30: providers register in the library's constructor, from
  `lib_permission.php`.** A hook would load the library on every request,
  whether or not a route declares a permission. The map is read with
  `config->read()` rather than `load->config()`, so it stays out of CI's
  global config. It is not read through `mgr_env()`: it is code wiring
  built on `APPPATH`, which an environment variable cannot express.
- **2026-12-30: `'permission' => 'none'` opts out of the permission axis
  only.** It mirrors `group => 'none'`. Letting `level` 0 plus
  `group` `'none'` also clear the permission was rejected because it
  couples the axes. With no opt-out at all, a method could never be public
  under a `'*'` permission.
- **2026-12-30: the fallback denies a `null` caller without a query, and
  providers still receive `null`.** This matches the gate, which denies an
  unidentified caller without a lookup. Denying before the providers was
  rejected: a provider may allow an unidentified caller.
- **2026-12-30: `level()` is protected, and a non-string `permission`
  denies and logs.** `level()` had no caller outside the fallback; module
  code reads `get_highest_level()`. A list as any-of was not added (no
  caller; it can be added later without breaking anything). Throwing was
  rejected because it answers 500 where every other gate misconfiguration
  answers 401.
- **2026-12-31: `get_highest_level()` filters `group.level IS NOT NULL`
  and inner-joins `group`.** Engines disagree on where NULL sorts under
  `DESC` (first on PostgreSQL, last on MySQL), so the filter makes
  `ORDER BY … DESC LIMIT 1` return the same row on every engine. The inner
  join matches `get_users_groups()`; with the filter, a left join already
  behaved as one. Rejected: `NULLS LAST` (needs a driver `match`),
  `MAX()` through `MgrFunctionType::Max` (a larger change), and the maximum
  in PHP inside the library (duplicates the gate and leaves the model's
  answer engine-dependent).
  Evidence: a user in a level-20 group and a group with no level gets 20
  from both `get_highest_level()` and the gate on `pdo/pgsql` 18.7 and
  `pdo/mysql` 8.4.13. The sample suite, which carries that user through its
  level matrices, passes on `pdo/*` PostgreSQL, MariaDB and MySQL. Native
  `postgre` / `mysqli`, SQLite and SQL Server were not run.

## Limits

- `decide()` receives only `$user_id`, `$slug` and `$context`. A provider
  scoped to the credential or session (an API key's scope, a step-up) has
  to read request state itself; no such provider exists yet.
- A provider cannot observe the final decision: the loop stops at the first
  deny or throw, and no provider sees the fallback's answer. An audit of
  decisions belongs in the code that calls `can()`, not in a provider.
- Slugs are free strings. Nothing namespaces them per module or checks them
  against a list; `none` is the one reserved value.
- The sample suite covers the library. No suite test dispatches a request
  through `_remap()`, so the route side (inheritance, `'none'`, the
  non-string deny, the permission-only deny) has been verified only by
  live requests against the stack.
