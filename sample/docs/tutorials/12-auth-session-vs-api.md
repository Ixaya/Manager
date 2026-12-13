# Login, session and the sessionless API

One password, two entries: a page that keeps a session and an API that keeps
nothing. Then the three states that decide whether a login is answered at all —
lockout, the reset code, and the account that was never activated.

This assumes `06-users-and-groups.md` (a user in a group) and
`04-first-endpoint.md` (a key in `X-API-KEY`). Everything here runs against the
same database those two left behind.

## When you need which one

Three questions decide it, and they are not taste:

| Your caller | What it holds | Base class |
|---|---|---|
| A browser loading pages | a session cookie | `MY_Controller` with `$session_enabled = true` |
| A script, a mobile app, another service | an `X-API-KEY` header | `APP_Rest_Controller` |
| A scheduler or an operator | nothing — it is you | `APP_Cli_Controller` |

A session is state the *server* keeps for a *browser*; an API key is a
credential the *caller* keeps. Mixing them is how an endpoint ends up
authenticated "sometimes": a page that answers for a cookie cannot be called by
a script, and an endpoint that reads the session is a cross-site request forgery
waiting for a form.

`ion_auth` has one `login()` and two outcomes, decided by the caller:

- **Session mode** (session library loaded, nothing disabled): `login()` returns
  `true`, stores the session, and regenerates the session id.
- **Sessionless mode** (`disable_session()` first): `login()` returns the
  sanitized user object and establishes no session and no cookie — which is what
  an API needs in order to turn a password into a key.

## 1. One account, and its password printed once

Seed the account the way the framework bootstraps its own admin: generate the
password in the command and print it a single time.

`application/modules/auth/controllers/Seed_user.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Creates one activated account — or re-issues its password when it already
 * exists — and prints the password once, like claim_admin does.
 */
class Seed_user extends APP_Cli_Controller
{
	public function run(string $identity = 'tutorial@example.test'): void
	{
		$this->load->library('ion_auth');

		$password = bin2hex(random_bytes(8));

		$existing = $this->ion_auth->where('username', $identity)->users()->row();
		$user_id = isset($existing->id) ? (int) $existing->id : 0;

		if ($user_id > 0) {
			$saved = $this->ion_auth->update($user_id, ['password' => $password]);
			$created = false;
		} else {
			$saved = $this->ion_auth->register(
				$identity,
				$password,
				$identity,
				['first_name' => 'Tutorial'],
				[(int) GROUP_MEMBER_ID]
			);
			$created = true;
			$user_id = (int) $saved;
		}

		if ($saved === false || $user_id === 0) {
			fwrite(STDERR, 'User not saved: ' . strip_tags((string) $this->ion_auth->errors()) . PHP_EOL);
			exit(1);
		}

		$this->ion_auth->activate($user_id);

		echo 'user_id=' . $user_id . PHP_EOL;
		echo 'created=' . ($created ? 'true' : 'false') . PHP_EOL;
		echo 'password=' . $password . PHP_EOL;
	}
}
```

```bash
bash bin/cli_run.sh auth/seed_user/run
```

```text
user_id=2
created=false
password=<16 hex characters>
```

`created=false` is the second run of the same command: the identity exists, so
the password is re-issued instead of failing. That `activate()` on the line
before the output is not decoration — the scaffold ships
`AUTH_MANUAL_ACTIVATION=true`, so a fresh account is inactive and every login
against it answers the same "incorrect" as a wrong password.

## 2. The page: a session, and a cookie that proves it

A web controller is a web controller — the session is one property, set before
`parent::__construct()`:

`application/modules/auth/controllers/Web_login.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Session login for a web page: the counterpart of /auth/api/login.
 *
 * The API endpoint disables the session and returns an api_key; this one keeps
 * the session, so the browser leaves with a session cookie and nothing else.
 */
class Web_login extends MY_Controller
{
	protected bool $session_enabled = true;

	public function __construct()
	{
		parent::__construct();

		$this->load->library('ion_auth');
	}

	public function whoami(): void
	{
		$this->output->set_content_type('application/json');
		$this->output->set_output(json_encode([
			'status'    => 1,
			'logged_in' => $this->ion_auth->logged_in(),
			'user_id'   => $this->ion_auth->get_user_id(),
		]));
	}

	public function index(): void
	{
		$username = (string) $this->input->post('username');
		$password = (string) $this->input->post('password');

		$this->output->set_content_type('application/json');

		if ($username === '' || $password === '') {
			$this->output->set_status_header(400);
			$this->output->set_output(json_encode(['status' => 0, 'message' => 'Username/password required.']));
			return;
		}

		$result = $this->ion_auth->login($username, $password);

		if ($result === false) {
			$this->output->set_status_header(401);
			$this->output->set_output(json_encode(['status' => 0, 'message' => 'Username/password incorrect.']));
			return;
		}

		$this->output->set_output(json_encode([
			'status'   => 1,
			'message'  => 'Session created.',
			'response' => [
				'logged_in' => $this->ion_auth->logged_in(),
				'user_id'   => $this->ion_auth->get_user_id(),
				'has_api_key' => false,
			],
		]));
	}
}
```

