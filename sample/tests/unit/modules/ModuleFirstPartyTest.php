<?php

defined('BASEPATH') or exit('No direct script access allowed');

// The probe at the bottom of this file extends the implementation, so it has to
// be loaded before this file's class declarations are evaluated.
require_once MGRPATH . 'libraries/MGR_Module_lib.php';

/**
 * A module's origin decides which fields its manifest must declare: a
 * first-party module ships with the framework, so `version` and `manager` come
 * from the release instead of the manifest.
 *
 * The fixtures are built in a temporary directory registered as a module
 * location; whether that location counts as the framework's own is the switch
 * this suite flips, so nothing here writes inside the repository's modules/.
 */
class ModuleFirstPartyTest extends CITestCase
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
		Mgr_first_party_probe_lib::$locations = [];
		Mgr_first_party_probe_lib::$roots = [];
	}

	protected function tearDown(): void
	{
		Modules::$locations = $this->locations;
		Mgr_first_party_probe_lib::$locations = [];
		Mgr_first_party_probe_lib::$roots = [];

		foreach ($this->fixture_roots as $root) {
			$this->remove_tree($root);
		}
		$this->fixture_roots = [];

		parent::tearDown();
	}

	public function test_a_first_party_module_declares_neither_version_nor_manager(): void
	{
		$this->fixture(first_party: true);

		$this->assertSame([], $this->registry()->verify()['errors']);
	}

	public function test_the_same_manifest_in_a_project_location_requires_both(): void
	{
		$this->fixture(first_party: false);

		$errors = $this->registry()->verify()['errors'];

		$this->assertContains('mgr_fixture: version: required field missing', $errors);
		$this->assertContains('mgr_fixture: manager: required field missing', $errors);
	}

	public function test_a_first_party_module_reports_the_framework_version(): void
	{
		$this->fixture(first_party: true);

		$module = $this->registry(manager_version: '2.5.1')->all()['mgr_fixture'];

		$this->assertTrue($module['first_party']);
		$this->assertSame('2.5.1', $module['version'], 'A first-party module has no version of its own.');
	}

	public function test_a_declared_manager_constraint_is_still_checked_for_a_first_party_module(): void
	{
		$this->fixture(first_party: true, overrides: ['manager' => '^99.0']);

		$this->assertSame(
			['mgr_fixture: manager: requires \'^99.0\', installed framework is 2.5.1'],
			$this->registry(manager_version: '2.5.1')->verify()['errors']
		);
	}

	public function test_a_required_first_party_module_answers_with_the_framework_version(): void
	{
		$this->fixture(name: 'mgr_dependency', first_party: true);
		$this->fixture(overrides: ['requires' => ['mgr_dependency' => '^2.0']]);

		$this->assertSame([], $this->registry(manager_version: '2.5.1')->verify()['errors']);
	}

	public function test_a_required_first_party_module_fails_against_an_older_framework(): void
	{
		$this->fixture(name: 'mgr_dependency', first_party: true);
		$this->fixture(overrides: ['requires' => ['mgr_dependency' => '^2.0']]);

		$this->assertSame(
			["mgr_fixture: requires.mgr_dependency: requires '^2.0', mgr_dependency is 1.9.0"],
			$this->registry(manager_version: '1.9.0')->verify()['errors']
		);
	}

	public function test_a_required_first_party_module_is_unchecked_without_a_framework_version(): void
	{
		$this->fixture(name: 'mgr_dependency', first_party: true);
		$this->fixture(overrides: ['requires' => ['mgr_dependency' => '^2.0']]);

		$report = $this->registry(manager_version: null)->verify();

		$this->assertSame([], $report['errors']);
		$this->assertContains(
			"mgr_fixture: requires.mgr_dependency: not checked: 'mgr_dependency' is first-party and the installed framework version is unknown",
			$report['warnings']
		);
	}

	public function test_a_port_is_found_through_its_interface_class_name(): void
	{
		$this->fixture(first_party: true, overrides: ['provides' => ['matcher' => ['deterministic']]], files: [
			'contracts/Matcher_port.php' => <<<'PHP'
				<?php

				interface Matcher_port
				{
					public function match(string $probe, string $reference, float $threshold): bool;
				}

				PHP,
		]);

		$this->assertSame([], $this->registry()->verify()['errors']);
	}

	public function test_a_port_without_any_interface_file_is_still_reported(): void
	{
		$this->fixture(first_party: true, overrides: ['provides' => ['matcher' => ['deterministic']]], files: [
			'contracts/Match_result.php' => <<<'PHP'
				<?php

				final readonly class Match_result
				{
				}

				PHP,
		]);

		$this->assertSame(
			['mgr_fixture: provides.matcher: no interface file contracts/matcher.php nor a file there declaring interface Matcher_port'],
			$this->registry()->verify()['errors']
		);
	}

	public function test_the_registry_reads_the_repository_modules_directory(): void
	{
		$registry  = new MGR_Module_lib();
		$locations = (new ReflectionMethod(MGR_Module_lib::class, '_locations'))->invoke($registry);

		$this->assertContains(
			dirname(rtrim(MGRPATH, '/')) . '/modules/',
			$locations,
			'Verify has to read modules/ whether the bootstrap hook is registered or not.'
		);
	}

	// ---- fixtures ---------------------------------------------------------

	/**
	 * Builds a throwaway module and registers its directory as a module location.
	 *
	 * @param array<string,string> $overrides manifest fields to replace
	 * @param array<string,string> $files     relative path => file contents
	 * @param bool                 $first_party whether the location counts as the framework's own
	 * @return string the module directory
	 */
	private function fixture(array $overrides = [], array $files = [], string $name = 'mgr_fixture', bool $first_party = true): string
	{
		$root = sys_get_temp_dir() . '/mgr-first-party-' . getmypid() . '-' . bin2hex(random_bytes(4));
		$this->assertTrue(mkdir($root . '/' . $name, 0777, true));

		$manifest = ['name' => $name, 'contract' => 1, 'title' => 'Fixture module', 'description' => 'A module the suite builds to exercise one rule at a time.', 'license' => 'MIT'];
		file_put_contents($root . '/' . $name . '/module.json', json_encode(array_merge($manifest, $overrides), JSON_PRETTY_PRINT));

		foreach ($files as $path => $contents) {
			$target = $root . '/' . $name . '/' . $path;
			if (!is_dir(dirname($target))) {
				mkdir(dirname($target), 0777, true);
			}
			file_put_contents($target, $contents);
		}

		$this->fixture_roots[] = $root;
		Modules::$locations[$root . '/'] = '../fixtures/';
		Mgr_first_party_probe_lib::$locations[] = $root . '/';
		if ($first_party) {
			Mgr_first_party_probe_lib::$roots[] = $root . '/';
		}

		return $root . '/' . $name;
	}

	private function registry(?string $manager_version = '2.5.1'): MGR_Module_lib
	{
		$registry = new Mgr_first_party_probe_lib();
		if ($manager_version !== null) {
			$registry->set_manager_version($manager_version);
		}

		return $registry;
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

/**
 * The registry with the suite's temporary directory standing in for the module
 * locations — the seam that decides a module's origin without writing inside
 * the repository, and that keeps the sample's own modules out of the report.
 */
class Mgr_first_party_probe_lib extends MGR_Module_lib
{
	/** @var array<int,string> */
	public static array $locations = [];

	/** @var array<int,string> */
	public static array $roots = [];

	protected function _locations(): array
	{
		return self::$locations;
	}

	protected function _first_party_locations(): array
	{
		return self::$roots;
	}
}
