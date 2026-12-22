---
title: "The default backoffice template"
description: "Renders nothing from PHP: a static Vue app that learns its navigation, routes and screens from GET /modules/api/registry and mounts bundles behind an integrity check."
lang: en
nav_label: "Backoffice template"
group: reference
order: 4
minutes: 16
---

# The default backoffice template

The backoffice is `@ixaya/manager-template-admin`, and it renders nothing from PHP. It is a Vue 3
application compiled to static files — served by any web server or CDN — that asks the API three
questions at start-up: who is asking, which modules are active for them, and what does each module's
bundle look like. Everything on the screen after that is either the template's own two screens or a
bundle a module published.

That is the point of the contract: **adding a module does not touch this template**, and turning one
off does not either. The registry is the interface.

## What it consumes

Two endpoints, and nothing else:

| Endpoint | What it answers |
|---|---|
| `POST /auth/api/login` | `{status: 1, response: {profile, api_key}}` — form-encoded `username` and `password`; a failure is `401` with a sentence |
| `GET /auth/api/profile` | the same `profile`, for a tab that already holds a key |
| `GET /modules/api/registry` | `{status: 1, response: {schema: 1, modules: [...]}}` — the modules this caller may mount |

The registry is documented in [the module frontend block](/docs/frontend-block), and it is narrower
than a manifest on purpose: `name`, `version`, `contract` and the module's `frontend` block. No tables,
no configuration, no secrets — so a template cannot render a manifest it was not given.

Three filters have already run before the answer arrives: a module whose `contract` is not 1, one whose
`manager` constraint the installed framework does not satisfy, and one whose bundle fails its integrity
declaration never appear. A fourth runs per caller: **each route arrives only if the caller's
permissions open it**, and a module whose every route is closed is left out of the answer entirely.

## The screens it owns, and the ones it does not

The template owns two screens:

- **Sign in** — `MgrLoginForm` posts the credentials; a failed attempt renders the envelope the server
  wrote, not a red banner;
- **Overview** — what the registry answered: the active modules, the routes each one opened for this
  account, the bundle entry and the digest it was authorized with.

Every other screen belongs to a module. The template's router maps a path to the route the registry
named; anything else is mounted from the bundle that claims it.

## The module host

A module publishes one ES module:

```js
export const contract = 1;

export function mount({ element, host }) {
  const controller = new AbortController();

  host.state({ variant: 'loading', title: 'Loading invoices' });

  host
    .fetch('/invoices/api/invoices')
    .then((payload) => {
      if (payload.invoices.length === 0) {
        host.state({ variant: 'empty', title: 'No invoices' });
        return;
      }
      host.state(null);
      render(element, payload.invoices);
    })
    .catch((error) => {
      if (error.httpStatus === 403) {
        host.state({ variant: 'forbidden', description: error.message, permission: 'invoices.read' });
        return;
      }
      host.state({ variant: 'error', description: error.message, error: error.envelope });
    });

  return () => controller.abort();
}
```

What the host does with those bytes is the contract:

1. **The declared bytes, or nothing.** The bundle is fetched with `credentials: 'omit'`, its digest is
   computed with `crypto.subtle` and compared against the `integrity` the registry declared, and the code
   that runs is the blob of the bytes that were hashed. Verifying and then re-fetching the URL would
   leave a window in which what runs is not what was checked. A mismatch is reported on the screen and
   nothing is executed — this is the check the demo below shows working, on a bundle that is deliberately
   not the one its registry entry declares.
2. **A closed API.** The bundle receives `{module, route, fetch, notify, navigate, state}`, frozen. `state`
   is how a module asks for one of the four states of the design system instead of drawing its own.
3. **No session token, ever.** The API key lives in the client's closure. The host hands the module a
   bound function that adds it on the way out; there is no object, property or storage entry a bundle
   could read it from, and the template does not write it to `localStorage` or `sessionStorage`.
4. **Its own API and no other.** `host.fetch` accepts a path under `/{module}/` and refuses everything
   else before a request is made, so a bundle cannot call the auth endpoints or another module's API with
   this person's session.

