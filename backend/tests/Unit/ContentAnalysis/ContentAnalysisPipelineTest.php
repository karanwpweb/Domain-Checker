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
use Tests\TestCase;

class ContentAnalysisPipelineTest extends TestCase
{
    private function casino(): CategoryRules
    {
        return new CategoryRules(slug: 'casino', label: 'Casino', keywords: ['casino']);
    }

    private function crawl(string $excerpt): CrawlResult
    {
        return new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem('https://example.com/', 'homepage', $excerpt),
        ]);
    }

    public function test_keyword_hit_skips_the_classifier_and_uses_the_restricted_label_as_niche(): void
    {
        $classifier = new class implements ContentClassifier
        {
            public bool $called = false;

            public function classify(string $domain, CrawlResult $crawl, array $categories): ClassifierResult
            {
                $this->called = true;

                return ClassifierResult::failed('should_not_run');
            }
        };

        $pipeline = new ContentAnalysisPipeline(new RestrictedContentAnalyzer, $classifier);
        $result = $pipeline->analyze('casino.example', $this->crawl('Best online casino'), [$this->casino()]);

        $this->assertFalse($classifier->called);
        $this->assertSame(ContentStatus::Found, $result->status);
        $this->assertSame('Casino', $result->niche);
        $this->assertSame('rules', $result->analysisSource);
        $this->assertNull($result->classifierError);
    }

    public function test_clean_crawl_uses_openrouter_niche_and_does_not_fail_when_ai_is_not_found(): void
    {
        $classifier = new class implements ContentClassifier
        {
            public function classify(string $domain, CrawlResult $crawl, array $categories): ClassifierResult
            {
                return ClassifierResult::ok(
                    niche: 'Technology',
                    nicheConfidence: 0.91,
                    nicheReason: 'SaaS blog',
                    restrictedStatus: ContentStatus::NotFound,
                    restrictedCategory: null,
                    restrictedConfidence: 0.88,
                    restrictedReason: null,
                );
            }
        };

        $pipeline = new ContentAnalysisPipeline(new RestrictedContentAnalyzer, $classifier);
        $result = $pipeline->analyze('blog.example', $this->crawl('A perfectly ordinary technology blog.'), [$this->casino()]);

        $this->assertSame(ContentStatus::NotFound, $result->status);
        $this->assertSame('Technology', $result->niche);
        $this->assertSame(0.91, $result->nicheConfidence);
        $this->assertSame('rules+ai', $result->analysisSource);
    }

    public function test_ai_found_below_confidence_becomes_unclear_not_fail(): void
    {
        $classifier = new class implements ContentClassifier
        {
            public function classify(string $domain, CrawlResult $crawl, array $categories): ClassifierResult
            {
                return ClassifierResult::ok(
                    niche: 'News',
                    nicheConfidence: 0.8,
                    nicheReason: null,
                    restrictedStatus: ContentStatus::Found,
                    restrictedCategory: 'casino',
                    restrictedConfidence: 0.4,
                    restrictedReason: null,
                );
            }
        };

        $pipeline = new ContentAnalysisPipeline(new RestrictedContentAnalyzer, $classifier);
        $result = $pipeline->analyze('news.example', $this->crawl('A news site.'), [$this->casino()]);

        $this->assertSame(ContentStatus::Unclear, $result->status);
        $this->assertSame('ai_restricted_content_below_confidence_threshold', $result->reason);
        $this->assertSame('News', $result->niche);
    }

    public function test_classifier_failure_keeps_the_keyword_verdict(): void
    {
        $classifier = new class implements ContentClassifier
        {
            public function classify(string $domain, CrawlResult $crawl, array $categories): ClassifierResult
            {
                return ClassifierResult::failed('openrouter_unavailable');
            }
        };

        $pipeline = new ContentAnalysisPipeline(new RestrictedContentAnalyzer, $classifier);
        $result = $pipeline->analyze('blog.example', $this->crawl('A perfectly ordinary technology blog.'), [$this->casino()]);

        $this->assertSame(ContentStatus::NotFound, $result->status);
        $this->assertNull($result->niche);
        $this->assertSame('openrouter_unavailable', $result->classifierError);
        $this->assertSame('rules', $result->analysisSource);
    }
}
