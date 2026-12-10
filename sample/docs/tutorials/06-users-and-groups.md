# Users, groups and permissions

Publish an endpoint that answers only a caller who belongs to a group of your
own, and watch the same API key get a different answer once it does.

This assumes `04-first-endpoint.md`: a key in `X-API-KEY` and an API controller
under `application/modules/hello/controllers/api/`.

## How a group gate works

An API controller declares, in its constructor, which group a caller must hold:

```php
$this->group_methods['*']['group'] = 'hello_reader';
```

The framework reads that table on the way into every action — per method, with
`'*'` as the fallback — and answers `401` on its own when the caller does not
satisfy it. Membership is resolved from the `user_group` pivot table, so the
check is always a database answer, never a hint in the request. The other axis
is `level`, an integer a group carries; setting both grants access to a caller
that satisfies **either**, and `level = 0` / `group = 'none'` are how a single
method opts out of a `'*'` rule.

## 1. The gated endpoint

`application/modules/hello/controllers/api/Summary.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Summary extends APP_Rest_Controller
{
	public function __construct()
	{
		$this->group_methods['*']['group'] = 'hello_reader';

		parent::__construct();

		$this->load->model('hello/message');
	}

	public function index_get(): void
	{
		$this->response([
			'status' => 1,
			'message' => 'Summary retrieved successfully.',
			'response' => [
				'messages' => $this->message->count_all(),
				'caller_level' => $this->logged_in_level,
			],
		], REST_Controller::HTTP_OK);
	}
}
```

The table is read when the request is dispatched, not when the object is built:
`MGR_Rest_Controller::_remap()` resolves the gate for the called action before
running it, so the constructor is simply a convenient place to fill it in. The
order relative to `parent::__construct()` decides nothing — that call only
identifies the caller and loads their level. `caller_level` is the highest level
across the caller's groups, filled by that same base constructor — useful while
learning, and the kind of field you would drop from a real response.

## 2. Call it with a key that lacks the group

The admin key from the previous tutorial belongs to the `admin` and `members`
groups, not to `hello_reader`:

```bash
curl -sS -i -H "X-API-KEY: $KEY" -H 'Accept: application/json' \
  http://127.0.0.1:8000/hello/api/summary
```

```text
HTTP/1.1 401 Unauthorized
Host: 127.0.0.1:8000
Date: Wed, 09 Dec 2026 10:58:52 GMT
Connection: close
Content-Type: application/json; charset=utf-8

{"status":0,"message":"User group not authorized"}
```

`401` here means "identified, not allowed" — the key was valid and the request
still stopped. That is a different failure from the `403` in the previous
tutorial, and the body says which: the gate names the group axis it checked.

## 3. Create the group and a user who holds it

Nothing in the API can create a group, so this is a command. A CLI controller is
two files' worth of nothing more than a class — the base refuses HTTP:

`application/modules/hello/controllers/Seed.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Seed extends APP_Cli_Controller
{
	public function reader(): void
	{
		$this->load->library('ion_auth');

		$group_id = $this->ion_auth->create_group('hello_reader', 'Reads the hello summary', ['level' => 1]);
		if ($group_id === false) {
			fwrite(STDERR, 'Group not created: ' . strip_tags((string) $this->ion_auth->errors()) . PHP_EOL);
			exit(1);
		}

		$password = bin2hex(random_bytes(8));

		$user_id = $this->ion_auth->register(
			'reader@example.test',
			$password,
			'reader@example.test',
			['first_name' => 'Reader'],
			[(int) $group_id]
		);

		if ($user_id === false) {
			fwrite(STDERR, 'User not created: ' . strip_tags((string) $this->ion_auth->errors()) . PHP_EOL);
			exit(1);
		}

		$this->ion_auth->activate((int) $user_id);

		echo 'Group hello_reader: id ' . (int) $group_id . PHP_EOL;
		echo 'User reader@example.test: id ' . (int) $user_id . PHP_EOL;
		echo 'Password: ' . $password . PHP_EOL;
		echo '(shown once — store it now, it is not recoverable)' . PHP_EOL;
	}
}
```

```bash
bash bin/cli_run.sh hello/seed/reader
```

```text
Group hello_reader: id 3
User reader@example.test: id 2
Password: <16 hex characters>
(shown once — store it now, it is not recoverable)
```

Three things matter in that output. The **group id** is what `add_to_group()`
takes, so nothing has to hard-code it. The password is **generated and printed
once**, the way `claim_admin` does it: a fixed password in a file would be a
credential in the repository. And the user is **activated explicitly** — the
scaffold configures a fresh account as inactive (`AUTH_MANUAL_ACTIVATION`), so a
login attempted before `activate()` fails.

## 4. Log in as that user and call the endpoint

```bash
PASS='<the password the seeder printed>'
curl -sS -X POST -H 'Accept: application/json' \
  --data-urlencode 'username=reader@example.test' \
  --data-urlencode "password=$PASS" \
  http://127.0.0.1:8000/auth/api/login
```

```text
{"status":1,"response":{"profile":{"username":"reader@example.test","email":"reader@example.test","id":2,"first_name":"Reader","last_name":null,"image_url":null},"api_key":"<40 characters>","device_uuid":null}}
```

```bash
RKEY='<the api_key that login returned>'
curl -sS -i -H "X-API-KEY: $RKEY" -H 'Accept: application/json' \
  http://127.0.0.1:8000/hello/api/summary
```

