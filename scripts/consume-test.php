<?php

declare(strict_types=1);

$autoload = __DIR__ . '/../vendor/autoload.php';
if (!file_exists($autoload)) {
    fwrite(STDERR, "Error: vendor/autoload.php not found — run 'composer install' first.\n");
    exit(1);
}
require_once $autoload;

use Logira\Logger;

$apiKey   = getenv('LOGIRA_API_KEY') ?: null;
$endpoint = getenv('LOGIRA_ENDPOINT') ?: 'https://api.logirasdk.com';

if ($apiKey === null) {
    fwrite(STDERR, "Warning: LOGIRA_API_KEY not set — using dummy key; requests will return 401.\n");
    $apiKey = 'lgr_sandbox_' . str_repeat('0', 64);
}

$services = ['auth-service', 'payment-service', 'notification-service', 'api-gateway'];

/** @var Logger[] $loggers */
$loggers = [];
foreach ($services as $service) {
    try {
        $loggers[$service] = new Logger(
            apiKey:   $apiKey,
            endpoint: $endpoint,
            service:  $service,
        );
    } catch (\InvalidArgumentException $e) {
        fwrite(STDERR, "Error: " . $e->getMessage() . "\n");
        fwrite(STDERR, "Hint: LOGIRA_API_KEY must match lgr_(sandbox|live)_<64 hex chars>.\n");
        exit(1);
    }
}

$total = 0;

// 5 iterations × 4 services × 4 levels = 80 logs
for ($i = 0; $i < 5; $i++) {
    foreach ($loggers as $logger) {
        $logger->info(
            "Request processed #{$i}",
            ['request_id' => uniqid('', true), 'iteration' => $i],
        );
        $logger->warn(
            "Slow query detected #{$i}",
            ['duration_ms' => random_int(500, 2000)],
        );
        $logger->error(
            "Downstream timeout #{$i}",
            ['upstream' => 'db', 'retry' => $i % 3],
        );
        $logger->debug(
            "Cache miss #{$i}",
            ['key' => "user:session:{$i}"],
        );
        $total += 4;
    }
}

foreach ($loggers as $logger) {
    $logger->flush();
}

echo "Queued and flushed {$total} logs across " . count($services) . " services.\n";
