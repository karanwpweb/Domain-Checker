<?php

namespace App\Services\ContentAnalysis;

use App\Services\Qualification\ContentStatus;

/**
 * What the AI layer returns. Carries two independent judgements:
 *
 *  - the site's niche (its actual subject matter), which no keyword rule can determine
 *  - a restricted-content verdict, as stage 3 of the §4/§18 cascade
 *
 * A failed call is represented by failed() rather than an exception: a classifier
 * outage must degrade to the keyword layer, never fail the whole check (spec §20).
 */
final readonly class ClassifierResult
{
    private function __construct(
        public bool $success,
        public ?string $niche,
        public ?float $nicheConfidence,
        public ?string $nicheReason,
        public ?ContentStatus $restrictedStatus,
        public ?string $restrictedCategory,
        public ?float $restrictedConfidence,
        public ?string $restrictedReason,
        public ?string $errorReason,
    ) {
    }

    public static function ok(
        ?string $niche,
        ?float $nicheConfidence,
        ?string $nicheReason,
        ContentStatus $restrictedStatus,
        ?string $restrictedCategory,
        ?float $restrictedConfidence,
        ?string $restrictedReason,
    ): self {
        return new self(
            true, $niche, $nicheConfidence, $nicheReason,
            $restrictedStatus, $restrictedCategory, $restrictedConfidence, $restrictedReason,
            null,
        );
    }

    public static function failed(string $reason): self
    {
        return new self(false, null, null, null, null, null, null, null, $reason);
    }
}
