<?php

defined('BASEPATH') or exit('No direct script access allowed');

require dirname(__FILE__) . "/../third_party/BE/Ion_auth_model.php";

class MGR_Ion_auth_model extends BE_Ion_auth_model
{
	/**
	 * Whether to check user privileges during login to apply different hashing costs
	 *
	 * @var bool
	 */
	protected $useRoleBasedHashing = false;

	/**
	 * When true, force the sessionless path even if a session library is loaded.
	 *
	 * @var bool
	 */
	protected bool $disable_session = false;

	/**
	 * Force (or restore) sessionless auth for this request.
	 *
	 * @param bool $disable Set false to re-enable session use.
	 *
	 * @return void
	 */
	public function disable_session(bool $disable = true): void
	{
		$this->disable_session = $disable;
	}

	/**
	 * Whether sessions are available, honoring an explicit disable_session().
	 *
	 * @return bool
	 */
	public function use_sessions(): bool
	{
		if ($this->disable_session) {
			return false;
		}
		return parent::use_sessions();
	}

	/**
	 * Set the session for a user; also stores extra session keys
	 * when the user row carries one (select it via identityExtraColumns).
	 *
	 * @param \stdClass $user User row from login.
	 *
	 * @return bool
	 */
	public function set_session(\stdClass $user): bool
	{
		// parent returns false in sessionless mode — no extra guard needed
		if (!parent::set_session($user)) {
			return false;
		}

		if (property_exists($user, 'client_id')) {
			if (empty($user->client_id)) {
				$this->session->unset_userdata('client_id');
			} else {
				$this->session->set_userdata('client_id', (int)$user->client_id);
			}
		}

		return true;
	}

	/**
	 * Registers a user. Keys named by register_reserved_columns() are dropped from $additionalData
	 * (logged), so those columns keep the values the model writes; any other users column is stored.
	 *
	 * @return int|string|false The new user's id, or false.
	 */
	public function register(string $identity, string $password, string $email, array $additionalData = [], array $groups = [])
	{
		$reserved = array_intersect_key($additionalData, array_flip($this->register_reserved_columns()));
		if ($reserved !== []) {
			log_message('error', 'MGR_Ion_auth_model: register() dropped reserved columns from $additionalData: ' . json_encode(array_keys($reserved)));
			$additionalData = array_diff_key($additionalData, $reserved);
		}

		return parent::register($identity, $password, $email, $additionalData, $groups);
	}

	/**
	 * Adds a user to groups. An id that is not a valid id or names no group is refused, and a group
	 * the user already holds is skipped, each with a log line; the rest are added.
	 *
	 * @return int The number of groups added.
	 */
	public function add_to_group(array|int $groupIds, int $userId): int
	{
		return parent::add_to_group($this->validate_add_group_ids(is_array($groupIds) ? $groupIds : [$groupIds], $userId), $userId);
	}

	/**
	 * Deletes the user, then their API keys; not atomic, and a key left behind is refused at auth.
	 */
	public function delete_user(int $id): bool
	{
		if (!parent::delete_user($id)) {
			return false;
		}

		$this->load->model('rest_key_model');
		if (!$this->rest_key_model->delete_user_key($id)) {
			log_message('error', "MGR_Ion_auth_model: delete_user({$id}) removed the user but not their API keys.");
		}

		return true;
	}

	/**
	 * Stamps the user's last API call (date and platform code), as update_last_login() stamps a login.
	 *
	 * @return bool Whether the update ran, not whether a row changed.
	 */
	public function update_last_api(int $id, int $platform): bool
	{
		$this->trigger_events('update_last_api');

		$this->trigger_events('extra_where');

		// a column written here belongs in register_reserved_columns()
		return $this->my_db->where('id', $id)->update($this->tables['users'], [
			'last_api_date' => mgr_get_now_date_time_sql_format(),
			'last_api_os' => $platform,
		]);
	}

	/**
	 * Session keys removed on the deactivation recheck, plus the client_id scope.
	 *
	 * @return array<int, string>
	 */
	protected function recheck_session_unset_keys(): array
	{
		return [...parent::recheck_session_unset_keys(), 'client_id'];
	}

	/**
	 * Users columns the model owns, which register() never takes from $additionalData.
	 *
	 * @return array<int, string>
	 */
	protected function register_reserved_columns(): array
	{
		return [
			'id',
			'activation_selector', 'activation_code',
			'forgotten_password_selector', 'forgotten_password_code', 'forgotten_password_time',
			'remember_selector', 'remember_code',
			'last_login', 'last_api_date', 'last_api_os',
		];
	}

	/**
	 *  Retrieve hash parameters - uniform cost for all users to prevent timing-based admin enumeration.
	 *
	 * @param string $identity Identity
	 *
	 * @return array|boolean
	 */
	protected function get_hash_parameters(string $identity = '')
	{
		$identity = $this->useRoleBasedHashing ? $identity : '';

		return parent::get_hash_parameters($identity);
	}

