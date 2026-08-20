<?php

namespace App\Services\Providers;

final readonly class DomainRatingResult
{
    private function __construct(
        public bool $success,
        public ?int $dr,
        public ?string $errorReason,
        public mixed $raw,
    ) {
    }

    public static function ok(int $dr, mixed $raw): self
    {
        return new self(true, $dr, null, $raw);
    }

    public static function failed(string $reason, mixed $raw = null): self
    {
        return new self(false, null, $reason, $raw);
    }
}