`whoami()` is the smallest possible check of a session: it asks the server who
you are and answers nothing else. The next tutorial adds `logout()` and the
tenant field to this same file.

Log in and keep the cookie in a jar:

```bash
curl -sS -i -c /tmp/jar.txt -X POST \
  --data-urlencode 'username=tutorial@example.test' \
  --data-urlencode "password=$PASS" \
  http://127.0.0.1:8000/auth/web_login
```

```text
HTTP/1.1 200 OK
Host: 127.0.0.1:8000
Date: Sun, 13 Dec 2026 07:38:10 GMT
Connection: close
Expires: Thu, 19 Nov 1981 08:52:00 GMT
Cache-Control: no-store, no-cache, must-revalidate
Pragma: no-cache
Set-Cookie: ci_sessions=<32 hex characters>; expires=Sun, 13 Dec 2026 09:38:10 GMT; Max-Age=7200; path=/; HttpOnly; SameSite=Lax
Content-Type: application/json; charset=UTF-8

{"status":1,"message":"Session created.","response":{"logged_in":true,"user_id":2,"has_api_key":false}}
```

The cookie is the session: the id is random per login, `HttpOnly` keeps it away
from scripts, and `Max-Age` is `CF_SESS_EXPIRATION`. Now the same question with
the jar and without it:

```bash
curl -sS -b /tmp/jar.txt http://127.0.0.1:8000/auth/web_login/whoami
```

```text
{"status":1,"logged_in":true,"user_id":2}
```

```bash
curl -sS http://127.0.0.1:8000/auth/web_login/whoami
```

```text
{"status":1,"logged_in":false,"user_id":null}
```

Nothing in the second request identified anybody, and the endpoint did not
invent one. That is the whole difference: a session is a lookup on a cookie the
server issued.

## 3. The API: a key, and no cookie at all

The scaffold's `application/modules/auth/controllers/api/Login.php` does one
thing differently, and it is one line — `disable_session()` before `login()`:

```php
$this->ion_auth->disable_session();
$result = $this->ion_auth->login($username, $password);

if ($result != false) {
	$response = $this->_processResponse(objAcc: $result, device_uuid: $device_uuid);
	$this->response($response, REST_Controller::HTTP_OK);
}

$this->response(['status' => 0, 'message' => "Username/password incorrect"], REST_Controller::HTTP_UNAUTHORIZED);
```

The same credentials, over the API:

```bash
curl -sS -i -X POST \
  --data-urlencode 'username=tutorial@example.test' \
  --data-urlencode "password=$PASS" \
  http://127.0.0.1:8000/auth/api/login
```

```text
HTTP/1.1 200 OK
Host: 127.0.0.1:8000
Date: Sun, 13 Dec 2026 07:38:10 GMT
Connection: close
Content-Type: application/json; charset=utf-8

{"status":1,"response":{"profile":{"username":"tutorial@example.test","email":"tutorial@example.test","id":"2","first_name":"Tutorial","last_name":null,"image_url":null},"api_key":"<40 hex characters>","device_uuid":null}}
```

No `Set-Cookie` anywhere in those headers. That is not a detail of this
endpoint: it is what makes it callable from a script that has no cookie jar, and
it is why the response carries a key instead. The key has the user's lifecycle —
deactivate the user and the key stops working — and the REST controller stamps
`last_api_date` through the model, so a project's `extra_where` hook applies
here exactly as it does to a session login.

The key opens the API:

```bash
curl -sS -H "X-API-KEY: $KEY" -H 'Accept: application/json' \
  http://127.0.0.1:8000/auth/api/profile
```

