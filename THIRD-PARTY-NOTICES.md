# Third-party notices

Ixaya Manager is distributed under the MIT License — see [`LICENSE`](LICENSE).

This file lists the third-party code that ships inside the package with its
license and origin. Everything under `system/third_party/` is a committed copy,
not a Composer dependency: it is kept close to upstream so future merges stay
clean, and each deliberate Ixaya deviation is recorded in
`framework/docs/development/` (that directory is `export-ignore`d and does not
reach consumers).

Composer dependencies (`vendor/`) are not redistributed by this package; each
one ships its own license. That is also how the CodeIgniter 3 base arrives —
as `nielbuys/framework` (MIT).

## MX — Modular Extensions / HMVC 5.5

- Copyright (c) 2011, 2015 Wiredesignz.
- License: MIT (per-file header).
- Upstream: Wiredesignz, Modular Extensions HMVC. No active upstream release
  cadence; the upstream copy dates from 2015.
- In this package: `system/third_party/MX/` (9 files).
- Modified by Ixaya; every deliberate behavioral edit is recorded in
  `framework/docs/development/mx-upstream.md`.

## Ion Auth — CI3 backport of the CI4 fork

- Authors: Ben Edmunds, Phil Sturgeon, Benoit VRIGNAUD; CI4-to-CI3 backport and
  local modifications by Humberto (Ixaya).
- License: MIT (per-file header).
- Upstream: <https://github.com/benedmunds/CodeIgniter-Ion-Auth> (4.0.3 lineage).
- In this package: `system/third_party/BE/Ion_auth.php`,
  `system/third_party/BE/Ion_auth_model.php`, plus the derived configuration
  `system/package/config/ion_auth.php` and the language files
  `system/package/language/{english,japanese,spanish}/{auth_lang,ion_auth_lang}.php`.
- Modified by Ixaya; the re-merge rules and the purposeful deviations are
  recorded in `framework/docs/development/auth-upstream.md`.

## codeigniter-restserver

- Authors: Phil Sturgeon, Chris Kacerguis.
- License: MIT.
- Upstream: <https://github.com/chriskacerguis/codeigniter-restserver> (3.0.0
  lineage).
- In this package: `system/third_party/REST_Controller.php` — upstream-tracked,
  local edits recorded in `framework/docs/development/restserver-upstream.md` —
  and `system/third_party/RestServer/Rest_key_model.php`, where the upstream
  Keys *controller* was converted into a model by Ixaya.

## Format class — from codeigniter-restserver

- Authors: Phil Sturgeon, Chris Kacerguis, @softwarespot.
- License: **DBAD** (<http://www.dbad-license.org/>). This single file is not
  MIT; the rest of the RestServer code above is.
- In this package: `system/third_party/RestServer/Format.php` — verbatim move
  with one `@phpstan-consistent-constructor` annotation added.

## Tettei Seeder

- Copyright (c) 2015 Kenji Suzuki.
- License: BSD 3-Clause.
- Upstream: <https://github.com/kenjis/codeigniter-tettei-apps>.
- In this package: `system/third_party/Tettei/Seeder.php`.
