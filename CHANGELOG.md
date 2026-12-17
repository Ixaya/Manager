# Changelog

Cambios que afectan a quien consume el paquete `ixaya/manager`. El formato es
Keep a Changelog 1.1.0 y el versionado sigue SemVer 2.0.0; las etiquetas se
publican como `MAJOR.MINOR.PATCH`, sin prefijo `v`.

Cada entrada describe lo que cambia en el código, la configuración o la
actualización de un proyecto. El detalle de un cambio de esquema o de uno que
exige acción en el proyecto está, cuando esa nota existe, en
`system/docs/upgrading/<versión>.md`, dentro del paquete: no todas las versiones
publicadas traen una.

## [2.6.0] - 2026-12-17

Costura de autorización: una decisión de permiso se resuelve en un solo punto
del framework, y un módulo puede responderla sin que el core conozca su nombre.

### Added

- `MGR_Auth` (`system/libraries/MGR_Auth.php`) con `can($user_id, $slug,
  $context)` y `level($user_id)`, y el interfaz `MGR_Auth_provider`
  (`decide(): ?bool`) que implementa cada proveedor. El alias `Auth`
  (`system/package/libraries/Auth.php`) permite `$this->load->library('auth')`.
- `application/config/auth.php` en el scaffold, con `auth_providers` vacío, y el
  hook `auth` en `application/config/hooks.php` que los registra en
  `post_controller_constructor`.
- Clave opcional `permission` en `$group_methods` del controlador REST: una ruta
  que la declara consulta la costura; una que no la declara no cambia.

### Notes

- Sin proveedores registrados, `can()` cae al mismo `group`/`level` que la ruta
  ya comprobaba, y `level()` devuelve el entero de
  `Rest_user_group::get_highest_level()` sin reinterpretarlo: una ruta de API que
  hoy decide por nivel sigue decidiendo igual.
- No hay cambio de esquema ni configuración obligatoria, así que no trae nota en
  `system/docs/upgrading/`. Un proyecto existente no necesita copiar
  `application/config/auth.php`: sin ese fichero no hay proveedores y todo sigue
  como en 2.5.2.

## [2.5.2] - 2026-12-10

Contrato de módulos: `extras/` pasa a ser el catálogo de módulos y herramientas
que un proyecto fusiona en su propia `application/`.

### Added

- El módulo de códigos postales de `extras/` se publica con la disposición
  `modules/admin/` que el framework resuelve para un módulo propio: trae el
  modelo `models/Sepomex.php`, la migración
  `migrations/default/20200131201518_Sepomex.php` y el cargador SQL de
  `database/sql/`. No incluye `controllers/`, así que se fusiona sin renombrar
  rutas.

### Changed

- El contrato de módulos documentado para un controlador de página con sesión
  se reduce a dos bases: `Admin_Controller` y `Private_Controller` sobre
  `MY_Controller`, con la sesión activada, la carga de `ion_auth` y la
  comprobación de grupo. Están en la skill `mgr-web-controllers` como formas
  mínimas; un módulo nuevo ya no depende de copiar ninguna aplicación completa.
- El modelo del módulo de códigos postales devuelve `?array` y ordena en
  `get_all()`, así que una consulta fallida se distingue de un resultado vacío.
  La consulta por código postal, `get_neighborhoods_by_cp()`, devuelve todas las
  filas de ese código, ordenadas por estado, municipio y asentamiento; el único
  método que se queda con la primera fila es
  `get_cp_by_municipio_and_asentamiento()`, que resuelve el código postal a
  partir de municipio y asentamiento.
- PHPStan analiza también `extras/`: una herramienta fusionada se mide con los
  mismos gates que `system/` y `sample/`.

### Removed

- Las aplicaciones de ejemplo de la línea 1.x `extras/backend`,
  `extras/backend_nuxt` y `extras/site_cms`. Nunca se distribuyeron por Composer
  y no reflejan el framework actual.

Nada de `extras/` llega al paquete y ningún fichero de `sample/` cambia, así que
esta versión no deja nada que reconciliar tras `composer update`. La comparación
de un rango de versiones que cruza 2.5.2 lista 1.674 ficheros cambiados —1.668 de
ellos eliminados, todos bajo `extras/`, y 248.071 líneas menos—; conviene partir
el rango en 2.5.1 y 2.5.2 para leer los cambios reales.

