# Árbol del sitio que producción sirve (foto del 16-dic-2026)

No es un repo: es **el árbol de fuentes `site/` de Astro que produjo el deployment canónico
`f404b6c3-f0de-4489-a32a-54cc341abac1`** de Cloudflare Pages (proyecto `ixaya-manager`, rama
`main`, `https://manager.ixaya.org`). Se copia aquí porque `site/` no está en ninguna rama del
repo de GitHub `Ixaya/Manager` y los árboles de trabajo viven en `cache/scratch/`, que se poda.

Copiado de `profiles/frontend-dev/cache/scratch/t_65c6093b/base/site` (sin `dist/` ni
`node_modules/`; el `dist/` se reconstruye).

## Qué contiene de la tarjeta `t_8cb52b72` (contrato de plantillas v1)

- `src/content/docs/templates.md` — la página publicada **/docs/templates/** («Templates and the
  slot contract»): catálogo de slots, manifiesto, cómo se declara un slot, el gate de 14 reglas,
  cómo se hace una plantilla nueva, el lado del módulo, la tabla de catálogo y la demo.
- `public/templates/` — la demo publicada en **/templates/reference-sidebar**,
  `/templates/reference-topbar`, sus dos pantallas de login, las figuras de la página y el
  `render` del host (cuatro HTML generados por `demo/render.mjs` del paquete
  `@ixaya/manager-template-contract` 0.1.0; se copian tal cual, byte a byte).
- `src/content/pages/modules.md` — la fila `@ixaya/manager-template-contract` 0.1.0 / MIT /
  `npm install --save-dev @ixaya/manager-template-contract` y el enlace a `/docs/templates`.
  (Este fichero lleva ya también la fila de `@ixaya/manager-ui-vue` que publicó `t_65c6093b`.)