```text
{"status":1,"message":"Profile retrieved successfully.","response":{"profile":{"id":"2","email":"tutorial@example.test","first_name":"Tutorial","last_name":null,"username":"tutorial@example.test","company":null,"phone":null,"status":"1","user_group":{"id":"2","name":"members","description":"General User","level":"1"},"ip_address":"0.0.0.0","image_url":null,"last_update":"2026-12-13 01:38:10.145295-06"}}}
```

and the cookie does not:

```bash
curl -sS -i -b /tmp/jar.txt -H 'Accept: application/json' \
  http://127.0.0.1:8000/auth/api/profile
```

```text
HTTP/1.1 401 Unauthorized
Host: 127.0.0.1:8000
Date: Sun, 13 Dec 2026 07:38:18 GMT
Connection: close
Content-Type: application/json; charset=utf-8

{"status":0,"message":"User level not authorized"}
```

A valid session, refused with `401` — and the message names the reason without
naming the key. `Profile` declares `group_methods['*']['level'] = LEVEL_MEMBER`,
so every action is behind a minimum level; a caller nobody identified carries
level `0`, the gate compares `0 < 1` and answers before the action runs. It
fails closed, which is why a key-less call to a gated endpoint never reaches the
"Invalid API key" message: the gate stops it first. Keep that in mind when you
read a `401` from this framework — it means "the caller's database-backed level
does not satisfy this action", which is a different failure from "identified,
not allowed" (`403` from the key check) and from a group gate's own message.

## How to check it

One command decides whether your two entries are really two. Send both requests
and compare the headers:

```bash
curl -sS -D - -o /dev/null -X POST \
  --data-urlencode 'username=tutorial@example.test' \
  --data-urlencode "password=$PASS" \
  http://127.0.0.1:8000/auth/api/login | grep -ci '^set-cookie:'
```

```text
0
```

`0` is the pass condition. A `1` here means something loaded the session library
behind the API — a library that calls `$this->load->library('session')`, a
controller that forgot `disable_session()`, or a hook. It will look harmless
until a browser call starts answering a key-less endpoint.

## 4. Lockout: three tries, then a door that closes by itself

The knobs are four config keys, all of them environment-overridable:

| Key | Env | Default | What it does |
|---|---|---|---|
| `trackLoginAttempts` | `AUTH_TRACK_LOGIN_ATTEMPTS` | `true` | record failures, enable the lockout |
| `trackLoginIpAddress` | `AUTH_TRACK_LOGIN_IP` | `true` | scope the lockout to the identity **and** the IP |
| `maximumLoginAttempts` | `AUTH_MAX_LOGIN_ATTEMPTS` | `3` | failures inside the window before it locks |
| `lockoutTime` | `AUTH_LOCKOUT_TIME` | `600` | seconds; the lockout expires on its own |

`trackLoginIpAddress` is *not* IP-only tracking: attempts are always keyed on
the identity, and the flag additionally demands the same IP. It can only narrow
the lockout — a shared office address cannot lock a whole team out, and an
attacker can lock a username only from their own address.

Both states are invisible over HTTP (the scaffold answers one message for every
failure, on purpose: a different message per cause is a username-enumeration
oracle). Inside the process they are not invisible at all:

`application/modules/auth/controllers/Auth_probe.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Command-line probe for the auth stack: lockout and reset-code redemption.
 *
 * Nothing here is reachable over HTTP, which is the point: these are the states
 * a browser would otherwise have to guess. Both take a user id, not an
 * identity, because a CLI segment cannot carry an address's '@'.
 */
class Auth_probe extends APP_Cli_Controller
{
	public function lockout(string $user_id = '1'): void
	{
		$this->load->library('ion_auth');

		$identity = (string) $this->identityFor((int) $user_id);

		for ($attempt = 1; $attempt <= 4; $attempt++) {
			$result = $this->ion_auth->login($identity, 'not-the-password-' . $attempt);

			echo $attempt
				. ' login=' . ($result === false ? 'false' : 'object')
				. ' error=' . $this->errorKey()
				. PHP_EOL;
		}

		echo 'max_exceeded=' . ($this->ion_auth->is_max_login_attempts_exceeded($identity) ? 'true' : 'false') . PHP_EOL;
	}

	public function reset_flow(string $user_id = '1'): void
	{
		$this->load->library('ion_auth');

		$identity = (string) $this->identityFor((int) $user_id);

		$issued = $this->ion_auth->forgotten_password($identity);

		if (!is_array($issued) || empty($issued['forgottenPasswordCode'])) {
			fwrite(STDERR, 'No code issued: ' . $this->errorKey() . PHP_EOL);
			exit(1);
		}

		$code = (string) $issued['forgottenPasswordCode'];
		echo 'code_length=' . strlen($code) . ' selector_len=' . strlen((string) strtok($code, '.')) . PHP_EOL;

		$new_password = bin2hex(random_bytes(8));

		echo 'first_redemption=' . ($this->ion_auth->reset_password_with_code($code, $new_password) ? 'true' : 'false') . PHP_EOL;
		echo 'second_redemption=' . ($this->ion_auth->reset_password_with_code($code, $new_password . 'x') ? 'true' : 'false') . PHP_EOL;

		$this->ion_auth->clear_login_attempts($identity);
		echo 'attempts_cleared=true' . PHP_EOL;
	}

	/**
	 * The identity of an existing user; a missing id is an error, not a silent zero.
	 */
	private function identityFor(int $user_id): string
	{
		$user = $this->ion_auth->user($user_id)->row();

		if (!isset($user->id)) {
			fwrite(STDERR, 'No user with id ' . $user_id . PHP_EOL);
			exit(1);
		}

		return (string) $user->{$this->ion_auth->get_identity_column()};
	}

	/**
	 * The error the library set, as one line without the message template's whitespace.
	 */
	private function errorKey(): string
	{
		$plain = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) $this->ion_auth->errors())));

		return $plain === '' ? '(none)' : $plain;
	}
}
```

```bash
bash bin/cli_run.sh auth/auth_probe/lockout 2
```

```text
1 login=false error=Incorrect Login
2 login=false error=Incorrect Login Incorrect Login
3 login=false error=Incorrect Login Incorrect Login Incorrect Login
4 login=false error=Incorrect Login Incorrect Login Incorrect Login Temporarily Locked Out. Try again later.
max_exceeded=true
```

Four attempts, three rows: the fourth never reached the password check, so it
counted nothing. The accumulated text is `errors()` returning every message the
request produced, in order — the last one is the state that matters.

```bash
psql -h 127.0.0.1 -p 55432 -U tutorial -d tutorial -c \
  'select login, count(*) as attempts from login_attempt group by login order by login;'
```

```text
      login          | attempts
---------------------+----------
 admin@admin.com     |        4
 tutorial@example.test |      3
```

Three rows for three refused passwords, keyed on the identity. The lockout is a
computed answer — "were there three failures in the last 600 seconds for this
identity and address" — so nothing has to sweep it away: when the window
passes, the same credentials work again. `clear_login_attempts()` exists for the
opposite reason (a known-good login resets the count), and it purges expired
rows table-wide by design; do not reach for it to "unlock" a user, waiting does
that.

**A lockout is not free.** While it is active the framework hashes nothing —
zero key derivation per attempt, by design, because a locked-out identity is
already disclosed and hashing there would be a CPU amplifier. Do not "restore"
a hash call in a failure path: it is the one place where removing work is the
security fix.

## 5. The reset code: issued once, redeemed once

`forgotten_password($identity)` returns an array whose `forgottenPasswordCode`
is `selector.validator`: the selector finds the row, the validator proves the
mail. The database stores the selector and a **hash** of the validator — never
the plaintext.

Redeeming is one call, and the identity comes from the code's own user row, not
from anything the caller sends:

```php
$ok = $this->ion_auth->reset_password_with_code($code, $new_password);
```

```bash
bash bin/cli_run.sh auth/auth_probe/reset_flow 2
```

```text
code_length=101 selector_len=20
first_redemption=true
second_redemption=false
attempts_cleared=true
```

The second redemption is the row that matters. Setting the password nulls the
code columns, and validation requires a non-null code — so a leaked link is
worth one use, not a permanent master key. The headers carry no plaintext code
in any of these outputs, and none should ever be logged.

The password really changed, which is the cheap test after any reset path:

```bash
curl -sS -o /dev/null -w '%{http_code}\n' -X POST \
  --data-urlencode 'username=tutorial@example.test' --data-urlencode "password=$OLD" \
  http://127.0.0.1:8000/auth/api/login
```

```text
401
```

Three things about the delivery, since this is where resets break in
production:

- Build the link with `secure_url()`, which needs `CF_HOST`. With it unset the
  link is root-relative and cannot be opened from a mail client.
