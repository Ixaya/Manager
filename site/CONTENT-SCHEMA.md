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

- Footer, licence line: `© 2018-2026 Gustavo Moya and Humberto Olavarrieta. Manager is released under the MIT license.`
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

## One housekeeping note

The scaffold's `src/pages/index.astro` still ships `<title>Astro</title>` and a `generator` meta tag. Both
are markers of the generator, and the skeleton's acceptance criteria forbid third-party marks in
templates, so they have to go before the first build is published.
