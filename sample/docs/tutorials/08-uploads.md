# Uploads and attachments

Store a file that arrived in a request, serve it back from the link the server
built for it, and remove it again — with the one row that ties the file to the
record that owns it.

This assumes `04-first-endpoint.md` (a key in `X-API-KEY`) and a project whose
database has run `manager/tools/migrate` at least once: that is what creates the
`attachment` table. The server from `01-first-page.md` is the one the requests
below call, on `127.0.0.1:8000`.

## Two libraries, two jobs

| | `upload_lib` | `attachment_lib` |
|---|---|---|
| Class | `MGR_Upload_lib` | `MGR_Attachment_lib` |
| Knows about | bytes, names, detected types, storage roots | your data |
| Answers | "put these bytes here, read them back, serve them, delete them" | "this file belongs to this record, and here is its row" |

`upload_lib` is the mover: it validates the upload, decides the stored name from
the detected content, writes under a storage root, and serves or deletes a file
by the URI it returned. It has no idea who owns anything.

`attachment_lib` is the bookkeeper: one file is one row in `attachment`, keyed
by `(model_name, model_hash, file_name)`. It picks the storage root, calls
`upload_lib` to write, saves the row, and undoes what it wrote when any step
fails. A second call with the same desired name replaces that row's file
instead of adding a second row.

Neither library creates the table — that is the package migration
`Manager_attachment` (plus `_v2` and `_v3`), which `manager/tools/migrate`
applies with the rest of the package.

## Where a stored file lives

A local storage URI is one of two shapes, and the row carries whichever was used:

```text
media/files/{model_name}/{model_hash}/{file_name}           inside the web root
private/media/files/{model_name}/{model_hash}/{file_name}   beside it, outside
```

`media/…` is under `public/`, so your web server would serve it with no PHP
involved. `private/…` is outside the web root: nothing but a controller can
read it, which is the reason to choose it for anything a request should only
reach after a permission check.

`attachment_lib`'s `upload_file()` takes `$public_file` as its sixth argument.
It defaults to `true`; passing `false` writes under `private/media/files`, and
that is the root this tutorial uses, because a file behind a permission check is
the case worth teaching.

**This is the 2.5.0 shape of both libraries.** `display_file()` and the trailing
`$error` argument on `upload_file()` arrive in that release, and the private
default used to point at remote storage. A project still on 2.4.x has the older
shape: update first (`10-upgrade-safely.md`), then follow this.

## 1. The endpoint

`application/modules/hello/controllers/api/Files.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Files extends APP_Rest_Controller
{
	/** Stores the multipart `file` field as a private attachment and answers its link. */
	public function create_post(): void
	{
		$this->load->library('attachment_lib');

		$error = null;

		$attachment = $this->attachment_lib->upload_file(
			field_name: 'file',
			module: 'hello',
			hash: $this->attachment_lib->get_hash(),
			desired_filename: 'note.txt',
			return_data: true,
			public_file: false,
			error: $error
		);

		if ($attachment === null) {
			$this->response(['status' => 0, 'message' => $error], REST_Controller::HTTP_BAD_REQUEST);
		}

		$id = (int) $attachment['attachment_id'];

		$this->response([
			'status' => 1,
			'message' => 'File stored.',
			'response' => [
				'id' => $id,
				'file_name' => $attachment['file_name'],
				'url' => "/hello/api/files/{$id}" . mgr_version_suffix(),
			],
		], REST_Controller::HTTP_OK);
	}

	/** Serves the stored file of one attachment row. */
	public function index_get($id = null): void
	{
		$this->load->model('attachment');

		$row = $this->attachment->get((int) $id);
		if ($row === null) {
			$this->response(['status' => 0, 'message' => 'No file with that id.'], REST_Controller::HTTP_NOT_FOUND);
		}

		$this->load->library('upload_lib');
		$this->upload_lib->display_file($row['full_path'], $row['title']);
	}

	/** Removes one attachment: its row and the file it points at. */
	public function delete_post(): void
	{
		$this->load->model('attachment');

		$id = (int) $this->post('id');
		if ($id < 1) {
			$this->response(['status' => 0, 'message' => '`id` is required.'], REST_Controller::HTTP_BAD_REQUEST);
		}

		$row = $this->attachment->get($id);
		if ($row === null) {
			$this->response(['status' => 0, 'message' => 'No file with that id.'], REST_Controller::HTTP_NOT_FOUND);
		}

		$this->load->library('upload_lib');

		if (!$this->upload_lib->delete_file($row['full_path'])) {
			$this->response(['status' => 0, 'message' => 'The file could not be removed.'], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
		}

		if (!$this->attachment->delete($id)) {
			$this->response(['status' => 0, 'message' => 'The row could not be removed.'], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
		}

		$this->response(['status' => 1, 'message' => 'File deleted.'], REST_Controller::HTTP_OK);
	}
}
```

