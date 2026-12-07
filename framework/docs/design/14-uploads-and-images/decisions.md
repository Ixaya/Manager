# Uploads and images — decisions

The rules themselves are in the skills and PHPDoc; this records only the
reasons a future editor would otherwise re-derive.

## Routing by prefix, one helper (2026-11-14)

`s3/` was always meant as a storage root. One shared helper keeps the
routing sites from drifting apart again. A leading slash is not accepted,
and keys already stored are unchanged.

## Routing drops leading slashes; returns carry none (2026-11-18)

Supersedes "A leading slash is not accepted" above. The rule the entry
protects is that `s3/` is the first segment, not found anywhere in the path,
and that holds after leading slashes are dropped: `media/s3/…` and `files3/…`
stay local. Every other path helper drops them before judging, and refusing
them in the one S3 test left a stored `/s3/…` value unreadable from S3.

The upload returns carry no leading slash because a value read back through
the storage helpers is a storage URI, not a web path; a link for a browser is
built from it with `base_url()` or `image_url()`. Stored rows are not
rewritten: both forms read back.

## Storage writes refuse a `..` segment, and PHP-family names in every root (2026-11-18)

A storage URI is built by the server, so a write applies the check a read
already did (`mgr_is_allowed_file_path()`). It sits in each of the six
backends beside the name checks, not before routing: `upload_file_local()`
and `put_file_local()` are public, and a check before routing does not run
for a direct call.

A PHP-family extension is refused in every root, `private/` included, by
`put_file()` as by the upload methods. The rule does not depend on which
directory a deployment serves: `private/` is a layout convention, S3 refuses
by name wherever the key is, and no framework caller stores PHP. Page types
stay refused under the web root only, since they matter where a browser
renders them from the app's own origin.

## `upload_config` replaces the defaults (2026-11-14)

A merge would silently change callers nobody has surveyed: an omitted
`allowed_types` would widen to the defaults, an omitted `max_size` would
start capping. So no floor may be an `upload_config` key.

## Floors are constants, defaults are properties (2026-11-14)

`MAX_IMAGE_PIXELS` is a floor a subclass of `image_process_lib` may raise;
`$convert_to` is a runtime default a project sets on the upload library.

## Image processing is its own library (2026-11-16)

The GD half moved out of `upload_lib` before it shipped, while no project
could have overridden it. The library keeps no state, so the one instance
the loader caches per request is harmless, and its constants stay
`protected`: `upload_lib` asks through readers, because naming the base
class's constant would bypass a project's same-named subclass.

## The pixel ceiling is measured, not derived (2026-11-16)

16,777,216 (4096²). The worst case (decode, a quarter turn, the sample's
thumbnail) peaked at 132M against the scaffold's 256M FPM limit; a 4032x3024
photo passes. Deriving the ceiling from `memory_limit` was rejected: it
needs an empirical bytes-per-pixel constant and depends on current usage.

## The gate runs on the temp file, before routing (2026-11-14)

So a refusal never overwrites an image already stored under the same name.

## Every raster re-encoded, no fallback encoder (2026-11-14)

Local and S3 now behave the same. A fallback target would silently change
the stored type and extension.

## WebP through a same-named subclass (2026-11-14)

Observed reaching the controller proxies, `attachment_lib` and CLI.
Existing projects keep JPEG, so no stored URL changes on update.

## `Image_lib` reset (2026-11-16)

The MX loader keeps one instance per request, and `initialize()` alone
keeps `master_dim`, so a second image would scale along the wrong side;
`clear()` runs first.

## Thumbnails built by `image_process_lib` (2026-11-16)

`Image_lib` keeps alpha only for PNG, so a WebP thumbnail of a transparent
image lost it, and its per-request instance needed a reset before each use.
The thumbnail is built beside `convert_image()` with `Image_lib`'s fit
arithmetic, so stored sizes do not change. Supersedes the entry above.

## Local paths from CI's resolved `file_path` (2026-11-16)

Path comparisons with CI's `full_path` must hold under a symlinked media
root.

## Attachments: columns stay at 100, a guard and a return check (2026-11-17)

