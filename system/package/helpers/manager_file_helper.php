<?php

defined('BASEPATH') or exit('No direct script access allowed');

if (!function_exists('mgr_file_path')) {
	/**
	 * Generate the full file path based on the URI, handling private and public files.
	 *
	 * `$uri` is a storage URI (`media/…`, `private/…`) built by the server, never request input, and is not
	 * validated. Another storage root is added by overriding this function in
	 * `application/helpers/manager_file_helper.php` and mapping a prefix, as `private/` is mapped here, not with `../`.
	 *
	 * @param string $uri The file path to be processed.
	 * @return string The full path to the file, either private or public.
	 */
	function mgr_file_path($uri = '')
	{
		mgr_clean_file_path($uri);

		if (strpos($uri, 'private/') === 0) {
			return mgr_app_file_path() . $uri;
		} else {
			return FCPATH . $uri;
		}
	}
}

if (!function_exists('mgr_private_file_path')) {
	/**
	 * Generate the full path for a private file, cleaning the URI and ensuring it starts with 'private/'.
	 *
	 * `$uri` is built by the server, never request input, and is not validated.
	 *
	 * @param string $uri The file path to be processed.
	 * @return string The full path to the private file.
	 */
	function mgr_private_file_path($uri = '')
	{
		mgr_clean_file_path($uri);

		if (strpos($uri, 'private/') !== 0) {
			$uri = "private/{$uri}";
		}

		return mgr_app_file_path() . $uri;
	}
}

if (!function_exists('mgr_app_file_path')) {
	/**
	 * Get the application root directory.
	 *
	 * @return string The application root path or an empty string if not found.
	 */
	function mgr_app_file_path()
	{
		$app_path_pos = strpos(APPPATH, 'app/');
		// Extract the base path including the 'app' folder
		if ($app_path_pos !== false) {
			return substr(APPPATH, 0, $app_path_pos + 4);
		}

		$public_path_pos = strpos(FCPATH, 'public/');
		// Extract the base path including the 'public' folder
		if ($public_path_pos !== false) {
			return substr(FCPATH, 0, $public_path_pos);
		}

		$application_path_pos = strpos(APPPATH, 'application/');
		// Extract the base path up to (but not including) the 'application' folder
		if ($application_path_pos !== false) {
			return substr(APPPATH, 0, $application_path_pos);
		}

		return '';
	}
}

if (!function_exists('mgr_clean_file_path')) {
	/**
	 * Clean a file path by removing query strings and leading slashes.
	 *
	 * @param string &$uri The file path to clean (passed by reference).
	 * @return void
	 */
	function mgr_clean_file_path(&$uri = '')
	{
		if (($pos = strpos($uri, '?')) !== false) {
			$uri = substr($uri, 0, $pos);
		}


		if (strpos($uri, '/') === 0) {
			$uri = ltrim($uri, '/');
		}
	}
}

if (!function_exists('mgr_version_suffix')) {
	/**
	 * Cache-busting query suffix (`?v=<hex time>`) for a link to a file stored under a fixed name; never part of a stored name.
	 */
	function mgr_version_suffix(): string
	{
		return '?v=' . dechex(time());
	}
}

if (!function_exists('mgr_is_s3_path')) {
	/**
	 * Whether a storage URI is stored on S3: `s3/` is its first segment after any leading slashes, like `media/`
	 * and `private/`.
	 */
	function mgr_is_s3_path(string $uri): bool
	{
		mgr_clean_file_path($uri);

		return str_starts_with($uri, 's3/');
	}
}

if (!function_exists('mgr_clean_file_s3_path')) {
	/**
	 * Clean an S3 storage URI into its key: removes the query string, leading slashes and the leading `s3/`.
	 *
	 * @param string &$uri The file path to clean (passed by reference).
	 * @return void
	 */
	function mgr_clean_file_s3_path(string &$uri = ''): void
	{
		mgr_clean_file_path($uri);

		if (mgr_is_s3_path($uri)) {
			$uri = substr($uri, 3);
		}
	}
}

if (!function_exists('mgr_is_allowed_file_path')) {
	/**
	 * Whether a storage URI may be read or written: false for a `..` segment (query string and leading slash dropped, then split
	 * on `/` and `\`). `strip_query: false` checks the whole string, for a name that reaches its consumer whole, such
	 * as a view name. Overridable.
	 */
	function mgr_is_allowed_file_path(string $uri, bool $strip_query = true): bool
	{
		if ($strip_query) {
			mgr_clean_file_path($uri);
		}

		return !in_array('..', explode('/', str_replace('\\', '/', $uri)), true);
	}
}

if (!function_exists('mgr_is_allowed_file_name')) {
	/**
	 * Whether a server-chosen file name may be stored: ASCII letters, digits, `.`, `_` and `-`, starting with a
	 * letter or digit, at most 255 bytes. Checks one file name, never a path.
	 *
	 * Override in `application/helpers/manager_file_helper.php` to widen the charset or change the length. The
	 * upload library's fixed rules (valid UTF-8, no `/` `\` `?` or NUL, no leading dot) run first and cannot be widened.
	 */
	function mgr_is_allowed_file_name(string $file_name): bool
	{
		return strlen($file_name) <= 255 && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\z/', $file_name) === 1;
	}
}

