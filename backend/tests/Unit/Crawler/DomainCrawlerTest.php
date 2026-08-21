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

    /**
     * Regression: aibudwp.com hid a casino article behind an All-in-One-SEO sitemap
     * index. /sitemap.xml was a <sitemapindex> (not a <urlset>) with CDATA-wrapped
     * <loc> values, so the crawler collected zero URLs and the restricted article was
     * invisible to both the keyword layer and the LLM. The domain reported "Clear".
     */
    public function test_follows_a_sitemap_index_and_parses_cdata_wrapped_locations(): void
    {
        $index = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .'<sitemap><loc><![CDATA[https://example.com/post-sitemap.xml]]></loc></sitemap>'
            .'</sitemapindex>';

        $child = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .'<url><loc><![CDATA[https://example.com/a-normal-post/]]></loc></url>'
            .'<url><loc><![CDATA[https://example.com/chatbots-in-the-casino-world/]]></loc></url>'
            .'</urlset>';

        Http::fake([
            'https://example.com/' => Http::response('<html><body>A WordPress plugin blog.</body></html>', 200),
            'https://example.com/sitemap.xml' => Http::response($index, 200),
            'https://example.com/post-sitemap.xml' => Http::response($child, 200),
        ]);

        $result = $this->crawler(slugs: [])->crawl('example.com');

        $urls = array_map(fn ($e) => $e->url, $result->evidence);
        $this->assertContains(
            'https://example.com/chatbots-in-the-casino-world/',
            $urls,
            'a restricted article behind a sitemap index must still reach the detector',
        );
        $this->assertContains('https://example.com/a-normal-post/', $urls);
    }

    /**
     * Regression: the production config has 14 policy slugs and maxPages 15, so the
     * slug loop consumed every page slot and the sitemap fetch — previously gated on
     * remaining budget — never ran at all. Sitemap detection was dead in production.
     */
    public function test_sitemap_is_still_fetched_when_policy_slugs_exhaust_the_page_budget(): void
    {
        $slugs = ['write-for-us', 'guest-post', 'advertise', 'about'];

        $crawler = new DomainCrawler(
            maxPages: 5, // 1 homepage + 4 slugs = budget fully consumed
            timeoutSeconds: 5,
            userAgent: 'TestBot/1.0',
            policyPageSlugs: $slugs,
            maxExcerptLength: 2000,
        );

        Http::fake([
            'https://example.com/sitemap.xml' => Http::response(
                '<?xml version="1.0"?><urlset><url><loc>https://example.com/casino-bonus-guide/</loc></url></urlset>', 200,
            ),
            'https://example.com/' => Http::response('<html><body>A blog.</body></html>', 200),
            '*' => Http::response('', 404),
        ]);

        $result = $crawler->crawl('example.com');

        $urls = array_map(fn ($e) => $e->url, $result->evidence);
        $this->assertContains(
            'https://example.com/casino-bonus-guide/',
            $urls,
            'the sitemap must not lose its slot to policy-page fetches',
        );
    }

    public function test_keeps_every_sitemap_url_so_a_lone_restricted_article_is_not_truncated_away(): void
    {
        // The real case: one casino article among a thousand legitimate posts. The old
        // 50-URL cap dropped it.
        $entries = '';
        for ($i = 1; $i <= 300; $i++) {
            $entries .= "<url><loc>https://example.com/post-{$i}/</loc></url>";
        }
        $entries .= '<url><loc>https://example.com/best-casino-bonuses/</loc></url>';

        Http::fake([
            'https://example.com/' => Http::response('<html><body>A blog.</body></html>', 200),
            'https://example.com/sitemap.xml' => Http::response(
                '<?xml version="1.0"?><urlset>'.$entries.'</urlset>', 200,
            ),
        ]);

        $result = $this->crawler(slugs: [])->crawl('example.com');

        $urls = array_map(fn ($e) => $e->url, $result->evidence);
        $this->assertContains('https://example.com/best-casino-bonuses/', $urls);
    }
}