```text
HTTP/1.1 200 OK
Host: 127.0.0.1:8000
Date: Wed, 09 Dec 2026 10:58:53 GMT
Connection: close
Content-Type: application/json; charset=utf-8

{"status":1,"message":"Summary retrieved successfully.","response":{"messages":0,"caller_level":1}}
```

`messages` is `0` because the message the previous tutorial deleted is hidden by
the model's soft-delete filter — the count comes from `count_all()`, which
applies the same filter as every other read.

## 5. Call it with no key at all

```bash
curl -sS -i http://127.0.0.1:8000/hello/api/summary
```

```text
HTTP/1.1 401 Unauthorized
Host: 127.0.0.1:8000
Date: Wed, 09 Dec 2026 10:58:53 GMT
Connection: close
Content-Type: application/json; charset=utf-8

{"status":0,"message":"User group not authorized"}
```

The gate answers before the key is looked at, and it fails closed: an
unidentified caller holds no group, so it is refused for the same reason as the
admin key in step 2. This is why an endpoint with a gate never shows you the
`403` from the previous tutorial — that one comes from the key check, which a
gated endpoint never reaches with a missing key.

## 6. Put an existing user in the group

The gate is a pivot row, so granting is one insert. `add_to_group()` is the
model method for it, and a library exposes it to the command line:

`application/modules/hello/libraries/Auth_tools.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Auth_tools
{
	public function grant(string $identifier): void
	{
		$user_id = (int) $identifier;
		if ($user_id < 1) {
			throw new InvalidArgumentException('Auth_tools::grant(): a user id is required.');
		}

		$CI = &get_instance();
		$CI->load->library('ion_auth');

		$group_id = 0;
		foreach ($CI->ion_auth->groups()->result() as $group) {
			if ($group->name === 'hello_reader') {
				$group_id = (int) $group->id;
			}
		}

		if ($group_id === 0) {
			throw new RuntimeException('Auth_tools::grant(): group hello_reader does not exist.');
		}

		$added = $CI->ion_auth->add_to_group($group_id, $user_id);

		echo 'Memberships added to hello_reader: ' . $added . PHP_EOL;
	}
}
```

`manager/tools/cli_exec` runs one public method of a library in the
application's own process — the same entry point a queued job uses in the next
tutorial:

```bash
bash bin/cli_run.sh manager/tools/cli_exec hello auth_tools grant 1
```

```text
Memberships added to hello_reader: 1
```

Two details of `add_to_group(array|int $groupIds, int $userId): int`. Both ids
are **integers** — the group ids to add, and the user; passing ids straight from
a request without casting them is what used to write a membership for an id that
named no group. And the return value is the **number of rows inserted**, not a
boolean: `0` means nothing was added (already a member, an id that names no
group, or a duplicate in the same call) and it is not an error. Check it, and
read the log line it writes — the package's upgrade note for the next release
spells out both behaviours (`system/docs/upgrading/next.md`,
"`register()` drops reserved columns, `add_to_group()` validates ids").

## 7. The same key, now

```bash
curl -sS -i -H "X-API-KEY: $KEY" -H 'Accept: application/json' \
  http://127.0.0.1:8000/hello/api/summary
```

```text
HTTP/1.1 200 OK
Host: 127.0.0.1:8000
Date: Wed, 09 Dec 2026 10:58:53 GMT
Connection: close
Content-Type: application/json; charset=utf-8

{"status":1,"message":"Summary retrieved successfully.","response":{"messages":0,"caller_level":10}}
```

The key did not change; the second row did. `caller_level` is `10` because the
base class keeps the **highest** level across the caller's groups — the admin
now holds `admin` (10) and `hello_reader` (1), and the larger wins:

```bash
psql -h 127.0.0.1 -p 55432 -U tutorial -d tutorial -c \
  'select ug.user_id, g.name, g.level from user_group ug join "group" g on g.id = ug.group_id order by ug.user_id, g.id;'
```

```text
 user_id |     name     | level
---------+--------------+-------
       1 | admin        |    10
       1 | members      |     1
       1 | hello_reader |     1
       2 | hello_reader |     1
(4 rows)
```

## What you just learned

- A group gate is one line in the controller's constructor, and it answers `401`
  to any caller who does not hold the group — identified or not, which is why a
  gated endpoint never returns the key check's `403`.
- Groups, users and memberships are rows (`group`, `user`, `user_group`); the
  command line creates them, and `activate()` is not optional when the project
  ships with manual activation.
- `add_to_group()` takes integer ids and returns how many memberships it
  inserted: `0` is a quiet no-op, not an exception, so the return value is the
  check.
- The level the base class exposes is the highest across the caller's groups,
  so joining a low-level group never lowers an admin.

## Next

**Background jobs and cron** — `07-background-jobs.md`: a long command started
from a request that answers in milliseconds, and the guards that keep it off the
web and its failures visible.

## Reference

- The `mgr-auth` skill — the whole auth stack: login modes, lockout, reset
  codes, tenancy, and the invariants a change must not regress.
- `system/models/MGR_Rest_user_group.php` — `validate_group()` and
  `get_highest_level()`, the two queries behind the gate.
- `system/libraries/MGR_Ion_auth.php` — the library wrappers (`add_to_group()`,
  `in_group()`, `is_admin()`), each with the id-less fallback.
- The package's `system/docs/upgrading/next.md` — the release that makes
  `add_to_group()` validate ids and `register()` drop reserved columns, with the
  `grep` commands that find callers depending on the old behaviour.