## [2.5.1] - 2026-12-10

Versión de documentación: no cambia ninguna clase ni ningún esquema, y
`composer update` no altera el funcionamiento del proyecto.

### Changed

- El ejemplo de estructura de módulo del README nombra el modelo y la migración
  con el nombre del módulo (`Blog_post`, `20260707120000_Blog_post`), que es el
  que se escribe al cargarlos (`$this->load->model('blog/blog_post')`), en lugar
  de un `Post` que se confunde con el modelo de otro módulo.
- La guía de Docker del scaffold explica que la imagen incluye `application/`, de
  modo que un módulo añadido después de construir no aparece hasta reconstruir, y
  que dos proyectos en el mismo host deben fijar su propio `IMAGE_REPO` y
  `IMAGE_REPO_NGINX` o el primer `build` reetiqueta las imágenes del otro.
- La guía del contenedor precisa que la contraseña de `claim_admin` se imprime
  una sola vez y no se puede recuperar después, así que se guarda tal como sale,
  sin recortes ni redacciones en la salida.
- La guía de modelos documenta que en una tabla con `soft_delete` un hijo con
  borrado lógico sigue contando para la clave foránea: bloquea el borrado de su
  padre y hace fallar un `count_all()` previo al borrado, así que hay que
  contarlo con un `query()` con enlace de parámetros.
- La guía del controlador REST registra la respuesta de clave ausente o inválida
  (`['status' => false, 'error' => 'Invalid API key …']` con HTTP 403) junto a
  las demás respuestas del framework.

## [2.5.0] - 2026-12-10

### Added

- `LICENSE` con el texto de la licencia MIT en la raíz y `THIRD-PARTY-NOTICES.md`
  con el código de terceros que viaja dentro del paquete: MX, Ion Auth,
  codeigniter-restserver, la clase Format y Tettei Seeder, cada uno con su origen
  y su licencia.
- Migración `Manager_api_log_v2`: columna `key_id` en `api_log`, anulable y del
  tipo de `user_key.id`, sin índice.
- Migraciones `Manager_ion_auth_v5` y `Manager_ion_auth_v6`: clave única en
  `user_group (user_id, group_id)`, índice sobre `group_id` y claves foráneas
  RESTRICT de `user_id` a `user.id` y de `group_id` a `group.id`.
- Migración `Manager_attachment_v3`: clave única en
  `(model_hash, model_name, file_name)` y retirada del índice
  `(model_hash, model_name)` que la clave reemplaza por su prefijo.
- `MGR_Migration_builder::reset_sequence()` posiciona la secuencia de una columna
  de PostgreSQL por encima de `MAX(columna)`, para que la siguiente inserción por
  defecto continúe después de las filas importadas con id explícito; en el resto
  de motores no hace nada.
- `MGR_Migration_builder::assert_no_orphans()` comprueba, antes de crear una
  clave foránea sobre una tabla con datos, que ninguna fila nombre una referencia
  inexistente, e informa de los ids que la incumplen. `assert_no_duplicates()`
  acepta ahora una lista de columnas.
- Contrato de módulos: la lista de migraciones omitidas se declara en un
  `Migration_module_lib` propio en `application/libraries/`, con la propiedad
  `$_skipped_migrations`, y registra una migración como aplicada sin ejecutarla,
  para una base de datos compartida con otras plataformas. Una sobrescritura de
  `_discover_targets()` tiene que devolver `skipped` para cada destino, mediante
  `_skipped_files()`; sin ello, `tools plan`, `migrate` y `version_list` lanzan
  `RuntimeException`. `tools plan` cuenta `pending` como los ficheros que se van a
  ejecutar y añade `skipped:N` cuando hay alguno, y `version_list` marca los
  omitidos con `(skipped)`.
- `upload_lib` incorpora `display_file()`, `delete_file()`, `promote_file()` y
  `check_desired_file_name()`; `amazon_aws_lib` incorpora `delete_file()` y
  `copy_file()`; el helper `mgr_version_suffix()` construye el sufijo `?v=` de un
  enlace.
