# Editorial copy: files, frontmatter and what the build must do

Written by `content-lead` (task `t_143a9e19`) for the site skeleton built by `frontend-dev`
(`t_d9aa26a3`). English only for now; `/es/` is a later phase and this tree carries no Spanish.

## Files and routes

Every file is Markdown with a YAML frontmatter block. The route comes from the file name unless
`slug` says otherwise.

| File | Route | Nav label | Words |
|---|---|---|---|
| `home.md` | `/` | Overview | ~430 |
| `how-it-works.md` | `/how-it-works` | How it works | ~640 |
| `start.md` | `/start` | Start | ~300 plus commands |
| `tutorials.md` | `/tutorials` | Tutorials | ~250 plus data |
| `modules.md` | `/modules` | Modules | ~390 |
| `modules-contract.md` | `/modules/contract` (via `slug`) | Module contract | ~150 |
| `license.md` | `/license` | License | ~570 |

`/changelog` has no file on purpose: phase 3. `/docs` has no editorial copy: it renders the repository
documents.

## Frontmatter keys

| Key | Type | Required | Meaning |
|---|---|---|---|
| `title` | string | yes | page `<h1>` and `<title>` |
| `description` | string | yes | `<meta name="description">`, 160 characters or fewer |
| `lang` | string | yes | `en` today; the value goes on `<html lang>` |
| `order` | integer | yes | position in the menu; unique across pages |
| `nav_label` | string | no | menu text when it differs from `title` |
| `slug` | string | no | route override; only `modules-contract.md` uses it |
| `tutorials` | array | no | index rows, `tutorials.md` only |

Anything else is a typo, and `scripts/check_frontmatter.py` in this delivery fails on unknown keys,
missing keys, duplicate `order`, `lang` other than `en` and descriptions over 160 characters.

## The `tutorials` array

Each row is one object, in tutorial order:

```yaml
- number: 2                     # integer, 1..N, no gaps
  slug: "02-first-module"       # document name under sample/docs/tutorials/
  title: "Your first module"    # column 2
  builds: "A module with …"     # column 3
  minutes: 15                   # column 4, rendered as "15 min"
  requires: "1"                 # column 5, free text ("1", "2, 3", "2-5")
```

The table has five columns — number, tutorial, what you build, time, requires — and is rendered from this
array, not from a second copy in the body. **Render a row only when `sample/docs/tutorials/{slug}.md`
exists**, and let the build fail on a row whose document disappears: the map forbids "coming soon" rows.
Today that directory does not exist, so the honest render is the prose in `tutorials.md` and an empty
table.

## Site-level strings

These belong in the layout, not in each page. They are the only strings the copy does not repeat:

- Footer, licence line: `© 2018 Ixaya. Manager is released under the MIT license.`
- Footer, links: `How it works`, `Start`, `Tutorials`, `Docs`, `Modules`, `License`, `Source on GitHub`.
- Homepage strip, one line: `Maintained by Ixaya · MIT licensed · Source on GitHub · Documentation ships in the package`.

## Comments the build must ignore

The Markdown carries two kinds of HTML comment. Neither is published; both are for whoever builds or
reviews the page:

- `<!-- gate(...) -->` — a publication blocker with its card id. The page can be built, but not shipped,
  until the gate closes. Five pages carry one: `start.md` (commands unexecuted), `modules.md` (the module
  registry is not implemented yet), `modules-contract.md` (body document not written yet), `license.md`
  (`LICENSE` is not committed yet) and `tutorials.md` (no tutorial document exists yet).
- `<!-- render(path) -->` — where a repository document is rendered into the page. Only
  `modules-contract.md` uses it, for `framework/docs/modules/contract-v1.md`.

## Links

Internal links used by the copy: `/start`, `/how-it-works`, `/tutorials`, `/modules/contract`. All four are
declared routes in MAPA-SITIO §1. External links are six, all on GitHub, all checked at 200 with the target
document in the page title (`scripts/check_links.py` in this delivery). No link points at a document that
does not exist yet: the tutorials index has no per-tutorial links for that reason, and the licence page
quotes the MIT text instead of linking `LICENSE` while that file is untracked.

## Documentation pages (site pages, since `t_ce78133d`)

`/docs` is a page, not a redirect: it lists every documentation page by intention — *Start here*,
*Tutorials*, *Guides by task*, *Reference*, *Upgrading* — in one reading order that also drives the
sidebar and the previous/next links at the foot of every page. A group with no page is not drawn, so a
campaign that has not landed leaves no empty heading.

Pages written for the site itself live in `site/src/content/docs/` and are picked up by the build with no
other edit:

| File | Route | Group |
|---|---|---|
| `site/src/content/docs/support.md` | `/docs/support` | Reference |
| `site/src/content/docs/guides/<name>.md` | `/docs/guides/<name>` | Guides by task |
| `site/src/content/docs/use-cases/<name>.md` | `/docs/use-cases/<name>` | Use cases |

Frontmatter for those files: `title` (required — the page heading), `description` (optional, the
`<meta name="description">`; the first paragraph is used when absent), `lang` (`en`), `nav_label`
(optional, sidebar text and previous/next label when it differs from `title`), `order` (optional, the
reader's sequence inside its group — not the alphabet), `group` (`guides`, `use-cases` or `reference`;
the directory is the fallback), `minutes` (optional, unused by the layout today). A file with no title
fails the build, and `README.md` is ignored by the loaders.

While `site/src/content/docs/guides/` is empty, the eleven `system/skills/mgr-*` pages fill *Guides by
task*, labelled with the skill's own heading (`Manager Auth (Ion Auth stack)` reads `Auth`). The moment a
written guide exists, the guides take that group and the skills stay under *Reference*, so nothing is
duplicated and nothing disappears.

Code alternatives are a directive in the Markdown — one step, two ways:

````markdown
<!-- tabs: Through Docker | Without Docker -->

```bash
./docker_manage.sh -e local up -d
```

```bash
php -S 127.0.0.1:8080 -t public
```
````

The blocks that follow the directive become one tabbed group (a radio set: it switches without
JavaScript, and the arrow keys move between variants). The directive's label count must match the number
of blocks, or the build fails. Every `h2`/`h3` gets its own anchor link from the build; do not write one.

## One housekeeping note

The scaffold's `src/pages/index.astro` still ships `<title>Astro</title>` and a `generator` meta tag. Both
are markers of the generator, and the skeleton's acceptance criteria forbid third-party marks in
templates, so they have to go before the first build is published.
