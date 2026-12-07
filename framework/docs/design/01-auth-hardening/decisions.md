# Auth hardening — decisions

Operator decisions with their rationale, condensed from the workspace
records. Item ids (C10, F4, LB3...) are the workspace numbering, kept for
traceability to commits and probe names. The resulting rules live in
`system/skills/mgr-auth/SKILL.md`; the `BE_` edit inventory in
`framework/docs/development/auth-upstream.md`.

## Structural

- **2026-07-12: `BE_` files may be edited, as one-commit documented
  exceptions.** The subclass-preference rule stands, but genuine defects in
  the fork with no clean subclass seam are fixed directly in the `BE_`
  files, batched in single coherent commits, recorded in `auth-upstream.md`, and
  re-verified after any upstream merge. Scattering them across unrelated
  commits is forbidden.
- **2026-07-12: lang keys are FLAT (CI3 style).** The half-finished upstream
  `IonAuth.` prefix migration was completed in the flat direction because
  the production legacy lang files are flat (LA8 evidence). Two orphan keys
  remapped to existing ion_auth keys rather than adding new lang entries.
- **2026-07-13: sessions are re-checked at call time, but never
  force-loaded.** `use_sessions()` replaces the constructor-frozen flag
  (fixes the load-order fragility) yet deliberately does NOT do legacy's
  `load->library('session')` — force-loading would permanently flip the
  intentional sessionless/API mode into session mode. The model owns the
  check; the library delegates (single source of truth).
- **2026-07-13: the legacy `login()` 4th arg is replaced by
  `disable_session()`, not restored.** An explicit opt-out on the model
  (reached via the library `__call`) keeps the `BE_` signature untouched and
  makes REST endpoints declare intent instead of relying on a positional
  flag.

## Parity calls (vs upstream CI4)

- **PB1: restore the id-less convenience as LIBRARY wrappers.**
  `get_users_groups()`/`add_to_group()` keep required-id model signatures;
  the subclass library adds session-fallback wrappers. `get_users_groups()`
  coerces a missing id to 0 (chainable empty result, never a bare array) so
  no caller's `->result()` chain breaks.
- **PB3/F4/C10 (decided once, as a trio): lockout does ZERO hashing and runs
  BEFORE the credentials query; every other failed login costs exactly one
  KDF op.** Lockout state is already disclosed by its distinct error, so
  hashing there only creates a CPU-amplification vector; the dummy hash
  moved into the absent-user branch to equalize timing with
  `verify_password()`. Deliberate deviation from upstream (which hashes on
  lockout) — do not restore parity.
- **PB6: `is_admin()` keeps no `logged_in()` gate** — coherent with
  sessionless/API mode; the method answers "is X in the admin group", and
  callers wanting caller-authorization combine it with `logged_in()`.
- **PB7: `cacheUserInGroup` reverted to `protected`.** The `public` was a
  CI3-era leftover (library-side `in_group()` needed it); `in_group()` now
  lives in the model. Operator swept external projects: no consumer.
- **PA4: Postgres is fully supported with bare `insert_id()`** — CI3's
  postgre driver implements it as `SELECT LASTVAL()`; the sequence-name arg
  is a CI4-driver requirement only. Runtime-proven; no MySQL-only
  commitment.
- **C13: the ungrouped `or_where` in `clear_login_attempts()` is
  deliberate** (one delete clears the identity's attempts AND purges expired
  rows table-wide) — documented with an inline comment instead of "fixing"
  the precedence.

## Legacy calls (vs the CI3 production code)

- **LB2/F1 (the `client_id` knot, fixed as a pair, LB2 first):**
  `get_client_id()` was repaired (dead `allow_session` guard replaced with
  `use_sessions()`) rather than deleted, because external legacy projects
  migrating to 2.0 use it. F1 then closed the lifecycle: cleared on
  deactivation via the `recheck_session_unset_keys()` seam, written/purged
  on login via a `set_session()` mirror (`property_exists` semantics: a
  selected-but-empty column purges stale values; an unselected column leaves
  project-written keys alone). A full session-teardown override was
  REJECTED as too invasive for a mid-request recheck.
- **LB9: `'argon2'` maps to ARGON2ID (legacy semantics), with a new explicit
  `'argon2i'` case** — upstream's argon2-to-ARGON2I mapping would silently
  downgrade migrating projects' hashes.
- **LB11: `register()` no longer hardcodes `'username' => $identity`.**
  Merge order let the CI4 line clobber an explicitly-passed
  `additionalData['username']`; operator's email-identity projects pass
  non-email usernames there. Only the configured identity column is
  framework-owned. Deliberate deviation from CI4.
- **LB5/LB7/LB8/LB10: KEEP the new signatures/formats** (object returns,
  template rendering, strict types, remember-only cookie cleanup). Loud
  failures (TypeError, `__call` throw) are acceptable migration surfaces;
  silent ones got `system/docs/upgrading/2.0.0.md` entries (items 2b, 2c) or
  code fixes.
- **C3/C4: dead code deleted, not preserved** — unreachable `__call`
  aliases; the never-written identity-cookie auto-login block plus its
  config key. Operator grep across external projects found zero callers.

