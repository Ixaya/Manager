---
title: "Authentication, sessions and API keys"
description: "Login, the first admin credential, sessionless sign-in that returns a key, password reset by single-use code, and the invariants a cleanup must not remove."
lang: en
nav_label: "Authentication"
order: 1
group: guides
minutes: 22
---

# Authentication, sessions and API keys

One library owns login, sessionless authentication, lockout, password recovery and group membership, and the only
supported way to change its behaviour is a thin subclass in your project, never an edit to the files the package
ships.

## When to use this

Use it when you need a login, a logout, an API key issued to a client, a password reset, a password change, group
membership, or the first credential on a fresh install. Read it before end-to-end testing too: obtaining a
credential and calling an endpoint with a real key both start here, and a request rejected for a missing key is
the framework refusing an anonymous call, not evidence that authentication works.

## Steps

### Claim the first admin credential

A fresh database is seeded with one admin whose factory password is treated as unusable. The only sanctioned way
to get a working credential is the one-shot command:

```bash
bin/cli_run.sh manager/tools/claim_admin
```

It prints an identity and a generated password **once**, and works only while the admin row still carries the
exact factory hash. After the claim, or after any password change, that gate closes for good and the normal
recovery flow applies. Put the result in a gitignored file.

Never bootstrap by inserting into the user or key tables with raw SQL, and never copy the factory password's
plaintext into a document, a template or code.

### Choose session or sessionless login

```php
$this->ion_auth->disable_session();                 // sessionless: no session, no cookie
$user = $this->ion_auth->login($username, $password);

if ($user !== false) {
    // sessionless: $user is the user object, password already stripped
    // session mode: login() answered true and the session holds the identity
}
```

Sessions are re-checked at call time, so `disable_session()` works per request and `disable_session(false)`
restores them for the rest of it. In session mode `login()` returns `true`, stores the session and regenerates
the session id; in sessionless mode it returns the sanitized user object and establishes nothing.

An API endpoint needs the second form, then issues a key.

### Issue an API key after a successful login

```php
$this->load->model('rest_key_model');
$key = $this->rest_key_model->get_user_key($user_id, $device_uuid);   // newest usable key, or a new one

if (empty($key)) {
    $key = $this->rest_key_model->add_key(['user_id' => $user_id], $level, true, $device_uuid);
}
```

Never write to the key table directly. The model also owns the rest of the lifecycle: `regenerate_key($old)`
issues a new key to the same user and device at the old level and suspends the old one, `suspend_key()`,
`set_key_level()`, `delete_key()` and `delete_user_key()` are the others.

A key follows its user's state the way a session does. It answers as unknown while its level is `0` or its
activated column is `0`, while its user is deactivated, and once the user row is gone. Reactivating a user
restores a key that was never deleted — which is also why cutting a user off means deactivating them, not
suspending a key: the login flow issues a fresh one to anyone who can still sign in.

### Answer every login failure the same way

The library sets distinct internal reasons — wrong password, locked out, already registered, unknown identity —
and leaves the response to the endpoint. Keeping one response for all of them is what stops a login, a
registration and a recovery form from becoming a username-enumeration surface. Differentiate only when you have
decided what the difference discloses.

### Recover a password with a single-use code

```php
$result = $this->ion_auth->forgotten_password($identity);
// $result carries the plaintext selector.validator code, plus email and subject for the default mailer
```

Only the selector and the **hashed** validator are stored. The plaintext exists to be delivered and nothing else:
never log it, never return it in a response.

Build the delivered link with `secure_url()`, which produces an absolute `https://` URL from the configured host.
Without that host the link comes out root-relative and cannot be opened from a mail client.

Redemption is one call, and the identity comes from the code's own user row, never from the request:

```php
$ok = $this->ion_auth->reset_password_with_code($code, $new_password);
```

It is single-use by construction: setting the password clears the stored code, and validation requires one. An
expired code is cleared by the check itself. There is a raw `reset_password($identity, $new)` that does **not**
validate a code — if you use it, `forgotten_password_check($code)` must succeed first and the identity must come
from the returned user object. A reset path reachable with an identity alone is a takeover, not a shortcut.

