<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * The `pre_controller` hook that carries the opt-in. The 404/503 it can render
 * ends the process, so the decision itself is asserted here and the rendered
 * response is covered by the CLI contract tests.
 */
class ModuleHookTest extends CITestCase
{
	private const MODULE = 'mgr_hook_probe';

	/** @var array<string,string> */
	private array $locations = [];

	private string $root = '';

	protected function setUp(): void
	{
		parent::setUp();

		require_once MGRPATH . 'hooks/MGR_Bootstrap.php';

		$this->locations = Modules::$locations;
		$this->root      = sys_get_temp_dir() . '/mgr-hook-' . getmypid() . '-' . bin2hex(random_bytes(4));
		$module          = $this->root . '/' . self::MODULE;
		mkdir($module . '/libraries', 0777, true);
		file_put_contents($module . '/module.json', json_encode([
			'name'        => self::MODULE,
			'contract'    => 1,
			'version'     => '1.0.0',
			'manager'     => '^2.5',
			'title'       => 'Hook probe',
			'description' => 'A module the suite builds to prove the bootstrap hook.',
			'license'     => 'MIT',
			'entrypoint'  => 'Mgr_hook_probe_bootstrap',
		]));
		file_put_contents(
			$module . '/libraries/Mgr_hook_probe_bootstrap.php',
			"<?php\n\nclass Mgr_hook_probe_bootstrap\n{\n\tpublic function __construct()\n\t{\n\t\tfile_put_contents(dirname(__DIR__) . '/booted', 'booted');\n\t}\n}\n"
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

	public function test_the_hook_activates_an_enabled_module(): void
	{
		$this->configure_registry(enabled: [
			'manager'    => ['enabled' => true],
			self::MODULE => ['enabled' => true],
		]);

		(new MGR_Bootstrap())->modules();

		$this->assertFileExists($this->root . '/' . self::MODULE . '/booted', 'The hook must construct the entrypoint of an enabled module.');
	}

	public function test_the_hook_enforces_nothing_while_the_registry_is_off(): void
	{
		$this->configure_registry(active: false);

		(new MGR_Bootstrap())->modules();

		$this->assertFileDoesNotExist($this->root . '/' . self::MODULE . '/booted', 'The entrypoint must not run while the registry is off.');
	}

	public function test_the_hook_has_a_refusal_to_render_for_a_module_it_does_not_enable(): void
	{
		$this->configure_registry(enabled: ['manager' => ['enabled' => true]]);

		$refusal = (new MGR_Module_lib())->routing_refusal_for(self::MODULE);

		$this->assertSame(self::MODULE, $refusal['module']);
		$this->assertSame(404, $refusal['status']);
	}

	/**
	 * @param array<string,mixed> $enabled
	 */
	private function configure_registry(bool $active = true, array $enabled = []): void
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
}