Four decisions in that file, each one a rule from the libraries:

- **`field_name` is the multipart field, not the file.** `file` is the name your
  form or `curl -F` used; `desired_filename` is the *stored* name and it is
  chosen by the server, never read from the request.
- **`hash` names the storage directory.** It is generated here
  (`get_hash()` returns 13 characters) and stored in the row as `model_hash`, so
  two records with a file of the same name never collide.
- **`error` is taken by reference.** A failed call returns `null` and puts the
  reason in `$error`; dropping the reason leaves a `400` with an empty message.
- **The URI given to `display_file()` comes from the row.** It is a storage URI
  the server built when it stored the file. Passing anything from the request
  there would let a caller read any file the process can read.

## 2. Send it a file

```bash
printf 'hello from a stored file\n' > note.txt
```

```bash
curl -sS -i -H "X-API-KEY: $KEY" -F 'file=@note.txt' \
  http://127.0.0.1:8000/hello/api/files/create
```

```text
HTTP/1.1 200 OK
Host: 127.0.0.1:8000
Date: Thu, 10 Dec 2026 09:12:21 GMT
Connection: close
X-Powered-By: PHP/8.3.32
Content-Type: application/json; charset=utf-8

{"status":1,"message":"File stored.","response":{"id":1,"file_name":"note.txt","url":"\/hello\/api\/files\/1?v=6b1a6cf5"}}
```

`200`, not `201`: this endpoint stored a file and answered with a link to it,
and the row it wrote is an attachment of a record, not a resource the API
created on its own. `url` is the interesting part — an API path plus a version
suffix — and it is what you call next.

## 3. The row, and the file beside it

```bash
psql -h 127.0.0.1 -p 55432 -U tutorial -d tutorial \
  -c 'select id, title, file_name, type, model_name, model_hash, full_path from attachment;'
```

```text
 id |  title   | file_name |    type    | model_name |  model_hash   |                          full_path
----+----------+-----------+------------+------------+---------------+-------------------------------------------------------------
  1 | note.txt | note.txt  | text/plain | hello      | 241103a630d5c | private/media/files/hello/241103a630d5c/note.txt?v=6b1a6cf5
(1 row)
```

Five columns carry the whole contract — two names, the type, the pair that
identifies the owner, and the location:

- **`title`** is the name the client sent — the one to show a human and to offer
  as a download name. **`file_name`** is the name on disk; here they are equal
  because the upload's own name and the requested one are both `note.txt`, and
  they differ when the library generates the name.
- **`type`** is the type detected from the content, not the one the upload
  claimed. It decides how the file is served later.
- **`model_name` / `model_hash`** are the key: `hello` and the generated hash.
  They are also the last two directories of the path, so a record's files stay
  together on disk.
- **`full_path`** is the storage URI with a version suffix on the end.

The file itself is outside the web root, in the project directory:

```bash
find private/media/files -type f
```

