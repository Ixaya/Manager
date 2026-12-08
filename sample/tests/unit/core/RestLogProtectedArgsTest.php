<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** Actions the dispatch resolver can find, so a request resolves to {segment}_{verb} or falls back to index_{verb}. */
class RestLogProtectedArgsFixture extends APP_Rest_Controller
{
	public function register_post(): void
	{
	}

	public function login_post(): void
	{
	}

	public function index_post(): void
	{
	}
}

/**
 * An api_log row stores '***' for every protected name: matched without regard to case, at any
 * depth, from the floor, the project list and the log_protect of '*' and of the method that runs.
 * The controller is built without its constructor, which runs a whole REST request and replaces
 * the booted CI instance.
 */
class RestLogProtectedArgsTest extends CITestCase
{
	private function redact(
		array $args,
		array $methods = [],
		array $protected = ['password'],
		string $segment = 'register',
		string $key_name = 'X-API-KEY'
	): array {
		$controller = (new ReflectionClass(RestLogProtectedArgsFixture::class))->newInstanceWithoutConstructor();

		// __destruct() reads rest_enable_logging, null on this stub: nothing is written
		$controller->config = new class (['rest_key_name' => $key_name, 'rest_logs_params_protected' => $protected]) {
			public function __construct(private array $items)
			{
			}

			public function item(string $name): mixed
			{
				return $this->items[$name] ?? null;
			}
		};
		$controller->router = (object) ['method' => $segment];
		(new ReflectionProperty($controller, 'request'))->setValue($controller, (object) ['method' => 'post']);
		(new ReflectionProperty($controller, 'methods'))->setValue($controller, $methods);

		return (new ReflectionMethod($controller, '_log_protected_args'))->invoke($controller, $args);
	}

	public function test_a_protected_name_is_replaced_whole_whatever_its_case_and_value(): void
	{
		$args = ['Password' => 'a', 'PASSWORD' => ['x' => 1], 'pin' => 0, 'note' => '', 'visible' => 'v'];

		$redacted = $this->redact($args, protected: ['password', 'pin', 'note']);

		$this->assertSame(
			['Password' => '***', 'PASSWORD' => '***', 'pin' => '***', 'note' => '***', 'visible' => 'v'],
			$redacted
		);
	}

	public function test_a_name_that_was_not_sent_stays_absent(): void
	{
		$this->assertSame(['visible' => 'v'], $this->redact(['visible' => 'v']));
	}

	public function test_nested_names_are_matched_in_objects_and_in_lists_of_objects(): void
	{
		$args = [
			'movements' => [['email' => 'a@example.test', 'PassWord' => 's'], ['password' => 't']],
			'extras' => ['deep' => ['password' => 'u']],
		];

		$redacted = $this->redact($args);

		$this->assertSame(
			[
				'movements' => [['email' => 'a@example.test', 'PassWord' => '***'], ['password' => '***']],
				'extras' => ['deep' => ['password' => '***']],
			],
			$redacted
		);
	}

	public function test_integer_keys_are_walked_and_never_matched(): void
	{
		$redacted = $this->redact([0 => ['password' => 's'], 1 => 'keep'], protected: ['password', '1']);

		$this->assertSame([0 => ['password' => '***'], 1 => 'keep'], $redacted);
	}

	public function test_the_floor_applies_with_an_empty_project_list(): void
	{
		$args = ['x-api-key' => 'k', 'Authorization' => 'Bearer z', 'COOKIE' => 'sid=1', 'X-Api-Key' => 'k2', 'accept' => '*/*'];

		$redacted = $this->redact($args, protected: []);

		$this->assertSame(
			['x-api-key' => '***', 'Authorization' => '***', 'COOKIE' => '***', 'X-Api-Key' => '***', 'accept' => '*/*'],
			$redacted
		);
	}

	public function test_the_floor_follows_a_renamed_key_header(): void
	{
		$redacted = $this->redact(['X-Token' => 'k', 'x-api-key' => 'v'], protected: [], key_name: 'X-Token');

		$this->assertSame(['X-Token' => '***', 'x-api-key' => 'v'], $redacted);
	}

	public function test_log_protect_applies_at_the_wildcard_and_at_the_method_that_runs_only(): void
	{
		$methods = ['*' => ['log_protect' => 'tenant'], 'register_post' => ['log_protect' => ['email', 'Code']]];
		$args = ['tenant' => 't', 'email' => 'a@example.test', 'code' => 'c', 'visible' => 'v'];

		$registered = $this->redact($args, methods: $methods, segment: 'register');
		$sibling = $this->redact($args, methods: $methods, segment: 'login');

		$this->assertSame(['tenant' => '***', 'email' => '***', 'code' => '***', 'visible' => 'v'], $registered);
		$this->assertSame(['tenant' => '***', 'email' => 'a@example.test', 'code' => 'c', 'visible' => 'v'], $sibling);
	}

	public function test_a_declared_list_never_removes_a_global_name(): void
	{
		$redacted = $this->redact(
			['password' => 'p', 'email' => 'e'],
			methods: ['*' => ['log_protect' => ['email']], 'register_post' => ['log_protect' => ['email']]]
		);

		$this->assertSame(['password' => '***', 'email' => '***'], $redacted);
	}

	public function test_an_action_that_does_not_exist_resolves_to_the_index_method(): void
	{
		$redacted = $this->redact(['email' => 'e'], methods: ['index_post' => ['log_protect' => 'email']], segment: '123');

		$this->assertSame(['email' => '***'], $redacted);
	}

	public function test_the_deprecated_segment_shapes_are_not_read(): void
	{
		$methods = ['register' => ['log_protect' => 'email', 'post' => ['log_protect' => 'email']]];

		$this->assertSame(['email' => 'e'], $this->redact(['email' => 'e'], methods: $methods));
	}
}
