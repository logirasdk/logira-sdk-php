<?php

declare(strict_types=1);

namespace Logira;

class Logger
{
    private const MAX_QUEUE_SIZE      = 5_000;
    private const MAX_FLUSH_RETRIES   = 3;
    private const ENV_MAX_LENGTH      = 64;
    private const MAX_LEVEL_LENGTH    = 32;
    private const MAX_MESSAGE_LENGTH  = 32_768;
    private const MAX_TRACE_ID_LENGTH = 256;
    private const MAX_SERVICE_LENGTH  = 128;
    private const MAX_HOSTNAME_LENGTH = 253;

    private readonly string  $apiKey;
    private readonly string  $endpoint;
    private readonly int     $batchSize;
    private readonly float   $flushInterval;
    private readonly ?string $service;
    private readonly ?string $environment;
    private readonly ?string $hostname;
    private readonly int     $timeoutSeconds;

    /** @var LogEntry[] */
    private array $queue = [];

    /**
     * The in-flight batch that failed its last send attempt, held separately
     * from $queue so fresh entries always get their own independent retry budget.
     *
     * @var LogEntry[]|null
     */
    private ?array $retryBatch = null;
    private int    $retryCount  = 0;

    private float $lastFlushAt;
    private bool  $shuttingDown = false;

