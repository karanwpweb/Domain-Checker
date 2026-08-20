<?php

namespace App\Services\Crawler;

final readonly class CrawlResult
{
    /**
     * @param  CrawlEvidenceItem[]  $evidence
     */
    public function __construct(
        public CrawlStatus $status,
        public int $pagesCrawled,
        public array $evidence,
    ) {
    }
}
