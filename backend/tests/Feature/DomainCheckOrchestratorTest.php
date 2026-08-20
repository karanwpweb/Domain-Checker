<?php

namespace Tests\Feature;

use App\Models\RestrictedCategory;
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

        // maxPages: 1 -> homepage only, no policy-page/sitemap fetches — keeps these
        // tests' HTTP-call assertions about the metric providers, not crawl breadth
        // (that's DomainCrawlerTest's job).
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

    public function test_restricted_content_fails_without_ever_calling_ahrefs_or_semrush(): void
    {
        $this->seedCasinoCategory();

        Http::fake([
            'https://casino-example.com/' => Http::response('<html><body>Best online casino bonuses!</body></html>', 200),
            'api.ahrefs.com/*' => Http::response(['error' => 'should not be called'], 500),
            'api.semrush.com/*' => Http::response('should not be called', 500),
        ]);

        $check = app(DomainCheckOrchestrator::class)->run('https://casino-example.com/');

        $this->assertSame('found', $check->contentAnalysis->status);
        $this->assertSame('fail', $check->qualificationResult->automated_status);
        $this->assertStringContainsString('restricted_content:casino', $check->qualificationResult->reason);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'ahrefs.com'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'semrush.com'));
        $this->assertNull($check->metrics);
    }

    public function test_high_dr_domain_passes_without_fetching_worldwide_traffic(): void
    {
        Http::fake([
            'https://good-example.com/' => Http::response('<html><body>A perfectly normal SaaS blog.</body></html>', 200),
            'api.openai.com/*' => $this->fakeClassification('Software'),
            'api.ahrefs.com/*' => Http::response(['domain_rating' => ['domain_rating' => 70]], 200),
            'api.semrush.com/*' => Http::response("Database;Organic Traffic\nus;5000", 200),
        ]);

        $check = app(DomainCheckOrchestrator::class)->run('good-example.com');

        $this->assertSame('pass', $check->qualificationResult->automated_status);
        $this->assertSame(70, $check->metrics->dr);
        $this->assertSame(5000, $check->metrics->us_traffic);
        $this->assertNull($check->metrics->worldwide_traffic);
        $this->assertSame('Software', $check->contentAnalysis->niche);

        // homepage + classification + DR + US traffic. No worldwide call: DR clears the
        // minimum, so worldwide traffic cannot change the verdict.
        Http::assertSentCount(4);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'semrush')
            && ! str_contains($request->url(), 'database=us'));
    }

    public function test_niche_is_recorded_for_a_clean_domain(): void
    {
        Http::fake([
            'https://niche-example.com/' => Http::response('<html><body>Reviews of espresso machines.</body></html>', 200),
            'api.openai.com/*' => $this->fakeClassification('Coffee Equipment', 0.91),
            'api.ahrefs.com/*' => Http::response(['domain_rating' => ['domain_rating' => 61]], 200),
            'api.semrush.com/*' => Http::response("Database;Organic Traffic\nus;4000", 200),
        ]);

        $check = app(DomainCheckOrchestrator::class)->run('niche-example.com');

        $this->assertSame('Coffee Equipment', $check->contentAnalysis->niche);
        $this->assertSame(0.91, $check->contentAnalysis->niche_confidence);
        $this->assertSame('rules+ai', $check->contentAnalysis->analysis_source);
        $this->assertNull($check->contentAnalysis->classifier_error);
    }

    public function test_a_check_still_completes_when_openai_has_no_quota(): void
    {
        // The project's OpenAI key currently has no billing, so this is the live path:
        // no niche, but the check must still produce a real verdict.
        Http::fake([
            'https://noquota-example.com/' => Http::response('<html><body>A gardening blog.</body></html>', 200),
            'api.openai.com/*' => Http::response(['error' => ['code' => 'insufficient_quota']], 429),
            'api.ahrefs.com/*' => Http::response(['domain_rating' => ['domain_rating' => 64]], 200),
            'api.semrush.com/*' => Http::response("Database;Organic Traffic\nus;9000", 200),
        ]);

        $check = app(DomainCheckOrchestrator::class)->run('noquota-example.com');

        $this->assertSame('pass', $check->qualificationResult->automated_status);
        $this->assertNull($check->contentAnalysis->niche);
        $this->assertSame('rules', $check->contentAnalysis->analysis_source);
        $this->assertSame('openai_insufficient_quota', $check->contentAnalysis->classifier_error);
    }

    private function fakeClassification(string $niche, float $confidence = 0.95): mixed
    {
        return Http::response([
            'choices' => [['message' => ['content' => json_encode([
                'niche' => $niche,
                'niche_confidence' => $confidence,
                'niche_reason' => 'Derived from page content.',
                'restricted_status' => 'not_found',
                'restricted_category' => null,
                'restricted_confidence' => 0.96,
                'restricted_reason' => 'No restricted categories present.',
            ])]]],
        ], 200);
    }

    public function test_low_dr_domain_triggers_the_worldwide_traffic_fetch_for_the_exception(): void
    {
        Http::fake([
            'https://lowdr-example.com/' => Http::response('<html><body>A small blog.</body></html>', 200),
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
}