The deployment has to allow this in its CSP: `script-src` with the origins the module entries live on plus
`blob:` (verified code runs from a blob URL), and `connect-src` with those origins so the bytes can be
fetched and hashed. `eval` and string execution are outside the contract, and the host never uses them.

## Routing, and why there is no permission list in the browser

A route exists for a person if, and only if, the registry named it. There is no second list of
permissions in the browser that could drift from the server's, because the route table *is* the answer
the server gave.

Two consequences worth stating:

- **Turning a module off empties its routes, not just its menu entry.** Reload, and the path falls out of
  the router along with the navigation.
- **Forcing a closed route does not produce a 404.** A path that reaches into a module the person can see,
  but into a route the server did not open, is mounted anyway — the module's own request is the one that
  gets the `403`, and the screen renders that sentence with the permission it needed. The backend stays
  the only thing that answers what a person may see.

## The four states

Every screen the template draws, and every state a module asks for, is one of `loading`, `empty`, `error`
or `forbidden` — components from `@ixaya/manager-ui-vue`, not a page-local banner. `error` renders the
framework's envelope: the specific sentence the server wrote, its diagnostics once, and the HTTP class.
A suppressed 5xx — which arrives as `{status: 0, message: 'An unexpected error occurred.'}` and nothing
else — still reads as a sentence.

## Building it

```bash
npm run validate    # the slot contract: 7 admin slots offered, 0 errors
npm run test        # 48 tests: registry, router, host, client, session
npm run typecheck
npm run build       # the static backoffice, with its weight report
npm run build:demo  # the same application over recorded answers
```

`npm run build` is not a wrapper around `vite build`: it refuses the output when the container of the
published HTML is not empty, when `noindex` is missing, when the asset paths do not carry the mount
point, when the module host and its view are not loaded on demand, or when a byte of the demonstration
is in the product. It then prints what it publishes, per chunk, with gzip.

The current build: entry `108.9 kB` (gzip 40.3), styles `66.3 kB` (gzip 8.3), the module view and the
host as two separate chunks totalling `5.5 kB` that only a navigation downloads, and an HTML file of
`1.1 kB` whose container is empty.

The template declares the whole `admin` surface — the seven slots of the [slot contract](/docs/templates),
`admin.shell.header`, `admin.nav.primary`, `admin.nav.secondary`, `admin.content.top`,
`admin.content.bottom`, `admin.user.menu` and `admin.login.aside` — and fills them with what the registry
says, which is why a module written for this template works in another one that offers the same slots.

## Signing out

Signing out drops the key in that tab and unmounts every module. Revoking it on the server is one
declaration — `SESSION_REVOCATION` in `src/config.ts` — and it is `null` today because the module that
publishes that endpoint (`manager-module-sessions`) is not released. Until then the key expires by its
own TTL, and the template says so rather than pretending a revocation it did not make.

## What it does not do

No server render, no service worker, no second theme (the tokens are the theme), and no rendering of
anything from PHP. It also does not carry a module's code: the modules are fetched at run time, from
wherever their registry entry says, and the build refuses an output that has them compiled in.

## The demonstration

[/templates/admin/](/templates/admin/) is this template built with recorded answers from a running
instance — the same application, the same router, the same host, the same checks. The bar at the bottom
switches the account (one holding `invoices.audit`, one not), the answer of the
registry, the answer of a module's API, and adds a module whose bundle is not the one its registry entry
declares, so the refusal can be watched instead of believed.

The same demonstration is the way to see a module being turned off. `DEMO_DEACTIVATED=invoices npm run
build:demo` builds it with that module absent from the registry answer — exactly what `modules disable
invoices` leaves behind — and neither the navigation nor the route table keeps it: the band loses the
entry, and the module's address becomes "This page does not exist" because no live route claims it. Not a
line of the template changes between the two builds.

That build is published next to the first one, so the difference can be looked at instead of taken on
trust: [/templates/admin-deactivated/](/templates/admin-deactivated/) is the same code with one module
fewer in the recorded answer. It is a second `build:demo` of the same commit, nothing else.

The package is not on the public npm registry yet, and its repository is not published yet either: until
both exist, a project consumes the source tree of the template and builds it.
