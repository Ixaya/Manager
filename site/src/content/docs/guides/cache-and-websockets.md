---
title: "Cache and websockets"
description: "Keep expensive results in the framework cache driver and push progress to a connected browser over a signed channel."
lang: en
nav_label: "Cache and websockets"
order: 7
group: guides
---

# Cache and websockets

A slow query that returns the same answer for the same parameters does not have to run on every request. The cache
driver keeps that answer in the Redis service under a key you build, and the same driver publishes the message that a
connected browser receives while a long job runs.

## When to use this

Reach for the cache when an endpoint recomputes a payload that changes on the scale of minutes rather than seconds,
when a list page is the one users refresh, or when a report is read far more often than its rows change.

Reach for the collection calls instead of `save()` when the cached value is a feed rather than a snapshot: the last
few items of something, a window of unique viewers, a hash of counters updated field by field. Overwriting a snapshot
per event loses concurrent writes.

Reach for the websocket flow when a user waits on a job longer than a request: the endpoint returns a signed URL at
once, the job runs in the background, and progress arrives on that URL's channel.

Do not put anything in the cache that the response cannot be right without: a read can always miss, and a request can
be configured to miss every time. Do not cache data scoped to a person unless the person is in the key.

## Steps

### 1. Set the store and the defaults through the environment

`system/package/config/cache.php` holds the adapter, backup adapter, key prefix, serialization format, default TTL
and logging switch; `system/package/config/redis.php` holds host, port, password, database, socket type, timeout and
channel prefix. Both read every value through `mgr_env()` or a typed sibling, so the environment is where they change.

```ini
CACHE_ADAPTER=redis
CACHE_DEFAULT_TTL=60
CACHE_ENABLE_LOGGING=true
LIB_REDIS_HOST=127.0.0.1
LIB_REDIS_DATABASE=2
```

Left alone the package resolves `CACHE_ADAPTER` to `file`, `CACHE_BACKUP` to `dummy` and `CACHE_DEFAULT_TTL` to 600;
the shipped sample sets a shorter TTL, so read the file you run under.

### 2. Load the driver bare and build the key from the parameters

```php
$this->load->driver('cache');
$this->load->model('user');

$key  = mgr_cache_key('sysusersidx', $params);
$data = $this->cache->get($key);

if (empty($data)) {
    $data = $this->user->get_list($params);
    $this->cache->save($key, $data);
}
```

Pass no adapter or backup to the loader: the configured pair is what every other request uses, and a call site that
names its own writes to a different store than the code reading after it.

`mgr_cache_key()` returns your prefix followed by the SHA-256 of the JSON-encoded parameters, so the same parameters
produce the same key every time. Anything in `$params` that varies between requests without changing the result — a
timestamp, a request id — multiplies keys that never hit twice.
`sample/application/modules/admin/controllers/api/Sysusers.php` keeps it to the validated list parameters.

### 3. Decide the lifetime at save time

```php
$this->cache->save($key, $data);        // configured default TTL
$this->cache->save($key, $data, 60);    // this entry only
$this->cache->delete($key);
```

The third argument overrides the default for that entry. On the Redis driver a TTL below 1 stores the value without
an expiry. Arrays and objects round-trip through the configured serialization format, so serializing them yourself
only nests one encoding inside another.

Invalidation is yours: nothing watches the table. Delete the key on the write path, or keep the TTL short.

### 4. Accumulate when the value is a feed

```php
$this->cache->save_list($id, $items, 300, null, true);   // prepend the items
$this->cache->save_set($id, $items);                     // unique members
$this->cache->save_zset($id, ['value' => $v, 'score' => 1.5]);
$this->cache->save_hash($id, ['field' => 'value']);      // upsert one field
$this->cache->delete_from($id, $values);                 // list, set or zset
$this->cache->delete_hash_fields($id, ['field']);
```

Each call appends to the key and resets the expiry of the whole key, so a continuously written feed never expires on
its own. `get($id)` returns the whole collection, not one member.

These six calls are Redis-only. On any other adapter the library logs `Driver does not support save_list method` and
returns `false`, so check the return value.

### 5. Publish the message the browser is waiting for

```php
$this->load->driver('cache');

$receivers = $this->cache->publish($channel, ['event' => 'report_ready', 'id' => $report_id]);
```

