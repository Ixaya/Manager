---
name: mgr-web-controllers
description: Use when creating or editing a web page controller, loading views, working with themes/layouts, or rendering HTML (rather than JSON) error pages in this codebase. Teaches the MY_Controller / MGR_Controller conventions of the ixaya/manager framework — controller-based theming ($_container/$_theme/$_layout), layout resolution, load_view(), domain-driven themes, the $api_only error-rendering switch — instead of vanilla CI3 $this->load->view() calls.
---

# Manager Web Controllers (MY_Controller / MGR_Controller)

> **Prerequisite:** this skill assumes `mgr-code-style` is loaded — invoke it
> before writing any code. It owns naming, typing, PHPDoc, and the comments
> policy; this skill only covers web controllers, views, and theming.

Every web page controller extends `MY_Controller` (alias of `MGR_Controller`,
which extends `CI_Controller`). Theming is configured per controller through
properties, not in a config file, and views render through `load_view()` — a
direct `$this->load->view()` call bypasses layout and theme resolution
entirely. API endpoints are not web controllers; they extend
`APP_Rest_Controller` under different conventions.

Source of truth (only read if something here is insufficient):
- `vendor/ixaya/manager/system/core/MGR/Controller.php` — the implementation:
  theming properties, `resolve_layout()`, `load_view()`, `resolve_theme()`,
  session/language loading
- `vendor/ixaya/manager/system/core/MGR_Site_Controller.php` — the opt-in
  dispatch guard (see "HTML error pages" below)
- `application/core/MY_Controller.php` — project shim (`extends
  MGR_Controller`); project-level overrides and shared defaults go here
- Package `Domain` / `Theme` models
  (`vendor/ixaya/manager/system/package/models/`) — per-domain theming

## Hierarchy

```
CI_Controller
└── MGR_Controller                            (theming, views, language,
    │                                          optional session)
    ├── MY_Controller extends MGR_Controller   (plain web pages)
    └── MGR_Site_Controller extends MGR_Controller  (opt-in dispatch guard)
        └── APP_Site_Controller extends MGR_Site_Controller  (worked example)

REST_Controller
└── MGR_Rest_Controller
    └── APP_Rest_Controller extends MGR_Rest_Controller   (see mgr-rest-controller)
```

Web page controllers extend `MY_Controller` — or `APP_Site_Controller` (or
another `APP_Site_Controller` subclass in the project's own
`application/core/`, whichever fits the controller being built) for the
dispatch-guard behavior in "HTML error pages" below. Never extend
`MGR_Site_Controller` directly: unlike
`application/core/` files, it isn't autoloaded, so a controller doing that
needs its own boilerplate `require` — the exact line `APP_Site_Controller`
already carries for you. API controllers extend
`APP_Rest_Controller` — different skill, different conventions.

## Controller-based theming

Theming is configured per controller (not in a config file). Set the
properties before/in the constructor:

| Property | Effect |
|---|---|
| `$_container` | First layout path segment (e.g. a module or site area) |
| `$_theme` | Second segment; also exposed to views as `$module` |
| `$_layout` | Layout view name; defaults to `layout` |
| `$session_enabled` | `true` loads the session library (+ flashdata kind default) |
| `$language_enabled` | `true` loads the controller's own language file(s) — `$language_file` name(s), defaults to the lowercased class name, so set it only where that file exists (a missing file is an error); on `APP_Site_Controller` pages it also allows `?language=` |

`resolve_layout()` builds the layout path as `{container}/{theme}/{layout}`
(each segment optional). The constructor resolves it once into
`$_layout_path`.

For one-off controllers set the properties directly; when several controllers
share a theme, put them in a shared base controller.
`application/core/APP_Site_Controller.php` is a worked example shipped with
the scaffold — a minimal base controller with no theme, session, or CMS
state, just `$_container` set before `parent::__construct()`. Copy that
pattern for a project's own base controller(s); see
`docs/development/frontend-theming.md`
for adding a real theme (assets, a `$_theme` value, header/footer content) on
top of it.

Session-based pages gated on an Ion Auth group are a base controller too.
Minimal shapes (add themes, flash messages and redirects to taste):

```php
class Admin_Controller extends MY_Controller
{
	protected string $group_needed = 'admin';

	public function __construct()
	{
		$this->_container = 'admin';
		$this->session_enabled = true;
		parent::__construct();

		$this->load->library('ion_auth');
		if (!$this->ion_auth->logged_in()) {
			redirect('/auth');
		}

		if (!$this->ion_auth->in_group($this->group_needed)) {
			redirect('/');
		}
	}
}

class Private_Controller extends MY_Controller
{
	public function __construct()
	{
		$this->session_enabled = true;
		parent::__construct();

		$this->load->library('ion_auth');
		if (!$this->ion_auth->logged_in()) {
			redirect('/');
		}
	}
}
```

## Request language

