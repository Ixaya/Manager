<?php

defined('BASEPATH') or exit('No direct script access allowed');

class MGR_Bootstrap
{
	/**
	 * `pre_system`: registers the repository's `modules/` directory as a module
	 * location. The router resolves the request when it is constructed, before
	 * `pre_controller` runs, so this is the earliest hook that can add one.
	 */
	public function locations(): void
	{
		$path = dirname(rtrim(MGRPATH, '/')) . '/modules/';
		if (!is_dir($path)) {
			return;
		}

		if (!class_exists('Modules', false)) {
			// MX/Modules.php builds $CFG itself, and Config is not loaded yet.
			class_exists('CI_Config', false) or require_once BASEPATH . 'core/Config.php';
			require_once rtrim(MGRPATH, '/') . '/third_party/MX/Modules.php';
		}

		$offset    = $this->_module_offset($path);
		$after     = rtrim(APPPATH, '/') . '/modules/';
		$locations = [];

		foreach (Modules::$locations as $location => $location_offset) {
			$locations[$location] = $location_offset;
			if (rtrim($location, '/') . '/' === $after) {
				$locations[$path] = $offset;
			}
		}

		$locations[$path]   = $locations[$path] ?? $offset;
		Modules::$locations = $locations;
	}

	/**
	 * A module location's offset is relative to APPPATH/controllers/, the base
	 * MX concatenates with the module's own controllers directory.
	 */
	protected function _module_offset(string $path): string
	{
		$from = explode('/', trim((string) realpath(rtrim(APPPATH, '/') . '/controllers'), '/'));
		$to   = explode('/', trim((string) realpath(rtrim($path, '/')), '/'));

		while ($from !== [] && $to !== [] && $from[0] === $to[0]) {
			array_shift($from);
			array_shift($to);
		}

		return str_repeat('../', count($from)) . implode('/', $to) . '/';
	}

	/**
	 * `pre_controller`: force-loads the MGR libraries before any controller is
	 * built, for the case where a base controller's constructor needs one
	 * before lazy loading could reach it.
	 */
	public function init(): void
	{
		//Example of different kind of imports if load timming doesnt matter
		// foreach (glob(__DIR__ . '/../third_party/core/MX/MX_*.php') as $file) {
		// 	require_once $file;
		// }
		// foreach (glob(__DIR__ . '/../core/MGR_*.php') as $file) {
		// 	require_once $file;
		// }
		foreach (glob(__DIR__ . '/../libraries/MGR_*.php') as $file) {
			// The websocket library implements an amphp interface in its class
			// declaration, so it cannot even be included without that optional
			// integration (composer suggest) installed.
			if (basename($file) === 'MGR_Websocket_lib.php' && !interface_exists('Amp\Websocket\Server\WebsocketClientHandler')) {
				continue;
			}
			require_once $file;
		}
		// foreach (glob(__DIR__ . '/../libraries/*/MGR_*.php') as $file) {
		// 	require_once $file;
		// }


		// $pkg = realpath(__DIR__ . '/../package');

		// $CI = &get_instance();
		// $CI->load->add_package_path($pkg);

		// Modules::$locations[$pkg . '/modules/'] = '../' . APPMGRPATH . 'package/modules/'; // Relative to APPPATH/controllers/
	}

	/**
	 * `post_controller_constructor`: activates the module registry and refuses a
	 * request routed into a module it does not enable. A no-op, beyond loading
	 * the library, while `modules_registry` is off.
	 *
	 * This hook, not `pre_controller`: CodeIgniter calls `pre_controller` before
	 * it builds the controller, so `get_instance()` is still null there and
	 * neither a library nor a config item can be read. This one runs before the
	 * requested method, which is what a refusal needs.
	 */
	public function modules(): void
	{
		$CI = $this->_controller();
		if ($CI === null) {
			log_message('error', 'MGR_Bootstrap: get_instance() is null, so this method needs post_controller_constructor; init() is the pre_controller one.');

			return;
		}

		$CI->load->library('module_lib');

		if (!$CI->module_lib->is_active()) {
			return;
		}

		$CI->module_lib->activate();

		$refusal = $CI->module_lib->routing_refusal();
		if ($refusal === null) {
			return;
		}

		if ($refusal['status'] === 503) {
			show_error('Module unavailable.', 503);
		}

		show_404();
	}

	/**
	 * The super-object, or null when the hook runs before the controller exists.
	 * get_instance() is typed non-null but returns null on `pre_controller`.
	 */
	protected function _controller(): ?CI_Controller
	{
		return get_instance();
	}
}