### Change a signed-in user's password

```php
$ok = $this->ion_auth->change_password($identity, $old_password, $new_password);
```

It verifies the current password, so a self-service endpoint must never pass `password` to `update()` instead — that
path needs no proof of the old one. The shipped endpoint `/auth/api/profile/password` is the pattern: both fields
required, else `400` with no attempt counted; the identity taken from the caller's own row, never from the request;
`is_max_login_attempts_exceeded()` checked first and answered `429` so nothing is hashed while locked out; a
`false` counted with `increase_login_attempts()` and answered `403`; `clear_login_attempts()` on success.

`change_password()` neither checks nor counts attempts — the endpoint does. Declare the current-password field in
the endpoint's `log_protect`, so the request log keeps the name and drops the value.

Setting a password clears the user's remember and recovery codes. It does not revoke the API keys.

### Manage groups without touching the join table

```php
$this->ion_auth->add_to_group($group_id, $user_id);        // validated id, existing group, no duplicate
$this->ion_auth->add_to_group_by_name('admin', $user_id);  // 1 added, 0 when no group carries that name
```

Only ids that pass `mgr_validate_id()` and name an existing group are added, and a group the user already holds is
skipped — a refusal logs at `error`, a skip at `debug`, and neither counts in the returned number. The database
backs this with a unique key on the pair and foreign keys to both tables, so memberships are written through these
methods and users and groups are deleted through `delete_user()` / `delete_group()`, which remove memberships
first.

`register()` already puts a new user in the default group (`members`) when no groups are passed; adding `admin`
afterwards leaves the user in both. To create a user in exactly one group, pass that group's id to `register()`.

`register()` also drops the columns the model owns — the id, activation, recovery, remember and last-login
columns — and stores any other key that matches a column. Build that extra data from the fields the endpoint
chose, never from the request body whole.

### Configure lockout, and leave it on

| Key (config `ion_auth.php`) | Environment value | Default | Meaning |
|---|---|---|---|
| `trackLoginAttempts` | `AUTH_TRACK_LOGIN_ATTEMPTS` | `true` | record failed attempts, enable lockout |
| `trackLoginIpAddress` | `AUTH_TRACK_LOGIN_IP` | `true` | also require the same address |
| `maximumLoginAttempts` | `AUTH_MAX_LOGIN_ATTEMPTS` | `3` | attempts inside the window |
| `lockoutTime` | `AUTH_LOCKOUT_TIME` | `600` | window in seconds; the lockout expires on its own |

The address flag is not address-only tracking: attempts are always keyed on the identity, and the flag adds the
address, which narrows a lockout rather than widening it. A shared office address cannot lock out a team, and an
attacker can lock a username only per address. Lockout expires by itself; there is no call to make.

### Change behaviour by subclassing, not by editing

The stack is layered so that package updates stay possible, and every file of it is managed by the package:
`system/third_party/` holds the upstream-tracking base, `system/libraries/MGR_Ion_auth.php` and
`system/models/MGR_Ion_auth_model.php` are the framework's own subclasses, and `system/package/` holds the
unprefixed aliases and the config.

To change something in a project:

1. **Configuration** — copy `system/package/config/ion_auth.php` to `application/config/ion_auth.php` and edit the
   copy, or set the environment values, which cover most of the knobs.
2. **Behaviour** — edit the project's own `application/libraries/Ion_auth.php` or
   `application/models/Ion_auth_model.php`, or create one that extends the `MGR_` class; the loader prefers the
   project copy.

The seams meant for this are `login_select_columns()`, `users_groups_select_columns()`,
`recheck_session_unset_keys()`, `set_session()`, `register_conflict()`, `update_conflict()` and
`register_reserved_columns()`. Copying an upstream method body to change one line is how a security fix stops
arriving.

### Multi-tenant projects

Add the tenant column to the identity extra columns and the library manages the session value end to end:

```
AUTH_IDENTITY_EXTRA_COLUMNS=first_name,last_name,image_url,client_id
```

