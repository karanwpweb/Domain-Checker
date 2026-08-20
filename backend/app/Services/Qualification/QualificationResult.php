<?php

namespace App\Services\Qualification;

final readonly class QualificationResult
{
    /**
     * @param  array<string, mixed>  $thresholdsUsed
     */
    public function __construct(
        public Verdict $verdict,
        public string $reason,
        public bool $exceptionTriggered,
        public ?float $usShare,
        public array $thresholdsUsed,
    ) {
    }
}
