# A typed model: CRUD with the base model

Give the `message` table a model of its own: create, read, edit, a delete that
keeps the row in the table, and one history row for every change.

This assumes `03-first-migration.md` (the `message` table with its `body`
column) and `04-first-endpoint.md` (a key in `X-API-KEY`).

## What the base model already does

Every model extends `MY_Model`, the project's alias of `MGR_Model`. Before
writing a line, know what you inherit:

- **The table name is the class name, lowercased.** `class Message` reads and
  writes `message`; no configuration, unless the table is named otherwise.
- **Rows come back as associative arrays**, not objects: `$row['body']`.
- **`last_update` is stamped on every write** — you do not set it.
- **`$soft_delete = true`** makes every read add `WHERE deleted = 0` and turns
  `delete()` into an update of `deleted = 1, enabled = 0`.
- **A failed read is `null`, an empty one is `[]`.** `get()` returns `null` both
  for a missing row and for a query that failed, so a caller that must tell them
  apart reads the log, not the return value.

## 1. Write the model

`application/modules/hello/models/Message.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Message extends MY_Model
{
	protected bool $soft_delete = true;

	public function create(string $body): int|string|bool
	{
		$id = $this->insert(['body' => $body]);
		if ($id === false) {
			return false;
		}

		$this->write_history((int) $id, 'created', $body);

		return $id;
	}

	public function edit(int $id, string $body): bool
	{
		if ($this->get($id) === null) {
			return false;
		}

		if (!$this->update(['body' => $body], $id)) {
			return false;
		}

		$this->write_history($id, 'edited', $body);

		return true;
	}

	public function remove(int $id): bool
	{
		$row = $this->get($id);
		if ($row === null) {
			return false;
		}

		if (!$this->delete($id)) {
			return false;
		}

		$this->write_history($id, 'deleted', (string) $row['body']);

		return true;
	}

	private function write_history(int $message_id, string $action, string $body): void
	{
		$this->load->model('hello/message_history');
		$this->message_history->insert([
			'message_id' => $message_id,
			'action' => $action,
			'body' => $body,
		]);
	}
}
```

Nothing above sets `$table_name`: the class name lowercased is the table. Each
public method is one use case and returns the model's own failure signal —
`false` from `insert()` or `update()`, `null` from `get()` — so the controller
can answer `status: 0` with the right code instead of reporting success on a
write that did not happen.

## 2. Add the two columns soft delete needs

`$soft_delete` reads and writes `deleted` and `enabled`, so the table needs
them. The generator writes the file, and because `message` already has a
migration it opens a modification instead of a create:

```bash
bash bin/cli_run.sh manager/tools/migration_file message hello default
```

```text
mkdir -p application/modules/hello/migrations/default && cat > application/modules/hello/migrations/default/20261209044859_Hello_message_v2.php <<'MGR_EOF'
<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Migration_Hello_message_v2 extends MGR_Migration_builder {
	protected $table_name = 'message';
	public function up() {
	}

	public function down() {
	}

}
MGR_EOF
```

Paste it into your shell, then fill the two methods:

```php
	public function up() {
		$this->dbforge->add_column($this->table_name, [
			...$this->field(name: 'deleted', type: MgrFieldType::TinyInt, nullable: false, default: 0),
			...$this->field(name: 'enabled', type: MgrFieldType::TinyInt, nullable: false, default: 1),
		]);
	}

	public function down() {
		$this->dbforge->drop_column($this->table_name, 'deleted');
		$this->dbforge->drop_column($this->table_name, 'enabled');
	}
```

`add_column()` takes one array of field definitions, and `field()` returns a
definition keyed by its own name — that is why the calls are spread into a
single array instead of passed as a list of arrays. `TinyInt` is a kind of
column, not a type: the builder emits `smallint` on PostgreSQL and `tinyint` on
MySQL and MariaDB. Both columns are `NOT NULL` with a default, so the rows
already in the table get a value without a data migration.

## 3. Give the history a table of its own

```bash
bash bin/cli_run.sh manager/tools/migration_file message_history hello default
```

```text
mkdir -p application/modules/hello/migrations/default && cat > application/modules/hello/migrations/default/20261209044917_Hello_message_history.php <<'MGR_EOF'
<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Migration_Hello_message_history extends MGR_Migration_builder {
	protected $table_name = 'message_history';
	public function up() {
		$this->dbforge->add_field([
			...$this->field_id('id'),
			...$this->field(name: 'create_date', type: MgrFieldType::Timestamp, nullable: true),
			...$this->field(name: 'last_update', type: MgrFieldType::Timestamp, nullable: true),
		]);

		$this->dbforge->add_key('id', true);
		$this->dbforge->create_table($this->table_name);

		$this->modify_field_timestamp(table: $this->table_name, column: 'last_update');
		$this->modify_field_timestamp(table: $this->table_name, column: 'create_date', on_update: false);
	}

	public function down() {
		$this->dbforge->drop_table($this->table_name);
	}

}
MGR_EOF
```

