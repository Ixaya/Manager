# Testing your application: the suite you inherit

The scaffold does not ship an empty `tests/` directory. It ships an integration
suite that boots the whole framework once, talks to a real database, and covers
the auth stack row by row — and it is yours to extend from the first commit.

This assumes `01-first-page.md` (a project that boots) and
`03-first-migration.md` (a schema the tests can hit).

## Why this suite is integration and not mocks

A mocked model proves the mock works. These tests boot `public/index.php`,
dispatch a CLI route into an output buffer, and then reach the running instance
through `$this`, exactly as a controller or a model does:

```text
tests/
├── Bootstrap.php        boots the framework once per process
├── support/             CITestCase, AuthTestCase, DynProbeFixture, MigrationBuilderHarness
├── reports/logs/        JUnit output (phpunit.xml)
└── unit/
    ├── example/         "Example Tests"  — DB-free smoke check
    ├── auth/            "Auth"           — DB-backed, the worked reference
    ├── env/             "Env"
    ├── models/          "Models"
    ├── migrations/      "Migrations"
    ├── tools/           "Tools"
    ├── core/            "Core"
    └── modules/         "Modules"
```

Two consequences worth internalising before you write the first test:

- **The database is real.** A test that writes, writes. Fixtures are namespaced
  and self-cleaning (a marker in a column, removed in `tearDown()`), which is why
  the suite can run against a development database without leaving debris — and
  why it must never run against production.
- **Pick the base class, not `TestCase`.** `CITestCase` gives you a booted
  framework with no database; `AuthTestCase` extends it, loads the auth model and
  adds fixture helpers for the identity tables. Extending
  `PHPUnit\Framework\TestCase` throws away the super-object and you end up
  rebuilding it badly.

## 1. The testing environment is its own pair of files

`tests/Bootstrap.php` sets `CI_ENV=testing`, so the env layer reads
`.env.testing` instead of `.env`, plus `.env.testing.priv` for the database
block. The committed file is not a secret; the private one is, and it is
gitignored.

```text
.env.testing         # committed: APP_ENV=local, logging threshold, non-secret knobs
.env.testing.priv    # gitignored: DB_NAME, DB_USER, DB_PASS, DB_HOST, DB_PORT, DB_DRIVER, …
```

`APP_ENV=local` in `.env.testing` is deliberate: it makes PHP errors surface in
the PHPUnit output instead of being logged and swallowed. Set it to `testing`
when the noise gets in the way of the report — the *file* is still chosen by
`CI_ENV=testing`, so this only changes error display.

Two things bite on a fresh machine:

- **The schema has to exist.** Migrate the test database with the same
  environment the tests will use, not the development one:

  ```bash
  CI_ENV=testing REQUEST_METHOD=GET php -f public/index.php manager/tools/migrate
  ```

- **`DB_HOST` reaches your database from where PHPUnit runs.** In the container
  stack the database answers to its service name; from a host shell it is
  `127.0.0.1`. The `.env.testing.priv` block is per-runner for exactly that
  reason, and process environment outranks both files when you need a one-off.

## 2. Run the cheap suite first

The `Example` suite needs no database. It is the "is the harness installed
correctly?" check, and it should be the first thing you run in a new checkout:

```bash
php phpunit.phar --testsuite "Example Tests"
```

```text
PHPUnit 12.5.48 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.3.32
Configuration: …/phpunit.xml

..                                                                  2 / 2 (100%)

Time: 00:00.001, Memory: 30.10 MB

OK (2 tests, 2 assertions)
```

A green `Example` suite means the bootstrap boots, the framework resolves, and
the runner reads your `phpunit.xml`. Everything else in the suite assumes that.

## 3. Then the reference suite

`Auth` is the worked example of the integration pattern — 57 tests over login,
lockout, registration, activation, groups, remember-me, password reset and
deletion, all against a real schema:

```bash
php phpunit.phar --testsuite Auth
```

```text
PHPUnit 12.5.48 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.3.32
Configuration: …/phpunit.xml

.........................................................         57 / 57 (100%)

Time: 00:02.416, Memory: 32.10 MB

OK (57 tests, 157 assertions)
```

Read a few of them before writing your own: `tests/unit/auth/LoginAttemptsTest.php`
shows how the suite proves a lockout without waiting ten minutes, and
`tests/unit/auth/RememberMeTest.php` shows the fixture style for the token
tables. They are the template, not the framework's private business.

