<?php

namespace Tests\Unit\ContentAnalysis;

use App\Services\ContentAnalysis\AnthropicContentClassifier;
use App\Services\ContentAnalysis\CategoryRules;
use App\Services\Crawler\CrawlEvidenceItem;
use App\Services\Crawler\CrawlResult;
use App\Services\Crawler\CrawlStatus;
use App\Services\Qualification\ContentStatus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * Billing and rate limiting must stay distinguishable: one needs credit added to the
     * account, the other resolves on its own. Anthropic reports a credit problem on a 400
     * *and* sometimes alongside a 429, so the message is read before the status code.
     *
     * @return array<string, array{int, string, string}>
     */
    public static function limitFailures(): array
    {
        return [
            'credit balance too low, 400' => [
                400,
                'Your credit balance is too low to access the Anthropic API.',
                'anthropic_insufficient_credits',
            ],
            'credit problem surfaced as 429' => [
                429,
                'Your credit balance is too low to access the Anthropic API.',
                'anthropic_insufficient_credits',
            ],
            'billing wording' => [
                400,
                'Billing is not configured for this organization.',
                'anthropic_insufficient_credits',
            ],
            'monthly quota wording' => [
                429,
                'You have exceeded your monthly quota.',
                'anthropic_insufficient_credits',
            ],
            'genuine rate limit' => [
                429,
                'Number of requests has exceeded your rate limit.',
                'anthropic_rate_limited',
            ],
            'overloaded' => [
                529,
                'Overloaded',
                'anthropic_overloaded',
            ],
            'other server failure' => [
                500,
                'Internal server error',
                'anthropic_unavailable',
            ],
        ];
    }

    #[DataProvider('limitFailures')]
    public function test_limit_and_billing_failures_are_reported_distinctly(
        int $status,
        string $message,
        string $expected,
    ): void {
        Http::fake([
            'api.anthropic.com/*' => Http::response(
                ['error' => ['type' => 'invalid_request_error', 'message' => $message]],
                $status,
            ),
        ]);

        $result = (new AnthropicContentClassifier(apiKey: 'test-key'))
            ->classify('example.com', $this->crawl(), []);

        $this->assertFalse($result->success);
        $this->assertSame($expected, $result->errorReason);
    }
}
