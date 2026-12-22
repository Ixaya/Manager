# manager.ixaya.org — the site in `site/`

Static site for the product documentation. It renders the repository's own
markdown at build time and never keeps a second copy of it.

## Build

```bash
cd site
npm ci
npm run build      # node scripts/docs.mjs && astro build && node scripts/check-build.mjs
npm run check      # what the build will publish, and why anything is left out
npm run preview    # serve dist/
```

`npm run dev` regenerates the manifest and starts the dev server.

## Environment

| Variable | Effect |
|---|---|
| `SITE_URL` | Canonical origin used by `canonical`, `og:url`, the sitemap and every absolute URL. Default `https://manager.ixaya.org` (confirmed by the owner on 2026-12-09); `manager.ixaya.com` and `ixaya.com/manager` are redirects, not sites. |
| `SITE_DOC_VERSION` | Release tag the versioned docs are published under (`2.4.3`, at `/docs/v2.4.3/`). Defaults to the tag HEAD sits on. If it names a tag that is not the commit at HEAD, the build fails, and so does any uncommitted change or untracked file under `system/docs` or `system/skills`: a release URL never carries working-tree content. |

## What the build refuses to do

* Publish a page whose source is missing. `scripts/docs.mjs` fails with
  `missing copy: …` or `missing source: …` and names the file.
* Publish a page that links to a document that does not exist. `scripts/check-build.mjs`
  resolves every internal link against `dist/`; when the target is a page the
  build deliberately left out, it prints the reason and the owning work item.
* Publish versioned documentation no release tag backs. `/docs/v{tag}/` (the full
  release tag, so the URL never changes under a later patch release) needs
  `SITE_DOC_VERSION` or HEAD exactly on a tag; without one, `/docs/**` and the
  `Docs` menu entry are not published. With `SITE_DOC_VERSION` naming any commit
  other than the tag's own, the build fails. So does a working tree that differs
  from the tag under `system/docs` or `system/skills`: `git status` over those two
  paths must be empty, and the error names every path that is modified, staged,
  deleted or untracked.
* Ship client JavaScript, a third-party subresource, a web font or analytics.
  `scripts/check-build.mjs` fails on `<script>`, on any `src`/`href` from another
  origin, on remote `url()`/`@import` and on `@font-face`.
* Ship a colour pair below WCAG AA. Contrast is computed from
  `src/styles/tokens.css`; table rules also meet 1.4.11.
* Publish a page with zero or two `<h1>` elements, a missing `lang`, or empty
  `<title>`/`<meta name="description">`.

## How the build knows what exists

`scripts/docs.mjs` builds one manifest per build: editorial pages found in
`src/content/pages/`, the repository documents listed in `DOC_DIRS`
(`src/config/site.mjs`), the release tag, tutorials, the module contract and the
licence. Everything else is derived from it:

* `astro.config.mjs` — canonical site, `/docs` redirect when a version exists;
  a route whose source is missing produces no page at all.
* `src/generated/manifest.json` — written by the manifest step; the pages read it
  for the menu, the sidebar and the route list.
* `scripts/check-build.mjs` — the gate that runs over `dist/`.

## Routes

| Route | Source |
|---|---|
| `/` `/how-it-works` `/start` `/modules` `/license` `/modules/contract` | `src/content/pages/*.md` (copy) |
| `/docs` | redirect to the last released version |
| `/docs/v{tag}/` | `system/docs/setup.md`, `system/docs/upgrading/*.md`, `system/skills/*/SKILL.md` |
| `/tutorials`, `/tutorials/{NN-slug}` | `sample/docs/tutorials/NN-*.md` |
| `/modules/contract` (document) | `framework/docs/modules/contract-v1.md` |
| `/license` (licence text) | quoted in the copy, byte-compared against `LICENSE` at build |

A route whose source does not exist is not built and is not linked from the
menu; nothing is published as "coming soon".

## Copy contract

`CONTENT-SCHEMA.md` is the contract written by content-lead: file names,
frontmatter keys (`title`, `description`, `lang`, `order`, `nav_label`, `slug`,
`tutorials`), the `<!-- gate(...) -->` comments and the tutorial rows. The build
enforces it: missing keys, duplicate `order`, a description over 160 characters
or a body without exactly one `#` heading fail the build.

Two directives are resolved while rendering and never reach the HTML:
`<!-- gate(...) -->` (a publication blocker, reported by `npm run check`) and
`<!-- snippets:<id> -->` (replaced by the commands of a repository document,
configured in `SNIPPETS`).

## Languages

English is the only published locale: `src/i18n/en.mjs` holds the interface
strings and the copy carries `lang: en`. Adding `es` means a dictionary, the copy
files with `lang: es` and `published: true` in `src/config/site.mjs` — no route
changes.

## Code conventions

Everything in `site/` is written in English: file names, identifiers, comments,
build messages. Product copy is content, not code.

## What this directory must never contain

Third-party brand names, logos, screenshots of other products, analytics or
cookies. `/license` and `/docs/**` are the only pages allowed to name the bundled
third-party components.

## Packaging

`site/` is excluded from the Composer package: `.gitattributes` at the
repository root carries `/site export-ignore`. Verify with
`git archive HEAD | tar -t | grep '^site/'` — expected output: nothing.
