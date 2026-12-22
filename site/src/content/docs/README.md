# How this tree is written

Contract for `site/src/content/docs/`: the task-shaped documentation that a person reads on the site. Written
by `content-lead`; consumed by the site build. This file is the index of the tree, not a page — the build
ignores `README.md` (the existing editorial loader already skips that filename), so nothing here is published.

## Files and routes

| File | Route | What it is |
|---|---|---|
| `guides/{slug}.md` | `/docs/guides/{slug}` | One guide per task: auth, models, migrations, REST endpoints, pages and forms, helpers and libraries, cache and websockets, CLI and modules, code style, Docker operations, live probes, API practices |
| `use-cases/{slug}.md` | `/docs/use-cases/{slug}` | A whole small product built from the guides, in order, with what is *not* needed |

Slugs are stable and referenced from the copy and from the sidebar. Renaming a file changes its URL.

## Frontmatter

Every file is Markdown with this frontmatter block. All keys are flat scalars, because the site's frontmatter
parser reads a flat YAML subset (no nested lists, no multi-document streams).

| Key | Type | Required | Meaning |
|---|---|---|---|
| `title` | string | yes | page `<h1>` and `<title>` |
| `description` | string | yes | `<meta name="description">`, 160 characters or fewer |
| `lang` | string | yes | `en` |
| `nav_label` | string | yes | sidebar and prev/next label; shorter than `title` |
| `order` | integer | yes | position inside its `group`; unique per group |
| `group` | string | yes | `guides` or `use-cases` |
| `minutes` | integer | no | reading time, when it is worth stating |

`order` within `guides` follows the order a reader needs, not the alphabet: the sequence starts at the
credential (nothing else can be tried without one) and ends at the practices that apply once several
endpoints exist.

## The shape every page shares

**Guides** (`guides/`) share the same six parts, in this order, with these exact headings — a reader who has read
one guide knows where to look in the next one, and the build can check the shape:

1. **Title** (`#`, one per page) and a lead paragraph of one to three sentences: what this solves. No preamble,
   no "in this article".
2. `## When to use this` — the situations that call for it, and the situations that do not.
3. `## Steps` — each step an `###` heading that names the action, followed by the file to touch or the command to
   run, and the result to expect. One command or one edit per step.
4. `## How to check it works` — the observation that proves it: a command with its real output shape, a request
   and its status, a row in the database. Never "it should work".
5. `## Common errors` — a compact table: what you see, why it happens, what to change. Only errors that come from
   this framework's own rules, never generic PHP advice.
6. `## Next` — one or two links: the next guide in the sequence, and the deeper reference for the same subject
   inside the repository.

**Use cases** (`use-cases/`) are shorter and answer three questions instead, because their job is routing a reader
to the guides, not teaching a subject:

1. **Title** and a lead paragraph: the product being built, in one to three sentences.
2. `## What you touch, in order` — the framework pieces, as an ordered list, each naming the guide that covers it.
3. `## What you do not need` — the pieces a reader would reasonably expect and that this case leaves out, with the
   reason.
4. `## Next` — the first guide to open.

Optional `## Reference` before `## Next` when the subject has a document in the repository worth naming by path
instead of describing twice.

## House rules

- **No brand names of other frameworks, products or projects** in prose, code, file names or examples. The
  page speaks about this framework only. Class names that a reader must type are code, not prose: they stay
  as they are in the source, e.g. `APP_Rest_Controller`.
- **Paths and class names, never line numbers.** A line number rots on the next commit; the file and the
  class do not.
- **Every command is one that has run.** An example that could not be executed is marked
  `<!-- verify: <what is unproven> -->` and is listed for technical review, never published as if verified.
- **No secrets.** Credentials live in the project's own gitignored env files; examples use
  `example.test` hosts and obviously fake keys.
- **No filler.** No "in today's world", "it is important to note", "dive in", "in conclusion". Every
  paragraph adds one fact.
- **Tables compact** (`|---|---|`), prose wrapped near 120 columns like the rest of the site copy, code
  fenced with its language declared.
- **A reader never hits a dead end.** `## Next` always points at a page that exists, a tutorial that exists
  or a repository document named by path.
