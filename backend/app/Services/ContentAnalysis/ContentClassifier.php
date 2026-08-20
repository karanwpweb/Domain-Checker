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
     */
    public function classify(string $domain, CrawlResult $crawl, array $categories): ClassifierResult;
}
