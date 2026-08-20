<?php

namespace App\Services\Providers;

final readonly class TrafficResult
{
    private function __construct(
        public bool $success,
        public ?int $traffic,
        public ?string $errorReason,
        public mixed $raw,
    ) {
    }

    public static function ok(int $traffic, mixed $raw): self
    {
        return new self(true, $traffic, null, $raw);
    }

    public static function failed(string $reason, mixed $raw = null): self
    {
        return new self(false, null, $reason, $raw);
    }
}
