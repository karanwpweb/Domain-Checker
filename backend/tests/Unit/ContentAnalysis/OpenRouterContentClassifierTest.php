<?php

namespace Tests\Unit\ContentAnalysis;

use App\Services\ContentAnalysis\CategoryRules;
use App\Services\ContentAnalysis\OpenRouterContentClassifier;
use App\Services\Crawler\CrawlEvidenceItem;
use App\Services\Crawler\CrawlResult;
use App\Services\Crawler\CrawlStatus;
use App\Services\Qualification\ContentStatus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenRouterContentClassifierTest extends TestCase
{
    private function crawl(): CrawlResult
    {
        return new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem('https://example.com/', 'homepage', 'A cooking blog with recipes.'),
        ]);
    }

    public function test_parses_niche_and_restricted_status_from_a_json_completion(): void
    {
        Http::fake([
            'openrouter.ai/*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'niche' => 'Home Cooking',
                            'niche_confidence' => 0.93,
                            'niche_reason' => 'Recipe blog',
                            'restricted_status' => 'not_found',
                            'restricted_category' => null,
                            'restricted_confidence' => 0.9,
                            'restricted_reason' => 'No adult or gambling promotion',
                        ]),
                    ],
                ]],
            ], 200),
        ]);

        $result = (new OpenRouterContentClassifier(apiKey: 'test-key'))
            ->classify('example.com', $this->crawl(), [
                new CategoryRules(slug: 'casino', label: 'Casino'),
            ]);

        $this->assertTrue($result->success);
        $this->assertSame('Home Cooking', $result->niche);
        $this->assertSame(0.93, $result->nicheConfidence);
        $this->assertSame(ContentStatus::NotFound, $result->restrictedStatus);
    }

    public function test_strips_markdown_fences_and_ignores_unknown_restricted_slugs(): void
    {
        Http::fake([
            'openrouter.ai/*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => "```json\n".json_encode([
                            'niche' => 'Sports',
                            'niche_confidence' => 0.8,
                            'restricted_status' => 'found',
                            'restricted_category' => 'not-a-real-slug',
                            'restricted_confidence' => 0.95,
                        ])."\n```",
                    ],
                ]],
            ], 200),
        ]);

        $result = (new OpenRouterContentClassifier(apiKey: 'test-key'))
            ->classify('example.com', $this->crawl(), [
                new CategoryRules(slug: 'casino', label: 'Casino'),
            ]);

        $this->assertTrue($result->success);
        $this->assertSame('Sports', $result->niche);
        $this->assertNull($result->restrictedCategory);
    }

    public function test_missing_key_does_not_call_openrouter(): void
    {
        Http::fake();

        $result = (new OpenRouterContentClassifier(apiKey: ''))
            ->classify('example.com', $this->crawl(), []);

        $this->assertFalse($result->success);
        $this->assertSame('openrouter_api_key_not_configured', $result->errorReason);
        Http::assertNothingSent();
    }

    public function test_402_is_reported_as_insufficient_credits(): void
    {
        Http::fake([
            'openrouter.ai/*' => Http::response(['error' => ['message' => 'Payment required']], 402),
        ]);

        $result = (new OpenRouterContentClassifier(apiKey: 'test-key'))
            ->classify('example.com', $this->crawl(), []);

        $this->assertFalse($result->success);
        $this->assertSame('openrouter_insufficient_credits', $result->errorReason);
    }
}