The value is mirrored from the user row on login, readable with `$this->ion_auth->get_client_id()` — `null` in
sessionless mode — and cleared on logout and when the periodic recheck finds the user deactivated. A selected but
empty column purges a stale value; a column that was never selected leaves it alone, which keeps projects that
write it themselves compatible.

### Do not regress these four invariants

They are deliberate, and a "cleanup" that removes one is a vulnerability:

1. **Uniform hash cost.** Every user hashes at the same cost, so timing cannot reveal admin status. The
   admin-cost configuration keys exist only so enabling that flag does not fatal.
2. **Hashed validators.** Activation, recovery and remember-me codes store the validator hashed; the plaintext
   pair exists only in the cookie or the URL. Never store or log it, and never compare anything but the hashed
   check.
3. **Session regeneration.** Login regenerates the session id; logout destroys and regenerates. That is the
   fixation protection.
4. **Exactly one key-derivation operation per failed login.** An absent user costs one dummy hash, an existing
   user with a wrong password one verification, a locked-out account zero — the lockout is already disclosed by
   its own reason, and hashing there would be a CPU amplification vector. Do not add, move or "restore" a hash
   call in a failure path.

## How to check it works

1. **The first credential.** Run `manager/tools/claim_admin` on a fresh database: it must print an identity and a
   password, and refuse a second time. A second run failing is the gate working, not a defect.
2. **The key you issue.** Log in through the login endpoint, take the `api_key` from the response, and call an
   authenticated endpoint with it: `200`. Call the same endpoint without the header and the key check rejects it
   with `403` and `{"status":false,"error":"Invalid API key "}` — the trailing space is the empty key on the
   language line's `%s`. A `401` here instead would mean the controller declares a group or level gate, since that
   gate answers `401` with `{"status":0,"message":"..."}`. Then deactivate the
   user and repeat — the same key must now be refused, because the key follows the user.
3. **The lockout.** Fail the password `AUTH_MAX_LOGIN_ATTEMPTS` times and confirm the next answer is the
   locked-out one; wait out `AUTH_LOCKOUT_TIME` and confirm login works again with no intervention.
4. **The reset code.** Request a reset, take the code from wherever your delivery channel put it, redeem it once —
   and confirm a second redemption of the same code fails.
5. **The uniform failure.** Ask for a login with an unknown identity and with a wrong password: the response must
   be the same shape and the same text.

## Common errors

| What you see | Why it happens | What to change |
|---|---|---|
| `claim_admin` refuses to run | the factory hash is already gone | use the normal recovery flow; the gate does not reopen |
| a login endpoint sets a cookie it should not | sessions were never disabled | call `disable_session()` before `login()` |
| login returns `true` and there is no user object | session mode was left on | disable the session for the sessionless path |
| a valid key is refused after a key rotation | the old key was suspended, not migrated | hand the client the new key from `regenerate_key()` |
| a password reset works with an email and no code | the raw reset call was used | redeem with `reset_password_with_code()` only |
| a recovery link cannot be opened from a mail client | the host is unset, so the URL is root-relative | configure the host used by `secure_url()` |
| a password change accepts the wrong current password | `password` was passed to `update()` | use `change_password()` |
| attempts are not counted on a change endpoint | the library counts nothing there | count `false` in the endpoint and check the limit first |
| a suspended key comes back after `set_key_level()` | the activated flag is still `0` | reactivate, or issue a new key |
| a project update silently reverted an auth fix | a package file was edited | move the change to the project subclass or the config copy |
| a lockout hits an entire team | the flag was read as address-only tracking | leave `AUTH_TRACK_LOGIN_IP` on; attempts are keyed on the identity |

## Next

[REST endpoints](/docs/guides/rest-endpoints) is where the key is checked and where the group gate lives.
[API practices](/docs/guides/api-practices) covers what an authenticated endpoint still must not expose, and
[use case: an API with token authorization](/docs/use-cases/token-api) assembles the whole flow. The library's own
seams are documented beside the code in `system/libraries/MGR_Ion_auth.php` and `system/models/MGR_Ion_auth_model.php`,
with every configuration key in `system/package/config/ion_auth.php`.
