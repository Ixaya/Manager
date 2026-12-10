---
title: "License and notices"
description: "MIT for Manager, plus the notices for the bundled third-party components, each with its holder and its license."
lang: en
nav_label: "License"
order: 7
---

# License and notices

## Manager

Manager is released under the **MIT license**. The full text is in the `LICENSE` file at the root of the
repository, and it reads:

```
MIT License

Copyright (c) 2018-2026 Gustavo Moya and Humberto Olavarrieta

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
```

## The framework base

The package requires `nielbuys/framework` `^3.1.25` — a maintained fork of CodeIgniter 3 — so a project
installs that base alongside Manager. It is MIT licensed, and the license text in that fork reads
`Copyright (c) 2019 - 2022, CodeIgniter Foundation`
([license.txt in the fork](https://github.com/NielBuys/CodeIgniter/blob/3.1-stable/license.txt)).

## Bundled third-party components

Manager distributes the following components inside `system/third_party/`. Each file keeps its original
header, unmodified: where the upstream shipped the full license text it is still there, and where it
shipped a `@license` tag that tag is still there, backed by the package `LICENSE`.

| Component | Files | Holder | License | Upstream |
|---|---|---|---|---|
| Modular Extensions – HMVC (MX) 5.5 | `MX/Base.php`, `Ci.php`, `Config.php`, `Controller.php`, `Lang.php`, `Loader.php`, `Modules.php`, `Router.php` | © 2015 Wiredesignz (`Lang.php` carries © 2011) | MIT, full text in each file | The original project's repository no longer resolves, so there is no live upstream to link |
| Ion Auth | `BE/Ion_auth.php`, `BE/Ion_auth_model.php` | Ben Edmunds, Phil Sturgeon, Benoit VRIGNAUD; backported to this stack by Ixaya | MIT | [benedmunds/CodeIgniter-Ion-Auth](https://github.com/benedmunds/CodeIgniter-Ion-Auth) |
| REST server | `REST_Controller.php`, `RestServer/Rest_key_model.php` | Phil Sturgeon, Chris Kacerguis | MIT | [chriskacerguis/codeigniter-restserver](https://github.com/chriskacerguis/codeigniter-restserver) |
| REST server, response formatting | `RestServer/Format.php` | Phil Sturgeon, Chris Kacerguis, @softwarespot | DBAD, the tag its upstream 3.0.0 carried | [chriskacerguis/codeigniter-restserver](https://github.com/chriskacerguis/codeigniter-restserver) |
| Tettei Seeder | `Tettei/Seeder.php` | © 2015 Kenji Suzuki | BSD 3-Clause | [kenjis/codeigniter-tettei-apps](https://github.com/kenjis/codeigniter-tettei-apps) |

Fifteen files live under `system/third_party/`. Fourteen carry a declared author and license. The
exception is `MX/Migration.php`, which carries no third-party header because it is not third-party code:
it is the framework's own `CI_Migration` extension for multi-connection, per-module migrations, kept in
that directory for the load path, not for attribution.

<!-- gate(t_bf9c24a7): this page can only be published once LICENSE is committed to the repository. As of
2026-12-09 the file exists in the working tree but is untracked (`git status` shows `?? LICENSE`), and
https://github.com/Ixaya/Manager/blob/master/LICENSE still answers 404. Notices measured at 8871cd1
(2.4.3 + 17 commits); `git diff --stat 2.4.3..HEAD -- system/third_party` is empty, so they hold for the
2.4.3 tag as well. -->
