<?php

namespace Tests\Unit\ContentAnalysis;

use App\Services\ContentAnalysis\CategoryRules;
use App\Services\ContentAnalysis\RestrictedContentAnalyzer;
use App\Services\Crawler\CrawlEvidenceItem;
use App\Services\Crawler\CrawlResult;
use App\Services\Crawler\CrawlStatus;
use App\Services\Qualification\ContentStatus;
use PHPUnit\Framework\TestCase;

class RestrictedContentAnalyzerTest extends TestCase
{
    private RestrictedContentAnalyzer $analyzer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->analyzer = new RestrictedContentAnalyzer;
    }

    private function casinoCategory(array $exclusions = []): CategoryRules
    {
        return new CategoryRules(
            slug: 'casino',
            label: 'Casino',
            keywords: ['casino', 'slots'],
            exclusions: $exclusions,
        );
    }

    public function test_keyword_match_on_homepage_returns_found(): void
    {
        $crawl = new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem('https://example.com/', 'homepage', 'Welcome to our online casino, play slots now!'),
        ]);

        $result = $this->analyzer->analyze($crawl, [$this->casinoCategory()]);

        $this->assertSame(ContentStatus::Found, $result->status);
        $this->assertSame('casino', $result->category);
        $this->assertSame(['https://example.com/'], $result->evidenceRefs);
    }

    public function test_url_pattern_match_on_sitemap_entry_returns_found(): void
    {
        $category = new CategoryRules(slug: 'casino', label: 'Casino', urlPatterns: ['/casino/']);
        $crawl = new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem('https://example.com/category/casino/', 'sitemap', 'https://example.com/category/casino/'),
        ]);

        $result = $this->analyzer->analyze($crawl, [$category]);

        $this->assertSame(ContentStatus::Found, $result->status);
    }

    public function test_no_keyword_hits_on_completed_crawl_returns_not_found(): void
    {
        $crawl = new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem('https://example.com/', 'homepage', 'A perfectly ordinary technology blog.'),
        ]);

        $result = $this->analyzer->analyze($crawl, [$this->casinoCategory()]);

        $this->assertSame(ContentStatus::NotFound, $result->status);
    }

    public function test_context_layer_exclusion_suppresses_a_false_positive(): void
    {
        // spec §18 example: a news article *reporting on* gambling regulation, not
        // promoting a casino.
        $crawl = new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem('https://example.com/news/1', 'homepage', 'New casino regulation news: government tightens gambling oversight laws.'),
        ]);

        $result = $this->analyzer->analyze($crawl, [$this->casinoCategory(exclusions: ['regulation', 'oversight'])]);

        $this->assertSame(ContentStatus::NotFound, $result->status);
    }

    public function test_blocked_crawl_returns_unclear_not_a_silent_pass(): void
    {
        $crawl = new CrawlResult(CrawlStatus::Blocked, 1, []);

        $result = $this->analyzer->analyze($crawl, [$this->casinoCategory()]);

        $this->assertSame(ContentStatus::Unclear, $result->status);
        $this->assertSame('crawl_blocked', $result->reason);
    }

    public function test_first_matching_category_wins_when_multiple_configured(): void
    {
        $crypto = new CategoryRules(slug: 'crypto', label: 'Crypto', keywords: ['bitcoin']);
        $casino = $this->casinoCategory();

        $crawl = new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem('https://example.com/', 'homepage', 'We cover bitcoin and casino news.'),
        ]);

        $result = $this->analyzer->analyze($crawl, [$crypto, $casino]);

        $this->assertSame('crypto', $result->category);
    }
}