	/**
	 * Select columns for login query to include the extra columns from config
	 *
	 * @return string
	 */
	protected function login_select_columns(): string
	{
		$extraColumns = '';
		if (!empty($this->configAuth->identityExtraColumns)) {
			foreach ($this->configAuth->identityExtraColumns as $column) {
				$this->assert_plain_identifier($column);
			}
			$extraColumns = ', ';
			$extraColumns .= implode(', ', $this->configAuth->identityExtraColumns);
		}

		return parent::login_select_columns() . $extraColumns;
	}

	/**
	 *  Select columns for user group query to include level column for REST controller
	 *
	 * @return string
	 */
	protected function users_groups_select_columns(): string
	{
		$this->assert_plain_identifier($this->tables['groups']);
		return parent::users_groups_select_columns() . ', ' . $this->tables['groups'] . '.level';
	}

	/**
	 * Adds the email check upstream register() lacks; the identity check still runs first.
	 */
	protected function register_conflict(string $identity, string $email): ?string
	{
		return parent::register_conflict($identity, $email)
			?? ($this->value_taken_by_other('email', $email) ? 'account_creation_duplicate_email' : null);
	}

	/**
	 * Identity and email must be free among the OTHER users, so changing only the capitalization of
	 * one's own identity passes on a case-insensitive column.
	 */
	protected function update_conflict(?\stdClass $user, array $data): ?string
	{
		$exclude_id = $user === null ? null : (int)$user->id;

		if (array_key_exists($this->identityColumn, $data)
			&& $this->value_taken_by_other($this->identityColumn, (string)$data[$this->identityColumn], $exclude_id)) {
			return 'account_creation_duplicate_username';
		}

		if (array_key_exists('email', $data) && $this->value_taken_by_other('email', (string)$data['email'], $exclude_id)) {
			return 'account_creation_duplicate_email';
		}

		return null;
	}

	/**
	 * The ids of $group_ids to insert for $user_id: valid, naming a group, not yet held, each once.
	 *
	 * @return array<int, int>
	 */
	private function validate_add_group_ids(array $group_ids, int $user_id): array
	{
		$this->load->helper('manager_helper');

		$valid = [];
		foreach ($group_ids as $group_id) {
			$id = mgr_validate_id($group_id);
			if ($id === null) {
				log_message('error', 'MGR_Ion_auth_model: add_to_group() refused group id ' . json_encode($group_id, JSON_INVALID_UTF8_SUBSTITUTE) . " for user {$user_id}: not a valid id");
				continue;
			}
			$valid[] = $id;
		}

		if ($valid === []) {
			return [];
		}

		$unique = array_values(array_unique($valid));
		// groups are global: no extra_where, so a tenant hook cannot hide an existing group
		$existing = array_map('intval', array_column(
			$this->my_db->select('id')->where_in('id', $unique)->get($this->tables['groups'])->result_array(),
			'id'
		));
		$held = array_map('intval', array_column(
			$this->my_db->select($this->join['groups'])->where($this->join['users'], $user_id)
				->where_in($this->join['groups'], $unique)->get($this->tables['users_groups'])->result_array(),
			$this->join['groups']
		));

		$addable = [];
		foreach ($valid as $id) {
			if (!in_array($id, $existing, true)) {
				log_message('error', "MGR_Ion_auth_model: add_to_group() refused group id {$id} for user {$user_id}: no such group");
				continue;
			}
			if (in_array($id, $held, true) || in_array($id, $addable, true)) {
				log_message('debug', "MGR_Ion_auth_model: add_to_group() skipped group id {$id} for user {$user_id}: already a member");
				continue;
			}
			$addable[] = $id;
		}

		return $addable;
	}

	/**
	 * Whether a user row other than $exclude_id holds $value in $column, under the column's collation.
	 * Fires no hook events: the unique keys are global, so a tenant-scoped extra_where must not narrow it.
	 */
	private function value_taken_by_other(string $column, string $value, ?int $exclude_id = null): bool
	{
		if ($value === '') {
			return false;
		}

		if ($exclude_id !== null) {
			$this->my_db->where('id !=', $exclude_id);
		}

		return $this->my_db->where($column, $value)
			->limit(1)
			->count_all_results($this->tables['users']) > 0;
	}

	/**
	 * Assert a config-sourced SQL identifier is a plain (optionally dotted) name.
	 *
	 * @param string $identifier Column or table name from config.
	 *
	 * @throws InvalidArgumentException When the value is not a plain identifier.
	 */
	private function assert_plain_identifier(string $identifier): void
	{
		if (!function_exists('mgr_is_sql_identifier')) {
			$this->load->helper('manager_db_function');
		}
		if (!mgr_is_sql_identifier($identifier)) {
			throw new InvalidArgumentException(
				"Ion_auth_model: config value '{$identifier}' is not a plain SQL identifier."
			);
		}
	}
}
