<?php

namespace App\Services\ContentAnalysis;

use App\Services\Crawler\CrawlResult;

/**
 * LLM layer of the content cascade (PLAN.md §3). Returns the site's own subject
 * matter (niche) plus a second opinion on restricted content. Niche is never a
 * qualification gate — the orchestrator stores it for the UI only.
 */
interface ContentClassifier
{
    /**
     * @param  CategoryRules[]  $categories
     * @param  array<int, array{category: string, term: string, url: string, page_type: string}>  $suspectedMatches
     *              Weak keyword signals the rules layer declined to hard-fail on. Passed
     *              in so the model can judge intent — only it can tell a Vue "slots"
     *              article from casino slots.
     */
    public function classify(
        string $domain,
        CrawlResult $crawl,
        array $categories,
        array $suspectedMatches = [],
    ): ClassifierResult;
}
