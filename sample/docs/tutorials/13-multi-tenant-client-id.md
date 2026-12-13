# Multi-tenant by `client_id`

Two customers, one database, one code path. The tenant comes from the caller's
own row — never from the request — and the session carries it so a page does not
have to re-read it on every click.

This assumes `12-auth-session-vs-api.md` (the two login entries) and
`03-first-migration.md` (a module migration).

## What tenancy is here, and what it is not

There is no second database and no schema per customer. Isolation is a column
(`client_id`) on the rows that belong to a tenant, plus a filter in every query
that reads them. That has two consequences worth stating before any code:

- **The filter is the feature.** A missing `where client_id = …` is not a bug in
  the tenancy layer — it is the tenancy layer being absent from that query.
- **The tenant is not an input.** If a request can name its own `client_id`,
  the isolation is a suggestion. It is resolved on the server: from the session
  on a page, from the identified user's row on an API call.

The framework gives you the mechanics for that — the identity columns, the
session mirror, `get_client_id()` — and nothing else. The queries are yours.

## 1. Two columns and one table

Two migrations in the `auth` module: the tenant on the identity table, and a
table whose rows belong to a tenant.

`application/modules/auth/migrations/default/20261213000001_Auth_user_client_id.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Migration_Auth_user_client_id extends MGR_Migration_builder
{
	protected $table_name = 'user';

	public function up()
	{
		$this->dbforge->add_column($this->table_name, [
			...$this->field(name: 'client_id', type: MgrFieldType::Int, nullable: true),
		]);
	}

	public function down()
	{
		$this->dbforge->drop_column($this->table_name, 'client_id');
	}
}
```

`application/modules/auth/migrations/default/20261213000002_Auth_note.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Migration_Auth_note extends MGR_Migration_builder
{
	protected $table_name = 'note';

	public function up()
	{
		$this->dbforge->add_field([
			...$this->field_id('id'),
			...$this->field(name: 'client_id', type: MgrFieldType::Int),
			...$this->field(name: 'body', type: MgrFieldType::VarChar, constraint: 255),
			...$this->field(name: 'create_date', type: MgrFieldType::Timestamp, nullable: true),
			...$this->field(name: 'last_update', type: MgrFieldType::Timestamp, nullable: true),
		]);

		$this->dbforge->add_key('id', true);
		$this->dbforge->create_table($this->table_name);

		$this->modify_field_timestamp(table: $this->table_name, column: 'last_update');
		$this->modify_field_timestamp(table: $this->table_name, column: 'create_date', on_update: false);
	}

	public function down()
	{
		$this->dbforge->drop_table($this->table_name);
	}
}
```

```bash
bash bin/cli_run.sh manager/tools/migrate
```

```text
[ ok ] vendor:ixaya:manager:system:package:modules:manager:default -> 20261207120000
[ ok ] modules:auth:default -> 20261213000002
```

`client_id` is `nullable` on `user` on purpose: the admin the scaffold seeds has
no tenant, and a column that refuses NULL would have made this migration fail on
a database that already has rows. On `note` it is NOT NULL — a row that belongs
to nobody is exactly what a tenant table must not contain.

## 2. Opt in, in the environment

The session mirror is off until the column is part of the identity:

```text
AUTH_IDENTITY_EXTRA_COLUMNS=first_name,last_name,image_url,client_id
```

That list is what `login()` selects — and, because the session mirrors what
`login()` read, what ends up in the session. It is not a whitelist of writable
columns and it is not authorization: it changes what a login knows about its
own user.

Restart the server after editing `.env`: the interpreter keeps the parsed
configuration, and a request answered in the same second is answered with the
previous one.

## 3. Two tenants, one note each

