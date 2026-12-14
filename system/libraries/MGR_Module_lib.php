<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Module registry: reads the `module.json` manifest of every module in the
 * configured module locations, validates it and decides which modules are
 * enabled.
 *
 * Off by default (`modules_registry`), and while it is off nothing here
 * changes routing or migrations. Settings resolve last-wins: the package's
 * `config/lib_module.php`, then the project's `config/modules.php`, then the
 * root-level items `modules_registry`, `modules_strict` and `modules_enabled`
 * (`set_item()`) — the seam a test or a bootstrap uses to flip the switch
 * without editing files.
 */
class MGR_Module_lib
{
	/** Manifest contract this framework understands. */
	public const CONTRACT = 1;

	/** @var array<int,string> */
	public const REQUIRED_FIELDS = ['name', 'contract', 'version', 'manager', 'title', 'description', 'license'];

	/** @var array<int,string> */
	public const OPTIONAL_FIELDS = ['requires', 'provides', 'tables', 'entrypoint'];

	/**
	 * A first-party module ships with the framework, so its `version` is the
	 * framework's and `manager` comes from the release tag: neither is declared.
	 *
	 * @var array<int,string>
	 */
	public const FIRST_PARTY_REQUIRED_FIELDS = ['name', 'contract', 'title', 'description', 'license'];

	protected const NAME_PATTERN      = '/^[a-z][a-z0-9_]{1,40}$/';
	protected const SEMVER_PATTERN    = '/^\d+\.\d+\.\d+$/';
	protected const CONSTRAINT_PATTERN = '/^(?:[~^]|[<>]=?|=)?\d+(?:\.\d+){0,2}(?:\.\*)?$/';
	protected const CLASS_NAME_PATTERN = '/^[A-Z][A-Za-z0-9_]*$/';
	protected const TITLE_LIMIT       = 60;
	protected const DESCRIPTION_LIMIT = 160;

	/** @var CI_Controller */
	protected $CI;

	/** @var array{modules:array<string,mixed>,modules_registry:bool,modules_strict:bool} */
	protected array $settings;

	/**
	 * Discovered modules, keyed by directory name.
	 *
	 * @var array<string,array{name:string,path:string,location:string,manifest:?array,errors:array<int,string>,warnings:array<int,string>}>|null
	 */
	protected ?array $modules = null;

	protected ?string $manager_version = null;
	protected bool $manager_version_resolved = false;

	/** @var array<string,string> module => reason, so a refusal is logged once */
	protected array $refusals = [];

	/** @var array<string,string>|null framework class => file, for the isolation lint */
	protected ?array $framework_classes = null;

	public function __construct()
	{
		$this->CI       = &get_instance();
		$this->settings = $this->_load_settings();
	}

	/** True when the registry is switched on. Off is the shipped default. */
	public function is_active(): bool
	{
		return $this->settings['modules_registry'] === true;
	}

	/** True when a refused module aborts the request with a 503 instead of a 404. */
	public function is_strict(): bool
	{
		return $this->settings['modules_strict'] === true;
	}

	/**
	 * Pins the framework version the `manager` field is checked against.
	 * Without it the version comes from MGR_VERSION or composer's installed
	 * package metadata; when neither yields a stable release the check reports
	 * itself as unverifiable instead of failing a module.
	 */
	public function set_manager_version(string $version): void
	{
		$this->manager_version          = $version;
		$this->manager_version_resolved = true;
	}

	/**
	 * A module is enabled only when the registry is on, the module is listed in
	 * the project's config and its manifest is valid.
	 */
	public function enabled(string $module): bool
	{
		if (!$this->is_active()) {
			return false;
		}

		return $this->_refusal_reason($module) === null;
	}

	/**
	 * Every module found in the module locations, listed or not.
	 *
	 * @return array<string,array{name:string,version:?string,contract:?int,path:string,status:string,first_party:bool}>
	 *   status: enabled | disabled | invalid | unchecked (registry off)
	 */
	public function all(): array
	{
		$modules = [];
		foreach ($this->_discover() as $name => $module) {
			$manifest       = $module['manifest'] ?? [];
			$modules[$name] = [
				'name'        => $name,
				'version'     => $this->_declared_version($module),
				'contract'    => is_int($manifest['contract'] ?? null) ? $manifest['contract'] : null,
				'path'        => $module['path'],
				'status'      => $this->_status($name, $module),
				'first_party' => $this->_is_first_party($module['location']),
			];
		}

		return $modules;
	}

