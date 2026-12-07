<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * The package migration Manager_api_log_v2 adds api_log.key_id: nullable, and the same integer
 * type as user_key.id, so the two join without a cast. Skips where information_schema is not
 * scoped by DATABASE()/current_schema().
 */
class ApiLogKeyColumnTest extends CITestCase
{
	private MgrDriver $driver;

	protected function setUp(): void
	{
		$this->load->database();
		$this->driver = MgrDriver::fromCI($this->db->dbdriver ?? '', subdriver: $this->db->subdriver ?? null);

		if (in_array($this->driver, [MgrDriver::SQLite, MgrDriver::SQLServer], true)) {
			$this->markTestSkipped('Needs an information_schema scoped by DATABASE()/current_schema().');
		}
	}

	public function test_key_id_is_a_nullable_column_typed_as_user_key_id(): void
	{
		$key_id  = $this->column(table: 'api_log', column: 'key_id');
		$user_id = $this->column(table: 'user_key', column: 'id');

		$this->assertNotNull($key_id, 'api_log.key_id is missing: run manager/tools/migrate.');
		$this->assertNotNull($user_id);
		$this->assertSame('YES', $key_id['nullable']);
		$this->assertSame($user_id['type'], $key_id['type']);
		$this->assertContains($key_id['data_type'], ['int', 'integer', 'bigint']);
	}

	/** @return array{nullable: string, type: string, data_type: string}|null */
	private function column(string $table, string $column): ?array
	{
		// column_type carries UNSIGNED on MySQL/MariaDB; PostgreSQL has no such column, data_type says it all
		$type  = $this->driver === MgrDriver::Postgres ? 'data_type' : 'column_type';
		$scope = $this->driver === MgrDriver::Postgres ? 'current_schema()' : 'DATABASE()';
		$row   = $this->db->query(
			"SELECT is_nullable AS nullable, {$type} AS type, data_type AS data_type FROM information_schema.columns WHERE table_schema = {$scope} AND table_name = ? AND column_name = ?",
			[$table, $column]
		)->row_array();

		if (empty($row)) {
			return null;
		}

		return ['nullable' => (string) $row['nullable'], 'type' => strtolower((string) $row['type']), 'data_type' => strtolower((string) $row['data_type'])];
	}
}
