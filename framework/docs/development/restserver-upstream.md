# RestServer-derived third-party code

Two files under `system/third_party/RestServer/` derive from
`chriskacerguis/codeigniter-restserver` — the same upstream `REST_Controller`
itself comes from (`system/third_party/REST_Controller.php`), but tracked in
their own directory since the model shim and library shim each need their own
`system/{libraries,models}/MGR_<Name>.php` layer, per the standard alias
chain (see AGENTS.md's `system/third_party/` hard rule).

| File | Class | Chain |
|---|---|---|
| `system/third_party/RestServer/Format.php` | `RS_Format` | → `system/libraries/MGR_Format.php` → `system/package/libraries/Format.php` (`Format`) → project subclass |
| `system/third_party/RestServer/Rest_key_model.php` | `RS_Rest_key_model extends MY_Model` | → `system/models/MGR_Rest_key_model.php` → `system/package/models/Rest_key_model.php` (`Rest_key_model`) → project subclass |

`MGR_Format` is an empty-body shim, so the seam exists ahead of the first
thing that needs it, same reasoning as the model-shim work's empty
`Attachment`/`Domain` shims. `MGR_Rest_key_model` overrides its constructor,
which falls back to `''` (the main handle) when `rest_database_group` is
absent where the `RS_` file falls back to `'default'`, and the key methods
`suspend_key()`, `regenerate_key()`, `get_user_key()`, `_insert_key()` and
`_generate_key()`. The last builds the key from `random_bytes()` as
`rest_key_length` lowercase hex characters and keeps the `_key_exists()`
collision loop.

## `RS_Format`

Verbatim move of `Format` (Phil Sturgeon, Chris Kacerguis, @softwarespot,
DBAD license), loaded by `REST_Controller::response_via_format()`
(`REST_Controller.php:421`, `$this->load->library('format')`). Carries one
local edit that travels with any future re-vendoring:
`/** @phpstan-consistent-constructor */` above the class — required because
`factory()` calls `new static(...)`.

## `RS_Rest_key_model`

**Not a clean split, unlike `BE_Ion_auth_model`.** Upstream never shipped a
Keys *model* — only a Keys *controller* — so there is no pristine upstream
shape to keep separate from Ixaya's own additions. The conversion (credited
to `ho <ixaya.com>` in the file's own docblock) rewrote every method against
`MY_Model`'s multi-connection API (`check_connect()`, `$this->my_db`,
`$connection_name`), which is itself an Ixaya extension of CI3, not vanilla
Active Record. Splitting it into a `CI_Model`-based upstream layer plus an
`MGR_` layer re-implementing the same methods against `my_db` would double
every method body for no real separation. `RS_Rest_key_model extends
MY_Model` directly instead — precedented in this repo already by
`REST_Controller extends MY_Controller` (`system/third_party/REST_Controller.php:17`),
another third-party file coupling straight to the project-facing `MY_` base
rather than the CI3 stock class.

**This doc is attribution, not a merge checklist.** `auth-upstream.md` exists
because Ion Auth has a live upstream to periodically re-merge from.
`codeigniter-restserver`'s Keys controller has no model equivalent to ever
pull a new version of, so there is nothing to diff against on a future
upstream bump — this record's only job is to preserve provenance
(Phil Sturgeon, Chris Kacerguis, MIT license) and explain why the file sits
on `MY_Model` instead of `CI_Model`.

## `REST_Controller` — local edits

`system/third_party/REST_Controller.php` is upstream-tracked: fixes go in
`MGR_Rest_Controller`, and the file stays close to upstream so a merge stays
clean. It carries seven deliberate edits, below: the `rest->db` seam, the
`rest_language` fallback, the dispatch failure hook, the dispatch resolver,
the `auth_override` lookup seam, the `api_log` key columns seam, and the
`api_log` parameter redaction seam. The only
other difference is cosmetic: named-argument spacing in the
`_apply_cors_headers()` call.

