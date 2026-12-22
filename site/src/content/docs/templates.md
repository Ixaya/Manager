---
title: "Templates and the slot contract"
description: "What a slot is, what a template must declare, how the build refuses a template that leaves one out, and how to write a new template that any module works in."
lang: en
nav_label: "Templates"
group: reference
order: 3
minutes: 14
---

# Templates and the slot contract

A Manager project has one default template and can swap it. That sentence is only true if a
module written for the default template keeps working in the second one, and that is the whole
job of this contract: in WordPress a theme and a plugin both invent the same hooks, and changing
the theme breaks the plugin. Here the hooks have names, the names are in one file, and a
template that is missing one does not build.

## What a slot is

A slot is a **named hole in the template's armazón** where the host mounts what it was given:
the header, a navigation column, the strip above the content. The name is the contract. A module
says `admin.nav.secondary`; every template of the `admin` surface has to offer a place with that
name, wherever it decides to put it on the page.

A template may lay those places out however it likes — a left column one day, a row of tabs the
next — because the module never names a position, only a slot.

## The catalogue

Seven slots for the backoffice, and every one of them is required:

| slot | where | what is mounted |
|---|---|---|
| `admin.shell.header` | page header | logo, search, user menu |
| `admin.nav.primary` | primary navigation | first-level sections |
| `admin.nav.secondary` | secondary navigation | per-module subsections |
| `admin.content.top` | above the content | notices, breadcrumbs |
| `admin.content.bottom` | below the content | actions, activity |
| `admin.user.menu` | user menu | profile, sessions, sign out |
| `admin.login.aside` | login screen | brand, messages |

The public site requires `site.header`, `site.footer`, `site.content.top` and `site.content.bottom`;
the customer area requires `portal.nav`, `portal.content.top` and `portal.content.bottom`.

The list is a file, `contract/template-v1.json`, and nothing else repeats it: the templates, the
modules and the gate all read it from there. Adding a required slot is a new contract version,
because it invalidates every template written against the old one.

## What a template declares

A template is an npm package — `@ixaya/manager-template-<slug>` — with a manifest beside it:

```json
{
  "template_contract": 1,
  "surface": "admin",
  "entry": "shell/AppShell.html",
  "slots": ["admin.shell.header", "admin.nav.primary", "…"],
  "ui": ["Button", "SearchField", "UserMenu"],
  "data": ["page.title", "user.name", "site.name"],
  "styles": ["shell/shell.css"],
  "theme": { "tokens": ["theme/tokens.css"] }
}
```

`template_contract` is the version of this document the template was built for. `surface` decides
which slots are required. `slots` is what the template offers; `ui` is what it consumes from
`@ixaya/manager-ui-vue`; `data` is what it asks the host for. `theme.tokens` is the **only** file
allowed to set token values — the theme composes the design tokens, it does not redefine them.

## How a slot is declared

The template marks the hole with the component the host registers:

```html
<nav class="shell__side" aria-label="Sections">
  <TemplateSlot name="admin.nav.primary" />
  <TemplateSlot name="admin.nav.secondary" />
</nav>
```

`slots` in the manifest and the markers in the armazón must say exactly the same thing. A slot
listed and not marked is a lie the gate catches; a marker for a slot the manifest never listed is
worse, because nothing knows to fill it.

## How a template asks the host for data

It never reads the host's store. It names the values it needs where it needs them:

```html
<h1 class="shell__title" data-host="page.title">Page title</h1>
<span class="shell__user" data-host="user.name">Reader</span>
```

The host fills them. A key used and not declared — or declared and never used — fails the gate, so
the list in `template.json` is a real answer to "what does this template need to know?".

## The gate

`validate-template` takes a template directory and answers with fourteen rules. It is static: it
never executes the template, the same way the module registry never executes `module.json`.

```bash
$ node bin/validate-template.mjs fixtures/template-admin-default
@ixaya/manager-template-reference-sidebar 0.1.0 — admin template, contract 1
validate-template: ok — 7 slot(s) offered, 0 error(s)
```

Remove `admin.nav.primary` from a template and the build stops with the name of the slot in the
log, not with a blank region in a customer's backoffice:

```text
$ node bin/validate-template.mjs <the same template, minus admin.nav.primary>
@ixaya/manager-template-reference-sidebar 0.1.0 — admin template, contract 1
  T5: required slot "admin.nav.primary" is not offered by @ixaya/manager-template-reference-sidebar
validate-template: 1 error(s)
```

