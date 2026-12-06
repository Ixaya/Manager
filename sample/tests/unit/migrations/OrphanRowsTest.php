<?php

defined('BASEPATH') or exit('No direct script access allowed');

require_once __DIR__ . '/../../support/MigrationBuilderHarness.php';

/**
 * assert_no_orphans() names the rows a foreign key would reject, ignores NULL references,
 * and passes once the table is clean.
 */
class OrphanRowsTest extends CITestCase
{
	private const PARENT = 'phpunit_orphan_parent';
	private const CHILD  = 'phpunit_orphan_child';

	private MigrationBuilderHarness $builder;

	protected function setUp(): void
	{
		$this->load->dbforge();
		$this->builder = new MigrationBuilderHarness();

		$this->drop_tables();
	}

	protected function tearDown(): void
	{
		$this->drop_tables();
	}

	public function test_assert_no_orphans_names_the_orphan_ids_and_passes_once_clean(): void
	{
		$this->create_table(self::PARENT, $this->builder->build_field(name: 'name', type: MgrFieldType::VarChar, constraint: 10));
		$this->create_table(self::CHILD, $this->builder->build_field(name: 'parent_id', type: MgrFieldType::Int, unsigned: true, nullable: true));

		$this->db->insert(self::PARENT, ['name' => 'kept']);
		$parent_id = (int) $this->db->insert_id();
		$this->db->insert(self::CHILD, ['parent_id' => $parent_id]);
		$this->db->insert(self::CHILD, ['parent_id' => null]);
		$this->db->insert(self::CHILD, ['parent_id' => $parent_id + 1000]);
		$orphan_id = $this->db->insert_id();

		try {
			$this->builder->check_no_orphans(table: self::CHILD, column: 'parent_id', ref_table: self::PARENT);
			$this->fail('assert_no_orphans() should have thrown.');
		} catch (RuntimeException $exception) {
			$this->assertStringContainsString(
				self::CHILD . '.parent_id has 1 row(s) naming no ' . self::PARENT . ".id; fix them before migrating. Ids (first 20): [{$orphan_id}].",
				$exception->getMessage()
			);
		}

		$this->db->delete(self::CHILD, ['id' => $orphan_id]);
		$this->builder->check_no_orphans(table: self::CHILD, column: 'parent_id', ref_table: self::PARENT);
		$this->addToAssertionCount(1);
	}

	private function create_table(string $table, array $fields): void
	{
		$this->dbforge->add_field([
			...$this->builder->build_field(name: 'id', type: MgrFieldType::Int, unsigned: true, auto_increment: true),
			...$fields,
		]);
		$this->dbforge->add_key('id', true);
		$this->dbforge->create_table($table);
	}

	private function drop_tables(): void
	{
		$this->db->query('DROP TABLE IF EXISTS ' . self::CHILD);
		$this->db->query('DROP TABLE IF EXISTS ' . self::PARENT);
	}
}
