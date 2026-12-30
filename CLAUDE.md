# CLAUDE.md — logira-sdk-php

PHP client library for the Logira logging API.

## Package

- Composer: `logirasdk/logira-sdk-php`
- Namespace: `Logira\`
- Entry point: `src/Logger.php`

## Commands

```bash
composer install              # install dependencies (phpunit + ext-mbstring)
composer test                 # run unit tests (alias for vendor/bin/phpunit)
vendor/bin/phpunit            # run unit tests directly
php scripts/consume-test.php  # send 80 test logs across 4 services (set LOGIRA_API_KEY env var first)
```

## Structure

```
src/
  Logger.php        # main Logger class
  LogEntry.php      # value object serialised in each batch
  LogLevel.php      # backed enum: Info, Warn, Error, Debug
scripts/
  consume-test.php  # 80 logs across 4 services; warns on stderr if LOGIRA_API_KEY not set
tests/
  LoggerTest.php    # PHPUnit 10 tests (TestLogger + FakeClockTestLogger subclasses)
phpunit.xml         # test suite config
```

## Constructor signature

```php
new Logger(
    string  $apiKey,                                   // required
    string  $endpoint       = 'https://api.logirasdk.com', // must be http/https, no newlines
    int     $batchSize      = 20,                       // >= 1
    float   $flushInterval  = 5.0,                      // seconds, > 0
    ?string $service        = null,
    int     $timeoutSeconds = 10,                       // >= 1; also caps CURLOPT_CONNECTTIMEOUT at 3s
)
```

Always use **named arguments** — positional callers risk silently passing `$service` as `$endpoint`.

`$apiKey` must match `/^lgr_(sandbox|live)_[0-9a-f]{64}$/`; the constructor throws `InvalidArgumentException` for any invalid value.

`$service` is `mb_scrub`'d and truncated to `MAX_SERVICE_LENGTH` at construction; empty string after scrub coerces to `null`.

`APP_ENV` and `gethostname()` are read **once at construction** and cached as `private readonly` properties — never re-read on every log call. The hostname is `mb_scrub`'d and truncated to `MAX_HOSTNAME_LENGTH` (253) before caching; `gethostname() === false` **and** `gethostname() === ''` both coerce to `null` (consistent with how empty `$service` and `APP_ENV=""` coerce to `null`).

## Architecture

- Logs enqueued in `$queue` (in-memory); auto-flushed when `count($queue) >= batchSize` **or** `now() - lastFlushAt >= flushInterval` (checked lazily on each log call)
- `flush()` loops internally via private `flushOnce()` until both `$retryBatch` and `$queue` are empty or a retriable failure occurs — a single explicit `flush()` drains all available work on the success path
- `register_shutdown_function` triggers a final flush on process exit via `protected triggerShutdownFlush()`
- No external HTTP library — uses built-in `ext-curl` and `ext-mbstring`
- Monotonic clock via `hrtime(true) / 1_000_000_000.0` — unaffected by NTP adjustments

## Retry semantics

- A failed batch is stored in `$retryBatch` (separate from `$queue`) with its own `$retryCount`
- `flush()` services `$retryBatch` before `$queue` so each batch has an **independent** retry budget
- After `MAX_FLUSH_RETRIES = 3` consecutive retriable failures the batch is **dropped** and an `error_log` message is emitted; `$retryCount` resets to 0
- **Permanent failures** (4xx excl. 429): `sendBatch` returns `null` — batch dropped immediately, no retry budget consumed
- **Retriable failures** (network error, 5xx, 429): `sendBatch` returns `false` — enters retry budget
- On shutdown (`$shuttingDown = true`): `$retryBatch` and `$queue` are merged, sent once; on failure all entries are dropped — no re-enqueue at exit

## Constants (src/Logger.php)

| Constant | Value | Purpose |
|---|---|---|
| `MAX_QUEUE_SIZE` | 5 000 | Per-instance in-memory queue cap; overflow dropped via `error_log` |
| `MAX_FLUSH_RETRIES` | 3 | Max consecutive retriable failures before a batch is dropped |
| `ENV_MAX_LENGTH` | 64 | `APP_ENV` truncation limit (multibyte-safe via `mb_substr`) |
| `MAX_LEVEL_LENGTH` | 32 | `custom()` level truncation limit (multibyte-safe via `mb_substr`) |
| `MAX_MESSAGE_LENGTH` | 32 768 | Log message truncation limit |
| `MAX_TRACE_ID_LENGTH` | 256 | `traceId` truncation limit |
| `MAX_SERVICE_LENGTH` | 128 | `$service` truncation limit |
| `MAX_HOSTNAME_LENGTH` | 253 | `gethostname()` result truncation limit (RFC 1123 max) |

## Overridable hooks (for subclassing / testing)

| Method | Purpose |
|---|---|
| `protected sendBatch(array $batch): ?bool` | Override to intercept batches in tests. Returns `true` (success), `false` (retriable), `null` (permanent). **Do not call any log/flush methods from within this override** — re-entrancy is not tested. |
| `protected now(): float` | Override with a fake clock to make timer tests deterministic (`FakeClockTestLogger` pattern). |
| `protected readHostname(): string\|false` | Override to inject a fake hostname (e.g. `''` or `false`) without relying on the real `gethostname()`. |
| `protected registerShutdown(): void` | Override as a no-op in test doubles to prevent `register_shutdown_function` accumulation across tests. |
| `protected triggerShutdownFlush(): void` | Sets `$shuttingDown = true` then calls `flush()`. Call from test doubles via `simulateShutdown()` to exercise the shutdown path without a real process exit. |

## Test doubles (tests/LoggerTest.php)

**`TestLogger`** — base test double. Overrides `sendBatch` to capture calls in `$this->calls[]`, overrides `registerShutdown` to no-op. `$returnSuccess` (public, type `bool|null`) controls the return value. Exposes `simulateShutdown()` which calls `$this->triggerShutdownFlush()`.

**`FakeClockTestLogger`** — extends `Logger` directly. Overrides `now()` to return `$this->clock` (a public `float`). Advance `$clock` manually in tests for deterministic timer-based flush coverage.

## Security properties

- `$apiKey` regex-validated at construction — CRLF injection in the curl header is structurally impossible for a valid key; `curl_errno()` is logged on failure, never `curl_error()` (some platforms include request headers, exposing the key)
- `CURLOPT_SSL_VERIFYPEER => true` and `CURLOPT_SSL_VERIFYHOST => 2` are set explicitly
- `CURLOPT_NOSIGNAL => true` prevents curl from sending `SIGALRM` — required for safe timeout handling in PHP-FPM, Swoole, and ReactPHP
- `CURLOPT_CONNECTTIMEOUT` is set independently (`min(3, $timeoutSeconds)`) so a hung DNS lookup cannot consume the full request timeout
- `$endpoint` scheme is whitelisted to `http`/`https`; newlines (`\r`, `\n`) and null bytes (`\0`) rejected — prevents `file://` SSRF, header injection, and silent cURL URL truncation at null bytes
- `APP_ENV`, `$service`, hostname, log messages, `traceId`, and custom log levels are all `mb_scrub`'d and truncated before use — no raw non-UTF-8 bytes reach the wire
- Metadata is pre-validated in `enqueue()` with `JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE` at depth cap 509 — a non-serialisable value (resource, circular reference, `INF`/`NAN` float) or too-deeply-nested value drops only that entry, not an entire batch

