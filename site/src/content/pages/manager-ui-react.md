---
title: Manager UI for React 19
description: The components of Ixaya Manager in React 19 — the same API, tokens and stylesheet as the Vue package, with a gallery that measures both.
lang: en
order: 71
nav_label: Manager UI React
---

# Manager UI for React 19

The same design language as [Manager UI for Vue 3](/manager-ui-vue/), in React 19: the same component
names, the same props, the same defaults, the same words in the four states, the same tokens — and the
same stylesheet, rule for rule. A developer who moves between the two stacks does not learn a second
design system.

`react` and `@ixaya/manager-design-tokens` are the only peers. No UI library, no CSS-in-JS, no icon
package.

## Install

```
npm install @ixaya/manager-ui-react @ixaya/manager-design-tokens
```

```tsx
import '@ixaya/manager-design-tokens/css';
import '@ixaya/manager-ui-react/css';

import { MgrFormField, MgrInput } from '@ixaya/manager-ui-react';

<MgrFormField label="Customer name" hint="As it appears on the invoice." required>
  <MgrInput value={name} onChange={setName} placeholder="Beltrán & Co." />
</MgrFormField>
```

Both stylesheets are required, and the tokens keep their own release: a host that already loads or
themes them does not get a second copy of the variables. Every component is also importable on its
own — `@ixaya/manager-ui-react/components/MgrButton`.

## The same API, checked by a script

`v-model` arrives as `value` + `onChange`; every other Vue event `x` arrives as `onX`; a named slot
arrives as a prop with its own name, and the scoped `cell-<key>` slot as `renderCell`. Nothing else
changes: `maxlength`, `readonly` and `autocomplete` keep their Vue spelling and are mapped to the React
attribute internally.

That is a promise only if something measures it. `npm run check:parity` reads the `Mgr*Props` types out
of the TypeScript source, compares them with a snapshot of what the Vue package declares in its own
`defineProps<…>()`, and fails the build on a missing prop or on a prop that is not a declared React
idiom. Today: **27 components, 174 Vue props, zero holes.**

## What is in it

The same two layers, with the same components.

**Manager layer** — the concepts that only exist here:

| Component | What it knows |
|---|---|
| `MgrModuleSlot` | `GET /modules/api/registry`. Mounts what the active modules declare for `admin.nav.secondary`, `admin.content.top` and the rest; the template never knows which module drew it. |
| `MgrPermissionGate` | The framework's `can()`, provided once at the root. Fails closed: no wiring, no content. `fallback="state"` names the missing permission instead of leaving a hole. |
| `MgrState` | `empty`, `loading`, `error`, `forbidden` — and the renderer for the REST error envelope: `message` is the sentence the server wrote, the diagnostics under `error` are shown once, and a suppressed 5xx still reads as a sentence. |
| `MgrDataTable` | The list shape `{ data, total, filtered }`, with server paging and a header that says «Showing 8 of 214» when the search narrowed the set. |
| `MgrModuleCard` | What the registry says about a module — `enabled`, `disabled`, `invalid` with the reason, `unchecked` — plus contract, version, licence, ports and permission. |
| `MgrSessionList` | Open sessions per device, with revocation. The session holding this browser is never revocable from the list. |
| `MgrLoginForm` | `/auth/api/login`, a 401 rendered as the sentence the server wrote, and passkey/SSO only when the host declares them. |

**Substrate** — the atoms and furniture those screens use: `MgrButton`, `MgrInput`, `MgrFormField`,
`MgrSelect`, `MgrCombobox`, `MgrCheckbox`, `MgrRadioGroup`, `MgrTextarea`, `MgrUpload`, `MgrTable`,
`MgrCard`, `MgrTabs`, `MgrPagination`, `MgrMenu`, `MgrBreadcrumbs`, `MgrModal`, `MgrDrawer`,
`MgrBadge`, `MgrSpinner`.

## Wire the permissions once

```tsx
<PermissionsProvider can={(permission) => session.permissions.includes(permission)}>
  <Admin />
</PermissionsProvider>
```

Every `MgrPermissionGate` below it reads from there. A gate with no provider above it hides its
content.

## Look at it

- Live gallery, both themes, every variant, with its props: **https://manager-ui-react.pages.dev**
- The same form in both implementations, side by side and measured element by element:
  **https://manager-ui-react.pages.dev/#/compare**
- The four states and a module screen assembled without component CSS:
  **https://manager-ui-react.pages.dev/#/manager**

## One appearance, measured

The gallery's comparison page loads both implementations in the same browser, at the same width and
the same theme, and compares the computed style of the 35 elements of the same form — colour,
background, border, radius, font family, size, weight, height, padding, gap, shadow. **875 of 875
values are identical**, and the script that does it (`gallery/compare/styles.mjs`) fails the run the
day one of them differs. Three runs, measured on 16-dic-2026: 1440 px in light, 1440 px in dark and
375 px in light — 3 of 3 identical.

The reason is in the repository: the React stylesheet is lifted from the Vue package's own `<style>`
blocks, and the gate compares the 28 stylesheets with the Vue sources byte for byte, 314 rule blocks.
A colour that changes in `@ixaya/manager-design-tokens` changes in both.

## What the build refuses

A colour literal, a radius or a duration typed by hand; a `var(--mgr-*)` the token stylesheet does not
define; a `mgr-*` class a component renders and no rule styles; a prop of the Vue API that is missing
here; a class in the generated stylesheet that has drifted from the Vue implementation; and any
component that mounts with an axe violation. The package ships 92 tests, with one accessibility test
per component (27 of 27) and one per state.

## Licence and source

MIT. Repository: `Ixaya/manager-ui-react`. Tokens: `Ixaya/manager-design-tokens`. The Vue implementation,
with which this one shares the stylesheet: [`Ixaya/manager-ui-vue`](/manager-ui-vue/).
