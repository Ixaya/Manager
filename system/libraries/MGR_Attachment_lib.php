<?php

defined('BASEPATH') or exit('No direct script access allowed');

// Path: application/libraries/Attachment_lib.php
// Library to manage attachments

class MGR_Attachment_lib
{
	/** Columns the library writes itself, which `$extra_data` cannot set: the row key, the lookup columns and the stored path. */
	protected const array OWNED_COLUMNS = ['id', 'model_name', 'model_hash', 'file_name', 'full_path'];

	/** Width of the package `attachment.title` column; a project with a wider table overrides it. */
	protected int $title_max_length = 100;

	/** Width of the package `attachment.file_name` column; a project with a wider table overrides it. */
	protected int $file_name_max_length = 100;

	/**
	 * Settings passed to upload_lib as `upload_config`; null keeps its defaults.
	 * A non-null array replaces the defaults entirely, so include `allowed_types` and `max_size`.
	 *
	 * @var array<string, mixed>|null
	 */
	public ?array $upload_config = null;

	/**
	 * __get
	 *
	 * Enables the use of CI super-global without having to define an extra variable.
	 *
	 * @access	public
	 * @param	$var
	 * @return	mixed
	 */
	public function __get($var)
	{
		return get_instance()->$var;
	}

	protected $model = 'attachment';
	protected $model_path = 'attachment';

	protected $public_path = 'media/files';
	// Local `private/…` (outside the web root) or `s3/…`; a project sets it in a subclass.
	protected $private_path = 'private/media/files';

	/**
	 * Set the attachment model/path, deriving the short model name from it.
	 *
	 * @param string $model_path Model path (e.g. `attachment` or `foo/attachment`); the short model name is the segment after the last slash.
	 * @return void
	 */
	public function set_model($model_path)
	{
		$this->model_path = $model_path;

		if (strpos($model_path, '/') !== false) {
			$parts = explode('/', $model_path);
			$this->model =  end($parts);
		} else {
			$this->model = $model_path;
		}
	}

	/**
	 * Fetch attachments matching a model name and hash.
	 *
	 * @param string $model_name Owning model name stored in `model_name`.
	 * @param string $hash Model hash stored in `model_hash`.
	 * @return array<string, mixed>|null Matching attachment row, or null if none found.
	 */
	public function get_by($model_name, $hash)
	{
		$this->load->model($this->model_path);
		return $this->{$this->model}->get_where(['model_hash' => $hash, 'model_name' => $model_name]);
	}

	/**
	 * Update attachments matching a model name and hash.
	 *
	 * @param array<string, mixed> $data Column => value pairs to update.
	 * @param string $model_name Owning model name stored in `model_name`.
	 * @param string $hash Model hash stored in `model_hash`.
	 * @return bool True on success.
	 */
	public function update_by($data, $model_name, $hash)
	{
		return $this->{$this->model}->update_where($data, ['model_hash' => $hash, 'model_name' => $model_name]);
	}

	/**
	 * Fetch attachments matching an arbitrary where clause.
	 *
	 * @param array<string, mixed> $where Column => value WHERE conditions.
	 * @return array<string, mixed>|null Matching attachment row, or null if none found.
	 */
	public function get_where($where)
	{
		$this->load->model($this->model_path);
		return $this->{$this->model}->get_where($where);
	}

	/**
	 * Update a single attachment by its primary key.
	 *
	 * @param array<string, mixed> $data Column => value pairs to update.
	 * @param int|string $attachment_id Primary key of the attachment to update.
	 * @return bool True on success.
	 */
	public function update_by_id($data, $attachment_id)
	{
		return $this->{$this->model}->update($data, $attachment_id);
	}

