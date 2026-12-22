---
title: "Pages, views and forms"
description: "Web controllers, the layout every page renders inside, the four views the scaffold ships, and how a submitted form answers without losing the user's input."
lang: en
nav_label: "Pages and forms"
order: 5
group: guides
minutes: 16
---

# Pages, views and forms

A web page here is a controller that declares its theme with properties and renders its content view inside a
layout, so every page of a site area shares one header, footer and asset list without repeating them.

## When to use this

Use it for anything a browser renders as a page: a public site, a dashboard, a printable report. The alternative
is not "a simpler controller" — a page controller that calls the view loader directly loses layout and theme
resolution, and one that returns JSON belongs in [REST endpoints](/docs/guides/rest-endpoints) however small it
is.

## Steps

### Extend the right base class

```php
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

`MY_Controller` is the plain web base. Extend `APP_Site_Controller` instead when the page needs the
`?language=` switch or the HTML-error guard described below; it is a shipped subclass in
`sample/application/core/APP_Site_Controller.php` and a good template for a project's own base. Do not extend
`MGR_Site_Controller` directly: unlike the files in `application/core/`, it is not autoloaded, and a controller
that names it needs its own `require` — the exact line the shipped subclass already carries.

### Declare the theme with three properties

| Property | Effect |
|---|---|
| `$_container` | first layout path segment, usually the site area or module |
| `$_theme` | second segment; also handed to the views as `$module` |
| `$_layout` | layout view name, `layout` by default |
| `$session_enabled` | `true` loads the session library |
| `$language_enabled` | `true` loads the controller's own language file, named by `$language_file` or the lowercased class name |

Set them before `parent::__construct()` — the constructor resolves the layout once, from
`{container}/{theme}/{layout}`, and stores it. A missing language file is an error, so enable the language only
where the file exists.

When several controllers share a theme, put the properties in one base controller instead of repeating them.
That is the whole point of the split: a theme is a property, not a config file.

### Render through `load_view()`

```php
$this->load_view($page, $data);                    // inside the resolved layout
$this->load_clean_view($page, $data);              // inside the `layout_clean` layout
$this->load_view($page, $data, 'print/invoice');   // explicit layout override
```

The layout receives your `$data` plus `$page`, the content view to render, and `$module`, the theme. That is why
`layout.php` only has to include `$page` where the page body belongs.

`$page` and the layout path are names the server chooses. A page selected by a request value — a slug, a
template code — goes through a lookup or an allow-list first; a name carrying a `..` segment throws
`InvalidArgumentException`.

The scaffold ships the view split to copy: `layout.php`, `header.php`, `footer.php` and `content.php` under
`sample/application/views/site/`, with no CSS and no JavaScript. Assets are the project's choice: the integration
points are `header.php` for styles and `footer.php` for body-end scripts.

### Read the submitted fields

A form posts to an action on the same controller. Read the fields through the input class rather than the raw
superglobals, and treat every field as absent until proven otherwise:

```php
public function save(): void
{
    $title  = (string) $this->input->post('title', true);
    $amount = (string) $this->input->post('amount', true);

    if ($title === '') {
        // re-render the form with what the user typed, never a blank one
        $this->load_view('invoice_form', ['title' => $title, 'amount' => $amount, 'error' => 'A title is required.']);

        return;
    }
}
```

`empty_row()` on the model produces a blank row shaped like its table
(`$this->invoice->empty_row()`), which is what a create form renders when it has no stored values yet. On a
re-render, pass the submitted values back: a form that answers a validation failure with an empty body is how
users lose their work.

Cross-site request forgery protection is **off in the shipped configuration**
(`$config['csrf_protection'] = false` in `application/config/config.php`). Turn it on for a project with
cookie-based sessions, and list the endpoints that cannot carry a token — an API consumed by a device, or an
inbound webhook — in `csrf_exclude_uris`. Everything else on that page — the token field in the form, the keys
that name it — is the project's to wire; the framework only owns the switch.

Uploads from a page use the controller's own proxies, `$this->upload_file()` and `$this->upload_image()`, which
wrap the framework's upload library and return the stored path or an error message instead of a PHP error.

### Answer a JSON caller without making it a second controller

`json_response($data)` emits a JSON body and stops. It exists for small in-page endpoints that a rendered page
already has, and pages that use it keep working. A new JSON endpoint — anything another client will call — is a
controller under `controllers/api/`, not this.

### Serve two languages from one page

The request language is resolved once in the controller constructor, before any language file loads, and only
names listed in `MGR_LANGUAGES` (an environment value, `english` and `spanish` by default) are accepted.

| Base class | Where the language comes from |
|---|---|
| `MY_Controller` | the `X-Language` request header |
| `APP_Site_Controller` | `?language=` when `$language_enabled` is on, then the session value, then the header |

The framework never writes the session value; a language picker in the project does. Header negotiation
(`Accept-Language`) is not part of the resolution: a project that wants it overrides `language_candidates()`
and appends its own candidates to the parent's list.

### Make errors readable in a browser

`MGR_Exceptions::$api_only` defaults to `true`, which forces every error to JSON — correct for an API, poor for
a person. Setting `$api_only = false` in the project's `application/core/MY_Exceptions.php` gives a `text/html`
request the HTML error views in `application/views/errors/html/`, with a generic message for a suppressed 5xx in
production.

There is one trap worth knowing before it bites: an uncaught exception inside a plain `MY_Controller` action
answers a body-less HTTP 500 in production, though it is logged. Nothing catches it there, and the framework's
handler runs later than the base's own error gate. Extending `APP_Site_Controller` is the fix — it carries the
dispatch guard — and it does not cover an exception thrown in a constructor, nor a controller that defines its
own `_remap()`, which replaces the guard silently.

## How to check it works

Request the page and read the HTML your browser receives: the layout's header and footer wrap the content view,
and the content part appears exactly where `layout.php` includes `$page`. Then check the three things that are
easy to get wrong:

1. The layout path. Ask for the page with a deliberately wrong `$_theme` and confirm the failure names the view
   it could not find under `{container}/{theme}/` — that message shows which path was resolved.
2. The error path. Throw an exception in an action and confirm what the browser gets: JSON while `$api_only` is
   `true`, an HTML page once the project's `MY_Exceptions` sets it to `false`.
3. The language. With two locales in `MGR_LANGUAGES`, request the same page with `?language=spanish` on a site
   controller and confirm the rendered strings change; on a plain `MY_Controller` the query parameter must have
   no effect, which is the difference between the two bases showing.

## Common errors

| What you see | Why it happens | What to change |
|---|---|---|
| the page renders without header or footer | the action called the view loader directly | render through `load_view()` |
| the layout is never found | `$_theme` or `$_container` set after `parent::__construct()` | set both before the parent call |
| `InvalidArgumentException` about a view name | the name came from request input and carries `..` | resolve the name through a lookup first |
| a language file cannot be loaded | `$language_enabled` is on and the file does not exist | name the file with `$language_file`, or turn the switch off |
| `?language=spanish` changes nothing | the controller extends `MY_Controller` | extend `APP_Site_Controller` |
| the browser gets JSON for a broken page | `$api_only` is still `true` | set it to `false` in the project's `MY_Exceptions` |
| a body-less 500 with nothing in the browser | an exception in a plain `MY_Controller` action | extend `APP_Site_Controller` |
| a form submission is rejected by the site's own rules | CSRF protection was switched on without the token in the form | add the token field, or list the URI in `csrf_exclude_uris` |
| a validation failure returns a blank form | the submitted values were not passed back | re-render with the received values |

## Next

[REST endpoints](/docs/guides/rest-endpoints) is the JSON half of the same module, and
[use case: a site with pages and forms](/docs/use-cases/site-with-forms) walks the whole frontend in order. The
theming contract in full — every property, the resolution rules and domain-driven theme selection — is documented
beside the controller base in `system/core/MGR/Controller.php`, with the scaffold's walkthrough in
`sample/docs/development/frontend-theming.md`.