- `display_file()` sirve cualquier fichero guardado, local o `s3/…`, como adjunto
  tipado por su contenido detectado, y admite disposición en línea para imágenes
  raster y `application/pdf`; se proxya desde el controlador como
  `$this->display_file()`.
- `Ion_auth::add_to_group_by_name()` añade un usuario al grupo de ese nombre con
  el usuario de la sesión como respaldo, de modo que un grupo se nombra por su
  nombre y no por un id que cambia entre entornos.
  `Ion_auth::get_identity_column()` devuelve la columna con la que Ion Auth inicia
  sesión, la misma que usan sus consultas.
- `MGR_Model::affected_rows()` y `MGR_Model::build_column()`, y `MgrFunctionType`
  incorpora `Count`, `Sum`, `Min` y `Max`.
- Protección de parámetros por método y por controlador: `log_protect` en
  `methods['*']` o en `methods['<segmento>_<verbo>']` declara un secreto de ese
  endpoint, y `_log_protected_floor()` en `APP_Rest_Controller` amplía la lista de
  nombres que nunca se registran.

### Changed

- PHP 8.3 es el mínimo: `composer.json` declara `^8.3` y `MGR_Rest_Controller` se
  niega a arrancar por debajo, así que `composer update` ya no instala el paquete
  en PHP 8.2. 2.4.4 es la última versión que se instala en 8.2.
- `api_log` nombra la clave de la petición por `key_id` y escribe `api_key` vacío:
  una consulta que unía `api_log.api_key` con `user_key.key` pasa a unir
  `api_log.key_id` con `user_key.id`. Hay que ejecutar `migrate` antes de servir
  tráfico, porque toda fila registrada nombra `key_id`.
- `api_log` redacta por nombre, sin distinguir mayúsculas, a cualquier
  profundidad de un cuerpo anidado, y escribe `***` como valor, también cuando el
  valor llega vacío. El suelo de nombres protegidos incluye la cabecera
  configurada como `rest_key_name`, `authorization` y `cookie`, y
  `REST_LOGS_PARAMS_PROTECTED` sustituye el valor por defecto `['password']` en
  vez de sumarse a él.
- `attachment_lib->upload_file()` y `->put_file()` devuelven `null` con un
  `?string &$error` final en lugar de lanzar: se puede quitar el
  `catch (RuntimeException)` que las rodeaba y comprobar el retorno. Un
  `field_name`, `data`, `module` o `hash` ausente sigue lanzando
  `InvalidArgumentException`.
- `attachment_lib` guarda una fila por nombre deseado y por `(model_name,
  model_hash)`, impuesta por la clave única: un segundo envío con el mismo nombre
  actualiza la fila y reemplaza su fichero, y un fallo deja intacto el anterior.
  El nombre deseado se guarda en minúsculas y sin `?v=`, y su límite pasa a los
  100 caracteres de la columna.
- Los nombres de fichero devueltos por `upload_file()`, `put_file()` y
  `upload_image()`, en local y en `s3/…`, ya no llevan `?v=`: un `*_name` es el
  nombre guardado y un `*_url` es el enlace, que conserva la caché rota. Un
  `original_url` se devuelve también en local.
- Las URIs de almacenamiento devueltas (`file_url`, `fullsize_url`, `thumb_url`,
  `original_url` y el `full_path` de `attachment_lib`) ya no llevan barra
  inicial: `media/…` y `s3/…` en lugar de `/media/…` y `/s3/…`. Un `href`
  root-relative se construye con `base_url()` o `image_url()`.
- `display_image()`, `display_image_local()` y `display_image_s3()` sirven solo
  imágenes raster; un PDF, un zip, un documento o un valor vacío responden 404 sin
  cuerpo, donde antes enviaban un PNG de un píxel o una descarga. Un PDF en un
  `<iframe>` se sirve con `display_file()` y `inline: true`.
- Los métodos de lectura tratan como inexistente una URI con un segmento `..` o
  con punto inicial, un nombre de la familia PHP y una ruta local que no sea un
  fichero regular; un valor guardado en S3 bajo `.cache/…` deja de leerse.
- Los ayudantes internos de `attachment_lib` quedan en `protected` —nueve en
  total— y cinco de ellos en `final`: `store_attachment()`,
  `assert_extra_data_allowed()`, `save_row()`, `discard_stored_file()` y
  `discard_inserted_row()` no se pueden sobrescribir.