Paste it, then add the three columns a history row needs, above `create_date`:

```php
			...$this->field(name: 'message_id', type: MgrFieldType::BigInt),
			...$this->field(name: 'action', type: MgrFieldType::VarChar, constraint: 16),
			...$this->field(name: 'body', type: MgrFieldType::VarChar, constraint: 255),
```

and one index, after `create_table()`:

```php
		$this->add_index(table: $this->table_name, columns: ['message_id']);
```

The history table gets a model too, and that is the whole file — the class name
lowercased is `message_history`:

`application/modules/hello/models/Message_history.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Message_history extends MY_Model
{
}
```

## 4. Apply both migrations

```bash
bash bin/cli_run.sh manager/tools/plan
```

```text
vendor:ixaya:manager:system:package:modules:manager:default current:20261118120000 latest:20261118120000 pending:0
application:default      current:- latest:- pending:0
modules:hello:default    current:20261209044639 latest:20261209044917 pending:2
```

```bash
bash bin/cli_run.sh manager/tools/migrate
```

```text
[ ok ] vendor:ixaya:manager:system:package:modules:manager:default -> 20261118120000
[ ok ] modules:hello:default -> 20261209044917
```

```bash
bash bin/cli_run.sh manager/tools/version_list modules:hello default
```

```text
20261209044639_Hello_message.php
20261209044859_Hello_message_v2.php
20261209044917_Hello_message_history.php (current)
```

## 5. The endpoints

`application/modules/hello/controllers/api/Messages.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Messages extends APP_Rest_Controller
{
	public function index_get(): void
	{
		$this->load->model('hello/message');

		$rows = $this->message->get_all(
			fields: 'id, body, create_date, last_update',
			order_by: 'id DESC'
		);

		$this->response([
			'status' => 1,
			'message' => 'Messages retrieved successfully.',
			'response' => ['messages' => $rows ?? []],
		], REST_Controller::HTTP_OK);
	}

	public function create_post(): void
	{
		$this->load->model('hello/message');

		$body = trim((string) $this->post('body'));
		if ($body === '') {
			$this->response(['status' => 0, 'message' => 'The `body` field is required.'], REST_Controller::HTTP_BAD_REQUEST);
		}

		$id = $this->message->create($body);
		if ($id === false) {
			$this->response(['status' => 0, 'message' => 'The message could not be stored.'], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
		}

		$this->response([
			'status' => 1,
			'message' => 'Message created.',
			'response' => ['id' => (int) $id],
		], REST_Controller::HTTP_CREATED);
	}

	public function update_post(): void
	{
		$this->load->model('hello/message');

		$id = (int) $this->post('id');
		$body = trim((string) $this->post('body'));
		if ($id < 1 || $body === '') {
			$this->response(['status' => 0, 'message' => '`id` and `body` are required.'], REST_Controller::HTTP_BAD_REQUEST);
		}

		if (!$this->message->edit($id, $body)) {
			$this->response(['status' => 0, 'message' => 'No message with that id.'], REST_Controller::HTTP_NOT_FOUND);
		}

		$this->response(['status' => 1, 'message' => 'Message updated.'], REST_Controller::HTTP_OK);
	}

	public function delete_post(): void
	{
		$this->load->model('hello/message');

		$id = (int) $this->post('id');
		if ($id < 1) {
			$this->response(['status' => 0, 'message' => '`id` is required.'], REST_Controller::HTTP_BAD_REQUEST);
		}

		if (!$this->message->remove($id)) {
			$this->response(['status' => 0, 'message' => 'No message with that id.'], REST_Controller::HTTP_NOT_FOUND);
		}

		$this->response(['status' => 1, 'message' => 'Message deleted.'], REST_Controller::HTTP_OK);
	}
}
```

Four methods, one table, no SQL. The write verbs are `POST` segments named after
the action — `create_post`, `update_post`, `delete_post` — which is the codebase
convention: `GET` reads, `POST` changes. Each method loads the model where it
uses it, because the constructor runs on every request to the controller and
most of them do not need a model.

## 6. Create, then read

```bash
curl -sS -i -H "X-API-KEY: $KEY" -H 'Accept: application/json' \
  -X POST --data-urlencode 'body=First message' \
  http://127.0.0.1:8000/hello/api/messages/create
```

```text
HTTP/1.1 201 Created
Host: 127.0.0.1:8000
Date: Wed, 09 Dec 2026 10:58:52 GMT
Connection: close
Content-Type: application/json; charset=utf-8

{"status":1,"message":"Message created.","response":{"id":1}}
```

