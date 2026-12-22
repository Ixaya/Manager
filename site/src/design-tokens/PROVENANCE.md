# Vendored `@ixaya/manager-design-tokens` 0.1.0 — for the build, not for the site

`/docs/design-tokens` publishes the token and contrast tables, and the build writes them from these three
files. Nothing here is a second source of truth: they are byte-for-byte copies of what the package
publishes.

| File | From | sha256 |
|---|---|---|
| `tokens.json` | `dist/tokens.json` | `cab59e18f059ce0624dd2e53abfc1c19408be883bb63763cd0957783b020a173` |
| `contrast.json` | `dist/contrast.json` | `d8d05d5f166b6e9c52fdc0f2b7a576b97ec03d97ef8eaaa27b2fd0631622718a` |
| `index.css` | `dist/index.css` | `88fecad7a92638ec64486b14bbcf5067fa8bfe7c488b88a18fe736baeb0d1997` |

- Upstream: <https://github.com/Ixaya/manager-design-tokens>, branch `main`, commit `e32f00c`, MIT.
- Copied 16-dic-2026 from `https://raw.githubusercontent.com/Ixaya/manager-design-tokens/main/dist/…` and
  checked byte for byte against the same files served by <https://manager-design-tokens.pages.dev/>.
- `index.css` is **not** linked from the site: it is here so the build can refuse a table whose variable
  names or values are not in the stylesheet that ships with the same JSON. The site keeps its own tokens.

## Why vendored instead of a dependency

`site/package.json` does not depend on the package: `0.1.0` is not on the npm registry yet, and a
`github:` dependency would make every `npm ci` of the site clone a repository. The card that asked for this
page allows the vendored copy (the alternative is a real dependency plus its lockfile churn). When the
package is on the registry, the swap is `devDependencies` + an import path, and nothing else.

## How the build uses it

`scripts/design-tokens-tables.mjs` reads the three files and renders the markdown tables the page's
`<!-- design-tokens:<id> -->` markers stand for. It fails `node scripts/docs.mjs` — the first step of
`npm run build` — when:

- a variable in `tokens.json` is not declared in `index.css`, or its theme value is not one of that
  variable's declared values (the two files drifted apart);
- `index.css` declares a `--mgr-*` name that `tokens.json` does not produce;
- a contrast pair is not measured in both themes, or is below its minimum, or the row count is not
  `pairs × themes`.

Updating the vendored files means re-running the package's own build and copying the three again; the
build's cross-checks are what catch a half-done update.
