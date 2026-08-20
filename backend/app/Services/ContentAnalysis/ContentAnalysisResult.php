<?php

namespace App\Services\ContentAnalysis;

use App\Services\Qualification\ContentStatus;

final readonly class ContentAnalysisResult
{
    /**
     * @param  string[]  $evidenceRefs
     */
    public function __construct(
        public ContentStatus $status,
        public ?string $category,
        public float $confidence,
        public string $reason,
        public array $evidenceRefs,
    ) {
    }
}