`application/modules/auth/controllers/Tenant_seed.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Two tenants, one user each, one note each — the fixture the tenancy
 * tutorial reads back through the API.
 */
class Tenant_seed extends APP_Cli_Controller
{
	public function run(): void
	{
		$this->load->library('ion_auth');

		foreach ([1 => 'tenant-one', 2 => 'tenant-two'] as $client_id => $slug) {
			$identity = $slug . '@example.test';
			$password = bin2hex(random_bytes(8));

			$existing = $this->ion_auth->where('username', $identity)->users()->row();

			if (isset($existing->id)) {
				$user_id = (int) $existing->id;
				$this->ion_auth->update($user_id, ['password' => $password, 'client_id' => $client_id]);
			} else {
				$user_id = (int) $this->ion_auth->register(
					$identity,
					$password,
					$identity,
					['first_name' => ucfirst($slug), 'client_id' => $client_id],
					[(int) GROUP_MEMBER_ID]
				);
			}

			if ($user_id === 0) {
				fwrite(STDERR, 'Tenant user not saved: ' . strip_tags((string) $this->ion_auth->errors()) . PHP_EOL);
				exit(1);
			}

			$this->ion_auth->activate($user_id);

			$this->note_for($client_id, 'Note owned by client ' . $client_id);

			echo 'client_id=' . $client_id . ' user_id=' . $user_id . PHP_EOL;
			echo 'client_id=' . $client_id . ' password=' . $password . PHP_EOL;
		}
	}

	/**
	 * One note per tenant, written once however many times the seed runs.
	 */
	private function note_for(int $client_id, string $body): void
	{
		$found = $this->db->where('client_id', $client_id)->count_all_results('note');

		if ((int) $found > 0) {
			return;
		}

		$this->db->insert('note', ['client_id' => $client_id, 'body' => $body]);
	}
}
```

```bash
bash bin/cli_run.sh auth/tenant_seed/run
```

```text
client_id=1 user_id=3
client_id=1 password=<16 hex characters>
client_id=2 user_id=4
client_id=2 password=<16 hex characters>
```

## 4. On a page, the session carries the tenant

`whoami()` in the previous tutorial's controller gains one field, and the file
gains `logout()`:

```php
	public function logout(): void
	{
		$this->ion_auth->logout();

		$this->output->set_content_type('application/json');
		$this->output->set_output(json_encode([
			'status'    => 1,
			'logged_in' => $this->ion_auth->logged_in(),
			'client_id' => $this->ion_auth->get_client_id(),
		]));
	}

	public function whoami(): void
	{
		$this->output->set_content_type('application/json');
		$this->output->set_output(json_encode([
			'status'    => 1,
			'logged_in' => $this->ion_auth->logged_in(),
			'user_id'   => $this->ion_auth->get_user_id(),
			'client_id' => $this->ion_auth->get_client_id(),
		]));
	}
```

Two browsers, two tenants (`$P1` and `$P2` are the two passwords the seeder
printed):

```bash
curl -sS -o /dev/null -c /tmp/jar1.txt -X POST --data-urlencode 'username=tenant-one@example.test' \
  --data-urlencode "password=$P1" http://127.0.0.1:8000/auth/web_login
curl -sS -b /tmp/jar1.txt http://127.0.0.1:8000/auth/web_login/whoami
```

```text
{"status":1,"logged_in":true,"user_id":3,"client_id":1}
```

```bash
curl -sS -o /dev/null -c /tmp/jar2.txt -X POST --data-urlencode 'username=tenant-two@example.test' \
  --data-urlencode "password=$P2" http://127.0.0.1:8000/auth/web_login
curl -sS -b /tmp/jar2.txt http://127.0.0.1:8000/auth/web_login/whoami
```

```text
{"status":1,"logged_in":true,"user_id":4,"client_id":2}
```

and the first client again, to show the second login did not move it:

```text
{"status":1,"logged_in":true,"user_id":3,"client_id":1}
```

`get_client_id(): ?int` is that session key, or `null` when there is no session
or the value is unset. It is a **read** of what the login stored — writing it
yourself is possible and is how a legacy project stays compatible, but the value
a request acts on must still come from the user row. A session key a client can
set is not a tenant.

Logout clears it with the session:

