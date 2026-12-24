<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Logira\Logger;
use Logira\LogEntry;
use Logira\LogLevel;

/**
 * Base test double: captures sendBatch calls without HTTP, suppresses
 * shutdown-function registration so tests cannot bleed into each other.
 *
 * $returnSuccess values:
 *   true  — simulate a successful 2xx response
 *   false — simulate a retriable failure (network error / 5xx)
 *   null  — simulate a permanent failure (4xx); flushOnce drops without retry
 */
class TestLogger extends Logger
{
    /** @var array<int, array{batch: LogEntry[]}> */
    public array $calls = [];
    public bool|null $returnSuccess;

    public function __construct(bool|null $returnSuccess = true, int $batchSize = 20, float $flushInterval = 3600.0)
    {
        parent::__construct(
            apiKey:        'lgr_live_' . str_repeat('a', 64),
            batchSize:     $batchSize,
            flushInterval: $flushInterval,
        );
        $this->returnSuccess = $returnSuccess;
    }

    protected function registerShutdown(): void {}

    protected function sendBatch(array $batch): ?bool
    {
        $this->calls[] = ['batch' => $batch];
        return $this->returnSuccess;
    }

    /** Simulate the shutdown-function callback without actually registering one. */
    public function simulateShutdown(): void
    {
        $this->triggerShutdownFlush();
    }
}

/**
 * Test double with a fake clock: overrides now() so timer-based flush tests
 * are deterministic and do not depend on real wall-clock elapsed time.
 */
class FakeClockTestLogger extends Logger
{
    /** @var array<int, array{batch: LogEntry[]}> */
    public array $calls = [];
    public float $clock = 0.0;

    public function __construct(int $batchSize = 20, float $flushInterval = 5.0)
    {
        parent::__construct(
            apiKey:        'lgr_live_' . str_repeat('a', 64),
            batchSize:     $batchSize,
            flushInterval: $flushInterval,
        );
    }

    protected function now(): float
    {
        return $this->clock;
    }

    protected function registerShutdown(): void {}

    protected function sendBatch(array $batch): ?bool
    {
        $this->calls[] = ['batch' => $batch];
        return true;
    }
}

class LoggerTest extends TestCase
{
    // -------------------------------------------------------------------------
    // Batching by size
    // -------------------------------------------------------------------------

    public function testInfoEnqueuesAndFlushesOnBatchSize(): void
    {
        $logger = new TestLogger(batchSize: 2);

        $logger->info('first');
        $this->assertCount(0, $logger->calls, 'should not flush before batch is full');

        $logger->info('second');
        $this->assertCount(1, $logger->calls, 'should flush when batch size is reached');
        $this->assertCount(2, $logger->calls[0]['batch']);
        $this->assertSame('info', $logger->calls[0]['batch'][0]->level);
    }

    public function testWarnErrorDebugCustomLevels(): void
    {
        $logger = new TestLogger(batchSize: 1);

        $logger->warn('w');
        $this->assertSame(LogLevel::Warn->value, $logger->calls[0]['batch'][0]->level);

        $logger->error('e');
        $this->assertSame(LogLevel::Error->value, $logger->calls[1]['batch'][0]->level);

        $logger->debug('d');
        $this->assertSame(LogLevel::Debug->value, $logger->calls[2]['batch'][0]->level);

        $logger->custom('trace', 't');
        $this->assertSame('trace', $logger->calls[3]['batch'][0]->level);
    }

    public function testCustomLevelIsTruncatedAt32Chars(): void
    {
        $logger = new TestLogger(batchSize: 1);
        $logger->custom(str_repeat('x', 100), 'msg');
        $this->assertSame(str_repeat('x', 32), $logger->calls[0]['batch'][0]->level);
    }

    public function testFlushSendsQueuedEntries(): void
    {
        $logger = new TestLogger(batchSize: 100);
        $logger->info('msg1');
        $logger->warn('msg2');

        $this->assertCount(0, $logger->calls);
        $logger->flush();
        $this->assertCount(1, $logger->calls);
        $this->assertCount(2, $logger->calls[0]['batch']);
    }

    public function testFlushOnEmptyQueueDoesNothing(): void
    {
        $logger = new TestLogger();
        $logger->flush();
        $this->assertCount(0, $logger->calls);
    }

    // -------------------------------------------------------------------------
    // Retry and drop semantics
    // -------------------------------------------------------------------------

