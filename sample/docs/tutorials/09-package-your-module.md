# Package your module

Turn the `hello` module into something another project can install: one file
that says what the module is, one list that decides whether it runs, and one
command that fails when either of them is wrong.

This assumes `02-first-module.md` and `03-first-migration.md` — the `hello`
module with its page and its `message` table. It also assumes a project on the
release that ships the module registry, `2.5` and later: `10-upgrade-safely.md`
is how a `2.4.x` project gets there. The commands run from the project root and
the server from `01-first-page.md` answers on `127.0.0.1:8000`; absolute paths in
the output below are shortened to the project root, since yours will differ.

## A directory is not a registration

Until this contract, the module's directory *was* its registration: if
`application/modules/hello/` was there, it routed and it migrated. That is fine
while you are the only one writing modules and you own the deployment; it fails
open the day a module arrives from somewhere else, because installing it is
enough to start serving its routes.

The contract adds two pieces, and both are opt-in:

- **`module.json`** at the module root, beside `controllers/`. It says what the
  module is, which release it is written for, and which table names it claims.
- **`application/config/modules.php`** in the project. It says which modules are
  enabled. Until it lists a module, the module is a directory and nothing more.

A project that leaves the registry off behaves exactly as it did before this
release, and the manifests sit there unread.

## 1. Write the manifest

`application/modules/hello/module.json`:

```json
{
	"name": "hello",
	"contract": 1,
	"version": "0.1.0",
	"manager": "^2.5",
	"title": "Hello module",
	"description": "A page, a table and a migration, packaged so another project can install them.",
	"license": "MIT",
	"tables": ["message"]
}
```

Seven fields are required of a module a project installs, and each one is
checked:

| Field | Rule |
|---|---|
| `name` | `[a-z][a-z0-9_]{1,40}` and identical to the directory name — it is the key for routes and for migrations |
| `contract` | integer; the version of *this* contract the module speaks. `1` is what this release understands |
| `version` | the module's own `MAJOR.MINOR.PATCH` |
| `manager` | the framework release the module is written for, as a constraint such as `^2.5` |
| `title` | at most 60 characters |
| `description` | one sentence, at most 160 characters |
| `license` | an SPDX identifier: `MIT`, `Apache-2.0`, … |

`tables` is optional and the one this module needs; `requires`, `provides` and
`entrypoint` are the other three, and a module that publishes a port or an
extension point uses them (the whole field list is in the contract).

The file is JSON on purpose: reading a manifest must never execute a third
party's code. And an **unknown field is an error, not a warning** — a
misspelled optional field would otherwise switch a feature off silently, and
the publisher is the one who can see the mistake, which is why the message
lists everything v1 does accept:

```bash
bash bin/cli_run.sh manager/tools/modules verify hello
```

```text
[FAIL] hello: dependencies: unknown field; v1 accepts only name, contract, version, manager, title, description, license, requires, provides, tables, entrypoint
[warn] hello: manager: not checked: the installed framework version is unknown, the constraint is '^2.5'

1 error(s), 1 warning(s) over 5 module(s)
```

The `[warn]` line is about a different field, and step 3 explains it. A field
that is present but malformed is the same kind of answer: `"version": "1.0"`
reports `[FAIL] hello: version: must be a MAJOR.MINOR.PATCH version`.

## 2. Declare the tables it creates

`tables` is a list of prefixes, not of table names: it is the namespace the
module claims. The check reads the module's own migrations and compares each
`create_table()` with that list, so it has something to say about the module as
it is, not as it was meant to be. Before the manifest exists, the same command
has already told you that the folder alone does not satisfy the contract:

```bash
bash bin/cli_run.sh manager/tools/modules verify hello
```

```text
[FAIL] hello: module.json: no manifest file at the module root

1 error(s), 0 warning(s) over 5 module(s)
```

Declare the prefix you wish you had:

```json
	"tables": ["hello_"]
```

```text
[FAIL] hello: tables: migration 20261209014638_Hello_message.php creates 'message', outside the declared prefixes: hello_
[warn] hello: manager: not checked: the installed framework version is unknown, the constraint is '^2.5'

1 error(s), 1 warning(s) over 5 module(s)
```

The line names the file, the table and the claim, because all three are the
answer. `hello_` is the prefix a module published from scratch should use — and
this module does not use it: tutorial 3 created `message` without a prefix, and
an applied migration is never edited. A manifest describes the tables its
migrations actually create, so this one declares the namespace it was born with:

```json
	"tables": ["message"]
```

```bash
bash bin/cli_run.sh manager/tools/modules verify hello; echo "exit=$?"
```

```text
[warn] hello: manager: not checked: the installed framework version is unknown, the constraint is '^2.5'

0 error(s), 1 warning(s) over 5 module(s)
exit=0
```

A prefix is a prefix: `message` also covers a later `message_history`, which is
why the entry is not the name of one table. What the check buys you is the thing
a directory cannot: two modules that both claim `message` now collide in a
command instead of in your database. It is a regex over `create_table()` calls —
a gate for the obvious mistake, not a substitute for review.

