<?php

defined('BASEPATH') or exit('No direct script access allowed');

require_once dirname(__FILE__) . '/MGR_Auth_provider.php';

/**
 * Single point where an authorization decision is resolved.
 *
 * Registered providers decide first: a deny from any of them wins over an allow
 * from any other. A slug no provider decides falls back to the group/level axis
 * the caller declared in $context, which is what keeps a project with no
 * provider rows answering exactly as its routes did before RBAC existed.
 */
class MGR_Auth
{
	/** @var array<int, MGR_Auth_provider> Providers in registration order. */
	protected array $providers = [];

	/** Registers one provider at the end of the resolution chain. */
	public function register_provider(MGR_Auth_provider $provider): void
	{
		$this->providers[] = $provider;
	}

	/** Whether any provider is registered; the bootstrap uses it to stay idempotent. */
	public function has_providers(): bool
	{
		return $this->providers !== [];
	}

	/**
	 * Resolves whether $user_id holds $slug.
	 *
	 * @param int|string|null      $user_id Identified caller, or null when unidentified.
	 * @param array<string, mixed> $context Declares the legacy fallback for $slug: `group` (a name or a list of names) and/or `level`.
	 * @return bool
	 */
	public function can($user_id, string $slug, array $context = []): bool
	{
		$granted = false;

		foreach ($this->providers as $provider) {
			try {
				$decision = $provider->decide($user_id, $slug, $context);
			} catch (\Throwable $exception) {
				// Fails closed: a provider that cannot answer must not grant access.
				log_message('error', "MGR_Auth: provider " . get_class($provider) . " failed on '{$slug}' — denied. " . $exception->getMessage());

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
	 * The caller's level, exactly the integer Rest_user_group::get_highest_level() returns.
	 *
	 * @param int|string|null $user_id
	 */
	public function level($user_id): int
	{
		return (int) $this->user_group_model()->get_highest_level($user_id);
	}

	/**
	 * The pre-RBAC answer: the level check passes, the group check passes, or either one when both are declared.
	 *
	 * @param int|string|null      $user_id
	 * @param array<string, mixed> $context
	 */
	protected function legacy_can($user_id, string $slug, array $context): bool
	{
		$level = isset($context['level']) && is_numeric($context['level']) ? (int) $context['level'] : 0;
		$group = $context['group'] ?? null;

		// The REST gate's "no gate on this axis" sentinels: level 0 and group 'none'.
		if ($level < 1) {
			$level = 0;
		}

		if ($group === 'none') {
			$group = null;
		}

		if ($level === 0 && $group === null) {
			log_message('error', "MGR_Auth: neither a provider nor a legacy group/level resolves '{$slug}' — denied.");

			return false;
		}

		if ($level > 0 && $this->level($user_id) >= $level) {
			return true;
		}

		return $group !== null && (bool) $this->user_group_model()->validate_group($user_id, $group);
	}

	/** @return object The Rest_user_group model, loaded on first use. */
	protected function user_group_model(): object
	{
		$ci = &get_instance();

		if (!isset($ci->rest_user_group)) {
			$ci->load->model('rest_user_group');
		}

		return $ci->rest_user_group;
	}
}
