<?php

defined('BASEPATH') or exit('No direct script access allowed');

class MGR_Bootstrap
{
	/**
	 * Registers the authorization providers listed in `application/config/auth.php`
	 * (`auth_providers`, class => file) on the MGR_Auth seam. Runs on
	 * post_controller_constructor, before the requested method.
	 */
	public function auth()
	{
		$CI = &get_instance();
		$CI->load->library('auth');
		$CI->load->config('auth', false, true);

		/** @var MGR_Auth $auth */
		$auth = $CI->auth;

		if ($auth->has_providers()) {
			return;
		}

		$config = $CI->config->item('auth_providers') ?? [];

		foreach ((array) $config as $class_name => $file_path) {
			$auth->register_provider($this->make_auth_provider((string) $class_name, (string) $file_path));
		}
	}

	/**
	 * Builds one configured provider, requiring its declared file first.
	 *
	 * @throws InvalidArgumentException When the file is missing or its class is not an MGR_Auth_provider.
	 */
	protected function make_auth_provider(string $class_name, string $file_path): MGR_Auth_provider
	{
		// A security seam: a provider that cannot be built must never be skipped silently.
		if (!is_file($file_path)) {
			throw new InvalidArgumentException("MGR_Bootstrap: auth provider {$class_name} declares a file that does not exist: {$file_path}");
		}

		require_once $file_path;

		$provider = class_exists($class_name, false) ? new $class_name() : null;

		if (!$provider instanceof MGR_Auth_provider) {
			throw new InvalidArgumentException("MGR_Bootstrap: auth provider {$class_name} in {$file_path} must implement MGR_Auth_provider.");
		}

		return $provider;
	}

	//Example of different kind of imports if load timming doesnt matter
	public function init()
	{
		// CI3 is fully bootstrapped here — CI_Model, CI_Controller etc. exist
		// foreach (glob(__DIR__ . '/../third_party/core/MX/MX_*.php') as $file) {
		// 	require_once $file;
		// }
		// foreach (glob(__DIR__ . '/../core/MGR_*.php') as $file) {
		// 	require_once $file;
		// }
		foreach (glob(__DIR__ . '/../libraries/MGR_*.php') as $file) {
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
}
