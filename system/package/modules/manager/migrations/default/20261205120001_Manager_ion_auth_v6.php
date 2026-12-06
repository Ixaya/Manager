<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Migration_Manager_ion_auth_v6 extends MGR_Migration_builder
{
	public function up()
	{
		$this->start_ddl_transaction();

		// runs before any DDL, so a failed check leaves the schema unchanged
		$this->assert_no_orphans(table: 'user_group', column: 'user_id', ref_table: 'user');
		$this->assert_no_orphans(table: 'user_group', column: 'group_id', ref_table: 'group');

		// before the foreign keys: PostgreSQL does not index a referencing column, and InnoDB would add its own,
		// which down() would leave behind; user_id is served by v5's unique key
		$this->add_index(table: 'user_group', columns: 'group_id');
		$this->add_foreign_key(table: 'user_group', column: 'user_id', ref_table: 'user');
		$this->add_foreign_key(table: 'user_group', column: 'group_id', ref_table: 'group');

		$this->end_ddl_transaction();
	}

	public function down()
	{
		$this->start_ddl_transaction();

		// foreign keys first: MySQL refuses to drop an index a foreign key uses
		$this->drop_foreign_key('user_group', 'group_id');
		$this->drop_foreign_key('user_group', 'user_id');
		$this->drop_index(table: 'user_group', columns: 'group_id');

		$this->end_ddl_transaction();
	}
}
