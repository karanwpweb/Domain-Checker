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

        // Weak keyword signals reach the model as explicit questions rather than being
        // silently dropped or hard-failed — see RestrictedContentAnalyzer's docblock.
        $ai = $this->classifier->classify($domain, $crawl, $categories, $rules->suspectedMatches);

        if (! $ai->success) {
            // Weak signals with no adjudicator is the one case where falling back to the
            // keyword verdict is unsafe: the rules layer deliberately withheld judgement,
            // so "not_found" here would quietly PASS a domain that flagged for casino or
            // crypto. Send it to a human instead (spec §20 — never a silent pass).
            if ($rules->suspectedMatches !== []) {
                return $this->withMeta(
                    new ContentAnalysisResult(
                        status: ContentStatus::Unclear,
                        category: $rules->suspectedMatches[0]['category'] ?? null,
                        confidence: 0.0,
                        reason: 'weak_signals_unadjudicated: classifier unavailable',
                        evidenceRefs: $rules->evidenceRefs,
                        suspectedMatches: $rules->suspectedMatches,
                    ),
                    analysisSource: 'rules',
                    classifierError: $ai->errorReason,
                );
            }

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

            // The confidence threshold exists to protect focused publishers that cover a
            // restricted topic editorially — a health site writing about a
            // vaccine-incentive lottery, an SEO site reporting Google's gambling ad
            // policy. That defence assumes an editorial focus to be innocent about.
            //
            // A multi-topic content farm has none: it publishes whatever it is paid to
            // publish, which is precisely the spec's "appears willing to publish"
            // (§4). So on a farm, a flagged category is taken at face value.
            // agilitypr.com (casino, 0.25) and dotmagazine.co.uk (crypto, 0.65) both had
            // real restricted content discarded by the threshold and were then rejected
            // on the vaguer multi-topic ground instead.
            $farmRemovesBenefitOfDoubt = $ai->isMultiTopic && $aiConfidence > 0.0;

            if ($aiConfidence >= $threshold || $farmRemovesBenefitOfDoubt) {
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

        // Last gate for content farms: a farm gets no benefit of the doubt from the
        // model clearing the keyword hits either. If the rules layer saw casino, crypto
        // or adult signals and the site is a farm, the signal stands — a site that
        // publishes whatever it is paid to publish is, by definition, accepting that
        // content. Focused publishers are untouched by this, which is what keeps
        // healthline.com and seroundtable.com passing.
        if ($ai->isMultiTopic && $status !== ContentStatus::Found && $rules->suspectedMatches !== []) {
            $signal = $rules->suspectedMatches[0];
            $count = $signal['match_count'] ?? null;

            $status = ContentStatus::Found;
            $category = $signal['category'];
            $confidence = max($confidence, 0.7);
            $reason = sprintf(
                'restricted signal "%s" on a multi-topic site%s',
                $signal['term'],
                $count !== null ? " ({$count} article URLs)" : '',
            );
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
            nicheCategory: $ai->nicheCategory,
            isMultiTopic: $ai->isMultiTopic,
            multiTopicReason: $ai->multiTopicReason,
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
        ?string $nicheCategory = null,
        bool $isMultiTopic = false,
        ?string $multiTopicReason = null,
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
            nicheCategory: $nicheCategory ?? $result->nicheCategory,
            isMultiTopic: $isMultiTopic || $result->isMultiTopic,
            multiTopicReason: $multiTopicReason ?? $result->multiTopicReason,
        );
    }
}