## 3. Two versions and a contract

Three fields in the manifest look like the same idea and are not:

- **`contract: 1`** answers "does this framework understand my manifest and my
  conventions". It changes only on a contract break, and a module asking for `2`
  does not activate against a `1` framework.
- **`version`** is the module's own number. It moves when the module changes, on
  the module's schedule, whatever the framework does.
- **`manager`** is the framework release the module is written for — a release
  line, not a package version. `^2.5` is what the scaffold's own three manifests
  declare.

The `[warn]` line in each of those answers is the third field reporting itself.
This checkout installed the package from a branch, so there is no release
number to compare `^2.5` against; the contract makes that "not checked" instead
of a failure that would redden every module in a development tree. An install
whose metadata carries a release number answers the constraint and prints no
such line. Warnings never change the exit code; errors do.

`version` and `manager` are required of a module a project installs — like this
one. A module that ships **with** the framework declares neither: its version is
the framework's and its constraint comes from the release tag, which is why the
`manager` column below reads `-`.

## 4. Verify before you hand it the switch

`verify` reads manifests and needs nothing else — it works with the registry
off, which is the point: you check the module before you give it the switch.
Without an argument it covers the whole project, which here is five modules:

```bash
bash bin/cli_run.sh manager/tools/modules verify
```

```text
[warn] admin: manager: not checked: the installed framework version is unknown, the constraint is '^2.5'
[warn] auth: manager: not checked: the installed framework version is unknown, the constraint is '^2.5'
[warn] cron: manager: not checked: the installed framework version is unknown, the constraint is '^2.5'
[warn] hello: manager: not checked: the installed framework version is unknown, the constraint is '^2.5'

0 error(s), 4 warning(s) over 5 module(s)
```

The count line is every module the command read; the problems it lists are the
ones in scope, which is why the scoped run in step 2 reported one line while
this one reports four. `verify` exits non-zero when any manifest fails, so it is
a gate that can run in CI rather than a command someone remembers to read.

The inventory of the same five:

```bash
bash bin/cli_run.sh manager/tools/modules list
```

```text
Module registry: OFF — nothing is enforced (5 module(s) in the module locations)

  admin            1.0.0    contract 1   unchecked  …/tutorial-app/application/modules/admin
  auth             1.0.0    contract 1   unchecked  …/tutorial-app/application/modules/auth
  cron             1.0.0    contract 1   unchecked  …/tutorial-app/application/modules/cron
  hello            0.1.0    contract 1   unchecked  …/tutorial-app/application/modules/hello
  manager          -        contract 1   unchecked  …/tutorial-app/vendor/ixaya/manager/system/package/modules/manager
```

The last column is where each module was found: your own `application/modules/`,
then the package's `modules/`, then the package's own
`system/package/modules/`. `unchecked` is the honest state of a module in a
project that has not turned the registry on: the manifest was read, nothing was
enforced. The four states are `unchecked` (registry off), `enabled`, `disabled`
(listed and switched off) and `invalid` (a rule failed).

`verify --lint` adds the isolation pass, which is about class names rather than
manifest fields: a module may not publish a class the framework already declares
— that is how a subclass replaces a library for the whole application — nor a
`MY_`/`APP_` class, which belong to `application/core/`.

## 5. Register it, and turn the registry on

The project's own policy lives in `application/config/modules.php`. The
scaffold ships it with the switch off; the two edits are the switch and the list:

```php
$config['modules_registry'] = true;

$config['modules'] = [
	'admin'   => ['enabled' => true],
	'auth'    => ['enabled' => true],
	'cron'    => ['enabled' => true],
	'hello'   => ['enabled' => true],
	'manager' => ['enabled' => true],
];
```

`manager` is not optional: the command-line tools you are running live in that
module, so a list without it switches off the commands that would repair the
list. `modules_strict`, further down, decides how a refusal looks — `false` (the
default) answers 404, `true` answers 503 so a misconfigured install fails
loudly. Either way the refusal is logged with the module and the reason.

The registry needs a hook, because the framework has to be told when to ask. It
ships commented out in `application/config/hooks.php`; uncomment this
registration (the `locations()` and `init()` blocks in the same file are two
other jobs — `locations()` is what first-party modules need to route):

```php
$hook['post_controller_constructor'][] = [
	'class'    => 'MGR_Bootstrap',
	'function' => 'modules',
	'filename' => 'MGR_Bootstrap.php',
	'filepath' => APPMGRPATH . 'hooks/',
];
```

`post_controller_constructor`, not `pre_controller`: CodeIgniter calls
`pre_controller` before it builds the controller, so there is no super-object to
load a library or read config from. This hook still runs before the requested
method, which is what a refusal needs.

## 6. Off, then on

With the switch on and `hello` listed with `enabled => true`, the page answers:

```bash
curl -sS -o /dev/null -w 'GET /hello/index -> %{http_code}\n' http://127.0.0.1:8000/hello/index
```

```text
GET /hello/index -> 200
```

The module also still has its migration target:

