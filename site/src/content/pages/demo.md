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
