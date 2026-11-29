<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Migration_Manager_attachment_v3 extends MGR_Migration_builder
{
	protected $table_name = 'attachment';

	public function up()
	{
		$this->start_ddl_transaction();

		$this->assert_no_duplicates(table: $this->table_name, column: ['model_hash', 'model_name', 'file_name'], case_insensitive: false);

		// The key goes first: where DDL does not roll back, a failure here leaves the old index serving lookups.
		$this->add_index(table: $this->table_name, columns: ['model_hash', 'model_name', 'file_name'], unique: true);
		$this->drop_index(table: $this->table_name, columns: ['model_hash', 'model_name']);

		$this->end_ddl_transaction();
	}

	public function down()
	{
		$this->start_ddl_transaction();

		$this->add_index(table: $this->table_name, columns: ['model_hash', 'model_name']);
		$this->drop_index(table: $this->table_name, columns: ['model_hash', 'model_name', 'file_name'], unique: true);

		$this->end_ddl_transaction();
	}
}