```bash
bash bin/cli_run.sh manager/tools/plan
```

```text
vendor:ixaya:manager:system:package:modules:manager:default current:20261207120000 latest:20261207120000 pending:0
application:default      current:- latest:- pending:0
modules:hello:default    current:20261209014638 latest:20261209014638 pending:0
```

Change one word in the list:

```php
	'hello'   => ['enabled' => false],
```

```bash
curl -sS -i http://127.0.0.1:8000/hello/index
```

```text
HTTP/1.1 404 Not Found
Host: 127.0.0.1:8000
Date: Thu, 10 Dec 2026 09:39:32 GMT
Connection: close
X-Powered-By: PHP/8.3.32
Content-Type: application/json

{"status":0,"message":"The page you requested was not found.","error":{"heading":"404 Page Not Found"}}
```

That 404 is the whole contract in one response: the folder was there the whole
time. What changed was the project's decision. The migration half follows the
same word — `hello` is no longer a target:

```bash
bash bin/cli_run.sh manager/tools/plan
```

```text
vendor:ixaya:manager:system:package:modules:manager:default current:20261207120000 latest:20261207120000 pending:0
application:default      current:- latest:- pending:0
```

`enabled` is the word for both halves, which is worth knowing before the day a
migration "does not run". The inventory says the same, and the log says why:

```bash
bash bin/cli_run.sh manager/tools/modules list
```

```text
Module registry: ON (5 module(s) in the module locations)

  admin            1.0.0    contract 1   enabled    …/tutorial-app/application/modules/admin
  auth             1.0.0    contract 1   enabled    …/tutorial-app/application/modules/auth
  cron             1.0.0    contract 1   enabled    …/tutorial-app/application/modules/cron
  hello            0.1.0    contract 1   disabled   …/tutorial-app/application/modules/hello
  manager          -        contract 1   enabled    …/tutorial-app/vendor/ixaya/manager/system/package/modules/manager
```

```bash
grep -h "MGR_Module_lib: module" application/logs/log-$(date +%F).log | tail -n 1
```

```text
ERROR - 2026-12-10 03:39:33 --> MGR_Module_lib: module 'hello' is not enabled in application/config/modules.php
```

Put it back and the page returns:

```bash
curl -sS -o /dev/null -w 'GET /hello/index -> %{http_code}\n' http://127.0.0.1:8000/hello/index
```

```text
GET /hello/index -> 200
```

One thing that surprises people on the way here: the route refusal is the hook's
job. With the registry on, `hello` switched off and that registration commented
out again, the page answers `GET /hello/index -> 200` while `plan` still leaves
the module out — the migration filter reads the config directly, the refusal
does not.

## 7. The entry you cannot leave out

A list that forgets `manager` takes the command-line tools with it, and that is
the one mistake that removes the tool you would use to see the mistake:

```bash
bash bin/cli_run.sh manager/tools/modules list; echo "exit=$?"
```

```text
**ERROR(404)**
status: 0
message: The controller/method pair you requested was not found.
error[heading]: Not Found
exit=1
```

The way back in is the switch itself, which is why the file keeps a comment
saying so: turn `modules_registry` off, list `manager`, turn it on again.

```bash
bash bin/cli_run.sh manager/tools/modules list hello
```

```text
Module registry: OFF — nothing is enforced (1 module(s) in the module locations)

  hello            0.1.0    contract 1   unchecked  …/tutorial-app/application/modules/hello
```

## What you just learned

- A module is a directory plus `module.json`; the project's
  `application/config/modules.php` decides whether that directory runs, routes
  and migrates. Presence is not registration.
- The manifest declares the module's own `version`, the release it is written
  for (`manager`), the contract it speaks (`contract: 1`) and the table prefixes
  it owns. Unknown fields are errors, not ignored.
- `modules verify` is the gate: scoped to one module while you package it,
  project-wide in CI, non-zero on any error, and usable with the registry off —
  so you verify before you switch anything.
- The switch has two halves and one hook: an unlisted or disabled module stops
  routing and stops being a migration target, and the `MGR_Bootstrap::modules()`
  hook is what turns the answer into a 404 (or a 503 with `modules_strict`).

## Next

**Upgrade your project safely** — `10-upgrade-safely.md`: from a `2.4.x` install
to the release that ships this contract, with the behaviour changes that break a
working project, the checks to run before `composer update`, and the `grep`s
that find your call sites.

## Reference

- `framework/docs/modules/contract-v1.md` — the contract in full: the eleven
  fields, the five rules the registry checks, ports, and what v1 deliberately
  leaves out.
- `system/package/modules/manager/module.json` — the one module that ships
  **with** the framework, and the manifest shape it declares.
- `system/libraries/MGR_Module_lib.php` — the registry: `enabled()`, `all()`,
  `verify()`, `routing_refusal()` and the rules behind each message.
- `system/hooks/MGR_Bootstrap.php` — `modules()` and the other two
  registrations, `locations()` and `init()`.
- The `mgr-cli-modules` skill — how a module is laid out, and how a controller is
  reachable from both the web and the command line.
