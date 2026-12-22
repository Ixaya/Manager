---
title: Code style and the two gates
description: How code in a Manager project is typed, documented and formatted, and the two commands that must pass before a change is finished.
lang: en
nav_label: Code style
order: 9
group: guides
---

# Code style and the two gates

New code has to be indistinguishable in style from the code already in the tree, which is why one file sets
the example and two commands decide whether a change is finished. The page covers typing, PHPDoc, comments,
formatting, error handling, and where a written explanation belongs.

## When to use this

Read it before the first write or edit of any PHP, shell, YAML, env-template or SQL file, not only new files.
It applies whenever you add a comment or a PHPDoc block, or hide a failure from a caller: a swallowed
exception, a discarded return value, a generic error response.

It does not apply to Markdown, which follows the documentation standard instead. It also does not decide
*what* to build: models, endpoints, migrations and cache each have their own guide.

## Steps

### Read the exemplar before writing

The style reference is `system/core/MGR/Model.php`. The two files that show the same rules applied to schema
building and query building are `system/libraries/MGR_Migration_builder.php` and
`system/core/MGR_Model_Dyn.php`. Read the method you are about to imitate before writing a new one.

### Type every surface

Everything is typed: properties, parameters and returns, including unions (`int|string|bool`) and nullables
(`?array`). No untyped signature in new code. Typed properties with initializers sit at the top of the class,
configuration properties before state properties, as in `MGR_Model`:

```php
protected ?object $my_db = null;
protected MgrDriver $my_db_driver;

protected string $table_name = '';
protected string $primary_key = 'id';
```

Beyond typing, the language level is the 8.4 era on an 8.3 floor: enums, `readonly`, promoted constructors,
`match`, named arguments, first-class callables, DNF types, spread of string-keyed arrays and typed class
constants are allowed. Property hooks, asymmetric visibility and the pipe operator need a newer runtime and
are not.

### Keep PHPDoc to what a caller needs

One summary line, `@throws` when the method throws, and `@param`/`@return` only where they carry something
the signature cannot: an array shape, or a by-reference role. A self-explanatory function gets the summary
alone. This is the shape used across `MGR_Model`:

```php
/**
 * Resolves the id of the row just inserted.
 *
 * @return int|string|bool The new id, or false if it could not be read back.
 */
protected function insert_id(): int|string|bool
```

A by-reference output parameter (`?string &$error = null`) returns a second value beside the primary return.

### Name the arguments at the call site

Named arguments are mandatory for boolean arguments and when skipping defaults, and standard for calls with
three or more arguments. Both signatures below take exactly these names:

```php
$this->set_alter_keys(data: $data, delete: true);

$this->field(name: 'email', type: MgrFieldType::VarChar, constraint: 254);
```

`set_alter_keys(array &$data, bool $delete = false)` is declared in `system/core/MGR/Model.php`; `field()` is
declared in `system/libraries/MGR_Migration_builder.php`.

### Use guard clauses, strict comparisons and `match`

No `else` after `return` or `throw`. Compare with `===` and `!==` — older files mix `==`, and that is not a
pattern to copy. Map values with `match` rather than `switch`, as `MGR_Model::insert_id()` does:

```php
$sql = match ($this->my_db_driver) {
    MgrDriver::MySQL, MgrDriver::MariaDB => 'SELECT LAST_INSERT_ID() AS id',
    MgrDriver::SQLite                    => 'SELECT last_insert_rowid() AS id',
    default                              => null,
};
```

Names are descriptive rather than short: `$connection_name`, not `$conn`; `get_unique_hash()`, not `uhash()`.
Loop variables and tiny closures may stay short. Methods, properties and variables are snake_case; enums and
value-object classes are PascalCase (`MgrFieldType`, `MgrDriver`). Identifiers and comments are English only.

### Make invalid state impossible

Validate at construction and fail loud, with a class-prefixed message and an `InvalidArgumentException`;
mark a class `final` when it is not designed for extension; give a value object `readonly` promoted properties
and build it with named arguments:

