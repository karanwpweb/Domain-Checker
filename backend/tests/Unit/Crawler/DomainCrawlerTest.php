<?php

namespace Tests\Unit\Crawler;

use App\Services\Crawler\CrawlStatus;
use App\Services\Crawler\DomainCrawler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DomainCrawlerTest extends TestCase
{
    private function crawler(array $slugs = ['write-for-us', 'about']): DomainCrawler
    {
        return new DomainCrawler(
            maxPages: 15,
            timeoutSeconds: 5,
            userAgent: 'TestBot/1.0',
            policyPageSlugs: $slugs,
            maxExcerptLength: 2000,
        );
    }

    public function test_crawls_homepage_and_policy_pages_successfully(): void
    {
        Http::fake([
            'https://example.com/' => Http::response('<html><head><title>Example</title></head><body><p>Welcome</p></body></html>', 200),
            'https://example.com/write-for-us' => Http::response('<html><body>We accept guest posts on tech topics.</body></html>', 200),
            'https://example.com/about' => Http::response('', 404),
            'https://example.com/sitemap.xml' => Http::response('', 404),
        ]);

        $result = $this->crawler()->crawl('example.com');

        $this->assertSame(CrawlStatus::Completed, $result->status);
        $pageTypes = array_map(fn ($e) => $e->pageType, $result->evidence);
        $this->assertContains('homepage', $pageTypes);
        $this->assertContains('write_for_us', $pageTypes);
        $this->assertStringContainsString('guest posts', collect($result->evidence)->firstWhere('pageType', 'write_for_us')->excerpt);
    }

    public function test_detects_a_cloudflare_style_challenge_as_blocked(): void
    {
        Http::fake([
            'https://example.com/' => Http::response('<html><body>Checking your browser before accessing example.com...</body></html>', 503),
        ]);

        $result = $this->crawler()->crawl('example.com');

        $this->assertSame(CrawlStatus::Blocked, $result->status);
    }

    public function test_connection_failure_is_reported_as_error(): void
    {
        Http::fake(function () {
            throw new ConnectionException('Could not resolve host');
        });

        $result = $this->crawler()->crawl('nonexistent-domain-xyz.com');

        $this->assertSame(CrawlStatus::Error, $result->status);
        $this->assertSame(0, $result->pagesCrawled);
    }

    public function test_timeout_is_reported_distinctly_from_a_generic_error(): void
    {
        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Operation timed out after 5000 milliseconds');
        });

        $result = $this->crawler()->crawl('slow-example.com');

        $this->assertSame(CrawlStatus::Timeout, $result->status);
    }

    public function test_falls_back_to_http_when_https_connection_fails(): void
    {
        Http::fake([
            'https://example.com/' => fn () => throw new ConnectionException('SSL error'),
            'http://example.com/' => Http::response('<html><body>plain http site</body></html>', 200),
        ]);

        $result = $this->crawler(slugs: [])->crawl('example.com');

        $this->assertSame(CrawlStatus::Completed, $result->status);
        $this->assertStringContainsString('plain http site', $result->evidence[0]->excerpt);
    }

    public function test_sitemap_urls_are_recorded_as_evidence_without_extra_fetches(): void
    {
        $sitemap = '<?xml version="1.0"?><urlset><url><loc>https://example.com/category/casino/</loc></url><url><loc>https://example.com/blog/post-1/</loc></url></urlset>';

        Http::fake([
            'https://example.com/' => Http::response('<html><body>home</body></html>', 200),
            'https://example.com/sitemap.xml' => Http::response($sitemap, 200),
        ]);

        $result = $this->crawler(slugs: [])->crawl('example.com');

        $sitemapEvidence = array_values(array_filter($result->evidence, fn ($e) => $e->pageType === 'sitemap'));
        $this->assertCount(2, $sitemapEvidence);
        $this->assertSame('https://example.com/category/casino/', $sitemapEvidence[0]->url);
    }
}