- Los adjuntos privados se guardan en `private/media/files` por defecto, fuera de
  la raíz web y servidos solo por PHP; antes apuntaban a `s3/media/files`. Para
  mantenerlos en S3 se fija `$private_path` en una subclase propia de
  `Attachment_lib`.
- Los mensajes de los gates de nivel y de grupo de `MGR_Rest_Controller` salen de
  `rest_controller_lang.php` (claves `text_rest_user_unauthorized`,
  `text_rest_user_level_unauthorized` y `text_rest_user_group_unauthorized`); el
  inglés no cambia y una lengua añadida a `MGR_LANGUAGES` necesita esas claves.
- `register()` descarta las columnas que gobierna el modelo (`id`, selectores de
  activación y de contraseña olvidada, `remember_*`, `last_login`, `last_api_*`)
  de `$additionalData` y registra sus nombres; un id conocido se inserta con un
  modelo y, en PostgreSQL, se sigue con `reset_sequence()`.
- `add_to_group()` solo añade grupos existentes y una vez: un id inválido o
  desconocido se rechaza y un grupo que el usuario ya tiene se omite, sin contar
  ninguno de los dos en el total devuelto.
- `mgr_validate_id()` devuelve `null` para un booleano o un float; un endpoint que
  responde 400 ante `null` lo hace ahora también para `true` y para `1.0`.
- Endpoints del ejemplo: `role` es obligatorio y debe nombrar grupos existentes;
  el cambio de contraseña pasa a `POST /auth/api/profile/password` con la
  contraseña actual, y `profile/edit` ya no la cambia; la edición de perfil y la
  actualización de usuario toman el formulario completo; `details` responde
  `api_keys` con recuentos en lugar de la clave; `delete` valida el id antes de
  borrar y retira la imagen de perfil; `register_post()` responde 403 mientras el
  proyecto no lo habilite; y tanto el ejemplo de registro como `create_post()`
  leen la identidad por la columna configurada.
- Scaffold: la imagen base pasa a PHP 8.5.13 y el cambio es opcional para un
  proyecto existente, `nginx` comprime `text/csv` y `application/xml`, el
  healthcheck de php se ejecuta desde la imagen con un entorno vacío, y el
  `entrypoint.sh` deja de silenciar el stderr de php-fpm bajo `WAIT_FOR_DB=true`.
- Scaffold: `docker/Dockerfile` copia `application/` y `public/` con
  `--chmod=u=rwX,go=rX`, de modo que los modos del contexto de construcción ya no
  deciden qué puede leer el usuario en tiempo de ejecución.

### Deprecated

- `display_empty_image()` deja de llamarse; una sobrescritura de ese método no
  tiene efecto y el fallo de una imagen se sirve con el 404 descrito arriba.

### Removed

- Los tres ficheros de idioma que nada cargaba: `flexi_auth_lang.php` en inglés,
  y `manager_admin_lang.php` en inglés y en español. Un proyecto que cargaba
  alguno copia el fichero de la versión anterior a su propio
  `application/language/<idioma>/`.

### Fixed

- El framework deja de llamar a `finfo_close()` y a `curl_close()`, deprecados en
  PHP 8.5, y de comprobar el resultado de `imageflip()`, que no devuelve nada.
- La migración base de Ion Auth pierde el campo `name` duplicado, cuya definición
  posterior ya ganaba: el esquema resultante no cambia.

Las entradas marcadas con el scaffold y con los endpoints del ejemplo describen
`sample/`, el andamiaje que un proyecto copia una vez: llegan a un proyecto
nuevo y no a uno existente por `composer update`, así que no dejan nada que
reconciliar en su instalación. La nota de actualización de esta versión tampoco
viaja todavía en el paquete: se publica en 2.5.1, como
`system/docs/upgrading/2.5.0.md`.

## [2.4.4] - 2026-12-10

Versión de la línea 2.4.x, publicada después de 2.5.0 para que un proyecto que
todavía no ha subido a 2.5 reciba los avisos legales sin cambiar de minor.

### Added

