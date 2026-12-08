---
name: mgr-auth
description: Use when working on authentication — login/logout, sessions vs sessionless API auth, account lockout, password reset, remember-me, user groups, multi-tenant client_id, or bootstrapping the first admin credential/API key on a fresh install — in this codebase. Teaches the Ion Auth stack (BE_ fork → package subclasses → config), its extension seams, and the security invariants that must never be regressed — instead of hand-rolling password_verify()/lockout/token logic against Ion Auth's tables directly.
---

# Manager Auth (Ion Auth stack)

> **Prerequisite:** this skill assumes `mgr-code-style` is loaded — invoke it
> before writing any code. It owns naming, typing, PHPDoc, and the comments
> policy; this skill only covers the auth stack.

Never edit the auth stack directly — all Manager behavior lives in thin
subclasses over a CI3 backport of Ion Auth 4 (the CI4 version), layered so
upstream merges stay clean:

```
vendor/ixaya/manager/system/
├── third_party/BE/Ion_auth.php, Ion_auth_model.php  (BE_ fork — upstream-tracked)
│       ↑ extends
├── libraries/MGR_Ion_auth.php                       (library subclass — the code)
├── models/MGR_Ion_auth_model.php                    (model subclass — the code)
│       ↑ extends
├── package/libraries/Ion_auth.php                   (unprefixed alias shim)
├── package/models/Ion_auth_model.php                (unprefixed alias shim)
└── package/config/ion_auth.php                      (config, AUTH_* env keys)
```

Source of truth (only read if something here is insufficient):
- `vendor/ixaya/manager/system/libraries/MGR_Ion_auth.php` — library wrappers
- `vendor/ixaya/manager/system/models/MGR_Ion_auth_model.php` — seams, guards
- `vendor/ixaya/manager/system/package/config/ion_auth.php` — every key below

## Pick your mode first

- **Project mode** — you are in a consuming project and the stack above lives
  under `vendor/ixaya/manager/` — composer-managed, **never edit any of it**
  (the next `composer update` silently reverts you). To change auth behavior:
  1. Config: copy `vendor/.../system/package/config/ion_auth.php` to
     `application/config/ion_auth.php` and edit the copy (or just set the
     `AUTH_*` env keys — most knobs are env-overridable).
  2. Code: edit the project's own `application/libraries/Ion_auth.php` /
     `application/models/Ion_auth_model.php`, or create one extending the
     vendor `MGR_` class — the loader prefers `application/` over the
     package shim:

     ```php
     require MGRPATH . 'libraries/MGR_Ion_auth.php';

     class Ion_auth extends MGR_Ion_auth
     {
         // project overrides here
     }
     ```
- **Framework mode** — you are in the `ixaya/manager` repo itself. Changes go
  in the `MGR_` subclasses or config, never the `BE_` files: a `BE_` edit
  breaks the next upstream merge, so stop and get an explicit operator
  decision if one seems needed. Deliberate-edits inventory and merge
  procedure: `framework/docs/development/auth-upstream.md` (framework repo
  only, not shipped).

Everything below applies to both modes.

## Bootstrap: the first admin credential

A fresh database is seeded (Ion_Auth migration) with one admin user whose
factory password is treated as unusable. The ONLY sanctioned way to obtain the
first working credential is the one-shot CLI claim:

```bash
bin/cli_run.sh manager/tools/claim_admin
# Docker: ./docker_manage.sh -e <instance> exec php bash /var/www/html/bin/cli_run.sh manager/tools/claim_admin
```

It prints the identity and a generated password ONCE, and works only while
the admin row still carries the exact factory hash — after the claim (or any
password change) the gate closes for good and the normal reset flow applies.
Then log in through the normal auth endpoint for an `api_key`, and keep
credentials only in gitignored files. Never bootstrap by inserting into
`user`/`user_key` with raw SQL, and never write the factory password's
plaintext into docs, templates, or code.

