# Your first module

Add a module of your own, with one controller and one view, answered at
`/hello/index` over HTTP and from the command line.

This assumes `01-first-page.md`: a project that answers on
`127.0.0.1:8000`.

## How a module is put together

A module is a directory under `application/modules/`. Inside it, the
subdirectories the framework looks in are the same ones an application has —
`controllers/`, `views/`, `models/`, `libraries/`, `helpers/`, `config/`,
`language/`, `migrations/` — created only when the module needs them:

```text
application/modules/hello/
├── controllers/
└── views/
```

Everything the module needs sits inside that directory, which is what makes a
module a unit you can read, copy, or remove as one.

## 1. Create the controller

`application/modules/hello/controllers/Hello.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Hello extends APP_Site_Controller
{
	public function index(): void
	{
		$this->load_view('index', ['title' => 'Hello from a module']);
	}
}
```

```text
$ ls application/modules/hello/controllers
Hello.php
```

The file name is the class name — the framework finds a controller by its
file — and the `BASEPATH` guard in the first lines is what keeps the file from
being executed straight off the web server.

`APP_Site_Controller` is the scaffold's page controller: it sets the `site`
container and nothing else, so a page rendered through it is wrapped by
`application/views/site/layout.php`. `load_view()` is the framework's way in —
it resolves that layout, renders the view inside it, and passes your data
along; `$this->load->view()` would skip the layout entirely.

## 2. Create the view

`application/modules/hello/views/index.php`:

```php
<h1><?= html_escape($title) ?></h1>
<p>This page is served by the <code>hello</code> module.</p>
```

```text
$ find application/modules/hello -type f | sort
application/modules/hello/controllers/Hello.php
application/modules/hello/views/index.php
```

`$title` is the value the controller passed. A view name resolves inside the
module that renders it first, so `index` here is the module's own view and not
a same-named one at the application level. Views are exempt from the
`BASEPATH` guard: they are only ever included by a controller.

## 3. Ask for the page over HTTP

The server from the first tutorial is still running. Ask it for the page:

```bash
curl -sS -i http://127.0.0.1:8000/hello/index
```

```text
HTTP/1.1 200 OK
Host: 127.0.0.1:8000
Date: Wed, 09 Dec 2026 07:46:38 GMT
Connection: close
X-Powered-By: PHP/8.5.8
Content-type: text/html; charset=UTF-8

<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Hello from a module</title>
</head>
<body>
<header></header>
<h1>Hello from a module</h1>
<p>This page is served by the <code>hello</code> module.</p>
<footer></footer>
</body>
</html>
```

No entry in `application/config/routes.php` was involved. The URI is
`/{module}/{controller}/{method}`, the controller named after the module may
be left out, and the method defaults to `index`: `/hello/index` is
`Hello::index`. `/hello` alone answers the same page.

## 4. Run the same controller from the command line

```bash
bash bin/cli_run.sh hello/index
```

```text
<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
...
<h1>Hello from a module</h1>
<p>This page is served by the <code>hello</code> module.</p>
<footer></footer>
</body>
</html>
```

The command line takes the same URI the browser did, and gets the same page
out of the same class: nothing in `Hello` knows which entry point called it.
That is what makes a scheduled job and a page share one code path — the job
runs `hello/index` and receives exactly what a browser would. The longer form
`bash bin/cli_run.sh hello/hello/index` works too: same controller, spelled
out.

## What you just learned

- A module is a self-contained directory; the controller named after it is
  reachable at `/{module}/{method}`, with no routing table to maintain.
- `load_view()` renders a page inside the container's layout, and a view name
  resolves inside the module that renders it.
- One controller answers both entries, because the URI is the same on both
  sides.
- The inverse also exists: a command that must never be reachable over the
  web extends `APP_Cli_Controller`, whose constructor refuses HTTP outright.

## Next

**Your first table and its migration** — `03-first-migration.md`: the module
gets a table of its own, versioned by a migration.

## Reference

- The `mgr-web-controllers` skill — the page controller contract: containers,
  layouts, `load_view()`, request language.
- The `mgr-cli-modules` skill — CLI controllers, the module layout, and
  cross-module loading.
- `docs/development/frontend-theming.md` — turning the shipped bare layout
  into a real theme.
