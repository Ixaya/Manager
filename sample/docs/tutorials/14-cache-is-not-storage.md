# Cache and TTL without lying to yourself

A cached endpoint is only worth having if it is right when the cache is empty,
right when the cache is stale, and right when a request bypasses it entirely.
This tutorial builds one, watches it return a wrong answer, then fixes it.

This assumes `13-multi-tenant-client-id.md` (the `note` table and its two
tenants).

## What a cache is, in one sentence

The cache is a **copy** of an answer you computed once, kept until it expires.
Three consequences follow, and all of them are code obligations:

- A miss is normal, not an error. The path that computes the answer has to be
  the real one, not a fallback.
- Until the TTL expires, the copy can be older than the data. That is the trade
  you made — the question is what a stale answer costs your caller.
- Whole requests can bypass it by configuration (`CACHE_BYPASS_IPS`), so a
  feature that only works with a warm cache does not work.

Nothing in the framework stops you from reading the cache as if it were the
database. That is the failure this tutorial exists to show.

## When to cache, and when not

Cache a read that is expensive and tolerant of being seconds old: a dashboard
count, a list that changes a few times an hour, a permissions lookup. Do not
cache what the caller is about to act on: a balance they are about to spend, an
existence check before a write, a token. If a wrong answer for `TTL` seconds is
unacceptable, the answer belongs in the database with an index, not in a cache
with a hope.

## 1. A count, cached for five seconds

`application/modules/auth/controllers/api/Counts.php`:

```php
<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * A cached count of the caller's notes — the worked example of the cache being
 * a copy: correct with it, correct without it, never the source of truth.
 */
class Counts extends APP_Rest_Controller
{
	public function __construct()
	{
		$this->group_methods['*']['level'] = LEVEL_MEMBER;

		parent::__construct();
	}

	public function index_get(): void
	{
		$this->load->library('ion_auth');
		$this->load->driver('cache');

		$client_id = $this->caller_client_id();
		$key = mgr_cache_key('note_count', [$client_id]);

		$cached = $this->cache->get($key);
		$hit = !empty($cached);

		if (!$hit) {
			$cached = [
				'count' => $this->db->where('client_id', $client_id)->count_all_results('note'),
				'computed_at' => date('H:i:s'),
			];
			$this->cache->save($key, $cached, 5);
		}

		$this->response([
			'status' => 1,
			'message' => 'Count retrieved successfully.',
			'response' => [
				'client_id' => $client_id,
				'count' => (int) $cached['count'],
				'computed_at' => $cached['computed_at'],
				'cache_hit' => $hit,
			],
		], REST_Controller::HTTP_OK);
	}

	public function index_post(): void
	{
		$this->load->library('ion_auth');
		$this->load->driver('cache');

		$client_id = $this->caller_client_id();
		$body = (string) $this->post('body');

		if ($body === '') {
			$this->response(['status' => 0, 'message' => 'A body is required.'], REST_Controller::HTTP_BAD_REQUEST);
		}

		$this->db->insert('note', ['client_id' => $client_id, 'body' => $body]);

		$this->cache->delete(mgr_cache_key('note_count', [$client_id]));

		$this->response([
			'status' => 1,
			'message' => 'Note created.',
			'response' => ['note_id' => (int) $this->db->insert_id(), 'client_id' => $client_id],
		], REST_Controller::HTTP_CREATED);
	}

	private function caller_client_id(): int
	{
		$user = $this->ion_auth->user((int) $this->user_id)->row();

		return isset($user->client_id) ? (int) $user->client_id : 0;
	}
}
```

Four details carry the whole lesson:

- `$this->load->driver('cache')` is loaded **bare**. Adapter, backup adapter,
  serialization and default TTL come from `cache.php`; passing an adapter here
  would fork the configuration in code.
- `mgr_cache_key('note_count', [$client_id])` builds the key from a prefix and
  the parameters that make the answer unique. A key without the tenant would
  serve tenant A's count to tenant B — the isolation of tutorial 13 undone by a
  string.
