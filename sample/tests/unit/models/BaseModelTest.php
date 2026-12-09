<?php

defined('BASEPATH') or exit('No direct script access allowed');

require_once __DIR__ . '/../../support/DynProbeFixture.php';

/**
 * Covers the MY_Model surface DynModelTest doesn't: plain query variants
 * (get_where, get_min_max, count_all, get_all_join/like/or_like/in/updated),
 * bulk/upsert writes, and override_column/replace/sync_* — several of these
 * are regressions for bugs found live via the probes/ sweep, not just
 * capability checks.
 */
class BaseModelTest extends CITestCase
{
	private static Dyn_probe_model $model;

	private string $previous_ci_collation = '';

	public static function setUpBeforeClass(): void
	{
		DynProbeFixture::create();
		self::$model = new Dyn_probe_model();
	}

	public static function tearDownAfterClass(): void
	{
		DynProbeFixture::drop();
	}

	protected function setUp(): void
	{
		$this->previous_ci_collation = DynProbeFixture::pin_ci_collation();
	}

	protected function tearDown(): void
	{
		DynProbeFixture::restore_ci_collation($this->previous_ci_collation);
		get_instance()->db->empty_table('dyn_probe_test');
		get_instance()->db->empty_table('dyn_probe_category_test');
		self::$model->del_override();
	}

	/** create_date is never stamped by the model itself. */
	private function insert_probe(array $data): int|string|bool
	{
		return self::$model->insert([...$data, 'create_date' => date('Y-m-d H:i:s')]);
	}

	/** Subclass whose public methods use the protected API the way a project model would. */
	private function project_model(): Dyn_probe_model
	{
		return new class () extends Dyn_probe_model {
			public function claim(int $id): bool
			{
				return $this->update_where(['status' => 1], ['id' => $id, 'status' => 0]) && $this->affected_rows() === 1;
			}

			public function update_and_count(array $data, array $where): ?int
			{
				return $this->update_where($data, $where) ? $this->affected_rows() : null;
			}

			public function column(string $name): string
			{
				return $this->build_column($name);
			}

			/** Joins the category table under the reserved alias `user`. */
			public function count_per_alias(): ?array
			{
				$id = $this->build_column('user.id');

				return $this->get_all_join(
					fields: [$id, $this->build_field_select('n', MgrFunctionType::Count, [$id])],
					group_by: $id,
					join_table: 'dyn_probe_category_test AS user',
					join_where: 'user.id = dyn_probe_test.category_id',
					join_method: 'inner',
				);
			}

			public function alias_columns(): ?array
			{
				return $this->get_all_join(
					fields: $this->build_column('user.*'),
					join_table: 'dyn_probe_category_test AS user',
					join_where: 'user.id = dyn_probe_test.category_id',
					join_method: 'inner',
				);
			}
		};
	}

	/** A fresh, deferred-connect model: nothing has touched the database yet. */
	private function lazy_project_model(): Dyn_probe_model
	{
		return new class () extends Dyn_probe_model {
			public function __construct()
			{
				$this->lazy_connect = true;

				parent::__construct();
			}

			public function is_connected(): bool
			{
				return $this->connected;
			}

			public function column(string $name): string
			{
				return $this->build_column($name);
			}

			public function function_sql(MgrFunctionType $function, array $args): string
			{
				return $this->build_function($function, $args);
			}

			public function field_select_sql(string $name, MgrFunctionType $function, array $args): string
			{
				return $this->build_field_select($name, $function, $args);
			}
		};
	}

	public function test_get_where_and_by_hash(): void
	{
		$this->insert_probe(['name' => 'Findable', 'status' => 7]);
		$this->insert_probe(['name' => 'Other', 'status' => 1]);

		$via_get_where = self::$model->get_where(['status' => 7]);
		// by_hash($value, $field) is a generic get_where([$field => $value]) —
		// it doesn't require an actual "hash" column.
		$via_by_hash = self::$model->by_hash('Findable', 'name');

		$this->assertNotNull($via_get_where);
		$this->assertSame($via_get_where['id'], $via_by_hash['id']);
	}