## 4. Add a suite of your own

A module's own tests go in their own directory, and the directory needs a
`<testsuite>` entry in `phpunit.xml` — create both, or PHPUnit will run the file
under another suite's name and you will wonder why `--testsuite` ignores it.

```xml
    <testsuite name="Reports">
      <directory>tests/unit/reports</directory>
    </testsuite>
```

`tests/unit/reports/ReportsSyncLibTest.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * The scheduled report sync counts what it reports on: one tenant's rows, or
 * every tenant's when no tenant is named.
 */
class ReportsSyncLibTest extends CITestCase
{
	private const MARKER = 't17-note-';

	protected function setUp(): void
	{
		$this->load->database();
		$this->load->library('reports/reports_sync_lib');
	}

	protected function tearDown(): void
	{
		$this->db->like('body', self::MARKER, 'after');
		$this->db->delete('note');
	}

	private function seed_note(int $client_id): void
	{
		$this->db->insert('note', [
			'client_id' => $client_id,
			'body' => self::MARKER . bin2hex(random_bytes(4)),
			'create_date' => date('Y-m-d H:i:s'),
		]);
	}

	public function test_counts_every_tenant_when_none_is_named(): void
	{
		$this->seed_note(101);
		$this->seed_note(102);

		$this->assertSame(2, $this->reports_sync_lib->sync_all(1));
	}

	public function test_counts_one_tenant_when_named(): void
	{
		$this->seed_note(101);
		$this->seed_note(102);

		$this->assertSame(1, $this->reports_sync_lib->sync_all(1, 101));
	}
}
```

Four conventions, all of them load-bearing:

- `$this->load->database()` in `setUp()`: `CITestCase` gives you the framework,
  not a connection. A test that reads a table without it fails with a property
  error, not a helpful message.
- The fixture is **namespaced** (`t17-note-`) and removed in `tearDown()`. That
  is what lets the suite share a development database safely.
- Test methods are named for the behaviour, in `snake_case`, because the
  `--testdox` output is what a human reads.
- `BASEPATH` guard on the file, tabs, no `declare(strict_types)` — the same
  conventions as every other file in `application/`.

## 5. Red first

Run it before the code exists. The one that asserts tenant scoping fails,
because `sync_all()` has no tenant argument yet — extra arguments to a
user-defined method are ignored rather than an error, which makes the failure a
plain wrong number:

```bash
php phpunit.phar --testsuite Reports
```

```text
.F                                                                   2 / 2 (100%)

There was 1 failure:

1) ReportsSyncLibTest::test_counts_one_tenant_when_named
Failed asserting that 2 is identical to 1.

…/tests/unit/reports/ReportsSyncLibTest.php:47
…/phpunit.phar:3316

FAILURES!
Tests: 2, Assertions: 2, Failures: 1.
```

That is the test doing its job: it says what the code was supposed to do, and
`2 is identical to 1` names the exact defect. Now the fix — a nullable second
parameter, and one `where`:

```php
	public function sync_all(int $days, ?int $client_id = null): int
	{
		$CI = &get_instance();
		$CI->load->database();

		$since = date('Y-m-d H:i:s', time() - ($days * 86400));

		$CI->db->where('create_date >=', $since);

		if ($client_id !== null) {
			$CI->db->where('client_id', $client_id);
		}

		return (int) $CI->db->count_all_results('note');
	}
```

## 6. Green

```bash
php phpunit.phar --testsuite Reports --testdox
```

```text
..                                                                  2 / 2 (100%)

Reports Sync Lib
 ✔ Counts every tenant when none is named
 ✔ Counts one tenant when named

OK (2 tests, 2 assertions)
```

The `--testdox` form is the one to paste into a pull request: the sentence per
test is the claim, and `OK` is the proof.

## How to check it

The pair is the check, and it is one command each. Against the code without the
fix:

```bash
php phpunit.phar --testsuite Reports >/dev/null 2>&1; echo "exit=$?"
```

```text
exit=1
```

Against the fix:

```bash
php phpunit.phar --testsuite Reports >/dev/null 2>&1; echo "exit=$?"
```

```text
exit=0
```

Pass condition: the first run must fail **on the assertion you wrote**, with the
message you expect. A test that passes before the fix is not testing the fix; a
test that fails for another reason (an undefined property, a missing connection)
is telling you about the harness, not about your code. Read the message, not just
the exit code.

