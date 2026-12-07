<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * An api_log row names the request's key by its user_key.id (key_id) and writes '' to api_key.
 * The controller is built without its constructor, which runs a whole REST request and
 * replaces the booted CI instance.
 */
class RestLogKeyColumnsTest extends CITestCase
{
	private const KEY = 'phpunit0000000000000000000000000000000000';

	private function controller(?object $api_user): APP_Rest_Controller
	{
		$controller = (new ReflectionClass(APP_Rest_Controller::class))->newInstanceWithoutConstructor();

		// __destruct() reads config, then returns at the stub rest's missing db: nothing is written
		$controller->config = $this->config;
		(new ReflectionProperty($controller, '_apiuser'))->setValue($controller, $api_user);
		// the key the parent would write, so a call to it shows up as a non-empty api_key
		(new ReflectionProperty($controller, 'rest'))->setValue($controller, (object) ['key' => self::KEY]);

		return $controller;
	}

	private function log_key_columns(APP_Rest_Controller $controller): array
	{
		return (new ReflectionMethod($controller, '_log_key_columns'))->invoke($controller);
	}

	public function test_an_identified_key_is_logged_by_its_id_and_never_by_its_value(): void
	{
		$columns = $this->log_key_columns($this->controller((object) ['id' => 42, 'key' => self::KEY, 'user_id' => 7]));

		$this->assertSame(['api_key' => '', 'key_id' => 42], $columns);
	}

	public function test_a_request_without_an_identified_key_logs_a_null_key_id(): void
	{
		$columns = $this->log_key_columns($this->controller(null));

		$this->assertSame(['api_key' => '', 'key_id' => null], $columns);
	}
}