```bash
curl -sS -b /tmp/jar1.txt -c /tmp/jar1.txt http://127.0.0.1:8000/auth/web_login/logout
```

```text
{"status":1,"logged_in":false,"client_id":null}
```

## 5. On an API call there is no session, so the tenant is a column read

This is the part that bites. `session_client_id` is `null` under a key, always —
an API call has no session to read it from. The tenant is the identified user's
row, and the row is what the query has to be scoped by.

`application/modules/auth/controllers/api/Notes.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * The caller's notes. The tenant comes from the caller's own user row; a
 * client_id in the request is echoed back only to show it was ignored.
 */
class Notes extends APP_Rest_Controller
{
	public function __construct()
	{
		$this->group_methods['*']['level'] = LEVEL_MEMBER;

		parent::__construct();
	}

	public function index_get(): void
	{
		$this->load->library('ion_auth');

		$client_id = $this->caller_client_id();

		$rows = $this->db
			->where('client_id', $client_id)
			->order_by('id', 'ASC')
			->get('note')
			->result();

		$this->response([
			'status' => 1,
			'message' => 'Notes retrieved successfully.',
			'response' => [
				'client_id' => $client_id,
				'session_client_id' => $this->ion_auth->get_client_id(),
				'requested_client_id' => $this->get('client_id'),
				'notes' => array_map(static fn (object $row): array => [
					'id' => (int) $row->id,
					'client_id' => (int) $row->client_id,
					'body' => $row->body,
				], $rows),
			],
		], REST_Controller::HTTP_OK);
	}

	/**
	 * The tenant of the identified key's user — never of the session, which an
	 * API call does not have.
	 */
	private function caller_client_id(): int
	{
		$user = $this->ion_auth->user((int) $this->user_id)->row();

		return isset($user->client_id) ? (int) $user->client_id : 0;
	}
}
```

`$this->user_id` is the caller the key identified — the REST controller set it
while validating the key, so the tenant is read from the same row the key points
at. Two keys, two answers (`$K1` and `$K2` are the two `api_key` values the
logins returned):

```bash
curl -sS -H "X-API-KEY: $K1" -H 'Accept: application/json' \
  http://127.0.0.1:8000/auth/api/notes
```

```text
{"status":1,"message":"Notes retrieved successfully.","response":{"client_id":1,"session_client_id":null,"requested_client_id":null,"notes":[{"id":1,"client_id":1,"body":"Note owned by client 1"}]}}
```

```bash
curl -sS -H "X-API-KEY: $K2" -H 'Accept: application/json' \
  http://127.0.0.1:8000/auth/api/notes
```

```text
{"status":1,"message":"Notes retrieved successfully.","response":{"client_id":2,"session_client_id":null,"requested_client_id":null,"notes":[{"id":2,"client_id":2,"body":"Note owned by client 2"}]}}
```

Both rows exist in one table — that is the point of the column:

```bash
psql -h 127.0.0.1 -p 55432 -U tutorial -d tutorial -c \
  'select id, client_id, body from note order by id;'
```

```text
 id | client_id |          body
----+-----------+------------------------
  1 |         1 | Note owned by client 1
  2 |         2 | Note owned by client 2
(2 rows)
```

## How to check it

Ask for the other tenant's data with your own key. If the answer changes, the
`client_id` is an input and the isolation is not there:

```bash
curl -sS -H "X-API-KEY: $K1" -H 'Accept: application/json' \
  'http://127.0.0.1:8000/auth/api/notes?client_id=2'
```

```text
{"status":1,"message":"Notes retrieved successfully.","response":{"client_id":1,"session_client_id":null,"requested_client_id":"2","notes":[{"id":1,"client_id":1,"body":"Note owned by client 1"}]}}
```

`requested_client_id` came back as `"2"` — the server saw the parameter and
ignored it; `client_id` and the rows stayed at `1`. The pass condition is that
the two differ, and that the rows still belong to the key's owner. A useful
habit: keep such an echo in your own endpoints while you build them, then delete
it from the response.

## 6. What the session does when the row changes

