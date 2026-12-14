<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * `manager/tools modules` as a CI gate: the exit code is what a build keys on,
 * and every case runs index.php in a child process because the failure path
 * ends in exit().
 */
class ModuleToolsTest extends CITestCase
{
	public function test_list_prints_every_module_with_its_state(): void
	{
		$result = $this->run_cli('manager/tools/modules', 'list');

		$this->assertSame(0, $result['exit_code']);
		$this->assertStringContainsString('Module registry:', $result['stdout']);
		$this->assertStringContainsString('admin', $result['stdout']);
		$this->assertStringContainsString('manager', $result['stdout']);
	}

	public function test_verify_succeeds_on_the_shipped_manifests(): void
	{
		$result = $this->run_cli('manager/tools/modules', 'verify');

		$this->assertSame(0, $result['exit_code']);
		$this->assertStringContainsString('0 error(s)', $result['stdout']);
		$this->assertSame('', $result['stderr']);
	}

	public function test_an_unknown_action_fails_with_a_non_zero_exit(): void
	{
		$result = $this->run_cli('manager/tools/modules', 'bogus');

		$this->assertSame(1, $result['exit_code']);
		$this->assertStringContainsString("unknown action 'bogus'", $result['stderr']);
	}

	/**
	 * Runs a CLI route in a child process.
	 *
	 * @return array{stdout: string, stderr: string, exit_code: int}
	 */
	private function run_cli(string ...$segments): array
	{
		$environment = array_merge(getenv(), [
			'CI_ENV'         => 'testing',
			'APP_ENV'        => 'testing',
			'REQUEST_METHOD' => 'GET',
		]);

		$process = proc_open(
			command: array_merge([PHP_BINARY, FCPATH . 'index.php'], $segments),
			descriptor_spec: [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			pipes: $pipes,
			cwd: FCPATH,
			env_vars: $environment,
		);
		$this->assertIsResource($process, 'Could not start the CLI child process.');

		fclose($pipes[0]);
		$stdout = (string) stream_get_contents($pipes[1]);
		$stderr = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);

		return [
			'stdout'    => $stdout,
			'stderr'    => $stderr,
			'exit_code' => proc_close($process),
		];
	}
}