	/**
	 * Validates every manifest, plus the optional static lint.
	 *
	 * @param bool        $lint   run the class-name isolation lint as well
	 * @param string|null $module restrict the report to one module
	 * @return array{errors:array<int,string>,warnings:array<int,string>} one line
	 *   per problem, formatted `<module>: <field>: <reason>`
	 */
	public function verify(bool $lint = false, ?string $module = null): array
	{
		$errors   = [];
		$warnings = [];

		foreach ($this->_discover() as $name => $entry) {
			if ($module !== null && $name !== $module) {
				continue;
			}

			$errors   = [...$errors, ...$entry['errors']];
			$warnings = [...$warnings, ...$entry['warnings']];

			if ($lint && $entry['manifest'] !== null) {
				$errors = [...$errors, ...$this->_lint_classes($entry)];
			}
		}

		return ['errors' => $errors, 'warnings' => $warnings];
	}

	/**
	 * Instantiates the `entrypoint` of every enabled module once. A module that
	 * declares one but ships no such class is logged and skipped.
	 */
	public function activate(): void
	{
		foreach ($this->_discover() as $name => $module) {
			$entrypoint = $module['manifest']['entrypoint'] ?? null;
			if (!is_string($entrypoint) || !$this->enabled($name)) {
				continue;
			}

			$file = $module['path'] . '/libraries/' . $entrypoint . '.php';
			if (!is_file($file)) {
				log_message('error', "MGR_Module_lib: module '{$name}' declares entrypoint '{$entrypoint}' but {$file} does not exist.");
				continue;
			}

			require_once $file;
			if (!class_exists($entrypoint, false)) {
				log_message('error', "MGR_Module_lib: module '{$name}' entrypoint file {$file} declares no class '{$entrypoint}'.");
				continue;
			}

			new $entrypoint();
		}
	}

	/**
	 * The module the current request was routed into, or null for an
	 * application-level controller. This is the module MX already resolved, not
	 * a guess from the URI segments.
	 */
	public function requested_module(): ?string
	{
		$router = $this->CI->router ?? null;
		if ($router === null || !method_exists($router, 'fetch_module')) {
			return null;
		}

		$module = $router->fetch_module();

		return is_string($module) && $module !== '' ? $module : null;
	}

	/**
	 * The refusal for the current request, null when there is nothing to refuse.
	 * A 404 is the documented answer to "this module is not enabled"; `strict`
	 * turns it into a 503 so a broken install never serves.
	 *
	 * @return array{module:string,status:int,reason:string}|null
	 */
	public function routing_refusal(): ?array
	{
		if (!$this->is_active()) {
			return null;
		}

		$module = $this->requested_module();

		return $module === null ? null : $this->routing_refusal_for($module);
	}

	/**
	 * The refusal a request routed into `$module` gets, null when it may serve.
	 *
	 * @return array{module:string,status:int,reason:string}|null
	 */
	public function routing_refusal_for(string $module): ?array
	{
		if (!$this->is_active() || $this->enabled($module)) {
			return null;
		}

		return [
			'module' => $module,
			'status' => $this->is_strict() ? 503 : 404,
			'reason' => $this->_refusal_reason($module) ?? 'not enabled',
		];
	}

	// ---- Internals --------------------------------------------------------

	/**
	 * Framework defaults, then project policy, then a root-level override.
	 *
	 * @return array{modules:array<string,mixed>,modules_registry:bool,modules_strict:bool}
	 */
	protected function _load_settings(): array
	{
		$settings = ['modules' => [], 'modules_registry' => false, 'modules_strict' => false];

		foreach (['lib_module', 'modules'] as $file) {
			$this->CI->config->load($file, true, true);
			foreach (array_keys($settings) as $key) {
				$value = $this->CI->config->item($key, $file);
				if ($value !== null) {
					$settings[$key] = $value;
				}
			}
		}

		foreach (['modules_registry', 'modules_strict', 'modules_enabled'] as $key) {
			$override = $this->CI->config->item($key);
			if ($override === null) {
				continue;
			}

			$settings[$key === 'modules_enabled' ? 'modules' : $key] = $override;
		}

		$settings['modules_registry'] = $settings['modules_registry'] === true;
		$settings['modules_strict']   = $settings['modules_strict'] === true;
		$settings['modules']          = is_array($settings['modules']) ? $settings['modules'] : [];

		return $settings;
	}

