<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Migration_Manager_ion_auth_v5 extends MGR_Migration_builder
{
	public function up()
	{
		$this->start_ddl_transaction();

		// runs before any DDL, so a failed check leaves the schema unchanged
		$this->assert_no_duplicates(table: 'user_group', column: ['user_id', 'group_id'], case_insensitive: false);

		$this->add_index(table: 'user_group', columns: ['user_id', 'group_id'], unique: true);

		$this->end_ddl_transaction();
	}

	public function down()
	{
		$this->start_ddl_transaction();

		$this->drop_index(table: 'user_group', columns: ['user_id', 'group_id'], unique: true);

		$this->end_ddl_transaction();
	}
}
