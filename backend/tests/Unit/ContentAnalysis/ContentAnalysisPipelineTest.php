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

    /**
     * A dedicated section is strong evidence, so it hard-fails without paying for an
     * LLM call. Contrast with the weak-signal test below.
     */
    public function test_dedicated_section_skips_the_classifier_and_uses_the_restricted_label_as_niche(): void
    {
        $classifier = new class implements ContentClassifier
        {
            public bool $called = false;

            public function classify(string $domain, CrawlResult $crawl, array $categories, array $suspectedMatches = []): ClassifierResult
            {
                $this->called = true;

                return ClassifierResult::failed('should_not_run');
            }
        };

        $crawl = new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem('https://casino.example/category/casino/', 'sitemap', 'https://casino.example/category/casino/'),
        ]);

        $pipeline = new ContentAnalysisPipeline(new RestrictedContentAnalyzer, $classifier);
        $result = $pipeline->analyze('casino.example', $crawl, [$this->casino()]);

        $this->assertFalse($classifier->called, 'strong evidence must not cost an LLM call');
        $this->assertSame(ContentStatus::Found, $result->status);
        $this->assertSame('Casino', $result->niche);
        $this->assertSame('rules', $result->analysisSource);
        $this->assertNull($result->classifierError);
    }

    /**
     * A bare mention in homepage text is weak — it is how "using-slots-vue-js" and
     * "designing-for-older-adults" used to hard-fail legitimate sites. The model
     * adjudicates instead, and its verdict stands.
     */
    public function test_weak_signal_is_adjudicated_by_the_classifier_rather_than_hard_failing(): void
    {
        $seen = [];
        $classifier = new class($seen) implements ContentClassifier
        {
            public function __construct(private array &$seen) {}

            public function classify(string $domain, CrawlResult $crawl, array $categories, array $suspectedMatches = []): ClassifierResult
            {
                $this->seen = $suspectedMatches;

                return ClassifierResult::ok(
                    niche: 'Online Casino',
                    nicheConfidence: 0.95,
                    nicheReason: 'Casino promotion throughout.',
                    restrictedStatus: ContentStatus::Found,
                    restrictedCategory: 'casino',
                    restrictedConfidence: 0.97,
                    restrictedReason: 'Site promotes casino bonuses.',
                );
            }
        };

        $pipeline = new ContentAnalysisPipeline(new RestrictedContentAnalyzer, $classifier);
        $result = $pipeline->analyze('casino.example', $this->crawl('Best online casino bonuses'), [$this->casino()]);

        $this->assertSame(ContentStatus::Found, $result->status);
        $this->assertSame('casino', $result->category);
        $this->assertSame('rules+ai', $result->analysisSource);
        $this->assertNotEmpty($seen, 'the weak signal must be handed to the classifier');
    }

    /**
     * The unsafe case: weak signals flagged, but no adjudicator available. Falling back
     * to the keyword verdict would quietly PASS a possible casino site, so this must
     * become UNCLEAR and reach a human.
     */
    public function test_weak_signal_with_classifier_down_becomes_unclear_not_a_silent_pass(): void
    {
        $classifier = new class implements ContentClassifier
        {
            public function classify(string $domain, CrawlResult $crawl, array $categories, array $suspectedMatches = []): ClassifierResult
            {
                return ClassifierResult::failed('anthropic_unavailable');
            }
        };

        $pipeline = new ContentAnalysisPipeline(new RestrictedContentAnalyzer, $classifier);
        $result = $pipeline->analyze('casino.example', $this->crawl('Best online casino bonuses'), [$this->casino()]);

        $this->assertSame(ContentStatus::Unclear, $result->status);
        $this->assertStringContainsString('weak_signals_unadjudicated', $result->reason);
        $this->assertSame('anthropic_unavailable', $result->classifierError);
    }

    public function test_clean_crawl_uses_ai_niche_and_does_not_fail_when_ai_is_not_found(): void
    {
        $classifier = new class implements ContentClassifier
        {
            public function classify(string $domain, CrawlResult $crawl, array $categories, array $suspectedMatches = []): ClassifierResult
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
            public function classify(string $domain, CrawlResult $crawl, array $categories, array $suspectedMatches = []): ClassifierResult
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
            public function classify(string $domain, CrawlResult $crawl, array $categories, array $suspectedMatches = []): ClassifierResult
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
