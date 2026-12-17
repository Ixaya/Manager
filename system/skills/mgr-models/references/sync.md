# Sync methods — signatures

Diff-aware writes for imports from an external source. Every method is on
`MY_Model`; the timestamp-column rule is in `SKILL.md`.

```php
sync_update_insert(array $data, array $where, bool $insert = true, bool $add_sync = false,
	bool $add_import = true, array $extra_data = [], bool &$modified = false): int|string|false
	// Diff-aware upsert keyed by $where — writes only changed columns, returns the PK.
	// $add_import stamps import_date; $add_sync flags sync_enabled=1; $modified reports a
	// real column change — an $add_sync-only touch on an up-to-date row leaves it false.
sync_update(int|string $id, array $data, bool $timestamp = true, ?array $row = null, int $default_count = 0): bool
	// Diff-aware update; pass the current $row to skip no-op writes.
sync_update_enabled(int|string|null $id, int $status): bool
	// sets the sync_enabled flag; $id null = all rows
sync_commit_enabled(): bool
	// enabled = sync_enabled, deleted binarized from it (0 vs nonzero) — commits a sync
	// pass; sync_enabled may exceed 1 for multi-stage progress
```
