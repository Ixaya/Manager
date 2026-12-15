# Contributing to Ixaya Manager

Manager is the HMVC framework Ixaya ships as `ixaya/manager`: a CodeIgniter 3
superset with a typed base model, a REST layer with API-key auth, and a
cross-engine migration builder. It is consumed as a Composer dependency, so a
change here reaches every project built on it at once.

Two parts of this repository are read as product documentation by people
outside the project: the commit history and the release tags. Both follow the
conventions below without exception.

## Contents

- [Before you start](#before-you-start)
- [Set up the project locally](#set-up-the-project-locally)
- [Quality gates](#quality-gates)
- [The test suite](#the-test-suite)
- [Commit messages](#commit-messages)
- [Tags and releases](#tags-and-releases)
- [CHANGELOG.md](#changelogmd)
- [Pull requests](#pull-requests)
- [License](#license)

## Before you start

- **Open an issue first** for anything larger than a bug fix: a new feature, a
  change to a public API, a new dependency. A pull request that arrives
  without agreement on the design usually comes back with a request to open
  the issue instead.
- **Security problems never go in an issue or a pull request.** Follow
  [`.github/SECURITY.md`](.github/SECURITY.md).
- **PHP 8.3 is the floor**, and the code is written in 8.4-era style without
  8.4/8.5-only features (property hooks, asymmetric visibility, the pipe
  operator). `composer.json` carries the version constraint; `AGENTS.md`
  carries the placement rules — where a change goes, which trees stand in for
  an application root, and what must never appear in `system/third_party/`.

## Set up the project locally

Docker is the only supported way to run the quality gates and the test suite.
The image pins the PHP version and the extension set the stack ships, so a
failure reproduced against a host `php` is not yet a framework bug. A host
`composer` or `vendor/bin/...` is not a valid run of either gate.

Every command below runs from `sample/`, the scaffold that ships to each
project built on the framework.

**1. Clone the repository.**

```bash
git clone https://github.com/Ixaya/Manager.git
cd Manager/sample
```

**2. Create an instance of the stack.** `<instance>` below is a name you pick,
lowercase `[a-z0-9_-]`, matching your files under `docker/env/`. It selects
the env files, secrets, project name and published ports, so two instances can
run side by side without touching each other.

```bash
cp docker/env/sample.env         docker/env/<instance>.env
cp docker/env/sample.docker.env  docker/env/<instance>.docker.env
cp docker/env/sample.priv.env    docker/env/<instance>.priv.env
chmod 600 docker/env/<instance>.priv.env
[ -f .env.<instance> ] || cp .env.sample .env.<instance>

openssl rand -hex 24 > docker/secrets/<instance>.valkey_password
openssl rand -hex 24 > docker/secrets/<instance>.db_password
openssl rand -hex 24 > docker/secrets/<instance>.db_root_password
chmod 600 docker/secrets/<instance>.*
```

Copy the generated values into `<instance>.priv.env`: the Valkey password goes
in `LIB_REDIS_PASSWORD` and in the `auth=` parameter of `CF_SESS_SAVE_PATH`,
the database password in `DB_PASS`. Then generate the encryption key:

```bash
./docker_manage.sh -e <instance> run --rm cli -c "bash /var/www/html/bin/cli_run.sh manager/tools/generate_enc_key"
```

**3. Build, start with a local database, and migrate.**

```bash
./docker_manage.sh -e <instance> build
./docker_manage.sh -e <instance> --profile postgres up -d
./docker_manage.sh -e <instance> run --rm cli -c "bash /var/www/html/bin/cli_run.sh manager/tools/migrate"
```

PostgreSQL is the engine framework development defaults to. MariaDB and MySQL
are supported and get their pass before a release that touches the database;
SQLite and SQL Server are supported through the same enums, without a routine
test pass.

**4. Point the tools service at this repository.** PHPStan and the fixer
analyse the repository root, while the `tools` service mounts the scaffold by
default. The key that moves it one level up is also the one that makes the
service exist at all, so set it in `docker/env/<instance>.docker.env`:

```
TOOLS_BIND_PATH=../../
```

Keep a second instance at the template's default (`TOOLS_BIND_PATH=..`, the
scaffold) for the PHPUnit suite below. The bind path belongs to an instance
and cannot be both places at once.

Never call `docker compose` directly: `docker_manage.sh` is what wires the
instance's env files, secrets and option files. Setup, profiles, deployment,
rotation and troubleshooting are in
[`sample/docs/development/docker.md`](sample/docs/development/docker.md).

## Quality gates

```bash
./docker_manage.sh -e <instance> run --rm tools composer install
./docker_manage.sh -e <instance> run --rm tools vendor/bin/phpstan analyse
./docker_manage.sh -e <instance> run --rm tools vendor/bin/php-cs-fixer fix
```

PHPStan runs at level 5 over `system/`, `sample/application/` and `extras/`
(`phpstan.neon`); the fixer enforces PSR-12 with tabs (`.php-cs-fixer.php`).
`vendor/bin/php-cs-fixer check --diff` reports formatting without writing.

Run the fixer before you commit, not after review: its output belongs in your
diff, and a formatting-only pass in a review thread hides the change being
reviewed.

The gates run on a PHP newer than the `^8.3` floor in `composer.json`;
php-cs-fixer says so at the top of its output, and that line is expected, not a
finding.

## The test suite

The framework has no suite of its own. Tests live in the scaffold —
`sample/tests/unit/` — and ship to every project that uses the framework, so a
test written there is one every consumer runs and can override. It is an
integration suite: it boots the framework and works against a real database,
not mocks.

The suites, as named in `sample/phpunit.xml`: `Example Tests`, `Auth`, `Env`,
`Models`, `Migrations`, `Tools`, `Core`.

DB-backed tests read their connection from `.env.testing.priv`, which is
gitignored. Copy the template and uncomment the block for the profile you are
running — more than the password is in there, because `DB_HOST` and `DB_DRIVER`
depend on which database profile is up:

```bash
cp .env.sample.testing.priv .env.testing.priv
```

With only the database service up, migrate through the tools service with the
same testing environment the tests will use:

```bash
./docker_manage.sh -e <instance> --profile postgres up -d postgres
./docker_manage.sh -e <instance> run --rm -e CI_ENV=testing -e REQUEST_METHOD=GET \
    tools php -f public/index.php manager/tools/migrate
```

Then run the suite. `sample/vendor/ixaya/manager/` is an installed release of
the package and does not track the tree you are editing, so mount your
checkout's `system/` over it — otherwise the run exercises released code and
tells you nothing about your change:

```bash
./docker_manage.sh -e <instance> run --rm \
    -v /absolute/path/to/Manager/system:/work/vendor/ixaya/manager/system:ro \
    tools vendor/bin/phpunit --testdox
```

One class or one method at a time:

```bash
./docker_manage.sh -e <instance> run --rm \
    -v /absolute/path/to/Manager/system:/work/vendor/ixaya/manager/system:ro \
    tools vendor/bin/phpunit --filter LoginTest
```

A single file goes in by absolute path inside the container
(`/work/tests/unit/auth/LoginTest.php`): the framework's CLI boot changes the
working directory, so a relative argument does not resolve.

Confirm the mount took before trusting a green run: grep a symbol you just
edited inside the container's copy of the file. A pass that ran the released
package is not evidence about your change.

Writing tests — the base classes, the fixtures, and the DB-free versus
DB-backed split — is in
[`sample/docs/development/testing.md`](sample/docs/development/testing.md).

## Commit messages

```
<type>(<scope>): <summary>

<why: two to four lines. The problem and its consequence, not the list of files.>

Refs: <issue>
```

- **Type**, lowercase, always one of: `feat`, `fix`, `perf`, `refactor`,
  `docs`, `test`, `build`, `ci`, `chore`.
- **Scope**, optional and singular: `feat(modules):`, `fix(cli):`.
- **Summary**: imperative mood, lowercase first letter, no final period, 72
  characters at most. The limit is a hard one — a subject that runs past it is
  not a subject any more.
- **One commit, one change.** If describing the commit needs "and", it is two
  commits.
- **Body**: why the change exists and what it costs to leave things as they
  were. The diff already says which files moved.
- **A blank line after the summary.** It is what closes the subject; without
  it git counts the next lines as part of it, and the 72-character check
  matches against the whole block.
- **`Refs:`** at the end, when an issue or a report started the work.

What each type means here:

| Type | Use it for |
|---|---|
| `feat` | a capability a project using the framework can use |
| `fix` | a defect a project using the framework can hit |
| `perf` | same behavior, less time or memory |
| `refactor` | no behavior change, internal restructuring |
| `docs` | documentation only |
| `test` | tests only |
| `build` | dependencies, Dockerfile, image pins, packaging |
| `ci` | pipelines and automation |
| `chore` | maintenance that fits none of the above |

Never in a commit message: a capitalized type; emoji or markdown; a bullet
list narrating the diff (updated X, added Y, removed Z); marketing vocabulary,
meaning any word that praises the change instead of naming it; assistant
formulas (this commit…, I have updated…, as requested…, note that…);
attribution lines added by an editor or an assistant, and co-author trailers a
tool wrote for you; the same sentence twice, in English and in Spanish.

### An incorrect message, from this repository's history

Both of these are real, and both are the pattern this document exists to stop:

```
1f5e1cc  Chore: Update Docker stack pins
7608f0a  Chore: phpfix
```

`Chore:` is a capitalized type. `Update Docker stack pins` is title case and
carries no body: from the message alone there is no way to know which pins,
why those versions, or what a project on the previous image should expect.
`Chore: phpfix` names a tool run, not a change.

Two changes in one commit, real, subject of 345 characters:

```
4658e74  Feat: resolve the request language once in `MGR_Controller` from the
         `X-Language` header, with `?language=` and the session only in
         `MGR_Site_Controller`, accepting only `MGR_LANGUAGES` values, and an
         unset `REST_LANGUAGE` follows it so Ion Auth and REST messages match
         the caller. Chore: remove the never-routable package `Language`
         controller.
```

One commit, two types, two unrelated changes: the language resolution cannot be
reverted without also reverting the controller removal.

The right type, the wrong summary:

```
87e52b2  feat: extend `log_prune` to delete aged `api_log` entries, using a config to determine retention.
```

97 characters as git reads it — the message has no blank line after the first,
so both physical lines count as the subject — and it still ends in a period. A
blank line after the summary is what separates it from the body; without one,
git keeps reading the subject.

### The shape to write instead

A subject of this repository's history that already complies:

```
0c67b4e  docs: update README to reflect new installation procedure
```

A full message of this shape, with the body doing the work:

```
fix(scaffold): read the db password from the mounted secret

The entrypoint read DB_PASS from the process environment, so a project that
follows the documented secrets layout — password in .env.priv, mounted as a
file — booted with an empty password and failed on the first query instead of
at startup. It now falls back to the mounted file when the variable is absent.

Refs: #<issue>
```

The subject states the change; the body states the consequence of not making
it. Neither repeats the diff.

### Check your message before you push

```bash
git log -1 --format=%s | grep -Eq '^(feat|fix|perf|refactor|docs|test|build|ci|chore)(\([a-z0-9_./-]+\))?: [a-z0-9]' \
  || echo "the type is missing, capitalized, or the summary does not start in lowercase"

git log -1 --format=%s | awk 'length > 72 { print "subject is " length " characters; the limit is 72"; exit 1 }
                                 /\.$/        { print "the summary ends in a period"; exit 1 }'
```

Against a commit of this repository that complies, both stay silent:

```
$ git log -1 --format=%s 0c67b4e
docs: update README to reflect new installation procedure
```

Against `87e52b2`, the second one answers:

```
$ git log -1 --format=%s 87e52b2 | awk 'length > 72 { print "subject is " length " characters; the limit is 72"; exit 1 }
                                         /\.$/        { print "the summary ends in a period"; exit 1 }'
subject is 97 characters; the limit is 72
```

## Tags and releases

- Format `MAJOR.MINOR.PATCH`, **no `v` prefix**: `2.5.2`, `2.4.4`.
- Always **annotated** (`git tag -a`), never lightweight. The message travels
  with the tag and is read; a lightweight tag is a bare pointer, and `git tag
  -n` on it prints the subject of the commit it points at instead of a message
  written for the release. Most tags published up to `2.5.2` are lightweight;
  they are history and are not re-cut. From the next release on, every tag is
  annotated.
- The message: one line stating the real scope of the release, then a short
  paragraph on what changes for whoever consumes the package. Not `release`,
  not `update`, not `fixes`. A release that only carries legal notices says
  so: "Legal notices: the package now ships LICENSE and NOTICE".
- The format does not change. Every published tag in this repository is
  written this way, and a consumer with `^2.4` in its `composer.json` reads
  releases through tags spelled exactly like that. Introducing a `v` prefix
  would give one repository two spellings for the same release, and every
  tool that reads a version out of `git tag` or `git describe` would have to
  handle both. A version is written one way here.
- A published tag is never moved, deleted or re-cut. If a release is wrong,
  it gets a new PATCH on top.
- A pull request does not bump the version and does not create a tag.
  Releases are cut by the maintainers, from `master`, once the gates and the
  suite are green.

```bash
git tag -a 2.5.3 -m "2.5.3: module registry resolves the module by its Composer path

Projects that override the registry no longer declare the module path in
application/config; an existing override keeps working unchanged."
```

## CHANGELOG.md

The repository root carries [`CHANGELOG.md`](CHANGELOG.md), in [Keep a Changelog
1.1.0](https://keepachangelog.com/en/1.1.0/) format and [Semantic Versioning
2.0.0](https://semver.org/spec/v2.0.0.html).

- Sections, in this order, and only the ones that apply: `Added`,
  `Changed`, `Deprecated`, `Removed`, `Fixed`, `Security`.
- Newest version at the top, with its date as `YYYY-MM-DD` and a link to the
  diff between that tag and the previous one.
- Each entry is written for the person consuming the package: what changes in
  their code, their configuration or their upgrade. "The registry resolves
  the module by its Composer path" — not "we touched `MGR_Module_lib`".
- No internal ticket identifiers in the text. If an audit needs them, they
  belong in the commit that made the change.
- A release with nothing visible for the consumer does not get an empty
  section: it says what was touched and why it does not affect them.
- A change that alters behavior lands with its `CHANGELOG.md` entry in the
  same pull request.

## Pull requests

- **One concern per pull request.** A refactor and a fix never share one: the
  fix has to be readable line by line against the behavior it replaces, and a
  rename in the same diff makes that review impossible. Same for a version
  bump, a formatting sweep, or a change to the Docker pins.
- **Tests come with the change.** Behavior that changed gets a test in
  `sample/tests/unit/`, run against a real database, or a stated reason in the
  pull request why a test cannot exist.
- **The commit messages conform.** A pull request whose commits are
  `Update stuff`, `wip` or `Chore:` is not reviewed until they are rewritten.
  Squash or reword before opening it — a clean history is part of the
  deliverable.
- **Say how you verified it.** In the description: the gates you ran, the
  suite and its result, and the engines you exercised. A claim that something
  works needs the output behind it.
- **A convention change lands with its copies.** If the change alters how
  code is written, `sample/` is updated in the same pull request — the
  scaffold is the canonical example every new project copies — and the
  matching skill under `system/skills/` moves with it.
- **Keep the diff to the change.** No unrelated reformatting, no style sweeps
  in `system/third_party/` (upstream-tracked: MX, the Ion Auth fork,
  REST_Controller), no committed local state.

What a review checks, in this order: that the change is in the right tree;
that both gates pass; that the suite passes on the engines the change can
touch; that behavior that changed was verified live, not only read; and that
the messages and tags being added can be read by someone outside the project.

## License

Manager is released under the MIT license ([`LICENSE`](LICENSE)). By opening a
pull request you agree that your contribution is licensed under the same
terms.
