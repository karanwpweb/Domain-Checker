<?php

namespace Tests\Unit\ContentAnalysis;

use App\Services\ContentAnalysis\CategoryRules;
use App\Services\ContentAnalysis\RestrictedContentAnalyzer;
use App\Services\Crawler\CrawlEvidenceItem;
use App\Services\Crawler\CrawlResult;
use App\Services\Crawler\CrawlStatus;
use App\Services\Qualification\ContentStatus;
use PHPUnit\Framework\TestCase;

class RestrictedContentAnalyzerTest extends TestCase
{
    private RestrictedContentAnalyzer $analyzer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->analyzer = new RestrictedContentAnalyzer;
    }

    private function casinoCategory(array $exclusions = []): CategoryRules
    {
        return new CategoryRules(
            slug: 'casino',
            label: 'Casino',
            keywords: ['casino', 'slots'],
            exclusions: $exclusions,
        );
    }

    /**
     * A keyword in homepage text is a weak signal, not a verdict: the same match fires
     * on a casino homepage and on a tech article titled "cryptocurrency explained". The
     * analyzer reports it for the LLM to adjudicate rather than hard-failing.
     */
    public function test_keyword_in_homepage_text_is_reported_as_a_weak_signal(): void
    {
        $crawl = new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem('https://example.com/', 'homepage', 'Welcome to our online casino, play slots now!'),
        ]);

        $result = $this->analyzer->analyze($crawl, [$this->casinoCategory()]);

        $this->assertSame(ContentStatus::NotFound, $result->status);
        $this->assertSame('weak_signals_pending_ai_review', $result->reason);
        $this->assertNotEmpty($result->suspectedMatches);
        $this->assertSame('casino', $result->suspectedMatches[0]['category']);
    }

    public function test_restricted_keyword_on_a_publishing_policy_page_is_a_hard_fail(): void
    {
        // The site declaring what it accepts is the strongest signal short of a section.
        $crawl = new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem(
                'https://example.com/write-for-us',
                'write_for_us',
                'We accept guest posts on tech, and casino and betting topics are welcome.',
            ),
        ]);

        $result = $this->analyzer->analyze($crawl, [$this->casinoCategory()]);

        $this->assertSame(ContentStatus::Found, $result->status);
        $this->assertSame('casino', $result->category);
    }

    /**
     * Volume is reported with a count for the model to weigh, not treated as a verdict.
     * Hard-failing on volume alone wrongly rejected healthline.com (3x "lottery" on a
     * vaccine-incentive study), seroundtable.com (Google Ads policy news) and a16z.com
     * (VC crypto research) — the LLM is the only layer that can read intent.
     */
    public function test_repeated_article_matches_are_reported_with_a_count_not_hard_failed(): void
    {
        $crawl = new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem('https://example.com/best-casino-sites/', 'sitemap', 'https://example.com/best-casino-sites/'),
            new CrawlEvidenceItem('https://example.com/casino-bonus-codes/', 'sitemap', 'https://example.com/casino-bonus-codes/'),
            new CrawlEvidenceItem('https://example.com/new-casino-review/', 'sitemap', 'https://example.com/new-casino-review/'),
        ]);

        $result = $this->analyzer->analyze($crawl, [$this->casinoCategory()]);

        $this->assertSame(ContentStatus::NotFound, $result->status);
        $this->assertSame('weak_signals_pending_ai_review', $result->reason);
        $this->assertSame(3, $result->suspectedMatches[0]['match_count']);
        $this->assertSame('casino', $result->suspectedMatches[0]['category']);
    }

    public function test_a_dedicated_section_still_hard_fails_without_the_llm(): void
    {
        // Unambiguous declarations keep bypassing the model — that is the cheap path.
        $crawl = new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem('https://example.com/gaming/blackjack/', 'sitemap', 'https://example.com/gaming/blackjack/'),
        ]);

        $category = new CategoryRules(slug: 'casino', label: 'Casino', keywords: ['blackjack']);
        $result = $this->analyzer->analyze($crawl, [$category]);

        $this->assertSame(ContentStatus::Found, $result->status);
        $this->assertStringContainsString('dedicated', $result->reason);
    }

    /**
     * The false positives that hard-failed smashingmagazine.com and css-tricks.com:
     * "older adults", Vue "slots", and a technical cryptocurrency article. Whole-word
     * matching kills two outright; the third stays weak for the LLM to judge.
     */
    public function test_technical_and_editorial_lookalikes_do_not_hard_fail(): void
    {
        $categories = [
            new CategoryRules(slug: 'adult', label: 'Adult', keywords: ['adult']),
            new CategoryRules(slug: 'crypto', label: 'Crypto', keywords: ['crypto']),
        ];

        $crawl = new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem('https://example.com/guide-designing-older-adults/', 'sitemap', 'https://example.com/guide-designing-older-adults/'),
            new CrawlEvidenceItem('https://example.com/cryptocurrency-blockchain-node-js/', 'sitemap', 'https://example.com/cryptocurrency-blockchain-node-js/'),
            new CrawlEvidenceItem('https://example.com/using-slots-vue-js/', 'sitemap', 'https://example.com/using-slots-vue-js/'),
        ]);

        $result = $this->analyzer->analyze($crawl, $categories);

        $this->assertSame(ContentStatus::NotFound, $result->status);
        $this->assertSame(
            'no_restricted_keywords_matched',
            $result->reason,
            '"adults" and "cryptocurrency" must not match "adult" and "crypto" at all',
        );
    }

    public function test_url_pattern_match_on_sitemap_entry_returns_found(): void
    {
        $category = new CategoryRules(slug: 'casino', label: 'Casino', urlPatterns: ['/casino/']);
        $crawl = new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem('https://example.com/category/casino/', 'sitemap', 'https://example.com/category/casino/'),
        ]);

        $result = $this->analyzer->analyze($crawl, [$category]);

        $this->assertSame(ContentStatus::Found, $result->status);
    }

    public function test_no_keyword_hits_on_completed_crawl_returns_not_found(): void
    {
        $crawl = new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem('https://example.com/', 'homepage', 'A perfectly ordinary technology blog.'),
        ]);

        $result = $this->analyzer->analyze($crawl, [$this->casinoCategory()]);

        $this->assertSame(ContentStatus::NotFound, $result->status);
    }

    public function test_context_layer_exclusion_suppresses_a_false_positive(): void
    {
        // spec §18 example: a news article *reporting on* gambling regulation, not
        // promoting a casino.
        $crawl = new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem('https://example.com/news/1', 'homepage', 'New casino regulation news: government tightens gambling oversight laws.'),
        ]);

        $result = $this->analyzer->analyze($crawl, [$this->casinoCategory(exclusions: ['regulation', 'oversight'])]);

        $this->assertSame(ContentStatus::NotFound, $result->status);
    }

    /**
     * Regression: businessabc.net's 1 MB posts.xml timed out, so 57 casino articles were
     * never seen and the domain PASSed on "no_restricted_keywords_matched". Finding
     * nothing is only meaningful if the site was actually read.
     */
    public function test_mostly_unreadable_sitemap_is_unclear_not_clean(): void
    {
        // businessabc.net's shape: 10 of 12 children unreadable, so the 57 casino
        // articles were never seen and "no keywords matched" meant nothing.
        $crawl = new CrawlResult(
            CrawlStatus::Completed,
            3,
            [new CrawlEvidenceItem('https://example.com/', 'homepage', 'A business directory.')],
            sitemapChildrenFailed: 10,
            sitemapChildrenAttempted: 12,
        );

        $result = $this->analyzer->analyze($crawl, [$this->casinoCategory()]);

        $this->assertSame(ContentStatus::Unclear, $result->status);
        $this->assertStringContainsString('sitemap_partially_read', $result->reason);
    }

    public function test_a_couple_of_failed_children_out_of_many_is_still_a_clean_pass(): void
    {
        // kinsta.com's shape: 2 children lost but 2,909 URLs read. Flagging this would
        // flood the review queue without improving the answer.
        $crawl = new CrawlResult(
            CrawlStatus::Completed,
            3,
            [new CrawlEvidenceItem('https://example.com/', 'homepage', 'A hosting blog.')],
            sitemapChildrenFailed: 2,
            sitemapChildrenAttempted: 20,
        );

        $result = $this->analyzer->analyze($crawl, [$this->casinoCategory()]);

        $this->assertSame(ContentStatus::NotFound, $result->status);
        $this->assertSame('no_restricted_keywords_matched', $result->reason);
    }

    public function test_every_child_failing_is_unclear_even_if_only_one(): void
    {
        $crawl = new CrawlResult(
            CrawlStatus::Completed,
            3,
            [new CrawlEvidenceItem('https://example.com/', 'homepage', 'A blog.')],
            sitemapChildrenFailed: 1,
            sitemapChildrenAttempted: 1,
        );

        $this->assertSame(
            ContentStatus::Unclear,
            $this->analyzer->analyze($crawl, [$this->casinoCategory()])->status,
        );
    }

    public function test_no_matches_with_a_fully_read_sitemap_is_a_clean_pass(): void
    {
        $crawl = new CrawlResult(
            CrawlStatus::Completed,
            3,
            [new CrawlEvidenceItem('https://example.com/', 'homepage', 'A business directory.')],
            sitemapChildrenFailed: 0,
            sitemapChildrenAttempted: 8,
        );

        $result = $this->analyzer->analyze($crawl, [$this->casinoCategory()]);

        $this->assertSame(ContentStatus::NotFound, $result->status);
        $this->assertSame('no_restricted_keywords_matched', $result->reason);
    }

    public function test_blocked_crawl_returns_unclear_not_a_silent_pass(): void
    {
        $crawl = new CrawlResult(CrawlStatus::Blocked, 1, []);

        $result = $this->analyzer->analyze($crawl, [$this->casinoCategory()]);

        $this->assertSame(ContentStatus::Unclear, $result->status);
        $this->assertSame('crawl_blocked', $result->reason);
    }

    public function test_first_matching_category_is_reported_first_among_weak_signals(): void
    {
        $crypto = new CategoryRules(slug: 'crypto', label: 'Crypto', keywords: ['bitcoin']);
        $casino = $this->casinoCategory();

        $crawl = new CrawlResult(CrawlStatus::Completed, 1, [
            new CrawlEvidenceItem('https://example.com/', 'homepage', 'We cover bitcoin and casino news.'),
        ]);

        $result = $this->analyzer->analyze($crawl, [$crypto, $casino]);

        // A news site "covering" these is the §18 false positive, so neither category
        // hard-fails; category order still governs which signal is reported first.
        $this->assertSame(ContentStatus::NotFound, $result->status);
        $this->assertSame('crypto', $result->suspectedMatches[0]['category']);
    }

    /**
     * Article bodies returned by the site's own search are counted in their own right.
     * These URLs are all innocuous — the evidence is entirely in the words, which is the
     * case sitemap scanning alone can never see.
     */
    public function test_several_article_bodies_covering_a_category_become_a_counted_signal(): void
    {
        $crawl = new CrawlResult(CrawlStatus::Completed, 4, [
            new CrawlEvidenceItem('https://example.com/', 'homepage', 'Tech news daily'),
            new CrawlEvidenceItem('https://example.com/p/1', 'article', 'The casino floor was busy'),
            new CrawlEvidenceItem('https://example.com/p/2', 'article', 'A new casino opens downtown'),
            new CrawlEvidenceItem('https://example.com/p/3', 'article', 'Best casino apps reviewed'),
        ]);

        $result = $this->analyzer->analyze($crawl, [$this->casinoCategory()]);

        // Advisory, not decisive: a newspaper's casino reporting looks identical at this
        // layer, and only the classifier can tell covering an industry from serving it.
        $this->assertSame(ContentStatus::NotFound, $result->status);

        $signal = $result->suspectedMatches[0];
        $this->assertSame('article', $signal['page_type']);
        $this->assertSame('casino', $signal['category']);
        $this->assertSame(3, $signal['match_count']);
    }

    public function test_one_article_body_mention_is_not_counted_as_volume(): void
    {
        $crawl = new CrawlResult(CrawlStatus::Completed, 2, [
            new CrawlEvidenceItem('https://example.com/', 'homepage', 'Tech news daily'),
            new CrawlEvidenceItem('https://example.com/p/1', 'article', 'Our writer visited a casino once'),
        ]);

        $result = $this->analyzer->analyze($crawl, [$this->casinoCategory()]);

        $this->assertSame(ContentStatus::NotFound, $result->status);
        $this->assertArrayNotHasKey('match_count', $result->suspectedMatches[0]);
    }
}