if (!function_exists('mgr_get_temp_upload_path')) {
	/**
	 * Retrieves the temporary upload path of an uploaded file and optionally returns its extension, type, and name.
	 *
	 * @param string $field_name The name of the input field from the $_FILES array.
	 * @param string|null &$file_extension Optional. Will be set to the file's extension.
	 * @param string|null &$file_type Optional. Will be set to the file's MIME type.
	 * @param string|null &$file_name Optional. Will be set to the original name of the file.
	 *
	 * @return string The temporary file path of the uploaded file.
	 */
	function mgr_get_temp_upload_path($field_name, &$file_extension = null, &$file_type = null, &$file_name = null)
	{
		if (
			!isset($_FILES[$field_name]) ||
			$_FILES[$field_name]['error'] !== UPLOAD_ERR_OK
		) {
			return '';
		}

		$tmp_file_path = $_FILES[$field_name]['tmp_name'];

		$file_name = $_FILES[$field_name]['name'];
		$file_extension = pathinfo($file_name, PATHINFO_EXTENSION);

		$file_type = $_FILES[$field_name]['type'];

		return $tmp_file_path;
	}
}

if (!function_exists('mgr_get_temp_upload_path_key')) {
	/**
	 * Retrieves the temporary upload path of a specific file from a multi-file upload
	 * and optionally returns its extension and type.
	 *
	 * @param string $field_name The name of the input field from the $_FILES array.
	 * @param int|string $field_key The index or key of the specific file in the multi-file upload.
	 * @param string|null &$file_extension Optional. Will be set to the file's extension.
	 * @param string|null &$file_type Optional. Will be set to the file's MIME type.
	 *
	 * @return string The temporary file path of the uploaded file.
	 */
	function mgr_get_temp_upload_path_key($field_name, $field_key, &$file_extension = null, &$file_type = null)
	{
		if (
			!isset($_FILES[$field_name]['tmp_name'][$field_key]) ||
			$_FILES[$field_name]['error'][$field_key] !== UPLOAD_ERR_OK
		) {
			return '';
		}

		$tmp_file_path = $_FILES[$field_name]['tmp_name'][$field_key];

		$tmp_file_name = $_FILES[$field_name]['name'][$field_key];
		$file_extension = pathinfo($tmp_file_name, PATHINFO_EXTENSION);

		$file_type = $_FILES[$field_name]['type'][$field_key];

		return $tmp_file_path;
	}
}

if (!function_exists('mgr_get_temp_upload_paths')) {
	/**
	 * Retrieves temporary upload paths for single or multiple uploaded files and
	 * optionally returns their extensions and types.
	 *
	 * @param string $field_name The name of the input field from the $_FILES array.
	 * @param array|string|null &$file_extension Optional. Will be set to the file extension(s).
	 * @param array|string|null &$file_type Optional. Will be set to the file MIME type(s).
	 * @return array The temporary file path(s) of the uploaded file(s).
	 */
	function mgr_get_temp_upload_paths($field_name, &$file_extension = null, &$file_type = null)
	{
		if (!isset($_FILES[$field_name]['tmp_name']) || empty($_FILES[$field_name]['tmp_name'])) {
			return [];
		}

		$temp_paths = [];
		$extensions = [];
		$types = [];

		if (is_array($_FILES[$field_name]['tmp_name'])) {
			foreach ($_FILES[$field_name]['tmp_name'] as $key => $tmp_file_path) {
				if (empty($tmp_file_path)) {
					continue;
				}

				$tmp_file_name = $_FILES[$field_name]['name'][$key];
				$extensions[] = pathinfo($tmp_file_name, PATHINFO_EXTENSION);
				$types[] = $_FILES[$field_name]['type'][$key];
				$temp_paths[] = $tmp_file_path;
			}
		} else {
			$tmp_file_name = $_FILES[$field_name]['name'];
			$extensions[] = pathinfo($tmp_file_name, PATHINFO_EXTENSION);
			$types[] = $_FILES[$field_name]['type'];
			$temp_paths[] = $_FILES[$field_name]['tmp_name'];
		}

		$file_extension = $extensions;
		$file_type = $types;

		return $temp_paths;
	}
}

if (!function_exists('mgr_log_path')) {
	/**
	 * Resolve the log directory for a stream ('app', 'cli', 'cron', …).
	 *   MGR_LOG_PATH set → "<MGR_LOG_PATH>/<stream>/"   (absolute base)
	 *   otherwise        → "<app_root>../logs/<stream>/" (relative fallback = webmin today)
	 * Pure: mgr_env + constants + string ops only. Always trailing slash. Does NOT create the dir.
	 */
	function mgr_log_path(string $stream): string
	{
		$stream = trim($stream, '/');
		$base   = mgr_env('MGR_LOG_PATH');
		if ($base !== null) {
			return rtrim($base, '/') . '/' . $stream . '/';
		}
		return mgr_app_file_path() . '../logs/' . $stream . '/';
	}
}
