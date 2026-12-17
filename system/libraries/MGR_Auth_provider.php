<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * One source of authorization decisions for the MGR_Auth seam.
 *
 * Implementations answer true (allow), false (deny) or null (abstain: this
 * provider says nothing about the slug, so the next one decides).
 */
interface MGR_Auth_provider
{
	/**
	 * Decides whether $user_id holds $slug.
	 *
	 * @param int|string|null      $user_id Identified caller, or null when unidentified.
	 * @param array<string, mixed> $context Extra data the caller passes down; the seam also puts the legacy `group`/`level` here.
	 * @return bool|null True to allow, false to deny, null to abstain.
	 */
	public function decide(int|string|null $user_id, string $slug, array $context = []): ?bool;
}
