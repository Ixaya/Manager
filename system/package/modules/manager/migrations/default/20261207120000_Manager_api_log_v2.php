<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Migration_Manager_api_log_v2 extends MGR_Migration_builder
{
	protected $table_name = 'api_log';

	public function up()
	{
		// Same type as user_key.id (field_id(): unsigned Int), so the two join without a cast.
		// Nullable with no default, so the add does not rebuild the table.
		$this->dbforge->add_column($this->table_name, [
			...$this->field(name: 'key_id', type: MgrFieldType::Int, unsigned: true, nullable: true),
		]);
	}

	public function down()
	{
		$this->dbforge->drop_column($this->table_name, 'key_id');
	}
}
