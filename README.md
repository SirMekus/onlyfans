# OnlyFans profile-fetch service: incident reproduction and fix

A small Laravel 13 service that fetches OnlyFans profiles through [OnlyFansAPI](https://docs.onlyfansapi.com) (one API key per account), refreshes them on Horizon workers, stores them (searchable with Scout) and survives the upstream incident described in the task:

- a response-format change (`likes` moved into `profile`),
- HTTP 429 responses without `Retry-After`,
- HTTP 500 responses with an empty body,
- one noisy account starving the others.

Everything below was run on this machine. The raw outputs are in [`docs/evidence/`](docs/evidence).

---

## 1. Setup

Requirements: PHP 8.3+ (tested on 8.4) with `redis`, `pcntl`, `posix` and `pdo_sqlite`; Composer; Redis 6+.

```bash
composer install
cp .env.example .env && php artisan key:generate
# .env: REDIS_HOST / REDIS_PORT / REDIS_PASSWORD for your Redis
# .env: FANS_KEY=<your OnlyFansAPI key>   (FANS_API_URL empty = https://api.fansapi.com)
touch database/database.sqlite && php artisan migrate --seed
```

Seeding stores `FANS_KEY` as the account `default`. To add another account, put its key in a new `.env` variable and list it under `services.fans.seed_accounts` in `config/services.php`. The app reads keys only from the `accounts` table, so run `php artisan db:seed` again after changing one in `.env`.

The workload and crash demos run against the local fake upstream, not the paid API. For those, start `serve` and `horizon` with `FANS_API_URL=http://127.0.0.1:8081/_upstream` (in `.env` or exported in both terminals).

Run it in three terminals:

```bash
PHP_CLI_SERVER_WORKERS=8 php artisan serve --port=8081   # app UI + local fake upstream at /_upstream
php artisan horizon                                      # workers (dashboard at /horizon)
php artisan schedule:work                                # optional: runs profiles:schedule-refreshes every minute
```

| Command | What it does |
|---|---|
| `php artisan profiles:fetch onlyfans.com/madison420ivy [--account=name] [--sync]` | Registers the profile idempotently and queues a refresh. `--sync` runs it in-process. |
| `php artisan profiles:schedule-refreshes` | Queues every due profile that has no refresh pending. |
| `php artisan workload:run --handler=legacy\|v2` | The repeatable two-account workload, with a before/after report. |
| `REFRESH_CHAOS_ENABLED=true php artisan workload:crash` | Kills a worker after its database write, before the ack, then replays the job. Horizon must be started with the same variable. |
| `php artisan test` | 96 tests. |
| `REFRESH_HANDLER=legacy php artisan test tests/Feature/ProfileRefreshRegressionTest.php` | The regression suite run against the original handler, so it fails. |

UI: `/` lists profiles with Scout search; `/profiles/{username}` shows the stored data and the attempt ledger. The **Logs** link in the nav opens the log viewer (`/log-viewer`, opcodesio/log-viewer) on the daily application logs. **Commands** opens an artisan console (`/iwu`, sirmekus/iwu); like Horizon and the log viewer it is open only in the `local` environment, since the app has no logins.

### Live retrieval (OnlyFansAPI)

[`App\Repositories\OnlyFans`](app/Repositories/OnlyFans.php) calls `GET https://api.fansapi.com/api/profiles/{username}` with `Authorization: Bearer <key>`. The key is always the account's own; an account without one fails with `account has no API key` and no call is made. An "account" here is one API key. OnlyFansAPI rate limits are shared by all keys of a team (section 9), so the per-account isolation in section 4 is only real upstream when each account's key belongs to a different team.

What the client and parser do with the real response:
- **Envelope.** The body is `{"data": {...profile...}, "_meta": {...}}`. The parser unwraps `data`; `favoritedCount` is the likes counter. The full `data` object is stored; `_meta` is not.
- **Revision.** The real API has no revision field. The snapshot time stands in for it, so an older snapshot never overwrites a newer one: `_meta._cache.cached_at` for a cached response, or the `Date` header for an uncached one. A body that does carry `revision` (the incident fixtures, the fake upstream) uses that.
- **Cache vs fresh.** By default the API's cache is used: 0 credits, but the data is as old as `cached_at`. `FANS_API_FRESH=true` adds `?fresh=true`, which asks OnlyFans directly and costs a credit per request. Both count toward the rate limit.
- **Rate limits.** No `Retry-After` is documented. A 429 with `x-rate-limit-remaining-minute: 0` waits out the 60s window; other 429s use the backoff in section 4. A *successful* response reporting `remaining-minute: 0` also pauses the key for 60s, before it can earn a 429.
- **Errors.** 401 (bad key), 402 (out of credits), 404 (`ONLYFANS_COM_ERROR`, user not found) are permanent failures; 5xx and timeouts are retried.

Live run for madison420ivy ([`40-live-fansapi-fetch.txt`](docs/evidence/40-live-fansapi-fetch.txt)): `succeeded`, likes 617367, revision 1797590982 (2026-12-18T10:49:42Z), 89 profile fields stored, next refresh in 24h. An immediate second run hit the same cache snapshot and recorded `unchanged`. The API key does not appear in the logs.

The incident itself (format change, 429 storms, empty 500s) can't be triggered on the real API. It is reproduced with fixtures in the same envelope (`tests/Fixtures/upstream`, including a trimmed copy of the live response, `fansapi_live_profile.json`) and with the local fake upstream, which serves the same path and envelope and identifies accounts by their Bearer key.

---

## 2. The failure

**Symptoms:**
- The oldest waiting jobs keep getting older.
- Workers report completed jobs, yet profiles show stale or empty data.
- One busy account delays the others.
- There was no deploy, so the cause is upstream.

The original code is kept for the reproduction in [`LegacyProfileHandler`](app/Helpers/LegacyProfileHandler.php) and [`LegacyRefreshProfile`](app/Jobs/LegacyRefreshProfile.php):

| Behaviour of the original code | Consequence |
|---|---|
| Reads `likes` from `data.likes` only | The new `{"data":{"revision":11,"profile":{"likes":121000}}}` shape reads as *missing* |
| `$json['likes'] ?? 0` | A missing value becomes 0 and overwrites the last valid 120,000 |
| The job writes the parsed result straight over the row: never checks status, body or revision; always sets `last_succeeded_at` | 429 and 500 responses become "successful refreshes" with likes = 0; a late revision 10 overwrites revision 11 |
| `Http::retry(3, 1000)` inside the job | Each rate-limited job holds a worker for ~2s of `sleep`, so a noisy account fills the pool and everyone's queue age grows |
| No de-duplication, no per-account limits | Duplicate triggers double the load; one account can take every worker |

So "job completed" said nothing about the data. Horizon showed green while profiles were being zeroed.

### Evidence: the broken handler, recorded

[`tests/Feature/Incident/LegacyHandlerReproductionTest.php`](tests/Feature/Incident/LegacyHandlerReproductionTest.php) asserts what the old code does. It passes against the old code. Output: [`docs/evidence/00-legacy-handler-reproduction.txt`](docs/evidence/00-legacy-handler-reproduction.txt).

| Case (stored: likes 120000, revision 10) | Legacy result |
|---|---|
| New format `profile.likes = 121000`, revision 11 | likes **0**, revision 11, marked **success** |
| 429 without Retry-After | likes **0**, marked **success**, 3 upstream calls (blocking retries) |
| 500 with an empty body | likes **0**, data `[]`, marked **success** (ledger: HTTP 500, "succeeded") |
| Revision 11, then a late revision 10 | Goes **back** to revision 10 |
| Same refresh delivered twice | 2 upstream calls, 2 "successes" |

### Evidence: the failing test before the fix

[`tests/Feature/ProfileRefreshRegressionTest.php`](tests/Feature/ProfileRefreshRegressionTest.php) is handler-agnostic: the handler is picked with `REFRESH_HANDLER`.

```
REFRESH_HANDLER=legacy  →  Tests: 10 failed, 2 passed   (docs/evidence/01-regression-suite-against-legacy.txt)
REFRESH_HANDLER=v2      →  Tests: 12 passed             (docs/evidence/02-regression-suite-against-fixed.txt)
```

The two legacy passes are "old format still works" and "explicit zero is stored". The old code got those right by accident.

---

## 3. The fix

### 3.1 Protect the data

- **Validate before writing** ([`ProfilePayloadParser`](app/Helpers/ProfilePayloadParser.php)).
  - Both formats are accepted (`likes` at the top level, or inside `profile`; `favoritedCount` is an alias).
  - `likes` must be a JSON integer ≥ 0. Missing, negative, fractional, string and `null` values are rejected; an explicit `0` is valid.
  - `revision` must be a positive integer.
  - A `username` in the response that doesn't match the requested one is rejected.
  - Empty, truncated or oversized bodies are rejected. Bodies are capped at 1 MiB, also checked from `Content-Length` before download.
- **Classify every attempt** ([`ResponseClassifier`](app/Services/ResponseClassifier.php)).
  - Only a `200` that passes validation can produce data.
  - Everything else becomes one of: `rate_limited`, `server_error`, `timeout`, `invalid_response`, `permanent_failure`.
- **Revision-guarded write** ([`ProfileStore::accept`](app/Services/ProfileStore.php)).
  - It is a single `UPDATE … WHERE id = ? AND (revision IS NULL OR revision < ?)`, so ordering is decided by the database, not by which worker finishes last.
  - An equal revision gives `unchanged`: it counts as a successful refresh (data confirmed current), with no data change.
  - An older revision gives `stale_ignored`: nothing is overwritten.
- **Separate timestamps.**
  - `last_attempted_at`, `last_succeeded_at` and `last_failed_at` are tracked separately, plus `last_failure_reason`, `last_failure_message`, `last_failure_status` and `consecutive_failures`.
  - A failure never touches the data columns.
  - Every upstream attempt is written to the `refresh_attempts` ledger: refresh id, attempt number, outcome, HTTP status, revision, likes, duration, queue wait and job uuid. That ledger, not the queue, is the proof of a refresh.
- **No duplicate profiles.**
  - `profiles.username` has a unique index.
  - [`ProfileRegistry`](app/Services/ProfileRegistry.php) uses `createOrFirst()`, which catches the unique violation of a concurrent insert.
- **No duplicate or overlapping jobs.**
  - [`RefreshDispatcher`](app/Services/RefreshDispatcher.php) claims the profile's `pending_refresh_id` with an atomic conditional `UPDATE` before queueing, so the scheduler, manual triggers and bursts can't queue the same profile twice. A claim older than 60 minutes counts as lost and can be re-queued.
  - In the job, `WithoutOverlapping("profile-refresh:{id}")` stops two workers from running the same profile at once.
  - A redelivered job whose refresh already finished records `duplicate_skipped` and does not call the upstream.
- **Schedule.**
  - Profiles with likes > 100,000 refresh every 24h. Everything else refreshes every 72h, including exactly 100,000 and never-fetched profiles.
  - After a final failure, the retry comes sooner: 15m, 30m, 1h, … up to the normal interval.
  - `profiles:schedule-refreshes` streams due ids with `lazyById(500)` (flat memory) and skips anything pending.

### 3.2 Keep the queue moving

[`RefreshProfile`](app/Jobs/RefreshProfile.php) makes **one upstream request per execution and never sleeps in a worker**. Waiting means `release($delay)`: the job goes to Redis's delayed set and frees the worker.

| Outcome | Handling |
|---|---|
| 429 | **Account-wide** cooldown, shared by all of that account's jobs. With `Retry-After`, the header is used (capped at 15 min). Without it, the cooldown is a *full-jitter* exponential: random in [1, min(120, 2·2ⁿ⁻¹)] s. The streak grows once per cooldown episode, not once per concurrent 429. Jobs of a cooling account release themselves without calling the upstream. |
| 5xx (incl. empty body), timeout or connection error, 408 | Per-job full-jitter backoff: [1, min(60, 2·2ⁿ⁻¹)] s |
| 401/403 (account), 404/410 (profile), other 4xx | Permanent: no retry; failure recorded |
| Invalid 200 body | No retry in this refresh (a format problem is deterministic); failure recorded, old data kept, retried by the scheduler later |
| Retry limit | `max_upstream_attempts = 5` per refresh, and `retryUntil = queued + 15 min`. On exhaustion the failure is recorded and the pending claim cleared. If the worker gives up on the job, `failed()` cleans up too. |

**Account isolation** ([`AccountGate`](app/Services/AccountGate.php)):
- **Concurrency cap:** `max_concurrency` (default 2) cache-lock slots per account. However many jobs an account has queued, at most 2 workers are ever busy on it. A slot's TTL outlives the job timeout, so a killed worker frees it.
- **Pacing:** an optional `requests_per_second` per account, so recovery after a cooldown is paced instead of a burst that trips the limit again.
- **Shared cooldown:** described in the 429 row above.

### 3.3 Timeouts: how worker timeout, job timeout and `retry_after` relate

```
upstream HTTP timeout (5s, connect 2s)
  < job $timeout (REFRESH_JOB_TIMEOUT = 20s)
  < Horizon supervisor timeout (HORIZON_TIMEOUT = 25s)
  < Redis queue retry_after (REDIS_QUEUE_RETRY_AFTER = 40s)
```

- **Job `$timeout`:** a `pcntl` alarm. When it fires, the worker process kills itself (the job may be retried).
- **Supervisor `--timeout`:** the default for jobs that set no timeout. It must be at least the longest job timeout.
- **`retry_after`:** has nothing to do with the worker. When a job is reserved, Redis stores it in `queues:refresh:reserved` with a deadline of now + `retry_after`. If the job isn't acknowledged by then, *any* worker may pop it again.
  - If `retry_after` ≤ the job's running time, a second worker starts the same job while the first is still running.
  - Keeping it above the job timeout means a job is only redelivered once its first worker must be dead.

**Avoiding two workers processing the same long-running attempt:**
1. Keep the chain above ordered (and the HTTP timeout well inside the job timeout).
2. `WithoutOverlapping` per profile, with `expireAfter = job timeout + 10s`, so a crashed holder can't block forever.
3. Make the write idempotent and ordered (the revision guard) so even a duplicate can't do damage.
4. Make finished refreshes detectable (the ledger) so a redelivery is a no-op.

Production values would scale together. For example: HTTP 10s, job 30s, supervisor 45s, `retry_after` 90s.

---

## 4. Workload: before and after

`php artisan workload:run --handler=legacy|v2` is self-contained:
- It seeds two accounts. **wl-busy** has 30 profiles; **wl-calm** has 10.
- Every profile is stored with likes 120000+i at revision 10 (old format).
- The fake upstream serves the **new** format at revision 11 (likes 121000+i).
- wl-busy answers **429 without Retry-After (80%) or an empty-body 500 (20%) for 8s**, then allows **4 req/s**.
- wl-calm is healthy (~40ms latency).
- All 30 busy jobs are queued first, then 10 calm jobs, then a duplicate trigger for every calm profile.
- Pool: **4 Horizon workers** (fixed: `HORIZON_BALANCE=false`, min = max = 4), poll sleep 1s.
- v2 only: `max_concurrency` 2 per account; wl-busy paced at 3 req/s (just under the upstream's 4).
- Timings: storm 8s; each run takes 12–30s.

"Verified" means the stored row equals what the upstream served (likes 121000+i, revision 11). Raw output: [`10-workload-legacy.txt`](docs/evidence/10-workload-legacy.txt), [`11-workload-fixed.txt`](docs/evidence/11-workload-fixed.txt), [`12-workload-fixed-repeat.txt`](docs/evidence/12-workload-fixed-repeat.txt), and JSON in [`docs/evidence/workload-json`](docs/evidence/workload-json).

| Same workload | Legacy: busy | Legacy: calm | **Fixed: busy** | **Fixed: calm** | Fixed, repeat: busy / calm |
|---|---:|---:|---:|---:|---:|
| Upstream requests | 65 | 20 (duplicates ran) | 35 | 10 | 39 / 10 |
| Successful refreshes *reported* | 30 | 20 | 30 | 10 | 30 / 10 |
| Successful refreshes *verified* | **0** | **0** | **30** | **10** | 30 / 10 |
| Attempts per verified refresh | ∞ | ∞ | **1.17** | **1.00** | 1.30 / 1.00 |
| Stored rows with likes zeroed | **30** | **10** | 0 | 0 | 0 / 0 |
| Oldest waiting job age (max) | 11.7s | **11.9s** | 29.3s | **2.5s** | 30.5s / 5.2s |
| All refreshes done after | 12.2s | 12.5s | 29.5s | 3.8s | 30.1s / 4.8s |
| Upstream responses | 200×20, 429×38, 500×7 | 200×20 | 200×30, 429×5 | 200×10 | 200×30, 429×4, 500×5 / 200×10 |
| Duplicate triggers suppressed | 0 | | 10 | | 10 |

These runs were made on 2026-12-20 against the current code. Times are accurate to about ±2s: the WSL clock on this machine occasionally steps back by up to 1.8s. Counts and stored data are not affected.

An earlier legacy run the same day (`legacy-20261220-081220.json`) is not in the table: one job died on SQLite's `database is locked`, so its profile stayed pending and the run waited until its timeout. It too zeroed all 40 rows. See section 9.

How to read it:
- **Legacy** looks fast because it "finishes" every job by writing zeros. All 40 profiles were destroyed, including the 10 healthy ones, whose responses were valid but in the new format. The healthy account waited **~12s** behind the noisy one, with p50 first-attempt queue wait **11.0s**, because workers sat in `Http::retry` sleeps.
- **Fixed:**
  - The calm account finishes in **4–5s**, with a p50 queue wait of about 1.9s, while the busy account is still in its storm.
  - The busy account retries only 5–9 times in total during the storm, instead of hammering. It recovers as soon as the limit clears, at about 2 successes/s (the per-2s timeline is in the report).
  - All 40 rows are correct.
  - The busy account's oldest job is "older" than in legacy because waiting out a rate limit is honest work. 8s of storm plus 30 profiles at ≤3 req/s means ~18s at best. The remainder is backoff jitter and whole-second release granularity.

**Tuning history:**
1. The first fixed run took 54s for busy and 9s for calm, at 1.5 attempts per refresh: `v2-…004528.json`. The log showed two causes:
   - Horizon's default 3s poll `sleep` while every ready job was delayed.
   - Each concurrent 429 bumping the backoff streak, which overshot the storm.
2. Fixing those (sleep 1, slot-busy release 1s, a streak step per episode, pacing) brought it down to the level shown above.

---

## 5. Worker crash before acknowledgement

`workload:crash` ([`20-worker-crash-replay.txt`](docs/evidence/20-worker-crash-replay.txt)):
1. Queues a refresh. The upstream serves revision 11; revision 10 is stored.
2. The worker writes revision 11 to `profiles`, then `SIGKILL`s itself: before the ledger row, before clearing the pending claim, before the Redis ack. Horizon replaced pid 28462 with 30250.
3. The job stays in `queues:refresh:reserved`. After `retry_after` (40s) another worker pops it and fetches again (upstream counter 1 → 2). The revision guard sees an equal revision, so the outcome is `unchanged` and the refresh completes with one profile row and correct data.
4. The command then pushes the identical job again, with the same refresh id. The result is `duplicate_skipped` and **zero** extra upstream calls.

**What this proves:**
- A real process death between the DB write and the ack, on real Horizon and Redis, causes neither duplicate data nor a stuck profile.
- Redelivery is governed by `retry_after`.

**What it does not prove:**
- It kills at one chosen point only. Not tested: a kill mid-UPDATE (SQLite's atomic commit covers that), a kill inside the HTTP call, or the death of the whole host or Redis.
- The killed attempt's ledger row is lost, so the ledger *undercounts* attempts after crashes: the redelivery is logged as `upstream_attempt: 1`, while the upstream counter shows 2.
- It doesn't exercise Redis failover, or a network partition where a worker is alive but slower than `retry_after`. That last case is why `WithoutOverlapping` and the revision guard exist.

---

## 6. Observability

- **Logs.** The default `daily` channel writes `storage/logs/laravel-YYYY-MM-DD.log` (14 days kept) in Laravel's standard format, one line per event: `refresh.dispatched`, `refresh.deferred.account_cooldown`, `refresh.retry_scheduled`, `refresh.finished`, `refresh.finished.retries_exhausted`, `refresh.duplicate_skipped` and `refresh.job_failed`.
- **Correlation.** Laravel `Context` attaches `account_id`, `profile_id`, `refresh_id`, `job_uuid`, `queue_attempt` and `upstream_attempt` to every line. To follow one refresh:
  `grep '"refresh_id":"<id>"' storage/logs/laravel-*.log`, or search for the id in the log viewer (`/log-viewer`).
  The crash evidence includes such a trail.
- **Secrets.**
  - Account credentials (the OnlyFansAPI key) use the `encrypted:array` cast and are `$hidden`. Keys enter through `AccountSeeder`.
  - The key is attached as a Bearer token only inside the `OnlyFans` repository and is never logged.
  - The `RedactSecrets` log tap masks authorization/api_key/cookie/token/sign/x-bc/session keys as a second line of defence.
  - A test asserts that the API key is sent upstream but is never passed to the logger.
- **Metrics.**
  - `refresh_attempts` holds outcomes, attempts per refresh and queue wait.
  - Horizon covers throughput and wait times; `horizon:snapshot` is scheduled every 5 minutes.
  - `waits` alerts at 30s on `redis:refresh`.

---

## 7. Scaling: 50 million jobs per day

50M/day averages **~579 jobs/s**. That figure tells you nothing about peaks or capacity. What I would measure next:

| Measure | Why |
|---|---|
| Peak arrival rate (p99 per minute) and its shape | The scheduler bunches work. All profiles added at the same time come due at the same time, every 24h or 72h. |
| Job duration distribution (p50/p99), mostly upstream latency | Concurrency needed ≈ arrival rate × duration. At 579/s × 0.3s ≈ 175 busy workers on average; at peak × p99 it is several times that. |
| Retry amplification (attempts / refresh, per account) | 1.2–1.3 in the workload. During an upstream incident it multiplies load exactly when capacity is lowest. |
| Released/deferred executions per real attempt | Each deferral is a pop, a DB read and a release. A cooling account with 100k queued jobs churns Redis. |
| DB writes/s and lock waits | Each attempt is ≥1 profile UPDATE, 1 ledger INSERT and the pending-claim updates: about 3–4 writes per refresh, so 2–3k writes/s at average. |
| Redis memory, ops/s and the delayed-set size | Delayed jobs sit in one ZSET per queue, and `migrate` moves them in batches on every pop. |
| Upstream per-account limits and the largest accounts | Accounts with the most profiles set the minimum drain time for their own work, however many workers there are. |

**Likely first bottleneck in this solution: the database write path, then deferral churn.**
- SQLite serializes writers, which is fine for this exercise and a non-starter at 2–3k writes/s.
- After moving to MySQL or Postgres, the per-attempt ledger INSERT and the pending-claim UPDATEs dominate.
- The second limit is the release-and-repoll pattern for cooling or paced accounts: hot accounts generate many cheap but non-free queue operations.

**Evidence I would collect:**
- DB commit latency and lock waits per statement.
- Redis `INFO commandstats` (`ZADD`, `EVALSHA` for `migrate`).
- The deferred-to-attempt ratio from the logs.
- Horizon wait time per queue during a synthetic burst on staging, at 2–3× the expected peak.

**First change I would make:**
1. Move to MySQL/Postgres.
2. Batch the ledger (write to Redis streams or ClickHouse, keep only `last_*` on the profile).
3. Stop dispatching work that can't run: the scheduler checks the account cooldown and per-account in-flight count and queues only what the account can take now (a per-account token bucket at dispatch time), instead of queueing everything and having jobs release themselves.
4. Spread `next_refresh_at` with jitter so 24h/72h cohorts don't align.

A small local workload like the one above is not evidence that the system handles 50M/day.

---

## 8. Production plan

**First 15 minutes:**
1. Check Horizon: wait time and throughput per queue, failed jobs, process count.
2. Check the upstream response mix by status and account: the ledger, or `grep refresh.finished` in the logs.
3. Check how many profiles changed to likes = 0 or lost data since the incident began: `updated_at > T AND likes = 0`, compared with yesterday's snapshot or backup.
4. Mitigate. In order of safety:
   - Pause the noisy accounts' scheduling, or pause the refresh supervisor (`horizon:pause-supervisor`) **to stop further data loss**.
   - If needed, reduce concurrency for affected accounts.
5. Snapshot the `profiles` table before anything else writes to it.

**Rollout:**
1. Deploy migrations (additive) first.
2. Deploy the code with `REFRESH_HANDLER=v2`.
3. `php artisan horizon:terminate`, so workers restart gracefully and finish current jobs.
4. Run the scheduler on a small account cohort first. Watch the outcomes mix and verified refreshes for 15–30 minutes, then enable it for all.
5. Restore zeroed profiles from the pre-incident snapshot. After the fix, the revision guard prevents a restored older revision from overwriting newer data, so restore with the original revision.

**Roll back if:**
- verified refreshes per minute drop below pre-incident levels, or
- `invalid_response` exceeds a few percent (the parser rejects a third shape we haven't seen), or
- DB or Redis latency climbs.

Rolling back means returning to the previous release but **keeping the refresh supervisor paused**. The legacy handler destroys data in the new format, so it must not run unpaused.

**Verify recovery:**
- Horizon wait time on `refresh` drops back under its SLO.
- `attempts per verified refresh` is near 1.
- No new likes = 0 rows without an explicit upstream 0.
- `last_succeeded_at` is advancing for both large and small accounts.
- Spot-check a few profiles against the upstream directly.

---

## 9. Remaining limits and what's not done

- **Live retrieval was verified for one profile** (madison420ivy) on the free plan. The incident behaviour, the workloads and the crash demo ran against fixtures and the local fake upstream, because the real API can't be made to misbehave on demand.
- **The revision is a snapshot time, not an upstream version.** Two cached responses with the same `cached_at` are treated as the same data (`unchanged`). With the default cached mode, data can be as old as the API's cache; use `FANS_API_FRESH=true` when freshness matters more than credits.
- **Rate limits are per API key (team), not per OnlyFans account.** Several accounts sharing one key share one limit, and the per-account gate doesn't know that. Give each account its own key, or one account per key.
- **The 60s quota pause is a fixed upper bound.** The docs don't say when the minute window resets.
- **SQLite with WAL** is used for the demo. It allows one writer at a time: in one of four workload runs on 2026-12-20, a legacy job failed with `database is locked` after waiting for the write lock. The fixed job is retried by the queue if that happens; the legacy one (`tries = 1`) is lost. During development, running `migrate:fresh` while Horizon workers held the database open corrupted it, and it had to be recreated. Use MySQL or Postgres for anything real.
- The **ledger undercounts attempts** lost to a hard crash (section 5).
- **Pacing granularity is whole seconds** (`release()` takes integer seconds, and the limiter window is 1s). Paced accounts reach ~2/s against a configured 3/s.
- An `invalid_response` is not retried within the same refresh, and a **new third format** would be rejected (safely) until the parser learns it. Alerting on the `invalid_response` rate is the intended guard, but it isn't wired up.
- Scout uses the `database` engine (a `LIKE` search). It is enough for the exercise; Meilisearch or Typesense would be the production choice.
- No authentication on the UI. Horizon's dashboard uses its default gate: open only in `local`.
- **Account cooldown and pacing state lives in the cache store (Redis).** If Redis is flushed, isolation state resets, which is safe but forgets backoff.

## 10. Time spent

About 3 hours in total, with AI assistance. That covers:
- reading the task and setting up the repository,
- reproducing the incident, then the fixed job and its tests,
- running and tuning the workloads and the crash demo,
- live retrieval through OnlyFansAPI,
- review and restructuring, account seeding and logging,
- the log viewer and artisan console,
- this README.

See [AI.md](AI.md).

## Layout

```
app/Data/                    FetchResult, ParsedProfile, Classification (DTOs)
app/Enum/                    AttemptOutcome
app/Exceptions/              InvalidProfileResponse, MissingApiKey
app/Repositories/            OnlyFans (OnlyFansAPI client: one request, no retries)
app/Helpers/                 ProfilePayloadParser (validates both formats), LegacyProfileHandler (reproduction)
app/Services/                ResponseClassifier, ProfileStore (revision-guarded writes), AccountGate, RefreshDispatcher, RefreshSchedule, AttemptLedger, ProfileRegistry
app/Support/                 FakeUpstream (local upstream simulation), Backoff, RedactSecrets (log tap)
app/Jobs/                    RefreshProfile (fixed), LegacyRefreshProfile (reproduction)
routes/fake-upstream.php     serves the fake upstream (state in Redis)
app/Console/Commands/        profiles:fetch, profiles:schedule-refreshes, workload:run, workload:crash
config/refresh.php           job, retry and schedule settings
config/services.php          `fans`: OnlyFansAPI URL, timeouts, seeded keys
tests/Feature/Incident/      what the broken handler does
tests/Feature/ProfileRefreshRegressionTest.php   handler-agnostic regression suite
tests/Fixtures/upstream/     recorded response fixtures
docs/evidence/               test runs, workload reports, crash/replay run, live OnlyFansAPI fetch
```
