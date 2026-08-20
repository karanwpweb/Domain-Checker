<?php

namespace Tests\Unit\ContentAnalysis;

use App\Services\ContentAnalysis\CategoryRules;
use App\Services\ContentAnalysis\OpenAiContentClassifier;
use App\Services\Crawler\CrawlEvidenceItem;
use App\Services\Crawler\CrawlResult;
use App\Services\Crawler\CrawlStatus;
use App\Services\Qualification\ContentStatus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenAiContentClassifierTest extends TestCase
{
    private function crawl(string $text = 'A technology news site covering startups.'): CrawlResult
    {
        return new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem('https://example.com/', 'homepage', $text),
        ]);
    }

    private function categories(): array
    {
        return [new CategoryRules(slug: 'casino', label: 'Casino', keywords: ['casino'])];
    }

    private function fakeCompletion(array $payload): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response([
                'choices' => [['message' => ['content' => json_encode($payload)]]],
            ], 200),
        ]);
    }

    public function test_parses_niche_and_restricted_verdict(): void
    {
        $this->fakeCompletion([
            'niche' => 'Technology',
            'niche_confidence' => 0.94,
            'niche_reason' => 'Startup and software coverage throughout.',
            'restricted_status' => 'not_found',
            'restricted_category' => null,
            'restricted_confidence' => 0.97,
            'restricted_reason' => 'No gambling or adult content present.',
        ]);

        $result = (new OpenAiContentClassifier('fake-key'))
            ->classify('example.com', $this->crawl(), $this->categories());

        $this->assertTrue($result->success);
        $this->assertSame('Technology', $result->niche);
        $this->assertSame(0.94, $result->nicheConfidence);
        $this->assertSame(ContentStatus::NotFound, $result->restrictedStatus);
    }

    public function test_parses_a_found_restricted_verdict_with_category(): void
    {
        $this->fakeCompletion([
            'niche' => 'Online Gambling',
            'niche_confidence' => 0.98,
            'niche_reason' => 'Casino reviews are the primary content.',
            'restricted_status' => 'found',
            'restricted_category' => 'casino',
            'restricted_confidence' => 0.96,
            'restricted_reason' => 'Dedicated casino review sections.',
        ]);

        $result = (new OpenAiContentClassifier('fake-key'))
            ->classify('example.com', $this->crawl(), $this->categories());

        $this->assertSame(ContentStatus::Found, $result->restrictedStatus);
        $this->assertSame('casino', $result->restrictedCategory);
        $this->assertSame('Online Gambling', $result->niche);
    }

    public function test_empty_niche_string_becomes_null_rather_than_an_empty_label(): void
    {
        $this->fakeCompletion([
            'niche' => '',
            'niche_confidence' => 0.1,
            'niche_reason' => 'Not enough content to judge.',
            'restricted_status' => 'unclear',
            'restricted_category' => null,
            'restricted_confidence' => 0.2,
            'restricted_reason' => 'Very little text available.',
        ]);

        $result = (new OpenAiContentClassifier('fake-key'))
            ->classify('example.com', $this->crawl(), $this->categories());

        $this->assertNull($result->niche);
        $this->assertSame(ContentStatus::Unclear, $result->restrictedStatus);
    }

    public function test_insufficient_quota_is_reported_distinctly_from_other_rate_limits(): void
    {
        // This is the state the project's key is actually in — worth its own reason
        // string so "add billing" is distinguishable from "integration broken".
        Http::fake([
            'api.openai.com/*' => Http::response([
                'error' => ['code' => 'insufficient_quota', 'message' => 'You exceeded your current quota'],
            ], 429),
        ]);

        $result = (new OpenAiContentClassifier('fake-key'))
            ->classify('example.com', $this->crawl(), $this->categories());

        $this->assertFalse($result->success);
        $this->assertSame('openai_insufficient_quota', $result->errorReason);
    }

    public function test_rate_limit_without_quota_code_is_reported_as_rate_limited(): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response([
                'error' => ['code' => 'rate_limit_exceeded'],
            ], 429),
        ]);

        $result = (new OpenAiContentClassifier('fake-key'))
            ->classify('example.com', $this->crawl(), $this->categories());

        $this->assertSame('openai_rate_limited', $result->errorReason);
    }

    public function test_unauthorized_key_fails_cleanly(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['error' => 'bad key'], 401)]);

        $result = (new OpenAiContentClassifier('bad-key'))
            ->classify('example.com', $this->crawl(), $this->categories());

        $this->assertFalse($result->success);
        $this->assertSame('openai_unauthorized', $result->errorReason);
    }

    public function test_missing_key_makes_no_request(): void
    {
        config(['services.openai.key' => null]);
        Http::fake();

        $result = (new OpenAiContentClassifier)
            ->classify('example.com', $this->crawl(), $this->categories());

        $this->assertSame('openai_api_key_not_configured', $result->errorReason);
        Http::assertNothingSent();
    }

    public function test_non_json_content_fails_rather_than_throwing(): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response([
                'choices' => [['message' => ['content' => 'I think this is a tech site.']]],
            ], 200),
        ]);

        $result = (new OpenAiContentClassifier('fake-key'))
            ->classify('example.com', $this->crawl(), $this->categories());

        $this->assertFalse($result->success);
        $this->assertSame('openai_unparsable_content', $result->errorReason);
    }

    public function test_sends_the_configured_model_and_a_strict_schema(): void
    {
        $this->fakeCompletion([
            'niche' => 'Travel',
            'niche_confidence' => 0.9,
            'niche_reason' => 'Destination guides.',
            'restricted_status' => 'not_found',
            'restricted_category' => null,
            'restricted_confidence' => 0.9,
            'restricted_reason' => 'Clean.',
        ]);

        (new OpenAiContentClassifier('fake-key', model: 'gpt-4.1-mini'))
            ->classify('example.com', $this->crawl(), $this->categories());

        Http::assertSent(function ($request) {
            $body = $request->data();

            return $body['model'] === 'gpt-4.1-mini'
                && $body['temperature'] === 0
                && $body['response_format']['type'] === 'json_schema'
                && $body['response_format']['json_schema']['strict'] === true;
        });
    }

    public function test_no_evidence_skips_the_request_entirely(): void
    {
        Http::fake();

        $result = (new OpenAiContentClassifier('fake-key'))
            ->classify('example.com', new CrawlResult(CrawlStatus::Blocked, 0, []), $this->categories());

        $this->assertSame('no_evidence_to_classify', $result->errorReason);
        Http::assertNothingSent();
    }
}