`publish()` is the only pub/sub call request code makes. An array is JSON-encoded for you, so a string you already
encoded arrives quoted. The channel prefix from `redis.php` is applied by the driver, so callers pass the bare channel
name. The return value is the number of subscribers that received the message, `0` when the request is on a bypassed
address, and `-1` when the active driver has no publish method.

`subscribe()` and `psubscribe()` block the process until the channel closes. They exist for the long-running server; a
controller that calls one stops answering requests.

### 6. Hand the client a signed URL before starting the work

```php
$this->load->library('websocket_lib');
$ws_url = $this->websocket_lib->generateLink($user_id, $channel);

if ($ws_url === null) {
    $this->response(['status' => 0, 'message' => 'A channel is required.'], REST_Controller::HTTP_BAD_REQUEST);
}

$this->load->library('async_exec_lib');
$this->async_exec_lib->cli_run_uri('reports/builder/run', [$report_id]);

$this->response(['status' => 1, 'response' => ['ws_url' => $ws_url]], REST_Controller::HTTP_OK);
```

`generateLink()` returns `{url}?channel={channel}&token={token}`, where the URL is the `url` value from
`system/package/config/lib_websocket.php` and the token is signed with that file's `jwt_audience` (default
`websocket`) and the secret from `system/config/lib_jwt.php`. It returns `null` for a null or empty channel, which is
why the check comes before the response.

The channel is filtered before signing: only letters, digits, `_`, `-`, `:` and `|` survive. A name with a slash or a
space is silently shortened, so the string you publish to is not the string you passed.

### 7. Publish from the job on the same channel

```php
$this->load->driver('cache');
$this->cache->publish($channel, ['progress' => 100, 'status' => 'done']);
```

The server subscribes with the same `channel_prefix` from `redis.php` and strips it before handing a message to a
client, so both sides agree when both read the same environment. It starts from the `manager` module with
`./bin/cli_run.sh manager websockets serve`.

## How to check it works

Turn logging on first, because cache behavior is otherwise invisible: with `CACHE_ENABLE_LOGGING=true` the first
request through a cached endpoint writes `Cache save: <key>, TTL: <seconds>, Encoding: <format>` and the second writes
`Cache hit: <key>`. A request that logs `Cache miss: <key>` every time is not caching.

The signed URL can be produced without a client:

```bash
./bin/cli_run.sh manager websockets generate_link 42 reports
```

That is the `generate_link` action of the `manager` module's `Websockets` controller, and it prints the line
`generateLink()` returned, shaped like `ws://localhost:9000?channel=reports&token=…`. A missing channel prints an
empty line: `null` through `echo`.

<!-- verify: no command here was executed (no PHP runtime); the CLI form is the usage line in system/package/modules/manager/controllers/Websockets.php, the URL shape comes from generateLink() in system/libraries/MGR_Websocket_lib.php -->

For the publish side the return value is the observation: `0` with nothing connected on the channel, one or more once
the browser has subscribed.

## Common errors

| What you see | Why it happens | What to change |
|---|---|---|
| No `Cache hit` line, response correct but slow | The key carries a value that changes per request | Build the key from the parameters that change the result only |
| Caching works everywhere except one machine | That address is in `CACHE_BYPASS_IPS`: reads miss, writes no-op | Remove the address, or accept it as a bypass host |
| `Driver does not support save_list method` logged, `false` returned | The active adapter is not the Redis driver | Point `CACHE_ADAPTER` at the Redis adapter before using collections |
| Browser connects, receives nothing | The link's channel and the published channel differ, or the prefix differs between processes | Pass one channel string to both, with the same environment on both |
| `ws_url` is `null` in the response | The channel was null or empty when the link was generated | Validate the channel before calling `generateLink()` |
| Socket closes right after connecting | The token audience or the signing secret differs from the server's | Align `WEBSOCKET_JWT_AUDIENCE` and the `lib_jwt.php` secret across both processes |
| A request never returns | `subscribe()` was called from a controller | Remove it; request code publishes, the server subscribes |

## Next

Continue with [REST endpoints](/docs/guides/rest-endpoints) for the response shape and status codes the `ws_url`
travels in, then [CLI and modules](/docs/guides/cli-and-modules) for the background command the job runs. The server's
own behavior — log levels and connection limits — is in `framework/docs/modules/websocket.md`.
