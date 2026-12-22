---
title: "Module interfaces and the registry"
description: "How a module enables its own UI: the frontend block in module.json, the GET /modules/api/registry answer, and the four controls that keep third-party JavaScript safe."
lang: en
nav_label: "Module registry"
group: reference
order: 5
minutes: 12
---

# Module interfaces and the registry

A decoupled backoffice cannot hard-code which modules exist: it is a static template that
learns them at runtime. A module therefore declares the interface it ships in its own
`module.json`, and the framework publishes those declarations to the template over
`GET /modules/api/registry`. The template mounts what the answer lists and knows none of it in
advance; a module without a `frontend` block contributes no interface, which is the normal
case for a module that is an API and a set of CLI commands.

## What a module publishes

```json
"frontend": {
	"package": "@ixaya/manager-module-wiki-ui",
	"version": "^0.4",
	"entry": "https://cdn.example/ixaya-manager-module-wiki-ui/0.4.2/entry.js",
	"integrity": "sha384-pY6AVV+4KL/0ITFEIMzoSrQVebNAqgvTLhAvrLsh9HOiEYj+1pZEMfSHvcCjdGMz",
	"surfaces": ["admin", "portal"],
	"routes": [{ "path": "/wiki", "label": "Wiki", "permission": "wiki.read", "icon": "book" }],
	"slots": ["admin.nav.secondary", "portal.page.header"]
}
```

| Field | Required | Rule |
|---|---|---|
| `entry` | yes | Absolute `https://` URL of the ES module the host loads |
| `integrity` | yes | Subresource integrity digest: `sha256-`, `sha384-` or `sha512-` and the base64 hash of that algorithm |
| `surfaces` | yes | Non-empty list from `admin`, `portal`, `public` — the templates the bundle fits |
| `package` | no | npm package the bundle comes from, `@scope/name` or `name` |
| `version` | no | Version constraint of that package |
| `routes` | no | Route objects with `path`, `label` (60 characters) and optional `permission` and `icon` |
| `slots` | no | Dotted extension points the bundle fills, e.g. `admin.nav.secondary` |

`permission` is an RBAC v1 slug — the catalogue `can()` already resolves. The UI does not get a
second permission system: a route is open to any session or gated by a slug the project defines.

`entry` and `integrity` are both required because either one alone turns a supply-chain control
into a silent no-op: a URL without a digest is code the host cannot verify, a digest without a
URL verifies nothing. Nothing is executed to read any of this — the manifest is JSON.

## The endpoint

`GET /modules/api/registry` is answered by the framework's own `modules` module, and the caller
identifies itself with a **session**, not an API key: the answer is what a signed-in person may
mount, so a request with no session is `401` before any key logic runs.

```json
{
	"status": 1,
	"message": "Module registry retrieved successfully.",
	"response": {
		"schema": 1,
		"modules": [
			{
				"name": "wiki_ui",
				"version": "0.4.2",
				"contract": 1,
				"frontend": { "package": "@ixaya/manager-module-wiki-ui", "entry": "https://cdn.example/…", "integrity": "sha384-…", "surfaces": ["admin", "portal"], "routes": [{ "path": "/wiki", "label": "Wiki", "permission": "wiki.read", "icon": "book" }], "slots": ["admin.nav.secondary", "portal.page.header"] }
			}
		]
	}
}
```

The shape is versioned (`schema: 1`) and fixed: a template refuses a schema it does not know
instead of guessing, every route object carries all four keys with `null` for the optional ones
it left out, and the payload carries nothing else — no server path, no setting, no secret, no
manifest. The four keys of a module are `name`, `version`, `contract` and `frontend`.

| Situation | Answer |
|---|---|
| No session | `401`, `A session is required.` |
| Session without `modules.registry` | `403`, `You are not allowed to see the module registry.` |
| Session with `modules.registry` | `200` and the modules it may mount |

Three filters apply in this order, and each refusal is a `log_message('error')` line:

1. **Contract and compatibility.** A module whose `contract` the framework does not understand,
   or whose `manager` constraint this installation does not satisfy, is not enabled and never
   reaches the answer:

   ```text
   MGR_Module_lib: module 'bad_contract' is invalid: bad_contract: contract: declares contract 99, this framework understands 1
   MGR_Module_lib: module 'bad_manager' is invalid: bad_manager: manager: requires '^9.0', installed framework is 2.5.0
   ```

2. **Opt-in.** A third-party bundle no operator authorized is left out:

   ```text
   MGR_Module_lib: module 'wiki_ui' publishes a frontend bundle no operator has authorized; review it and run `manager/tools modules trust wiki_ui`
   ```

3. **The caller's permissions.** A module whose every declared route is closed to this caller
   contributes no interface to this caller and is left out; the routes of a listed module are
   filtered the same way. Gating the button and leaving the URL reachable is not a gate.

## Recording the opt-in

Loading third-party JavaScript inside the backoffice is a supply-chain risk, so it takes an
explicit decision by the operator, and the decision is recorded in `module_frontend_trust`. A
module that ships inside the framework package or lives in the project's own tree
(`application/modules/`) is first-party and needs none.