The request language is resolved once, in the `MGR_Controller` constructor,
before anything loads a language file (Ion Auth, form validation, the
controller's own file all follow it). Only values listed in `MGR_LANGUAGES`
are accepted, by exact match; anything else is ignored and the configured
`language` stays. `language_candidates()` returns the names to try in
preference order, and the first allowed one wins:

| Where | Candidates |
|---|---|
| `MGR_Controller` (every web and REST controller) | the `X-Language` request header |
| `MGR_Site_Controller` / `APP_Site_Controller` | `?language=` (only with `$language_enabled`), then `$_SESSION['language']`, then the header |

Plain `MY_Controller` pages get the header only, so a page that relied on
`?language=` or the session extends `APP_Site_Controller`. The project's own
code writes `$_SESSION['language']` (for example from a language picker); the
framework never does. For REST, `REST_LANGUAGE` unset makes the controller's
own messages follow the same language; set, it pins them.

Other sources, such as `Accept-Language`, are a project override that appends
to the parent's list; the framework does no header negotiation:

```php
protected function language_candidates(): array
{
	$idioms = ['en' => 'english', 'es' => 'spanish'];
	$candidates = [];

	foreach (explode(',', (string)$this->input->server('HTTP_ACCEPT_LANGUAGE')) as $part) {
		$tag = strtolower(trim(explode(';', $part)[0]));
		if (isset($idioms[substr($tag, 0, 2)])) {
			$candidates[] = $idioms[substr($tag, 0, 2)];
		}
	}

	return [...parent::language_candidates(), ...$candidates];
}
```

This keeps the header's order and ignores `q` weights.

## Loading views

```php
$this->load_view($page, $data);          // renders $page inside the resolved layout
$this->load_clean_view($page, $data);    // same, but with the `layout_clean` layout
$this->load_view($page, $data, $layout_path); // explicit layout override (bare name
                                              // is re-resolved through {container}/{theme}/)
```

The layout view receives `$data` plus `$page` (the content view to render) and
`$module` (the theme). Don't call `$this->load->view()` directly in page
controllers — that bypasses layout/theme resolution.

`$page` and `$layout_path` are view names the server chooses. A page picked by
a request value (a slug) goes through an allow-list or lookup first, never
straight into `load_view()`; a name with a `..` segment throws
`InvalidArgumentException`.

`json_response($data)` emits a JSON body and dies. Existing pages use it for
small AJAX endpoints — leave those alone, but don't write new ones. A new JSON
endpoint belongs in `APP_Rest_Controller` however small it is (see
mgr-rest-controller).

File uploads from web controllers: use the built-in proxies
(`$this->upload_file()`, `$this->upload_image()`) — see mgr-helpers-libraries
(`upload_lib`).

**The `MGR_Controller` helpers are `protected`** (`load_language`,
`load_session`, `load_clean_view`, `load_view`, `json_response`,
`upload_file`, `upload_image`, `put_file`, `get_file_base64`,
`display_file`, `display_image`): call them from the controller itself. Outside a
controller, call `upload_lib` instead of the file helpers; the others are
controller-only. Only actions are `public` on a controller.

## Domain-driven theming

Call `resolve_theme()` (typically from a base controller's constructor) to
theme by request host: it looks up `$_SERVER['HTTP_HOST']` in the `Domain`
model, follows `redirect_url` if set, stores `$_domain_id` /
`$domain_client_id`, and overrides `$_theme` from the domain's `Theme` row.
The row's `shortname` is a view-path segment: a value with a `..` segment, or
a missing `Theme` row, is not applied (`$_theme` keeps the controller's value)
and is logged at `error`; `resolve_theme()` never throws.

## HTML error pages

`MGR_Exceptions::$api_only` (default `true`) forces every error response to
JSON, even for a browser. With `$api_only = false` in a project's
`MY_Exceptions`, a `text/html` request gets CI's HTML error views
(`application/views/errors/html/`) — generic `error_general` for a
suppressed 5xx in production.

**An uncaught exception in a plain `MY_Controller` action renders an empty
HTTP 500 in production** (still logged): CI3's own handler gates on
`display_errors` before `MGR_Exceptions` runs, and unlike a REST controller
nothing catches it. The fix is opt-in — extend `APP_Site_Controller` (or
another subclass of it, per "Hierarchy" above), never a guard on
`MGR_Controller` or a project-wide handler. A constructor exception is still
not covered, and a controller defining its own `_remap()` silently loses the
guard. Mechanics and templates: `references/html-error-pages.md`.

## Anti-patterns

```php
// WRONG — bypasses layout and theme resolution
$this->load->view('admin/dashboard', $data);

// WRONG — layout path hand-assembled instead of resolved
$this->load->view($this->_container . '/' . $this->_theme . '/layout', $data);

// RIGHT — properties declare the theme, load_view() resolves the layout
class Dashboard extends MY_Controller
{
    protected ?string $_container = 'admin';
    protected ?string $_theme     = 'default';

    public function index(): void
    {
        $this->load_view('dashboard', ['title' => 'Dashboard']);
    }
}
```
