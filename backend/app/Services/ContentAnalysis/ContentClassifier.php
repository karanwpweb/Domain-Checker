<?php

namespace App\Services\ContentAnalysis;

use App\Services\Crawler\CrawlResult;

interface ContentClassifier
{
    /**
     * @param  CategoryRules[]  $categories  restricted categories to judge against
     */
    public function classify(string $domain, CrawlResult $crawl, array $categories): ClassifierResult;
}
