---
title: "Tutorials"
description: "Tutorials in order, each ending in something that runs: a page, a module, a table, REST, permissions, sessions, tenancy, cache, CLI, deploy and tests."
lang: en
nav_label: "Tutorials"
order: 4
tutorials:
  - number: 1
    slug: "01-first-page"
    title: "Up and running: serve your first page"
    builds: "A project that answers with a page of your own"
    minutes: 10
    requires: "PHP 8.3 or newer, Composer (or the Docker stack)"
  - number: 2
    slug: "02-first-module"
    title: "Your first module"
    builds: "A module with a controller, a view and a route, reachable from the web and from the CLI"
    minutes: 15
    requires: "1"
  - number: 3
    slug: "03-first-migration"
    title: "Your first table and its migration"
    builds: "A table owned by your module, created and versioned by its own migration"
    minutes: 20
    requires: "2"
  - number: 4
    slug: "04-first-endpoint"
    title: "Your first REST endpoint"
    builds: "A JSON endpoint that requires an API key"
    minutes: 20
    requires: "2, 3"
  - number: 5
    slug: "05-typed-model"
    title: "A typed model: CRUD with the base model"
    builds: "A model with create, read, update, soft delete and history"
    minutes: 30
    requires: "3, 4"
  - number: 6
    slug: "06-users-and-groups"
    title: "Users, groups and permissions"
    builds: "A group, a user, and an endpoint that requires a permission"
    minutes: 25
    requires: "4"
  - number: 7
    slug: "07-background-jobs"
    title: "Background jobs and cron"
    builds: "A long CLI command that runs without blocking the request that started it"
    minutes: 20
    requires: "2"
  - number: 8
    slug: "08-uploads"
    title: "Uploads and attachments"
    builds: "A file upload, a versioned link to download it, and a delete that removes it"
    minutes: 25
    requires: "4, 5"
  - number: 9
    slug: "09-package-your-module"
    title: "Package your module"
    builds: "The module from tutorial 2 as a distributable package with a manifest, a version and a table prefix"
    minutes: 30
    requires: "2-5"
  - number: 10
    slug: "10-upgrade-safely"
    title: "Upgrade your project safely"
    builds: "A project moved to the next release by reading its upgrade note, with the checks it asks for"
    minutes: 20
    requires: "1"
  - number: 12
    slug: "12-auth-session-vs-api"
    title: "Login, session and the sessionless API"
    builds: "A page that keeps a session and an API that keeps nothing, with a lockout and a single-use reset code"
    minutes: 30
    requires: "6"
  - number: 13
    slug: "13-multi-tenant-client-id"
    title: "Multi-tenant by client_id"
    builds: "Two tenants in one database, isolated by a column and by the caller's own row"
    minutes: 30
    requires: "12"
  - number: 14
    slug: "14-cache-is-not-storage"
    title: "Cache and TTL without lying to yourself"
    builds: "A cached count that is right when the cache is cold, stale by TTL, and invalidated by the write"
    minutes: 25
    requires: "13"
  - number: 15
    slug: "15-cli-tasks-and-cron"
    title: "CLI tasks and cron, one module at a time"
    builds: "A module task the scheduler runs, with the exit codes a monitor reads"
    minutes: 25
    requires: "2"
  - number: 16
    slug: "16-production-images-and-migrations"
    title: "Putting it in production: images and migrations"
    builds: "A deploy order where the schema is current before the new code takes traffic"
    minutes: 30
    requires: "3"
  - number: 17
    slug: "17-testing-the-sample-suite"
    title: "Testing your application: the suite you inherit"
    builds: "A test of your own in the suite the scaffold ships, red before the fix and green after"
    minutes: 30
    requires: "1"
---

# Tutorials

Each tutorial ends in something that runs, and every command in it was executed before it was published.
They are ordered by dependency, not by topic: the first gets a page on the screen, and each following
tutorial builds on the project the previous one left behind.

The tutorials ship inside the package as documents under `sample/docs/tutorials/`, and this index is built
from them — number, title, what you build, how long it takes and what it requires. A tutorial is listed
here when its document is part of the release you installed, so the list never promises a page that does
not exist; reading it on the site and in `vendor/ixaya/manager/` gives you the same text.

The order runs from the first request to a deploy you can trust: serve a page, add a module, give it a
table and a migration, put a REST endpoint behind an API key, model the data properly, add users and
permissions, move slow work to the background, then keep a session apart from a stateless API, isolate
tenants by `client_id`, use the cache without letting it lie to you, run tasks from cron with the exit
codes a monitor reads, put the images in production so the schema is current before the new code takes
traffic, and write a test of your own in the suite the scaffold ships.

<!-- gate(site build): render the table from the `tutorials` array in frontmatter. Each row is
`number | title | builds | minutes + " min" | requires`, following MAPA-SITIO §2.4. Render only rows whose
document exists at sample/docs/tutorials/{slug}.md, so a row whose tutorial is not written yet stays out of
the table. `minutes` values are reading-plus-running estimates, not measurements. -->