	public function test_get_min_max_and_count_all(): void
	{
		$this->insert_probe(['name' => 'A', 'status' => 3]);
		$this->insert_probe(['name' => 'B', 'status' => 9]);
		$this->insert_probe(['name' => 'C', 'status' => 1]);

		$min_max = self::$model->get_min_max('status');

		$this->assertSame('1', (string) $min_max['min_status']);
		$this->assertSame('9', (string) $min_max['max_status']);
		$this->assertSame(3, self::$model->count_all());
		$this->assertSame(2, self::$model->count_all(['status >' => 2]));
	}

	public function test_get_all_join_legacy(): void
	{
		$category_id = get_instance()->db->insert('dyn_probe_category_test', ['name' => 'Legacy Cat'])
			? get_instance()->db->insert_id()
			: null;
		$this->insert_probe(['name' => 'Legacy linked', 'category_id' => $category_id]);
		$this->insert_probe(['name' => 'Legacy unlinked']);

		$rows = self::$model->get_all_join(
			fields: 'dyn_probe_test.name, dyn_probe_category_test.name as category_name',
			join_table: 'dyn_probe_category_test',
			join_where: 'dyn_probe_category_test.id = dyn_probe_test.category_id',
			join_method: 'inner',
		);

		$this->assertCount(1, $rows);
		$this->assertSame('Legacy linked', $rows[0]['name']);
		$this->assertSame('Legacy Cat', $rows[0]['category_name']);
	}

	public function test_get_all_like_or_like_in_and_updated(): void
	{
		$this->insert_probe(['name' => 'Widget Alpha', 'status' => 1]);
		$this->insert_probe(['name' => 'Widget Beta', 'status' => 2]);
		$this->insert_probe(['name' => 'Gadget Gamma', 'status' => 9]);
		$marker = date('Y-m-d H:i:s', time() - 5);

		$this->assertSame(
			['Widget Alpha', 'Widget Beta'],
			array_column(self::$model->get_all_like(where: ['name' => 'Widget']), 'name'),
		);
		$this->assertSame(
			['Widget Alpha', 'Widget Beta'],
			array_column(self::$model->get_all_or_like(where: ['name' => 'Widget']), 'name'),
		);
		$this->assertSame(
			['Widget Alpha', 'Gadget Gamma'],
			array_column(self::$model->get_all_in('status', [1, 9]), 'name'),
		);
		$this->assertCount(3, self::$model->get_all_updated($marker));
	}

	/**
	 * Regression: or_like()'s OR must not glue onto the implicit
	 * soft-delete filter and resurrect a deleted row.
	 */
	public function test_get_all_or_like_does_not_defeat_soft_delete(): void
	{
		$live_id = $this->insert_probe(['name' => 'Widget Alpha']);
		$deleted_id = $this->insert_probe(['name' => 'Widget Beta']);
		self::$model->delete($deleted_id);

		$rows = self::$model->get_all_or_like(where: ['name' => 'Widget']);
		$ids = array_map('intval', array_column($rows, 'id'));

		$this->assertContains((int) $live_id, $ids);
		$this->assertNotContains((int) $deleted_id, $ids);
	}

	public function test_get_all_like_ci_and_or_like_ci_match_any_case(): void
	{
		$this->insert_probe(['name' => 'Widget Alpha']);
		$this->insert_probe(['name' => 'Widget Beta']);
		$this->insert_probe(['name' => 'Gadget Gamma']);

		$this->assertSame(
			['Widget Alpha', 'Widget Beta'],
			array_column(self::$model->get_all_like_ci(where: ['name' => 'wIDGET']), 'name'),
		);
		$this->assertSame(
			['Widget Alpha'],
			array_column(self::$model->get_all_or_like_ci(where: ['name' => 'ALPHA']), 'name'),
		);
		$this->assertSame([], self::$model->get_all_like_ci(where: ['name' => 'nothing']));
	}

