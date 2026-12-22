---
title: Manager UI for Vue 3
description: The components of Ixaya Manager in Vue 3 — module slots, permissions, the four states and the REST error envelope — with a live gallery.
lang: en
order: 70
nav_label: Manager UI
---

# Manager UI for Vue 3

The components a Manager frontend is built from, in Vue 3, with no UI dependencies: `vue` and
`@ixaya/manager-design-tokens` are the only peers. Everything visual comes from a token; everything that
is specific to Manager comes from this package.

## Install

```
npm install @ixaya/manager-ui-vue @ixaya/manager-design-tokens
```

```ts
import { createApp } from 'vue';
import '@ixaya/manager-design-tokens/css';
import '@ixaya/manager-ui-vue/css';
import ManagerUi from '@ixaya/manager-ui-vue';

createApp(App).use(ManagerUi).mount('#app');
```

Both stylesheets are required. The tokens have their own release, so a host that already loads or themes
them does not get a second copy of the variables.

## What is in it

Two layers, and the upper one is the reason the package exists.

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

```ts
providePermissions({ can: (permission) => session.permissions.includes(permission) });
```

Every `MgrPermissionGate` below it reads from there. A gate with no `can()` above it hides its content.

## Look at it

- Live gallery, both themes, every variant: **https://manager-ui-vue.pages.dev**
- A full module screen assembled without component CSS: **https://manager-ui-vue.pages.dev/#/manager/module-screen**
- Installation and usage inside the gallery: **https://manager-ui-vue.pages.dev/#/docs**

## What the build refuses

A colour pair below WCAG AA in either mode; a colour, font stack, shadow, z-index or duration typed by
hand; a `var(--mgr-*)` the token stylesheet does not define; a class typed in markup and defined in no
stylesheet; and any component that mounts with an axe violation. The package ships 69 tests, one
accessibility test per component.

## Licence and source

MIT. Repository: `Ixaya/manager-ui-vue`. Tokens: `Ixaya/manager-design-tokens`.