## Security calls

- **F2 (option i): add the missing admin hash config keys** so enabling
  `useRoleBasedHashing` cannot fatal — but their env keys stay OUT of the
  env samples (the framework disables role-based hashing on purpose; the
  config keys are a guard, not a feature to advertise).
- **F3 (option c): `trackLoginIpAddress = true` by default.** Validated
  first: the flag scopes lockout to the identity+IP PAIR, never IP alone,
  so it strictly narrows lockout. Accepted tradeoffs: IPs stored in
  `login_attempt` (retention consideration), per-IP attempts for rotating
  attackers.
- **F6 (option B + doc note): atomic `reset_password_with_code()` in the
  subclass library.** Identity comes from the code's user row by
  construction. No explicit clear on success — single-use already holds via
  `set_password_db()` nulling the code; the lingering selector is a
  deliberate trace (cleared on next successful login). Raw
  `reset_password()` kept for BC, gated-usage rule documented in the
  rest-controller and auth skills.
- **F7: allowlist-and-throw, NOT CI escaping.** `escape_identifiers()`
  returns values containing parens/quotes unmodified, so it decorates but
  never rejects. Shared as `mgr_is_sql_identifier()` (bool helper; callers
  throw their own exceptions), used by both Ion Auth select builders and
  `MGR_Model_Dyn`.
- **F8: `userExpire = 1` is deliberate** ("semi-disabled": 0 means max
  lifetime, not off) — fixed by comment, value kept.
- **F9: neutral registration failure message.** Accepted residual: success
  still auto-activates and logs in, so completing a registration reveals
  prior non-existence by construction — a sample cannot dictate an
  email-activation flow.
- **Do-not-regress invariants** (uniform hash cost, selector/validator
  design, session regeneration, one-KDF-op failure symmetry) are recorded
  in the mgr-auth skill as permanent constraints on future cleanups.
- **2026-07-15: first-credential bootstrap via `manager/tools/claim_admin`,
  gated on the exact factory hash string.** One-shot: the gate compares the
  seeded admin row's hash to the migration's literal (`hash_equals`, not
  `password_verify`), so it closes permanently on any password change —
  chosen over documenting a default password (normalizes a known-public
  credential) and over register-then-SQL group grants (same bypass smell as
  raw inserts). Generates and prints the password once; no argv argument.
  The migration keeps its plain literal on purpose — migrations are the
  most-copied files in the repo, so the sync constants and their warning
  live in `Tools` instead, accepting hash-drift as a loud, fixable failure.
- **2026-11-18: an API key is refused at auth by its own state or its
  user's, and answers as an unknown key.** Refused: `level` 0, `activated` 0,
  user inactive or missing. Same response as an unknown key (anonymous on
  `allow`), so a refusal discloses nothing an unknown key wouldn't. The key's
  user is read through `Ion_auth_model` with its hooks, so key auth and login
  decide from the same rows; a hook-free check was rejected for making the two
  differ. A key holding `activated = 0` stays refused after an upgrade, and
  its user receives a new key at the next login; kept because older projects
  reach this version only through the upgrade notes, which say how to keep
  such keys. `activated` NULL still counts as active: it covers code deployed
  before `migrate` and key tables the package migration doesn't touch.
  Revisit once every key table is guaranteed NOT NULL.
- **2026-12-03: `add_to_group_by_name()` adds, and refuses an unknown name
  itself.** One name, not an array; `0` and an `error` log line (the name
  JSON-encoded, so request input cannot add a log line) for an unknown name,
  `add_to_group()`'s own `0` for no user. Add-only: a user `register()` created
  without groups is already in the default group and ends up in both. The match
  follows the `group.name` collation, which is case-sensitive on PostgreSQL,
  MariaDB and MySQL. `add_to_group()` and `register()` stay as they are; their
  input guards belong to a proposal.
- **2026-12-03: the scaffold's registration action ships closed.** It answers
  403 with a fixed body before reading input and writes no log line: a keyless
  endpoint that logs every hit lets anyone grow the app log. No
  environment-gated opening for `local`, since a wrong environment value would
  open a keyless account-creating endpoint silently and local would stop
  matching servers. The registration code stays below it as the example.

- **2026-12-04: group writes are guarded in `MGR_Ion_auth_model`, and
  `register()` drops the columns the model owns instead of refusing the
  call.** `register()` calls the model's `add_to_group()`, and the library
  and `add_to_group_by_name()` delegate to it, so one override covers every
  path. Both keep their return types: a refused id adds nothing to the count,
  and the caller compares. The vendor loop is untouched; the override filters
  the ids and calls the parent. `register()` keeps its return contract; the
  list is a method (`register_reserved_columns()`), and `filter_data()` is not
  overridden because it also serves `update()`. The database holds the rule
  too (`07-database-drivers`, schema key constraints), since the code check is
  check-then-insert and can race.
- **2026-12-05: Ion Auth settings are read through library methods.** Code
  outside the library asks it (`get_identity_column()`), never
  `config_read('ion_auth')`, so one grep for the method finds every consumer
  when the library changes. The rest of the sweep belongs to the work on
  user-table access outside Ion Auth.