    public function __construct(
        string  $apiKey,
        string  $endpoint       = 'https://api.logirasdk.com',
        int     $batchSize      = 20,
        float   $flushInterval  = 5.0,
        ?string $service        = null,
        int     $timeoutSeconds = 10,
    ) {
        if (!preg_match('/^lgr_(sandbox|live)_[0-9a-f]{64}$/', $apiKey)) {
            throw new \InvalidArgumentException(
                'Logira: apiKey must match lgr_(sandbox|live)_<64 hex chars>.'
            );
        }
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('Logira: batchSize must be >= 1.');
        }
        if ($flushInterval <= 0.0) {
            throw new \InvalidArgumentException('Logira: flushInterval must be > 0.');
        }
        if (str_contains($endpoint, "\r") || str_contains($endpoint, "\n") || str_contains($endpoint, "\0")) {
            throw new \InvalidArgumentException('Logira: endpoint must not contain newlines or null bytes.');
        }
        $scheme = parse_url($endpoint, PHP_URL_SCHEME);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException('Logira: endpoint must use http or https.');
        }
        if ($timeoutSeconds < 1) {
            throw new \InvalidArgumentException('Logira: timeoutSeconds must be >= 1.');
        }

        $this->apiKey        = $apiKey;
        $this->endpoint      = rtrim($endpoint, '/');
        $this->batchSize     = $batchSize;
        $this->flushInterval = $flushInterval;

        // Sanitize service: scrub invalid UTF-8, enforce length cap, coerce '' → null.
        if ($service !== null) {
            $sanitizedService = mb_substr(mb_scrub($service, 'UTF-8'), 0, self::MAX_SERVICE_LENGTH, 'UTF-8');
            $this->service    = $sanitizedService !== '' ? $sanitizedService : null;
        } else {
            $this->service = null;
        }

        // Cache APP_ENV once — it never changes at runtime. Reading it on every enqueue
        // would issue a libc getenv() syscall for every single log entry.
        $rawEnv = $_ENV['APP_ENV'] ?? getenv('APP_ENV');
        if (is_string($rawEnv)) {
            $sanitizedEnv      = mb_substr(mb_scrub($rawEnv, 'UTF-8'), 0, self::ENV_MAX_LENGTH, 'UTF-8');
            $this->environment = $sanitizedEnv !== '' ? $sanitizedEnv : null;
        } else {
            $this->environment = null;
        }

        // Cache hostname once — it never changes within a process lifetime.
        // Coerce false (gethostname failure) and '' (empty result) to null, matching
        // the service/environment empty-string coercion above.
        $rawHostname = $this->readHostname();
        if ($rawHostname !== false && $rawHostname !== '') {
            $sanitizedHostname = mb_substr(mb_scrub($rawHostname, 'UTF-8'), 0, self::MAX_HOSTNAME_LENGTH, 'UTF-8');
            $this->hostname    = $sanitizedHostname !== '' ? $sanitizedHostname : null;
        } else {
            $this->hostname = null;
        }

        $this->timeoutSeconds = $timeoutSeconds;
        $this->lastFlushAt    = $this->now();

        $this->registerShutdown();
    }

    public function info(string $message, ?array $metadata = null, ?string $traceId = null): void
    {
        $this->enqueue(LogLevel::Info->value, $message, $metadata, $traceId);
    }

    public function warn(string $message, ?array $metadata = null, ?string $traceId = null): void
    {
        $this->enqueue(LogLevel::Warn->value, $message, $metadata, $traceId);
    }

    public function error(string $message, ?array $metadata = null, ?string $traceId = null): void
    {
        $this->enqueue(LogLevel::Error->value, $message, $metadata, $traceId);
    }

    public function debug(string $message, ?array $metadata = null, ?string $traceId = null): void
    {
        $this->enqueue(LogLevel::Debug->value, $message, $metadata, $traceId);
    }

    public function custom(string $level, string $message, ?array $metadata = null, ?string $traceId = null): void
    {
        // Scrub before substr so multibyte sequences don't straddle the truncation boundary.
        $sanitized = mb_substr(mb_scrub($level, 'UTF-8'), 0, self::MAX_LEVEL_LENGTH, 'UTF-8');
        if ($sanitized === '') {
            error_log('[logira-sdk] custom() called with empty or un-representable level; entry dropped');
            return;
        }
        $this->enqueue($sanitized, $message, $metadata, $traceId);
    }

    /**
     * Flush all buffered entries to the API.
     *
     * Loops through flushOnce() until nothing remains or a retriable failure
     * occurs — so a single explicit flush() drains both a pending retry batch
     * and the live queue in the success path.  Stops at the first failure so
     * the retry budget is not consumed in one call.
     */
    public function flush(): void
    {
        // On shutdown: send everything in one shot and drop any failures — no re-enqueue.
        if ($this->shuttingDown) {
            $batch = array_merge($this->retryBatch ?? [], $this->queue);
            $this->retryBatch = null;
            $this->retryCount = 0;
            $this->queue      = [];
            if ($batch === []) {
                return;
            }
            $this->lastFlushAt = $this->now();
            try {
                $success = $this->sendBatch($batch);
            } catch (\Throwable $e) {
                error_log('[logira-sdk] flush error: ' . $e->getMessage());
                $success = false;
            }
            if (!$success) {
                error_log(sprintf('[logira-sdk] dropped %d log(s) on shutdown', count($batch)));
            }
            return;
        }

        // Keep flushing until there is nothing left or a retriable failure occurs.
        // Stopping on failure avoids an immediate retry storm — the failed batch
        // is held in $retryBatch and will be reattempted on the next flush() or enqueue().
        while ($this->flushOnce()) {
            if ($this->retryBatch !== null) {
                break; // retriable failure — let the retry budget handle it
            }
        }
    }

    /**
     * Sends exactly one batch (either the pending retry batch or one drain of the
     * queue).  Returns true if there was work to do (regardless of success), false
     * if both $retryBatch and $queue were empty.
     */
    private function flushOnce(): bool
    {
        // Service the retry batch before fresh entries so each batch has its own
        // independent retry budget and new entries are never contaminated by a prior
        // batch's failure count.
        if ($this->retryBatch !== null) {
            $batch            = $this->retryBatch;
            $this->retryBatch = null;
            // $retryCount carries the existing failure tally for this specific batch
        } elseif ($this->queue !== []) {
            $batch            = $this->queue;
            $this->queue      = [];
            $this->retryCount = 0;  // fresh batch — clean slate
        } else {
            return false;
        }

        // Stamp before the network call so the interval is not inflated by curl latency.
        $this->lastFlushAt = $this->now();

        try {
            $result = $this->sendBatch($batch);
        } catch (\Throwable $e) {
            // enqueue() pre-validates metadata (depth capped at 509) so nesting-depth
            // failures are caught before batching; remaining exception sources are
            // non-serialisable state introduced between enqueue() and flush(), or a
            // sendBatch override that throws.
            error_log('[logira-sdk] flush error: ' . $e->getMessage());
            $result = false;
        }

        if ($result === null) {
            // Permanent failure (4xx excl. 429) — retrying will never succeed; drop immediately.
            $this->retryCount = 0;
            error_log(sprintf('[logira-sdk] dropped %d log(s) — permanent server rejection', count($batch)));
        } elseif ($result === false) {
            // Retriable failure (network error, 5xx, or 429 rate-limit).
            if ($this->retryCount < self::MAX_FLUSH_RETRIES) {
                $this->retryCount++;
                $this->retryBatch = $batch;
            } else {
                $this->retryCount = 0;
                error_log(sprintf('[logira-sdk] dropped %d log(s) after %d failed flush attempts', count($batch), self::MAX_FLUSH_RETRIES + 1));
            }
        } else {
            $this->retryCount = 0;
        }

        return true;
    }

    private function enqueue(string $level, string $message, ?array $metadata, ?string $traceId = null): void
    {
        if (count($this->queue) >= self::MAX_QUEUE_SIZE) {
            error_log('[logira-sdk] queue full; dropping log entry');
            return;
        }

        // Pre-validate metadata in isolation so a non-serialisable value drops only this
        // entry instead of poisoning an entire batch later in sendBatch.
        // Depth cap is 509 (not the default 512) because sendBatch wraps the metadata
        // 3 levels deep: {"logs":[{<entry>}]} — depth 512 would pass here but throw
        // in sendBatch, causing silent retries-then-drop instead of a clean early reject.
        if ($metadata !== null) {
            try {
                json_encode($metadata, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE, 509);
            } catch (\JsonException $e) {
                error_log('[logira-sdk] metadata not JSON-encodable; entry dropped: ' . $e->getMessage());
                return;
            }
        }

        $this->queue[] = new LogEntry(
            level:       $level,
            message:     mb_substr(mb_scrub($message, 'UTF-8'), 0, self::MAX_MESSAGE_LENGTH, 'UTF-8'),
            metadata:    $metadata,
            environment: $this->environment,
            service:     $this->service,
            hostname:    $this->hostname,
            trace_id:    $traceId !== null
                             ? mb_substr(mb_scrub($traceId, 'UTF-8'), 0, self::MAX_TRACE_ID_LENGTH, 'UTF-8')
                             : null,
        );

        $shouldFlushBySize = count($this->queue) >= $this->batchSize;
        $shouldFlushByTime = ($this->now() - $this->lastFlushAt) >= $this->flushInterval;

        if ($shouldFlushBySize || $shouldFlushByTime) {
            $this->flush();
        }
    }

    /**
     * Sends a batch of log entries to the Logira API.  Override in subclasses
     * to intercept batches in tests.
     *
     * Return contract:
     *   true  — batch accepted (2xx)
     *   false — retriable failure (network error, 5xx, or 429); flushOnce will re-enqueue
     *   null  — permanent failure (4xx excl. 429); flushOnce will drop without retry
     *
     * Do NOT call info/warn/error/debug/custom/flush() from within this method —
     * re-entrant log calls during sendBatch are queued normally but state
     * interleaving is not tested and may produce surprising behaviour.
     *
     * @param  LogEntry[] $batch
     * @return bool|null
     */
    protected function sendBatch(array $batch): ?bool
    {
        $url = $this->endpoint . '/v1/logs/batch';

        // JSON_INVALID_UTF8_SUBSTITUTE handles stray non-UTF-8 bytes without throwing;
        // JSON_THROW_ON_ERROR catches any remaining unexpected encoding failures.
        // All metadata depth and serialisability issues are caught upstream in enqueue()
        // so individual bad entries are dropped before they reach here.
        $body = json_encode(
            ['logs' => $batch],
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
        );

        $ch = curl_init($url);
        if ($ch === false) {
            error_log('[logira-sdk] curl_init failed');
            return false;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'x-api-key: ' . $this->apiKey,
                'User-Agent: logira-sdk-php',
            ],
            CURLOPT_TIMEOUT        => $this->timeoutSeconds,
            // Limit connection phase independently so a hung DNS lookup cannot
            // consume the entire request timeout.
            CURLOPT_CONNECTTIMEOUT => min(3, $this->timeoutSeconds),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // Required for safe timeout handling in threaded SAPIs (PHP-FPM,
            // Swoole, ReactPHP) — prevents curl from sending SIGALRM.
            CURLOPT_NOSIGNAL       => true,
        ]);

        curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        // Log only the errno, never curl_error() — some platforms include
        // request headers (and thus the API key) in the full error string.
        $errno = curl_errno($ch);
        curl_close($ch);

        if ($errno !== 0) {
            error_log('[logira-sdk] cURL error code: ' . $errno);
            return false;
        }

        if ($httpCode >= 400 && $httpCode < 500 && $httpCode !== 429) {
            // 4xx (excluding 429) are permanent: a bad key, malformed payload, etc.
            // will not be resolved by retrying the same request.
            // 429 Too Many Requests is a temporary rate-limit and must be retried.
            error_log('[logira-sdk] HTTP ' . $httpCode . ' — permanent failure, batch will not be retried');
            return null;
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            error_log('[logira-sdk] HTTP ' . $httpCode);
            return false;
        }

        return true;
    }

    /**
     * Returns the current monotonic timestamp in seconds.
     * Uses hrtime() (PHP 7.3+, project requires 8.1+) which is unaffected by
     * NTP clock adjustments — eliminates false flush triggers on clock skew.
     * Overridable in tests to inject a fake clock.
     */
    protected function now(): float
    {
        return hrtime(true) / 1_000_000_000.0;
    }

    /**
     * Returns the system hostname. Overridable in tests to inject a fake value
     * (e.g. empty string or false) without relying on the real gethostname().
     */
    protected function readHostname(): string|false
    {
        return gethostname();
    }

    /**
     * Registers the process-exit flush hook. Overridable in tests to suppress
     * shutdown-function registration and prevent cross-test state leakage.
     */
    protected function registerShutdown(): void
    {
        register_shutdown_function(function (): void {
            $this->triggerShutdownFlush();
        });
    }

    /**
     * Sets the shutdown flag and flushes all remaining entries in one shot.
     * Exposed as protected so test subclasses can simulate a process exit
     * without registering a real shutdown function.
     */
    protected function triggerShutdownFlush(): void
    {
        $this->shuttingDown = true;
        $this->flush();
    }
}