	/**
	 * The module locations MX knows about, absolute and with a trailing slash.
	 *
	 * The framework's own locations are always added: `modules verify` is a
	 * build gate, so it has to see `modules/` even in a project that never
	 * registers the bootstrap hook.
	 *
	 * @return array<int,string>
	 */
	protected function _locations(): array
	{
		$locations   = [];
		$first_party = [];

		if (class_exists('Modules') && !empty(Modules::$locations)) {
			foreach (array_keys(Modules::$locations) as $location) {
				$locations[] = rtrim($location, '/') . '/';
			}
		}

		$configured = $this->CI->config->item('modules_locations');
		if (is_array($configured)) {
			foreach (array_keys($configured) as $location) {
				$locations[] = rtrim($location, '/') . '/';
			}
		}

		foreach ($this->_first_party_locations() as $location) {
			if (is_dir($location)) {
				$first_party[] = $location;
			}
		}

		return array_values(array_unique($this->_order_locations($locations, $first_party)));
	}

	/**
	 * First-party locations sit right after the application's own `modules/`, so
	 * the registry resolves a name exactly as the router does: the project can
	 * shadow a first-party module, and a first-party module shadows the package.
	 *
	 * @param array<int,string> $locations
	 * @param array<int,string> $first_party
	 * @return array<int,string>
	 */
	protected function _order_locations(array $locations, array $first_party): array
	{
		$after   = rtrim(APPPATH, '/') . '/modules/';
		$ordered = [];

		foreach ($locations as $location) {
			$ordered[] = $location;
			if ($location === $after) {
				$ordered = [...$ordered, ...$first_party];
				$after   = '';
			}
		}

		return $after === '' ? $ordered : [...$locations, ...$first_party];
	}

	/**
	 * The locations that ship with the framework: the repository's root
	 * `modules/` (the package's `modules/` once installed) and the package's
	 * own `system/package/modules/`.
	 *
	 * @return array<int,string>
	 */
	protected function _first_party_locations(): array
	{
		return [
			dirname(rtrim(MGRPATH, '/')) . '/modules/',
			rtrim(MGRPATH, '/') . '/package/modules/',
		];
	}

	/**
	 * Whether a location is one of the framework's own, where `version` and
	 * `manager` come from the release instead of the manifest.
	 */
	protected function _is_first_party(string $location): bool
	{
		return in_array(rtrim($location, '/') . '/', $this->_first_party_locations(), true);
	}


	/**
	 * Reads every manifest, then validates the set. First location wins,
	 * matching MX: an application-level module shadows a package module of the
	 * same name. Parsing finishes before validation so `requires` can see the
	 * whole set.
	 *
	 * @return array<string,array{name:string,path:string,location:string,manifest:?array,errors:array<int,string>,warnings:array<int,string>}>
	 */
	protected function _discover(): array
	{
		if ($this->modules !== null) {
			return $this->modules;
		}

		$this->modules = [];
		foreach ($this->_locations() as $location) {
			foreach (glob($location . '*', GLOB_ONLYDIR) ?: [] as $directory) {
				$directory = rtrim($directory, '/');
				$name      = basename($directory);
				if (isset($this->modules[$name])) {
					continue;
				}

				$this->modules[$name] = $this->_parse($name, $directory, $location);
			}
		}

		ksort($this->modules);

		foreach (array_keys($this->modules) as $name) {
			if ($this->modules[$name]['manifest'] === null) {
				continue;
			}

			[$this->modules[$name]['errors'], $this->modules[$name]['warnings']] = $this->_validate($this->modules[$name]);
		}

		return $this->modules;
	}

	/**
	 * @return array{name:string,path:string,location:string,manifest:?array,errors:array<int,string>,warnings:array<int,string>}
	 */
	protected function _parse(string $name, string $directory, string $location): array
	{
		$module = [
			'name'     => $name,
			'path'     => $directory,
			'location' => $location,
			'manifest' => null,
			'errors'   => [],
			'warnings' => [],
		];

		$file = $directory . '/module.json';
		if (!is_file($file)) {
			$module['errors'][] = $this->_error($name, 'module.json', 'no manifest file at the module root');

			return $module;
		}

		$decoded = json_decode((string) file_get_contents($file), true);
		if (json_last_error() !== JSON_ERROR_NONE) {
			$module['errors'][] = $this->_error($name, 'module.json', 'invalid JSON: ' . json_last_error_msg());

			return $module;
		}

		if (!is_array($decoded) || array_is_list($decoded)) {
			$module['errors'][] = $this->_error($name, 'module.json', 'the manifest must be a JSON object');

			return $module;
		}

		$module['manifest'] = $decoded;

		return $module;
	}