```bash
curl -sS -H "X-API-KEY: $KEY" -H 'Accept: application/json' \
  http://127.0.0.1:8000/hello/api/messages
```

```text
{"status":1,"message":"Messages retrieved successfully.","response":{"messages":[{"id":1,"body":"First message","create_date":"2026-12-09 04:58:52.264996-06","last_update":"2026-12-09 04:58:52-06"}]}}
```

The row carries `id`, `body` and the two timestamps, because the endpoint asks
for those four fields and nothing else — `deleted` and `enabled` exist so the
model can filter on them, not so they show up in an API.

## 7. Edit it

```bash
curl -sS -i -H "X-API-KEY: $KEY" -H 'Accept: application/json' \
  -X POST --data-urlencode 'id=1' \
  --data-urlencode 'body=First message, edited' \
  http://127.0.0.1:8000/hello/api/messages/update
```

```text
HTTP/1.1 200 OK
Host: 127.0.0.1:8000
Date: Wed, 09 Dec 2026 10:58:52 GMT
Connection: close
Content-Type: application/json; charset=utf-8

{"status":1,"message":"Message updated."}
```

Reading it again shows the new `body` and the `last_update` the model stamped:

```text
{"status":1,"message":"Messages retrieved successfully.","response":{"messages":[{"id":1,"body":"First message, edited","create_date":"2026-12-09 04:58:52.264996-06","last_update":"2026-12-09 04:58:52.358367-06"}]}}
```

## 8. Delete it, then look at the table

```bash
curl -sS -i -H "X-API-KEY: $KEY" -H 'Accept: application/json' \
  -X POST --data-urlencode 'id=1' \
  http://127.0.0.1:8000/hello/api/messages/delete
```

```text
HTTP/1.1 200 OK
Host: 127.0.0.1:8000
Date: Wed, 09 Dec 2026 10:58:52 GMT
Connection: close
Content-Type: application/json; charset=utf-8

{"status":1,"message":"Message deleted."}
```

The endpoint answers with an empty list, because the model filters what it
deleted:

```text
{"status":1,"message":"Messages retrieved successfully.","response":{"messages":[]}}
```

The row never left the table:

```bash
psql -h 127.0.0.1 -p 55432 -U tutorial -d tutorial \
  -c 'select id, body, deleted, enabled from message;'
```

```text
 id |         body          | deleted | enabled
----+-----------------------+---------+---------
  1 | First message, edited |       1 |       0
(1 row)
```

## 9. The history has its rows

```bash
psql -h 127.0.0.1 -p 55432 -U tutorial -d tutorial \
  -c 'select id, message_id, action, body from message_history order by id;'
```

```text
 id | message_id | action  |         body
----+------------+---------+-----------------------
  1 |          1 | created | First message
  2 |          1 | edited  | First message, edited
  3 |          1 | deleted | First message, edited
(3 rows)
```

Three rows for one record: what it was, what it became, and what was deleted.
The `body` on the delete row is the value the model read before hiding the row —
that is the whole reason `remove()` reads first.

Those two `psql` lines are the same queries the tutorial ran, with the
connection the `.env` holds; on a host without the client, the instance's own
one answers identically (`docker exec <database container> psql -U tutorial -d
tutorial -c '<same query>'`).

That history is written by the model, not by the base class. `MGR_Model`
declares a `$save_history` flag, but in this version nothing in it writes a
history row — the insert in `write_history()` is what makes the table move.
Leave it there: one private method called from the three mutators is the seam to
change when the way history is stored changes, and the flag's promise stays out
of the code until the framework keeps it.

## What you just learned

- A model is a class whose lowercased name is its table, and its CRUD methods
  return the model's own failure signals: `false` from a write, `null` from a
  read that found nothing.
- `$soft_delete = true` turns `delete()` into an update and adds the filter to
  every read: the row stays, the API stops seeing it, and the columns it needs
  arrive as a modification migration, never as an edit to the create one.
- `last_update` is stamped for you; `create_date` comes from the column default.
- History is a table and one insert. Keeping the write in the model means the
  controller never learns that it exists.

## Next

**Users, groups and permissions** — `06-users-and-groups.md`: a group, a user
and an endpoint that answers only the caller who holds the group — the same key
gets a different status either way.

## Reference

- The `mgr-models` skill — the full model API: filters, joins, pagination,
  tenant scoping with `override_column`, dynamic queries in `MGR_Model_Dyn`.
- The `mgr-migrations` skill — `add_column()` versus `add_field()`, indexes,
  foreign keys, and the modification branch the generator opened for you.
- `docs/development/database.md` — what `TinyInt` and `VarChar` become on each
  engine.