## Login: session vs sessionless

`use_sessions()` re-checks session availability at CALL time (not frozen in
the constructor), and can be forced off per request. In sessionless mode
`login()` returns the sanitized user object (password stripped) instead of
`true`, and establishes no session and no cookie:

```php
$this->ion_auth->disable_session(); // model method, reached via the library's __call
$user = $this->ion_auth->login($username, $password);
if ($user !== false) {
    // $user is the object — feed it to the API-key flow below
}
```

- `disable_session(false)` re-enables sessions for the same request.
- Session mode (no `disable_session()`, session library loaded): `login()`
  returns `true`, stores the session, and regenerates the session id.

API endpoints then issue an `X-API-KEY` via `Rest_key_model` — flow and key
lifecycle live in the mgr-rest-controller skill, whose
`references/public-endpoint.md` is the worked login endpoint. A key follows
its user's active state as a session does. The REST controller reads that
user, and stamps its `last_api_date`, through the model (`user()`,
`update_last_api()`), so a project's `extra_where` hook applies to key auth
too and must not depend on a session.

**Uniform failure messaging — the recommended default.** The same response
for every failure cause (wrong password, locked out, already-registered,
unknown email) keeps login, registration and recovery from becoming a
username-enumeration surface. The framework does not impose it: the library
sets distinct internal errors (`login_unsuccessful`, `login_timeout`,
`login_unsuccessful_not_active`) and the endpoint owns the response —
differentiate only deliberately, knowing what it discloses.

## Lockout

Config (`config/ion_auth.php`, all env-overridable):

| Key | Env | Default | Meaning |
|---|---|---|---|
| `trackLoginAttempts` | `AUTH_TRACK_LOGIN_ATTEMPTS` | true | Record failed attempts, enable lockout |
| `trackLoginIpAddress` | `AUTH_TRACK_LOGIN_IP` | true | Scope lockout to the identity+IP PAIR |
| `maximumLoginAttempts` | `AUTH_MAX_LOGIN_ATTEMPTS` | 3 | Attempts within the window before lockout |
| `lockoutTime` | `AUTH_LOCKOUT_TIME` | 600 | Window seconds; lockout auto-expires |

`trackLoginIpAddress` is NOT IP-only tracking: attempts are always keyed on
the identity, and the flag additionally requires the same IP — it only
narrows lockout (a shared office IP cannot lock out a team; an attacker can
lock a username only per-IP). Lockout expires on its own after
`lockoutTime`; `clear_login_attempts()` is not needed (and purges expired
attempt rows table-wide by design).

## Password reset

**Issuance.** `forgotten_password($identity)` returns an array carrying the
plaintext `selector.validator` code for you to deliver — it also carries
`email`/`subject` for the default mailer, but the delivery channel is the
project's. The DB stores the selector plus the HASHED validator, never the
plaintext; that plaintext must never be logged or returned in a response.

**Links.** Build the delivered link with `secure_url()` from the configured
`CF_HOST`: an absolute `https://` URL, one host on web and CLI alike. With
`CF_HOST` unset the link comes out root-relative and cannot be opened from a
mail client.

**Redemption.** `reset_password_with_code()` is THE way — atomic, and the
identity comes from the code's own user row, never from the caller:

```php
$ok = $this->ion_auth->reset_password_with_code($code, $new_password);
```

- Single-use by construction: setting the password nulls
  `forgotten_password_code`/`_time`, and validation requires a non-null code.
- Expired codes are cleared by the check itself.
- The lingering `forgotten_password_selector` is a deliberate trace that a
  code was issued; it is cleared on the user's next successful login.
- The raw `reset_password($identity, $new)` does NOT validate the code — if
  raw methods are used, `forgotten_password_check($code)` must succeed first
  and the identity must come from the user object it returns, never from
  request input. **Never expose a reset path reachable with an identity
  alone.**

## Password change

