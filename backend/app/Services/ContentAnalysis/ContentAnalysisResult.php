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
        public ?string $niche = null,
        public ?float $nicheConfidence = null,
        public ?string $nicheReason = null,
        public string $analysisSource = 'rules',
        public ?string $classifierError = null,
    ) {
    }

    public function withNiche(
        ?string $niche,
        ?float $nicheConfidence,
        ?string $nicheReason,
    ): self {
        return new self(
            $this->status, $this->category, $this->confidence, $this->reason,
            $this->evidenceRefs, $niche, $nicheConfidence, $nicheReason,
            $this->analysisSource, $this->classifierError,
        );
    }

    public function withSource(string $source, ?string $classifierError = null): self
    {
        return new self(
            $this->status, $this->category, $this->confidence, $this->reason,
            $this->evidenceRefs, $this->niche, $this->nicheConfidence, $this->nicheReason,
            $source, $classifierError,
        );
    }

    public function withRestricted(
        ContentStatus $status,
        ?string $category,
        float $confidence,
        string $reason,
    ): self {
        return new self(
            $status, $category, $confidence, $reason,
            $this->evidenceRefs, $this->niche, $this->nicheConfidence, $this->nicheReason,
            $this->analysisSource, $this->classifierError,
        );
    }
}
