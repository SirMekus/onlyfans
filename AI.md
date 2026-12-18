# AI usage

## Tools

- **Claude Code (Claude Opus 5.5) in VS Code.** It read the task page, wrote the code, tests and docs, ran every command, and read the results.
- **Laravel Boost** (installed as the project's guidelines ask). It provided the Laravel 13, Horizon, Scout and Pest conventions used here.
- Standard tooling: `php artisan test` (Pest), Pint, Horizon, `redis-server`.

## What I checked, rather than trusting

- **Test results:** every number in the README comes from a command that was actually run. The raw output is in `docs/evidence/`.
- **The incident:**
  - The legacy handler was run on its own (`tests/Feature/Incident`).
  - The regression suite was run against it and fails 10 of 12, then against the fix, where it passes 12 of 12.
- **The workload:** stored rows are checked against what the fake upstream served (likes and revision), not only against queue or ledger "success".
- **The crash test:** the worker pid really changes (SIGKILL; Horizon restarts it). The job comes back only after `retry_after`. The log trail for that refresh is in the evidence file.
- **Framework behaviour, checked in source rather than assumed:**
  - Horizon's process count with `balance=false` is `floor((min+max)/2)`, so a setting of `maxProcesses=4` alone ran 1–2 workers.
  - Laravel's `env('X')` turns the string `"false"` into a boolean.
  - `RedisQueue::size()` counts ready, delayed and reserved jobs.

## Wrong turns and incorrect suggestions caught

1. **Redis password.** `.env` had `REDIS_PASSWORD=null`, and the first attempt set a project Redis to require the literal password "null". Laravel reads `null` as no password, so every connection failed with `NOAUTH`. Fixed by running the project Redis without a password, bound to localhost.
2. **Test helper name clash.** A test helper named `fixture()` collided with a function Pest already defines. Renamed to `upstreamFixture()`.
3. **False test failures from timestamps.** Factory times carry microseconds; SQLite stores whole seconds. Fixed by refreshing models and freezing time to the second.
4. **The first fixed workload looked like a win but wasn't good enough.** The healthy account still waited 9s, and the busy one took 54s at 1.5 attempts per refresh. Reading the per-job log showed two causes:
   - workers idled in Horizon's default 3s poll sleep while every ready job was delayed;
   - each concurrent 429 bumped the backoff streak, so the cooldown overshot the storm.

   Both were fixed. The final numbers are 2.5s for the healthy account and about 1.2 attempts per refresh.
5. **Corrupted database.** Running `migrate:fresh` while Horizon workers held the SQLite file corrupted it (`database disk image is malformed`). The file was recreated, and this is listed as a limit in the README.
6. **A demo that proved nothing at first.** The first single-profile 429 demo showed no 429s at all:
   - the 3s storm ran out while the commands were booting;
   - after the database rebuild, the `default` account had lost the header the fake upstream uses to identify it.

   Both were caught by reading the attempt ledger before accepting the output. It was rerun with a 15s storm.
7. **A real bug found while writing tests.** The `Retry-After` HTTP-date parsing used an absolute time difference, so a date in the past produced a positive delay. Fixed, with a test.
8. **Live retrieval.** I first tried to call onlyfans.com directly by computing its request signatures. The assistant's safety policy blocked that, and the task's own API turned out to be the intended route: [OnlyFansAPI](https://docs.onlyfansapi.com). The client was switched to `GET /api/profiles/{username}` with a Bearer key, and the empty `RequestSigner` interface was removed. Before writing the parser, I made three probe calls (cached, `?fresh=true`, unknown user) to see the real envelope, `_meta` and error shapes instead of guessing from the docs. That showed there is no revision field, and that an uncached response has no `cached_at`, which is why the revision falls back to the `Date` header.

## Not verified

- Live retrieval beyond one profile (madison420ivy, free plan). A real 429 or 402 from OnlyFansAPI was never seen; their handling is tested with fixtures only.
- MySQL or Postgres: everything ran on SQLite with WAL.
- Horizon's auto-balancing mode: all workloads used a fixed pool of 4 workers.
- Multiple hosts, Redis failover, network partitions, and load anywhere near 50M jobs/day.
- Real network timeouts: they are simulated with `ConnectionException` in tests, and the fake upstream never hangs.
- The early `Content-Length` abort in the `OnlyFans` repository: `Http::fake` doesn't run Guzzle's `on_headers` hook, so only the classifier's handling of it is tested.
- The UI: only smoke-tested with `curl` (list, search and detail pages render).