Both blocks are the real output of the reference shell that ships in the contract package — the
second one is that template with the slot and its marker deleted, and it is also one of the tests.

What the rules cover, in the order they fire: the package name (T1), the contract declared and
implemented (T2, T3), the surface (T4), **every required slot present and named one by one** (T5),
no invented slot and no slot of another surface (T6), declared slots that are marked and marks that
are declared (T7, T8), the dependency on `@ixaya/manager-ui-vue` and
`@ixaya/manager-design-tokens` (T9), the components it says it consumes actually consumed (T10),
no vendored copy of either package (T11), no local definition of a consumed component (T12), token
values only in the theme file (T13), and `data-host` in step with `data` (T14).

`--json` prints the same verdict as a document, including the version ranges the template was
built against — that is what a project reads to know which templates work with its design system.

One thing it does not prove: T12 catches a copy that keeps the component's name. A copy renamed
`MyButton` is not mechanically detectable, and no static rule pretends otherwise.

## Making a new template

1. Create the package `@ixaya/manager-template-<slug>` with
   `@ixaya/manager-ui-vue` and `@ixaya/manager-design-tokens` as peer dependencies.
2. Copy the seven slot names of your surface from the catalogue into `template.json` — all of
   them, or the gate stops you at step 5.
3. Write the armazón with one `<TemplateSlot name="…" />` per slot, and `data-host` where the page
   needs a value the host owns.
4. Put the visual identity in `theme/tokens.css` as token values, and the layout in `shell/`.
   Any component you need comes from `@ixaya/manager-ui-vue`: duplicating one is refused.
5. Run `validate-template .` in your build. Green there means the template is installable: a module
   that works in the default template mounts in yours without a line of its code changing.

## Modules that mount into slots

A module declares the slots it fills in `module.json`:

```json
{
  "name": "hello",
  "slots": {
    "admin.nav.secondary": "ui/nav.html",
    "admin.content.top": "ui/notice.html"
  }
}
```

The host resolves those names against the catalogue **before** it loads anything. A module naming
a slot the catalogue does not have is not loaded at all, and the host says which slot: an absent
module with a message beats a module mounted halfway. A fragment whose slot *this* template does not
offer is skipped and reported; the rest of the module keeps working.

The declaration is the front half of the change: the framework's manifest check still lists only
`requires`, `provides`, `tables` and `entrypoint` as optional fields, so `manager/tools modules
verify` reports `slots` as unknown until the registry learns the field — the same release that turns
the host on. The catalogue is what both sides read, and it already exists.

## Catalogue

| Package | Version | License | Install |
|---|---|---|---|
| `@ixaya/manager-template-contract` | 0.1.0 | MIT | `npm install --save-dev @ixaya/manager-template-contract` |

The contract package is the catalogue and the gate, version 0.1.0, MIT. It is not on the public
registry yet: until it is, the same command runs from the repository —
`node bin/validate-template.mjs <dir>`. The default template,
`@ixaya/manager-template-admin`, is its own package and repository, and joins this table when that
repository exists; listing a version of it here before then would be a promise, not a measurement.

## The demo

The same module — `module.json`, three fragments, no template-specific code — mounted in two
templates that share nothing but the slot names:

![The reference sidebar template: a header with the brand and the user menu, a left column with the host's sections and the module's subsections, the module's notice above the content, the host's activity below it.](/templates/figures/reference-sidebar-1440.png)

![The reference top-bar template: the same module in a dark chrome, the sections in a row, the module's subsections as tabs under it, the same notice and the same activity list.](/templates/figures/reference-topbar-1440.png)

Open them and use them: the checkbox in the frame draws the boundary of every slot, and the strip
at the bottom is the host's own report — which fragment went where, and which module it refused.

- [Sidebar template, 1440](/templates/reference-sidebar) · [the same at 375](/templates/figures/reference-sidebar-375.png)
- [Top-bar template, 1440](/templates/reference-topbar) · [the same at 375](/templates/figures/reference-topbar-375.png)
- [Sign-in frame, sidebar](/templates/reference-sidebar-login) · [sign-in frame, top-bar](/templates/reference-topbar-login)

Two things in those captures are stand-ins, and say so on the page: the token values come from a
local file because `@ixaya/manager-design-tokens` is not published yet, and components used as tags
(`<Button>`) render inert in a static capture because `@ixaya/manager-ui-vue` is not published yet.
The armazón, the slot mounting, the refusal and the data channel are the real code that ships with
the contract package.