	/**
	 * Upload a request file as an attachment and record it in the model.
	 *
	 * One row per `(model_name, hash, file_name)`: a second call with the same desired name updates that row and
	 * replaces its file, a failed call leaves both as they were. Concurrent calls on one name are last-write-wins.
	 *
	 * @param string|null $field_name Name of the multipart form field carrying the file. Untyped at runtime; validated against null before use.
	 * @param string|null $module Owning model name, stored in `model_name` and used in the storage path. Untyped at runtime; validated against null before use.
	 * @param string|null $hash Model hash, stored in `model_hash` and used in the storage path. Untyped at runtime; validated against null before use.
	 * @param string|null $desired_filename Stored file name built by the server, never request input; null or empty to auto-generate. Stored lowercase. Refused when the upload library refuses it or it is over 100 characters (the `file_name` column).
	 * @param bool $return_data When true return the full attachment data array; when false return only the stored file URL.
	 * @param bool $public_file When true store under the public path; when false under `$private_path` (`private/media/files` by default).
	 * @param array<string, mixed> $extra_data Extra column => value pairs written with the row on insert and on every re-upload.
	 * @param ?string $error Reason for a failure; set whenever null is returned.
	 * @return string|array<string, mixed>|null Stored file URL, or the attachment data this call wrote when $return_data is true; null on failure, reason in `$error`.
	 * @throws InvalidArgumentException When field_name, module or hash is missing, or $extra_data names a column the library owns (`id`, `model_name`, `model_hash`, `file_name`, `full_path`).
	 */
	public function upload_file($field_name, $module, $hash, ?string $desired_filename = '', $return_data = false, $public_file = true, $extra_data = [], ?string &$error = null)
	{
		$this->load->model($this->model_path);

		// Basic parameter validation
		if (!isset($field_name) || !isset($module) || !isset($hash)) {
			throw new InvalidArgumentException('Invalid parameters: field_name, module and hash are required.');
		}

		$this->load->library('upload_lib');

		return $this->store_attachment(
			store: fn (string $relative_path, ?string &$store_error): ?array => $this->upload_lib->upload_file(
				$relative_path,
				'',
				$field_name,
				$this->upload_config, // upload_config
				true, // encrypt_name
				$store_error
			),
			module: $module,
			hash: $hash,
			desired_filename: $desired_filename,
			is_upload: true,
			detected_type: $desired_filename === null || $desired_filename === '' ? null : $this->detect_upload_type($field_name),
			return_data: $return_data,
			public_file: $public_file,
			extra_data: $extra_data,
			error: $error
		);
	}

	/**
	 * Store a raw data blob as an attachment and record it in the model.
	 *
	 * One row per `(model_name, hash, file_name)`: a second call with the same desired name updates that row and
	 * replaces its file, a failed call leaves both as they were. Concurrent calls on one name are last-write-wins.
	 *
	 * @param string|null $data Raw file contents to store. Untyped at runtime; validated against null before use.
	 * @param string|null $module Owning model name, stored in `model_name` and used in the storage path. Untyped at runtime; validated against null before use.
	 * @param string|null $hash Model hash, stored in `model_hash` and used in the storage path. Untyped at runtime; validated against null before use.
	 * @param string|null $desired_filename Stored file name built by the server, never request input; null or empty to auto-generate. Stored lowercase, whole (no extension is added). Refused when the upload library refuses it or it is over 100 characters (the `file_name` column).
	 * @param bool $return_data When true return the full attachment data array; when false return only the stored file URL.
	 * @param bool $public_file When true store under the public path; when false under `$private_path` (`private/media/files` by default).
	 * @param array<string, mixed> $extra_data Extra column => value pairs written with the row on insert and on every re-upload.
	 * @param ?string $error Reason for a failure; set whenever null is returned.
	 * @return string|array<string, mixed>|null Stored file URL, or the attachment data this call wrote when $return_data is true; null on failure, reason in `$error`.
	 * @throws InvalidArgumentException When data, module or hash is missing, or $extra_data names a column the library owns (`id`, `model_name`, `model_hash`, `file_name`, `full_path`).
	 */
	public function put_file($data, $module, $hash, ?string $desired_filename = '', $return_data = false, $public_file = true, $extra_data = [], ?string &$error = null)
	{
		$this->load->model($this->model_path);

		// Basic parameter validation
		if (!isset($data) || !isset($module) || !isset($hash)) {
			throw new InvalidArgumentException('Invalid parameters: data, module and hash are required.');
		}

		$this->load->library('upload_lib');

		return $this->store_attachment(
			store: fn (string $relative_path, ?string &$store_error): ?array => $this->upload_lib->put_file(
				$relative_path,
				'',
				$data,
				$store_error
			),
			module: $module,
			hash: $hash,
			desired_filename: $desired_filename,
			is_upload: false,
			detected_type: null,
			return_data: $return_data,
			public_file: $public_file,
			extra_data: $extra_data,
			error: $error
		);
	}

