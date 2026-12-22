---
title: Docker and operations
description: "Run the stack through docker_manage.sh: instances, database profiles, bind flags, commands inside a container, and the log channels."
lang: en
nav_label: Docker and operations
order: 10
group: guides
---

# Docker and operations

Every operation against the stack goes through one wrapper, `docker_manage.sh`. The wrapper exists because
the compose file needs four per-instance files and two bind flags that compose itself never validates, and a
raw `docker compose` call skips all of it silently: the container keeps running whatever it already had.
This guide covers bringing the stack up, running commands inside it, and the observations that prove the
wiring took effect.

## When to use this

Use it whenever you build, start, stop or exec into the stack; when an edit to a PHP file appears to have no
effect; when a log looks empty and you cannot yet trust that it is empty; or when a container restarts.

Not for editing the files under `docker/` — hard rules, env var placement and build gotchas are in
`sample/docs/development/docker-internals.md`. Picking a database driver is
`sample/docs/development/database.md`; sizing memory on a real host, `docker-tuning.md`; server readiness and
backups, `docker-server.md`. Writing endpoints and writing live probes are separate guides, and both assume
the stack is already up.

## Steps

### 1. Name the instance and create its four files

The instance name is what compose uses as the project name, so it selects the env files, the secret files and
the published ports. It is lowercase `[a-z0-9_-]` and it matches the basename of your files in
`docker/env/<instance>.*`; the wrapper aborts on anything else. Everything created here is ignored by version
control: `docker/env/` and `docker/secrets/` track only the `sample.*` templates.

```bash
cp docker/env/sample.env         docker/env/<instance>.env
cp docker/env/sample.docker.env  docker/env/<instance>.docker.env
cp docker/env/sample.priv.env    docker/env/<instance>.priv.env
chmod 600 docker/env/<instance>.priv.env

openssl rand -hex 24 > docker/secrets/<instance>.valkey_password
openssl rand -hex 24 > docker/secrets/<instance>.db_password
openssl rand -hex 24 > docker/secrets/<instance>.db_root_password
chmod 600 docker/secrets/<instance>.*
```

`<instance>.env` carries the docker overrides; the base non-secret config lives in `.env.<instance>` at the
app root, shared with a non-docker run, and the wrapper aborts when it is missing. `db_root_password` is only
needed by a bundled database profile. Then paste the generated passwords into `<instance>.priv.env`.

### 2. Build, then start only the profiles you need

The core services — `php`, `nginx`, `valkey-state`, `valkey-cache`, plus the one-shot `init` and `nginx-init`
— always run. Everything else is a profile: `ws` and `cron` are server-side, the database profiles are a
choice, and `tools` exists only while its addon key is set.

```bash
./docker_manage.sh -e <instance> build
./docker_manage.sh -e <instance> --profile <mysql|mariadb|postgres> up -d
```

Add `--profile ws --profile cron` for a server-shaped run.

### 3. Add the bind flags while you are editing the tree

`-b` mounts the application source from `CODE_BIND_PATH` over the baked image code; `-m` mounts a framework
checkout's `system/` from `MANAGER_BIND_PATH` over the vendored copy. Both paths live in
`<instance>.docker.env`, resolve against `docker/` rather than your shell's directory, and the wrapper aborts
when a flag is passed without its path instead of falling back to baked code.

```bash
./docker_manage.sh -e <instance> -b up -d        # app code live
./docker_manage.sh -e <instance> -b -m up -d     # app + framework live
```

The two flags are independent and each covers only its own layer, so an edit to one layer without its flag is
a silent no-op. They also mount a development ini that turns timestamp validation back on, so edits apply on
the next request. `public/`, `vendor/` and `bin/` are never bound: an `index.php` or Composer change needs a
rebuild. Never use either flag on a production instance.

### 4. Run commands inside a container

Framework and module commands run through `bin/cli_run.sh`, never through a bare `php` on the host or in the
container.

```bash
./docker_manage.sh -e <instance> exec php bash /var/www/html/bin/cli_run.sh manager/tools/help
./docker_manage.sh -e <instance> exec php bash /var/www/html/bin/cli_run.sh manager/health_checks
./docker_manage.sh -e <instance> logs -f php
```