	/**
	 * Schema plus rules R2, R4 and R5 for one manifest. A first-party module is
	 * held to the shorter field list: `version` and `manager` ship with the
	 * framework release instead.
	 *
	 * @param array{name:string,path:string,location:string,manifest:?array} $module
	 * @return array{0:array<int,string>,1:array<int,string>} errors, warnings
	 */
	protected function _validate(array $module): array
	{
		$name     = $module['name'];
		$path     = $module['path'];
		$manifest = $module['manifest'] ?? [];
		$errors   = [];
		$warnings = [];

		foreach (array_keys($manifest) as $field) {
			if (!in_array($field, [...self::REQUIRED_FIELDS, ...self::OPTIONAL_FIELDS], true)) {
				$errors[] = $this->_error($name, (string) $field, 'unknown field; v1 accepts only ' . implode(', ', [...self::REQUIRED_FIELDS, ...self::OPTIONAL_FIELDS]));
			}
		}

		$required = $this->_is_first_party($module['location'])
			? self::FIRST_PARTY_REQUIRED_FIELDS
			: self::REQUIRED_FIELDS;

		foreach ($required as $field) {
			if (!array_key_exists($field, $manifest)) {
				$errors[] = $this->_error($name, $field, 'required field missing');
			}
		}

		return [
			[
				...$errors,
				...$this->_validate_identity($name, $manifest),
				...$this->_validate_versions($name, $manifest, $warnings),
				...$this->_validate_requires($name, $manifest, $warnings),
				...$this->_validate_tables($name, $path, $manifest),
				...$this->_validate_provides($name, $path, $manifest),
				...$this->_validate_entrypoint($name, $path, $manifest),
			],
			$warnings,
		];
	}

	/**
	 * `name` (identity and directory match), `title`, `description`, `license`.
	 *
	 * @param array<string,mixed> $manifest
	 * @return array<int,string>
	 */
	protected function _validate_identity(string $name, array $manifest): array
	{
		$errors = [];

		if (array_key_exists('name', $manifest)) {
			$declared = $manifest['name'];
			if (!is_string($declared) || preg_match(self::NAME_PATTERN, $declared) !== 1) {
				$errors[] = $this->_error($name, 'name', 'must match [a-z][a-z0-9_]{1,40}');
			} elseif ($declared !== $name) {
				$errors[] = $this->_error($name, 'name', "declares '{$declared}' but the directory is '{$name}'");
			}
		}

		$title = $manifest['title'] ?? null;
		if ($title !== null && (!is_string($title) || $title === '' || mb_strlen($title) > self::TITLE_LIMIT)) {
			$errors[] = $this->_error($name, 'title', 'must be a non-empty string of at most ' . self::TITLE_LIMIT . ' characters');
		}

		$description = $manifest['description'] ?? null;
		if ($description !== null && (!is_string($description) || $description === '' || mb_strlen($description) > self::DESCRIPTION_LIMIT)) {
			$errors[] = $this->_error($name, 'description', 'must be a non-empty string of at most ' . self::DESCRIPTION_LIMIT . ' characters');
		}

		$license = $manifest['license'] ?? null;
		if ($license !== null && (!is_string($license) || preg_match('/^[A-Za-z0-9.()+-]+$/', $license) !== 1)) {
			$errors[] = $this->_error($name, 'license', 'must be an SPDX identifier, for example MIT or Apache-2.0');
		}

		return $errors;
	}

	/**
	 * Rule R2: `contract` understood, `version` semver, `manager` satisfied.
	 *
	 * @param array<string,mixed> $manifest
	 * @param array<int,string>   $warnings
	 * @return array<int,string>
	 */
	protected function _validate_versions(string $name, array $manifest, array &$warnings): array
	{
		$errors = [];

		if (array_key_exists('contract', $manifest)) {
			$contract = $manifest['contract'];
			if (!is_int($contract)) {
				$errors[] = $this->_error($name, 'contract', 'must be an integer');
			} elseif ($contract > self::CONTRACT) {
				$errors[] = $this->_error($name, 'contract', "declares contract {$contract}, this framework understands " . self::CONTRACT);
			} elseif ($contract < 1) {
				$errors[] = $this->_error($name, 'contract', 'must be 1 or greater');
			}
		}

		$version = $manifest['version'] ?? null;
		if ($version !== null && (!is_string($version) || preg_match(self::SEMVER_PATTERN, $version) !== 1)) {
			$errors[] = $this->_error($name, 'version', 'must be a MAJOR.MINOR.PATCH version');
		}

		$constraint = $manifest['manager'] ?? null;
		if ($constraint === null) {
			return $errors;
		}

		if (!is_string($constraint) || $constraint === '') {
			return [...$errors, $this->_error($name, 'manager', 'must be a version constraint string, for example ^2.5')];
		}

		if ($this->_satisfies('0.0.0', $constraint) === null) {
			return [...$errors, $this->_error($name, 'manager', "unreadable version constraint '{$constraint}'")];
		}

		$installed = $this->_manager_version();
		if ($installed === null) {
			$warnings[] = $this->_error($name, 'manager', "not checked: the installed framework version is unknown, the constraint is '{$constraint}'");

			return $errors;
		}

		if ($this->_satisfies($installed, $constraint) !== true) {
			$errors[] = $this->_error($name, 'manager', "requires '{$constraint}', installed framework is {$installed}");
		}

		return $errors;
	}