## 7. One file, one test

While iterating, name what you want:

```bash
php phpunit.phar --filter test_counts_one_tenant_when_named --testdox
```

```text
.                                                                   1 / 1 (100%)

Reports Sync Lib
 ✔ Counts one tenant when named

OK (1 test, 1 assertion)
```

A single file works too, and it needs an absolute path (the CLI boot changes
directory to `public/`, so a relative path resolves nowhere useful). The suite's
own `--testdox` and `--filter` flags are safe: the bootstrap pins the CLI
arguments so PHPUnit's flags never become route segments and `404` the boot.

## Common errors

**`Class "CITestCase" not found`.** The test extends a base the bootstrap loads
by path; the file must live under `tests/unit/…` and be run through
`phpunit.xml`, not executed directly.

**`Undefined property: …::$db`.** `CITestCase` does not open the database. Call
`$this->load->database()` in `setUp()`.

**Tests pass alone and fail in a suite.** Fixtures left behind: a test that
inserts without a namespaced marker and a `tearDown()` delete will collide with
the next one. Namespace the marker, delete by it.

**`--testsuite Reports` runs nothing.** The directory exists but `phpunit.xml`
has no `<testsuite>` entry for it — or the entry points at the wrong directory.

**A lockout test that hangs.** Do not sleep through a real lockout window; the
`Auth` suite's `LoginAttemptsTest` shows how to set the attempt state through the
model and assert the answer.

**Errors in the output but tests "pass".** `.env.testing` sets `APP_ENV=local`,
so PHP notices surface; a test that relies on a suppressed warning will look
green locally and break under `APP_ENV=testing`. Fix the notice, not the
setting.

## What I could not verify here

- **Running the suite through the container `tools` service.** This worker has no
  Docker daemon, so `docker_manage.sh … run --rm tools vendor/bin/phpunit` was not
  exercised; the runs above used a PHPUnit phar on the host against a database on
  the host, with `.env.testing.priv` pointing at it. The suite, the bootstrap and
  the environment layer are the same ones the container runs — what changes is
  who starts PHP and where the database lives.
- **A second database engine.** Everything here ran on one engine; the suite has
  migrations that care about cross-engine collations, and those paths were not
  exercised. The project's `docs/development/database.md` describes the per-engine
  rows to switch.

## What you just learned

- The scaffold's suite is an integration suite: it boots the framework once and
  hits a real database, with namespaced self-cleaning fixtures.
- `CITestCase` (no database) and `AuthTestCase` (auth tables plus fixtures) are
  the two bases; extend one of them, never `TestCase` directly.
- The testing environment is `.env.testing` plus `.env.testing.priv`; the schema
  must be migrated with `CI_ENV=testing` before the DB-backed suites can run.
- Each directory under `tests/unit/` needs its own `<testsuite>` entry, and the
  `--testdox` output is the artifact worth pasting — one sentence per behaviour.
- A test that never failed proves nothing: write it first, read the failure, then
  fix the code.

## Where to go next

This is the end of the guided series; the reference material it was built from is
next:

- `docs/development/testing.md` — the harness in full: the base classes, the
  fixture pattern, the per-suite map.
- `docs/development/database.md` — the per-engine rows (character set, collation,
  locale) that a test run has to match.
- The package's own skills — `mgr-auth`, `mgr-models`, `mgr-migrations`,
  `mgr-rest-controller`, `mgr-cli-modules`, `mgr-cache-websockets`,
  `mgr-helpers-libraries`, `mgr-web-controllers`, `mgr-docker-ops`,
  `mgr-live-probes`, `mgr-code-style` — are the conventions this whole series
  applies.
- `docs/documentation.md` — how to add a document to this set without the
  navigation drifting.

## Reference

- `sample/tests/Bootstrap.php` — the one boot every suite shares.
- `sample/tests/support/CITestCase.php`, `AuthTestCase.php` — the two bases.
- `sample/phpunit.xml` — suites, the JUnit report, and the strictness flags
  (`failOnWarning`, `failOnRisky`) that make a sloppy test a failure.
- `sample/docs/development/testing.md` — authoring conventions and the
  per-suite map.
- `sample/tests/unit/auth/` — the reference suite, thirteen files of worked
  integration tests.