	/**
	 * Stores the file under a generated name, saves its row, then moves the file onto the desired name.
	 *
	 * A failure removes the staged file and the row this call inserted; a row that already existed is left as it was
	 * and the file under the desired name is only ever replaced by the final move.
	 *
	 * @param Closure(string, ?string &): ?array<string, mixed> $store Stages the upload under a generated name for a relative path; `null` with its reason in the second argument on failure.
	 * @param ?string $detected_type Content type of an upload, for the desired extension's check; null skips it.
	 * @param array<string, mixed> $extra_data
	 * @return string|array<string, mixed>|null
	 * @throws InvalidArgumentException When `$extra_data` names a column the library owns.
	 */
	final protected function store_attachment(Closure $store, string $module, string $hash, ?string $desired_filename, bool $is_upload, ?string $detected_type, bool $return_data, bool $public_file, array $extra_data, ?string &$error): string|array|null
	{
		$error = null;
		$upload_result = null;
		$inserted_id = null;

		$this->assert_extra_data_allowed($extra_data);

		$desired_filename = mb_strtolower($desired_filename ?? '');
		$has_desired_name = $desired_filename !== '';

		if (!$this->desired_name_fits($desired_filename)) {
			log_message('error', "MGR_Attachment_lib: desired file name is longer than {$this->file_name_max_length} characters.");
			$error = "The desired file name is longer than {$this->file_name_max_length} characters.";

			return null;
		}

		$relative_path = $public_file ? "{$this->public_path}/$module/$hash/" : "{$this->private_path}/$module/$hash/";

		if ($has_desired_name && !$this->upload_lib->check_desired_file_name(relative_path: $relative_path, desired_name: $desired_filename, is_upload: $is_upload, detected_type: $detected_type, upload_config: $this->upload_config, error: $error)) {
			return null;
		}

		try {
			$upload_result = $store($relative_path, $error);
			if ($upload_result === null) {
				$error ??= 'File upload failed.';

				return null;
			}

			$file_name = $has_desired_name ? $this->final_file_name(desired_filename: $desired_filename, staged_name: $upload_result['file_name'], is_upload: $is_upload) : $upload_result['file_name'];
			$full_path = $has_desired_name ? $relative_path . $file_name . mgr_version_suffix() : $upload_result['file_url'];

			$data = array_merge([
				'title' => $is_upload || !$has_desired_name ? $upload_result['client_name'] : $file_name,
				'full_path' => $full_path,
				'type' => $upload_result['file_type'],
			], $extra_data);

			if (is_string($data['title'] ?? null)) {
				$data['title'] = $this->fit_title($data['title']);
			}

			$where = ['model_name' => $module, 'model_hash' => $hash, 'file_name' => $file_name];
			$saved = $this->save_row($data, $where);
			$inserted_id = $saved['inserted'] ? $saved['id'] : null;

			if ($has_desired_name && !$this->upload_lib->promote_file($upload_result['file_url'], $relative_path . $file_name)) {
				throw new RuntimeException("MGR_Attachment_lib: the stored file could not be moved onto {$relative_path}{$file_name}");
			}

			if (!$return_data) {
				return $full_path;
			}

			return $data + $where + ['attachment_id' => $saved['id']];
		} catch (Throwable $e) {
			mgr_process_exception($e, 'MGR_Attachment_lib');
			$this->discard_stored_file($upload_result);
			$this->discard_inserted_row($inserted_id);

			$error = 'The attachment could not be saved.';

			return null;
		}
	}

	/** Throws when `$extra_data` sets a column the library owns. */
	final protected function assert_extra_data_allowed(array $extra_data): void
	{
		foreach (static::OWNED_COLUMNS as $column) {
			if (array_key_exists($column, $extra_data)) {
				throw new InvalidArgumentException("MGR_Attachment_lib: extra_data cannot set '{$column}', the library owns it.");
			}
		}
	}

