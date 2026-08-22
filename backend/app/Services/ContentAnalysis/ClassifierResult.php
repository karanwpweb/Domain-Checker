<?php

namespace App\Services\ContentAnalysis;

use App\Services\Qualification\ContentStatus;

/**
 * What the AI layer returns. Carries three independent judgements:
 *
 *  - the site's niche — a human-readable label plus a fixed NicheCategory value that
 *    qualification rules can key off safely
 *  - whether the site is a multi-topic content farm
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
        public ?string $nicheCategory = null,
        public bool $isMultiTopic = false,
        public ?string $multiTopicReason = null,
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
        ?string $nicheCategory = null,
        bool $isMultiTopic = false,
        ?string $multiTopicReason = null,
    ): self {
        return new self(
            true, $niche, $nicheConfidence, $nicheReason,
            $restrictedStatus, $restrictedCategory, $restrictedConfidence, $restrictedReason,
            null, $nicheCategory, $isMultiTopic, $multiTopicReason,
        );
    }

    public static function failed(string $reason): self
    {
        return new self(false, null, null, null, null, null, null, null, $reason);
    }
}
