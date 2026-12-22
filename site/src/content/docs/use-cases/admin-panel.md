---
title: "Use case: a backend with an admin panel"
description: "Staff sign in on pages, manage records through a JSON API, and see only what their group allows — one module, one table, two front doors."
lang: en
nav_label: "Admin panel"
order: 1
group: use-cases
minutes: 8
---

# Use case: a backend with an admin panel

A back office where staff sign in through a rendered page and manage records, while the same data is served to a
small JavaScript panel through a JSON API gated by group.

## What you touch, in order

1. **The first credential.** One-shot claim on the fresh database, so you can sign in before any screen exists.
   [Authentication](/docs/guides/auth).
2. **The stack and a first page.** Scaffold once, bring the instance up, migrate, and see a page answer.
   [Start](/start).
3. **The table.** One migration creating the record and its audit columns, with the `enabled` / `deleted` pair a
   soft-deleting model expects. [Schema changes and migrations](/docs/guides/migrations).
4. **The model.** `MY_Model` subclass with `$soft_delete = true`, the tenant column if the back office is
   multi-client, and a `get_list`-shaped read for the table screen. [Models and database access](/docs/guides/models).
5. **The API.** Controllers under `controllers/api/`, key-gated by default, with `group_methods` level gating on the
   actions that change records. [REST endpoints](/docs/guides/rest-endpoints).
6. **The pages.** A controller extending `APP_Site_Controller` for the shell, `load_view()` for the content, and the
   list screen rendered server-side. [Pages, views and forms](/docs/guides/pages-and-forms).
7. **The response rules.** A failure that answers `200`, a list without `total`, or a sort with ties will all be
   found by the client before they are found by you. [API practices](/docs/guides/api-practices).
8. **The verification.** A probe module against the running instance before you trust the change: authenticated,
   never bypassed. [Live probes](/docs/guides/probes).

## What you do not need

- **A session on the API side.** The admin panel authenticates with a key, so the endpoint stays sessionless and the
  page owns the session. Mixing the two is the usual source of "works in the browser, refused from the app".
- **A second table for permissions.** Groups are rows in the tables the auth stack already ships; a `group_methods`
  entry covers an action and a group name is enough for a back office this size.
- **A cache layer.** Add it when a list screen measurably hurts, not before: nothing in this case is expensive at
  the size where a back office starts. [Cache and websockets](/docs/guides/cache-and-websockets) is there when it
  changes.
- **A queue or background worker.** A request that saves one record is fast enough; a report that takes minutes is
  when [CLI and modules](/docs/guides/cli-and-modules) enters, not before.
- **Any change to the package.** Everything above is project code: a subclass, a config copy, a module directory.

## Next

Open [Authentication](/docs/guides/auth) first — nothing else on this list can be tried without a credential.
