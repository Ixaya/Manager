<?php

/**
 * Ion_auth_model::register() happy path and rejection paths.
 *
 * Every test is order-independent: fixtures are created inside the test that
 * needs them and removed in tearDown() after each test.
 */
class RegistrationTest extends AuthTestCase
{
	private const IDENTITY = 'phpunit_reg_user';
	private const EMAIL    = 'phpunit_reg_user@example.com';

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		self::delete_test_users();
	}

	protected function tearDown(): void
	{
		self::delete_test_users();
	}

	private static function delete_test_users(): void
	{
		self::delete_user_if_exists(self::IDENTITY);
		self::delete_user_if_exists('phpunit_reg_nopass');
	}

	public function test_register_returns_the_new_user_id(): void
	{
		$id = self::$auth->register(self::IDENTITY, self::PASSWORD, self::EMAIL);

		$this->assertIsNumeric($id);
		$this->assertGreaterThan(0, (int) $id);
		$this->assertTrue(self::$auth->identity_check(self::IDENTITY));
	}

	public function test_register_rejects_a_duplicate_identity(): void
	{
		$first = self::$auth->register(self::IDENTITY, self::PASSWORD, self::EMAIL);
		$this->assertNotFalse($first);

		$dup = self::$auth->register(self::IDENTITY, self::PASSWORD, 'other@example.com');
		$this->assertFalse($dup);
	}

	public function test_register_rejects_an_empty_password(): void
	{
		$empty = self::$auth->register('phpunit_reg_nopass', '', 'nopass@example.com');

		$this->assertFalse($empty);
		$this->assertFalse(self::$auth->identity_check('phpunit_reg_nopass'));
	}

	public function test_register_drops_reserved_columns_and_stores_the_rest(): void
	{
		$chosen_id = 987654321;
		$id = self::$auth->register(self::IDENTITY, self::PASSWORD, self::EMAIL, [
			'id'            => $chosen_id,
			'remember_code' => 'phpunit_rc',
			'last_login'    => 123,
			'first_name'    => 'Named',
			'company'       => 'Co',
		]);

		$this->assertNotFalse($id);
		$this->assertNotSame($chosen_id, (int) $id);
		$this->assertSame(0, $this->db->where('id', $chosen_id)->count_all_results('user'));

		$row = $this->db->get_where('user', ['id' => (int) $id])->row_array();
		$this->assertNull($row['remember_code']);
		$this->assertNull($row['last_login']);
		$this->assertSame('Named', $row['first_name']);
		$this->assertSame('Co', $row['company']);

		$this->assertSame(1, $this->db->where('user_id', (int) $id)->count_all_results('user_group'));
	}
}