```text
private/media/files/hello/241103a630d5c/note.txt
```

That is the `private/` root doing its job: nothing serves that path directly,
which is why the read step needs the controller.

## 4. Serve the link

```bash
curl -sS -i -H "X-API-KEY: $KEY" \
  "http://127.0.0.1:8000/hello/api/files/1?v=6b1a6cf5"
```

```text
HTTP/1.1 200 OK
Host: 127.0.0.1:8000
Date: Thu, 10 Dec 2026 09:12:21 GMT
Connection: close
X-Powered-By: PHP/8.3.32
Content-type: text/plain;charset=UTF-8
Cache-Control: private
Content-Disposition: attachment; filename="note.txt"; filename*=UTF-8''note.txt
Content-Length: 25

hello from a stored file
```

`display_file()` typed the answer from the stored bytes, sent `Content-Length`,
and made it a download named after the row's `title`. Three things it decides,
not you:

- **`inline` is opt-in and narrow.** `display_file($uri, $name, inline: true)`
  gives an inline disposition for raster images and PDFs only; every other type
  stays an attachment. A page type — HTML, SVG, XML, JS — is always an
  attachment, so a stored document can never become script on your origin.
- **`Cache-Control: private`** comes with both dispositions: a browser may hold
  it, a shared cache may not.
- **The `?v=` suffix is on the link, not in the stored name.** It is
  `mgr_version_suffix()` — the current time in hexadecimal — and `full_path`
  carries it so a replaced file at a fixed name gets a new URL. Every read
  method drops the query string before touching the disk, which is why the same
  URI both identifies the file and works as a link.

## 5. Delete it

```bash
curl -sS -i -H "X-API-KEY: $KEY" -X POST --data-urlencode 'id=1' \
  http://127.0.0.1:8000/hello/api/files/delete
```

```text
HTTP/1.1 200 OK
Host: 127.0.0.1:8000
Date: Thu, 10 Dec 2026 09:12:21 GMT
Connection: close
X-Powered-By: PHP/8.3.32
Content-Type: application/json; charset=utf-8

{"status":1,"message":"File deleted."}
```

The endpoint removes the file first and the row second, so a row that cannot be
removed is a visible leftover rather than a link to nothing. Either way the link
is dead:

```bash
curl -sS -i -H "X-API-KEY: $KEY" \
  "http://127.0.0.1:8000/hello/api/files/1?v=6b1a6cf5"
```

```text
HTTP/1.1 404 Not Found
Host: 127.0.0.1:8000
Date: Thu, 10 Dec 2026 09:12:21 GMT
Connection: close
X-Powered-By: PHP/8.3.32
Content-Type: application/json; charset=utf-8

{"status":0,"message":"No file with that id."}
```

## 6. When the upload fails

Send it something it must not store:

```bash
printf '<?php echo 1;\n' > shell.php
curl -sS -i -H "X-API-KEY: $KEY" -F 'file=@shell.php' \
  http://127.0.0.1:8000/hello/api/files/create
```

```text
HTTP/1.1 400 Bad Request
Host: 127.0.0.1:8000
Date: Thu, 10 Dec 2026 09:12:21 GMT
Connection: close
X-Powered-By: PHP/8.3.32
Content-Type: application/json; charset=utf-8

{"status":0,"message":"The filetype you are attempting to upload is not allowed."}
```

The `400` and that sentence are the whole point of the `$error` argument:
`upload_file()` and `put_file()` do not throw on a refused or unstorable file.
They return `null` and put the reason in `$error` — a caller that only tests the
return value gets a silent failure. Nothing was written, in the table or on
disk:

```bash
psql -h 127.0.0.1 -p 55432 -U tutorial -d tutorial \
  -c 'select count(*) from attachment;'
```

```text
 count
-------
     0
(1 row)
```

```bash
find private/media/files -type f
```

```text
(no output)
```

