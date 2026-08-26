<?php

namespace Tests\Unit\Crawler;

use App\Services\Crawler\CrawlStatus;
use App\Services\Crawler\DomainCrawler;
use App\Services\Crawler\SiteSearchProbe;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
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
            searchProbe: new SiteSearchProbe(timeoutSeconds: 5, userAgent: 'TestBot/1.0'),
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

    /**
     * @return array<string, array{int, string}>
     */
    public static function botProtectionResponses(): array
    {
        return [
            'cloudflare interstitial' => [503, '<html><body>Checking your browser before accessing…</body></html>'],
            'cloudflare just a moment' => [503, '<html><title>Just a moment...</title></html>'],
            'plain 403 refusal' => [403, '<html><body>Forbidden</body></html>'],
            'rate limited' => [429, '<html><body>Too many requests</body></html>'],
            'captcha wall' => [200, '<html><body>Please complete the CAPTCHA to continue</body></html>'],
            'datadome' => [200, '<html><body>datadome bot detection</body></html>'],
            'imperva' => [200, '<html><body>Request unsuccessful. Incident ID: 1234</body></html>'],
        ];
    }

    #[DataProvider('botProtectionResponses')]
    public function test_recognises_common_bot_protection_as_blocked(int $status, string $body): void
    {
        Http::fake(['https://example.com/' => Http::response($body, $status)]);

        $this->assertSame(CrawlStatus::Blocked, $this->crawler()->crawl('example.com')->status);
    }

    public function test_a_plain_503_outage_is_an_error_not_bot_protection(): void
    {
        // Distinguishing these matters: bot-protected sites may be perfectly good and
        // just need a manual look, whereas an outage is a broken site.
        Http::fake(['https://example.com/' => Http::response('<html><body>Service Unavailable</body></html>', 503)]);

        $this->assertSame(CrawlStatus::Error, $this->crawler()->crawl('example.com')->status);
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

    /**
     * Regression: ccr-mag.com's /sitemap.xml 301-redirects to its homepage. The crawler
     * followed the redirect, got HTML, failed to parse it as XML, and recorded zero URLs
     * — hiding 25 casino articles behind a PASS. The real sitemap was declared only in
     * robots.txt, at /sitemap_index.xml.
     */
    public function test_reads_the_sitemap_declared_in_robots_when_sitemap_xml_redirects_to_html(): void
    {
        $home = '<html><body>A commercial construction trade publication.</body></html>';

        Http::fake([
            'https://example.com/' => Http::response($home, 200),
            'https://example.com/robots.txt' => Http::response(
                "User-agent: *\nDisallow:\nSitemap: https://example.com/sitemap_index.xml\n", 200,
            ),
            // The trap: looks like a success, but the body is the homepage.
            'https://example.com/sitemap.xml' => Http::response($home, 200),
            'https://example.com/sitemap_index.xml' => Http::response(
                '<?xml version="1.0"?><sitemapindex><sitemap><loc>https://example.com/post-sitemap1.xml</loc></sitemap></sitemapindex>', 200,
            ),
            'https://example.com/post-sitemap1.xml' => Http::response(
                '<?xml version="1.0"?><urlset>'
                .'<url><loc>https://example.com/office-fitout-trends/</loc></url>'
                .'<url><loc>https://example.com/10-top-skilled-based-casino-games/</loc></url>'
                .'</urlset>', 200,
            ),
        ]);

        $result = $this->crawler(slugs: [])->crawl('example.com');

        $urls = array_map(fn ($e) => $e->url, $result->evidence);
        $this->assertContains(
            'https://example.com/10-top-skilled-based-casino-games/',
            $urls,
            'a sitemap declared only in robots.txt must still be read',
        );
    }

    /**
     * Regression: smittenkitchen.com's robots.txt publishes "Sitemap: http:///sitemap.xml"
     * — an empty host. Passing that to the HTTP client threw a MalformedUriException that
     * failed the whole domain check, so the domain got no verdict at all. Malformed
     * candidates are skipped and the valid one in the same file is used.
     */
    public function test_a_malformed_sitemap_url_in_robots_does_not_fail_the_check(): void
    {
        Http::fake([
            'https://example.com/' => Http::response('<html><body>A recipe blog.</body></html>', 200),
            'https://example.com/robots.txt' => Http::response(
                "User-agent: *\n"
                ."Sitemap: http:///sitemap.xml\n"          // malformed: no host
                ."Sitemap: not-even-a-url\n"
                ."Sitemap: https://example.com/sitemap.xml\n",
                200,
            ),
            'https://example.com/sitemap.xml' => Http::response(
                '<?xml version="1.0"?><urlset><url><loc>https://example.com/recipes/</loc></url></urlset>', 200,
            ),
        ]);

        $result = $this->crawler(slugs: [])->crawl('example.com');

        $this->assertSame(CrawlStatus::Completed, $result->status);
        $this->assertContains(
            'https://example.com/recipes/',
            array_map(fn ($e) => $e->url, $result->evidence),
            'the valid sitemap in the same robots.txt must still be read',
        );
    }

    public function test_a_malformed_child_sitemap_url_is_skipped(): void
    {
        Http::fake([
            'https://example.com/' => Http::response('<html><body>Blog.</body></html>', 200),
            'https://example.com/robots.txt' => Http::response('', 404),
            'https://example.com/sitemap_index.xml' => Http::response(
                '<?xml version="1.0"?><sitemapindex>'
                .'<sitemap><loc>http:///broken.xml</loc></sitemap>'
                .'<sitemap><loc>https://example.com/post-sitemap1.xml</loc></sitemap>'
                .'</sitemapindex>', 200,
            ),
            'https://example.com/post-sitemap1.xml' => Http::response(
                '<?xml version="1.0"?><urlset><url><loc>https://example.com/good-post/</loc></url></urlset>', 200,
            ),
        ]);

        $result = $this->crawler(slugs: [])->crawl('example.com');

        $this->assertSame(CrawlStatus::Completed, $result->status);
        $this->assertContains(
            'https://example.com/good-post/',
            array_map(fn ($e) => $e->url, $result->evidence),
        );
    }

    public function test_follows_many_child_sitemaps_not_just_the_first_few(): void
    {
        // ccr-mag.com splits into 43 child sitemaps; reading only the first handful
        // misses most of the site.
        $children = '';
        $fakes = [
            'https://example.com/' => Http::response('<html><body>Blog.</body></html>', 200),
            'https://example.com/robots.txt' => Http::response('', 404),
        ];

        for ($i = 1; $i <= 20; $i++) {
            $children .= "<sitemap><loc>https://example.com/post-sitemap{$i}.xml</loc></sitemap>";
            $fakes["https://example.com/post-sitemap{$i}.xml"] = Http::response(
                '<?xml version="1.0"?><urlset><url><loc>https://example.com/post-'.$i.'/</loc></url></urlset>', 200,
            );
        }

        // The restricted article sits in the last child sitemap.
        $fakes['https://example.com/post-sitemap20.xml'] = Http::response(
            '<?xml version="1.0"?><urlset><url><loc>https://example.com/best-casino-bonuses/</loc></url></urlset>', 200,
        );

        $fakes['https://example.com/sitemap_index.xml'] = Http::response(
            '<?xml version="1.0"?><sitemapindex>'.$children.'</sitemapindex>', 200,
        );

        Http::fake($fakes);

        $result = $this->crawler(slugs: [])->crawl('example.com');

        $urls = array_map(fn ($e) => $e->url, $result->evidence);
        $this->assertContains('https://example.com/best-casino-bonuses/', $urls);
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

    /**
     * The whole point of the search layer: a site can carry restricted coverage without a
     * single restricted word in any URL, so the words themselves have to be read. Every
     * URL below is innocuous; only the article bodies give it away.
     */
    public function test_reads_the_body_of_articles_the_site_search_returns(): void
    {
        Http::fake([
            'https://example.com/' => Http::response('<html><body>wp-content Tech news</body></html>'),
            'https://example.com/robots.txt' => Http::response('', 404),
            'https://example.com/sitemap*' => Http::response('', 404),
            'https://example.com/wp-sitemap.xml' => Http::response('', 404),
            'https://example.com/write-for-us' => Http::response('', 404),
            'https://example.com/about' => Http::response('', 404),
            'https://example.com/?s=casino' => Http::response(
                '<a href="/2024/11/07/vegas-trip/">Inside the Venetian Hotel and Casino</a>',
            ),
            'https://example.com/2024/11/07/vegas-trip' => Http::response(
                '<html><body>The casino floor runs 24 hours a day.</body></html>',
            ),
        ]);

        $result = $this->crawler()->crawl('example.com', ['casino']);

        $article = collect($result->evidence)->firstWhere('pageType', 'article');

        $this->assertNotNull($article, 'the searched article should have been fetched');
        $this->assertSame('https://example.com/2024/11/07/vegas-trip', $article->url);
        $this->assertStringContainsString('casino floor', $article->excerpt);
        $this->assertSame(1, $result->siteSearchHits);
    }

    public function test_a_site_with_no_search_results_is_left_alone(): void
    {
        Http::fake([
            'https://example.com/' => Http::response('<html><body>wp-content Recipes</body></html>'),
            '*' => Http::response('<html><body>Nothing found</body></html>'),
        ]);

        $result = $this->crawler()->crawl('example.com', ['casino']);

        $this->assertSame(0, $result->siteSearchHits);
        $this->assertNull(collect($result->evidence)->firstWhere('pageType', 'article'));
    }

    public function test_search_is_skipped_entirely_when_no_terms_are_configured(): void
    {
        Http::fake([
            'https://example.com/' => Http::response('<html><body>Hello</body></html>'),
            '*' => Http::response('', 404),
        ]);

        $this->crawler()->crawl('example.com');

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '?s='));
    }
}