The columns stay at 100. Widening would be a new migration whose `down()`
refuses values over 100 (an empty `sql_mode` would truncate them). The
stored `file_name` is checked after the merge because CI appends the
upload's extension to an extension-less name. `title` is scrubbed because a
driver's quoting emptied invalid UTF-8 instead of failing.

## MIME → extension: four corrections (2026-11-14)

Each equals `mime-db`'s preferred extension, so a later standard lookup
leaves those names unchanged. The PHP-family refusal is stored-name policy,
separate from the data. The lookup leaves `mimes.php` alone: CI's
validation reads it by extension.

## A desired name's extension must agree with its file (2026-11-16)

A dotted desired name names what is stored, so a mismatch is refused, never
rewritten, and a refusal follows only the server's choices. Under conversion
the upload is an intermediate and the name names the converted main, so it
is compared with the target (which `allowed_types` must list, as CI applies
the list to a dotted name) and not with the upload. One dot at most: the
text after it is the extension. Extensions are stored lowercase, so two
stored names never differ only by case. No shared function decides the
stored extension: CI sets it inside `do_upload()`, so the library configures
CI (`file_ext_tolower`) and S3 does the equivalent in its own methods.
Locally, under conversion, CI stores the upload as `<stem>_original`, so the
main never overwrites its own source, CI never sees the desired extension,
and a kept original is named as on S3.

## An attachment is staged, saved, then promoted (2026-11-30)

The stored name is the desired one, so a project keeps its URLs and
`file_name` loses `?v=`; that is easier to adopt than changing how files
are named on disk. The file is stored under a generated name and moved
last, so no override of a storage backend is skipped (a staging parameter
would be) and nothing on a failure path touches a final name. A failure
removes only what the call created. "Inserted by this call" is a read
before the write, because the model returns only an id.

## The write is `upsert_where()`; the unique key arbitrates (2026-11-30)

`upsert_atomic()` is PostgreSQL-only and needs the unique index for its
conflict target; `replace()` changes `id` on MySQL. A concurrent insert
that loses is refused by the key and the call returns `null`. Concurrent
re-uploads of one row are a lost update, documented, not locked.

## The key is `(model_hash, model_name, file_name)` (2026-11-30)

The earlier `(model_hash, model_name)` index is its prefix and is dropped.
`?v=` is not stripped from old rows: they stop matching and an entity
converges to one row per name. Deduplication is the project's, so the
migration only checks and refuses. "The same name" is whatever the table's
collation says, and the bundled profiles create case-sensitive tables. The
library lowercases a desired name so case variants are one attachment on
every collation; transliterating accents was not done.

## A promote refuses the name rules, not page types (2026-11-30)

`put_file()` stores server-chosen content under a server-chosen name, so a
page-type clause in a shared `promote_file()` would break it. The page-type
rule for an upload sits in `check_desired_file_name()`, run before
anything is staged. It is a new method because widening the three
protected checks it wraps is fatal for a subclass that overrides one as
`protected`.

## Staging names, and the S3 swap (2026-11-30)

CI's `Upload` takes any dot in a `file_name` override as the extension, so
no suffix is impossible for a desired name to produce; `<hash>_tmp` is for
recognisability. S3 has no atomic rename, so a promote is copy then delete.
The order is main, thumbnail, original; when one fails the unpromoted
temporaries are deleted and no final name is. An attachment's staged name
is a bare generated one, so its leftovers are not recognisable.

## Returned names keep `?v=`; the attachment's stored name does not (2026-11-30)

`upload_lib` still appends `?v=` to the names it returns for a desired
name, because the matching URLs need it. `attachment_lib` builds its own
name from the generated staged one, so it carries none. `?string` on the
attachment `put_file()` is safe because its parent was untyped; the same
widening on `MGR_Upload_lib::put_file()` is fatal for a `string` override.

## `?v=` is on links only (2026-12-02)

