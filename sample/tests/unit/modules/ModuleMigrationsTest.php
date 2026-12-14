<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * The migration side of the registry: a module that is not enabled is not a
 * migration target, and with the registry off nothing is filtered.
 */
class ModuleMigrationsTest extends CITestCase
{
	private const MODULE = 'mgr_migration_probe';

	/** @var array<string,string> */
	private array $locations = [];

	private string $root = '';

	protected function setUp(): void
	{
		parent::setUp();

		$this->load->library('migration_module_lib');
		$this->locations = Modules::$locations;

		$this->root = sys_get_temp_dir() . '/mgr-migrations-' . getmypid() . '-' . bin2hex(random_bytes(4));
		$module     = $this->root . '/' . self::MODULE;
		mkdir($module . '/migrations/default', 0777, true);
		file_put_contents($module . '/module.json', json_encode([
			'name'        => self::MODULE,
			'contract'    => 1,
			'version'     => '1.0.0',
			'manager'     => '^2.5',
			'title'       => 'Migration probe',
			'description' => 'A module the suite builds to prove the migration filter.',
			'license'     => 'MIT',
			'tables'      => ['mgr_probe_'],
		]));
		file_put_contents(
			$module . '/migrations/default/20260101000000_Probe.php',
			"<?php\n\nclass Migration_Probe extends MGR_Migration_builder\n{\n\tprotected \$table_name = 'mgr_probe_table';\n\n\tpublic function up()\n\t{\n\t}\n}\n"
		);

		Modules::$locations[$this->root . '/'] = '../fixtures/';
	}

	protected function tearDown(): void
	{
		Modules::$locations = $this->locations;

		if ($this->root !== '' && is_dir($this->root)) {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
				RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ($iterator as $entry) {
				$entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
			}
			rmdir($this->root);
		}

		foreach (['modules_registry', 'modules_strict', 'modules_enabled'] as $key) {
			$this->config->set_item($key, null);
		}

		// The registry reads its settings once, at construction, and the loader
		// keeps the instance it built — so load the class, then replace it.
		$this->load->library('module_lib');
		get_instance()->module_lib = new MGR_Module_lib();

		parent::tearDown();
	}

	public function test_a_module_that_is_not_enabled_is_not_a_migration_target(): void
	{
		$this->configure_registry(active: true, enabled: []);

		$this->assertFalse($this->is_a_target(), 'A module the registry does not enable must not migrate.');
	}

	public function test_an_enabled_module_is_a_migration_target(): void
	{
		$this->configure_registry(active: true, enabled: [self::MODULE => ['enabled' => true]]);

		$this->assertTrue($this->is_a_target(), 'An enabled module keeps its migrations.');
	}

	public function test_the_registry_off_keeps_every_module_as_a_target(): void
	{
		$this->configure_registry(active: false);

		$this->assertTrue($this->is_a_target(), 'With the registry off, migration discovery is unchanged.');
	}

	/**
	 * @param array<string,mixed> $enabled
	 */
	private function configure_registry(bool $active, array $enabled = []): void
	{
		$this->config->set_item('modules_registry', $active);
		$this->config->set_item('modules_enabled', $enabled);

		// The loader keeps the instance it built; the registry reads its settings
		// once, at construction.
		// The registry reads its settings once, at construction, and the loader
		// keeps the instance it built — so load the class, then replace it.
		$this->load->library('module_lib');
		get_instance()->module_lib = new MGR_Module_lib();
	}

	private function is_a_target(): bool
	{
		$found = false;
		foreach ($this->migration_module_lib->plan('default') as $target) {
			if (is_string($target['key']) && str_ends_with($target['key'], '/' . self::MODULE)) {
				$found = true;
			}
		}

		return $found;
	}
}
