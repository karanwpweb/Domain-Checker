<?php

namespace App\Services\ContentAnalysis;

use App\Services\Crawler\CrawlResult;
use App\Services\Qualification\ContentStatus;

/**
 * Runs the full cascade from spec §4/§18: keyword rules first (free), then the AI layer
 * for anything the rules could not settle — plus niche classification, which only the AI
 * layer can produce.
 *
 * Ordering is a cost decision, consistent with the rest of the tool:
 *
 *  - crawl failed         -> UNCLEAR, no AI call (there is no evidence to classify)
 *  - rules say FOUND      -> FAIL, no AI call. The domain is already rejected, and the
 *                            matched restricted category is the useful label anyway.
 *  - rules say NOT_FOUND  -> one AI call returns the niche *and* a second opinion on
 *                            restricted content.
 *
 * If the AI call fails for any reason, the keyword verdict stands and the failure is
 * recorded in `classifierError`. That keeps the tool usable during an outage or before
 * billing is set up, at the cost of no niche and no AI second opinion — a deliberate
 * trade-off, surfaced in the UI rather than hidden. See PLAN.md §3.
 */
final class ContentAnalysisPipeline
{
    public function __construct(
        private readonly RestrictedContentAnalyzer $rules,
        private readonly ContentClassifier $classifier,
    ) {
    }

    /**
     * @param  CategoryRules[]  $categories
     * @param  float  $foundConfidenceThreshold  spec §11 "restricted-content confidence
     *                                           threshold" — an AI "found" below this is
     *                                           downgraded to UNCLEAR so a human decides
     *                                           rather than the domain being auto-rejected.
     */
    public function analyze(
        string $domain,
        CrawlResult $crawl,
        array $categories,
        float $foundConfidenceThreshold = 0.7,
    ): ContentAnalysisResult {
        $result = $this->rules->analyze($crawl, $categories);

        if ($result->status !== ContentStatus::NotFound) {
            return $result;
        }

        $classification = $this->classifier->classify($domain, $crawl, $categories);

        if (! $classification->success) {
            return $result->withSource('rules', $classification->errorReason);
        }

        $result = $result
            ->withNiche($classification->niche, $classification->nicheConfidence, $classification->nicheReason)
            ->withSource('rules+ai');

        $confidence = $classification->restrictedConfidence ?? 0.0;

        if ($classification->restrictedStatus === ContentStatus::Found) {
            return $confidence >= $foundConfidenceThreshold
                ? $result->withRestricted(
                    ContentStatus::Found,
                    $classification->restrictedCategory,
                    $confidence,
                    $classification->restrictedReason ?? 'ai_detected_restricted_content',
                )
                : $result->withRestricted(
                    ContentStatus::Unclear,
                    $classification->restrictedCategory,
                    $confidence,
                    'ai_flagged_below_confidence_threshold: '.($classification->restrictedReason ?? ''),
                );
        }

        if ($classification->restrictedStatus === ContentStatus::Unclear) {
            return $result->withRestricted(
                ContentStatus::Unclear,
                null,
                $confidence,
                $classification->restrictedReason ?? 'ai_could_not_determine_content_policy',
            );
        }

        return $result->withRestricted(
            ContentStatus::NotFound,
            null,
            $confidence,
            'no_restricted_content_found_by_rules_or_ai',
        );
    }
}