- `LICENSE` con el texto de la licencia MIT en la raíz del paquete.
- `NOTICE` con los avisos que la licencia exige que viajen con la copia: las
  copias de los ficheros de configuración de CodeIgniter 3 que este paquete
  reproduce, con su origen en `nielbuys/framework` 3.1.25; las copias
  versionadas en `system/third_party/` con su licencia y su procedencia; las
  dependencias de Composer, que no se redistribuyen; y el texto completo de la
  licencia MIT, citado íntegro.

No hay cambios de código: actualizar a 2.4.4 solo añade esos dos ficheros y no
requiere ninguna acción en el proyecto.

## [2.4.3] - 2026-11-19

### Added

- `MGR_Image_process_lib`, el procesamiento de imágenes GD sin estado que vivía
  dentro de `MGR_Upload_lib`, con `create_thumbnail()`: encaja la imagen en la
  caja `[ancho, alto]` y conserva la transparencia de WebP y PNG. Se puede usar
  sin subir un fichero.
- Destino de conversión `$convert_to` (`jpg` por defecto, `webp`) en
  `upload_image()` y en el proxy del controlador, con `webp` entre los tipos de
  imagen por defecto; una subclase de `Upload_lib` puede fijarlo para todo el
  proyecto.
- `mgr_is_s3_path()`, `mgr_is_allowed_file_path()` y `mgr_is_allowed_file_name()`
  como una sola comprobación por decisión, y `mgr_clean_file_s3_path()`, que
  recorta la cadena de consulta, las barras iniciales y un `s3/` inicial.
- `MGR_Config::with_protocol()`, que da a `image_url()`, `secure_url()`,
  `base_url()` y `site_url()` una sola regla para un protocolo `'https'` o
  `'https:'`: una URL con host recibe `https://host/…` y una root-relative se
  queda como está.
- `Ion_auth_model::update_last_api()`, que sella `last_api_date` en la conexión y
  la tabla de autenticación y dispara el evento `update_last_api` como
  `update_last_login()` dispara el suyo.
- `Rest_key_model` genera claves con `activated = 1`, `suspend_key()` pone `level`
  y `activated` a 0, `regenerate_key()` conserva `user_id` y `device_uuid`, y
  `get_user_key()` devuelve la clave utilizable más reciente o emite una nueva.
  La migración `Manager_user_key_v3` lleva los `activated` nulos a 1 y deja la
  columna `NOT NULL DEFAULT 1`.
- `bin/db-backup.sh` incluye la copia de MariaDB, y el perfil `mariadb` admite
  `MARIADB_DATA` para dejar el directorio de datos en una ruta del host que
  sobrevive a `down -v`.

### Changed

- `pdo/mysql` y `pdo/pgsql` ejecutan una sola sentencia por `query()`:
  `MULTI_STATEMENTS` queda desactivado en MySQL y MariaDB, y en `pdo/pgsql` sobre
  PHP 8.4 o superior se desactiva la emulación con `ATTR_DISABLE_PREPARES`. Una
  segunda sentencia tras un `;` devuelve `false` con `db_debug` desactivado y
  detiene la petición con `db_debug` activo, así que cada sentencia va en su
  propia llamada. Una `options` del proyecto gana sobre la regla.
- El idioma de la petición se resuelve una vez en `MGR_Controller` desde la
  cabecera `X-Language`, aceptando solo valores de `MGR_LANGUAGES`; `?language=` y
  la sesión se aplican solo en `MGR_Site_Controller`, y con `REST_LANGUAGE` sin
  definir los mensajes de REST e Ion Auth siguen al idioma resuelto.
- `group_methods` y `auth_override` se resuelven contra el método que se ejecuta
  (`locked_get`, `index_get`), así que una entrada de método cubre todas las
  formas de URL del endpoint: la ruta simple, un sufijo de formato y el respaldo
  `index_{verbo}`.
- Las migraciones se ejecutan en orden: primero las del paquete, después las de
  `database/migrations` de la aplicación y después las de los demás módulos por
  clave. Un proyecto cuya instalación desde cero creaba una tabla del paquete
  (`user`, `group`, `user_group`, `login_attempt`) retira o omite esa migración;
  las tablas son del paquete.
