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
        /** Fixed NicheCategory value — the safe rule input, unlike the freeform label. */
        public ?string $nicheCategory = null,
        public bool $isMultiTopic = false,
        public ?string $multiTopicReason = null,
        /**
         * Weak keyword signals the rules layer refused to hard-fail on — one or two
         * stray article URLs, or a bare text mention. Handed to the LLM to adjudicate
         * intent. Shape: {category, term, url, page_type}.
         *
         * @var array<int, array{category: string, term: string, url: string, page_type: string}>
         */
        public array $suspectedMatches = [],
    ) {
    }
}
