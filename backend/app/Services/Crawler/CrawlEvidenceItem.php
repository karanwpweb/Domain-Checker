<?php

namespace App\Services\Crawler;

final readonly class CrawlEvidenceItem
{
    public function __construct(
        public string $url,
        public string $pageType,
        public string $excerpt,
    ) {
    }
}