A signed-in user changes their own password through
`change_password($identity, $old, $new)`, which verifies the current
password; never by passing `password` to `update()` from a self-service
endpoint, which needs no proof of the old one. The sample's
`Profile::password_post()` (`/auth/api/profile/password`: `old_password`,
`password`) is the worked endpoint:

- Both fields must be non-empty strings (the parameters are typed `string`);
  else 400, with no attempt counted.
- The identity comes from the caller's own user row, never from request
  input, so the counter is the one `login()` uses (per identity+IP pair at
  the default `trackLoginIpAddress`).
- `change_password()` neither checks nor counts attempts; the endpoint does.
  It checks `is_max_login_attempts_exceeded()` first (429, so no hashing
  while locked out), counts a `false` with `increase_login_attempts()` (403)
  and calls `clear_login_attempts()` on success. A `false` does not say
  whether the password was wrong or the write failed; both count.
- Declare the current-password field in the endpoint's `log_protect` (the
  sample does for `old_password`); the global `REST_LOGS_PARAMS_PROTECTED` is
  for names every endpoint shares.
- Setting the password clears the user's remember and forgotten-password
  codes. It does not revoke the user's API keys.

## Tenancy: client_id lifecycle

For multi-tenant projects the framework manages the `client_id` session key
end-to-end. Opt in by adding the column to the identity extra columns:

```
AUTH_IDENTITY_EXTRA_COLUMNS=first_name,last_name,image_url,client_id
```

- **Written on login:** the model's `set_session()` override mirrors the user
  row. `property_exists` semantics matter: a SELECTED but empty/null
  `client_id` column PURGES any stale session value (back-to-back logins keep
  the session data, so a stale tenant id would otherwise survive); a column
  that was never selected leaves the key alone, so legacy projects that write
  `client_id` themselves stay compatible.
- **Read:** `$this->ion_auth->get_client_id(): ?int` — null in sessionless
  mode or when unset.
- **Cleared:** on logout (session destroyed) and on the deactivation recheck
  (`recheck_session_unset_keys()`, see seams below).

## Extension seams

Override these in your subclass layer (project mode: the `application/` copy;
framework mode: the `MGR_` classes) instead of copying upstream method bodies:

- `login_select_columns(): string` — columns fetched by `login()`; the
  subclass appends `identityExtraColumns` from config.
- `users_groups_select_columns(): string` — columns for `get_users_groups()`;
  the subclass appends `groups.level` (the REST controller's `logged_in_level`
  depends on it).
- `recheck_session_unset_keys(): array` — session keys removed when the
  periodic recheck finds the user deactivated. The vendor default MIRRORS
  every key `set_session()` stores — if you override one, keep the other in
  sync (both methods carry reciprocal comments). The subclass appends
  `client_id`.
- `set_session(\stdClass $user): bool` — call `parent::set_session()` first
  (its `false` return is the sessionless-mode guard), then add your own
  session keys; the `client_id` mirror above is the pattern to copy.
- `register_conflict(string $identity, string $email): ?string` and
  `update_conflict(?\stdClass $user, array $data): ?string` — the error key
  that blocks `register()`/`update()`, or `null` to proceed. The subclass
  checks identity and email; `update_conflict()` excludes the user's own row,
  so changing only the capitalization of one's own identity succeeds. Its
  lookups fire no `extra_where` hook: the unique keys are global, so a
  tenant-scoped check would pass rows the database then rejects.
- `register_reserved_columns(): array` — the `user` columns `register()`
  drops from `$additionalData` (see "Registration and group membership").
  Extend it with `[...parent::register_reserved_columns(), …]`.

## Identity comparison semantics

`user.username`, `user.email` and `login_attempt.login` are case-insensitive
columns (accent-sensitive under the recommended collation); `username` and
`email` each carry a unique key. Every plain `=` on them — login, the
duplicate checks, lockout, remember-me and password reset — matches case
variants with no PHP lowercasing, and stored case is kept. Do not lowercase
identities in PHP or add `LOWER()` to these lookups; it duplicates the
column's semantics and defeats its index.