- Una clave API solo autentica mientras es utilizable: un `level` 0, un
  `activated` 0 o un usuario inactivo o inexistente se tratan como clave
  desconocida, con la respuesta de clave inválida, el fallo del gate de
  `group_methods` o el anónimo de `auth_override = 'allow'`. Un
  `suspend_key()` ya no se revierte con `set_key_level()`: hay que devolver
  `activated` a 1. Desactivar al usuario es la forma de cortar su acceso, y
  `delete_user()` borra sus claves.
- `rest_keys_table` de un proyecto distinto de `user_key` necesita la columna
  `activated`: las claves nuevas se escriben con ella y `get_user_key()` filtra
  por ella.
- El usuario de la clave y su último acceso se leen y se sellan a través de
  `Ion_auth_model`, con su tabla, su conexión (`AUTH_DB_CONNECTION`) y sus hooks
  `extra_where`; antes iban a una tabla `user` de la conexión de REST. Un hook
  `extra_where` que acota usuarios por estado de sesión tiene que dejar pasar las
  peticiones de REST, que no tienen sesión.
- `upload_file()`, `upload_image()` y `put_file()` usan listas de tipos
  permitidos por defecto: documentos en lugar de cualquier tipo e imágenes
  `gif|jpg|jpeg|png|webp` sin `svg` ni `pdf`. Con una lista, la extensión debe
  concordar con el contenido detectado, y un tipo de página se rechaza bajo la
  raíz web aunque la configuración lo permita.
- `upload_image()` re-codifica toda imagen raster en local y en `s3/…`, JPEG
  incluido, aplicando la orientación EXIF cuando la extensión `exif` está
  presente; una imagen por encima de `MAX_IMAGE_PIXELS` (16.777.216 píxeles) se
  rechaza antes de guardar nada, y el techo se sube en una subclase de
  `Image_process_lib`, no de `Upload_lib`.
