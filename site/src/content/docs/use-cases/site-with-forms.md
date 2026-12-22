---
title: "Use case: a site with pages and forms"
description: "A themed shell, server-rendered pages, a contact form that keeps what the user typed, and the JSON endpoint a script calls instead."
lang: en
nav_label: "Site with forms"
order: 4
group: use-cases
minutes: 8
---

# Use case: a site with pages and forms

A public site with a shared header and footer, a handful of pages, a contact form, and one signed-in area — the
shape most projects start with when the product is a website rather than an API.

## What you touch, in order

1. **A base controller and a theme.** One base controller setting `$_container` and `$_theme` before the parent
   constructor, so every page of the site shares the same layout path.
   [Pages, views and forms](/docs/guides/pages-and-forms).
2. **The view split.** `layout.php` with `header.php`, `footer.php` and `content.php`, copied from the scaffold's
   `views/site/`. Assets go in the header and footer; the scaffold ships no asset pipeline on purpose.
3. **The pages.** One action per page, `load_view()` for the render, and input from the URL read through a lookup
   rather than passed straight into the view name. [Pages, views and forms](/docs/guides/pages-and-forms).
4. **The contact form.** A `POST` action on the same controller, fields read through the input class, a re-render
   that carries the submitted values back, and the mail sent by the framework's mailing library rather than
   `mail()`. [Helpers and libraries](/docs/guides/helpers-and-libraries).
5. **The signed-in area.** A session-enabled base for the private pages, and the auth stack behind the login form —
   or the login endpoint, if the app already exists. [Authentication](/docs/guides/auth).
6. **The decision about the JSON endpoint.** A form that must not reload the page calls a REST controller, not a
   page action: a new JSON endpoint belongs under `controllers/api/` however small it is.
   [REST endpoints](/docs/guides/rest-endpoints).
7. **The error pages.** Whether a broken page answers JSON or an HTML error view is one flag in the project's
   exception subclass, and a body-less 500 in production is the symptom of leaving it alone.
   [Pages, views and forms](/docs/guides/pages-and-forms).
8. **The languages.** A second locale is a language file per locale plus the accepted list; `?language=` works on
   the site base, the header works on any controller.
   [Pages, views and forms](/docs/guides/pages-and-forms).

## What you do not need

- **A front-end build.** The scaffold ships plain PHP views with no CSS and no JavaScript. A bundler is welcome, but
  nothing in the framework requires one, and the two integration points are the header and the footer.
- **A key on the page actions.** Pages authenticate with the session; keys are for the API. A page that requires a
  key is a page no browser can open.
- **A REST endpoint per view.** A page that renders server-side needs no endpoint at all. The endpoint appears when
  something other than the page — a script, a mobile client — needs the data.
- **A cache layer, or a queue.** Both earn their place when a page measurably costs more than a database read; at
  this size they are two moving parts to debug.
- **Any change to the package.** The theme is a property, the layout is a view, the error flag is a subclass in
  `application/core/`.

## Next

Open [Pages, views and forms](/docs/guides/pages-and-forms); the theming walkthrough beside it is
`sample/docs/development/frontend-theming.md`.