	/** The LIKE wildcards in the value stay literal, as with CI3's like() (ESCAPE '!'). */
	public function test_like_ci_treats_wildcards_in_the_value_literally(): void
	{
		$this->insert_probe(['name' => 'Under_score']);
		$this->insert_probe(['name' => 'Underscore']);
		$this->insert_probe(['name' => '100% Done']);
		$this->insert_probe(['name' => '100 Done']);

		$this->assertSame(['Under_score'], array_column(self::$model->get_all_like_ci(where: ['name' => 'DER_S']), 'name'));
		$this->assertSame(['100% Done'], array_column(self::$model->get_all_like_ci(where: ['name' => '100% d']), 'name'));
	}

	/** Regression: the ORs of get_all_or_like_ci() must not defeat the implicit soft-delete filter. */
	public function test_get_all_or_like_ci_does_not_defeat_soft_delete(): void
	{
		$live_id = $this->insert_probe(['name' => 'Widget Alpha']);
		$deleted_id = $this->insert_probe(['name' => 'Widget Beta']);
		self::$model->delete($deleted_id);

		$rows = self::$model->get_all_or_like_ci(where: ['name' => 'WIDGET']);
		$ids = array_map('intval', array_column($rows, 'id'));

		$this->assertContains((int) $live_id, $ids);
		$this->assertNotContains((int) $deleted_id, $ids);
	}

	public function test_like_ci_without_dbcollatci_throws_on_mysql_family_and_leaves_the_builder_clean(): void
	{
		$db = get_instance()->db;
		if (!MgrDriver::fromCI($db->dbdriver ?? '', subdriver: $db->subdriver ?? null)->isMysqlFamily()) {
			$this->markTestSkipped('Only MySQL/MariaDB need dbcollatci for a case-insensitive search.');
		}

		$this->insert_probe(['name' => 'Survives the throw']);
		$db->dbcollatci = '';

		foreach (['get_all_like_ci', 'get_all_or_like_ci'] as $method) {
			try {
				self::$model->{$method}(where: ['name' => 'survives']);
				$this->fail("Expected a RuntimeException from {$method}().");
			} catch (RuntimeException $exception) {
				$this->assertStringContainsString("'dbcollatci'", $exception->getMessage());
				$this->assertStringContainsString((string) $db->database, $exception->getMessage());
			}
		}

		$this->assertCount(1, self::$model->get_all(where: ['name' => 'Survives the throw']));
	}

	public function test_insert_bulk_and_update_where(): void
	{
		$now = date('Y-m-d H:i:s');
		$affected = self::$model->insert_bulk([
			['name' => 'Bulk A', 'status' => 5, 'create_date' => $now],
			['name' => 'Bulk B', 'status' => 5, 'create_date' => $now],
			['name' => 'Bulk C', 'status' => 6, 'create_date' => $now],
		]);
		$this->assertSame(3, $affected);

		$this->assertTrue(self::$model->update_where(['status' => 50], ['status' => 5]));

		$rows = self::$model->get_all(order_by: 'name');
		$statuses = array_combine(array_column($rows, 'name'), array_map('intval', array_column($rows, 'status')));
		$this->assertSame(['Bulk A' => 50, 'Bulk B' => 50, 'Bulk C' => 6], $statuses);
	}

	public function test_upsert_and_upsert_where(): void
	{
		$inserted_id = self::$model->upsert(['name' => 'Upserted', 'status' => 1, 'create_date' => date('Y-m-d H:i:s')]);
		$this->assertNotFalse($inserted_id);

		$updated_id = self::$model->upsert(['name' => 'Upserted (renamed)'], (int) $inserted_id);
		$this->assertEquals($inserted_id, $updated_id);
		$this->assertSame('Upserted (renamed)', self::$model->get((int) $inserted_id)['name']);

		$via_insert = self::$model->upsert_where(
			data: ['status' => 2],
			where: ['name' => 'Upsert-where new'],
			insert_data: ['create_date' => date('Y-m-d H:i:s')],
		);
		$via_update = self::$model->upsert_where(data: ['status' => 3], where: ['name' => 'Upsert-where new']);

		$this->assertEquals($via_insert, $via_update);
		$this->assertSame(3, (int) self::$model->get_where(['name' => 'Upsert-where new'])['status']);
	}

