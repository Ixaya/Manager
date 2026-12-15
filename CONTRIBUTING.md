# Contributing to Ixaya Manager

Manager is the HMVC framework Ixaya ships as `ixaya/manager`, a CodeIgniter 3
superset distributed only through Composer. A change here reaches every project
that installs the package on its next `composer update`.

## 1. Local setup

For a project that consumes the package, the host needs PHP 8.3 or later
(`composer.json` requires `"php": "^8.3"`) and Composer. This repository's gates
and suite run in Docker with the Compose plugin: the stack pins its own PHP
(`php:8.5.13-fpm-alpine3.24` in `sample/docker/Dockerfile`) and the extensions
it ships (`mysqli pgsql pdo_mysql pdo_pgsql pcntl sockets gd exif mbstring zip`,
`opcache`, `phpredis 6.3.0`, `msgpack 3.0.1`). A failure reproduced against a
host `php` is not yet a framework bug.

Every stack command runs from `sample/`, the scaffold that ships to each project
built on the framework. Operations that start, stop, build or exec into a
service go through `./docker_manage.sh`; `docker compose` is not called directly
(`sample/docs/development/docker.md`).

### Bring up the framework repository

Clone the repository and enter the scaffold.

```bash
git clone https://github.com/Ixaya/Manager.git
cd Manager/sample
```

Create an instance of the stack. `<instance>` is a name you pick, lowercase,
matching the files you are about to create under `docker/env/`. It selects the
env files, the secrets, the project name and the published ports, so two
instances can run side by side without touching each other.

```bash
cp docker/env/sample.env         docker/env/<instance>.env
cp docker/env/sample.docker.env  docker/env/<instance>.docker.env
cp docker/env/sample.priv.env    docker/env/<instance>.priv.env
chmod 600 docker/env/<instance>.priv.env
[ -f ".env.<instance>" ] || cp .env.sample ".env.<instance>"

openssl rand -hex 24 > docker/secrets/<instance>.valkey_password
openssl rand -hex 24 > docker/secrets/<instance>.db_password
openssl rand -hex 24 > docker/secrets/<instance>.db_root_password
chmod 600 docker/secrets/<instance>.*
```

Paths inside `<instance>.docker.env` resolve against `sample/docker/`, not your
working directory: `..` is the scaffold, `../../` is this repository.

Copy the generated values into `<instance>.priv.env`: the Valkey password goes
in `LIB_REDIS_PASSWORD` and in the `auth=` parameter of `CF_SESS_SAVE_PATH`, the
database password in `DB_PASS`. The template ships `CF_ENCRYPTION_KEY` blank;
generate it.

```bash
./docker_manage.sh -e <instance> run --rm cli -c "bash /var/www/html/bin/cli_run.sh manager/tools/generate_enc_key"
```

Then build, start with a database and migrate.

```bash
./docker_manage.sh -e <instance> build
./docker_manage.sh -e <instance> --profile postgres up -d
./docker_manage.sh -e <instance> run --rm cli -c "bash /var/www/html/bin/cli_run.sh manager/tools/migrate"
```

`--profile` accepts `mysql`, `mariadb` or `postgres`. Framework development
defaults to `postgres` with `DB_DRIVER=pdo/pgsql`. Leave the `ws` and `cron`
profiles off in development.

### Set up a project that consumes the package

A project runs this sequence once, from `README.md`:

```bash
composer require ixaya/manager
cp -r vendor/ixaya/manager/sample/. .
cp .env.sample .env
cp .env.sample.priv .env.priv
```

Then merge the `require-dev` block of the `composer.json.sample` the scaffold
left behind into your own `composer.json` and run `composer update`, not
`install`. Fill in `.env` (app name, base URL, environment, database) and
`.env.priv` (secrets); `.env.priv` is never committed.

### Run the suite

The framework tree has no suite of its own. `phpunit.xml` and `tests/` do not
exist at the repository root, and `composer.json` declares one script,
`deploy`. The suite that covers this code is the scaffold's: `sample/phpunit.xml`
and `sample/tests/`, seven suites (`Example Tests`, `Auth`, `Env`, `Models`,
`Migrations`, `Tools`, `Core`), 33 test files, and an integration run against a
real database rather than mocks. It ships to every project that installs the
package, which is why it lives in `sample/`.

