<?php

namespace App\Services\Normalization;

final readonly class NormalizationResult
{
    private function __construct(
        public bool $success,
        public ?string $domain,
        public ?string $errorReason,
    ) {
    }

    public static function ok(string $domain): self
    {
        return new self(true, $domain, null);
    }

    public static function rejected(string $reason): self
    {
        return new self(false, null, $reason);
    }
}