	/**
	 * `requires`: the module exists and its declared version satisfies. A
	 * first-party dependency has no version of its own, so the framework's
	 * release answers the constraint.
	 *
	 * @param array<string,mixed> $manifest
	 * @param array<int,string>   $warnings
	 * @return array<int,string>
	 */
	protected function _validate_requires(string $name, array $manifest, array &$warnings): array
	{
		$requires = $manifest['requires'] ?? null;
		if ($requires === null) {
			return [];
		}

		if (!is_array($requires) || ($requires !== [] && array_is_list($requires))) {
			return [$this->_error($name, 'requires', 'must be an object of module => version constraint')];
		}

		$errors  = [];
		$modules = $this->_discover();
		foreach ($requires as $required => $constraint) {
			$required = (string) $required;
			if (!isset($modules[$required])) {
				$errors[] = $this->_error($name, 'requires.' . $required, 'module is not installed');

				continue;
			}

			$required_version = $this->_declared_version($modules[$required]);
			if ($required_version === null) {
				if ($this->_is_first_party($modules[$required]['location'])) {
					$warnings[] = $this->_error($name, 'requires.' . $required, "not checked: '{$required}' is first-party and the installed framework version is unknown");
				} else {
					$errors[] = $this->_error($name, 'requires.' . $required, "module '{$required}' declares no usable version");
				}

				continue;
			}

			if (!is_string($constraint) || $this->_satisfies($required_version, $constraint) === null) {
				$errors[] = $this->_error($name, 'requires.' . $required, 'unreadable version constraint ' . json_encode($constraint));

				continue;
			}

			if ($this->_satisfies($required_version, $constraint) !== true) {
				$errors[] = $this->_error($name, 'requires.' . $required, "requires '{$constraint}', {$required} is {$required_version}");
			}
		}

		return $errors;
	}

	/**
	 * Rule R4: every table the module's migrations create falls inside a
	 * declared prefix.
	 *
	 * @param array<string,mixed> $manifest
	 * @return array<int,string>
	 */
	protected function _validate_tables(string $name, string $path, array $manifest): array
	{
		$prefixes = $manifest['tables'] ?? null;
		if ($prefixes !== null && (!is_array($prefixes) || !array_is_list($prefixes) || array_filter($prefixes, fn ($prefix) => !is_string($prefix) || $prefix === '') !== [])) {
			return [$this->_error($name, 'tables', 'must be a list of table-name prefixes, for example ["kyc_"]')];
		}

		$prefixes = $prefixes ?? [];
		$errors   = [];

		foreach ($this->_migration_tables($path) as $file => $table) {
			if ($prefixes === []) {
				$errors[] = $this->_error($name, 'tables', "migration {$file} creates '{$table}' but the module declares no table prefixes");

				continue;
			}

			$covered = false;
			foreach ($prefixes as $prefix) {
				if (str_starts_with($table, $prefix)) {
					$covered = true;
					break;
				}
			}

			if (!$covered) {
				$errors[] = $this->_error($name, 'tables', "migration {$file} creates '{$table}', outside the declared prefixes: " . implode(', ', $prefixes));
			}
		}

		return $errors;
	}

