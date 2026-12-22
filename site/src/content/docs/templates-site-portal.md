---
title: "The public site and the customer area"
description: "Two templates for the two surfaces that are not the backoffice: one is generated to HTML at build time and indexed, the other is a signed-in surface that is never cached and never indexed."
lang: en
nav_label: "Site and portal"
group: reference
order: 4
minutes: 12
---

# The public site and the customer area

The backoffice is a surface you look at while you work. These two are not: the public site is read
by people who have no account, and the customer area is read by a person the server has already
identified. That is why they are two packages and not one package with flags — a flag would give you
one armazón with two behaviours, and the behaviours contradict each other at the level of the build.

| | `@ixaya/manager-template-site` | `@ixaya/manager-template-portal` |
|---|---|---|
| who reads it | anyone, including a crawler | a signed-in customer |
| how it is built | every route rendered to HTML at build time | one shell, rendered in the browser |
| without JavaScript | the page is complete | there is no page until the session is confirmed |
| cache | `public, max-age=600` | `no-store` |
| indexing | `sitemap.xml`, `robots.txt`, canonical URL | `noindex` in the document and in `X-Robots-Tag` |
| the API it reads | `/api/site/*`, no session | `/api/portal/*`, signed cookie |

Both declare `template_contract: 1`, offer the slots the catalogue requires of their surface, and are
drawn with `@ixaya/manager-ui-vue` from `@ixaya/manager-design-tokens`. What they do not share is the
armazón, and that is the point.

## The public site

The content lives in the API (the content module), and the build reads it once:

```bash
API_BASE=https://api.example.com SITE_URL=https://example.com npm run build
```

Every route the API lists becomes one HTML file, written with `vue/server-renderer` — the same
components that hydrate it later. The build also writes `sitemap.xml` and `robots.txt` from the same
list, so a page that exists is in the sitemap and a page in the sitemap exists.

What it refuses, with the build stopping instead of warning:

- a page with no `<h1>`, or with more than one;
- a document with no `lang`, no description or no canonical;
- a second `<script>` in the document (the hydrating bundle is the only one);
- a subresource from another origin;
- a page the API listed that did not end up on disk.

The build prints what it wrote, with its weight, because "it builds" is not a measurement:

```text
build: 3 route(s), 3 page(s) from the API, base /site/, canonical https://…/site
  /                        index.html                   8.0 kB  gzip 2.2 kB
  /static-generation/      static-generation/index.html 7.6 kB  gzip 2.1 kB
  /slots-and-modules/      slots-and-modules/index.html 7.0 kB  gzip 1.9 kB
  assets/main-….js  75.1 kB  gzip 29.7 kB
  assets/main-….css 64.3 kB  gzip  8.0 kB
  total 162.0 kB (gzip 43.8 kB) · sitemap 3 URL(s)
```

Measured on the published demo with `curl`, no browser involved:

```bash
curl -s https://manager-templates-demo.pages.dev/site/ | grep -c '<h1'
```

That answers `1`. The heading, the body copy and the navigation the content module mounts are all in
the first response: a landing page that needs a script to print its own heading is a product bug, and
so is a link preview that arrives empty.

## The customer area

It asks the API who is asking before it draws anything:

1. `GET /api/portal/me` — a 401 means the sign-in screen, and that is the only thing it means;
2. `GET /api/portal/nav` — the sections this account may open, already filtered by the server;
3. the section named in the URL, fetched from `/api/portal/screens/:id`.

The published file is a shell with an empty container, `noindex`, and the host adds
`Cache-Control: no-store`. Nothing about a customer can be served from a shared cache, because there
is nothing in the file to serve: the build fails if the container is not empty.

### The navigation comes from the server

A module appears in the portal only when it declares `surfaces: ["portal"]` **and** the account holds
the permission the module asks for. Both conditions are decided by the server, and the template never
sees the modules it cannot draw. In the demo, one account sees the invoices the billing module
contributes and a second one also sees the activity log; the backoffice reports module declares
`surfaces: ["admin"]`, so it is absent for both — and it is absent from the API answer, not hidden by
CSS.

### Anonymity is a property of the template, not of a page

Without a session, every section renders the sign-in screen — including a section that does not
exist. The gate is one function with a test:

```ts
gate(false, 'billing')         // → { area: 'signin', … }
gate(false, 'does-not-exist')  // → { area: 'signin', … }
```

The notice on that screen never names the section that was asked for, and the API answers every
anonymous portal path with the same 401 body — `/screens/billing` and `/screens/does-not-exist` are
indistinguishable. A sign-in screen that says «that screen is not there» is an inventory of the
customer area for anybody who asks.

### What the sections say when they have nothing

- **Passkeys**: the account has none in the demo, and the screen says «No passkeys on this account
  yet» with what will appear there when one is registered. Hiding the section would read as «this
  product has no passkeys».
- **Devices**: the session in use is marked and is never revocable from the list; the honest way to
  end it is «Sign out». Closing another device updates the list from the response, not from a guess.
- **A module screen that refuses**: 403 renders the server's sentence; 404 says the section is not
  published; anything else offers «Try again». Three failures, three answers.

The navigation is a `<nav>` with one list and `aria-current="page"`, the content takes focus on every
change of section, and every state is reachable with the keyboard. At 375 px the page does not
overflow (`scrollWidth == innerWidth`, measured in the browser); the table scrolls inside its own box.

## Install and run

Each template is its own repository and its own build:

```bash
npm install @ixaya/manager-template-site @ixaya/manager-ui-vue @ixaya/manager-design-tokens
npm install @ixaya/manager-template-portal @ixaya/manager-ui-vue @ixaya/manager-design-tokens
```

A template ships its shell, its styles and its `template.json`; the host supplies the data. To check
that a template still offers what the contract requires:

```bash
npx validate-template .
```

## The demo

Both surfaces are published from one host so they can be opened from one link, and the API they read
is a real HTTP endpoint on the same origin — not a fixture baked into either bundle:

- public site: [manager-templates-demo.pages.dev/site/](https://manager-templates-demo.pages.dev/site/)
- customer area: [manager-templates-demo.pages.dev/portal/](https://manager-templates-demo.pages.dev/portal/)

The API behind them is a Cloudflare Pages Function in the demo repository, with fictional accounts
and data; the two example accounts are printed on the sign-in screen. **It is not the PHP framework**:
this deployment exists to prove that both templates build and behave against a real HTTP API with a
real signed cookie, and it says so on the page instead of pretending to be a Manager installation.

What the demo's own check script asserts, against the public deployment — 37 checks, all passing:

- the public API answers without a session and is cacheable;
- every anonymous portal path answers the same 401, with `no-store`;
- a wrong password and an unknown account answer identically;
- the cookie is `HttpOnly`, and the navigation of each account matches its permissions;
- a screen the account may not read answers 403 from the server;
- the session in use is refused when it is closed from the list;
- sign out clears the cookie and ends access.

## Out of scope

Multi-tenant by domain, alternative visual themes and third-party CMSs are not part of either
template. The public site reads content from the API; it does not ship an editor.