```php
final class MGR_Model_Dyn_join
{
    public function __construct(
        private readonly string                  $table,
        private readonly MGR_Model_Dyn_join_type $type,
        private readonly array                   $on,
    ) {
        $this->_validate();
    }
}
```

`MgrFieldBuilder::_validate()` in `system/libraries/MGR_Migration_builder.php` is the same shape for a column
definition. Never silently skip input that failed validation.

### Write two kinds of comment, both short

A function header serves whoever calls the function: enough to use it without reading the body. An inline
comment serves whoever edits the function next, and only when the code cannot say it itself — a non-obvious
constraint, an assumption, a *why*. One or two lines, up to four for a constraint stated as a direct effect
("must stay above X, or Y breaks"). No pointer to another document, no dates, no review or phase labels, and
no line that restates what the next line does.

The same rules apply to `#` and `--` comments in shell, YAML, env templates and SQL. An env template gets
terse fragments; a full sentence is reserved for a gotcha the value cannot show, such as the session URL in
`sample/docker/env/sample.priv.env` being parsed with `auth=` rather than `password=`.

### Log every failure you suppress

A change that hides detail from its caller — a generic error response, a swallowed exception, a discarded
return — writes a log entry in the same change. An error path that leaves no trace is worse than the
disclosure it was meant to prevent. `log_message()` accepts the levels `error`, `debug`, `info` and `all`;
`'warning'` is not one of them, so the entry is dropped.

<!-- verify: the accepted level list and the dropped-entry behaviour live in the vendored log handler, which is not present in this checkout -->

### Put the access guard on the first lines

Every controller, model, library, helper, config file, migration and language file starts with
`defined('BASEPATH') or exit('No direct script access allowed');` directly below `<?php`, within the first
three lines and never below a header comment. Seeds and views are exempt.

### Run the two gates

`php-cs-fixer fix` applies PSR-12 with tabs, LF line endings and short array syntax, configured in
`.php-cs-fixer.php` for the trees `sample/application/`, `extras/` and `system/`. `phpstan analyse` runs at
level 5 as configured in `phpstan.neon`. Both must pass before a change is finished.

<!-- verify: neither command can run in this environment (no PHP runtime), so its console output is unproven here -->

### Record the decision where the scope lives

A non-obvious choice — an algorithm, an external workaround, a schema tradeoff — gets one dated line in the
Decisions section of the document that owns the area, the project's `docs/modules/<module>.md` for a
module-scoped choice. Documentation never lives beside the code it describes, and a method's PHPDoc block is
its documentation. The standard for the whole repository is `framework/docs/documentation.md`, shipped to
projects as `sample/docs/documentation.md`.

## How to check it works

Run `php-cs-fixer fix` from the repository root. The observation is a clean tree afterwards: a second run
reports no file changed, because the first already applied tabs, LF and short arrays everywhere the finder
looks. Then run `phpstan analyse`: the observation is exit status 0 with no diagnostic.

<!-- verify: exit status of both commands and the "no file changed" observation; no PHP runtime in this environment -->

## Common errors

| What you see | Why it happens | What to change |
|---|---|---|
| `phpstan analyse` reports a missing type on a new method | the signature was written without types | type the parameter, the return, or both |
| `php-cs-fixer fix` rewrites every line of your file | spaces instead of tabs, or CRLF endings | run the fixer before finishing; keep tabs and LF |
| every request answers `No direct script access allowed` | the guard sits below a header comment, or is missing | move it directly under `<?php` |
| a `log_message('warning', ...)` call leaves no entry | `warning` is not an accepted level | use `error`, `debug` or `info` |
| an error path returns a generic message and the log is empty | the failure was suppressed without a trace | add the log entry in the same change |
| the fixer rewrites files you never opened | the finder covers whole trees, not a diff | expected; the rewrite is the formatter's, not a defect |

## Next

The same change usually ends with a deployment or a live check: `/docs/guides/docker-and-ops` covers running
the stack, and `/docs/guides/probes` covers proving a running instance answers. The full documentation
standard this page follows is `framework/docs/documentation.md`.
