---
title: "Where a module is written"
description: "How a first-party module is added to the Ixaya/manager-modules monorepo, gated, released with a tag, and mirrored to its own package repository by the split."
lang: en
nav_label: "Adding a module"
group: reference
order: 2.5
minutes: 8
---

# Where a module is written

A first-party module is written in one repository,
[Ixaya/manager-modules](https://github.com/Ixaya/manager-modules), in
`packages/<name>/`. The directory name **is** the module name: the gate refuses a
manifest whose `name` does not match its directory. `packages/demo` is the
shortest working reference of the contract — one route, one migration with its
reverse, one permission and two language files.

`Ixaya/manager-module-<name>` is not where you write. It is a **generated
mirror**, rebuilt by the split from `packages/<name>/`; a commit made there is
lost on the next split. Read it, never write it.

## 1. Add the package directory

```bash
mkdir -p packages/<name>
```

`packages/<name>/` carries:

- `module.json` — the manifest, contract v1. The fields and their rules are
  [the module contract](/modules/contract).
- `composer.json` — the package, with `"type": "ixaya-manager-module"` and the
  `homepage` and `support` fields pointing at `Ixaya/manager-module-<name>`.
- `README.md` — what the module is, for the person who installs it.
- The module's own directories, whichever it uses: `controllers/`, with a nested
  `controllers/api/` for endpoints that answer JSON; `models/`, `views/`,
  `libraries/`, `helpers/`, `language/`, `config/`; and
  `migrations/<connection>/` when it owns tables.
- `tests/` and `phpunit.xml` — the suite, when the module ships one.
- `phpstan.neon` — the static-analysis config, when the module ships one.

## 2. Pass the gate

```bash
php tools/validate-modules.php
```

It prints one line per problem — `module: field: reason` — and closes with
`0 error(s) over <n> module(s)` when the tree is clean (today:
`0 error(s) over 4 module(s)`); the exit code is 1 otherwise.
`php tools/self-test.php` is the reason to trust it: it runs the gate against a
scratch copy and asserts both directions — an untouched tree and a brand-new
module without `migrations/` must pass, and one broken manifest per rule must
fail naming the module and the field.

## 3. Commit to `main`

The `ci` workflow runs on every push to `main` and on every pull request, in four
jobs:

- **`contract v1 gate`** — `php tools/validate-modules.php`, and
  `php tools/self-test.php` on top of it.
- **`php syntax`** — `php -l` over every file under `packages/`.
- **`phpstan`** — every module that ships a `phpstan.neon`, inside a consumer
  project built with `bash tools/ci-consumer-project.sh`.
- **`phpunit suites`** — every module that ships a `phpunit.xml`, against a
  PostgreSQL service, once the framework's migrations and the module's own have
  created the schema. A module with no `phpunit.xml` is reported as a notice:
  neither a pass nor a failure.

## 4. Release: a tag

The version lives in the manifest and the tag repeats it.

```bash
# 1. the version in the manifest, e.g. packages/wiki/module.json: "0.4.0" → "0.4.1"
# 2. the changelog entry, for the person consuming the package
git commit -am "Release 0.4.1: …"
git tag -a wiki-v0.4.1 -m "manager-module-wiki 0.4.1"
git push origin main refs/tags/wiki-v0.4.1
```

Tags are `<module>-v<MAJOR.MINOR.PATCH>`. A plain `0.4.1` tag is not a release: it
names a version without naming the module, and every module here shares one tag
namespace. On a tag push, `ci` runs
`php tools/validate-modules.php --tag=<module>-v<X.Y.Z>` and refuses the release
when the manifest does not say that same version.

## 5. What the split produces

The `split` workflow runs on the same push, and with no other step:

- **The default branch** of `Ixaya/manager-module-<name>` (`main`) is set to
  `git subtree split -P packages/<name> main` and **force-pushed** on every push
  to `main` here. It is a mirror, and a commit made there is lost on the next
  split.
- **The tag** `<X.Y.Z>` is the released version, pushed **without** `--force`. If
  that tag already exists in the package repository the split fails, on purpose:
  bump the version.
- **Packagist** is told by the repository's webhook, indexes `<X.Y.Z>`, and
  `composer require ixaya/manager-module-<name>` sees it.

The mirror's history is the history of that directory, including the commits from
before the module moved into this monorepo, because the subtree kept them.

## What a commit cannot do

Three things are per module and happen once, outside a commit:

- **Create the package repository and its deploy key.** It is platform work: the
  split pushes to a repository that has to exist, with a key that has to be in the
  `SPLIT_DEPLOY_KEYS` secret — a JSON map `{module: private key}`, one key per
  repository, because GitHub refuses to reuse a key in two.

  ```bash
  GITHUB_TOKEN=… IXAYA_MODULE_KEYS=~/.ixaya/module-deploy-keys tools/new-module.sh <name>
  ```

  It creates `Ixaya/manager-module-<name>`, generates that repository's deploy
  key, adds it with write access and rebuilds the secret whole (a secret cannot be
  read back). It is idempotent, prints no key material, and refuses to run when a
  module already in `packages/` has no key in `IXAYA_MODULE_KEYS` — rather than
  ship a map that would break that module's split.
- **Put the package on Packagist.** It needs a browser session:
  <https://packagist.org/packages/submit>. That single submission also installs
  the GitHub service hook (`push` and `repository_advisory`), so nothing else has
  to be added by hand.
- **Shorten a manifest the gate rejects.** The wording is the module owner's: a
  `description` over the contract's 160 characters stops the module at the gate
  until someone rewrites it.

A green check is not proof that the mirror moved: `ci` proves the manifest, the
syntax, the static analysis and the suites, and `split` — a separate workflow that
needs the deploy keys — is what publishes.