**This record is complete from commit `954d3e0` onward** (`git diff
954d3e0^ -- system/third_party/REST_Controller.php` lists every difference).
Divergence from before that commit is unreconciled, among it a local rewrite
of `_auth_override_check()`. It gets reconciled by diffing the file against
upstream's own version at the next upstream merge.

### The `rest->db` seam

Landed in commit `3d0c173`.

The constructor's block that loads `rest->db` moved, verbatim, into
`protected function _load_rest_database()`, placed right after
`early_checks()` (`REST_Controller.php:379`). The two `$this->rest->db = …`
assignments became `return …`, and a trailing `return null;` was added. The
constructor calls it at the same point as before
(`$this->rest->db = $this->_load_rest_database();`, `:525`). Nothing else
changed: no docblock, no return type, no style fix.

`MGR_Rest_Controller::_load_rest_database()` overrides it. With keys or
logging on, it returns `database_cache(rest_database_group)`, so the REST
handle is the shared cached handle (main under the package default `''`).
Otherwise it defers to the parent.

**After any upstream merge, re-verify that both the method and its call site
survived.** If either is lost, the override silently stops applying, and the
REST handle goes back to an uncached second session on every request.
Upstream's own block reads `rest_database_group` directly, so an upstream
change to it has to be carried into the method, not restored inline.

### The `rest_language` fallback

Landed in commit `4658e74`.

In the constructor's language block, a null `rest_language` now falls back to
`$this->config->item('language')` where upstream falls back to `'english'`:

```php
$language = $this->config->item('rest_language');
if ($language === null) {
	$language = $this->config->item('language');
}
```

`config['language']` is the request language that `MGR_Controller` resolves
in its constructor (the parent call at the top of this constructor), so with
`REST_LANGUAGE` unset the REST controller's own messages follow it. The edit
has to live here: this constructor runs `$this->load->config('rest')` after
the parent call, which resets `rest_language` from the environment, so a
value written earlier by the resolver would be overwritten, and the fallback
is the only point that reads the item after that.

**After any upstream merge, re-check that the null branch still reads
`config['language']`.** If it reverts to `'english'`, REST messages stop
following the request language when `REST_LANGUAGE` is unset, with no error.
A locale in `MGR_LANGUAGES` also needs its own `rest_controller_lang.php`
(the package ships `english`, `spanish`, `japanese`); a missing one is a 500
on every REST call in that locale.

### The dispatch failure hook

Landed in commit `954d3e0`.

The body of the `catch (Exception $ex)` in `_remap()` moved verbatim into
`protected function _handle_dispatch_throwable(\Throwable $ex)`, placed right
after `_remap()`; the catch now calls it. A docblock was added, nothing else
changed. The parameter is typed `\Throwable` on purpose: PHP forbids narrowing
a parameter type in an override. `MGR_Rest_Controller` overrides it to log,
then render. The reasoning is in the error-contract design record.

**After any upstream merge, re-verify that both the method and the catch's
call to it survived.** If either is lost, an `Exception` thrown by an action
is still rendered but no longer logged, with no error.

### The dispatch resolver

`_remap()`'s inline resolution of the method to run moved into
`_resolve_controller_method(string $object_called, ?string &$segment = null, ?bool &$fallback = null): string`,
placed right before `_remap()`. It strips the format suffix (the regex
unchanged), appends the verb, and returns `index_{verb}` when that method
doesn't exist. The stripped segment and whether it fell back come out through
the two optional references. `_remap()` calls it, and shifts `$segment` onto
`$arguments` when `$fallback` is true, where upstream reassigned
`$object_called`. Dispatch and arguments are unchanged.

`MGR_Rest_Controller` calls it from its `_remap()` for the `group_methods` key
and from `_find_auth_override()` with `segment:`, so those lookups key on
exactly what `_remap()` dispatches to.

**After any upstream merge, re-verify the method and its call in `_remap()`.**
If `_remap()` goes back to inline resolution, nothing errors and dispatch
keeps working, but a later change to the strip or fallback rules then applies
to dispatch and not to the gates, and a gate can again be skipped.

