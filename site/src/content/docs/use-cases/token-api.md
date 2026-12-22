---
title: "Use case: an API with token authorization and no session"
description: "A JSON service for mobile and machine clients: login without a session, a key handed back once, group gates on the actions that matter, and no cookie anywhere."
lang: en
nav_label: "Token API"
order: 2
group: use-cases
minutes: 7
---

# Use case: an API with token authorization and no session

A JSON service consumed by an installed mobile app and by a partner's backend. There is no browser, so there is no
session: every call carries a key, and the first one is obtained by logging in.

## What you touch, in order

1. **The first credential.** Claim the seeded admin once, so you have a user to log in as before the login endpoint
   exists. [Authentication](/docs/guides/auth).
2. **The key column and its table.** The key table ships with the package; a project that adds its own fields adds
   them by migration, and a key table needs the activated column new keys are written with.
   [Schema changes and migrations](/docs/guides/migrations).
3. **Sessionless login.** `disable_session()` before `login()`, so the call returns the user object instead of
   `true` and establishes no cookie. [Authentication](/docs/guides/auth).
4. **Key issuance.** `Rest_key_model` after a successful login: `get_user_key()`, and `add_key()` when no usable key
   is left. Never an insert into the table. [Authentication](/docs/guides/auth).
5. **The endpoints.** `controllers/api/` controllers, key-gated by default, `auth_override = 'none'` **before**
   `parent::__construct()` on the login and registration actions only, and `group_methods` on everything that
   changes data. [REST endpoints](/docs/guides/rest-endpoints).
6. **The models.** Typed models, with the failure signal intact: `null` from a list read is a broken query, and an
   endpoint that answers `status: 1` on it is lying to the client.
   [Models and database access](/docs/guides/models).
7. **The contract.** Binary `status`, HTTP code that agrees with it, pagination with `total`/`filtered`, writes that
   survive a client retry. [API practices](/docs/guides/api-practices).
8. **The proof.** One request with the key and one without, against a running instance, before the app is shipped.
   [Live probes](/docs/guides/probes).

## What you do not need

- **A session library, and a cookie.** The whole case is sessionless; loading the session on an API controller only
  creates state the client cannot see.
- **A web controller or a theme.** Nothing renders HTML. A JSON response belongs in a REST controller even when it
  is three lines long.
- **A public endpoint per client.** One endpoint with `auth_override = 'allow'` serves anonymous and identified
  callers, instead of shipping a public one and an authenticated twin.
- **A password reset reachable by identity.** Recovery goes through a single-use code, redeemed by the library, never
  through a path that accepts an email alone. [Authentication](/docs/guides/auth).
- **A hand-rolled `try/catch`.** Uncaught exceptions already come back as JSON with the disclosure gate applied;
  what needs a check is the nullable return, not the exception.

## Next

Open [Authentication](/docs/guides/auth), then [REST endpoints](/docs/guides/rest-endpoints): the key is issued in
the first and checked in the second.
