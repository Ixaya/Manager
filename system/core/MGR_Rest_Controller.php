<?php

defined('BASEPATH') or exit('No direct script access allowed');

require dirname(__FILE__) . "/../third_party/REST_Controller.php";

class MGR_Rest_Controller extends REST_Controller
{
	/** @var string|null */
	protected $user_id = null;
	/** @var string|null */
	protected $time_zone = null;
	/** @var array<string, array{level?: int, group?: mixed, permission?: string}> */
	protected array $group_methods = [];
	public int $logged_in_level = 0;

	/**
	 * Applies the configured rest_time_zone and, for an identified API user,
	 * loads their profile context. A revoked key is treated as an unknown one.
	 */
	public function __construct()
	{
		parent::__construct();

		$this->time_zone = $this->config->item('rest_time_zone');
		if (!empty($this->time_zone)) {
			mgr_date_default_timezone_set($this->time_zone);
		}

		if (isset($this->_apiuser)) {
			$rejection = $this->api_key_rejection($this->_apiuser);
			if ($rejection !== null) {
				log_message('debug', 'REST key rejected for user_id ' . ($this->_apiuser->user_id ?? 'null') . ": {$rejection}");
				$this->discard_api_user();
			}
		}

		if (isset($this->_apiuser)) {
			$this->process_api_user();
		}
	}

	/**
	 * Why a found key may not identify its caller, or null when it may: suspended (level 0),
	 * deactivated (activated 0; NULL is active), or a user that Ion Auth can't find or is inactive.
	 */
	protected function api_key_rejection(object $key_row): ?string
	{
		// Cast before comparing: drivers return these columns as int or string.
		if (isset($key_row->level) && (int) $key_row->level === 0) {
			return 'key suspended (level 0)';
		}
		if (isset($key_row->activated) && (int) $key_row->activated === 0) {
			return 'key deactivated (activated 0)';
		}

		// Through Ion Auth: its users table, its connection and its extra_where hooks.
		$this->load->model('ion_auth_model');
		$user = $this->ion_auth_model->select('id, active')->user((int) ($key_row->user_id ?? 0))->row();
		if ($user === null) {
			return 'user not found';
		}
		if ((int) $user->active === 0) {
			return 'user inactive';
		}

		return null;
	}

	/**
	 * Drops the identified key so the request continues as with an unknown key: the
	 * invalid-key response where a key is required, anonymous on auth_override 'allow'.
	 */
	protected function discard_api_user(): void
	{
		$this->_apiuser = null;
		$this->rest->key = null;
		$this->rest->level = null;
		$this->rest->user_id = null;

		if ($this->_auth_override !== true) {
			$this->_allow = false;
		}
	}

	/**
	 * Populates the identified caller's context: user_id, last_api_date/os, and logged_in_level.
	 *
	 * @return void
	 */
	protected function process_api_user()
	{
		$this->user_id = $this->_apiuser->user_id;

		$this->load->model('ion_auth_model');
		if (!$this->ion_auth_model->update_last_api((int) $this->user_id, $this->get_platform())) {
			log_message('error', "MGR_Rest_Controller: could not stamp last_api_date for user_id {$this->user_id}.");
		}

		$user_groups = $this->ion_auth_model->get_users_groups($this->user_id)->result();
		foreach ($user_groups as $user_group) {
			$user_group_level = (int) $user_group->level;
			if ($this->logged_in_level < $user_group_level) {
				$this->logged_in_level = $user_group_level;
			}
		}
	}

	/** REST handle from the loader's cache: keys, logging and Models share one session per group. */
	protected function _load_rest_database(): ?object
	{
		if ($this->config->item('rest_enable_keys') || $this->config->item('rest_enable_logging')) {
			return $this->load->database_cache((string) $this->config->item('rest_database_group'));
		}

		return parent::_load_rest_database();
	}

	/** The columns that identify the request's key on an api_log row: its user_key.id, never the key. */
	protected function _log_key_columns(): array
	{
		// Does not call the parent, which writes the key itself. api_key is NOT NULL with no
		// default, so it stays in the array as ''.
		return ['api_key' => '', 'key_id' => $this->_apiuser?->id];
	}

