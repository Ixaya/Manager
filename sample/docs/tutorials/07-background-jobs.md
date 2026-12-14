# Background jobs and cron

Start a command that takes seconds from a request that answers in milliseconds,
keep its output in a log of its own, and see how a failure inside it stays
visible.

This assumes `04-first-endpoint.md` (a key in `X-API-KEY`) and
`05-typed-model.md` (the `message` model the job writes through).

## A CLI controller is a controller

The command is a controller like any other, with one base class difference: it
does not answer HTTP at all.

`application/modules/hello/controllers/Work.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Work extends APP_Cli_Controller
{
	public function run(string $seconds = '5'): void
	{
		$seconds = max(1, min(30, (int) $seconds));

		echo date('Y-m-d H:i:s') . ' hello/work started (' . $seconds . 's)' . PHP_EOL;

		sleep($seconds);

		$this->load->model('hello/message');
		$id = $this->message->create('Background job finished at ' . date('Y-m-d H:i:s'));

		echo date('Y-m-d H:i:s') . ' hello/work finished: message ' . (int) $id . PHP_EOL;
	}
}
```

`APP_Cli_Controller`'s constructor checks `is_cli()` and stops anything else, so
the URL that would reach this method answers a `403` before the method exists.
The class also carries a dispatch guard: an uncaught exception inside `run()`
goes to stderr as a labelled block and the process exits `1`, which is what a
scheduler reads.

Run the same command in a shell and it blocks for its full duration — the
contrast at the end of the tutorial measures it. A request that did that inline
would hold the connection for as long as the job runs, and a proxy with a
shorter timeout would cut it and retry, running the job twice. That is the case
for handing it off.

## 1. The wrapper a job starts

The helper does not run the command itself: it starts `bin/cli_run.sh` — the
same wrapper your own shell runs — from the process serving the request. That
process is not in your project root: the scaffold's router (`bin/router.php`)
changes into the document root before the front controller loads, and the child
inherits that directory. So `public_path` has to be absolute. With the relative
value the previous tutorials leave in place, the job writes this and dies before
PHP starts:

```text
Could not open input file: public/index.php
```

The wrapper ships the paths of the deployment it was written for. This is the
file with its three paths pointing at your own project:

```text
#!/bin/bash

# Path to php binary
php_bin="$(command -v php)"
# Path to website public folder
public_path="$(cd "$(dirname "$0")/.." && pwd)/public"
# Deprecated in most cases: ENVIRONMENT is handled via .env; only use when a custom env file (e.g. .env.dev) is required
# export CI_ENV=dev

all_args=("$@")

# Replace this shell with nice + php (saves a process)
exec /bin/nice -n 10 $php_bin -f $public_path/index.php "${all_args[@]}"
```

`public_path` resolves to your own `public/` from whichever directory the child
starts in. The third path is `nice`, on the last line, and it is the one that
fails first where a system keeps it somewhere else: the shell reports the
missing binary and exits `127` before PHP is reached.

```text
$ bash bin/cli_run.sh manager/health_checks
bin/cli_run.sh: line 13: /usr/bin/nice: No such file or directory
$ echo $?
127
```

```bash
command -v nice
```

```text
/bin/nice
```

That is why the `exec` line above reads `/bin/nice`: it is the path the
environment this tutorial was run in has. Where `command -v nice` prints
`/usr/bin/nice` — the shipped default, and the usual case — leave the line
alone.

One more value, in `.env` this time, decides where a job's output goes. The
helper logs one file per job under the project's log root, and `MGR_LOG_PATH`
moves that root from beside the project to inside it. From your project root:

```bash
sed -i "s|^MGR_LOG_PATH=.*|MGR_LOG_PATH=$PWD/application/logs|" .env
sed -n '/^MGR_LOG_PATH/p' .env
```

```text
MGR_LOG_PATH=/app/application/logs
```

`mgr_log_path()` trims a trailing slash before appending the stream, so `…/logs`
and `…/logs/` are the same value. The file name comes from the URI segments, so
this job writes `application/logs/cli/hello_work_run.log`.

## 2. The endpoint that queues it

`application/modules/hello/controllers/api/Jobs.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Jobs extends APP_Rest_Controller
{
	public function index_get(): void
	{
		$this->load->model('hello/message');

		$rows = $this->message->get_all(fields: 'id, body', limit: 1, order_by: 'id DESC');

		$this->response([
			'status' => 1,
			'message' => 'Latest message retrieved.',
			'response' => ['latest_message' => $rows[0] ?? null],
		], REST_Controller::HTTP_OK);
	}

	public function index_post(): void
	{
		$this->load->library('async_exec_lib');

		$this->async_exec_lib->cli_run_uri('hello/work/run', [8]);

		$this->response([
			'status' => 1,
			'message' => 'Job queued.',
			'response' => ['job' => 'hello/work/run', 'seconds' => 8],
		], REST_Controller::HTTP_ACCEPTED);
	}
}
```

`cli_run_uri($uri, $args)` takes the same URI the command line takes, argument
by argument. Each argument is URL-encoded and then shell-escaped, and the
wrapper is invoked as `nohup … >> <log> 2>&1 &`: nothing a caller sends can
become a second shell command, and the request does not wait for the result. The
response is `202 Accepted` — the job was accepted, not completed, which is the
only honest status for a hand-off.

## 3. Ask for it, and watch for the mark

```bash
curl -sS -i -w '\ntime_total=%{time_total}s\n' -H "X-API-KEY: $KEY" \
  -H 'Accept: application/json' -X POST http://127.0.0.1:8000/hello/api/jobs
```

