---
title: "Design tokens"
description: "The colour, type, space and motion contract that the Vue and the React implementation of Ixaya Manager both read."
lang: en
nav_label: "Design tokens"
group: reference
order: 5
minutes: 12
---

# Design tokens

The interface of Manager is written twice — Vue and React — and it has to look the same in both. These
tokens are the contract: one JSON file with the colour, typography, space, radius, shadow, motion and
breakpoints of the product, generated into CSS custom properties and into TypeScript. Change a value once
and both implementations change with it.

The values are the identity this site already publishes; the dark theme is the same ink and paper with the
roles inverted. Nothing is designed here that the product does not already do.

## Install

```bash
npm install github:Ixaya/manager-design-tokens
```

The package is not on the public registry yet, so that is the command that works today. The import paths do
not change when `0.1.0` reaches the registry: `@ixaya/manager-design-tokens` is already the name it is
published and installed under.

## Use it in CSS

```css
@import '@ixaya/manager-design-tokens/css';

.notice {
  background: var(--mgr-color-surface-sunken);
  color: var(--mgr-color-text-primary);
  border: 1px solid var(--mgr-color-border-subtle);
}
```

The stylesheet is `dist/index.css` in the package. Every custom property in it is prefixed `--mgr-`: the
colour and the shadow roles are redeclared per theme, and the OS preference and the `data-theme` attribute
both select a set. No component defines a colour of its own, and a template's theme file sets token values
and nothing else.

## Use it from code

```ts
import { tokens, cssVariables, applyTheme } from '@ixaya/manager-design-tokens';

const dark = cssVariables('dark'); // the flat --mgr-* map for one mode
applyTheme('dark');                // sets data-theme on <html>; null hands back to the OS
```

`tokens` is the JSON tree, `cssVariables(mode)` the flat map for canvas or a PDF, and `applyTheme` the one
place that decides which theme is on.

## Themes

Light follows the OS. `<html data-theme="dark">` forces dark and `<html data-theme="light">` forces light,
and either attribute works on a subtree, so a host can theme one region without forking the components.
`color-scheme` is written with each theme, so native controls and scrollbars follow. Under
`prefers-reduced-motion: reduce` the generated stylesheet turns every duration down to 1 ms — not to 0, so
`transitionend` still fires and a component that waits for it does not hang.

## Contrast

<!-- design-tokens:contrast-summary -->

<!-- design-tokens:contrast -->

The table is generated from `dist/contrast.json` at build time, the same file the package's own build
measures before it writes a stylesheet.

## The tokens

<!-- design-tokens:summary -->

<!-- design-tokens:tokens -->

## Live reference

The generated reference — these tables, the type and space scales drawn at their real size, and a light/dark
switch that runs on the same CSS: <https://manager-design-tokens.pages.dev/>.

Source: <https://github.com/Ixaya/manager-design-tokens> · MIT · `@ixaya/manager-design-tokens` 0.1.0
