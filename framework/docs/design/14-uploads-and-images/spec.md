# Uploads and images

How the upload library stores files and images, local and S3, and what it
returns. This record covers routing, image conversion, the return contract,
stored names and extensions, and attachments; later upload or image work
adds its section here. The earlier type, name and path contracts are in
`13-file-path-and-link-contracts`.

## Storage routing

A storage URI is on S3 only when its first segment is `s3/`, like `media/`
and `private/`. One helper, `mgr_is_s3_path()`, is the check at every
routing site (the five in `MGR_Upload_lib`, and `MGR_Amazon_aws_lib`'s
Textract config); `mgr_clean_file_s3_path()` strips the query, leading slashes and a leading `s3/`.

## Image conversion

- `upload_image()` checks PHP's temp file before either backend stores
  anything: a GD decoder for the detected type (unless `preserve_type`), an
  encoder for the target, and `MAX_IMAGE_PIXELS` whenever GD will decode.
- One `convert_image()`, in `image_process_lib` with the rest of the GD code, serves both backends. Every raster upload is
  re-encoded, JPEG included; metadata is not kept; a JPEG's EXIF orientation
  is applied when `exif` is loaded.
- The target is `$convert_to` (`jpg`, `webp`): a property for the project
  default, a trailing argument per call. WebP keeps alpha, JPEG flattens
  onto white. A missing encoder is refused, never replaced.
- An animated GIF keeps its first frame; an animated WebP cannot be decoded
  by GD and is a failed upload. `preserve_type` stores the file as uploaded.
- Thumbnails are built by `image_process_lib`'s `create_thumbnail()` and keep
  WebP and PNG transparency.
- The scaffold image gains GD WebP and `exif`; the sample adopts WebP
  through a same-named `Upload_lib` subclass.

## Return contract

Every returned name and URL names a stored object: `thumb_*` fall back to
the main image, and `original_*` are `''` without a separate original
(local `upload_image()` returns `original_url` too, as `s3/…` does). A
`*_name` is the stored name; `?v=` follows only on a `*_url` after a
desired name, and the S3 `file_path` carries none. On S3 the puts run main,
original, thumbnail; a failed main returns `null` + `$error`, a later
failure falls back.

## Stored names and extensions

A generated name takes its extension from the detected type through
`mgr_file_extension()`: a short corrections list, then the first
`mimes.php` key. Content detected as PHP source gets no extension.
`system/config/mimes.php` follows CodeIgniter's upstream list with the
local changes in `framework/docs/development/codeigniter-upstream.md`.

## Failed uploads

A failed call removes only what it created. With a desired name,
`upload_file()` and `put_file()` delete nothing after a failure, and
`upload_image()` writes `<hash>_tmp` names first and replaces the files
only once all are stored, so a failed re-upload leaves the previous image
as it was, local and S3. A failed `upload_image()` removes the S3 objects
it stored under a generated name; a failed delete is logged and the error
kept. `upload_lib` gains `delete_file()` and `promote_file()` for this, and
`amazon_aws_lib` gains `delete_file()` and `copy_file()`, so S3 needs
`s3:DeleteObject` and `s3:GetObject` beside `s3:PutObject`.

## Reading and serving

Every read method takes a server-built storage URI and answers it as missing
(`null`, or a 404 with no body) when it has a `..` or dot-prefixed segment, a
PHP-family name, or is a local path that is not a readable regular file.
`display_image*` serve raster images only; `display_file()` serves any other
stored file, as an attachment unless `$inline` applies to its type.
`get_file_base64()` returns a `data:` URI. Rationale and what was given up:
the decisions record.

## Attachments

`MGR_Attachment_lib` keeps one row per `(model_name, model_hash,
file_name)`, enforced by a unique key (`Manager_attachment_v3`, which
refuses and lists the ids when duplicate rows exist). A second call with
the same desired name updates that row and replaces its file; concurrent
calls on one name are last-write-wins.

The file is stored under a generated name, the row saved, and the file
moved onto the desired name last. A failed call removes the staged file
and a row it inserted, and leaves an earlier file and row as they were.
`file_name` is the stored name without `?v=` (the suffix stays in
`full_path`); a desired name is stored lowercase and checked against the
column width, 100, before anything is stored; `title` is cut to fit,
extension kept, invalid UTF-8 dropped. The return value is what the call
wrote, plus `attachment_id`.

Failures return `null` with a generic `$error`; only a missing argument,
or an `$extra_data` key naming a column the library owns, throws.

The working rules live in `mgr-helpers-libraries` and the PHPDoc; the
consumer side in `system/docs/upgrading/next.md`.