	/** The stored name of a desired one: as given, or the stem plus the staged file's extension when the desired name has none and the file came from an upload. */
	protected function final_file_name(string $desired_filename, string $staged_name, bool $is_upload): string
	{
		if (!$is_upload || str_contains($desired_filename, '.')) {
			return $desired_filename;
		}

		$extension = pathinfo($staged_name, PATHINFO_EXTENSION);

		return $extension === '' ? $desired_filename : "{$desired_filename}.{$extension}";
	}

	/** Content type of the request file in `$field_name`; null when the field carries no usable upload. */
	protected function detect_upload_type(string $field_name): ?string
	{
		$temp_path = mgr_get_temp_upload_path(field_name: $field_name);

		return $temp_path === '' ? null : (string) mgr_detect_mime_from_file($temp_path);
	}

	protected function desired_name_fits(string $desired_filename): bool
	{
		return mb_strlen($desired_filename) <= $this->file_name_max_length;
	}

	/** Cuts a title to its column, stem first so the extension survives; invalid UTF-8 bytes are dropped. */
	protected function fit_title(string $title): string
	{
		$title = mb_scrub($title);

		if (mb_strlen($title) <= $this->title_max_length) {
			return $title;
		}

		$extension = pathinfo($title, PATHINFO_EXTENSION);
		$suffix = $extension === '' ? '' : ".{$extension}";

		if ($suffix === '' || mb_strlen($suffix) >= $this->title_max_length) {
			return mb_substr($title, 0, $this->title_max_length);
		}

		return mb_substr($title, 0, $this->title_max_length - mb_strlen($suffix)) . $suffix;
	}

	/**
	 * Saves the attachment row for `$where` (model, hash and file name): inserts it, or updates the one found.
	 *
	 * @param array<string, mixed> $data
	 * @param array{model_name: string, model_hash: string, file_name: string} $where
	 * @return array{id: int|string, inserted: bool}
	 * @throws RuntimeException When the row is not saved.
	 */
	final protected function save_row(array $data, array $where): array
	{
		$name_length = mb_strlen($where['file_name']);
		$reason = "file_name is {$name_length} characters, the limit is {$this->file_name_max_length}";

		if ($name_length <= $this->file_name_max_length) {
			$existed = !empty($this->{$this->model}->get_where($where));
			$attachment_id = $this->{$this->model}->upsert_where(data: $data, where: $where);

			if (is_int($attachment_id) || is_string($attachment_id)) {
				return ['id' => $attachment_id, 'inserted' => !$existed];
			}

			$reason = 'row not saved';
		}

		throw new RuntimeException("MGR_Attachment_lib: the attachment row was not saved ({$reason}), stored file at " . ($data['full_path'] ?? ''));
	}

	/**
	 * Removes the staged file a call stored, local or `s3/…`; a failed delete is logged by `delete_file()`.
	 *
	 * @param array<string, mixed>|null $upload_result
	 */
	final protected function discard_stored_file(?array $upload_result): void
	{
		if ($upload_result !== null) {
			$this->upload_lib->delete_file((string) $upload_result['file_url']);
		}
	}

	/** Deletes the row this call inserted, so a file that never reached its name leaves no row behind; a failure is logged. */
	final protected function discard_inserted_row(int|string|null $attachment_id): void
	{
		if ($attachment_id !== null && !$this->{$this->model}->delete($attachment_id)) {
			log_message('error', "MGR_Attachment_lib: the row {$attachment_id} of a file that was not stored could not be removed.");
		}
	}

	/**
	 * Generate a hash for the attachment model.
	 *
	 * @return string A 13-character hash.
	 */
	public function get_hash()
	{
		$this->load->model($this->model_path);

		return $this->{$this->model}->get_hash(13);
	}

	/**
	 * Generate a hash guaranteed unique within the attachment model.
	 *
	 * @return string|null A 13-character hash unique within the model, or null if one could not be generated.
	 */
	public function get_unique_hash()
	{
		$this->load->model($this->model_path);

		return $this->{$this->model}->get_unique_hash(13);
	}
}