Supersedes "Returned names keep `?v=`; the attachment's stored name does
not". A `*_name` is a stored name and a `*_url` is a link, so only a `*_url`
carries `?v=`. `amazon_aws_lib` returns the bare object URL: it cannot tell
a fixed key from a generated one, and its own cache tool is
`$invalidate_path`. `mgr_version_suffix()` builds the suffix, and the caller
decides when to add it. Stored values are not rewritten.

## One read rule for every read method (2026-12-03)

`is_readable_storage_path()` runs first in `display_image_local()`,
`display_image_s3()`, `display_file()` and `get_file_base64()`; `display_image()`
only routes. It refuses a `..` segment (`mgr_is_allowed_file_path()`), a
dot-prefixed segment and a PHP-family name (so a subclass's
`PHP_FAMILY_TYPES` applies), runs on `s3/…` too, and answers a local path
that is not a readable regular file as missing. A refusal and an unreadable
file log at `error`; a missing file or a directory does not.

No root allow-list: the rule calls `mgr_file_path()` only for the file test, so
a root a project maps there keeps reading with no second override. Given up:
top-level web-root files other than PHP and dotfiles stay readable, which the
web server serves anyway. No `realpath()` confinement: it would refuse a
symlinked media directory, and `..` is already refused lexically. `private/`
stays readable by any read method given any URI, because no read rule can tell
one user's file from another's; the limit is the contract that the URI is
server-built. Unverified: whether the AWS SDK normalizes `/../` in a key.
`mgr_is_allowed_file_path()` is untouched, so the write side and the view-name
callers keep `strip_query: false`.

## `display_image()` answers 404; `display_file()` is an attachment unless asked (2026-12-03)

The 1x1 PNG answer hid a missing file from the caller, and every non-raster
file went out as a generic `octet-stream` attachment. `display_image*` now
serve raster images only and answer 404, status only, for everything else,
logging the detected type; `display_empty_image()` is kept `@deprecated` for a
subclass that overrides it. Strict, with no grace window.

`display_file()` is the method for any other stored file: an attachment typed
by the detected content, inline only when `$inline` is true and the type is a
raster image or in `INLINE_NON_RASTER_TYPES` (`application/pdf`; a subclass can
add, not remove a raster type). A page type (HTML, SVG, XML, JS) is always an
`application/octet-stream` attachment, so protection does not depend on a web
server's `nosniff`. `Content-Length` is sent unless `zlib.output_compression`
is on. `compress_output` is not supported with a method that writes straight
to the output: CI starts its gzip buffer after the controller returns, so a
short body goes out raw under `Content-Encoding: gzip`. The sample ships it off
and documents that, and compression is the web server's (`gzip_types` in the
sample's nginx config); a `Content-Length` guard or an `exit` in the serving
methods were rejected, as neither makes the response decodable or keeps callers
that continue after the call working.

`send_not_found()` clears `default_mimetype` with `ini_set()` so the 404 has no
`Content-Type`. The value is process-wide and is not restored: harmless under
php-fpm, where it dies with the request, and unobserved elsewhere. A CLI or
long-lived worker that served a file and then sent another response would lose
PHP's default type; parked as a known issue, not reproduced.

## Private attachments default to `private/` (2026-12-03)

`$private_path` is `private/media/files`: it works with no SDK or bucket, and a
file outside the web root can only be read through PHP. The old `s3/media/files`
default failed on a stack without S3 (`Class "Aws\S3\S3Client" not found`).
A project on S3 pins the old value in a same-named `Attachment_lib` subclass.
Bucket exposure of "private" S3 objects depends on the bucket policy and was
not verifiable here.

## `Attachment_lib` helpers are `protected`; the write path is `final` (2026-12-03)

The nine `private` helpers became `protected` so a subclass can reuse them.
The five that carry the write and rollback (`store_attachment()`,
`assert_extra_data_allowed()`, `save_row()`, `discard_stored_file()`,
`discard_inserted_row()`) are `final`: overriding one breaks the
one-row-per-name and failed-call guarantees. The other four are small
policies a project may replace. First `final` method in `system/` outside
`third_party/`.

## Left out on purpose (2026-11-14)

AVIF output, animation detection, and the `upload_config` merge.
