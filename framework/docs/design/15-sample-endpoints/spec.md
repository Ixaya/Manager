# Sample endpoints

The sample's account endpoints (`Sysusers`, `Profile`, `Login`) ship to
every project, so each is a pattern, not just an endpoint. This record
covers what they validate, what the Ion Auth layer beneath them refuses, and
the database keys that back both. Later work on the sample's endpoints adds
its section here.

## What was built

- **Ion Auth model.** `register()` drops the columns the model owns from
  `$additionalData` (`register_reserved_columns()`), with one `error` line
  naming the keys. `add_to_group()` adds only ids that pass
  `mgr_validate_id()` and name a group, skips a pair already held, and logs
  each refusal (`error`) and skip (`debug`); its count and return type are
  unchanged. Both live in `MGR_Ion_auth_model`; `third_party/BE` is untouched.
- **Ion Auth library.** `get_identity_column()` returns the `user` column
  logins use; code outside the library reads the setting there, not from
  `config_read('ion_auth')`.
- **Migrations.** `Manager_ion_auth_v5` adds a unique key on
  `user_group (user_id, group_id)`; `Manager_ion_auth_v6` adds an index on
  `group_id` and foreign keys to `user.id` and `group.id`, RESTRICT. Each
  checks the table first and stops with ids, changing nothing, when rows
  would be rejected. `MGR_Migration_builder::assert_no_orphans()` is the
  check for foreign keys, beside `assert_no_duplicates()`.
- **`Sysusers`.**
  - `get_requested_user(mixed $id)` takes its id as an argument (400, then
    404) and every later query uses the id the database returned.
  - `create_post()` and `update_post()` read `role` through
    `get_requested_roles()`: one id or a list, each valid and existing, else
    400, before any write. `update_post()` checks `add_to_group()`'s count
    after replacing the groups and answers 500 on a mismatch.
  - `create_post()` reads the identity by `get_identity_column()`;
    `update_post()` takes the whole form (presence and type checked, `null`
    clears).
  - `details_get()` answers `api_keys` as `{active, inactive}` counts
    (`User_key::count_by_user()`), never a key.
  - `delete_post()` looks the user up first (400, 404), answers 500 when
    `delete_user()` fails, then removes the profile image the record names.
- **`Profile`.** `password_post()` is its own endpoint: both fields are
  non-empty strings, the lockout is the one `login()` uses (429 before any
  hashing, 403 per wrong current password, attempts cleared on success).
  `edit_post()` takes the whole form and answers 400 to a non-empty
  `password`. `old_password` joins the default `rest_logs_params_protected`.
- **`Login`.** The registration example builds `$additionalData` from four
  named fields and reads the identity by column. It still answers 403 by
  default.
- **Skills and notes.** `mgr-auth` (registration and group membership,
  password change, the identity-column rule), `mgr-migrations`
  (`assert_no_orphans()`) and `mgr-rest-controller`
  (`references/full-example.md`). Consumer steps are in
  `system/docs/upgrading/next.md`.
- **Suite.** `GroupsTest`, `RegistrationTest` and the new `OrphanRowsTest`
  cover the library guards and the builder check.

Stated, not enforced: a user lookup proves existence, not authorization (a
multi-tenant project scopes the model); the group replace in `update_post()`
and the status, group and field writes are separate steps, not one
transaction; `register()` ignores the result of its own group adds.

## Open work

- A model method that replaces a user's groups in one transaction, which
  would let `update_post()` drop its count check.
- Controller-level regression tests for these endpoints; the suite has no
  controller harness.
- Declaring `old_password` per method in the REST log redaction, once the
  per-method declaration exists.
- Key rotation on a password change.
- Small corners left as they are: `create_post()` reads `status` with
  `== 1`, the admin `update` ignores `password=0`, a username or email
  conflict answers a generic 500.

The working rules live in `mgr-auth`, `mgr-migrations` and
`mgr-rest-controller`, and in the PHPDoc; the consumer side in
`system/docs/upgrading/next.md`.