`manager/tools/help` prints every framework command with its arguments. Static analysis and the test suite
run through the separate `tools` service:
`./docker_manage.sh -e <instance> run --rm tools vendor/bin/phpstan analyse`.

Nothing runs as root by default. `php`, `ws`, `cron` and `cli` start as `APP_USER:APP_GROUP` from the
instance's `docker.env` (`www-data:www-data` when unset), and every `exec` and `run` inherits it without a
flag. An explicit `-u root` leaves root-owned files the application identity can then neither write nor read,
and it fails silently: a dropped log write, or a permission error much later.

### 5. Recreate a service after editing an env file

A value loaded through `env_file:` is fixed into the container's process environment when the container is
created. Editing the file and re-issuing a request tests the old value; `restart` reuses the container without
re-reading it.

```bash
./docker_manage.sh -e <instance> -b -m --profile <db> up -d --force-recreate <service>
```

### 6. Read the log channels

There are three, and they do not overlap: container stderr (`docker logs <instance>-php-1`, where PHP's
`error_log` lands), the application log under `/var/log/manager/app/` inside the container, and the in-process
capture a probe performs. An empty application log means either nothing happened or writes are being dropped,
so check the destination first:

```bash
./docker_manage.sh -e <instance> exec php bash /var/www/html/bin/cli_run.sh manager/tools/log_check
```

## How to check it works

- `docker ps -a` lists the containers as `<instance>-*`, for example `local-php-1`. Read this before tearing
  down a stack you did not just bring up: a `down` issued under the wrong instance name exits 0 with no
  output, which is not evidence that the target was empty.
- `docker inspect <instance>-php-1 --format '{{json .Mounts}}'` prints the mount list, which is the only
  direct answer to "did the bind flag apply". A flag that did not take leaves no symptom at all.
- `docker exec <instance>-php-1 grep -n "<symbol you just edited>" /var/www/html/...` prints the matching
  lines when the container reads your tree, and nothing when it reads a baked copy. An absence counts only
  after the same channel has produced a positive.
- `log_check` prints `running as`, `directory`, `threshold`, `today's file`, `file state` and
  `append test ok`, then the line `[ ok ] log writes land for this user.` A `FAILED` append test means every
  entry is being dropped and every other channel is meaningless.
- `manager/tools/env_check` prints one line per key as `KEY source=… set=yes|NO len=N`, naming which source
  won without printing the value. A key at `set=NO` is missing, not empty.

<!-- verify: the two output shapes above are transcribed from system/package/modules/manager/controllers/Tools.php,
not captured from a run; this environment has no container runtime. -->

## Common errors

| What you see | Why | What to change |
|---|---|---|
| An edit has no effect | `opcache.validate_timestamps=0` is baked into every image, and the flag for that layer was missing | Recreate the service with `-b` or `-m`, or reload the FPM master with `kill -USR2 1` |
| The log file exists and stays empty | The application identity cannot append, usually a root-owned file left by an explicit `-u root` run | `./docker_manage.sh -e <instance> up -d init` re-owns the volume without restarting anything else |
| A config value behaves as if it never loaded | `.priv.env` reaches the application as a mounted file, so `printenv` cannot see it by design | Run `manager/tools/env_check` |
| The core services are created but never started | The one-shot `init` service failed | `docker logs <instance>-init-1` |
| A container restarts, or drops every connection | A hard memory cap was reached and the process was killed, with nothing in the application log | `docker events --since 1h --filter event=oom` |
| `no such service: tools` | `TOOLS_BIND_PATH` is empty or absent in `<instance>.docker.env`, so the addon file was not passed | Set it — the template uses `..` for the project root |
| The wrapper exits before compose runs | A required env, secret or bind path is missing, or the instance name is invalid | The fatal line names the file or the path to fix |

## Next

- `/docs/guides/probes` — call the running instance end to end with a real API key.
- `/start` — create the instance files and reach a first request from nothing.
- Deeper reference, by path: `sample/docs/development/docker.md` for setup, deploy and troubleshooting;
  `docker-internals.md` for env var placement; `docker-tuning.md` for memory caps;
  `docker-server.md` for server readiness and the bundled databases.