Two behaviours of `set_session()` matter when a user's tenant can change, and
they are the opposite of each other:

- A `client_id` column that was **selected and is NULL** clears the session
  value. Without that, a back-to-back login would keep the previous tenant — the
  session already exists, so the stale key would survive.
- A column that was **never selected** leaves the key alone. That is what keeps
  legacy projects working, where the application writes `client_id` into the
  session itself.

What "selected and NULL" means in practice, run against a session that holds
tenant `1`:

```bash
curl -sS -b /tmp/jar1.txt http://127.0.0.1:8000/auth/web_login/whoami
```

```text
{"status":1,"logged_in":true,"user_id":3,"client_id":1}
```

```bash
psql -h 127.0.0.1 -p 55432 -U tutorial -d tutorial -c \
  "update \"user\" set client_id = null where username = 'tenant-one@example.test';"
curl -sS -o /dev/null -b /tmp/jar1.txt -c /tmp/jar1.txt -X POST \
  --data-urlencode 'username=tenant-one@example.test' --data-urlencode "password=$P1" \
  http://127.0.0.1:8000/auth/web_login
curl -sS -b /tmp/jar1.txt http://127.0.0.1:8000/auth/web_login/whoami
```

```text
UPDATE 1
{"status":1,"logged_in":true,"user_id":3,"client_id":null}
```

The value did not survive the login — it was purged, exactly as intended. The
reciprocal rule is the one to keep in mind when you override
`recheck_session_unset_keys()`: the vendor default mirrors every key
`set_session()` stores, so a key added in one has to be added to the other.

## Common errors

**Tenant data appears in another tenant's response.** A query without
`where client_id = …`. Count the reads: every `get()`/`count_all_results()` that
touches a tenant table needs it, and a join needs it on the joined table too.

**`session_client_id` is `null` on an API call.** It always is. Read the column
from the identified user's row; the session does not exist in that request.

**The session keeps the previous tenant after a re-login.** The column was not
in `AUTH_IDENTITY_EXTRA_COLUMNS`, so `login()` never selected it and
`set_session()` had nothing to mirror or purge. Add it and log in again.

**`Column not found: client_id` on login.** The column is in the config but the
migration has not run on this database — `manager/tools/plan` shows it pending.

**A tenant user can log in and sees the other tenant's rows through an
endpoint you did not write.** The `admin` module's endpoints are the scaffold's
own and they are not tenant-scoped; scope them or keep them off tenant
deployments. A column does not retroactively isolate code that predates it.

## What I could not verify here

- **The deactivation recheck.** `recheck_session_unset_keys()` is what removes
  `client_id` when the periodic recheck finds the account deactivated; it fires
  after `AUTH_RECHECK_TIMER` seconds of an active session, which this run did not
  span. The purge path above (NULL on a fresh login) is the one that was
  exercised.

## What you just learned

- Tenancy is a column plus a filter in every read; the framework supplies the
  column, the session mirror and `get_client_id()`, not isolation.
- The tenant is resolved server-side: from the session on a page, from the
  identified user's row on an API call, where the session is always absent.
- `AUTH_IDENTITY_EXTRA_COLUMNS` decides what a login knows about its user, and
  therefore what `set_session()` can mirror or purge.
- A `client_id` parameter in the request is data the caller sent, not an input
  to the query — the check is that the answer does not change when you send it.

## Next

**Cache and TTL without lying to yourself** — `14-cache-is-not-storage.md`: the
same endpoint with the cache on and off, what a TTL actually promises, and why
an invalidated key is a write path, not a read path.

## Reference

- The `mgr-auth` skill, section "Tenancy: client_id lifecycle" — the mirror, the
  purge, and the two rules above with their code.
- `system/models/MGR_Ion_auth_model.php` — `set_session()` and
  `recheck_session_unset_keys()`.
- `system/libraries/MGR_Ion_auth.php` — `get_client_id()`.
- The `mgr-migrations` skill — `add_column`, `drop_column` and what the builder
  guarantees per engine.
