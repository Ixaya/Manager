# Columns inside expressions, and the aggregates

The query builder quotes a bare column but leaves any string containing `(`
as written, so a reserved name inside an expression (`COUNT(user.id)`,
`user` on PostgreSQL) fails with `syntax error at or near "."`.
`build_column()` quotes it for the driver (`"user"."id"` on PostgreSQL,
`` `user`.`id` `` on MySQL/MariaDB), once. It is `protected`: call it from a
model method.

```php
class Invoice extends MY_Model
{
	/** Invoices per client, through a join aliased to a reserved name. */
	public function count_per_client(): ?array
	{
		$client_id = $this->build_column('user.id');

		return $this->get_all_join(
			fields: [$client_id, $this->build_field_select('n', MgrFunctionType::Count, [$client_id])],
			group_by: $client_id,
			join_table: 'client AS user',
			join_where: 'user.id = invoice.client_id',
			join_method: 'inner',
		);
	}

	/** Every column of the alias. */
	public function client_columns(): ?array
	{
		return $this->get_all_join(
			fields: $this->build_column('user.*'),
			join_table: 'client AS user',
			join_where: 'user.id = invoice.client_id',
			join_method: 'inner',
		);
	}
}
```

`get_min_max()` interpolates its `$field` as written, so for a qualified
field pass the quoted column and an explicit alias:
`get_min_max(field: $this->build_column('invoice.amount'), field_alias: 'amount')`
returns `min_amount` and `max_amount`.