- The delivery channel is yours. `LIB_MAIL_*` / `LIB_SENDGRID_*` unset means no
  mail leaves the process — the code came back to this command instead of an
  inbox, which is what a first install needs and what you must replace before
  anyone depends on it.
- `reset_password($identity, $new)` does **not** check a code. If you ever call
  it, `forgotten_password_check($code)` has to succeed first and the identity
  must come from the object it returns. A reset path reachable with an identity
  alone is an account takeover.

## 6. Changing your own password

A signed-in caller changes their password through
`change_password($identity, $old, $new)` — never by passing `password` to
`update()` from a self-service endpoint, which asks for no proof of the old
one. The scaffold's `/auth/api/profile/password` is the worked example:
`old_password` and `password`, both typed `string`, `400` with no attempt
counted when either is empty, `429` while the caller is locked out, `403` and
one counted attempt for a wrong old password, and `clear_login_attempts()` on
success. Declare `old_password` in the endpoint's `log_protect` so the request
log never holds a password.

## Common errors

**`401` with "User level not authorized" on an API call that has a cookie.**
The endpoint is sessionless: the cookie is invisible to it, so nobody is
identified, so the caller's level is `0` and a gated action refuses it. The
cookie is not wrong — it is irrelevant. Send `X-API-KEY`.

**No `Set-Cookie` on a web login.** `$session_enabled` is `false`: either the
property is missing, or it was set *after* `parent::__construct()` (the
constructor is what loads the session library).

**Every login fails right after `register()`.** The account is inactive —
`AUTH_MANUAL_ACTIVATION=true` is the scaffold default. `activate($id)` is part
of creating a usable account, not an optional courtesy.

**"Username Already Used or Invalid" from `register()`.** The `username` and
`email` columns are case-insensitive and uniquely indexed; the check is the
database's, not PHP's. Re-running a seeder has to update the existing row, not
register again.

**The lockout never triggers.** `AUTH_TRACK_LOGIN_ATTEMPTS=false`, or
`AUTH_TRACK_LOGIN_IP=true` while your client's address changes between attempts
(a proxy, a load balancer without `X-Forwarded-For` handling). With IP tracking
on, attempts are keyed on the pair.

**A reset link answers "root-relative".** `CF_HOST` is empty. `secure_url()`
builds the absolute URL from it, on web and CLI alike.

## What I could not verify here

- **Database-backed sessions.** The worker this was run in has no Docker daemon
  and no PDO driver for the database engine it reaches; with the engine's native
  driver the session table's binary column round-trips escaped and the session
  cannot be decoded. The session half of steps 2 and 3 was therefore run with
  `CF_SESS_DRIVER=files`; `CF_SESS_DRIVER=database` (the scaffold default) is
  untested here and must be checked on an install with the PDO driver.
- **Real mail delivery** for the reset link: `LIB_MAIL_*` is unset, so the code
  was returned to step 5 instead of being sent.

## What you just learned

- One `login()`, two outcomes: `true` plus a session in session mode, the user
  object and no cookie in sessionless mode. The difference is one
  `disable_session()` call and it belongs in the API controller, not in config.
- A session is a server-side lookup on a cookie the server issued; an API key is
  a credential the caller holds. An API endpoint that answers a cookie is a
  vulnerability, not a feature — and `401` "User level not authorized" on a
  cookie is the framework saying so.
- Lockout is keyed on the identity (narrowed by IP), counts only failures that
  reached the password check, and expires by arithmetic — no unlock job exists
  or is needed.
- A reset code is single-use by construction: the validator is stored hashed,
  setting the password clears the pair, and the identity comes from the code's
  row.
- Manual activation is the default, so an account exists before it can log in;
  `activate()` is the step that makes it real.

## Next

**Multi-tenant by `client_id`** — `13-multi-tenant-client-id.md`: the same login
answered for two tenants, the session key that carries the tenant, and the one
query shape that keeps tenant A's rows out of tenant B's response.

## Reference

- The `mgr-auth` skill — the whole stack: modes, lockout, reset, remember-me,
  tenancy, and the invariants a change must not regress.
- `system/libraries/MGR_Ion_auth.php` — `get_client_id()`,
  `reset_password_with_code()`, and the group wrappers.
- `system/models/MGR_Ion_auth_model.php` — `login()`'s failure paths,
  `set_session()`, `register()`.
- `system/package/config/ion_auth.php` — every `AUTH_*` key with its default.
- `application/modules/auth/controllers/api/Login.php` in the scaffold — the
  worked sessionless entry, registration and recovery.