- `src/content/pages/demo.md` — la sección «Templates» de **/demo/** con los dos enlaces.

Los cuatro HTML de `public/templates/` están servidos byte a byte igual que en el `dist` con el
que se desplegaron (`sha256` comprobado contra `f404b6c3` y contra el dominio, 16-dic-2026).

## Reconstruir y desplegar

```bash
npm ci
node scripts/docs.mjs && npx astro build
npx --yes pagefind@1.6.0 --site dist
node scripts/check-build.mjs          # debe decir: check-build: ok
```

`npm run build` hace lo mismo pero muere en `pagefind` si el binario no está instalado.
Despliegue (sólo con aprobación del dueño; `wrangler pages deploy` **reemplaza** lo servido):

```bash
wrangler pages deploy dist --project-name ixaya-manager --branch main \
  --commit-dirty=true --commit-hash <sha-base> --commit-message "<asunto>"
```

Antes de construir, lee el `canonical_deployment` del proyecto y comprueba que su commit es
ancestro de tu base: construir sobre una base vieja revierte lo que otro worker publicó
(reglas completas en la skill `manager-site-astro` del perfil `frontend-dev`).

## Qué añadió la tarjeta `t_4bc61afe` (16-dic-2026, deployment `5ababce6`)

Producción pasó de `caa6aae6` a `5ababce6-d935-471a-9615-24aaa9953a0a` con una sola página nueva,
`/docs/design-tokens`, su fila en `/modules` y su sección en `/demo`. Lo que este árbol tiene encima
de la foto de `f404b6c3`:

- `src/content/docs/design-tokens.md` — la página (`group: reference`, `order: 5`), con marcadores
  `<!-- design-tokens:… -->` en lugar de valores.
- `src/design-tokens/` — copia vendorizada de `tokens.json`, `contrast.json` e `index.css` del paquete
  `@ixaya/manager-design-tokens` 0.1.0 (procedencia y sha256 en su propio `PROVENANCE.md`).
- `scripts/design-tokens-tables.mjs` — genera las diez tablas desde esos JSON y **falla** el build si los
  ficheros derivan entre sí (probado: una base de color cambiada a `#fcfbf9` deja `docs.mjs` en `exit 1`
  nombrando `--mgr-color-surface-base`). `scripts/docs.mjs` lo llama y expande los marcadores.
- `src/styles/site.css` — las tablas de tokens a `max-width: 47.99rem` se leen como fichas (`data-label`
  escrito por el generador), el patrón que ya usaba el índice de tutoriales.
- `src/content/pages/modules.md` y `demo.md` — la fila del paquete y los enlaces a la referencia.

Medido sobre el `dist` desplegado (16-dic-2026): 121 variables, 29 pares, 58 mediciones ≥ AA, 44 páginas,
39 URLs de sitemap, 11 pares de contraste del sitio intactos, `scrollWidth == innerWidth` a 375/768/1024/1440
y 0 celdas fuera de su tabla. El HTML y los assets servidos son byte a byte el `dist` (44/44 y 37/37), y
frente a `caa6aae6` ninguna página se perdió: 16 idénticas, 19 sólo con la entrada nueva de la barra lateral
de `/docs`, y el resto con el añadido de esta página.

## Qué añadió la tarjeta `t_a22fb3fa` (16-dic-2026, deployment `703c07b3`)

Producción pasa de `5ababce6` a `703c07b3` con la página **`/manager-ui-react/`** publicada, su fila en
`/modules` y sus enlaces en `/demo`. Lo que este árbol tiene ahora (y ya sirve producción):

- `src/pages/manager-ui-react.astro` + `src/content/pages/manager-ui-react.md` — la página, con las
  cifras medidas en la entrega del paquete: 27 componentes, 174 props de la API de Vue comparadas sin
  huecos, 875/875 valores de estilo computado idénticos en tres pasadas (1440 claro, 1440 oscuro,
  375 claro), 28 hojas byte a byte iguales a las de Vue (314 bloques de regla), 92 tests con axe.
- `src/content/pages/modules.md` — la fila `@ixaya/manager-ui-react` 0.1.0 / MIT / comando de
  instalación, y la línea de paridad medida.
- `src/content/pages/demo.md` — la sección «React 19» junto a la de Vue.

Verificado sobre el `dist` desplegado: 45 ficheros HTML, **43 byte a byte iguales** al `dist` y los 2
restantes (`/tutorials/04`, `/tutorials/06`) idénticos una vez descodificada la ofuscación de correos
de la zona (el decodificador decodifica el `data-cfemail` y quita su script). 40 URLs de sitemap,
`check-build: ok`, axe en `/manager-ui-react/` a 1440 y 375 sólo con la violación
`scrollable-region-focusable` que ya tenían `/start` y `/modules` antes de esta tarjeta (patrón de
tabla desplazable del artículo, no de esta página).

## Qué añadió la tarjeta `t_afeeb9a8` (16-dic-2026, deployments `39424fc1` y `ae97e016`)

Cierra la parte de sitio de `t_429b6899` (contrato de UI por módulo) publicando tres cosas que ya
venían escritas en el parche `t_429b6899-site.diff` de backend-dev:

- `src/content/docs/frontend-block.md` — **`/docs/frontend-block`**, «Module interfaces and the
  registry» (`group: reference`, `order: 6`): el bloque `frontend` de `module.json`, la respuesta
  (`schema: 1`), las tres filtraciones que corren antes de que un módulo llegue a la respuesta, el
  opt-in `modules trust` que fija URL y digest, y lo que el host debe al bundle (SRI, API acotada,
  CSP, sin `eval`).
- `src/pages/registry.astro` + `src/data/registry-cases.json` — **`/registry`**, el playground: los
  seis intercambios grabados de una instancia real (401, módulo sin autorizar, módulo montado tras el
  opt-in, sin permiso de ruta, 403, digest malformado). El HTML de los seis paneles lo escribe el
  build desde el JSON, así que los cuerpos son los del transcript de evidencia, no los inventa el
  navegador.
- `src/content/pages/demo.md` — la sección «Module interfaces» de **`/demo`**, con los dos enlaces.
- `public/site/playground.js` — sin cambios de comportamiento para `/playground`: sirve también a
  `/registry` (los botones sólo conmutan `aria-pressed` y `data-hidden`; no hay ninguna llamada de
  red desde la página).

Los cinco ficheros son **exactamente** el post-image del parche de backend-dev (comprobado con
`git apply -R --check`, que revierte limpio; el hunk de `demo.md` entra con offset −13 porque su foto
es anterior a `/manager-ui-react` y a `/docs/design-tokens`).

**Publicación.** Las páginas subieron en `39424fc1` (07:23, mensaje «… (card t_afeeb9a8)», de un
intento anterior de esta tarjeta que se cayó después de desplegar) y el canónico `ae97e016` (07:31, de
la tarjeta de `/templates/admin`) las conserva: está construido sobre este mismo árbol. Medido el
16-dic-2026 contra `https://ae97e016.ixaya-manager.pages.dev`: **49 páginas HTML y 48/48 idénticas al
`dist`** (más `/404.html` y los cuatro `/templates/*.html`, que Pages normaliza a 308 y se comparan en
su ruta limpia: 49/49), `sitemap.xml` y `pagefind-entry.json` servidos con el mismo `sha256` que el
build, y `/docs/frontend-block/`, `/registry/`, `/demo/` y `/site/playground.js` byte a byte iguales
también en `manager.ixaya.org`. Build: `check-build: 49 pages (0 redirects), 1615 internal links,
47 images, 11 contrast pairs`, `check-build: ok`.

**Nota de sitemap (cerrada por `t_6229d375`, 16-dic-2026).** El `sitemap.xml` salía con **42 URLs** y no
incluía `/registry`, porque se escribe desde `site.routes` del manifiesto y `scripts/docs.mjs` sólo
registra las rutas que él mismo enumera; `/registry` es una `.astro` suelta, como los `/templates/*`
de `public/`. El informe de `t_429b6899` decía «43 URLs»: la cifra real, medida aquí y en producción,
es 42. La tarjeta de seguimiento `t_6229d375` registró la ruta en `docs.mjs` y el build pasa a **43
URLs** (ver la sección siguiente).

**Uso medido (no opinado).** Playground: los seis botones conmutan `aria-pressed` uno a uno, queda un
solo panel visible por clic y el cuerpo de cada panel es carácter a carácter el de
`registry-cases.json` (6/6 PASS), consola con 0 errores, `lang=en`, título de 62 caracteres,
descripción de 160 y canónico a `/registry`. Desborde real a 375/768/1024/1440 con el Chromium del
contenedor (`scrollWidth == innerWidth`, 0 elementos fuera del viewport, un solo `h1`): 12/12 PASS en
`/registry/`, `/docs/frontend-block/` y `/demo/`. Los `pre` desplazables de `/docs/frontend-block`
(9 a partir de 768 px) no son enfocables, el mismo patrón que ya tienen `/docs/design-tokens` y
`/docs/modules` (control medido: 1 `pre` desplazable, 0 enfocables): es del layout de documentos, no
de esta página.

**Sin regresión.** Contra `703c07b3` (deployment anterior a la tarjeta) el canónico no pierde ninguna
ruta: 4 nuevas (`/docs/frontend-block`, `/registry` y las dos de `templates/admin`), 16 idénticas y
24 cambiadas, todas las `/docs/*` por la entrada nueva de la barra lateral más el `doc-pager` de una
posición (el `<article>` aislado sigue idéntico byte a byte en las cuatro muestreadas).

## Qué añadió la tarjeta `t_6229d375` (16-dic-2026, **sin desplegar**)

Dos arreglos de la revisión de `t_afeeb9a8`, sobre el árbol de arriba:

- `scripts/docs.mjs` — `routes.add('/registry')` justo después del bucle de `sitePages`, con el
  comentario que explica por qué una `.astro` suelta tiene que registrarse aquí (el `sitemap.xml` se
  pinta de ese `Set`). No se toca el orden ni el formato: las rutas salen ordenadas por el `sort()`
  que ya existía, así que `/registry` entra entre `/playground` y `/start`.
- `src/content/docs/frontend-block.md` — `description` de **185 → 166** caracteres (umbral `ux-gate`
  C14: 50–170): «How a module enables its own UI: the frontend block in module.json, the GET
  /modules/api/registry answer, and the four controls that keep third-party JavaScript safe.» Se
  quitaron `optional` y `versioned` (los dos siguen explicados en el cuerpo, que no cambia) y se
  conservan las dos piezas que identifican la página. `title` sigue en 34 (50 servido) y el `<h1>` es
  único.

Medido sobre el `dist` de este árbol (`npm run build`, `EXIT=0`):
`check-build: 49 pages (0 redirects), 1615 internal links, 47 images, 11 contrast pairs`,
`sitemap: 43 URLs`, `check-build: ok`. Delta del `dist` contra el build previo del mismo árbol
(160 ficheros los dos): `sitemap.xml` (+59 B, una sola línea nueva), `docs/frontend-block/index.html`
(20 616 → 20 578 B, sólo la `description` y su `og:description`), `docs/index.html` (12 180 → 12 161 B,
la misma descripción listada en el índice de `/docs`) y el índice de búsqueda de Pagefind
(`pagefind-entry.json` + 8 ficheros `en_*` renombrados). `/registry/index.html` y el resto del sitio,
byte a byte idénticos. Producción sigue en 42 URLs: **no se desplegó** (`deployed: false`).

Cambio entregado como rama `site/registry-sitemap-desc`, commit `87c278d` (2 ficheros, +7 −1), en
`repos/manager-t_6229d375-site.bundle` y `repos/manager-t_6229d375-site.diff`. El merge y el deploy
son del `cto`.



## Qué añadió la tarjeta `t_54b80922` (16-dic-2026, deployment `7790126e`)

Producción pasa de `7411027b` a `7790126e-b851-4f0f-9dfa-e87eb5e714dd` (proyecto CF Pages
`ixaya-manager`, rama `main`, cuenta Ixaya `82c907b30a9ce7004dabe739a8a49bff`). Lo que este árbol
tiene encima de la foto anterior:

- `src/content/docs/admin-template.md` — el enlace a **`/templates/admin-deactivated/`**, la demo del
  mismo commit construida con `DEMO_DEACTIVATED=invoices`: el criterio «desactivar un módulo por CLI y
  recargar» deja de ser algo que hay que creerse y pasa a ser una URL.
- `public/templates/admin-deactivated/` — ese segundo `build:demo` (base `/templates/admin-deactivated/`),
  copiado tal cual: `index.html` 927 B, `assets/index-Cjvupyx-.js` 115 577 B, `index-DdkVcfoF.css`
  69 493 B, `module-host-I58H-cYR.js` 2 814 B, `ModuleView-DXE-H8S_.js` 2 886 B y los tres bundles
  (`wiki` 6 376 B, `invoices` 7 083 B —presente en disco, ausente del registro—, `notes` 5 548 B).
- `scripts/docs.mjs` — **reparación de una regresión de esta misma tarjeta**: el intento de las 13:40
  desplegó un árbol sin `routes.add('/registry')` y el `sitemap.xml` pasó de 43 a 42 URLs. El commit
  `87c278d` de `t_6229d375` ya lo tenía; aquí se vuelve a aplicar sobre este árbol (mismo texto y mismo
  comentario) y el sitemap vuelve a 43 con `/registry` dentro.

Verificado sobre `7790126e` y sobre `manager.ixaya.org` (16-dic-2026, 168 ficheros en `dist/`): `/`,
`/demo/`, `/modules/`, `/docs/`, `/docs/admin-template/`, `/docs/frontend-block/`, `/docs/templates/`,
`/registry/`, `/templates/admin/`, `/templates/admin-deactivated/` y `/sitemap.xml` se sirven **byte a
byte iguales** al `dist` de este árbol (`sha256`); `check-build: 50 pages (0 redirects), 1616 internal
links, 47 images, 11 contrast pairs` y `check-build: ok`; `sitemap: 43 URLs`.

**Nada se perdió de `7411027b`**, medido comparando los dos deployments ruta por ruta: de las 50
páginas HTML, **48 idénticas**, `/docs/admin-template/` cambiada (el párrafo nuevo y su `doc-pager`) y
`/templates/admin-deactivated/` nueva; el `sitemap.xml` gana exactamente una entrada, `/registry`, que
es la que `7411027b` había perdido.

## Qué añadió la tarjeta `t_8ddcda59` (17-dic-2026, deployment `42b486ca`)

Producción pasa de `e530b493` a `42b486ca-c26f-4c0c-b71f-2c0f4bb59b77` (canónico, rama `main`,
proyecto `ixaya-manager`). Sobre este árbol, que estaba en la foto de `7790126e`:

- `src/content/docs/modules/monorepo.md` — **página nueva**, `/docs/modules/monorepo` («Adding a
  module», grupo `reference`, `order: 2.5` para quedar justo detrás del catálogo sin renumerar el
  resto): alta del directorio, la compuerta, los cuatro jobs de `ci`, el release por tag y qué
  produce el split, con los comandos literales. Sin tablas: a 375 px `.prose table` deja las celdas
  fuera del viewport (medido: 16 de 32 con `right > innerWidth` y scroll interno en las 3 tablas), y
  por eso el contenido va en listas.
- `src/content/docs/modules.md` — sección nueva «Where the first-party modules are written» al
  principio (monorepo, `packages/<name>/`, el repo del módulo como espejo generado), enlace a
  `packages/demo`, y `demo` de `0.1.4` a **`0.1.5`** en «Published modules».
- `src/content/pages/modules.md` — la fila del catálogo de `/modules` también pasa a **`0.1.5`**
  (estaba en `0.1.4`; Packagist sirve `0.1.5`, dist `06c85656c28d`), y lo mismo la fila de
  `src/content/pages/home.md` en la portada: las tres páginas dicen la misma versión.
- **Porte del delta que este árbol no tenía** (deployment `e530b493`, 16-dic 14:00): la
  `description` de `admin-template.md` (166 caracteres) y los assets reconstruidos de las dos demos
  (`index.html` + `index-*.js`, `index-*.css`, `ModuleView-*.js` de `templates/admin` y
  `templates/admin-deactivated`, copiados byte a byte de producción; los `modules/*/bundle.js` eran
  idénticos y no se tocaron). Sin este porte, desplegar desde aquí habría revertido ese deployment.

**Fuera de este árbol:** la §2.1 de `framework/docs/modules/contract-v1.md` (dos frases y dos celdas
de la tabla que dicen que el módulo de primera parte se escribe en el monorepo y que su repositorio
es un espejo generado). Ese fichero es de `Ixaya/Manager`: el cambio se aplicó en la raíz de
composición del build (`root/framework/docs/modules/contract-v1.md`) y **tiene que commitearse en
`Ixaya/Manager`** o el próximo build desde un tronco actualizado lo pierde.

**Verificado** (17-dic-2026, `dist/` de 170 ficheros): `check-build: 51 pages (0 redirects), 1689
internal links, 48 images, 11 contrast pairs`, `sitemap: 44 URLs`, `check-build: ok`; las 51 páginas
HTML servidas byte a byte iguales que el `dist` (51/51, `404.html` a 404 con ruta inventada); en
`manager.ixaya.org` `/docs/modules/` 20 387 B, `/docs/modules/monorepo/` 15 742 B, `/modules/`
18 009 B y `/modules/contract/` 27 314 B, los cuatro con el mismo sha256 que el `dist`; sitemap 43 →
44 URLs con exactamente `+ /docs/modules/monorepo` y ninguna perdida. `ux_gate_manager.mjs` con las
tres rutas nuevas (10 rutas): 7 PASS · 3 FAIL · 7 SKIP, huella `(id, pass, skipped)`
`2f87cda8eb8cf61f` idéntica a la de `e530b493` — los tres FAIL son los preexistentes (C07 enlaces de
`/`, C12 imagen de `/demo/`, C14 `<title>` de portada). La página nueva a 375/768/1024/1440:
`scrollWidth == innerWidth`, 0 elementos fuera, 1 `h1`, `lang=en`, title 41 y description 157
caracteres.


## Qué cambió la tarjeta `t_8d287399` (17-dic-2026, deployment `4e5c7534`)

Producción pasa de `42b486ca-c26f-4c0c-b71f-2c0f4bb59b77` a
`4e5c7534-b8da-4bce-992c-30bd58ff455d` (canónico, rama `main`, proyecto `ixaya-manager`, base
`cddd5758`). El registro (Packagist) devolvía **cuatro** paquetes del tipo `ixaya-manager-module`
desde las 01:26 de ese día —`demo` 0.1.5, `wiki` 0.4.0, `rbac` 0.2.1, `passkeys` 0.1.3— y el sitio
servía dos frases que decían dos.

- `src/content/docs/modules.md` — «Published modules» pasa a cuatro filas (rbac 0.2.1 y passkeys
  0.1.3 con su repositorio y la `description` de `packages/<name>/module.json`), los cuatro
  `composer require`, y la prosa ya no fija el recuento: «returns every published module — the table
  above is the answer today». Se **borra** la sección «Built, not published yet» (su única fila era
  `rbac`, y sus dos afirmaciones —sin repositorio público y sin publicar— eran falsas: repo 200 y
  0.2.1 en Packagist desde `67e254237bb1`). La viñeta de «What does not exist» que decía «these two
  packages» pasa a «every package published under that type».
- `src/content/pages/modules.md` — el catálogo de `/modules` pasa de tres a cinco filas (manager,
  demo, wiki, rbac, passkeys); «Three modules are installable today» → «Every published module is
  installable today» y «exactly those two» → «every published module of that type».
- `src/content/docs/modules/monorepo.md` — `tools/self-test.php` ya no lleva número en prosa: en
  `52ee769` eran 22 casos y en `1d50ce5` son 23 (3 que deben pasar + 20 manifiestos rotos, contados
  con `grep -c '^\$cases\[\] = '`), así que el texto describe las dos direcciones sin cifra.
- `src/content/pages/home.md` — la portada decía «Two modules are published… and both install with
  one command»; pasa a «Every module below is published as its own package» con las filas de rbac y
  passkeys. Sin este cambio el despliegue se contradecía a sí mismo (la regla de las tres páginas:
  `/docs/modules`, `/modules`, portada).

**Verificado** (17-dic-2026, `dist/` de 170 ficheros): `check-build: 51 pages (0 redirects), 1689
internal links, 48 images, 11 contrast pairs`, `sitemap: 44 URLs`, `check-build: ok`; las 51 páginas
HTML servidas byte a byte iguales que el `dist` contra `https://4e5c7534.ixaya-manager.pages.dev`
(51/51) y 49/51 contra el dominio —las dos diferencias son `/tutorials/04-first-endpoint/` y
`/tutorials/06-users-and-groups/`, reescritas por la Email Address Obfuscation de la zona: 4 y 7
bloques `data-cfemail` para 4 y 7 correos—. Delta frente a `42b486ca`, ruta por ruta: **47
idénticas, 4 cambiadas** (`/`, `/modules/`, `/docs/modules/`, `/docs/modules/monorepo/`), 0 nuevas,
0 perdidas; `sitemap.xml` idéntico (44 URLs). `ux_gate_manager.mjs` (10 rutas) contra producción:
7 PASS · 3 FAIL · 7 SKIP, huella `(id, pass, skipped)` `2f87cda8eb8cf61f` idéntica a la de
`42b486ca`, con los tres FAIL preexistentes (C07 `/`, C12 `/demo/`, C14 portada). A 375 px las tres
páginas tocadas siguen con `scrollWidth == innerWidth` (375/375) y las mismas tablas con scroll
interno que ya había (`.prose table`, patrón del sitio, no de esta tarjeta); las celdas fuera del
viewport crecen sólo por las filas nuevas (3 → 5 en la portada, 56 → 64 celdas en `/modules`,
47 → 49 en `/docs/modules` al quitar la tabla de «Built, not published yet»).

**Observación, no tocada:** `src/content/docs/modules.md` lleva un comentario HTML `<!-- verify … -->`
que dice «Packagist returns no package of the type yet» y «the framework's loader does not resolve a
vendor directory today». Es el registro de la decisión del dueño del 14-dic y viaja en el HTML
servido; se deja como está y se reporta para que decida el `cto`.
