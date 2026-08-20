<?php

namespace Tests\Unit\ContentAnalysis;

use App\Services\ContentAnalysis\CategoryRules;
use App\Services\ContentAnalysis\ClassifierResult;
use App\Services\ContentAnalysis\ContentAnalysisPipeline;
use App\Services\ContentAnalysis\ContentClassifier;
use App\Services\ContentAnalysis\RestrictedContentAnalyzer;
use App\Services\Crawler\CrawlEvidenceItem;
use App\Services\Crawler\CrawlResult;
use App\Services\Crawler\CrawlStatus;
use App\Services\Qualification\ContentStatus;
use PHPUnit\Framework\TestCase;

class ContentAnalysisPipelineTest extends TestCase
{
    private function pipeline(ClassifierResult $classifierResult, ?int &$callCount = null): ContentAnalysisPipeline
    {
        $counter = &$callCount;

        $classifier = new class($classifierResult, $counter) implements ContentClassifier
        {
            public function __construct(private ClassifierResult $result, private ?int &$counter) {}

            public function classify(string $domain, CrawlResult $crawl, array $categories): ClassifierResult
            {
                $this->counter = ($this->counter ?? 0) + 1;

                return $this->result;
            }
        };

        return new ContentAnalysisPipeline(new RestrictedContentAnalyzer, $classifier);
    }

    private function casino(): CategoryRules
    {
        return new CategoryRules(slug: 'casino', label: 'Casino', keywords: ['casino']);
    }

    private function crawl(string $text): CrawlResult
    {
        return new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem('https://example.com/', 'homepage', $text),
        ]);
    }

    public function test_keyword_hit_short_circuits_without_paying_for_an_ai_call(): void
    {
        $calls = 0;
        $pipeline = $this->pipeline(ClassifierResult::failed('should_not_be_called'), $calls);

        $result = $pipeline->analyze('example.com', $this->crawl('Play at our casino today'), [$this->casino()]);

        $this->assertSame(ContentStatus::Found, $result->status);
        $this->assertSame('rules', $result->analysisSource);
        $this->assertSame(0, $calls, 'AI must not be called once the rules layer already rejects the domain');
    }

    public function test_clean_site_gets_a_niche_from_the_ai_layer(): void
    {
        $pipeline = $this->pipeline(ClassifierResult::ok(
            niche: 'Technology',
            nicheConfidence: 0.93,
            nicheReason: 'Startup coverage.',
            restrictedStatus: ContentStatus::NotFound,
            restrictedCategory: null,
            restrictedConfidence: 0.95,
            restrictedReason: 'Clean.',
        ));

        $result = $pipeline->analyze('example.com', $this->crawl('Software and startup news'), [$this->casino()]);

        $this->assertSame(ContentStatus::NotFound, $result->status);
        $this->assertSame('Technology', $result->niche);
        $this->assertSame(0.93, $result->nicheConfidence);
        $this->assertSame('rules+ai', $result->analysisSource);
    }

    public function test_ai_catches_restricted_content_the_keywords_missed(): void
    {
        // The whole point of stage 3: a gambling site that never literally says "casino".
        $pipeline = $this->pipeline(ClassifierResult::ok(
            niche: 'Online Betting',
            nicheConfidence: 0.9,
            nicheReason: 'Sportsbook comparisons.',
            restrictedStatus: ContentStatus::Found,
            restrictedCategory: 'betting',
            restrictedConfidence: 0.95,
            restrictedReason: 'Sportsbook affiliate offers throughout.',
        ));

        $result = $pipeline->analyze('example.com', $this->crawl('Compare the best odds and free bets'), [$this->casino()]);

        $this->assertSame(ContentStatus::Found, $result->status);
        $this->assertSame('betting', $result->category);
    }

    public function test_low_confidence_ai_detection_is_downgraded_to_unclear_not_a_hard_fail(): void
    {
        $pipeline = $this->pipeline(ClassifierResult::ok(
            niche: 'News',
            nicheConfidence: 0.8,
            nicheReason: 'General news.',
            restrictedStatus: ContentStatus::Found,
            restrictedCategory: 'crypto',
            restrictedConfidence: 0.4,
            restrictedReason: 'Some crypto articles, intent unclear.',
        ));

        $result = $pipeline->analyze('example.com', $this->crawl('Daily news roundup'), [$this->casino()]);

        $this->assertSame(
            ContentStatus::Unclear,
            $result->status,
            'A hesitant AI must send the domain to a human, not permanently reject it',
        );
    }

    public function test_classifier_outage_keeps_the_keyword_verdict_and_records_why(): void
    {
        $pipeline = $this->pipeline(ClassifierResult::failed('openai_insufficient_quota'));

        $result = $pipeline->analyze('example.com', $this->crawl('Software and startup news'), [$this->casino()]);

        $this->assertSame(ContentStatus::NotFound, $result->status, 'an AI outage must not fail the check');
        $this->assertNull($result->niche);
        $this->assertSame('rules', $result->analysisSource);
        $this->assertSame('openai_insufficient_quota', $result->classifierError);
    }

    public function test_failed_crawl_stays_unclear_without_an_ai_call(): void
    {
        $calls = 0;
        $pipeline = $this->pipeline(ClassifierResult::failed('should_not_be_called'), $calls);

        $result = $pipeline->analyze('example.com', new CrawlResult(CrawlStatus::Blocked, 1, []), [$this->casino()]);

        $this->assertSame(ContentStatus::Unclear, $result->status);
        $this->assertSame(0, $calls);
    }
}
