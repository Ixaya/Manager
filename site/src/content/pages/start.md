---
title: "Start: install Manager and serve a page"
description: "Require the package, scaffold the project, create the instance files, build the stack, migrate, and a request that answers 200."
lang: en
nav_label: "Start"
order: 3
---

# Start

This is the shortest path that works: a project on the Docker stack the package ships, migrated, answering
a request on `localhost`. The complete reference (tests, live-code binding, tooling, optional services) is
`system/docs/setup.md` inside the package.

<!-- gate(t_388b2f7f): every command below is transcribed from system/docs/setup.md (sections 1-2, 5,
7-9 and 11). It was NOT executed by the author of this copy: this container has no PHP and no reachable
Docker daemon. Publish this page only after the commands have been run in one pass with the output pasted,
per MAPA-SITIO §7.4. -->

## Requirements

Docker. PHP 8.3 or newer and Composer, for step 1 only: after the scaffold, every Composer call runs inside
the stack, so the host needs neither a database engine nor PHP extensions.

## Five steps

<!-- figure(diagrams/package-to-page.svg | What each step leaves in place, from an empty project to a `200` from the stack. The five commands follow below, in order.) -->

**1. Require the package.**

```bash
composer require ixaya/manager
```

If `composer.json` already lists `ixaya/manager`, skip this step. Re-running it can reset a version
constraint somebody pinned on purpose.

**2. Scaffold the project, once.**

```bash
cp -r vendor/ixaya/manager/sample/. .
```

This copies your application's starting structure, not the framework. Then reconcile the template's
`require-dev` block into your own `composer.json` (`diff composer.json vendor/ixaya/manager/sample/composer.json.sample`).

**3. Create the environment files and secrets.**

```bash
cp .env.sample                    .env.local
cp docker/env/sample.env          docker/env/local.env
cp docker/env/sample.docker.env   docker/env/local.docker.env
cp docker/env/sample.priv.env     docker/env/local.priv.env
chmod 600 docker/env/local.priv.env

openssl rand -hex 24 > docker/secrets/local.valkey_password
openssl rand -hex 24 > docker/secrets/local.db_password
openssl rand -hex 24 > docker/secrets/local.db_root_password
chmod 600 docker/secrets/local.*
```

Paste the two generated passwords into `docker/env/local.priv.env`, and set the database block in
`docker/env/local.env` to your engine: the template ships PostgreSQL's row; MySQL's and MariaDB's are in
the comment above it. `docker_manage.sh` aborts if any of these files is missing.

Then size the encryption key to the cipher: `docker/env/local.priv.env` takes the key in `CF_ENCRYPTION_KEY`
and `.env.local` takes the cipher in `CF_ENCRYPTION_CIPHER`, which ships as `aes-128`.

```bash
openssl rand -hex 16   # 16 bytes, for aes-128
openssl rand -hex 32   # 32 bytes, for aes-256
```

Pick the cipher before the instance holds data: changing it, or the key, later leaves whatever was
encrypted under the old one unreadable.

**4. Build the stack and start it.**

```bash
./docker_manage.sh -e local --profile tools build tools
./docker_manage.sh -e local run --rm tools composer update
./docker_manage.sh -e local build
./docker_manage.sh -e local --profile postgres up -d
./docker_manage.sh -e local ps   # every service should report healthy
```

`composer update`, not `install`: the scaffold ships a lock that predates the `require-dev` block you merged
in step 2. From here on, Composer only runs through the `tools` service, which carries the same PHP version
as the runtime containers.

**5. Run the migrations.**

```bash
./docker_manage.sh -e local run --rm cli -c "bash /var/www/html/bin/cli_run.sh manager/tools/migrate"
```

## Check it works

```bash
curl -sSi http://localhost:8080/
```

A `200 OK` with a JSON body such as `{"status":1,"message":"API running"}` means the stack is up and the
schema is in place.

## If something goes wrong

- **A bare `500` with an empty body on the first request.** That is the expected state of an unmigrated
  schema. Run step 5 before judging whether the build is wrong.
- **`composer` complains about an incorrectly merged lock.** You ran `install` against the scaffold's old
  lock after merging `require-dev`. Run `composer update` once, through the `tools` service, and never edit
  the lock by hand.
- **A container exits or the stack starts without a database.** Check that you passed
  `--profile postgres|mysql|mariadb` on `up`, and that the three env files exist; the wrapper wires them
  from the instance name.

## Next

[How it works](/how-it-works) explains what you just booted. The [tutorials](/tutorials) start with a page
of your own, then a module, a table and a REST endpoint.
