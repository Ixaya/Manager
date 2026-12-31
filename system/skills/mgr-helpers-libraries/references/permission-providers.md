# Permission providers

A provider is one source of decisions for `permission_lib`. It implements
`MGR_Permission_provider` and answers, for one caller and one slug, `true`
(allow), `false` (deny) or `null` (abstain: it says nothing about the slug).

## How the answers combine

`permission_lib->can()` asks every registered provider, in registration
order:

- a `false`, or a throw (logged at `error` with the provider's class),
  denies at once, whatever an earlier provider answered;
- one `true` and no deny grants, and the `group` / `level` fallback is
  never consulted;
- when every provider abstains, the `group` / `level` in `$context` decide
  as the REST gate does: either axis passing grants, and `level` 0 or
  `group` `'none'` means no gate on that axis. With neither declared, the
  call denies and logs `error` for an identified caller.

A restriction provider (an entitlement, a feature toggle, a step-up check)
therefore answers `false` or `null`, never `true`: one allow skips the
route's own `group` / `level`.

## Writing one

The interface is not autoloaded. A provider file that does not require it
fails with `Interface "MGR_Permission_provider" not found` whenever it is
loaded before `permission_lib`, so require it by path. The constructor
takes no arguments: the library builds a configured provider with
`new $class_name()`.

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

require_once MGRPATH . 'libraries/MGR_Permission_provider.php';

class Billing_permission_provider implements MGR_Permission_provider
{
	public function decide(int|string|null $user_id, string $slug, array $context = []): ?bool
	{
		if (!str_starts_with($slug, 'billing.')) {
			return null;
		}

		// ...
		return false;
	}
}
```

- `$user_id` is `null` for an unidentified caller, and the provider still
  runs: it may allow one. The fallback never passes a `null` caller.
- `$context` is whatever the caller passed. From a REST route's
  `permission` key it holds that route's `group` and `level`.

## Registering

- **Config:** `application/config/lib_permission.php` sets `providers`,
  class => file, replacing the package's empty list. The library requires
  each file and builds each class when it is first loaded in a request.

  ```php
  $config['providers'] = [
  	'Billing_permission_provider' => APPPATH . 'modules/billing/libraries/Billing_permission_provider.php',
  ];
  ```

- **Code:** `$this->permission_lib->register_provider($provider)` appends
  after the configured providers, for the rest of the request. There is no
  dedupe: register once.
- **Elsewhere:** override the protected `configured_providers(): array`
  (class => file) in a project `application/libraries/Permission_lib.php`
  (`class Permission_lib extends MGR_Permission_lib`, after a
  `require_once MGRPATH . 'libraries/MGR_Permission_lib.php';`).

A configured provider whose file does not exist, or whose class does not
implement the interface, throws `InvalidArgumentException` when the library
loads, so every request that consults `permission_lib` answers 500 until
the config is fixed. It is never skipped.

## Checking a resource, not just the action

The REST gate checks the action. A check that needs the record (ownership,
a tenant) is a `can()` inside the action, with the record in `$context`:

```php
$this->load->library('permission_lib');
$allowed = $this->permission_lib->can(
	user_id: $this->user_id,
	slug: 'billing.invoice_edit',
	context: ['invoice_id' => $invoice_id, 'level' => LEVEL_ADMIN],
);
if (!$allowed) {
	$this->response(['status' => 0, 'message' => $this->lang->line('text_rest_user_unauthorized')], REST_Controller::HTTP_UNAUTHORIZED);
}
```

A `can()` that passes neither `group` nor `level` denies unless a provider
decides, and logs `error` for an identified caller: on a project without
that provider, the check can never pass.
