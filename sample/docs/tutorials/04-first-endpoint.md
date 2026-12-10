# Your first REST endpoint

Answer `GET /hello/api/greeting` with JSON from a controller of your own, and
see what the framework answers instead when the request carries no API key.

This assumes `02-first-module.md`: the `hello` module with its page.

## Where an API controller lives

```text
application/modules/{module}/controllers/api/{Name}.php
```

The `api` directory is a URI segment, not a convention you configure: the file
above is reached at `/{module}/api/{name}`, with no entry in
`application/config/routes.php`. A method is named after the action and the
HTTP verb it answers — `index_get` for a `GET` on the controller itself — and a
verb with no matching method is answered by the framework, not by your code.

## 1. Create the controller

`application/modules/hello/controllers/api/Greeting.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Greeting extends APP_Rest_Controller
{
	public function index_get(): void
	{
		$this->response([
			'status' => 1,
			'message' => 'Greeting retrieved successfully.',
			'response' => [
				'greeting' => 'Hello from the REST API',
				'served_at' => mgr_get_now_date_time_sql_format(),
			],
		], REST_Controller::HTTP_OK);
	}
}
```

```text
$ ls application/modules/hello/controllers/api
Greeting.php
```

`APP_Rest_Controller` is the scaffold's API controller: it reads the API key,
resolves the caller, and knows the output format before your method runs.
`$this->response($payload, $http_code)` serializes the payload and exits —
there is nothing to `return` — and `REST_Controller::HTTP_*` are the status
constants, so no bare integers appear in a controller.

## 2. Ask for it without a key

```bash
curl -sS -i http://127.0.0.1:8000/hello/api/greeting
```

```text
HTTP/1.1 403 Forbidden
Host: 127.0.0.1:8000
Date: Wed, 09 Dec 2026 10:56:24 GMT
Connection: close
Content-Type: application/json; charset=utf-8

{"status":false,"error":"Invalid API key "}
```

Every endpoint is authenticated unless it says otherwise: the key is checked
before `index_get()` runs. The framework's own refusal has its own shape —
`status` as a JSON boolean plus `error` — and that is deliberately different
from the `status: 0` or `1` envelope your controller emits. A refused request
never reaches your code, so both shapes can appear under one URL.

## 3. Get the one credential you cannot invent

Nothing in the API creates the first key, because a key belongs to a user and
the fresh database has one user whose factory password nobody knows. Claim it:

```bash
bash bin/cli_run.sh manager/tools/claim_admin
```

```text
Seeded admin claimed.
Identity: admin@admin.com
Password: <32 hex characters>
(shown once — store it now, it is not recoverable)
```

The command rotates the factory password of the seeded admin and prints the new
one once. It compares the seed row's exact hash first, so it works the first
time and afterwards answers `Admin account already claimed` — the normal reset
flow takes over from there. Keep the value out of the repository: it is a
credential, and the scaffold's `.gitignore` already excludes `.env*` for the
same reason.

Log in with it and take the key:

```bash
PASS='<the password claim_admin printed>'
curl -sS -X POST -H 'Accept: application/json' \
  --data-urlencode 'username=admin@admin.com' \
  --data-urlencode "password=$PASS" \
  http://127.0.0.1:8000/auth/api/login
```

```text
{"status":1,"response":{"profile":{"username":"admin@admin.com","email":"admin@admin.com","id":1,"first_name":"Admin","last_name":"istrator","image_url":null},"api_key":"<40 characters>","device_uuid":null}}
```

The login endpoint is public on purpose: its own constructor sets
`$this->methods['*']['auth_override'] = 'none'` and only then calls
`parent::__construct()`, so a request that carries no key still reaches
`index_post()`. It is also the endpoint that issues keys: the key is a row in
`user_key`, created on the first login of a user that has none.

Everything after this point sends it in the `X-API-KEY` header, the name the
`rest_key_name` setting configures.

```bash
KEY='<the api_key login returned>'
```

## 4. Ask with the key

```bash
curl -sS -i -H "X-API-KEY: $KEY" http://127.0.0.1:8000/hello/api/greeting
```

