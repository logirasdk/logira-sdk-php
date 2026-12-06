<?php

declare(strict_types=1);

namespace Logira;

final class LogEntry implements \JsonSerializable
{
    public function __construct(
        public readonly string $level,
        public readonly string $message,
        public readonly ?array $metadata = null,
        public readonly ?string $environment = null,
        public readonly ?string $service = null,
        public readonly ?string $hostname = null,
        public readonly ?string $trace_id = null,
    ) {}

    public function jsonSerialize(): array
    {
        $data = [
            'level'   => $this->level,
            'message' => $this->message,
        ];

        if ($this->metadata !== null)    $data['metadata']    = $this->metadata;
        if ($this->environment !== null) $data['environment'] = $this->environment;
        if ($this->service !== null)     $data['service']     = $this->service;
        if ($this->hostname !== null)    $data['hostname']    = $this->hostname;
        if ($this->trace_id !== null)    $data['trace_id']    = $this->trace_id;

        return $data;
    }
}