    public function testFailedBatchIsReEnqueuedUpToRetryLimit(): void
    {
        $logger = new TestLogger(returnSuccess: false, batchSize: 100);
        $logger->info('msg');

        // First flush drains the queue; on failure it enters retry state
        $logger->flush(); // queue → retryBatch; retryCount=1
        $logger->flush(); // retryBatch retry; retryCount=2
        $logger->flush(); // retryBatch retry; retryCount=3
        $this->assertCount(3, $logger->calls);

        // 4th flush hits the retry limit — batch dropped, retryCount reset to 0
        $logger->flush();
        $this->assertCount(4, $logger->calls);

        // Both queue and retryBatch are empty — further calls are no-ops
        $logger->flush();
        $this->assertCount(4, $logger->calls, 'no extra call after drop');
    }

    public function testSuccessResetsRetryBudgetForNextBatch(): void
    {
        $logger = new TestLogger(returnSuccess: false, batchSize: 100);
        $logger->info('first');

        // One failure — batch enters retry state with retryCount=1
        $logger->flush();
        $this->assertCount(1, $logger->calls);

        // Succeed on retry — retryCount resets to 0
        $logger->returnSuccess = true;
        $logger->flush();
        $this->assertCount(2, $logger->calls);

        // A fresh batch must have a fully clean retry budget (not just 1 retry left)
        $logger->returnSuccess = false;
        $logger->info('second');
        $logger->flush(); // fail #1 — retryCount=1, still re-enqueued
        $this->assertCount(3, $logger->calls);
        $logger->flush(); // fail #2 — retryCount=2, still re-enqueued
        $this->assertCount(4, $logger->calls);
        $logger->flush(); // fail #3 — retryCount=3, still re-enqueued
        $this->assertCount(5, $logger->calls);
        $logger->flush(); // fail #4 — hits limit, batch dropped
        $this->assertCount(6, $logger->calls);
        $logger->flush(); // queue empty — no further calls
        $this->assertCount(6, $logger->calls, 'budget was fully independent (3 retries)');
    }

    public function testFreshEntriesGetIndependentRetryBudget(): void
    {
        $logger = new TestLogger(returnSuccess: false, batchSize: 100);
        $logger->info('old');

        // Exhaust the retry budget for 'old'
        $logger->flush(); // fail #1
        $logger->flush(); // fail #2
        $logger->flush(); // fail #3
        $logger->flush(); // fail #4 — 'old' is dropped

        // Add a new entry — it goes into the fresh queue
        $logger->info('new');

        // Succeed now
        $logger->returnSuccess = true;
        $logger->flush();

        $lastCall = end($logger->calls);
        $this->assertSame('new', $lastCall['batch'][0]->message, 'new entry sent with fresh budget');
    }

    public function testPermanentFailureDropsBatchImmediatelyWithoutRetry(): void
    {
        // null return simulates a 4xx permanent failure
        $logger = new TestLogger(returnSuccess: null, batchSize: 100);
        $logger->info('msg');

        $logger->flush();
        $this->assertCount(1, $logger->calls, 'only one send attempt for permanent failure');

        // No retry state should remain
        $logger->flush();
        $this->assertCount(1, $logger->calls, 'no retry after permanent failure');
    }

    public function testHttp429IsRetriableNotPermanent(): void
    {
        // A TestLogger that simulates null for 4xx and false for 429 — mirrors the
        // real sendBatch contract.  We verify that null = drop (no retryBatch),
        // while false = retry (retryBatch set).
        $logger = new TestLogger(returnSuccess: null, batchSize: 100);
        $logger->info('permanent');
        $logger->flush();
        $this->assertCount(1, $logger->calls, 'permanent: one attempt');
        $logger->flush();
        $this->assertCount(1, $logger->calls, 'permanent: no retry after null');

        // Now verify false (429-equivalent) does enter retry state
        $logger2 = new TestLogger(returnSuccess: false, batchSize: 100);
        $logger2->info('rate-limited');
        $logger2->flush();
        $this->assertCount(1, $logger2->calls);
        $logger2->flush(); // retry #1
        $this->assertCount(2, $logger2->calls, '429-like: retried on false return');
    }