## Gotchas

- **`curl` and `mbstring` must be enabled** in `php.ini` (`ext-curl`, `ext-mbstring` declared in `composer.json`; `ext-json` is bundled and mandatory since PHP 8.0 — not listed)
- **`APP_ENV=0` is valid** — the value is guarded by `is_string()`, not truthiness, so the string `"0"` is not discarded
- **Endpoint scheme check is case-sensitive** — `parse_url` returns the scheme as-is; `"HTTP://..."` is rejected. In practice all callers use lowercase schemes.
- **Null bytes in `$endpoint` are rejected** — cURL (a C library) truncates strings at `\0`, so a URL like `"https://ok.com\x00.evil.com"` would pass newline validation but send the request to `ok.com`. The constructor rejects `\0` alongside `\r`/`\n`.
- **Metadata depth cap is 509, not 512** — `sendBatch` wraps entries 3 levels deep (`{"logs":[{<entry>}]}`), so the standalone pre-validation in `enqueue()` uses depth 509. A value that passes 509 will never exceed 512 in the batch envelope. Using 512 here would allow entries that throw in `sendBatch`, causing silent retries-then-drop instead of a clean early reject.
- **`INF` and `NAN` in metadata are dropped at enqueue time** — `json_encode` raises `JSON_ERROR_INF_OR_NAN` for these values; the `JsonException` is caught in `enqueue()` and only that entry is dropped.
- **Objects inside `metadata` arrays** are stored by PHP COW reference — mutating an object after logging can alter the pending batch. Use scalar/array-only metadata to avoid this.
- **`$retryBatch` is `null` when `sendBatch` is called** — the field is cleared before the call so overrides can safely inspect it if needed
- **`flush()` stops at the first retriable failure** — when `$retryBatch` keeps failing, fresh queue entries accumulate until the next `enqueue()` trigger or explicit `flush()`; shutdown always drains everything in one shot
- **`$shuttingDown` is permanent once set** — after `triggerShutdownFlush()` completes, `$shuttingDown` stays `true`. Entries enqueued after shutdown (e.g. from a shutdown-function registered after the logger's) are still accepted into `$queue` and will be flushed via the one-shot shutdown path on the next `flush()` call — no re-enqueue on failure.