	/**
	 * Rule R5: a declared port ships its interface under `contracts/`.
	 *
	 * @param array<string,mixed> $manifest
	 * @return array<int,string>
	 */
	protected function _validate_provides(string $name, string $path, array $manifest): array
	{
		$provides = $manifest['provides'] ?? null;
		if ($provides === null) {
			return [];
		}

		if (!is_array($provides) || ($provides !== [] && array_is_list($provides))) {
			return [$this->_error($name, 'provides', 'must be an object of port => [connection ids]')];
		}

		$errors = [];
		foreach ($provides as $port => $ids) {
			$port = (string) $port;
			if (preg_match(self::NAME_PATTERN, $port) !== 1) {
				$errors[] = $this->_error($name, 'provides', "port '{$port}' must match [a-z][a-z0-9_]{1,40}");

				continue;
			}

			if (!is_array($ids) || !array_is_list($ids) || array_filter($ids, fn ($id) => !is_string($id) || $id === '') !== []) {
				$errors[] = $this->_error($name, 'provides.' . $port, 'must be a list of connection ids');

				continue;
			}

			if (!$this->_ships_port_interface($path, $port)) {
				$errors[] = $this->_error($name, 'provides.' . $port, "no interface file contracts/{$port}.php nor a file there declaring interface " . ucfirst($port) . '_port');
			}
		}

		return $errors;
	}

	/**
	 * Whether the module ships the interface of a port: `contracts/{port}.php`
	 * by convention, or any file there declaring `interface {Port}_port`, the
	 * shape a module written before this contract already uses.
	 */
	protected function _ships_port_interface(string $path, string $port): bool
	{
		if (is_file($path . '/contracts/' . $port . '.php')) {
			return true;
		}

		$pattern = '/^\s*interface\s+' . preg_quote(ucfirst($port) . '_port', '/') . '\b/m';
		foreach (glob($path . '/contracts/*.php') ?: [] as $file) {
			if (preg_match($pattern, (string) file_get_contents($file)) === 1) {
				return true;
			}
		}

		return false;
	}

	/**
	 * `entrypoint` must name a class the registry can load from `libraries/`.
	 *
	 * @param array<string,mixed> $manifest
	 * @return array<int,string>
	 */
	protected function _validate_entrypoint(string $name, string $path, array $manifest): array
	{
		$entrypoint = $manifest['entrypoint'] ?? null;
		if ($entrypoint === null) {
			return [];
		}

		if (!is_string($entrypoint) || preg_match(self::CLASS_NAME_PATTERN, $entrypoint) !== 1) {
			return [$this->_error($name, 'entrypoint', 'must be a bare class name without a namespace, for example Module_bootstrap')];
		}

		if (!is_file($path . '/libraries/' . $entrypoint . '.php')) {
			return [$this->_error($name, 'entrypoint', "no class file libraries/{$entrypoint}.php")];
		}

		return [];
	}

	/**
	 * Rule R3's mechanical half: a module publishes no class that collides with
	 * a framework class, and none under the MY_/APP_ prefixes reserved for the
	 * application's own core shims.
	 *
	 * @param array{name:string,path:string} $module
	 * @return array<int,string>
	 */
	protected function _lint_classes(array $module): array
	{
		$errors   = [];
		$reserved = $this->_framework_classes();

		foreach ($this->_class_declarations($module['path']) as $class => $file) {
			$relative = ltrim(substr($file, strlen($module['path'])), '/');

			if (preg_match('/^(MY|APP)_/', $class) === 1) {
				$errors[] = $this->_error($module['name'], 'lint', "class {$class} ({$relative}) uses the MY_/APP_ prefix reserved for application/core");

				continue;
			}

			if (isset($reserved[$class])) {
				$errors[] = $this->_error($module['name'], 'lint', "class {$class} ({$relative}) collides with the framework class of the same name in " . $reserved[$class]);
			}
		}

		return $errors;
	}

	/**
	 * Class names the framework itself declares: the ones a module may not reuse.
	 *
	 * @return array<string,string> class => file, relative to MGRPATH
	 */
	protected function _framework_classes(): array
	{
		if ($this->framework_classes !== null) {
			return $this->framework_classes;
		}

		$this->framework_classes = [];
		$directories             = ['core/', 'libraries/', 'models/', 'package/libraries/', 'package/models/', 'third_party/'];

		foreach ($directories as $directory) {
			foreach ($this->_class_declarations(MGRPATH . $directory) as $class => $file) {
				$this->framework_classes[$class] ??= ltrim(substr($file, strlen(MGRPATH)), '/');
			}
		}

		return $this->framework_classes;
	}

	/**
	 * `class`/`interface`/`trait` declarations under a directory, recursively.
	 *
	 * @return array<string,string> declared name => absolute file
	 */
	protected function _class_declarations(string $directory): array
	{
		if (!is_dir($directory)) {
			return [];
		}

		$declarations = [];
		$iterator     = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			if (!$file->isFile() || $file->getExtension() !== 'php') {
				continue;
			}

			$source = (string) file_get_contents($file->getPathname());
			if (preg_match_all('/^\s*(?:final\s+|abstract\s+)?(?:class|interface|trait)\s+([A-Za-z_][A-Za-z0-9_]*)/m', $source, $matches) === 0) {
				continue;
			}

			foreach ($matches[1] as $class) {
				$declarations[$class] ??= $file->getPathname();
			}
		}

