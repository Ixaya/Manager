<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * One source of permission decisions for MGR_Permission_lib.
 *
 * Implementations answer true (allow), false (deny) or null (abstain: this
 * provider says nothing about the slug, so the next one decides).
 */
interface MGR_Permission_provider
{
	/**
	 * Decides whether $user_id holds $slug.
	 *
	 * @param int|string|null      $user_id Identified caller, or null when unidentified.
	 * @param array<string, mixed> $context Extra data the caller passes down; a REST route's `permission` gate puts its `group`/`level` here.
	 * @return bool|null True to allow, false to deny, null to abstain.
	 */
	public function decide(int|string|null $user_id, string $slug, array $context = []): ?bool;
}