- `save($key, $cached, 5)` sets a TTL of five seconds **for this call**. Passing
  it is what makes the demonstration observable; in real code the configured
  default (60 s in the scaffold's `.env.sample`) is the right value unless you
  have a measured reason.
- `cache_hit` and `computed_at` are in the response because this is a teaching
  endpoint. They are exactly what you want while building and should be dropped
  — or moved to a debug header — before a caller depends on them.

## 2. Write, read, and be lied to

The database says one note for client 1. Ask for the count, write a second note,
and ask again inside the TTL:

```bash
curl -sS -H "X-API-KEY: $K1" -H 'Accept: application/json' \
  http://127.0.0.1:8000/auth/api/counts
```

```text
{"status":1,"message":"Count retrieved successfully.","response":{"client_id":1,"count":1,"computed_at":"01:41:34","cache_hit":false}}
```

```bash
curl -sS -H "X-API-KEY: $K1" -H 'Accept: application/json' -X POST \
  --data-urlencode 'body=Written while the count was cached' \
  http://127.0.0.1:8000/auth/api/counts
```

```text
{"status":1,"message":"Note created.","response":{"note_id":4,"client_id":1}}
```

The row exists — the database now holds two notes for client 1 — and the same
read answers:

```text
{"status":1,"message":"Count retrieved successfully.","response":{"client_id":1,"count":1,"computed_at":"01:41:34","cache_hit":true}}
```

`count: 1`, `cache_hit: true`, same `computed_at`. That response is five seconds
of a wrong answer, and nothing in it looks like an error. This is what "the
cache is a copy" means when the write path does not know about it.

Wait out the TTL and the same call is correct again, with a new timestamp:

```text
{"status":1,"message":"Count retrieved successfully.","response":{"client_id":1,"count":2,"computed_at":"01:41:40","cache_hit":false}}
```

## 3. What a TTL actually promises

A TTL is not "the data is fresh". It is "this copy will not be served for longer
than N seconds **after it was stored**", which makes the answer *at most* N
seconds old. Three properties follow, and the third is the one people miss:

- The value expires by arithmetic. Nothing sweeps it, and nothing has to.
- A miss costs one computation. If that computation is the expensive thing you
  were trying to avoid, then a TTL shorter than the time between writes is
  buying you almost nothing.
- **Expiry is not invalidation.** Waiting for a TTL to fix a stale answer means
  telling the caller to come back later. If the answer must be right now, the
  write path has to say so — that is the next section.

## 4. The fix: a write is an invalidation

`index_post()` grew two lines around the insert — the cache driver, and the
delete:

```php
		$this->db->insert('note', ['client_id' => $client_id, 'body' => $body]);

		$this->cache->delete(mgr_cache_key('note_count', [$client_id]));

		$this->response([
```

The same exchange, against a warm cache:

```text
{"status":1,"message":"Count retrieved successfully.","response":{"client_id":1,"count":2,"computed_at":"01:41:55","cache_hit":false}}
{"status":1,"message":"Note created.","response":{"note_id":5,"client_id":1}}
{"status":1,"message":"Count retrieved successfully.","response":{"client_id":1,"count":3,"computed_at":"01:41:55","cache_hit":false}}
```

The read immediately after the write is a miss and computes the new answer.
`cache_hit: false` on the third line is the proof that the delete happened —
without it, that same second would have served the old count.

Three rules make this stick as the code grows:

- **Invalidate after the write commits, not before.** A delete followed by a
  failed insert leaves the cache empty (harmless) — a delete *before* the write,
  with a concurrent reader, leaves a fresh copy of the old answer for a full TTL.
- **Delete the keys derived from rows you changed.** One row can feed several
  keys (`note_count`, a list, a summary); the write path owns the list.
- **Never delete by pattern.** Redis will not do it cheaply, and the file adapter
  only deletes an exact key — a shared key prefix makes it a footgun. Key the
  cache by what changes, and delete the keys you can name.

If the answer is expensive enough that a cold cache after every write is a
problem, that is a queue and a rebuild — not a longer TTL.

## 5. Correct with the cache off

`CACHE_BYPASS_IPS` lists addresses whose requests bypass the cache entirely: the
driver's `get()` returns `false` and `save()` returns `true` without storing, so
the request path is the miss path. With one address listed and the server
restarted, two calls in a row both compute:

```text
{"status":1,"message":"Count retrieved successfully.","response":{"client_id":1,"count":3,"computed_at":"01:42:06","cache_hit":false}}
{"status":1,"message":"Count retrieved successfully.","response":{"client_id":1,"count":3,"computed_at":"01:42:06","cache_hit":false}}
```

Two `false` in `cache_hit`: the second call had no cached copy to find, exactly
as if this were the first request after a deploy. Then, with the setting removed
and the server restarted again:

```text
{"status":1,"message":"Count retrieved successfully.","response":{"client_id":1,"count":3,"computed_at":"01:42:18","cache_hit":false}}
{"status":1,"message":"Count retrieved successfully.","response":{"client_id":1,"count":3,"computed_at":"01:42:18","cache_hit":true}}
```

Miss then hit, same timestamp. That pair is what a healthy cache looks like, and
it is why `CACHE_BYPASS_IPS` belongs in a pentest or a debugging session: it
proves the answer does not depend on the cache without you editing code.

## How to check it

One command sequence decides whether your write path invalidates, and it needs
no cache inspection at all:

```bash
# 1. read once to fill the cache, 2. write, 3. read again in the same second
curl -sS -H "X-API-KEY: $K1" -H 'Accept: application/json' http://127.0.0.1:8000/auth/api/counts
curl -sS -H "X-API-KEY: $K1" -H 'Accept: application/json' -X POST --data-urlencode 'body=check' http://127.0.0.1:8000/auth/api/counts
curl -sS -H "X-API-KEY: $K1" -H 'Accept: application/json' http://127.0.0.1:8000/auth/api/counts
```

Pass condition: the third response carries the **new** count and
`cache_hit: false`. A `true` there — or an unchanged count — means the write
path did not delete the key, and your endpoint will serve the old answer for a
full TTL. (On an endpoint whose response you cannot instrument, the equivalent
check is the value itself: write, read immediately, compare with the database.)

## Common errors

**A stale answer for exactly TTL seconds after a write.** The write path does not
invalidate. Expiry is not invalidation.

**The cache is always empty.** `$this->load->driver('cache')` was called with an
adapter argument, which ignores the configured adapter and its backup; or the
key differs between the read and the write (a timestamp, the request's full
parameter list), so the delete never names the key that was stored.

**`get()` returns an object when you stored an array.** The serialization setting
in `cache.php` decides the round trip; do not `json_encode()` before `save()`,
or the stored value is a string and every consumer has to know it.

**One tenant sees another's cached value.** The key does not include the tenant.
Key by the parameters that make the answer unique — starting with `client_id`.

**Everything computes even though the cache works elsewhere.** The request
address is in `CACHE_BYPASS_IPS` — the usual cause is a leftover debugging entry
in a shared environment's `.env`.

**A "cache fix" that deletes the whole cache on every write.** It looks correct
and destroys the hit rate that justified the cache. Delete the keys you can
name; if you cannot name them, the keys are wrong, not the delete.

## What I could not verify here

- **The Redis-backed adapter and its collection types** (`save_list`,
  `save_set`, `save_zset`, `save_hash`): the worker this was run in has no Redis
  server and no Docker daemon, so the whole tutorial ran on the file adapter.
  The API is the same; the collection helpers answer `false` on a non-Redis
  adapter rather than pretending, which is worth knowing before you rely on
  them.
- **Pub/sub and WebSocket delivery**: out of scope for this tutorial and
  covered by the real-time chapter of the series.

## What you just learned

- The cache is a copy: a miss must take the real path, and a hit must be allowed
  to be old by at most the TTL.
- A TTL bounds age; it does not repair a stale answer. When the answer must be
  right now, the write path deletes the key — after the write, never before.
- Keys carry the parameters that make the answer unique, tenant included; a key
  without them is a cross-tenant leak in waiting.
- `CACHE_BYPASS_IPS` turns the whole request into the miss path without a code
  change, which is the cheapest test that nothing depends on the cache.
- Instrumenting the response with a hit flag and a compute timestamp is how you
  build this honestly — then remove the flag.

## Next

**CLI, tasks and cron per module** — `15-cli-tasks-and-cron.md`: the command
line as a first-class entry point, one task per module, and the exit codes a
scheduler reads.

## Reference

- The `mgr-cache-websockets` skill — the extended cache API, collection types,
  the bypass rule and the publish/WebSocket flow.
- `system/libraries/MGR/Cache/Cache.php` — `get()`, `save()`, `delete()` and the
  serialization settings.
- `system/package/config/cache.php` — adapter, backup, TTL and key prefix.
- The `mgr-helpers-libraries` skill — `mgr_cache_key()` and the other key
  builders.
