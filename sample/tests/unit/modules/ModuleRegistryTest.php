<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * The module registry against manifests it builds itself: one rule per test, so
 * removing a check from MGR_Module_lib fails a named test rather than a
 * generic one.
 *
 * Fixtures live in a temporary directory registered as an extra module location
 * (Modules::$locations), so nothing here writes inside sample/application.
 */
class ModuleRegistryTest extends CITestCase
{
	/** @var array<string,string> */
	private array $locations = [];

	/** @var array<int,string> */
	private array $fixture_roots = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->load->library('module_lib');
		$this->locations = Modules::$locations;
	}

	protected function tearDown(): void
	{
		Modules::$locations = $this->locations;

		foreach ($this->fixture_roots as $root) {
			$this->remove_tree($root);
		}
		$this->fixture_roots = [];

		foreach (['modules_registry', 'modules_strict', 'modules_enabled'] as $key) {
			$this->config->set_item($key, null);
		}

		parent::tearDown();
	}

	public function test_a_module_without_a_manifest_is_reported(): void
	{
		$module = $this->fixture(manifest: null);

		$report = $this->registry()->verify();

		$this->assertSame(["mgr_fixture: module.json: no manifest file at the module root"], $report['errors']);
	}

	public function test_name_must_equal_the_directory(): void
	{
		$this->fixture(overrides: ['name' => 'another_name']);

		$this->assert_error_mentions("mgr_fixture: name: declares 'another_name' but the directory is 'mgr_fixture'");
	}

	public function test_contract_is_required(): void
	{
		$manifest = $this->manifest();
		unset($manifest['contract']);
		$this->fixture(manifest: $manifest);

		$this->assert_error_mentions('mgr_fixture: contract: required field missing');
	}

	public function test_a_contract_newer_than_the_framework_is_refused(): void
	{
		$this->fixture(overrides: ['contract' => 2]);

		$this->assert_error_mentions('mgr_fixture: contract: declares contract 2, this framework understands 1');
	}

	public function test_version_must_be_semver(): void
	{
		$this->fixture(overrides: ['version' => '1.0']);

		$this->assert_error_mentions('mgr_fixture: version: must be a MAJOR.MINOR.PATCH version');
	}

	public function test_manager_constraint_must_be_satisfied(): void
	{
		$this->fixture(overrides: ['manager' => '^2.5']);

		$this->assert_error_mentions(
			'mgr_fixture: manager: requires \'^2.5\', installed framework is 2.4.0',
			$this->registry(manager_version: '2.4.0')
		);
	}

	public function test_manager_constraint_passes_on_a_matching_version(): void
	{
		$this->fixture(overrides: ['manager' => '^2.5']);

		$this->assertSame([], $this->registry(manager_version: '2.5.3')->verify()['errors']);
	}

	public function test_unknown_fields_are_refused_not_ignored(): void
	{
		$this->fixture(overrides: ['autor' => 'someone']);

		$this->assert_error_mentions('mgr_fixture: autor: unknown field');
	}

	public function test_requires_must_name_an_installed_module(): void
	{
		$this->fixture(overrides: ['requires' => ['nowhere' => '^1.0']]);

		$this->assert_error_mentions('mgr_fixture: requires.nowhere: module is not installed');
	}

	public function test_requires_version_must_be_satisfied(): void
	{
		$this->fixture(name: 'mgr_dependency', overrides: ['version' => '1.2.0']);
		$this->fixture(overrides: ['requires' => ['mgr_dependency' => '^2.0']]);

		$this->assert_error_mentions("mgr_fixture: requires.mgr_dependency: requires '^2.0', mgr_dependency is 1.2.0");
	}

	public function test_a_table_outside_the_declared_prefix_is_reported(): void
	{
		$this->fixture(overrides: ['tables' => ['kyc_']], files: [
			'migrations/default/20260101000000_Other.php' => $this->migration('other_table'),
		]);

		$this->assert_error_mentions("mgr_fixture: tables: migration 20260101000000_Other.php creates 'other_table', outside the declared prefixes: kyc_");
	}

	public function test_a_module_that_creates_tables_must_declare_prefixes(): void
	{
		$this->fixture(files: [
			'migrations/default/20260101000000_Other.php' => $this->migration('other_table'),
		]);

		$this->assert_error_mentions("mgr_fixture: tables: migration 20260101000000_Other.php creates 'other_table' but the module declares no table prefixes");
	}

	public function test_a_declared_port_needs_its_interface(): void
	{
		$this->fixture(overrides: ['provides' => ['matcher' => ['deterministic']]]);

		$this->assert_error_mentions('mgr_fixture: provides.matcher: no interface file contracts/matcher.php nor a file there declaring interface Matcher_port');
	}

	public function test_lint_refuses_a_class_named_like_a_package_alias(): void
	{
		$this->fixture(files: [
			'libraries/Upload_lib.php' => "<?php\n\nclass Upload_lib\n{\n}\n",
		]);

		$this->assert_error_mentions(
			'mgr_fixture: lint: class Upload_lib (libraries/Upload_lib.php) collides with the framework class of the same name in package/libraries/Upload_lib.php',
			lint: true
		);
	}

	public function test_lint_refuses_the_my_and_app_prefixes(): void
	{
		$this->fixture(files: [
			'libraries/MY_Helper.php' => "<?php\n\nclass MY_Helper\n{\n}\n",
		]);

		$this->assert_error_mentions(
			'mgr_fixture: lint: class MY_Helper (libraries/MY_Helper.php) uses the MY_/APP_ prefix reserved for application/core',
			lint: true
		);
	}

	public function test_the_registry_is_off_by_default_and_enforces_nothing(): void
	{
		$this->fixture();

		$registry = $this->registry();

		$this->assertFalse($registry->is_active());
		$this->assertFalse($registry->enabled('mgr_fixture'));
		$this->assertNull($registry->routing_refusal());
		$this->assertSame('unchecked', $registry->all()['mgr_fixture']['status']);
	}

	public function test_enabled_requires_the_module_to_be_listed(): void
	{
		$this->fixture();

		$this->config->set_item('modules_registry', true);
		$this->config->set_item('modules_enabled', []);

		$this->assertFalse($this->registry()->enabled('mgr_fixture'));
	}

	public function test_a_valid_listed_module_is_enabled(): void
	{
		$this->fixture();

		$this->config->set_item('modules_registry', true);
		$this->config->set_item('modules_enabled', ['mgr_fixture' => ['enabled' => true]]);

		$registry = $this->registry();

		$this->assertTrue($registry->enabled('mgr_fixture'));
		$this->assertSame('enabled', $registry->all()['mgr_fixture']['status']);
	}

	public function test_an_invalid_manifest_never_enables_even_if_listed(): void
	{
		$this->fixture(overrides: ['version' => 'not-a-version']);

		$this->config->set_item('modules_registry', true);
		$this->config->set_item('modules_enabled', ['mgr_fixture' => ['enabled' => true]]);

		$registry = $this->registry();

		$this->assertFalse($registry->enabled('mgr_fixture'));
		$this->assertSame('invalid', $registry->all()['mgr_fixture']['status']);
	}

	public function test_a_module_without_a_manifest_is_logged_with_its_reason(): void
	{
		$this->fixture(manifest: null);

		$this->config->set_item('modules_registry', true);
		$this->config->set_item('modules_enabled', ['mgr_fixture' => ['enabled' => true]]);

		$log = new ReflectionProperty(MGR_Module_lib::class, 'refusals');
		$registry = $this->registry();

		$this->assertFalse($registry->enabled('mgr_fixture'));
		$this->assertStringContainsString(
			"module 'mgr_fixture' has no manifest (module.json)",
			$log->getValue($registry)['mgr_fixture']
		);
	}

	public function test_routing_refusal_names_the_module_and_the_reason(): void
	{
		$this->fixture(manifest: null);

		$this->config->set_item('modules_registry', true);
		$this->config->set_item('modules_enabled', ['mgr_fixture' => ['enabled' => true]]);

		$registry = $this->registry();
		$refusal  = $registry->routing_refusal_for('mgr_fixture');

		$this->assertSame('mgr_fixture', $refusal['module']);
		$this->assertSame(404, $refusal['status']);
		$this->assertStringContainsString('has no manifest', $refusal['reason']);
	}

	public function test_strict_turns_the_refusal_into_a_503(): void
	{
		$this->fixture(manifest: null);

		$this->config->set_item('modules_registry', true);
		$this->config->set_item('modules_strict', true);
		$this->config->set_item('modules_enabled', []);

		$this->assertSame(503, $this->registry()->routing_refusal_for('mgr_fixture')['status']);
	}

	public function test_activate_instantiates_the_declared_entrypoint(): void
	{
		$path = $this->fixture(overrides: ['entrypoint' => 'Mgr_fixture_bootstrap'], files: [
			'libraries/Mgr_fixture_bootstrap.php' => $this->marker('Mgr_fixture_bootstrap', 'booted'),
		]);

		$this->config->set_item('modules_registry', true);
		$this->config->set_item('modules_enabled', ['mgr_fixture' => ['enabled' => true]]);

		$this->registry()->activate();

		$this->assertFileExists($path . '/booted', 'The entrypoint of an enabled module must be constructed.');
	}

	public function test_activate_skips_a_module_that_is_not_enabled(): void
	{
		$path = $this->fixture(overrides: ['entrypoint' => 'Mgr_skipped_bootstrap'], files: [
			'libraries/Mgr_skipped_bootstrap.php' => $this->marker('Mgr_skipped_bootstrap', 'booted'),
		]);

		$this->config->set_item('modules_registry', true);
		$this->config->set_item('modules_enabled', []);

		$this->registry()->activate();

		$this->assertFileDoesNotExist($path . '/booted', 'A module that is not enabled must not be constructed.');
	}

	public function test_the_scaffold_and_package_manifests_verify_clean(): void
	{
		$report = $this->registry(manager_version: '2.5.0')->verify(lint: true);

		$this->assertSame([], $report['errors'], 'The shipped manifests must verify without errors.');
	}

	// ---- fixtures ---------------------------------------------------------

	/**
	 * Builds a throwaway module and registers its directory as a module location.
	 *
	 * @param array<string,mixed>|null $manifest null = ship no module.json at all
	 * @param array<string,string>     $overrides manifest fields to replace
	 * @param array<string,string>     $files     relative path => file contents
	 * @return string the module directory
	 */
	private function fixture(?array $manifest = [], array $overrides = [], array $files = [], string $name = 'mgr_fixture'): string
	{
		$root = sys_get_temp_dir() . '/mgr-modules-' . getmypid() . '-' . bin2hex(random_bytes(4));
		$this->assertTrue(mkdir($root . '/' . $name, 0777, true));

		if ($manifest !== null) {
			$payload = array_merge($manifest ?: $this->manifest($name), $overrides);
			file_put_contents($root . '/' . $name . '/module.json', json_encode($payload, JSON_PRETTY_PRINT));
		}

		foreach ($files as $path => $contents) {
			$target = $root . '/' . $name . '/' . $path;
			if (!is_dir(dirname($target))) {
				mkdir(dirname($target), 0777, true);
			}
			file_put_contents($target, $contents);
		}

		$this->fixture_roots[]            = $root;
		Modules::$locations[$root . '/'] = '../fixtures/';

		return $root . '/' . $name;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function manifest(string $name = 'mgr_fixture'): array
	{
		return [
			'name'        => $name,
			'contract'    => 1,
			'version'     => '1.0.0',
			'manager'     => '^2.5',
			'title'       => 'Fixture module',
			'description' => 'A module the suite builds to exercise one rule at a time.',
			'license'     => 'MIT',
		];
	}

	private function migration(string $table): string
	{
		return "<?php\n\nclass Migration_Other extends MGR_Migration_builder\n{\n	public function up()\n	{\n		\$this->dbforge->create_table('{$table}');\n	}\n}\n";
	}

	/**
	 * An entrypoint that leaves a file behind, so the test can see it was built
	 * without referencing a class that only exists at runtime.
	 */
	private function marker(string $class, string $filename): string
	{
		return "<?php\n\nclass {$class}\n{\n	public function __construct()\n	{\n		file_put_contents(dirname(__DIR__) . '/{$filename}', 'booted');\n	}\n}\n";
	}

	private function registry(?string $manager_version = '2.5.1'): MGR_Module_lib
	{
		$registry = new MGR_Module_lib();
		if ($manager_version !== null) {
			$registry->set_manager_version($manager_version);
		}

		return $registry;
	}

	private function assert_error_mentions(string $expected, ?MGR_Module_lib $registry = null, bool $lint = false): void
	{
		$errors = ($registry ?? $this->registry())->verify(lint: $lint)['errors'];

		$matching = array_values(array_filter($errors, fn (string $error) => str_contains($error, $expected)));
		$this->assertNotSame([], $matching, 'No error mentions: ' . $expected . PHP_EOL . implode(PHP_EOL, $errors));
	}

	private function remove_tree(string $root): void
	{
		if (!is_dir($root)) {
			return;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ($iterator as $entry) {
			$entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
		}
		rmdir($root);
	}
}
