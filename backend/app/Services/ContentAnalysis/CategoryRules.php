<?php

namespace App\Services\ContentAnalysis;

/**
 * Plain data, no Eloquent — keeps RestrictedContentAnalyzer pure and unit-testable
 * without a database, matching QualificationEngine/DomainNormalizer. Built from
 * RestrictedCategory/RestrictedKeyword records by the orchestrator layer.
 */
final readonly class CategoryRules
{
    /**
     * @param  string[]  $keywords
     * @param  string[]  $phrases
     * @param  string[]  $urlPatterns
     * @param  string[]  $exclusions
     */
    public function __construct(
        public string $slug,
        public string $label,
        public array $keywords = [],
        public array $phrases = [],
        public array $urlPatterns = [],
        public array $exclusions = [],
    ) {
    }
}
