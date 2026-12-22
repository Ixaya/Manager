---
title: Live probes
description: "Verify a behavioral change against a running instance with a throwaway controller in a gitignored module, called with a real API key."
lang: en
nav_label: Live probes
order: 11
group: guides
---

# Live probes

Reading a diff confirms the code looks right; it does not confirm it runs right against a real database, a
real authenticated request and the live session driver. A probe is a disposable controller that runs one
check against the running stack and answers in a response body: the named values it found, plus a message
stating what passing looks like.

## When to use this

Probe when behavior changed: comparison semantics, a type or a cast, anything touching authentication, the
database, session state, or SQL that has to run on more than one engine.

Do not probe a string or comment change — a grep settles those. Do not keep a probe as a permanent check
either: once a check must run every time, unconditionally, it belongs in the integration suite under
`tests/unit/`, which boots the whole framework against the instance's normal database.
`sample/docs/development/testing.md` holds the suite's conventions and base classes.

## Steps

### 1. Confirm the probes module is excluded from build contexts

The image build copies `application/`, and the build context is governed by `.dockerignore`, not version
control. Without an exclusion line, every image built from the tree ships your probes, production included.
The line must also come after the `!application/` allow rule, because the last match wins:

```bash
grep -qx 'application/modules/probes/' .dockerignore || cat >> .dockerignore <<'EOF'

# Local-only probes module (gitignored) — must never enter a build context
application/modules/probes/
EOF
```

Run it from the directory that holds the `.dockerignore` — the project root; in the framework repository,
`sample/`. The scaffold already carries the line, so it is a no-op there.

### 2. Paste the shared base class once per repository

`application/modules/probes/controllers/api/Test_probe.php` is an abstract class extending
`APP_Rest_Controller`. It carries what every probe needs: `require_auth()`, which answers 401 unless real key
authentication ran; `read_prop()` and `call_method()` for protected and private members; `method_source()`,
which returns `file`, `lines` and `src` for a method as loaded at runtime; `capture_errors()`, which runs a
callable and collects everything it emitted, including what `error_reporting` masks; and
`make_test_user()`/`make_active_user()` for throwaway accounts.

The base cannot live in the package: it extends the application-level controller, so it is pasted into the
project and ignored by version control.

### 3. Write one controller per area, one method per check

Name the controller after what you are verifying (`Auth_security`, `Billing_sync`) and the method after the
specific check (`lockout_get()`, `soft_delete_get()`), so every check re-tests in isolation. An `all_get()`
aggregator is fine, but a check that can die hard — `show_error()` or `exit()`, which no catch block sees —
gets its own endpoint, so one fatal cannot block the rest.

A probe may mix static checks (read the live source with `file_get_contents`/`preg_match`, reflect a class)
with runtime checks (real queries, real library calls); the static half is what tells you the container holds
your tree rather than a baked copy.

Every controller file that extends the base needs its own require, because controller files in one module do
not share an autoload path:

```php
require_once __DIR__ . '/Test_probe.php';
```

Nothing under `application/modules/probes/` is committed, so leave the controller in place; it is cheap to
re-run when the same area changes again.

### 4. Log in for a real key and call the probe

Do not set `$this->methods['*']['auth_override'] = 'none'` on a probe. That skips the exact machinery every
real endpoint runs through — the key check in `MGR_Rest_Controller`, `process_api_user()` and the `_remap()`
gate — so a bypassing probe can pass while the authenticated path is broken. Log in through the normal auth
endpoint instead, and send the key:

```bash
BASE_URL="http://localhost:<HTTP_PORT>"

KEY=$(curl -s -X POST "$BASE_URL/auth/api/login" \
  -d "username=<user>&password=<pass>" \
  | python3 -c "import sys,json;print(json.load(sys.stdin)['response']['api_key'])")

curl -s -H "X-API-KEY: $KEY" "$BASE_URL/probes/api/<controller>/<item>"
```

The login response carries the key at `response.api_key`. On a fresh database the first credential comes from
`manager/tools/claim_admin`, run through `docker_manage.sh`; `/docs/guides/auth` has that sequence.

Real authentication is also the only way to observe request-scoped state: the caller's level, and the
timezone side effects of `process_api_user()`.

### 5. Confirm the keyless request is refused

```bash
curl -s -o /dev/null -w "%{http_code}\n" "$BASE_URL/probes/api/<controller>/<item>"
```

That prints `401` or `403`. Any other status means the controller still bypasses the gate somewhere, and a
passing keyed call proves nothing.

### 6. Flip a switch that ships off, then revert it

A class property that gates behavior — `$api_only` is one — has no per-request toggle and defaults off in
every shipped project. To test the enabled path, change it in the tracked subclass that carries it
(`application/core/MY_Exceptions.php` is an example), comment the change as temporary, run the probe, then
revert and confirm `git diff` shows nothing. A leftover flip ships the wrong default to every project that
copies the file.

### 7. Keep comparison numbers on the framework's own API

A probe that compares implementations, drivers or configurations, and whose numbers will be cited, has to
drive the framework's own layer — a model, a REST endpoint, a CLI command — never a raw client connection,
which measures the client library instead. A raw call is fine for isolating why a number looks the way it
does, in its own labeled section, never the same table. State which layer produced every number.

### 8. Tear down with every profile you used

```bash
./docker_manage.sh -e <instance> -b [-m] --profile <db> down -v
```

A profile left off the command belongs to a different compose project, so its containers and volumes stay
behind. Test once per group of changes, after all are written, and keep the stack up.

## How to check it works

- The keyless request prints `401` or `403`; the keyed request returns a body.
- The probe's `message` states what passing looks like, and the booleans next to it are the evidence.
- An empty `captured` array from `capture_errors()` means the callable raised nothing at all, deprecations
  included; a non-empty one names the message and its file.
- `method_source()` returning your edited text proves the running container holds your tree; an empty result
  against a file you just edited means the bind did not take.
- If a login fails or a 500 appears that no probe explains, run `manager/tools/plan` and look in the
  application log for a missing table (`api_log` is the common one) before believing the probe result: a
  credential file still reads fine after the database beneath it was reset.

<!-- verify: no probe was executed for this page; this environment has no PHP and no Docker daemon. The
response shapes above are read from the probe base class and from system/core/MGR_Rest_Controller.php, not
captured from a run. -->

## Common errors

| What you see | Why | What to change |
|---|---|---|
| `Class "Test_probe" not found` | The controller extends the base without requiring the file first | Add `require_once __DIR__ . '/Test_probe.php';` |
| The probe passes but the real endpoint fails | Authentication was bypassed on the probe | Log in for a real `X-API-KEY` and drop the override |
| Later checks in the same request see corrupted state | A probe mutated the loaded library instance, which one request shares | Corrupt a fresh instance instead of the loaded one |
| A probe answers 404 | The module is not on the bind mount, or the route names a file that is not there | `docker inspect <instance>-php-1 --format '{{json .Mounts}}'`, then check the path under `application/modules/probes/controllers/api/` |
| A login that used to work now fails | The database was reset after the account was claimed | `manager/tools/plan`, then re-bootstrap the account |
| A 500 with every log channel empty | The failure precedes logger initialization, so nothing can record it | Reproduce the path from a CLI script that reports true fatals through a shutdown handler |
| Images built from the tree carry the probes | `.dockerignore` lost the exclusion line | Re-run the guard command from step 1 |

## Next

- `/docs/guides/auth` — the login, session and API-key flow a probe depends on.
- `/docs/guides/rest-endpoints` — the response envelope and method conventions a probe imitates.
- Repository: `sample/docs/development/testing.md` for the suite's base classes and conventions.