```text
HTTP/1.1 200 OK
Host: 127.0.0.1:8000
Date: Wed, 09 Dec 2026 11:18:37 GMT
Connection: close
Content-Type: application/json; charset=utf-8

{"status":1,"message":"Greeting retrieved successfully.","response":{"greeting":"Hello from the REST API","served_at":"2026-12-09 05:18:37"}}
```

`served_at` carries the project's timezone (`APP_TIMEZONE`), which is why it is
hours behind the UTC `Date` header — that is the same timezone every model
writes timestamps in.

## 5. Ask for a format

The endpoint answers JSON because that is the default format. Two ways to say
so explicitly, and they are not the same URL shape:

```bash
curl -sS -o /dev/null -w '%{http_code} %{content_type}\n' \
  -H "X-API-KEY: $KEY" http://127.0.0.1:8000/hello/api/greeting/index.json
```

```text
200 application/json; charset=utf-8
```

The suffix goes on the method segment. On the controller segment it names a
controller that does not exist:

```bash
curl -sS -i -H "X-API-KEY: $KEY" \
  http://127.0.0.1:8000/hello/api/greeting.json
```

```text
HTTP/1.1 404 Not Found
Host: 127.0.0.1:8000
Date: Wed, 09 Dec 2026 10:56:24 GMT
Connection: close
Content-Type: application/json

{"status":0,"message":"The page you requested was not found.","error":{"heading":"404 Page Not Found"}}
```

The `Accept` header works everywhere, without touching the URL, and the same
endpoint renders a table when a browser asks for one:

```bash
curl -sS -H "X-API-KEY: $KEY" -H 'Accept: text/html' \
  http://127.0.0.1:8000/hello/api/greeting
```

```text
<table border="0" cellpadding="4" cellspacing="0">
<thead>
<tr>
<th>status</th><th>message</th><th>response</th></tr>
</thead>
<tbody>
<tr>
<td>1</td><td>Greeting retrieved successfully.</td><td>Array</td></tr>
</tbody>
</table>
```

That is content negotiation doing its job: one controller, the representation
the client asked for. A client that consumes JSON should send
`Accept: application/json`, because a browser default gets the table.

## 6. Use a verb the endpoint does not answer

```bash
curl -sS -i -H "X-API-KEY: $KEY" -X POST \
  http://127.0.0.1:8000/hello/api/greeting
```

```text
HTTP/1.1 405 Method Not Allowed
Host: 127.0.0.1:8000
Date: Wed, 09 Dec 2026 10:56:24 GMT
Connection: close
Content-Type: application/json; charset=utf-8

{"status":false,"error":"Unknown method"}
```

`Greeting` defines `index_get` and nothing else. Adding `index_post()` is all
it takes to answer `POST` on the same URL — the request body arrives through
`$this->post('field')`, which is where the next tutorial writes.

## What you just learned

- An API controller is a file under `controllers/api/` inside its module, and
  the directory is the URI segment; methods are `{action}_{verb}`.
- Every endpoint requires an API key in `X-API-KEY` unless it opts out, and the
  framework's refusal is a `403` with `status: false` and `error`.
- The first key comes from two steps outside the API: `claim_admin` once, then
  the login endpoint, which creates the key row on demand.
- `$this->response()` sets the body and the status and exits; `status` and the
  HTTP code have to agree, because clients trust the status line.
- The format follows the client: `Accept`, or the suffix on the method segment
  — never a suffix on the controller segment.

## Next

**A typed model: CRUD with the base model** — `05-typed-model.md`: the table
from the migration tutorial gets a model of its own, with create, edit, a
delete that only looks like one, and a history row for every change.

## Reference

- The `mgr-rest-controller` skill — the full contract: gating by group and
  level, `auth_override`, list responses, error shapes.
- The `mgr-auth` skill — the credential bootstrap and the login flow behind the
  `api_key` field.
- The package's `system/docs/setup.md`, "Claim the seeded admin account" — the
  same command in the Docker stack, and what to do when the password is lost.
- `system/package/config/rest.php` — the header name, the key table, logging,
  CORS and the format list, all env-overridable.
