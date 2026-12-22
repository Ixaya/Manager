---
title: "Demo: what a fresh project answers"
description: "The page, the headers and the API answers a new Manager project returns before you write a line of code — captured on a real instance, nothing simulated."
lang: en
nav_label: "Demo"
order: 8
---

<!-- gate(t_cd9acb78): the landing page these captures show ships with the next release; publish /demo only together with it -->

# What a fresh project answers

A new Manager project is not a screenshot competition: it serves one page and an API. Both come from a
real instance — a project created from the published package plus the starter application, served with
`sh bin/server.sh`, on 2026-12-10. The response blocks below are copied from that run, and each one
carries the command that produced it, so you can reproduce it before you install anything.

## The page

![The scaffold's landing page: a heading reading "Your project is running" and two paragraphs saying the page comes from the site module and where to edit it, rendered with no styling at all.](/demo/01-scaffold-home-1280x800@1x.png)

That is the whole page: one heading, two paragraphs, and the layout's empty header and footer. The
scaffold ships **no CSS and no theme**, deliberately — a starting point you style, not a template you
have to strip. It is `application/modules/site/controllers/Home.php` rendering
`application/modules/site/views/home.php` inside `application/views/site/layout.php`: edit the view and
the page changes.

## The response behind it

```text
$ curl -sS -i http://127.0.0.1:8940/
HTTP/1.1 200 OK
Content-type: text/html; charset=UTF-8

<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Your project is running</title>
</head>
<body>
<header></header>
<h1>Your project is running</h1>
<p>This page comes from your project: the <code>site</code> module, rendered inside the scaffold's layout.</p>
<p>Edit it at <code>application/modules/site/views/home.php</code>.</p>
<footer></footer>
</body>
</html>
```

## The API is what the framework brings

Pages are yours; the framework's own surface is JSON. The health endpoint is what a probe should call,
and it needs the schema — that is why the last install step is
`bash bin/cli_run.sh manager/tools/migrate`:

```text
$ curl -sS -i http://127.0.0.1:8940/manager/api/health_checks
HTTP/1.1 200 OK
Content-Type: application/json; charset=utf-8

{"status":1,"message":"API running"}
```

Without the schema the same call answers `500` and names the missing table: `api_log` — on PostgreSQL,
`relation "api_log" does not exist`.

The shipped login endpoint is a `POST`; a `GET` is refused, which is also the fastest way to confirm the
REST layer is wired:

```text
$ curl -sS -i http://127.0.0.1:8940/auth/api/login
HTTP/1.1 405 Method Not Allowed
Content-Type: application/json; charset=utf-8

{"status":false,"error":"Unknown method"}
```

Anything else is the framework's own JSON 404, not an HTML error page:

```text
$ curl -sS -i http://127.0.0.1:8940/no-such-page
HTTP/1.1 404 Not Found
Content-Type: application/json

{"status":0,"message":"The page you requested was not found.","error":{"heading":"404 Page Not Found"}}
```

## What this demo is not

No admin UI, no login screen, no theme, no sample data: a fresh project has none of those, and drawing
them here would turn the page into a promise instead of a measurement. What you get minutes after
`composer require` is the page above and a working REST surface. Everything else you write — and the
module contract is how you plug it in. The five install steps are in [Start](/start).

The administrative front end is a template you can swap. The [slot contract](/docs/templates) is what
keeps a module working when you do, and the two reference shells that prove it can be opened and used:
[sidebar](/templates/reference-sidebar) and [top bar](/templates/reference-topbar).

## The default backoffice

The template that ships as the default is published, running, at
[/templates/admin/](/templates/admin/) — the same application a project serves, built over recorded
answers from a real instance. Two modules are mounted there from the registry, and the bar at the bottom
switches the account, the answer of the registry, the answer of a module's API, and adds a module whose
bundle is not the one its registry entry declares, so the refusal can be watched instead of believed.

- [Try it](/templates/admin/) — sign in, walk the two modules, force a route the second account may not
  open, and switch the registry to its loading, empty, error and refused answers.
- [How it is built](/docs/admin-template) — the registry it reads, the four things the host owes a
  third-party bundle, and the five refusals of its build.

## Public site and customer area

The two surfaces that are not the backoffice are their own templates, because they contradict each
other: the public area is generated to HTML at build time and indexed; the customer area needs a
session, is never cached and is never indexed. Both are published against one real API:

- [The public site](https://manager-templates-demo.pages.dev/site/) — its heading, its copy and the
  navigation the content module mounts arrive in the first response, before any JavaScript runs.
  `curl` it and look.
- [The customer area](https://manager-templates-demo.pages.dev/portal/) — sign in with one of the two
  example accounts printed on the screen. The invoices screen is contributed by a module; the second
  account also sees the activity log; the backoffice reports module never appears.
- [Both templates, and what each build refuses](/docs/templates-site-portal) — the two armazones, the
  measured weight of each build, and how a module ends up in the portal's navigation.

## Module interfaces

A module can bring its own interface, and the template does not have to know it: it declares the
bundle in its `module.json` and a decoupled backoffice reads it from `GET /modules/api/registry`.

- [Registry playground](/registry) — six recorded answers from a real instance: a module mounted after
  the operator authorized its bundle, a module left out because the caller lacks its route
  permission, `401` without a session and `403` without the registry permission.
- [Module interfaces and the registry](/docs/frontend-block) — the `frontend` block, the three filters
  that run before a module reaches the answer, the opt-in that pins a bundle's URL and digest, and
  the four things the host owes third-party JavaScript.

## Component gallery

The interface of Manager is published as a gallery you can walk: every component with all of its
variants, light and dark from the same token file, the four states side by side, and the contrast pairs
measured in the browser. It exists in both stacks — the same component names, the same props and the
same stylesheet — so a team can build the same screens in Vue or in React.

Vue 3:

- [All components](https://manager-ui-vue.pages.dev) — 27 components, two layers.
- [A module screen, assembled](https://manager-ui-vue.pages.dev/#/manager/module-screen) — the modules
  registry, a permission boundary and a list wired to the API shape, with no bespoke CSS.
- [Using the package](https://manager-ui-vue.pages.dev/#/docs) — install, permissions, and what the build
  refuses to ship.

React 19:

- [All components](https://manager-ui-react.pages.dev) — the same 27, the same props, the same words.
- [The form, both implementations](https://manager-ui-react.pages.dev/#/compare) — the same form in
  both packages, side by side, with the computed style of 35 elements compared property by property:
  875 of 875 values identical, at 1440 px light and dark and at 375 px.
- [Docs for the React package](/manager-ui-react/) — install, parity, and what its build refuses.

## Design tokens

The reference the two component sets are drawn from: every token with its value in both themes, the
contrast pairs measured in each theme, the type and space scales at their real size, and a light/dark switch
that runs on the same stylesheet the packages ship.

- [Token reference](https://manager-design-tokens.pages.dev/) — the whole contract, generated from the JSON,
  with the measured contrast table and the theme switch.
- [The tokens in the documentation](/docs/design-tokens) — install, the CSS import, the TypeScript exports,
  and the same tables generated at build time.
