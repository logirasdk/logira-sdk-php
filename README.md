# logira-sdk-php

Official PHP client library for the [Logira](https://logirasdk.com) logging API.

## Requirements

- PHP 8.1 or higher
- `ext-curl`
- `ext-mbstring`

## Installation

```bash
composer require logira/logira-sdk-php
```

No external runtime dependencies — the library uses PHP's built-in `ext-curl` for HTTP and `ext-mbstring` for UTF-8 safety.

## Quick start

```php
<?php

require 'vendor/autoload.php';

use Logira\Logger;

$logger = new Logger(
    apiKey: 'lgr_live_your64hexkeyhere...',
    service: 'my-service',
);

$logger->info('Application started');
$logger->warn('Cache miss', ['key' => 'user:42']);
$logger->error('Payment failed', ['order_id' => 99], 'trace-abc-123');
$logger->debug('Query executed', ['sql' => 'SELECT ...', 'ms' => 12]);
```

Logs are buffered in memory and flushed automatically when the batch size is reached, the flush interval elapses, or the process exits. No manual teardown is needed in most cases.

## Configuration

Always use **named arguments** when constructing `Logger`. The parameter order could cause silent bugs if positional arguments are used (for example, passing a service name where the endpoint is expected).

```php
$logger = new Logger(
    apiKey:         'lgr_live_...',
    service:        'payments',
    batchSize:      50,
    flushInterval:  10.0,
    timeoutSeconds: 15,
);
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$apiKey` | `string` | — | **Required.** Must match `/^lgr_(sandbox\|live)_[0-9a-f]{64}$/`. Throws `InvalidArgumentException` on invalid value. |
| `$endpoint` | `string` | `https://api.logirasdk.com` | Base URL for the Logira API. Must use `http` or `https` scheme. |
| `$batchSize` | `int` | `20` | Number of log entries that triggers an automatic flush. Must be `>= 1`. |
| `$flushInterval` | `float` | `5.0` | Maximum seconds between flushes (checked lazily on each log call). Must be `> 0`. |
| `$service` | `string\|null` | `null` | Default service name attached to every log entry. Can be overridden per entry. |
| `$timeoutSeconds` | `int` | `10` | Total cURL request timeout in seconds. Must be `>= 1`. Connect timeout is capped separately at `min(3, $timeoutSeconds)`. |

## Log levels

The library provides four named helpers plus a `custom` method for arbitrary levels.

```php
$logger->info(string $message, ?array $metadata = null, ?string $traceId = null);
$logger->warn(string $message, ?array $metadata = null, ?string $traceId = null);
$logger->error(string $message, ?array $metadata = null, ?string $traceId = null);
$logger->debug(string $message, ?array $metadata = null, ?string $traceId = null);

// Arbitrary level string
$logger->custom(string $level, string $message, ?array $metadata = null, ?string $traceId = null);
```

**Metadata** must be a JSON-serialisable array. Non-serialisable values (resources, circular references, `INF`, `NAN`) cause that individual entry to be dropped — the rest of the queue is unaffected.

**Trace IDs** are passed through verbatim and can be used to correlate log entries across services.

```php
$logger->error(
    'Database connection failed',
    ['host' => 'db-primary', 'attempt' => 3],
    'req-' . bin2hex(random_bytes(8)),
);

$logger->custom('audit', 'User role changed', ['from' => 'viewer', 'to' => 'admin']);
```

## Batching and flushing

Log entries are queued in memory. A flush is triggered automatically when either condition is met:

- The queue reaches `$batchSize` entries.
- More than `$flushInterval` seconds have elapsed since the last flush (checked on each `info`, `warn`, `error`, `debug`, or `custom` call).

To flush immediately — for example, before forking or at a checkpoint — call `flush()` directly:

```php
$logger->flush();
```

A single `flush()` call drains the entire queue, including any previously failed batch that is awaiting a retry.

**Queue cap:** the in-memory queue is limited to 5 000 entries per instance. Entries that arrive when the queue is full are dropped and a message is written to the PHP error log.

## Retry behaviour

Failed HTTP requests are retried up to 3 times before the batch is permanently dropped:

- **Retriable failures** (network errors, 5xx responses, HTTP 429): the batch is held and retried on the next flush.
- **Permanent failures** (4xx responses other than 429): the batch is dropped immediately without consuming the retry budget.

After 3 consecutive retriable failures the batch is dropped and a message is written to the PHP error log.

## Shutdown

The constructor registers a `register_shutdown_function` callback that performs a final flush when the PHP process exits. This covers normal script completion, fatal errors, and `exit()` calls.

No manual `close()` or `flush()` call is required at the end of a script. If you need an explicit flush before a long-running operation, call `flush()` directly.

```php
// Fine — shutdown handler flushes automatically
$logger->info('Job complete');
// exit or end of script
```

```php
// Explicit flush before a fork or external call
$logger->info('Pre-fork checkpoint');
$logger->flush();
pcntl_fork();
```

## Environment detection

The SDK reads `APP_ENV` from the environment once at construction and attaches the value to every log entry. Hostname is detected via `gethostname()` and also captured at construction time.

```bash
APP_ENV=production php worker.php
```

Both values are sanitised (invalid UTF-8 bytes replaced, length capped) before use.

## Raw HTTP API

If you prefer to send logs without the SDK, the ingestion endpoint accepts JSON over HTTP:

```bash
curl -X POST https://api.logirasdk.com/v1/logs/batch \
  -H "Content-Type: application/json" \
  -H "x-api-key: lgr_live_your64hexkeyhere..." \
  -d '{
    "logs": [
      {
        "level": "info",
        "message": "Hello from curl",
        "service": "my-service",
        "created_at": "2026-12-24T10:00:00.000Z"
      }
    ]
  }'
```

The batch endpoint accepts 1–100 entries per request. For a single entry use `POST /v1/logs/create` with the log object at the top level instead of inside a `logs` array.

The API key can also be passed as a query parameter (`?api_key=lgr_live_...`) for environments where setting request headers is not possible, such as `navigator.sendBeacon` in browsers.

## Running tests

```bash
composer install
composer test
```

## Sending test logs

Set `LOGIRA_API_KEY` to a sandbox key and run the consume-test script to send 80 logs across four services:

```bash
LOGIRA_API_KEY=lgr_sandbox_... php scripts/consume-test.php
```