	/** Names api_log never stores a value for: the configured key header, authorization, cookie. Extend with [...parent::_log_protected_floor(), 'name']. */
	protected function _log_protected_floor(): array
	{
		return [(string) $this->config->item('rest_key_name'), 'authorization', 'cookie'];
	}

	/** Replaces the value of every protected parameter name, at any depth and in any case, with '***'. */
	protected function _log_protected_args($args): array
	{
		// Does not call the parent. A union: no layer removes a name another lists. Only methods['*']
		// and the resolved key are read, not the deprecated segment shapes auth_override still reads.
		$controller_method = $this->_resolve_controller_method($this->router->method);

		$names = [
			...$this->_log_protected_floor(),
			...(array) $this->config->item('rest_logs_params_protected'),
			...(array) ($this->methods['*']['log_protect'] ?? []),
			...(array) ($this->methods[$controller_method]['log_protect'] ?? []),
		];

		return $this->_redact_log_args($args, array_map(strtolower(...), $names));
	}

	/** Replaces the value of every string key in $names (lowercase) with '***', walking nested arrays; integer keys are walked, never matched. */
	protected function _redact_log_args(array $args, array $names): array
	{
		// Arrays only: Format::to_array() converts body objects, and headers arrive as strings.
		foreach ($args as $key => $value) {
			if (is_string($key) && in_array(strtolower($key), $names, true)) {
				$args[$key] = '***';
			} elseif (is_array($value)) {
				$args[$key] = $this->_redact_log_args($value, $names);
			}
		}

		return $args;
	}

	/**
	 * Re-sends PHP's current timezone offset to every cached DB handle.
	 *
	 * @deprecated The handle cache owns the session timezone; change it with mgr_date_default_timezone_set().
	 * @param string $offset Ignored.
	 * @return void
	 */
	protected function set_rest_timezone(string $offset)
	{
		$this->load->sync_session_time_zone();
	}

	/**
	 * Finds the auth_override for the request. Later entries win: '*', then the
	 * deprecated methods[<segment>] and methods[<segment>][<verb>] shapes (matched
	 * against the suffix-stripped segment), then methods[<controller method>].
	 */
	protected function _find_auth_override(): ?string
	{
		$controller_method = $this->_resolve_controller_method($this->router->method, segment: $segment);

		$candidates = [
			$this->methods['*']['auth_override'] ?? null,
			$this->methods[$segment]['auth_override'] ?? null,
			$this->methods[$segment][$this->request->method]['auth_override'] ?? null,
			$this->methods[$controller_method]['auth_override'] ?? null,
		];

		$auth_override_found = null;
		foreach ($candidates as $candidate) {
			if (!empty($candidate)) {
				$auth_override_found = $candidate;
			}
		}

		return $auth_override_found;
	}