### The `auth_override` lookup seam

The block in `_auth_override_check()` that finds the configured override
(`methods['*']`, `methods[<segment>]`, `methods[<segment>][<verb>]`) moved,
verbatim, into `protected function _find_auth_override()`, placed right before
`_auth_override_check()`. Its first line, `$auth_override_found = null;`, moved
with it, and the method ends with a `return`. `_auth_override_check()` now
reads `$auth_override_found = $this->_find_auth_override();` and keeps the
dispatch on the found value (`none`, `allow`, `basic`, `digest`, `session`,
`whitelist`) untouched. The surrounding function is the local rewrite that
predates the baseline above.

`MGR_Rest_Controller` overrides `_find_auth_override()` and does not call the
parent. The parent's block reads the raw `router->method`, so a format suffix
(`/x.json`) skipped the per-method entries. The override reads the same
entries against the suffix-stripped segment and adds
`methods[<controller method>]` (e.g. `index_get`) on top, later entries
winning; both keys come from the dispatch resolver above.

**After any upstream merge, re-verify the method and the call in
`_auth_override_check()`.** If either is lost, the override silently stops
applying: legacy per-method entries that tighten access under a public `'*'`
do not apply under a suffix, and `methods['x_get']` entries are ignored.

**When the deprecated `methods[<segment>]` and `methods[<segment>][<verb>]`
shapes are removed,** delete their two lines from the override. This edit stays
as a harmless default.

### The `api_log` key columns seam

The key column of `_log_request()`'s insert,
`'api_key' => isset($this->rest->key) ? $this->rest->key : ''`, became
`...$this->_log_key_columns(),`. The expression moved into
`protected function _log_key_columns()`, placed right after `_log_request()`,
and returns `['api_key' => <that expression>]`. The method has a docblock and no
return type, so without the override the insert is what upstream writes. The
limits insert in `_check_limit()` is untouched.

`MGR_Rest_Controller` overrides `_log_key_columns(): array` and does not call the
parent. It returns `['api_key' => '', 'key_id' => $this->_apiuser?->id]`: the
log row names the key by its `user_key.id` and carries no key, and `key_id` is
`NULL` when no key row identified the caller. The column comes from the package
migration `Manager_api_log_v2`.

**After any upstream merge, re-verify the method and the spread in
`_log_request()`'s insert.** If either is lost, the override silently stops
applying and rows record the key itself instead of `key_id`, with no error. A
column upstream adds to the insert goes into the literal beside the spread, which
stays in place of the `api_key` line.

### The `api_log` parameter redaction seam

The "Protect args keys" block in `_log_request()`, a loop over
`rest_logs_params_protected` that blanks the top-level names it finds by exact
case, moved verbatim into `protected function _log_protected_args($args)`,
placed right after `_log_key_columns()`, and ends with `return $args;`. In
`_log_request()` the block became `$args = $this->_log_protected_args($args);`.
The method has a docblock and no parameter or return type, so without the
override the log is redacted as upstream does. `_log_request()`'s signature and
its four calls in `_remap()` are untouched.

`MGR_Rest_Controller` overrides `_log_protected_args($args): array` and does not
call the parent. The parameter stays untyped because PHP rejects narrowing a
parameter type in an override; a return type is allowed. It resolves the method
with `_resolve_controller_method($this->router->method)`, the dispatch resolver
above, and replaces with `***` the value of every key, at any depth and without
regard to case, named by the union of `_log_protected_floor()`,
`rest_logs_params_protected`, `methods['*']['log_protect']` and
`methods[<controller method>]['log_protect']`. The walk is
`_redact_log_args()`.

**After any upstream merge, re-verify the call line in `_log_request()`.** If it
is lost, nothing is redacted, with no error. If the inline block comes back in
its place, the override is never reached, and redaction falls back to top-level
names matched by exact case, with `''` as the marker.