What that means for your change: the suite you must pass is that one, and
framework code is verified through it, never through a host `php`. Add or extend
the case under `sample/tests/unit/<area>/`, in the suite that already covers the
area. If a case cannot be expressed there, say so in the pull request instead of
leaving it untested and unmentioned. Writing tests is covered in
`sample/docs/development/testing.md`.

These commands use the instance bound to the scaffold, which is the template's
default (`TOOLS_BIND_PATH=..`).

```bash
./docker_manage.sh -e <instance> --profile tools build tools   # once, and after Dockerfile changes
./docker_manage.sh -e <instance> run --rm tools composer install

cp .env.sample.testing.priv .env.testing.priv                  # uncomment the block for your profile
./docker_manage.sh -e <instance> --profile postgres up -d postgres
./docker_manage.sh -e <instance> run --rm -e CI_ENV=testing -e REQUEST_METHOD=GET \
    tools php -f public/index.php manager/tools/migrate

./docker_manage.sh -e <instance> run --rm tools vendor/bin/phpunit
```

`sample/vendor/ixaya/manager/` is an installed release of the package, not the
tree you are editing, so a run that uses it exercises released code and says
nothing about your change. Mount your checkout's `system/` over it:

```bash
./docker_manage.sh -e <instance> run --rm \
    -v /absolute/path/to/Manager/system:/work/vendor/ixaya/manager/system:ro \
    tools vendor/bin/phpunit --testdox
```

`--testdox` prints test names instead of dots; `--filter LoginTest` runs one
class. A single file needs its path absolute inside the container,
`vendor/bin/phpunit /work/tests/unit/auth/LoginTest.php`, because the CLI boot
`chdir()`s to `public/`.

### Gates

PHPStan runs at level 5 (`phpstan.neon`) over `system/`, `sample/application/`
and `extras/`. The fixer enforces PSR-12 with tabs (`.php-cs-fixer.php`). Both
analyse the repository root, while the `tools` service mounts the scaffold by
default, so give them a second instance pointed one level up
(`TOOLS_BIND_PATH=../../` in `sample/docker/env/<gates>.docker.env`). The bind
path is per instance and cannot be both places at once.

```bash
./docker_manage.sh -e <gates> run --rm tools composer install
./docker_manage.sh -e <gates> run --rm tools vendor/bin/phpstan analyse
./docker_manage.sh -e <gates> run --rm tools vendor/bin/php-cs-fixer check --diff
```

Both must pass before a change is finished. `check --diff` reports without
writing; `fix` writes. The image runs a newer PHP than the `^8.3` floor, so the
fixer's warning about that is expected, not a finding.

## 2. Commit messages

```
<type>(<scope>): <summary>

<why: the problem and its consequence, in 2 to 4 lines. The diff already says
which files changed.>

Refs: <card or issue>
```

Types are lowercase and come from this list, with no exceptions: `feat`, `fix`,
`perf`, `refactor`, `docs`, `test`, `build`, `ci`, `chore`. The scope is
optional and singular (`feat(modules):`, `fix(cli):`). The summary is
imperative, starts in lowercase, ends without a full stop and runs to 72
characters at most. The body says why the change exists and what goes wrong
without it; the diff already says which files changed. One commit, one change:
if the summary needs "and" to describe itself, it is two commits. `Refs:` goes
at the end when the commit closes an issue or a tracked card.

Never in a message: emojis, Markdown, a capitalized type (`Feat:`, `Fix:`,
`Chore:`), bullet lists that narrate the diff (`- Updated X`, `- Added Y`), sales
words, assistant phrasing (`This commit...`, `I have updated...`), or a tool
signature of any kind, including a co-author trailer naming an assistant.

A commit that conforms:

```
feat(language): resolve the request language once in MGR_Controller

The header, the query string and the session each carried a language, so Ion
Auth and REST messages could answer in a language other than the one the
caller asked for. Resolving it once, from MGR_LANGUAGES, makes the three
agree.
```

A commit that does not, quoted verbatim from this repository's history with
`git log -1 --format=%s 4658e74`:

```
Feat: resolve the request language once in `MGR_Controller` from the `X-Language` header, with `?language=` and the session only in `MGR_Site_Controller`, accepting only `MGR_LANGUAGES` values, and an unset `REST_LANGUAGE` follows it so Ion Auth and REST messages match the caller. Chore: remove the never-routable package `Language` controller.
```

Commit `4658e74` breaks four rules at once: the type is capitalized, the summary
is 345 characters instead of 72 or fewer, it ends with a full stop, and it
carries two unrelated changes, a `Feat:` and a `Chore:`, in a single commit. The
correct example above is the first of those two changes, written on its own.

## 3. Tags

Releases are tagged `MAJOR.MINOR.PATCH`, with no `v` prefix: `2.4.0`, `2.5.2`.
The repository carries 37 tags, none begins with `v`, and every tag from `0.5.1`
on has the three parts. `2.5.2` is the latest.

The format does not change. The scaffold's own `composer.json.sample` declares
`"ixaya/manager": "^2.0"`, and every project built from it carries a constraint
like that one: releases are resolved from these tag names as they are written.
Switching the scheme now splits the history into two families, and every release
script, changelog link and mirror that reads a version by its tag string has to
handle both. SemVer 2.0.0, which the changelog declares, also requires the three
parts; a `2.6` tag is not a SemVer version. The five tags before `0.5.1` (`0.1`
to `0.5`) were cut without the third part; they are history and are not re-cut.

Tags are annotated, never lightweight.

```bash
git tag -a <MAJOR.MINOR.PATCH> \
    -m "<one line: what the release covers>" \
    -m "<short paragraph: what changes for the consumer>"
```

The message is the point: it travels with the tag and is read on its own. One
line states the real scope of the release; the paragraph says what changes for
whoever consumes the package. No `release`, `update`, `fixes` or `varios`. Tags
published before this rule are lightweight and show the commit subject; every
new tag is annotated.

## 4. CHANGELOG.md

[CHANGELOG.md](CHANGELOG.md) sits at the repository root and is the release
history a consumer reads. It follows [Keep a Changelog 1.1.0](https://keepachangelog.com/en/1.1.0/)
and [SemVer 2.0.0](https://semver.org/spec/v2.0.0.html), and says so in its header.

- Sections, in this order, and only the ones that apply: `Added`, `Changed`,
  `Deprecated`, `Removed`, `Fixed`, `Security`.
- Newest version first, dated `YYYY-MM-DD`, with a link to the tag diff. The
  entries published so far carry the date and no link; new ones carry both.
- Write for the person who consumes the package, not for the person who wrote
  the patch: what changes in their code, their configuration or their upgrade.
  "The registry resolves the module by its Composer path" is an entry; "touched
  `MGR_Module_lib`" is not.
- No internal card or ticket identifiers in the text. They belong in the commit.
- A release with nothing visible for the consumer gets no empty section: say
  what was touched and why it does not affect them.

The file is written in Spanish today. Match the language of the section you are
extending. There is no `Unreleased` heading: entries are added with the release,
so state in the pull request what a consumer will notice, and that sentence
becomes the entry.

## 5. Pull requests

One purpose per pull request: a fix, a feature, a documentation change,
described in the same terms as the commit. Keep it small enough that a reviewer
can hold the whole change in their head; three hundred lines that do one thing
review better than forty that do three.

Tests come with the change. Add or extend the case under
`sample/tests/unit/<area>/` and paste the result of the full suite in the
description. If a case cannot be tested there, the description says why. PHPStan
and the fixer pass, as in section 1.

The commit messages follow section 2. No `wip`, `fix review` or `address
comments` commits in the branch: amend or squash before opening.

A refactor never travels with a fix. A refactor moves code without changing
behaviour; a fix changes behaviour. Together, the diff hides which line did
what, the fix cannot be reverted without the refactor, and the refactor cannot
be judged on its own. Two pull requests, refactor first.

Do not reformat files you did not change. PSR-12 with tabs is the format, and a
whole-file reformat buries the change under hundreds of lines.

Security problems go nowhere near a pull request or an issue. Follow
[`.github/SECURITY.md`](.github/SECURITY.md).

## 6. Where to start

The [README](README.md) is the entry point to the project: its Contributing
section links back to this file and to the rest of the documentation.