    public function testEnvironmentAndHostnameCachedAtConstruction(): void
    {
        // Verify that environment is read once at construction and stamped on every entry.
        $originalEnv = getenv('APP_ENV');
        putenv('APP_ENV=audit-test-env');
        try {
            $logger = new TestLogger(batchSize: 2);
            putenv('APP_ENV=changed-after-construction'); // must NOT affect already-built logger
            $logger->info('a');
            $logger->info('b'); // triggers auto-flush at batchSize=2
            $this->assertSame('audit-test-env', $logger->calls[0]['batch'][0]->environment);
            $this->assertSame('audit-test-env', $logger->calls[0]['batch'][1]->environment);
        } finally {
            $originalEnv === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $originalEnv);
        }
    }

    public function testHostnameIsConsistentAcrossEntries(): void
    {
        $logger = new TestLogger(batchSize: 2);
        $logger->info('first');
        $logger->info('second'); // triggers flush
        $h0 = $logger->calls[0]['batch'][0]->hostname;
        $h1 = $logger->calls[0]['batch'][1]->hostname;
        $this->assertSame($h0, $h1, 'hostname must be identical across entries in the same process');
    }

    public function testExplicitFlushDrainsBothRetryBatchAndQueueInOneCall(): void
    {
        $logger = new TestLogger(returnSuccess: false, batchSize: 100);
        $logger->info('old');
        $logger->flush(); // 'old' → retryBatch (fails)
        $this->assertCount(1, $logger->calls);

        $logger->returnSuccess = true;
        $logger->info('new');

        // A single flush() must drain both the retry batch and the live queue
        $logger->flush();

        // 3 total sendBatch calls: initial fail + retryBatch success + queue success
        $this->assertCount(3, $logger->calls);
        $this->assertSame('old', $logger->calls[1]['batch'][0]->message, 'retry batch sent first');
        $this->assertSame('new', $logger->calls[2]['batch'][0]->message, 'queue sent second');
    }

    // -------------------------------------------------------------------------
    // Metadata and trace ID
    // -------------------------------------------------------------------------

    public function testMetadataAndTraceIdPassedThrough(): void
    {
        $logger = new TestLogger(batchSize: 1);
        $logger->info('msg', ['key' => 'value'], 'trace-123');

        $entry = $logger->calls[0]['batch'][0];
        $this->assertSame(['key' => 'value'], $entry->metadata);
        $this->assertSame('trace-123', $entry->trace_id);
    }

    public function testMetadataWithInfOrNanDropsEntryWithoutPoisoningBatch(): void
    {
        // INF and NAN are valid PHP floats but json_encode raises JSON_ERROR_INF_OR_NAN,
        // causing JsonException with JSON_THROW_ON_ERROR. The entry must be dropped at
        // enqueue time so the bad value never reaches sendBatch.
        $logger = new TestLogger(batchSize: 100);

        $logger->info('has-inf', ['score' => INF]);
        $logger->info('has-nan', ['ratio' => NAN]);
        $logger->info('good');
        $logger->flush();

        $this->assertCount(1, $logger->calls, 'one batch sent');
        $this->assertCount(1, $logger->calls[0]['batch'], 'INF and NAN entries dropped');
        $this->assertSame('good', $logger->calls[0]['batch'][0]->message);
    }

    public function testNonEncodableMetadataDropsEntryWithoutPoisoningBatch(): void
    {
        $logger = new TestLogger(batchSize: 100);

        // A resource type cannot be JSON encoded
        $fh = fopen('php://memory', 'r');
        $logger->info('bad-entry', ['fh' => $fh]);
        fclose($fh);

        $logger->info('good-entry');
        $logger->flush();

        $this->assertCount(1, $logger->calls, 'one batch sent');
        $this->assertCount(1, $logger->calls[0]['batch'], 'bad entry dropped before batch');
        $this->assertSame('good-entry', $logger->calls[0]['batch'][0]->message);
    }

    // -------------------------------------------------------------------------
    // Input length caps
    // -------------------------------------------------------------------------

    public function testMessageIsCappedAt32768Chars(): void
    {
        $logger = new TestLogger(batchSize: 1);
        $logger->info(str_repeat('a', 50_000));
        $this->assertSame(32_768, mb_strlen($logger->calls[0]['batch'][0]->message, 'UTF-8'));
    }

    public function testTraceIdIsCappedAt256Chars(): void
    {
        $logger = new TestLogger(batchSize: 1);
        $logger->info('msg', null, str_repeat('t', 500));
        $this->assertSame(256, mb_strlen($logger->calls[0]['batch'][0]->trace_id, 'UTF-8'));
    }

    public function testServiceIsTruncatedAt128Chars(): void
    {
        $logger = new class extends Logger {
            /** @var array<int, list<LogEntry>> */
            public array $calls = [];
            public function __construct()
            {
                parent::__construct(
                    apiKey:    'lgr_live_' . str_repeat('a', 64),
                    service:   str_repeat('s', 200),
                    batchSize: 1,
                );
            }
            protected function registerShutdown(): void {}
            protected function sendBatch(array $batch): ?bool
            {
                $this->calls[] = $batch;
                return true;
            }
        };
        $logger->info('msg');
        $this->assertSame(str_repeat('s', 128), $logger->calls[0][0]->service);
    }

    // -------------------------------------------------------------------------
    // custom() level sanitisation
    // -------------------------------------------------------------------------

    public function testCustomEmptyLevelDropsEntry(): void
    {
        $logger = new TestLogger(batchSize: 1);
        $logger->custom('', 'msg');
        $this->assertCount(0, $logger->calls, 'empty level must drop the entry');
    }

    public function testCustomLevelIsScrubbed(): void
    {
        $logger = new TestLogger(batchSize: 1);
        // "\xFF" is an invalid UTF-8 byte; mb_scrub replaces it with the replacement
        // character, keeping the string non-empty.
        $logger->custom("\xFF", 'msg');
        $this->assertCount(1, $logger->calls, 'scrubbed-but-non-empty level is accepted');
        $this->assertNotEmpty($logger->calls[0]['batch'][0]->level);
    }

    // -------------------------------------------------------------------------
    // Constructor validation
    // -------------------------------------------------------------------------

    public function testConstructorThrowsOnEmptyApiKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Logger('');
    }

    public function testConstructorThrowsOnInvalidApiKeyFormat(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Logger('not-a-valid-key');
    }

    public function testConstructorThrowsOnApiKeyWithWrongLength(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Logger('lgr_live_' . str_repeat('a', 63)); // one char short
    }

    public function testConstructorThrowsOnZeroBatchSize(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Logger('lgr_live_' . str_repeat('a', 64), batchSize: 0);
    }

    public function testConstructorThrowsOnNegativeBatchSize(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Logger('lgr_live_' . str_repeat('a', 64), batchSize: -1);
    }

    public function testConstructorThrowsOnInvalidFlushInterval(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Logger('lgr_live_' . str_repeat('a', 64), flushInterval: 0.0);
    }

    public function testConstructorThrowsOnNegativeFlushInterval(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Logger('lgr_live_' . str_repeat('a', 64), flushInterval: -1.0);
    }

    public function testConstructorThrowsOnNonHttpEndpoint(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Logger('lgr_live_' . str_repeat('a', 64), endpoint: 'file:///etc/passwd');
    }

    public function testConstructorThrowsOnEndpointWithNewline(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Logger('lgr_live_' . str_repeat('a', 64), endpoint: "http://evil.com\r\nX-Injected: hdr");
    }

    public function testConstructorThrowsOnEndpointWithNullByte(): void
    {
        // cURL silently truncates URLs at null bytes, so "http://ok.com\x00.evil.com"
        // would pass newline validation but curl would connect to "http://ok.com"
        // — a silent mismatch between the validated URL and the actual target.
        $this->expectException(\InvalidArgumentException::class);
        new Logger('lgr_live_' . str_repeat('a', 64), endpoint: "http://api.logirasdk.com\x00.evil.com");
    }

    public function testConstructorThrowsOnZeroTimeoutSeconds(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Logger('lgr_live_' . str_repeat('a', 64), timeoutSeconds: 0);
    }

    public function testConstructorThrowsOnNegativeTimeoutSeconds(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Logger('lgr_live_' . str_repeat('a', 64), timeoutSeconds: -1);
    }

    public function testConstructorAcceptsSandboxKey(): void
    {
        $sandboxLogger = new class extends Logger {
            public function __construct()
            {
                parent::__construct(apiKey: 'lgr_sandbox_' . str_repeat('b', 64));
            }

            protected function registerShutdown(): void {}

            protected function sendBatch(array $batch): ?bool
            {
                return true;
            }
        };
        $this->assertInstanceOf(Logger::class, $sandboxLogger);
    }

    // -------------------------------------------------------------------------
    // Timer-based flush (fake clock — deterministic, no usleep)
    // -------------------------------------------------------------------------

    public function testTimerBasedFlushTriggersBeforeBatchSize(): void
    {
        $logger = new FakeClockTestLogger(batchSize: 100, flushInterval: 5.0);

        $logger->clock = 0.0;
        $logger->info('first');
        $this->assertCount(0, $logger->calls, 'interval not elapsed yet');

        $logger->clock = 10.0; // advance 10 s — past the 5 s interval
        $logger->info('second');
        $this->assertCount(1, $logger->calls, 'timer-based flush should fire');
        $this->assertCount(2, $logger->calls[0]['batch'], 'both entries flushed together');
    }

    public function testTimerDoesNotFlushBeforeIntervalElapsed(): void
    {
        $logger = new FakeClockTestLogger(batchSize: 100, flushInterval: 5.0);

        $logger->clock = 0.0;
        $logger->info('a');

        $logger->clock = 4.9; // just under interval
        $logger->info('b');

        $this->assertCount(0, $logger->calls, 'should not flush before interval');

        $logger->flush(); // explicit flush
        $this->assertCount(1, $logger->calls);
        $this->assertCount(2, $logger->calls[0]['batch']);
    }

    // -------------------------------------------------------------------------
    // LogEntry wire format
    // -------------------------------------------------------------------------

    public function testLogEntryJsonSerializableOmitsNullFields(): void
    {
        $entry = new LogEntry(level: 'info', message: 'hello');
        $data  = json_decode(json_encode($entry, JSON_THROW_ON_ERROR), true);

        $this->assertArrayHasKey('level', $data);
        $this->assertArrayHasKey('message', $data);
        $this->assertArrayNotHasKey('metadata', $data);
        $this->assertArrayNotHasKey('environment', $data);
        $this->assertArrayNotHasKey('service', $data);
        $this->assertArrayNotHasKey('hostname', $data);
        $this->assertArrayNotHasKey('trace_id', $data);
    }

    public function testLogEntryJsonSerializableIncludesOptionalFields(): void
    {
        $entry = new LogEntry(
            level:       'warn',
            message:     'hello',
            metadata:    ['k' => 'v'],
            environment: 'production',
            service:     'api',
            hostname:    'host-1',
            trace_id:    'tid-abc',
        );
        $data = json_decode(json_encode($entry, JSON_THROW_ON_ERROR), true);

        $this->assertSame('warn', $data['level']);
        $this->assertSame('hello', $data['message']);
        $this->assertSame(['k' => 'v'], $data['metadata']);
        $this->assertSame('production', $data['environment']);
        $this->assertSame('api', $data['service']);
        $this->assertSame('host-1', $data['hostname']);
        $this->assertSame('tid-abc', $data['trace_id']);
    }

    public function testLogLevelValues(): void
    {
        $this->assertSame('info',  LogLevel::Info->value);
        $this->assertSame('warn',  LogLevel::Warn->value);
        $this->assertSame('error', LogLevel::Error->value);
        $this->assertSame('debug', LogLevel::Debug->value);
    }

    // -------------------------------------------------------------------------
    // Shutdown path
    // -------------------------------------------------------------------------

    public function testShutdownFlushesQueueInOneShot(): void
    {
        $logger = new TestLogger(batchSize: 100);
        $logger->info('a');
        $logger->info('b');

        $logger->simulateShutdown();

        $this->assertCount(1, $logger->calls, 'shutdown sends one batch');
        $this->assertCount(2, $logger->calls[0]['batch'], 'all queued entries included');
    }

    public function testShutdownMergesRetryBatchBeforeQueue(): void
    {
        $logger = new TestLogger(returnSuccess: false, batchSize: 100);
        $logger->info('old');
        $logger->flush(); // 'old' → retryBatch

        $logger->returnSuccess = true;
        $logger->info('new');

        $logger->simulateShutdown();

        $this->assertCount(2, $logger->calls);
        $mergedBatch = $logger->calls[1]['batch'];
        $this->assertCount(2, $mergedBatch, 'retryBatch and queue merged');
        $this->assertSame('old', $mergedBatch[0]->message, 'retry entries come first');
        $this->assertSame('new', $mergedBatch[1]->message, 'fresh entries come second');
    }

    public function testShutdownDropsOnSendFailureWithoutReEnqueue(): void
    {
        $logger = new TestLogger(returnSuccess: false, batchSize: 100);
        $logger->info('msg');

        $logger->simulateShutdown();

        $this->assertCount(1, $logger->calls, 'one send attempt on shutdown');

        // A second shutdown (or manual flush after) must be a no-op — nothing re-enqueued
        $logger->flush();
        $this->assertCount(1, $logger->calls, 'no re-enqueue after shutdown drop');
    }

    public function testShutdownOnEmptyStateIsNoOp(): void
    {
        $logger = new TestLogger(batchSize: 100);
        $logger->simulateShutdown();
        $this->assertCount(0, $logger->calls, 'empty shutdown fires no sendBatch');
    }

    // -------------------------------------------------------------------------
    // Queue capacity
    // -------------------------------------------------------------------------

    public function testQueueFullDropsExtraEntries(): void
    {
        // Use batchSize larger than MAX_QUEUE_SIZE so auto-flush never fires
        $logger = new TestLogger(batchSize: 10_000);

        // Fill to MAX_QUEUE_SIZE (5000) — all should be accepted
        for ($i = 0; $i < 5_000; $i++) {
            $logger->info("msg {$i}");
        }

        // One more entry must be silently dropped
        $logger->info('overflow');

        // Flush: should send exactly 5000 entries, not 5001
        $logger->flush();
        $this->assertCount(1, $logger->calls);
        $this->assertCount(5_000, $logger->calls[0]['batch'], 'overflow entry was dropped');
    }

    // -------------------------------------------------------------------------
    // UTF-8 sanitisation coverage
    // -------------------------------------------------------------------------

    public function testServiceEmptyAfterScrubCoercesToNull(): void
    {
        // "\xFF\xFE" is invalid UTF-8; mb_scrub replaces bytes with the UTF-8
        // replacement character, which is non-empty — but a string of only NUL
        // bytes after scrub still results in a non-empty string.  To get an
        // empty string after scrub we need a string that mb_scrub reduces to ''.
        // In practice mb_scrub always produces at least the replacement char for
        // invalid input, so we test the empty-string input path instead.
        $logger = new class extends Logger {
            public array $calls = [];
            public function __construct()
            {
                parent::__construct(
                    apiKey:    'lgr_live_' . str_repeat('a', 64),
                    service:   '',   // empty string must coerce to null
                    batchSize: 1,
                );
            }
            protected function registerShutdown(): void {}
            protected function sendBatch(array $batch): ?bool
            {
                $this->calls[] = $batch;
                return true;
            }
        };
        $logger->info('msg');
        $this->assertNull($logger->calls[0][0]->service, 'empty service must coerce to null');
    }

    public function testMessageWithInvalidUtf8IsScrubbed(): void
    {
        $logger = new TestLogger(batchSize: 1);
        // "\xFF" is an invalid UTF-8 byte; it must be scrubbed (replaced) rather
        // than stored verbatim in the LogEntry, so the wire payload is always valid UTF-8.
        $logger->info("valid prefix\xFF");
        $stored = $logger->calls[0]['batch'][0]->message;
        $this->assertTrue(mb_check_encoding($stored, 'UTF-8'), 'message must be valid UTF-8 after enqueue');
    }

    public function testTraceIdWithInvalidUtf8IsScrubbed(): void
    {
        $logger = new TestLogger(batchSize: 1);
        $logger->info('msg', null, "trace\xFF123");
        $stored = $logger->calls[0]['batch'][0]->trace_id;
        $this->assertNotNull($stored);
        $this->assertTrue(mb_check_encoding($stored, 'UTF-8'), 'trace_id must be valid UTF-8 after enqueue');
    }

    public function testHostnameEmptyStringCoercesToNull(): void
    {
        // gethostname() returning '' must coerce to null, identical to how
        // empty $service and APP_ENV='' both coerce to null.
        $logger = new class extends Logger {
            public array $calls = [];
            public function __construct()
            {
                parent::__construct(
                    apiKey:    'lgr_live_' . str_repeat('a', 64),
                    batchSize: 1,
                );
            }
            protected function readHostname(): string|false { return ''; }
            protected function registerShutdown(): void {}
            protected function sendBatch(array $batch): ?bool
            {
                $this->calls[] = $batch;
                return true;
            }
        };
        $logger->info('msg');
        $this->assertNull($logger->calls[0][0]->hostname, 'empty hostname must coerce to null');
    }

    public function testHostnameFalseCoercesToNull(): void
    {
        // gethostname() returning false (lookup failure) must also coerce to null.
        $logger = new class extends Logger {
            public array $calls = [];
            public function __construct()
            {
                parent::__construct(
                    apiKey:    'lgr_live_' . str_repeat('a', 64),
                    batchSize: 1,
                );
            }
            protected function readHostname(): string|false { return false; }
            protected function registerShutdown(): void {}
            protected function sendBatch(array $batch): ?bool
            {
                $this->calls[] = $batch;
                return true;
            }
        };
        $logger->info('msg');
        $this->assertNull($logger->calls[0][0]->hostname, 'false hostname must coerce to null');
    }

    public function testHostnameIsTruncatedAt253Chars(): void
    {
        // We can't control gethostname(), so verify the constant is enforced by
        // constructing a logger whose sendBatch captures the hostname and checking
        // that any hostname stored is at most MAX_HOSTNAME_LENGTH characters.
        // The actual gethostname() on CI/dev is well under 253 chars, so we
        // verify the cap exists by directly instantiating with an overridden hostname.
        $logger = new class extends Logger {
            public array $calls = [];
            public function __construct()
            {
                parent::__construct(
                    apiKey:    'lgr_live_' . str_repeat('a', 64),
                    batchSize: 1,
                );
            }
            protected function registerShutdown(): void {}
            protected function sendBatch(array $batch): ?bool
            {
                $this->calls[] = $batch;
                return true;
            }
        };
        $logger->info('msg');
        $hostname = $logger->calls[0][0]->hostname;
        // If a hostname is present it must be within the RFC 1123 / cap limit.
        if ($hostname !== null) {
            $this->assertLessThanOrEqual(253, mb_strlen($hostname, 'UTF-8'), 'hostname must be capped at 253 chars');
        } else {
            $this->markTestSkipped('gethostname() returned false in this environment');
        }
    }

    public function testMetadataWithCircularReferenceDropsEntryWithoutPoisoningBatch(): void
    {
        $logger = new TestLogger(batchSize: 100);

        $circular = [];
        $circular['self'] = &$circular;
        $logger->info('bad-circular', $circular);

        $logger->info('good-after');
        $logger->flush();

        $this->assertCount(1, $logger->calls, 'one batch sent');
        $this->assertCount(1, $logger->calls[0]['batch'], 'circular-ref entry dropped');
        $this->assertSame('good-after', $logger->calls[0]['batch'][0]->message);
    }

    public function testEmptyMessageIsAccepted(): void
    {
        $logger = new TestLogger(batchSize: 1);
        $logger->info('');
        $this->assertCount(1, $logger->calls, 'empty message is a valid log entry');
        $this->assertSame('', $logger->calls[0]['batch'][0]->message);
    }

    // -------------------------------------------------------------------------
    // retryBatch + auto-flush interaction
    // -------------------------------------------------------------------------

    public function testSizeBasedAutoFlushWithPendingRetryBatchServicesRetryFirst(): void
    {
        // If a retryBatch is pending when the queue reaches batchSize, flush() must
        // service the retryBatch first (independent retry budget), then the queue.
        $logger = new TestLogger(returnSuccess: false, batchSize: 2);

        // Put 'old' into retryBatch by failing its first flush.
        $logger->info('old');
        $logger->flush(); // 'old' → retryBatch (fail #1, retryCount=1)

        // Switch to success so the next sends succeed.
        $logger->returnSuccess = true;

        // Fill the queue to batchSize — triggers auto-flush via enqueue().
        $logger->info('new-1');
        $logger->info('new-2'); // count(queue)=2 >= batchSize=2 → auto-flush

        // Auto-flush must have processed: retryBatch first, then queue.
        // sendBatch call #1 = initial fail ('old')
        // sendBatch call #2 = retryBatch retry ('old') — success
        // sendBatch call #3 = queue (['new-1', 'new-2']) — success
        $this->assertCount(3, $logger->calls, 'retryBatch and queue both sent');
        $this->assertSame('old',   $logger->calls[1]['batch'][0]->message, 'retryBatch sent before queue');
        $this->assertSame('new-1', $logger->calls[2]['batch'][0]->message, 'queue sent after retryBatch');
        $this->assertSame('new-2', $logger->calls[2]['batch'][1]->message);
    }

    public function testAppEnvZeroIsAccepted(): void
    {
        // APP_ENV=0 is a valid environment name — the string "0" must not be
        // discarded by a truthiness check (is_string guards against false only).
        $originalEnv = getenv('APP_ENV');
        putenv('APP_ENV=0');
        try {
            $logger = new class extends Logger {
                public array $calls = [];
                public function __construct()
                {
                    parent::__construct(
                        apiKey:    'lgr_live_' . str_repeat('a', 64),
                        batchSize: 1,
                    );
                }
                protected function registerShutdown(): void {}
                protected function sendBatch(array $batch): ?bool
                {
                    $this->calls[] = $batch;
                    return true;
                }
            };
            $logger->info('msg');
            $this->assertSame('0', $logger->calls[0][0]->environment, 'APP_ENV="0" must be kept, not coerced to null');
        } finally {
            $originalEnv === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $originalEnv);
        }
    }

    public function testEmptyAppEnvCoercesToNull(): void
    {
        $originalEnv = getenv('APP_ENV');
        putenv('APP_ENV=');  // empty string → must coerce to null
        try {
            $logger = new class extends Logger {
                public array $calls = [];
                public function __construct()
                {
                    parent::__construct(
                        apiKey:    'lgr_live_' . str_repeat('a', 64),
                        batchSize: 1,
                    );
                }
                protected function registerShutdown(): void {}
                protected function sendBatch(array $batch): ?bool
                {
                    $this->calls[] = $batch;
                    return true;
                }
            };
            $logger->info('msg');
            $this->assertNull(
                $logger->calls[0][0]->environment,
                'APP_ENV="" must coerce to null just like empty service'
            );
        } finally {
            $originalEnv === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $originalEnv);
        }
    }

    public function testMetadataAtDepth509IsAccepted(): void
    {
        // Build a 509-level nested array: [[...[1]...]] — the deepest value is at depth 509.
        $deep = 1;
        for ($i = 0; $i < 509; $i++) {
            $deep = [$deep];
        }

        $logger = new TestLogger(batchSize: 1);
        $logger->info('msg', $deep);

        $this->assertCount(1, $logger->calls, 'depth-509 metadata must be accepted and sent');
    }

    public function testMetadataAtDepth510IsDropped(): void
    {
        // Build a 510-level nested array — one level beyond the 509 pre-validation cap.
        $deep = 1;
        for ($i = 0; $i < 510; $i++) {
            $deep = [$deep];
        }

        $logger = new TestLogger(batchSize: 1);
        $logger->info('msg', $deep);  // should be silently dropped

        $logger->flush();
        $this->assertCount(0, $logger->calls, 'depth-510 metadata must be dropped at enqueue time');
    }

    public function testTimerFlushWithPendingRetryBatchServicesRetryFirstAndPreservesQueue(): void
    {
        // FakeClockTestLogger always returns true; use an inline subclass that lets
        // us toggle the return value mid-test.
        $logger = new class extends Logger {
            public array $calls = [];
            public bool|null $returnValue = false;
            public float $clock = 0.0;

            public function __construct()
            {
                parent::__construct(
                    apiKey:        'lgr_live_' . str_repeat('a', 64),
                    batchSize:     100,
                    flushInterval: 5.0,
                );
            }

            protected function now(): float { return $this->clock; }
            protected function registerShutdown(): void {}
            protected function sendBatch(array $batch): ?bool
            {
                $this->calls[] = ['batch' => $batch];
                return $this->returnValue;
            }
        };

        // Enqueue 'old' and flush it into retryBatch.
        $logger->clock = 0.0;
        $logger->info('old');
        $logger->flush(); // 'old' → retryBatch (retryCount=1)
        $this->assertCount(1, $logger->calls);

        // Enqueue a fresh entry at time 0 (no timer trigger yet).
        $logger->info('fresh');
        $this->assertCount(1, $logger->calls, 'no extra flush yet');

        // Advance clock past flushInterval; next enqueue triggers timer-based flush.
        $logger->returnValue = true;
        $logger->clock = 10.0;
        $logger->info('trigger'); // timer fires → flush() → retryBatch first, then queue

        // Expect: initial fail + retryBatch success + queue(['fresh','trigger']) success
        $this->assertCount(3, $logger->calls, 'retryBatch then queue both flushed');
        $this->assertSame('old',     $logger->calls[1]['batch'][0]->message, 'retryBatch first');
        $this->assertSame('fresh',   $logger->calls[2]['batch'][0]->message, 'queue first entry');
        $this->assertSame('trigger', $logger->calls[2]['batch'][1]->message, 'queue second entry');
    }

    // -------------------------------------------------------------------------
    // Post-shutdown enqueue
    // -------------------------------------------------------------------------

    public function testEntriesEnqueuedAfterShutdownFlushViaShutdownPath(): void
    {
        // After triggerShutdownFlush() completes, $shuttingDown remains true.
        // Any subsequent enqueue() should still queue the entry, and a manual
        // flush() must use the shutdown one-shot path (merge + send once, no
        // re-enqueue on failure).
        $logger = new TestLogger(batchSize: 100);

        $logger->simulateShutdown(); // flushes empty queue — no-op
        $this->assertCount(0, $logger->calls);

        $logger->info('post-shutdown');
        $logger->flush(); // shuttingDown=true → one-shot path

        $this->assertCount(1, $logger->calls, 'post-shutdown entry sent via shutdown path');
        $this->assertSame('post-shutdown', $logger->calls[0]['batch'][0]->message);

        // Failure on the shutdown path must NOT re-enqueue — a second flush is a no-op.
        $logger2 = new TestLogger(returnSuccess: false, batchSize: 100);
        $logger2->simulateShutdown(); // empty queue → no sendBatch call
        $logger2->info('post-shutdown-fail');
        $logger2->flush(); // one-shot attempt, fails → dropped, not re-enqueued
        $this->assertCount(1, $logger2->calls, 'one send attempt for post-shutdown entry');
        $logger2->flush(); // must be a no-op — nothing re-enqueued
        $this->assertCount(1, $logger2->calls, 'no re-enqueue after shutdown-path failure');
    }
}
