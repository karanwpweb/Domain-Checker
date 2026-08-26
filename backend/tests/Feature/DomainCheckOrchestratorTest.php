<?php

namespace Tests\Feature;

use App\Models\RestrictedCategory;
use App\Services\ContentAnalysis\CategoryRules;
use App\Services\Crawler\DomainCrawler;
use App\Services\Orchestration\DomainCheckOrchestrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DomainCheckOrchestratorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.key' => 'test-anthropic-key']);

        $this->app->instance(DomainCrawler::class, new DomainCrawler(
            maxPages: 1,
            timeoutSeconds: 5,
            userAgent: 'TestBot/1.0',
            policyPageSlugs: [],
            maxExcerptLength: 2000,
        ));
    }

    private function seedCasinoCategory(): void
    {
        $category = RestrictedCategory::create(['slug' => 'casino', 'label' => 'Casino', 'enabled' => true]);
        $category->keywords()->create(['term' => 'casino', 'type' => 'keyword']);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function anthropicJson(array $payload): array
    {
        return [
            'content' => [[
                'type' => 'text',
                'text' => json_encode($payload),
            ]],
        ];
    }

    public function test_restricted_content_fails_without_ever_calling_ahrefs_or_semrush(): void
    {
        $this->seedCasinoCategory();

        // A dedicated /casino/ section is strong evidence, so this rejects on the keyword
        // layer alone. A bare mention in homepage text would instead be a weak signal
        // routed to the classifier — see ContentAnalysisPipelineTest.
        Http::fake([
            'https://casino-example.com/' => Http::response('<html><body>Welcome.</body></html>', 200),
            'https://casino-example.com/sitemap.xml' => Http::response(
                '<?xml version="1.0"?><urlset><url><loc>https://casino-example.com/category/casino/</loc></url></urlset>', 200,
            ),
            'api.anthropic.com/*' => Http::response(['error' => 'should not be called'], 500),
            'api.ahrefs.com/*' => Http::response(['error' => 'should not be called'], 500),
            'api.semrush.com/*' => Http::response('should not be called', 500),
        ]);

        $check = app(DomainCheckOrchestrator::class)->run('https://casino-example.com/');

        $this->assertSame('found', $check->contentAnalysis->status);
        $this->assertSame('fail', $check->qualificationResult->automated_status);
        $this->assertStringContainsString('restricted_content:casino', $check->qualificationResult->reason);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'ahrefs.com'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'semrush.com'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'anthropic.com'));
        $this->assertNull($check->metrics);
        $this->assertSame('Casino', $check->contentAnalysis->niche);
    }

    public function test_high_dr_domain_passes_without_fetching_worldwide_traffic(): void
    {
        Http::fake([
            'https://good-example.com/' => Http::response('<html><body>A perfectly normal SaaS blog.</body></html>', 200),
            'api.anthropic.com/*' => Http::response($this->anthropicJson([
                'niche' => 'SaaS',
                'niche_confidence' => 0.9,
                'niche_reason' => 'Software blog',
                'restricted_status' => 'not_found',
                'restricted_category' => null,
                'restricted_confidence' => 0.9,
                'restricted_reason' => 'No restricted content',
            ]), 200),
            'api.ahrefs.com/*' => Http::response(['domain_rating' => ['domain_rating' => 70]], 200),
            'api.semrush.com/*' => Http::response("Database;Organic Traffic\nus;5000", 200),
        ]);

        $check = app(DomainCheckOrchestrator::class)->run('good-example.com');

        $this->assertSame('pass', $check->qualificationResult->automated_status);
        $this->assertSame('SaaS', $check->contentAnalysis->niche);
        $this->assertSame(70, $check->metrics->dr);
        $this->assertSame(5000, $check->metrics->us_traffic);
        $this->assertNull($check->metrics->worldwide_traffic);

        // Assert the behaviour, not a request tally — sitemap discovery probes robots.txt
        // and several fallback paths, so an exact count is brittle. What matters is that
        // the expensive worldwide-traffic query is never issued when DR clears the
        // minimum: US-only is ~10 Semrush units, worldwide is ~1,220.
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'semrush')
            && ! str_contains($request->url(), 'database=us'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'ahrefs'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'anthropic'));
    }

    public function test_low_dr_domain_triggers_the_worldwide_traffic_fetch_for_the_exception(): void
    {
        Http::fake([
            'https://lowdr-example.com/' => Http::response('<html><body>A small blog.</body></html>', 200),
            'api.anthropic.com/*' => Http::response($this->anthropicJson([
                'niche' => 'Personal Blog',
                'niche_confidence' => 0.8,
                'restricted_status' => 'not_found',
                'restricted_confidence' => 0.9,
            ]), 200),
            'api.ahrefs.com/*' => Http::response(['domain_rating' => ['domain_rating' => 30]], 200),
            'api.semrush.com/*' => function ($request) {
                $hasDatabase = str_contains((string) $request->url(), 'database=us');

                return $hasDatabase
                    ? Http::response("Database;Organic Traffic\nus;12000", 200)
                    : Http::response("Database;Organic Traffic\nus;12000\nin;70000", 200);
            },
        ]);

        $check = app(DomainCheckOrchestrator::class)->run('lowdr-example.com');

        $this->assertSame(30, $check->metrics->dr);
        $this->assertSame(82000, $check->metrics->worldwide_traffic);
        $this->assertSame('review', $check->qualificationResult->automated_status);
        $this->assertTrue((bool) $check->qualificationResult->exception_triggered);
    }

    public function test_invalid_domain_input_produces_an_error_verdict_without_a_domain_record(): void
    {
        Http::fake();

        $check = app(DomainCheckOrchestrator::class)->run('not a domain @@@');

        $this->assertNull($check->domain_id);
        $this->assertSame('error', $check->qualificationResult->automated_status);
        Http::assertNothingSent();
    }

    /**
     * The queries sent to each site's own search box. Order is the whole point: taking
     * the first two keywords as stored takes them alphabetically, which searched the
     * casino category for "baccarat" and "blackjack" and never once for "casino".
     */
    public function test_the_best_query_for_each_category_is_chosen_and_sent_first(): void
    {
        $orchestrator = app(DomainCheckOrchestrator::class);
        $method = new \ReflectionMethod($orchestrator, 'searchTermsFor');
        $method->setAccessible(true);

        $terms = $method->invoke($orchestrator, [
            new CategoryRules(
                slug: 'casino',
                label: 'Casino',
                keywords: ['baccarat', 'blackjack', 'casino', 'slots'],
            ),
            new CategoryRules(
                slug: 'crypto',
                label: 'Crypto',
                keywords: ['crypto mining', 'cryptocurrency', 'nft'],
            ),
        ]);

        // Each category's own word first, interleaved, so a cap on how many queries get
        // sent falls on a second choice rather than on a whole category.
        $this->assertSame(['casino', 'cryptocurrency', 'slots', 'nft'], $terms);
    }

    /**
     * End-to-end proof that body text is read, not just URLs. Nothing in this site's
     * sitemap names the category — the evidence exists only in the article's words, and
     * only the site's own search knows which article that is.
     */
    public function test_an_article_found_by_site_search_is_read_and_counted(): void
    {
        $this->seedCasinoCategory();

        $this->app->instance(DomainCrawler::class, new DomainCrawler(
            maxPages: 1,
            timeoutSeconds: 5,
            userAgent: 'TestBot/1.0',
            policyPageSlugs: [],
            maxExcerptLength: 2000,
            searchProbe: new \App\Services\Crawler\SiteSearchProbe(5, 'TestBot/1.0'),
        ));

        Http::fake([
            'https://news-example.com/' => Http::response('<html><body>wp-content Tech news</body></html>'),
            'https://news-example.com/sitemap.xml' => Http::response(
                '<?xml version="1.0"?><urlset><url><loc>https://news-example.com/a-weekend-away/</loc></url></urlset>',
            ),
            'https://news-example.com/?s=zxqvwmkjrp' => Http::response('<nav><a href="/">Home</a></nav>'),
            'https://news-example.com/?s=casino' => Http::response(
                '<nav><a href="/">Home</a></nav><a href="/a-weekend-away/">A weekend away</a>',
            ),
            'https://news-example.com/a-weekend-away' => Http::response(
                '<html><body>We spent the evening in the casino.</body></html>',
            ),
            'api.anthropic.com/*' => Http::response($this->anthropicJson([
                'niche' => 'Gambling affiliate',
                'niche_category' => 'other',
                'is_multi_topic' => false,
                'restricted_status' => 'found',
                'restricted_category' => 'casino',
                'restricted_confidence' => 0.95,
                'restricted_reason' => 'promotes casino play',
            ])),
            '*' => Http::response('', 404),
        ]);

        $check = app(DomainCheckOrchestrator::class)->run('https://news-example.com/');

        $this->assertSame(1, $check->contentAnalysis->article_pages_read);
        $this->assertSame(1, $check->contentAnalysis->sitemap_urls_seen);
        $this->assertSame('fail', $check->qualificationResult->automated_status);
    }
}
