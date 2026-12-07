# Sample endpoints — decisions

The rules themselves are in the skills and PHPDoc; this records only the
reasons a future editor would otherwise re-derive. The Ion Auth model, the
group-membership keys and the migration rules decided along the way are in
`01-auth-hardening` and `07-database-drivers`.

## `role` is a list, required, and validated before any write (2026-12-04)

Projects send a user's full set of groups and replace it by remove-all then
add, so `role` takes one id or a list. An empty `role` is a 400: a user to
take out of use is deactivated, not left without a group. An unknown id is a
400, not a 404, because a role is a field value and the URL resource is fine.

The remove and add steps are not wrapped in a transaction: the controller's
`$this->db` being the model's handle is unverified, and the count check plus
an idempotent retry bounds the damage (a subset of the requested groups,
never wider). A model method that replaces groups in one transaction is the
real fix and is parked as open work.

## Registration passes named fields, not a carrier object (2026-12-04)

The example reads each field it stores, so the code is the allow list and
there is nothing to keep in step with an `extras` object. No helper: the
idiom is native PHP and fails closed, and a helper would have no caller. The
upgrade note keeps the allow-list idiom over `extras` as an interim for
clients that cannot change yet.

## Password change is its own endpoint (2026-12-05)

The current-password check and the lockout belong to one action, so they are
not a branch of `edit`. Attempt tracking sits in the endpoint, not in
`change_password()`: changing the contract of a public method with one caller
was not worth it. The endpoint reads the identity from the caller's own row,
so its counter is the one `login()` uses.

## Full form over partial update (2026-12-05)

The sample's update endpoints write every field they name, so they require
every field. Treating an absent field as "leave it" would need per-field
presence handling in every project's copy; a required form is the same code
everywhere and a missing field cannot clear a column. JSON `null` is the
explicit clear.

## What the user endpoints return and remove (2026-12-06)

`details_get()` reports key counts: a key reaches a client only through its
own login. `delete_post()` removes only the file the record names, since the
directory cannot be removed through `Upload_lib` yet; the unknown-id 404 is
the endpoint's, and `delete_user()`'s own contract is unchanged.

## Skill size: `mgr-auth` and `mgr-migrations` stay over the cap (2026-12-06)

`mgr-auth` is 16,956 bytes after a rewrite that moved the worked code block
out and folded the registration text; `mgr-migrations` is 25,260 and was past
the cap before. What remains is silent-failure and security content
(lockout, token design, seams, registration and group rules), which the
authoring guide keeps in `SKILL.md` over splitting the skill. Revisit the
sizing strategy as a whole, not per skill.