Two things still throw, and both are programming errors rather than upload
failures: a missing `field_name`, `module` or `hash` (`InvalidArgumentException`),
and an `$extra_data` key naming a column the library owns (`id`, `model_name`,
`model_hash`, `file_name`, `full_path`).

## 7. The other 404: the row is there, the file is not

The `404` in step 5 is the endpoint's: it looked for a row and found none. The
read rule answers a second, quieter `404` when the row survives and the file
under it went missing — a restore that skipped `private/`, a manual cleanup, a
failed move. Upload one more and take the file away behind the row's back:

```bash
curl -sS -i -H "X-API-KEY: $KEY" -F 'file=@note.txt' \
  http://127.0.0.1:8000/hello/api/files/create
```

```text
HTTP/1.1 200 OK
Host: 127.0.0.1:8000
Date: Thu, 10 Dec 2026 09:12:21 GMT
Connection: close
X-Powered-By: PHP/8.3.32
Content-Type: application/json; charset=utf-8

{"status":1,"message":"File stored.","response":{"id":2,"file_name":"note.txt","url":"\/hello\/api\/files\/2?v=6b1a6cf5"}}
```

```bash
psql -h 127.0.0.1 -p 55432 -U tutorial -d tutorial \
  -c 'select id, model_name, full_path from attachment;'
```

```text
 id | model_name |                          full_path
----+------------+-------------------------------------------------------------
  2 | hello      | private/media/files/hello/169fc75d69e3c/note.txt?v=6b1a6cf5
(1 row)
```

```bash
mv private/media/files/hello/169fc75d69e3c/note.txt /tmp/removed-by-hand.txt
```

```bash
curl -sS -i -H "X-API-KEY: $KEY" \
  "http://127.0.0.1:8000/hello/api/files/2?v=6b1a6cf5"
```

```text
HTTP/1.1 404 Not Found
Host: 127.0.0.1:8000
Date: Thu, 10 Dec 2026 09:12:21 GMT
Connection: close
X-Powered-By: PHP/8.3.32
```

Status and nothing else: no body, no `Content-Type`, no `Cache-Control`. A
refused path and an unreadable file are logged at `error`; a file that is simply
not there is not, because that is not a fault. This is also the answer
`display_image()` gives for anything that is not a raster image — it used to
answer a 1×1 PNG, which hid a missing file from the caller.

## What you just learned

- Two libraries, two jobs: `upload_lib` moves and serves bytes,
  `attachment_lib` writes the row that gives them an owner — one row per
  `(model_name, model_hash, file_name)`.
- `$public_file: false` stores under `private/media/files`, outside the web
  root, where only a controller can read it. The URI in the row is the only
  thing a read method may be given.
- `full_path` carries the version suffix; `display_file()` types the answer,
  sends `Content-Length`, and refuses a page type as inline. A missing file is a
  `404` with no body, not a placeholder image.
- A failed store is `null` plus `$error` — `upload_file()`, `put_file()` and the
  attachment equivalents answer that way, and a falsy check alone throws the
  reason away.

## Next

**Package your module** — `09-package-your-module.md`: the same `hello` module
turned into something another project can install — a `module.json`, a table
prefix it can defend, the registry in `application/config/modules.php`, and
`manager/tools modules verify` as the gate.

## Reference

- `framework/docs/design/14-uploads-and-images/` — the design record behind
  these two libraries: the staging-and-promotion order, the read rule, why
  `display_image()` answers `404`, and the private root.
- The `mgr-helpers-libraries` skill — where a library goes (three files) and how
  a project subclass changes a default such as `$private_path`.
- `system/libraries/MGR_Upload_lib.php` and
  `system/libraries/MGR_Attachment_lib.php` — the two classes this tutorial
  drives.
- `system/docs/upgrading/` — the release notes, one file per release: the note
  for the release that ships these signatures is where the same changes are
  listed for a project that already uploads.
