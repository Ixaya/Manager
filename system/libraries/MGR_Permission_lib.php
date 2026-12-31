<?php

defined('BASEPATH') or exit('No direct script access allowed');

require_once dirname(__FILE__) . '/MGR_Permission_provider.php';

/**
 * Resolves whether a caller holds a permission slug.
 *
 * Providers decide first, and a deny from any of them wins. A slug no provider
 * allows falls back to the group/level the caller declared in $context. The
 * providers listed in lib_permission.php (`providers`, class => file) register
 * on construction.
 */
class MGR_Permission_lib
{
	/** @var array<int, MGR_Permission_provider> Providers in registration order. */
	protected array $providers = [];

	/**
	 * Registers the configured providers.
	 *
	 * @throws InvalidArgumentException When a configured provider cannot be built.
	 */
	public function __construct()
	{
		foreach ($this->configured_providers() as $class_name => $file_path) {
			$this->register_provider($this->build_provider((string) $class_name, (string) $file_path));
		}
	}

	/** Registers one provider at the end of the resolution chain, after the configured ones. */
	public function register_provider(MGR_Permission_provider $provider): void
	{
		$this->providers[] = $provider;
	}

	/**
	 * Resolves whether $user_id holds $slug.
	 *
	 * @param int|string|null      $user_id Identified caller, or null when unidentified.
	 * @param array<string, mixed> $context Declares the fallback for $slug: `group` (a name or a list of names) and/or `level`.
	 */
	public function can(int|string|null $user_id, string $slug, array $context = []): bool
	{
		$granted = false;

		foreach ($this->providers as $provider) {
			try {
				$decision = $provider->decide($user_id, $slug, $context);
			} catch (\Throwable $exception) {
				// Fails closed: a provider that cannot answer must not grant access.
				log_message('error', "MGR_Permission_lib: provider " . get_class($provider) . " failed on '{$slug}' — denied. " . $exception->getMessage());

				return false;
			}

			if ($decision === false) {
				return false;
			}

			$granted = $granted || $decision === true;
		}

		if ($granted) {
			return true;
		}

		return $this->legacy_can($user_id, $slug, $context);
	}

	/**
	 * The providers built on construction, class => file: lib_permission.php's
	 * `providers`. Override to source the list elsewhere.
	 *
	 * @return array<string, string>
	 */
	protected function configured_providers(): array
	{
		$config = get_instance()->config->read('lib_permission', fail_gracefully: false) ?? [];

		return (array) ($config['providers'] ?? []);
	}

	/**
	 * Builds one configured provider, requiring its declared file first.
	 *
	 * @throws InvalidArgumentException When the file is missing or its class is not an MGR_Permission_provider.
	 */
	protected function build_provider(string $class_name, string $file_path): MGR_Permission_provider
	{
		// A provider that cannot be built must never be skipped silently: a skipped deny would grant.
		if (!is_file($file_path)) {
			throw new InvalidArgumentException("MGR_Permission_lib: provider {$class_name} declares a file that does not exist: {$file_path}");
		}

		require_once $file_path;

		$provider = class_exists($class_name, false) ? new $class_name() : null;

		if (!$provider instanceof MGR_Permission_provider) {
			throw new InvalidArgumentException("MGR_Permission_lib: provider {$class_name} in {$file_path} must implement MGR_Permission_provider.");
		}

		return $provider;
	}

	/** The caller's highest group level, from Rest_user_group::get_highest_level(). */
	protected function level(int|string $user_id): int
	{
		return (int) $this->user_group_model()->get_highest_level($user_id);
	}

	/**
	 * The fallback answer: the level check passes, the group check passes, or either one when both are declared.
	 *
	 * @param array<string, mixed> $context
	 */
	protected function legacy_can(int|string|null $user_id, string $slug, array $context): bool
	{
		// Matches the REST gate, which denies an unidentified caller without a lookup.
		if ($user_id === null) {
			return false;
		}

		$level = isset($context['level']) && is_numeric($context['level']) ? (int) $context['level'] : 0;
		$group = $context['group'] ?? null;

		// Same sentinels (level 0, group 'none') and either-axis rule as MGR_Rest_Controller::_remap(): keep in sync.
		if ($level < 1) {
			$level = 0;
		}

		if ($group === 'none') {
			$group = null;
		}

		if ($level === 0 && $group === null) {
			log_message('error', "MGR_Permission_lib: neither a provider nor a group/level fallback resolves '{$slug}' — denied.");

			return false;
		}

		if ($level > 0 && $this->level($user_id) >= $level) {
			return true;
		}

		return $group !== null && (bool) $this->user_group_model()->validate_group($user_id, $group);
	}

	/** The Rest_user_group model, loaded on first use. */
	protected function user_group_model(): MGR_Rest_user_group
	{
		$ci = &get_instance();

		if (!isset($ci->rest_user_group)) {
			$ci->load->model('rest_user_group');
		}

		return $ci->rest_user_group;
	}
}