	/** Regression: an explicit set_override($id) must always take effect, even after a previous one already resolved. */
	public function test_override_column_set_override_switches_explicitly(): void
	{
		self::$model->set_override_column('tenant_id');

		self::$model->set_override(1);
		$this->insert_probe(['name' => 'Tenant 1 row']);

		self::$model->set_override(2);
		$this->insert_probe(['name' => 'Tenant 2 row']);

		$row = get_instance()->db->where('name', 'Tenant 2 row')->get('dyn_probe_test')->row_array();
		$this->assertSame(2, (int) $row['tenant_id']);
	}

	/** Regression: del_override(false) resets the id but keeps override_column configured. */
	public function test_del_override_can_reset_id_while_keeping_column(): void
	{
		self::$model->set_override_column('tenant_id');
		self::$model->set_override(1);

		self::$model->del_override(false);
		self::$model->set_override(3);

		$this->insert_probe(['name' => 'Tenant 3 row']);
		$row = get_instance()->db->where('name', 'Tenant 3 row')->get('dyn_probe_test')->row_array();
		$this->assertSame(3, (int) $row['tenant_id']);
	}

	/** Regression: replace() is a full row replacement — omitted columns revert to their default, not the old value. */
	public function test_replace_is_a_full_row_replacement_not_a_partial_update(): void
	{
		$category_id = get_instance()->db->insert('dyn_probe_category_test', ['name' => 'Cat'])
			? get_instance()->db->insert_id()
			: null;
		$id = $this->insert_probe(['name' => 'Original', 'status' => 5, 'category_id' => $category_id]);

		self::$model->replace_pk(['id' => $id, 'name' => 'Replaced', 'create_date' => date('Y-m-d H:i:s')]);

		$row = self::$model->get($id);
		$this->assertSame('Replaced', $row['name']);
		$this->assertSame(0, (int) $row['status']); // reverted to default, not the old 5
		$this->assertNull($row['category_id']);     // reverted to default, not the old category
	}

	public function test_sync_update_insert_and_sync_update_diffing(): void
	{
		$now = date('Y-m-d H:i:s');
		// No add_sync here — this isolates the diff-detection itself.
		// add_sync always writes sync_enabled regardless of a data diff
		// (that's how a later sync_commit_enabled() pass knows a row was
		// seen this run), which is a different behavior than tested here.
		$modified = false;
		$first_id = self::$model->sync_update_insert(
			data: ['name' => 'Synced item', 'status' => 1, 'create_date' => $now],
			where: ['name' => 'Synced item'],
			modified: $modified,
		);
		$this->assertTrue($modified);

		$modified = false;
		$second_id = self::$model->sync_update_insert(
			data: ['name' => 'Synced item', 'status' => 1, 'create_date' => $now], // identical data — no-op
			where: ['name' => 'Synced item'],
			modified: $modified,
		);
		$this->assertEquals($first_id, $second_id);
		$this->assertFalse($modified);

		$row = self::$model->get((int) $first_id);
		$this->assertTrue(self::$model->sync_update((int) $first_id, ['status' => 2], row: $row));
		$this->assertSame(2, (int) self::$model->get((int) $first_id)['status']);
	}

	/** Regression: sync_enabled can hold values above 1 (multi-stage sync); sync_commit_enabled must still treat any nonzero as "enabled." */
	public function test_sync_commit_enabled_binarizes_multistage_values(): void
	{
		// Both rows insert with enabled=1 (the table default); sync_enabled
		// differs from that default on both, so sync_commit_enabled() must
		// reconcile each — synced_id survives (sync_enabled != 0), stale_id
		// gets soft-deleted (sync_enabled == 0).
		$synced_id = $this->insert_probe(['name' => 'Multi-stage synced', 'sync_enabled' => 2]);
		$stale_id = $this->insert_probe(['name' => 'Not re-synced', 'sync_enabled' => 0]);

		self::$model->sync_commit_enabled();

		$this->assertNotNull(self::$model->get($synced_id));
		$this->assertNull(self::$model->get($stale_id));
	}

	public function test_affected_rows_makes_update_where_a_compare_and_set(): void
	{
		$id = (int) $this->insert_probe(['name' => 'Claimable', 'status' => 0]);
		$project_model = $this->project_model();

		$this->assertTrue($project_model->claim($id));
		$this->assertFalse($project_model->claim($id));
		$this->assertSame(1, (int) self::$model->get($id)['status']);
	}