```text
HTTP/1.1 202 Accepted
Host: 127.0.0.1:8000
Date: Wed, 09 Dec 2026 11:19:33 GMT
Connection: close
Content-Type: application/json; charset=utf-8

{"status":1,"message":"Job queued.","response":{"job":"hello\/work\/run","seconds":8}}
time_total=0.053869s
```

Fifty-four milliseconds. The job has not finished — it has just started, in a
process the request no longer owns. The endpoint that reports the job's mark
reads the newest message, so it is `null` right now:

```bash
curl -sS -H "X-API-KEY: $KEY" -H 'Accept: application/json' \
  http://127.0.0.1:8000/hello/api/jobs
```

```text
{"status":1,"message":"Latest message retrieved.","response":{"latest_message":null}}
```

Eight seconds later, the same two commands tell a different story. First the
mark:

```text
{"status":1,"message":"Latest message retrieved.","response":{"latest_message":{"id":1,"body":"Background job finished at 2026-12-09 05:19:42"}}}
```

and then the log the helper wrote for it:

```bash
cat application/logs/cli/hello_work_run.log
```

```text
2026-12-09 05:19:34 hello/work started (8s)
2026-12-09 05:19:42 hello/work finished: message 1
```

Two lines, one per `echo`, from a process that ran after the response was sent.
The row it left is the proof that survives the log rotation:

```bash
psql -h 127.0.0.1 -p 55432 -U tutorial -d tutorial \
  -c 'select id, body from message where deleted = 0 order by id;'
```

```text
 id |                      body
----+------------------------------------------------
  1 | Background job finished at 2026-12-09 05:19:42
(1 row)
```

## 4. The anti-patterns this replaces

**Waiting for it inline.** The same command in the foreground, timed:

```bash
/usr/bin/time -f 'wall=%es' bash bin/cli_run.sh hello/work/run 8
```

```text
2026-12-09 05:19:44 hello/work started (8s)
2026-12-09 05:19:52 hello/work finished: message 2
wall=8.09s
```

Eight seconds of wall time, and the shell waited for all of it. Inline in a
request that is eight seconds of a held connection, a proxy timeout waiting to
happen, and a retry that runs the job a second time.

**`exec()` by hand.** The shape looks shorter, and every one of these is wrong:

```php
exec('php public/index.php hello/work/run ' . $_POST['seconds']);
```

An argument from the request is concatenated into a shell command, so a caller
who controls it controls the shell. The request waits for the whole job, and a
retry runs it again. There is no log the next person can read, no exit code, and
no escaping — every one of those is a decision the helper already made.

**A CLI controller without the guard or an exit code.** Take `extends
CI_Controller` instead of `APP_Cli_Controller` and the same method answers over
HTTP: the URL does not 403, it *runs the job* inside a web request, for whoever
types it, with the web user's identity. A controller that is meant for a
scheduler has to say so in its first line of behaviour, not in a comment.

A failure inside the job, by contrast, is loud. The guard writes the exception
to the job's own log and exits `1`:

```text
2026-12-09 05:19:52 hello/work_option started (1s)
**ERROR(500)**
status: 0
message: ERROR: lastval is not yet defined in this session
error[heading]: A Database Error Occurred
error[errno]: 55000/7
error[file]: vendor/ixaya/manager/system/core/MGR/Model.php
error[line]: 819
error[query]: SELECT LASTVAL() AS ins_id
```

That block came from a version of this job that stored its mark through
`manager_option`, a key/value table with no id column: the model's insert
succeeded and then asked the database for an insert id that did not exist. The
process exited `1`. The final command writes through the `message` model, whose
table has one. The point of the block is the shape: a background job that fails
is a log entry and a non-zero exit, which is what a scheduler or a monitor can
act on.

## 5. The scheduler runs the same URI

The `cron` module that ships in the scaffold is a CLI controller called
`Crons_example`, and its first line documents the whole contract:

```text
#crontab: */5 * * * * /bin/nice -n 10 /home/example/app/bin/cli_run.sh cron/crons_example/send_example >> /home/example/logs/crons/send_example.log
```

The scheduler calls the same wrapper with the same URI a request would use: one
code path, two entries. What changes is only who starts it and where its output
goes. The example's own body is a sketch — it loads a model that does not ship —
so the file to copy is its shape, not its content: read the last processed id
from `manager_option`, process a bounded batch, write the new id back, and echo
one line per run.

## What you just learned

- A command is a controller that extends `APP_Cli_Controller`; the base refuses
  HTTP and the dispatch guard turns an exception into stderr plus exit `1`.
- `cli_run_uri()` starts it with `nohup`, escaped arguments and one log file per
  job; the request answers `202` in milliseconds while the work continues.
- The child starts in the document root, not in your project root, so the
  wrapper needs an absolute `public_path`; `MGR_LOG_PATH` decides where the
  job's output lands.
- The mark that proves a job ran belongs in the database, not only in the log.
- `exec()` by hand buys you a shell injection, a blocked request and no exit
  code; a CLI controller without the guard runs the job for anyone with the URL.

## Next

**Uploads and attachments** — `08` turns a `multipart/form-data` request into a
stored file with an attachment row and a versioned link, using the same API key
and the same envelope you have used since `04`.

## Reference

- The `mgr-cli-modules` skill — CLI controllers in full: the module layout,
  cross-module loading, and the guard.
- `system/libraries/MGR_Async_exec_lib.php` — `cli_run_uri()`,
  `cli_run_lib()`, and the log naming.
- `system/package/modules/manager/controllers/Tools.php`, `cli_exec` — the
  in-process library entry point used in the previous tutorial.
- `sample/application/modules/cron/controllers/Crons_example.php` — the cron
  shape, with its crontab line.
