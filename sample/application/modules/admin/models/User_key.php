<?php

defined('BASEPATH') or exit('No direct script access allowed');

class User_key extends MY_Model
{
	/**
	 * Counts one user's API keys by state; a key is inactive while its level or activated is 0.
	 *
	 * @return ?array{active: int, inactive: int} Null on a failed query.
	 */
	public function count_by_user(int $user_id): ?array
	{
		$keys = $this->get_all(fields: 'level,activated', where: ['user_id' => $user_id]);
		if ($keys === null) {
			return null;
		}

		$inactive = 0;
		foreach ($keys as $key) {
			// a NULL activated counts as active, as key auth reads it
			if ((int) $key['level'] === 0 || ($key['activated'] !== null && (int) $key['activated'] === 0)) {
				$inactive++;
			}
		}

		return ['active' => count($keys) - $inactive, 'inactive' => $inactive];
	}
}
