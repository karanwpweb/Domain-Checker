<?php

namespace App\Services\Crawler;

final readonly class CrawlResult
{
    /**
     * Share of child sitemaps that may fail before coverage is considered unreliable.
     *
     * Calibrated against two real cases: kinsta.com lost 2 children but still read 2,909
     * URLs — flagging that would flood the review queue for nothing. businessabc.net lost
     * 10 of 12 children, read 39 URLs of ~22,500, and its 57 casino articles were all in
     * the missing part. The distinction is proportion, not any failure at all.
     */
    private const MAX_TOLERATED_FAILURE_RATIO = 0.30;

    /**
     * @param  CrawlEvidenceItem[]  $evidence
     */
    public function __construct(
        public CrawlStatus $status,
        public int $pagesCrawled,
        public array $evidence,
        public int $sitemapChildrenFailed = 0,
        public int $sitemapChildrenAttempted = 0,
        /** Pages the site's own search returned for a restricted term. */
        public int $siteSearchHits = 0,
    ) {
    }

    /**
     * True when enough of the sitemap is missing that "no restricted content found" would
     * be a claim about the pages we saw rather than about the site.
     */
    public function sitemapWasPartiallyRead(): bool
    {
        if ($this->sitemapChildrenFailed === 0 || $this->sitemapChildrenAttempted === 0) {
            return false;
        }

        // Every child failing means we have no article URLs at all, whatever the count.
        if ($this->sitemapChildrenFailed === $this->sitemapChildrenAttempted) {
            return true;
        }

        return ($this->sitemapChildrenFailed / $this->sitemapChildrenAttempted)
            > self::MAX_TOLERATED_FAILURE_RATIO;
    }

    public function sitemapCoverageSummary(): string
    {
        return sprintf(
            '%d of %d child sitemaps unreadable',
            $this->sitemapChildrenFailed,
            $this->sitemapChildrenAttempted,
        );
    }
}
