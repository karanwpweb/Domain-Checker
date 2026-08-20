<?php

namespace App\Services\ContentAnalysis;

use App\Services\Crawler\CrawlResult;
use App\Services\Crawler\CrawlStatus;
use App\Services\Qualification\ContentStatus;

/**
 * Rules layer first, OpenRouter only when a crawl produced evidence and keywords
 * did not already FOUND. Keyword FOUND is a hard fail — no LLM spend, niche is
 * the matched restricted label. If the LLM call fails, the keyword verdict
 * stands (PLAN.md §3 / spec §20).
 */
final class ContentAnalysisPipeline
{
    public function __construct(
        private readonly RestrictedContentAnalyzer $analyzer,
        private readonly ContentClassifier $classifier,
    ) {
    }

    /**
     * @param  CategoryRules[]  $categories
     */
    public function analyze(string $domain, CrawlResult $crawl, array $categories): ContentAnalysisResult
    {
        $rules = $this->analyzer->analyze($crawl, $categories);
        $threshold = (float) (config('services.ai_classifier.confidence_threshold') ?? 0.7);

        if ($crawl->status !== CrawlStatus::Completed || $crawl->evidence === []) {
            return $this->withMeta($rules, analysisSource: 'rules');
        }

        if ($rules->status === ContentStatus::Found) {
            $label = $this->labelFor($rules->category, $categories);

            return $this->withMeta(
                $rules,
                niche: $label,
                nicheConfidence: $rules->confidence,
                nicheReason: 'Restricted category from keyword rules; LLM skipped.',
                analysisSource: 'rules',
            );
        }

        $ai = $this->classifier->classify($domain, $crawl, $categories);

        if (! $ai->success) {
            return $this->withMeta(
                $rules,
                analysisSource: 'rules',
                classifierError: $ai->errorReason,
            );
        }

        $status = $rules->status;
        $category = $rules->category;
        $confidence = $rules->confidence;
        $reason = $rules->reason;

        if ($ai->restrictedStatus === ContentStatus::Found) {
            $aiConfidence = $ai->restrictedConfidence ?? 0.0;
            if ($aiConfidence >= $threshold) {
                $status = ContentStatus::Found;
                $category = $ai->restrictedCategory;
                $confidence = $aiConfidence;
                $reason = $ai->restrictedReason ?? 'ai_restricted_content_found';
            } else {
                $status = ContentStatus::Unclear;
                $category = $ai->restrictedCategory;
                $confidence = $aiConfidence;
                $reason = 'ai_restricted_content_below_confidence_threshold';
            }
        } elseif ($ai->restrictedStatus === ContentStatus::Unclear && $status === ContentStatus::NotFound) {
            $status = ContentStatus::Unclear;
            $confidence = $ai->restrictedConfidence ?? 0.0;
            $reason = $ai->restrictedReason ?? 'ai_content_policy_unclear';
        }

        return $this->withMeta(
            new ContentAnalysisResult(
                status: $status,
                category: $category,
                confidence: $confidence,
                reason: $reason,
                evidenceRefs: $rules->evidenceRefs,
            ),
            niche: $ai->niche,
            nicheConfidence: $ai->nicheConfidence,
            nicheReason: $ai->nicheReason,
            analysisSource: 'rules+ai',
        );
    }

    /**
     * @param  CategoryRules[]  $categories
     */
    private function labelFor(?string $slug, array $categories): ?string
    {
        if ($slug === null) {
            return null;
        }

        foreach ($categories as $category) {
            if ($category->slug === $slug) {
                return $category->label;
            }
        }

        return $slug;
    }

    private function withMeta(
        ContentAnalysisResult $result,
        ?string $niche = null,
        ?float $nicheConfidence = null,
        ?string $nicheReason = null,
        string $analysisSource = 'rules',
        ?string $classifierError = null,
    ): ContentAnalysisResult {
        return new ContentAnalysisResult(
            status: $result->status,
            category: $result->category,
            confidence: $result->confidence,
            reason: $result->reason,
            evidenceRefs: $result->evidenceRefs,
            niche: $niche ?? $result->niche,
            nicheConfidence: $nicheConfidence ?? $result->nicheConfidence,
            nicheReason: $nicheReason ?? $result->nicheReason,
            analysisSource: $analysisSource,
            classifierError: $classifierError,
        );
    }
}
