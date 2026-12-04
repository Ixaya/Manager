<?php

defined('BASEPATH') or exit('No direct script access allowed');

if (!function_exists('image_url')) {
	/**
	 * URL of an image path under the public web root, on `image_url` or else
	 * `base_url`. Not for storage URIs: an S3 object needs
	 * amazon_aws_lib->get_presigned_url().
	 *
	 * @param string $uri
	 * @param string|null $protocol 'https' or 'https:' for `https://host/…`
	 *                              (root-relative without a host), '' for `//host/…`
	 * @return string
	 */
	function image_url($uri = '', $protocol = null)
	{
		return get_instance()->config->image_url($uri, $protocol);
	}
}

if (!function_exists('secure_url')) {
	/**
	 * HTTPS URL of a path on `base_url`, or of an absolute or `//` URL.
	 * Root-relative while `CF_HOST` is unset, so a link sent off-site needs it.
	 *
	 * @param string $uri
	 * @return string
	 */
	function secure_url($uri = '')
	{
		$config = get_instance()->config;
		$secured = empty($uri) ? null : $config->with_protocol(url: $uri, protocol: 'https:');

		return $secured ?? $config->base_url($uri, 'https:');
	}
}

if (!function_exists('mgr_generate_hash')) {
	/**
	 * Generates a secure random hexadecimal hash of the specified length.
	 *
	 * @param int $length The desired length of the hash. Default is 32.
	 *
	 * @return string The generated hexadecimal hash.
	 */
	function mgr_generate_hash($length = 32)
	{
		$bytes_needed = (int)ceil($length / 2);
		$bytes = random_bytes($bytes_needed);
		$hex = bin2hex($bytes);

		return substr($hex, 0, $length);
	}
}

if (!function_exists('mgr_format_hash')) {
	/**
	 * Formats a hexadecimal hash by grouping characters and separating them using a specified separator.
	 *
	 * @param string $hash The hash to format.
	 * @param int $group_by The number of characters per group.
	 * @param string $separator Optional. The separator to use between groups. Default is '-'.
	 *
	 * @return string The formatted hash in uppercase with groups separated by the specified separator.
	 */
	function mgr_format_hash($hash, $group_by, $separator = '-')
	{
		if (empty($hash)) {
			return '';
		}

		$folio = strtoupper($hash);
		return implode($separator, str_split($folio, $group_by));
	}
}

if (!function_exists('mgr_unformat_hash')) {
	/**
	 * Removes the formatting from a formatted hash by removing the separator and joining the groups.
	 *
	 * @param string $folio The formatted hash to unformat.
	 * @param string $separator Optional. The separator used in the formatted hash. Default is '-'.
	 *
	 * @return string The unformatted hash as a continuous string.
	 */
	function mgr_unformat_hash($folio, $separator = '-')
	{
		if (empty($folio)) {
			return '';
		}

		$hash = explode($separator, $folio);
		return implode('', $hash);
	}
}

if (!function_exists('mgr_process_exception')) {
	/**
	 * Processes an exception, logs the details and returns the message
	 *
	 * @param Exception|Throwable $exception The exception to process
	 * @param string $context Additional context for the log (optional)
	 * @return string The exception message
	 */
	function mgr_process_exception($exception, $context = '')
	{
		// Build log message
		$log_message = sprintf(
			"[EXCEPTION] %s | File: %s | Line: %d | Message: %s",
			$context ? $context : 'Error',
			$exception->getFile(),
			$exception->getLine(),
			$exception->getMessage()
		);

		// Log the error
		log_message('error', $log_message);

		// Optional: include stack trace
		// log_message('error', 'Stack trace: ' . $exception->getTraceAsString());

		// Return the message
		return $exception->getMessage();
	}
}

if (!function_exists('mgr_cache_key')) {
	/**
	 * Generate a cache key from a prefix and parameters
	 *
	 * @param string $prefix The cache key prefix (e.g., 'user_', 'product_')
	 * @param array|mixed $params The parameters to include in the cache key.
	 *
	 * @return string The generated cache key in the format: prefix + sha256_hash
	 */
	function mgr_cache_key($prefix, $params)
	{
		// $values = array_values($params);
		// return $prefix . implode($values);
		// return $prefix . md5(json_encode($params));
		return $prefix . hash('sha256', json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
	}
}

if (!function_exists('mgr_build_limit_page')) {
	/**
	 * Generate a LIMIT/OFFSET clause based on pagination.
	 *
	 * Intended for CI3-style limit strings (limit, offset).
	 *
	 * @param int $limit Number of rows per page
	 * @param int $page  Page number (starts at 1)
	 *
	 * @return array LIMIT clause in [limit, offset] format
	 */
	function mgr_build_limit_page($limit, $page): array
	{
		$offset = max(0, $page - 1) * $limit;

		return [$limit, $offset];
	}
}

if (!function_exists('mgr_build_order_by')) {
	/**
	 * Build ORDER BY clause with validation
	 *
	 * @param string $order_column Column name to order by
	 * @param string|null $order_direction Sort direction (ASC/DESC)
	 * @param array|null $order_columns Allowed columns (associative for aliases, indexed for direct)
	 * @return ?string Formatted ORDER BY clause (e.g., 'id ASC' or 'created_at DESC')
	 */
	function mgr_build_order_by(string $order_column, ?string $order_direction, ?array $order_columns = null): ?string
	{
		if (!empty($order_columns)) {
			$order_column = mgr_validate_order_by($order_column, $order_columns);
			if ($order_column === null) {
				return null;
			}
		}

		$order_direction = (strtoupper($order_direction ?? '') === 'DESC') ? 'DESC' : 'ASC';

		return $order_column . ' ' . $order_direction;
	}
}

if (!function_exists('mgr_validate_order_by')) {
	/**
	 * Validate ORDER BY clause with validation
	 *
	 * @param string $order_column Column name to order by
	 * @param array $order_columns Allowed columns (associative for aliases, indexed for direct)
	 * @return string|null Valid column name or null if invalid
	 */
	function mgr_validate_order_by(string $order_column, array $order_columns): ?string
	{
		if (array_is_list($order_columns)) {
			// Indexed array: ['name', 'email']
			return in_array($order_column, $order_columns, true) ? $order_column : null;
		}

		// Associative array: ['created_at' => 'u.created_at']
		return $order_columns[$order_column] ?? null;
	}
}

if (!function_exists('mgr_validate_id')) {
	/**
	 * Validates a request value as a record id: an integer of 1 or more. Use the returned int, never the original.
	 *
	 * @return int|null The id, or null for anything else (`5abc`, an array, `0`, a float string).
	 */
	function mgr_validate_id(mixed $value): ?int
	{
		// filter_var() stringifies any scalar: true reads as "1", 1.0 as "1"
		if (!is_int($value) && !is_string($value)) {
			return null;
		}

		$id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

		return $id === false ? null : $id;
	}
}

if (!function_exists('mgr_provided')) {
	/**
	 * Whether a value was meaningfully provided by the caller.
	 *
	 * Strictly distinguishes "absent" (null, '', []) from falsy-but-valid
	 * values (0, '0', 0.0, false), which empty() conflates.
	 */
	function mgr_provided(mixed $value): bool
	{
		return $value !== null && $value !== '' && $value !== [];
	}
}