	/**
	 * Resolves the level/group gate configured for the called action in
	 * $group_methods (falling back to the '*' wildcard), then responds 401
	 * before the action runs if the caller doesn't satisfy it. An entry that
	 * declares `permission` hands that decision to permission_lib instead,
	 * with its own group/level as the fallback.
	 *
	 * level=0, group='none' and permission='none' are the "no gate on this axis" sentinels
	 *
	 * @param string $object_called Base method name being routed to, without the HTTP verb suffix.
	 * @param array  $arguments     Arguments CI will pass to the routed method.
	 * @return void
	 */
	public function _remap($object_called, $arguments = [])
	{
		// Spans the whole body, not just the dispatch: the gate block reaches the DB
		// through validate_group(), and an Error thrown anywhere here escapes the
		// catch (Exception) inside parent::_remap() and would answer with no body.
		try {
			$controller_method = $this->_resolve_controller_method($object_called);

			// Same sentinels (level 0, group 'none') and either-axis rule as MGR_Permission_lib::legacy_can(): keep in sync.
			$level = 0;
			if (isset($this->group_methods[$controller_method]['level'])) {
				$level = $this->group_methods[$controller_method]['level'];
			} elseif (isset($this->group_methods['*']['level'])) {
				$level = $this->group_methods['*']['level'];
			}

			$group = 'none';
			if (isset($this->group_methods[$controller_method]['group'])) {
				$group = $this->group_methods[$controller_method]['group'];
			} elseif (isset($this->group_methods['*']['group'])) {
				$group = $this->group_methods['*']['group'];
			}

			$permission = $this->group_methods[$controller_method]['permission'] ?? null;
			if (!mgr_provided($permission)) {
				$permission = $this->group_methods['*']['permission'] ?? null;
			}

			// After the '*' fallback on purpose: mgr_provided('none') is true, so a method's 'none' never reaches '*'.
			if ($permission === 'none') {
				$permission = null;
			}

			if (mgr_provided($permission)) {
				if (!is_string($permission)) {
					log_message('error', "MGR_Rest_Controller: group_methods permission for '{$controller_method}' is not a string — denied.");
				}

				if (!is_string($permission) || !$this->can_permission($permission, (int) $level, $group)) {
					$this->response(['status' => 0, 'message' => $this->lang->line('text_rest_user_unauthorized')], REST_Controller::HTTP_UNAUTHORIZED);
				}
			} elseif ($level > 0 || $group !== 'none') {
				if ($level > 0 && $group !== 'none') {
					if (!$this->validate_level($level) && !$this->validate_group($group)) {
						$this->response(['status' => 0, 'message' => $this->lang->line('text_rest_user_unauthorized')], REST_Controller::HTTP_UNAUTHORIZED);
					}
				} elseif ($level > 0 && !$this->validate_level($level)) {
					$this->response(['status' => 0, 'message' => $this->lang->line('text_rest_user_level_unauthorized')], REST_Controller::HTTP_UNAUTHORIZED);
				} elseif ($group !== 'none' && !$this->validate_group($group)) {
					$this->response(['status' => 0, 'message' => $this->lang->line('text_rest_user_group_unauthorized')], REST_Controller::HTTP_UNAUTHORIZED);
				}
			}

			parent::_remap($object_called, $arguments);
		} catch (\Throwable $ex) {
			$this->_handle_dispatch_throwable($ex);
		}
	}

	/**
	 * Logs a dispatch failure, then renders it. Rendering exits.
	 *
	 * Logging happens here and not in MGR_Exceptions because the handler CI
	 * registers already logs immediately before rendering — logging there too
	 * would double every development entry. The format matches that handler's
	 * so all failure paths stay one greppable shape.
	 *
	 * @param \Throwable $ex
	 * @return void
	 */
	protected function _handle_dispatch_throwable(\Throwable $ex)
	{
		$_error = &load_class('Exceptions', 'core');
		$_error->log_exception('error', 'Exception: ' . $ex->getMessage(), $ex->getFile(), $ex->getLine());
		$_error->show_exception($ex);
	}

	/**
	 * Lazy-loads $model as $model_name and injects user_id if it's an API_Model.
	 * Both names are server-chosen, never request input.
	 *
	 * @param string $model      Model class/file name to load.
	 * @param string $model_name Property name the loaded model is assigned to.
	 * @return void
	 */
	public function setup_model($model, $model_name)
	{
		if (!isset($this->{$model_name})) {
			$this->load->model($model);
		}

		if (is_a($this->{$model_name}, 'API_Model')) {
			$this->{$model_name}->user_id = $this->user_id;
		}
	}

	/**
	 * Adds os_kind and user_agent keys to $data, read from the request's user agent.
	 *
	 * @param array<string, mixed> &$data Payload to enrich, mutated in place.
	 * @return void
	 */
	public function add_agent_data(&$data)
	{
		$data['os_kind'] = $this->get_platform();
		$data['user_agent'] = $this->agent->agent_string();
	}

	/**
	 * Maps the request's user agent platform to a numeric code.
	 *
	 * @return int 1 = iOS, 2 = Android, 0 = anything else.
	 */
	public function get_platform()
	{
		$this->load->library('user_agent');

		$platform = $this->agent->platform();
		if ($platform == 'iOS') {
			return 1;
		}
		if ($platform == 'Android') {
			return 2;
		}

		return 0;
	}