	public function test_affected_rows_is_zero_when_an_update_matches_nothing(): void
	{
		$id = (int) $this->insert_probe(['name' => 'Untouched', 'status' => 0]);

		$this->assertSame(0, $this->project_model()->update_and_count(['status' => 5], ['id' => $id + 1000]));
		$this->assertSame(0, (int) self::$model->get($id)['status']);
	}

	public function test_build_column_quotes_a_reserved_alias_once_and_groups_a_count(): void
	{
		$first = get_instance()->db->insert('dyn_probe_category_test', ['name' => 'First']) ? get_instance()->db->insert_id() : null;
		$second = get_instance()->db->insert('dyn_probe_category_test', ['name' => 'Second']) ? get_instance()->db->insert_id() : null;
		$this->insert_probe(['name' => 'In first A', 'category_id' => $first]);
		$this->insert_probe(['name' => 'In first B', 'category_id' => $first]);
		$this->insert_probe(['name' => 'In second', 'category_id' => $second]);
		$this->insert_probe(['name' => 'Unlinked']);

		$rows = $this->project_model()->count_per_alias();

		$this->assertNotNull($rows);
		$counts = array_combine(array_map('intval', array_column($rows, 'id')), array_map('intval', array_column($rows, 'n')));
		$this->assertSame([(int) $first => 2, (int) $second => 1], $counts);
	}

	public function test_build_column_output_is_quoted_once_by_the_driver(): void
	{
		$db = get_instance()->db;
		$model = $this->project_model();

		$this->assertSame($db->escape_identifiers('user') . '.' . $db->escape_identifiers('id'), $model->column('user.id'));
		$this->assertSame($db->escape_identifiers('id'), $model->column('id'));
		$this->assertSame($db->escape_identifiers('user') . '.*', $model->column('user.*'));
		$this->assertSame('*', $model->column('*'));
	}

	public function test_build_column_star_selects_every_column_of_the_alias(): void
	{
		$category_id = get_instance()->db->insert('dyn_probe_category_test', ['name' => 'Star']) ? get_instance()->db->insert_id() : null;
		$this->insert_probe(['name' => 'Linked', 'category_id' => $category_id]);

		$rows = $this->project_model()->alias_columns();

		$this->assertCount(1, $rows);
		$this->assertSame('Star', $rows[0]['name']);
		$this->assertSame((int) $category_id, (int) $rows[0]['id']);
	}

	public function test_build_column_connects_a_lazy_model_on_first_use(): void
	{
		$model = $this->lazy_project_model();
		$this->assertFalse($model->is_connected());

		$expected = get_instance()->db->escape_identifiers('user') . '.' . get_instance()->db->escape_identifiers('id');

		$this->assertSame($expected, $model->column('user.id'));
		$this->assertTrue($model->is_connected());
	}

	public function test_build_function_and_build_field_select_connect_a_lazy_model_on_first_use(): void
	{
		$first = $this->lazy_project_model();
		$this->assertFalse($first->is_connected());
		$this->assertSame('ABS(x)', $first->function_sql(MgrFunctionType::Abs, ['x']));
		$this->assertTrue($first->is_connected());

		$second = $this->lazy_project_model();
		$this->assertFalse($second->is_connected());
		$this->assertSame('ABS(x) AS n', $second->field_select_sql('n', MgrFunctionType::Abs, ['x']));
		$this->assertTrue($second->is_connected());
	}

	public function test_build_column_rejects_anything_but_a_plain_identifier(): void
	{
		$model = $this->project_model();

		foreach (['', '.*', '*.*', '**', 'a.*.*', 'a;b', 'a b', 'COUNT(id)', '"user"."id"', '`user`.`id`', "id'", 'user..id'] as $name) {
			try {
				$model->column($name);
				$this->fail("build_column() accepted '{$name}'");
			} catch (InvalidArgumentException $exception) {
				$this->assertStringStartsWith('MGR_Model:', $exception->getMessage());
			}
		}
	}
}