```bash
bin/cli_run.sh manager/tools modules trust
```

```text
Frontend bundles (module => opt-in state)

  bad_contract     NOT authorized module 'bad_contract' publishes a frontend bundle no operator has authorized; review it and run `manager/tools modules trust bad_contract`
  bad_integrity    NOT authorized module 'bad_integrity' publishes a frontend bundle no operator has authorized; review it and run `manager/tools modules trust bad_integrity`
  bad_manager      NOT authorized module 'bad_manager' publishes a frontend bundle no operator has authorized; review it and run `manager/tools modules trust bad_manager`
  wiki_ui          NOT authorized module 'wiki_ui' publishes a frontend bundle no operator has authorized; review it and run `manager/tools modules trust wiki_ui`

4 module(s) publish a frontend block.
```

`modules trust <module>` records that module's `entry` and `integrity`:

```bash
bin/cli_run.sh manager/tools modules trust wiki_ui
```

```text
Authorized the frontend bundle of 'wiki_ui': https://cdn.example/ixaya-manager-module-wiki-ui/0.4.2/entry.js (integrity sha384-pY6AVV+4KL/0ITFEIMzoSrQVebNAqgvTLhAvrLsh9HOiEYj+1pZEMfSHvcCjdGMz).
```

The listing shows the recorded digest from then on, and `modules untrust <module>` withdraws the
opt-in, after which the next request refuses the bundle again:

```text
  wiki_ui          authorized   sha384-pY6AVV+4KL/0ITFEIMzoSrQVebNAqgvTLhAvrLsh9HOiEYj+1pZEMfSHvcCjdGMz

Withdrew the frontend opt-in of 'wiki_ui'; its bundle is refused until it is authorized again.
```

The opt-in is pinned to those two values rather than to the name, so a release that points at
another URL or ships different bytes is refused until an operator reviews it:

```text
MGR_Module_lib: module 'wiki_ui' publishes a bundle whose integrity differs from the authorized one ('sha384-pY6AVV+4KL/0ITFEIMzoSrQVebNAqgvTLhAvrLsh9HOiEYj+1pZEMfSHvcCjdGMz' authorized, 'sha384-9//WicCdbmwyBU8KWye5eGXs9GszkbIIgK0jyLhqGuo3ln5y+Xq4UH030FwD8h+1' declared); review the change and run `manager/tools modules trust wiki_ui` again
```

A module whose manifest is invalid cannot be authorized at all — the command exits non-zero and
names the rule:

```bash
bin/cli_run.sh manager/tools modules trust bad_integrity
```

```text
**ERROR(500)**
status: 0
message: MGR_Module_lib: module 'bad_integrity' is invalid: bad_integrity: frontend.integrity: must be a subresource integrity digest: sha256-, sha384- or sha512- followed by the base64 hash of that algorithm
error[class]: InvalidArgumentException
```

## What the host owes the bundle

The endpoint says what may be mounted; mounting it is the template's job, and four rules are not
negotiable.

1. **Serve the bundle with its digest.** Set the declared `integrity` on the `<script type="module">`
   that loads `entry`. A browser that cannot verify the bytes must not run them, and there is no
   fallback that loads it unchecked.
2. **The module never sees the session.** No cookie, no `localStorage`, no token. The host passes a
   narrow API instead: `host.fetch` (a request through the host, which owns the credential),
   `host.notify` (a message the host renders) and `host.navigate` (a route the host resolves
   against its own allow-list).
3. **No `eval`, no string execution.** A bundle is an ES module; `new Function`, `eval` and markup
   that carries script are outside the contract.
4. **CSP.** `script-src` lists the origins the operator authorized and only those, derived from the
   same records `modules trust` writes:

   ```text
   Content-Security-Policy:
     script-src 'self' https://cdn.example;
     object-src 'none';
     base-uri 'none';
     frame-ancestors 'none'
   ```

   Add the origin of every authorized `entry`, and re-check the header when a module is authorized
   or withdrawn. SRI checks the bytes; CSP checks where they may come from. One without the other
   is half the control.

## How to check it works

The three answers are one command each against a running instance. Without a session:

```bash
curl -sS -i http://127.0.0.1:8940/modules/api/registry
```

```text
HTTP/1.1 401 Unauthorized

{"status":0,"message":"A session is required."}
```

A session that may read the registry but holds none of a module's route permissions gets the
module list without that module; a session without `modules.registry` gets `403`:

```text
{"status":0,"message":"You are not allowed to see the module registry."}
```

The refusals are in the error log, one line each — the same lines quoted above — so a module that
is silently missing from the navigation can be diagnosed without guessing.

Replay the six exchanges above, with their real bodies, in the [registry playground](/registry).

## Next

- [Module catalogue](/docs/modules) — the modules that ship today and the two origins a module can come from.
- [Templates and the slot contract](/docs/templates) — the extension points a bundle's `slots` name.
- [Own module](/docs/use-cases/own-module) — a module from an empty directory to a working route.
