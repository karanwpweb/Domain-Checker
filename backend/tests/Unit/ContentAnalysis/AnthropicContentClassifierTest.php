<?php

namespace Tests\Unit\ContentAnalysis;

use App\Services\ContentAnalysis\AnthropicContentClassifier;
use App\Services\ContentAnalysis\CategoryRules;
use App\Services\Crawler\CrawlEvidenceItem;
use App\Services\Crawler\CrawlResult;
use App\Services\Crawler\CrawlStatus;
use App\Services\Qualification\ContentStatus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AnthropicContentClassifierTest extends TestCase
{
    private function crawl(): CrawlResult
    {
        return new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem('https://example.com/', 'homepage', 'A cooking blog with recipes.'),
        ]);
    }

    public function test_parses_niche_and_restricted_status_from_messages_response(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'content' => [[
                    'type' => 'text',
                    'text' => json_encode([
                        'niche' => 'Home Cooking',
                        'niche_confidence' => 0.93,
                        'niche_reason' => 'Recipe blog',
                        'restricted_status' => 'not_found',
                        'restricted_category' => null,
                        'restricted_confidence' => 0.9,
                        'restricted_reason' => 'No adult or gambling promotion',
                    ]),
                ]],
            ], 200),
        ]);

        $result = (new AnthropicContentClassifier(apiKey: 'test-key'))
            ->classify('example.com', $this->crawl(), [
                new CategoryRules(slug: 'casino', label: 'Casino'),
            ]);

        $this->assertTrue($result->success);
        $this->assertSame('Home Cooking', $result->niche);
        $this->assertSame(0.93, $result->nicheConfidence);
        $this->assertSame(ContentStatus::NotFound, $result->restrictedStatus);
    }

    public function test_missing_key_does_not_call_anthropic(): void
    {
        Http::fake();

        $result = (new AnthropicContentClassifier(apiKey: ''))
            ->classify('example.com', $this->crawl(), []);

        $this->assertFalse($result->success);
        $this->assertSame('anthropic_api_key_not_configured', $result->errorReason);
        Http::assertNothingSent();
    }

    public function test_unauthorized_is_reported(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response(['error' => ['message' => 'bad key']], 401),
        ]);

        $result = (new AnthropicContentClassifier(apiKey: 'test-key'))
            ->classify('example.com', $this->crawl(), []);

        $this->assertFalse($result->success);
        $this->assertSame('anthropic_unauthorized', $result->errorReason);
    }
}