- Los nombres guardados los genera el servidor: `encrypt_name: false` se ignora,
  y un nombre deseado se rechaza si lleva `/`, `\`, `?`, NUL, punto inicial o
  UTF-8 inválido, o si no cumple `mgr_is_allowed_file_name()` (letras ASCII,
  dígitos, `._-`, inicio alfanumérico, hasta 255 bytes). El nombre original del
  cliente se conserva en `title`.
- Las extensiones guardadas van en minúsculas en ambos backends y el nombre
  deseado lleva como mucho una extensión, que debe concordar con el fichero: el
  contenido detectado en `upload_file()` y el destino de conversión en
  `upload_image()`.
- Un fallo de subida devuelve `null` con `$error` en lugar de un 500; una
  comprobación de valor falsy sin más ya no distingue el error, así que conviene
  pasar `error: $error` y responder al fallo. `attachment_lib` sigue lanzando en
  esa versión, con `title` recortado a 100 caracteres y un nombre deseado de
  hasta 89.
- `mimes.php` se resincroniza con la lista de CodeIgniter: `application/octet-stream`
  deja de corresponder a `.xlsx`, se añaden `heic`, `heif`, `7z` y los formatos
  OpenDocument, y `aac` acepta `audio/aac`. Un `config/mimes.php` que incluye el
  fichero del framework los recibe; uno que copió la lista, no.
- Los ayudantes internos de controlador (`load_language`, `load_session`,
  `load_view`, `load_clean_view`, `json_response`, `upload_file`, `upload_image`,
  `put_file`, `get_file_base64` y `display_image`) pasan a `protected`: fuera de
  un controlador se usa `upload_lib`. `load_view()` y `load_clean_view()` lanzan
  `InvalidArgumentException` con un nombre de vista que lleve `..`.
- Las respuestas de error a un preflight CORS usan `REST_ALLOWED_CORS_HEADERS` y
  `REST_ALLOWED_CORS_METHODS` en lugar de repetir las cabeceras pedidas, y una
  respuesta a un origen permitido lleva `Vary: Origin`. `X-Language` está en la
  lista por defecto, que un proyecto que la redefine reemplaza entera.
- Solo el entorno `local` muestra errores y mantiene `db_debug`; `development`,
  `testing` y `production` los ocultan y una consulta fallida devuelve `false`,
  de modo que un servidor de desarrollo en línea se comporta como producción. Un
  `APP_ENV` sin definir resuelve a `production`, y un endpoint de desarrollo se
  limita con una lista de entornos, no con una comprobación de `production`.
- `base_url` sale solo de `CF_HOST`, sin el respaldo por `$_SERVER['HTTP_HOST']`:
  un `CF_HOST` sin definir da enlaces root-relative también en web, y un enlace de
  correo o de notificación lo necesita definido.
- El perfil `mariadb` del scaffold sube a nivel de servidor: su healthcheck exige
  que el usuario de la aplicación inicie sesión en la base de datos, `root` solo
  entra desde `localhost`, y el servicio arranca con `--local-infile=0`. Un
  directorio de datos creado antes conserva `root@'%'` hasta el paso puntual que
  documenta la guía.
- El perfil `postgres` del scaffold rechaza al superusuario por TCP salvo desde
  loopback; un clúster creado antes sigue aceptándolo hasta el paso puntual que
  documenta la guía.

### Deprecated

- Las formas antiguas de las claves de `auth_override` y `group_methods`
  (`segment_verb`, `methods['x']` y `methods['x']['get']`) siguen funcionando,
  ahora contra el segmento sin sufijo de formato, pero quedan obsoletas frente a
  `{segmento}_{verbo}`: cuando ambas están definidas gana la clave resuelta.

### Removed

- El controlador `Language` del paquete (`language/change/{locale}`), que nunca
  fue enrutable porque el directorio `controllers/` del paquete no es una
  ubicación de módulo. Un proyecto que conserva
  `application/controllers/Language.php` lo borra y mantiene el directorio vacío,
  por el que resuelve el enrutado de módulos.

### Fixed

- `MGR_Model` acepta un objeto en las lecturas de una sola fila, así que
  `$legacy_mode = true` deja de lanzar `TypeError`.
- `MGR_Loader::config_path()` y `config_read()` convierten un módulo nulo en
  `''`, de modo que un controlador de la raíz puede cargar librerías.
- El enrutado a S3 ignora las barras iniciales antes de comprobar `s3/` como
  primer segmento, así que un valor guardado `/s3/…` se lee de S3 y `media/s3/…`
  sigue siendo local; las URLs devueltas por la subida no llevan barra inicial.
- La escritura rechaza una URI de almacenamiento con un segmento `..` y los
  nombres de la familia PHP en cualquier raíz, también en `private/…`; un
  `put_file()` local que no puede crear el directorio o escribir el fichero
  devuelve `null` con `$error`.
- `mgr_file_extension()` corrige cuatro correspondencias entre MIME y extensión y
  no asigna extensión al código fuente PHP.
- Las miniaturas se construyen con `image_process_lib`, sin una instancia
  compartida de `Image_lib` que reiniciar entre llamadas de una misma petición.

### Security

- Los tipos de página (`html`, `svg`, `xml`, `js` y sus variantes) se rechazan
  bajo la raíz web, y la familia PHP (`php`, `phtml`, `phar`…) se rechaza en
  cualquier raíz, local y S3, aunque `allowed_types` sea `*`. Un llamador que
  genera código PHP lo escribe con las funciones de fichero de PHP.
- El `nginx` del scaffold responde 403 a la familia PHP bajo `/assets/` y
  `/media/` y a `.php` en cualquier combinación de mayúsculas en la raíz pública.
- MariaDB del scaffold deja de admitir `root` desde la red y de aceptar
  `LOAD DATA LOCAL INFILE`, y PostgreSQL rechaza al superusuario por TCP salvo
  desde loopback: la contraseña de `root` deja de dar acceso a otros contenedores
  de la red de la aplicación.
- Una clave API deja de autenticar en cuanto su usuario se desactiva o se borra:
  la clave de un usuario inactivo o inexistente se rechaza como una clave
  desconocida, y `delete_user()` borra las claves del usuario, sin esperar a que
  caduque ninguna.

[2.5.2]: https://github.com/Ixaya/Manager/compare/2.5.1...2.5.2
[2.5.1]: https://github.com/Ixaya/Manager/compare/2.5.0...2.5.1
[2.5.0]: https://github.com/Ixaya/Manager/compare/2.4.3...2.5.0
[2.4.4]: https://github.com/Ixaya/Manager/compare/2.4.3...2.4.4
[2.4.3]: https://github.com/Ixaya/Manager/compare/2.4.2...2.4.3
