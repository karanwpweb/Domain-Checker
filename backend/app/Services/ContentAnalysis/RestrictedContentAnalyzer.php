<?php

namespace App\Services\ContentAnalysis;

use App\Services\Crawler\CrawlResult;
use App\Services\Crawler\CrawlStatus;
use App\Services\Qualification\ContentStatus;

/**
 * Rules-layer + context-layer of the cascade in task(20260819-055811).md §4/§18. The
 * AI classification layer (stage 3) is intentionally not implemented yet — no AI vendor
 * has been chosen (PLAN.md §11) — so cases the rules layer can't resolve confidently
 * currently fall out as NOT_FOUND once the crawl completed cleanly with no keyword hits,
 * rather than UNCLEAR. That's a known gap, not a design decision: revisit once an AI
 * classifier is wired in behind this same analyzer, for the ambiguous cases the plain
 * keyword layer is bound to miss (§4's news-article-about-gambling style false negatives
 * included).
 *
 * Pure function, no I/O — mirrors QualificationEngine/DomainNormalizer. Categories are
 * plain CategoryRules, not Eloquent models, built by the caller.
 */
final class RestrictedContentAnalyzer
{
    /**
     * @param  CategoryRules[]  $categories  checked in array order — first match wins
     */
    public function analyze(CrawlResult $crawl, array $categories): ContentAnalysisResult
    {
        if ($crawl->status !== CrawlStatus::Completed) {
            return new ContentAnalysisResult(
                status: ContentStatus::Unclear,
                category: null,
                confidence: 0.0,
                reason: 'crawl_'.$crawl->status->value,
                evidenceRefs: [],
            );
        }

        if ($crawl->evidence === []) {
            return new ContentAnalysisResult(
                status: ContentStatus::Unclear,
                category: null,
                confidence: 0.0,
                reason: 'no_content_retrieved',
                evidenceRefs: [],
            );
        }

        foreach ($categories as $category) {
            foreach ($crawl->evidence as $item) {
                $text = mb_strtolower($item->excerpt);
                $url = mb_strtolower($item->url);

                $match = $this->firstMatch($text, [...$category->keywords, ...$category->phrases])
                    ?? $this->firstMatch($url, $category->urlPatterns);

                if ($match === null) {
                    continue;
                }

                if ($this->firstMatch($text, $category->exclusions) !== null) {
                    continue;
                }

                return new ContentAnalysisResult(
                    status: ContentStatus::Found,
                    category: $category->slug,
                    confidence: 0.9,
                    reason: "matched \"{$match}\" on {$item->pageType} page",
                    evidenceRefs: [$item->url],
                );
            }
        }

        return new ContentAnalysisResult(
            status: ContentStatus::NotFound,
            category: null,
            confidence: 1.0,
            reason: 'no_restricted_keywords_matched',
            evidenceRefs: array_map(fn ($item) => $item->url, $crawl->evidence),
        );
    }

    /**
     * @param  string[]  $terms
     */
    private function firstMatch(string $haystack, array $terms): ?string
    {
        foreach ($terms as $term) {
            if ($term !== '' && str_contains($haystack, mb_strtolower($term))) {
                return $term;
            }
        }

        return null;
    }
}