	/**
	 * Checks the identified caller's $logged_in_level against $level.
	 *
	 * @param int $level Minimum Ion Auth group level required.
	 * @return bool True if the caller's level meets or exceeds $level.
	 */
	public function validate_level($level)
	{
		if ($this->logged_in_level < $level) {
			return false;
		}

		return true;
	}

	/**
	 * Checks whether the identified caller belongs to $group — fails closed, no DB lookup, if unidentified.
	 *
	 * @param string|array $group Group name, or a list of group names to match any of.
	 * @param string|null  $url   When set and validation fails, redirects there instead of returning false.
	 * @return bool
	 */
	public function validate_group($group, $url = null)
	{
		if (!isset($this->user_id)) {
			return false;
		}

		if (!isset($this->rest_user_group)) {
			$this->load->model('rest_user_group');
		}

		return $this->rest_user_group->validate_group($this->user_id, $group, $url);
	}

	/**
	 * Resolves whether the caller (null when unidentified) holds $slug, through
	 * permission_lib. $level and $group are the route's declared gate, which
	 * permission_lib applies only when no provider decides the slug.
	 *
	 * @param mixed $group Group name or list of names, as the route declares it.
	 */
	protected function can_permission(string $slug, int $level, mixed $group): bool
	{
		$ci = &get_instance();
		$ci->load->library('permission_lib');

		/** @var MGR_Permission_lib $permission_lib */
		$permission_lib = $ci->permission_lib;

		return $permission_lib->can($this->user_id, $slug, ['group' => $group, 'level' => $level]);
	}

	/**
	 * Grants access if the caller satisfies $level, $group, or both — pass
	 * null for whichever one isn't gating this check.
	 *
	 * @return bool
	 */
	public function validate_access(string|int|null $level, string|array|null $group)
	{
		if ($level !== null && $this->validate_level($level)) {
			return true;
		}

		if ($group !== null && $this->validate_group($group)) {
			return true;
		}

		return false;
	}

	/**
	 * Reads pagination/search/order query params, applying the given
	 * defaults for anything missing or malformed. `order_by` is only
	 * defaulted when empty — validating it against a column allow-list is
	 * the caller's job, via `mgr_validate_order_by()`/`mgr_build_order_by()`.
	 *
	 * @return array{page: int, limit: int, search: string, order: string, order_by: string}
	 */
	protected function build_list_params(
		string $default_order_by = 'id',
		string $default_order    = 'ASC',
		int    $default_limit    = 10,
	): array {
		$page  = $this->get('page');
		$limit = $this->get('limit');
		$order = strtoupper($this->get('order') ?? '');

		return [
			'page'     => ($page  && is_numeric($page)  && $page  > 0) ? (int)$page : 1,
			'limit'    => ($limit && is_numeric($limit) && $limit > 0) ? (int)$limit : $default_limit,
			'search'   => trim($this->get('search_query') ?? ''),
			'order'    => in_array($order, ['ASC', 'DESC']) ? $order : $default_order,
			'order_by' => trim($this->get('order_by') ?? '') ?: $default_order_by,
		];
	}

	/**
	 * Runs the parent CORS headers, then adds Access-Control-Max-Age (from
	 * config) on preflight requests and a Vary: Origin header.
	 */
	protected function _apply_cors_headers(string $origin, string $method): void
	{
		parent::_apply_cors_headers($origin, $method);

		if ($method == 'options') {
			$cors_max_age = $this->config->item('cors_max_age');
			if ($cors_max_age > 0) {
				header('Access-Control-Max-Age: ' . $cors_max_age);
			}
		}

		header('Vary: Origin');
	}

	/**
	 * Checks to see if we have everything we need to run this library.
	*/
	protected function preflight_checks()
	{
		// Manager is recommended for v8.3 or above
		if (is_php('8.3') === false) {
			throw new Exception('Using PHP v' . PHP_VERSION . ', though PHP v8.3 or greater is required');
		}
	}

	/**
	 * Echoes $object as timestamped, class-tagged JSON — a quick debug trace.
	 *
	 * @return void
	 */
	public function print_log(object $object)
	{
		$timestamp = mgr_get_now_date_time()->format('Y-m-d H:i:s');
		echo(PHP_EOL . $timestamp . '(' . get_called_class() . '): ' . json_encode($object));
	}
}