		ksort($declarations);

		return $declarations;
	}

	/**
	 * Tables created by the module's migrations, as `[migration file => table]`.
	 * A regex heuristic, as the contract states: it reads a literal argument or
	 * the file's own `$table_name` property, nothing else.
	 *
	 * @return array<string,string>
	 */
	protected function _migration_tables(string $path): array
	{
		$tables = [];
		foreach (glob($path . '/migrations/*/*.php') ?: [] as $file) {
			$source = (string) file_get_contents($file);
			preg_match('/\$table_name\s*=\s*[\'"]([^\'"]+)[\'"]/', $source, $property);
			preg_match_all('/create_table\(\s*(?:[\'"]([^\'"]+)[\'"]|\$this->table_name)\s*\)/', $source, $matches, PREG_SET_ORDER);

			foreach ($matches as $match) {
				$table = ($match[1] ?? '') !== '' ? $match[1] : ($property[1] ?? '');
				if ($table !== '') {
					$tables[basename($file)] = $table;
				}
			}
		}

		return $tables;
	}

	/**
	 * Why a module is not enabled, null when it is. Logged once per module.
	 */
	protected function _refusal_reason(string $module): ?string
	{
		if (isset($this->refusals[$module])) {
			return $this->refusals[$module];
		}

		$reason = $this->_build_refusal($module);
		if ($reason !== null) {
			$this->refusals[$module] = $reason;
			log_message('error', "MGR_Module_lib: {$reason}");
		}

		return $reason;
	}

	protected function _build_refusal(string $module): ?string
	{
		$discovered = $this->_discover();
		if (!isset($discovered[$module])) {
			return "module '{$module}' is not installed in any module location";
		}

		$entry = $discovered[$module];
		if ($entry['manifest'] === null) {
			return "module '{$module}' has no manifest (module.json) at {$entry['path']}";
		}

		if ($entry['errors'] !== []) {
			return "module '{$module}' is invalid: " . implode(' | ', $entry['errors']);
		}

		$listing = $this->settings['modules'][$module] ?? null;
		if (!is_array($listing) || ($listing['enabled'] ?? null) !== true) {
			return "module '{$module}' is not enabled in application/config/modules.php";
		}

		return null;
	}

	/**
	 * @param array{manifest:?array,errors:array<int,string>} $module
	 */
	protected function _status(string $name, array $module): string
	{
		if ($module['manifest'] === null || $module['errors'] !== []) {
			return 'invalid';
		}

		if (!$this->is_active()) {
			return 'unchecked';
		}

		return $this->enabled($name) ? 'enabled' : 'disabled';
	}

	/**
	 * The version a module answers to: the one it declares, or the framework's
	 * when it is first-party and declares none — a first-party module has no
	 * release cycle of its own.
	 *
	 * @param array{manifest:?array,location:string} $module
	 */
	protected function _declared_version(array $module): ?string
	{
		$version = $module['manifest']['version'] ?? null;
		if (is_string($version) && preg_match(self::SEMVER_PATTERN, $version) === 1) {
			return $version;
		}

		return $this->_is_first_party($module['location']) ? $this->_manager_version() : null;
	}

	/**
	 * The installed framework version, or null when it is unknown or not a
	 * stable release (a `dev-master` checkout cannot answer a `^2.5` question).
	 */
	protected function _manager_version(): ?string
	{
		if ($this->manager_version_resolved) {
			return $this->manager_version;
		}

		$this->manager_version_resolved = true;

		if (defined('MGR_VERSION') && is_string(MGR_VERSION) && preg_match(self::SEMVER_PATTERN, MGR_VERSION) === 1) {
			$this->manager_version = MGR_VERSION;
		} elseif (class_exists('Composer\InstalledVersions') && Composer\InstalledVersions::isInstalled('ixaya/manager')) {
			$pretty                = Composer\InstalledVersions::getPrettyVersion('ixaya/manager');
			$this->manager_version = is_string($pretty) && preg_match(self::SEMVER_PATTERN, $pretty) === 1 ? $pretty : null;
		}

		return $this->manager_version;
	}

	/**
	 * Whether a version satisfies a constraint. Supports `*`, `^`, `~`, `=`,
	 * `<`, `<=`, `>`, `>=`, `X.Y.*`, `||` for OR and whitespace/comma for AND.
	 *
	 * @return bool|null null when the constraint cannot be read
	 */
	protected function _satisfies(string $version, string $constraint): ?bool
	{
		$constraint = trim($constraint);
		if ($constraint === '' || $constraint === '*') {
			return true;
		}

		foreach (preg_split('/\s*\|\|\s*/', $constraint) ?: [] as $alternative) {
			$matches = true;
			foreach (preg_split('/[\s,]+/', trim($alternative)) ?: [] as $term) {
				if ($term === '') {
					continue;
				}

				$result = $this->_satisfies_term($version, $term);
				if ($result === null) {
					return null;
				}

				$matches = $matches && $result;
			}

			if ($matches) {
				return true;
			}
		}

		return false;
	}

	protected function _satisfies_term(string $version, string $term): ?bool
	{
		if (preg_match(self::CONSTRAINT_PATTERN, $term) !== 1) {
			return null;
		}

		preg_match('/^([~^]|[<>]=?|=)?(\d+(?:\.\d+){0,2})(\.\*)?$/', $term, $parts);
		$operator = $parts[1] ?? '';
		$target   = $parts[2] ?? '';
		$wildcard = $parts[3] ?? '';

		if ($wildcard !== '') {
			return str_starts_with($version, $target . '.');
		}

		$segments = array_map('intval', explode('.', $target));
		$compare  = $this->_compare_versions($version, $this->_pad($segments));

		if ($operator === '' || $operator === '=') {
			if (substr_count($target, '.') < 2) {
				return $this->_satisfies_tilde($version, $segments);
			}

			return $compare === 0;
		}

		// The operator set is the one CONSTRAINT_PATTERN allows, minus the
		// empty/`=` forms handled above; anything else returned null already.
		return match ($operator) {
			'^'  => $this->_satisfies_caret($version, $segments),
			'~'  => $this->_satisfies_tilde($version, $segments),
			'>=' => $compare >= 0,
			'>'  => $compare > 0,
			'<=' => $compare <= 0,
			'<'  => $compare < 0,
		};
	}

	/**
	 * `^X.Y.Z`: >= X.Y.Z below the next significant release; `^0.Y.Z` and
	 * `^0.0.Z` narrow that to the first non-zero segment, as composer does.
	 *
	 * @param array<int,int> $segments
	 */
	protected function _satisfies_caret(string $version, array $segments): bool
	{
		if ($this->_compare_versions($version, $this->_pad($segments)) < 0) {
			return false;
		}

		$index = 0;
		foreach ($segments as $position => $segment) {
			if ($segment !== 0) {
				$index = $position;
				break;
			}
		}

		$upper = $segments;
		$upper[$index]++;
		for ($position = $index + 1; $position < 3; $position++) {
			$upper[$position] = 0;
		}

		return $this->_compare_versions($version, $this->_pad($upper)) < 0;
	}

	/**
	 * `~X.Y.Z` and `~X.Y`: >= the lower bound, below the next minor.
	 *
	 * @param array<int,int> $segments
	 */
	protected function _satisfies_tilde(string $version, array $segments): bool
	{
		if ($this->_compare_versions($version, $this->_pad($segments)) < 0) {
			return false;
		}

		$upper = isset($segments[1])
			? [$segments[0], $segments[1] + 1, 0]
			: [($segments[0] ?? 0) + 1, 0, 0];

		return $this->_compare_versions($version, $this->_pad($upper)) < 0;
	}

	/**
	 * @param array<int,int> $segments
	 */
	protected function _pad(array $segments): string
	{
		$padded = $segments;
		for ($position = count($padded); $position < 3; $position++) {
			$padded[$position] = 0;
		}

		return implode('.', $padded);
	}

	protected function _compare_versions(string $left, string $right): int
	{
		$left_segments  = $this->_segments($left);
		$right_segments = $this->_segments($right);

		for ($position = 0; $position < 3; $position++) {
			$difference = ($left_segments[$position] ?? 0) <=> ($right_segments[$position] ?? 0);
			if ($difference !== 0) {
				return $difference;
			}
		}

		return 0;
	}

	/**
	 * @return array<int,int>
	 */
	protected function _segments(string $version): array
	{
		return array_map('intval', explode('.', $version));
	}

	protected function _error(string $module, string $field, string $reason): string
	{
		return "{$module}: {$field}: {$reason}";
	}
}