Config-sourced column or table names concatenated into SQL must pass
`mgr_is_sql_identifier()` (see mgr-helpers-libraries); the subclass select
builders assert it and throw `InvalidArgumentException`.
A query that joins `user` to a stored login value takes the identity column
from `$this->ion_auth->get_identity_column()`, never a literal `user.email`.
Application code outside the library reads Ion Auth settings through library
methods, never `config_read('ion_auth')` keys, so one grep for the method
finds every consumer when the library changes.

Library conveniences with session fallback: `user()`, `in_group()`,
`is_admin()`, `get_users_groups()`, `add_to_group()`, `add_to_group_by_name()` —
all take an optional user id and fall back to the session user (empty
chainable result / 0 when there is no user). Note `is_admin($id)` answers "is
user X in the admin group", NOT "is the caller an admin" — combine with
`logged_in()` for caller authz.

## Registration and group membership

`register()` drops the columns the model owns (`id`, `activation_*`,
`forgotten_password_*`, `remember_*`, `last_login`, `last_api_date`,
`last_api_os`) from `$additionalData`, with an `error` log line naming the
keys, and stores any other key matching a `user` column: build
`$additionalData` from fields the endpoint chose, never from request input
whole. `$identity` is the value of the identity column
(`get_identity_column()`) and overwrites that key in `$additionalData`; read
it from the request by that column, not a fixed field such as `email`. The
`user` table requires a unique `username` whatever the identity column is: a
project that sets `identity` to another column decides how `username` is
filled (its own field, a derived value, or a migration that relaxes it).

`add_to_group()` adds only ids that pass `mgr_validate_id()` and name an
existing group, and skips a group the user already holds. A refusal logs at
`error`, a skip at `debug`, and neither counts toward the returned number, so
a caller that needs every id added compares the count with the distinct ids
it passed. The database backs this with a unique key on `(user_id,
group_id)` and foreign keys to `user.id` and `group.id`: write memberships
only through the model's group methods, and delete users and groups only
through `delete_user()`/`delete_group()`, which remove memberships first.

`add_to_group_by_name($group_name, $user_id)` adds a user to a group by name,
not a hard-coded id: 1 when added, 0 (with an `error` log line) for a name no
group carries. It only adds: `register()` called without `$groups` already
puts the user in `defaultGroup` (`members`), so adding `'admin'` afterwards
leaves the user in both. To create a user in one group, pass its id in
`register()`'s `$groups`.

## DO NOT REGRESS — security invariants

These are correct on purpose; a cleanup or "simplification" must never remove
them:

1. **Uniform hash cost.** The model subclass sets `useRoleBasedHashing =
   false` and forces an empty identity in `get_hash_parameters()` — every user
   hashes at the same cost, so timing cannot reveal admin status. The
   `bcryptAdminCost`/`argon2AdminParams` config keys exist only so enabling
   the flag doesn't fatal.
2. **Selector/validator token design** (activation, forgotten-password,
   remember-me): the validator is stored HASHED in the DB; the plaintext
   `selector.validator` code exists only in the cookie/URL. Never store or log
   the plaintext, never compare codes with anything but the hashed validator
   check.
3. **Session regeneration**: login regenerates the session id; logout destroys
   and regenerates. Fixation protection — do not remove either.
4. **Exactly one KDF op per failed login.** Absent user → one dummy hash;
   existing user + wrong password → one `verify_password()`; locked-out → ZERO
   hashing (lockout is already disclosed by its distinct error, and hashing
   there would be a CPU-amplification vector). Failure timing must not reveal
   whether a username exists — do not add, move, or "restore" a hash call in
   `login()`'s failure paths. A password change keeps the same costs: one
   `verify_password()` per wrong current password, zero while locked out.
