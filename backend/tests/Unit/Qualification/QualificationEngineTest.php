<?php

namespace Tests\Unit\Qualification;

use App\Services\Qualification\ContentStatus;
use App\Services\Qualification\QualificationEngine;
use App\Services\Qualification\QualificationInput;
use App\Services\Qualification\QualificationThresholds;
use App\Services\Qualification\Verdict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Fixtures below are the edge-case table from PLAN.md §2, sourced from
 * task(20260819-055811).md §10. Every row here is a business-rule guarantee, not
 * an implementation detail — if one of these fails, the rule changed, not the test.
 */
class QualificationEngineTest extends TestCase
{
    private QualificationEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = new QualificationEngine;
    }

    public static function edgeCases(): array
    {
        return [
            'high DR + casino -> FAIL, content overrides everything' => [
                new QualificationInput(ContentStatus::Found, 'casino', dr: 85, worldwideTraffic: 500_000, usTraffic: 150_000),
                new QualificationThresholds,
                Verdict::Fail,
                'restricted_content:casino',
            ],
            'high DR + low US traffic -> FAIL, exception needs DR to be low too' => [
                new QualificationInput(ContentStatus::NotFound, dr: 70, worldwideTraffic: 100_000, usTraffic: 500),
                new QualificationThresholds,
                Verdict::Fail,
                'dr_and_traffic_below_threshold',
            ],
            'low DR + strong traffic -> REVIEW via exception' => [
                new QualificationInput(ContentStatus::NotFound, dr: 43, worldwideTraffic: 80_000, usTraffic: 12_000),
                new QualificationThresholds,
                Verdict::Review,
                'low_dr_high_traffic_exception',
            ],
            'low DR + strong worldwide but weak US share -> FAIL, exception needs share too' => [
                new QualificationInput(ContentStatus::NotFound, dr: 43, worldwideTraffic: 80_000, usTraffic: 4_000),
                new QualificationThresholds,
                Verdict::Fail,
                'dr_and_traffic_below_threshold',
            ],
            'clears DR + US traffic minimums -> PASS' => [
                new QualificationInput(ContentStatus::NotFound, dr: 67, worldwideTraffic: 31_000, usTraffic: 8_400),
                new QualificationThresholds,
                Verdict::Pass,
                'dr_and_us_traffic_meet_minimum',
            ],
            'content unclear -> REVIEW even with metrics present' => [
                new QualificationInput(ContentStatus::Unclear, dr: 80, worldwideTraffic: 100_000, usTraffic: 20_000),
                new QualificationThresholds,
                Verdict::Review,
                'content_policy_unclear',
            ],
            'DR missing -> REVIEW, never a silent FAIL' => [
                new QualificationInput(ContentStatus::NotFound, dr: null, worldwideTraffic: 50_000, usTraffic: 10_000),
                new QualificationThresholds,
                Verdict::Review,
                'dr_unavailable',
            ],
            'US traffic missing but worldwide present -> REVIEW' => [
                new QualificationInput(ContentStatus::NotFound, dr: 60, worldwideTraffic: 50_000, usTraffic: null),
                new QualificationThresholds,
                Verdict::Review,
                'us_traffic_unavailable',
            ],
            'DR exactly at minimum, US traffic exactly at minimum -> PASS (inclusive >=)' => [
                new QualificationInput(ContentStatus::NotFound, dr: 55, worldwideTraffic: 10_000, usTraffic: 1_000),
                new QualificationThresholds,
                Verdict::Pass,
                'dr_and_us_traffic_meet_minimum',
            ],
            'high share alone never substitutes for the absolute US-traffic minimum on PASS' => [
                new QualificationInput(ContentStatus::NotFound, dr: 60, worldwideTraffic: 2_000, usTraffic: 800),
                new QualificationThresholds,
                Verdict::Fail,
                'dr_and_traffic_below_threshold',
            ],
            'exception disabled -> low DR + strong traffic falls straight to FAIL' => [
                new QualificationInput(ContentStatus::NotFound, dr: 43, worldwideTraffic: 80_000, usTraffic: 12_000),
                new QualificationThresholds(lowDrExceptionEnabled: false),
                Verdict::Fail,
                'dr_and_traffic_below_threshold',
            ],
            'exception result configurable to PASS' => [
                new QualificationInput(ContentStatus::NotFound, dr: 43, worldwideTraffic: 80_000, usTraffic: 12_000),
                new QualificationThresholds(exceptionResult: Verdict::Pass),
                Verdict::Pass,
                'low_dr_high_traffic_exception',
            ],
            'worldwide traffic zero -> exception cannot trigger, FAIL not REVIEW' => [
                new QualificationInput(ContentStatus::NotFound, dr: 40, worldwideTraffic: 0, usTraffic: 0),
                new QualificationThresholds,
                Verdict::Fail,
                'dr_and_traffic_below_threshold',
            ],
            // Cost optimization (§11): worldwide traffic is expensive to fetch accurately
            // (Semrush charges per-country), so the orchestrator only fetches it when DR
            // is below the minimum. These three cases guard that a deliberately-skipped
            // worldwide fetch is never confused with genuinely missing data.
            'DR clears minimum, worldwide never fetched, US traffic sufficient -> PASS' => [
                new QualificationInput(ContentStatus::NotFound, dr: 60, worldwideTraffic: null, usTraffic: 5_000),
                new QualificationThresholds,
                Verdict::Pass,
                'dr_and_us_traffic_meet_minimum',
            ],
            'DR clears minimum, worldwide never fetched, US traffic insufficient -> FAIL, not REVIEW' => [
                new QualificationInput(ContentStatus::NotFound, dr: 60, worldwideTraffic: null, usTraffic: 200),
                new QualificationThresholds,
                Verdict::Fail,
                'dr_and_traffic_below_threshold',
            ],
            'DR below minimum, worldwide genuinely missing -> REVIEW, exception cannot be evaluated' => [
                new QualificationInput(ContentStatus::NotFound, dr: 40, worldwideTraffic: null, usTraffic: 500),
                new QualificationThresholds,
                Verdict::Review,
                'worldwide_traffic_unavailable',
            ],

            // --- Approved-niche relaxed DR floor (fix #5) ---
            'approved niche at DR 45 with real traffic -> PASS on the relaxed floor' => [
                new QualificationInput(ContentStatus::NotFound, dr: 45, worldwideTraffic: null, usTraffic: 5_000,
                    nicheCategory: 'web_design_development'),
                new QualificationThresholds,
                Verdict::Pass,
                'approved_niche_relaxed_dr:web_design_development',
            ],
            'approved niche exactly at the relaxed floor -> PASS (inclusive >=)' => [
                new QualificationInput(ContentStatus::NotFound, dr: 40, worldwideTraffic: null, usTraffic: 1_000,
                    nicheCategory: 'software_development'),
                new QualificationThresholds,
                Verdict::Pass,
                'approved_niche_relaxed_dr:software_development',
            ],
            'approved niche below the relaxed floor -> no relaxation applies' => [
                new QualificationInput(ContentStatus::NotFound, dr: 39, worldwideTraffic: 1_000, usTraffic: 2_000,
                    nicheCategory: 'software_development'),
                new QualificationThresholds,
                Verdict::Fail,
                'dr_and_traffic_below_threshold',
            ],
            // The exact aibudwp.com shape: approved niche, DR over the relaxed floor, but
            // almost no US traffic. The relaxation moves the DR bar only.
            'approved niche but traffic below the minimum -> FAIL, relaxation is DR-only' => [
                new QualificationInput(ContentStatus::NotFound, dr: 51, worldwideTraffic: 652, usTraffic: 262,
                    nicheCategory: 'web_design_development'),
                new QualificationThresholds,
                Verdict::Fail,
                'dr_and_traffic_below_threshold',
            ],
            'unapproved niche gets no relaxation' => [
                new QualificationInput(ContentStatus::NotFound, dr: 45, worldwideTraffic: 1_000, usTraffic: 5_000,
                    nicheCategory: 'food_cooking'),
                new QualificationThresholds,
                Verdict::Fail,
                'dr_and_traffic_below_threshold',
            ],
            'relaxation disabled -> approved niche falls back to the standard floor' => [
                new QualificationInput(ContentStatus::NotFound, dr: 45, worldwideTraffic: 1_000, usTraffic: 5_000,
                    nicheCategory: 'software_development'),
                new QualificationThresholds(approvedNicheEnabled: false),
                Verdict::Fail,
                'dr_and_traffic_below_threshold',
            ],
            'restricted content still beats an approved niche' => [
                new QualificationInput(ContentStatus::Found, 'casino', dr: 80, worldwideTraffic: 100_000, usTraffic: 50_000,
                    nicheCategory: 'software_development'),
                new QualificationThresholds,
                Verdict::Fail,
                'restricted_content:casino',
            ],

            // --- Why a check could not be decided (reviewers need the specific obstacle) ---
            'bot-protected site -> REVIEW named as non-crawlable, not generic' => [
                new QualificationInput(ContentStatus::Unclear, dr: 92, usTraffic: 4_000_000,
                    contentReason: 'crawl_blocked'),
                new QualificationThresholds,
                Verdict::Review,
                'bot_protected_not_crawlable',
            ],
            'timed-out crawl -> REVIEW, distinguishable so it can be retried' => [
                new QualificationInput(ContentStatus::Unclear, dr: 70, usTraffic: 5_000,
                    contentReason: 'crawl_timeout'),
                new QualificationThresholds,
                Verdict::Review,
                'crawl_timed_out',
            ],
            'unreachable site -> REVIEW, named as a connection failure' => [
                new QualificationInput(ContentStatus::Unclear, dr: 60, usTraffic: 5_000,
                    contentReason: 'crawl_error'),
                new QualificationThresholds,
                Verdict::Review,
                'site_unreachable',
            ],
            'genuinely ambiguous content still reports the generic reason' => [
                new QualificationInput(ContentStatus::Unclear, dr: 60, usTraffic: 5_000,
                    contentReason: 'ai_content_policy_unclear'),
                new QualificationThresholds,
                Verdict::Review,
                'content_policy_unclear',
            ],

            // --- Multi-topic content farms (fix #5) ---
            'multi-topic site -> FAIL regardless of strong metrics' => [
                new QualificationInput(ContentStatus::NotFound, dr: 80, worldwideTraffic: 500_000, usTraffic: 200_000,
                    nicheCategory: 'other', isMultiTopic: true),
                new QualificationThresholds,
                Verdict::Fail,
                'multi_topic_content_farm',
            ],
            'multi-topic beats the approved-niche relaxation too' => [
                new QualificationInput(ContentStatus::NotFound, dr: 45, worldwideTraffic: null, usTraffic: 9_000,
                    nicheCategory: 'software_development', isMultiTopic: true),
                new QualificationThresholds,
                Verdict::Fail,
                'multi_topic_content_farm',
            ],
            'multi-topic rejection can be turned off in settings' => [
                new QualificationInput(ContentStatus::NotFound, dr: 80, worldwideTraffic: null, usTraffic: 200_000,
                    nicheCategory: 'other', isMultiTopic: true),
                new QualificationThresholds(rejectMultiTopic: false),
                Verdict::Pass,
                'dr_and_us_traffic_meet_minimum',
            ],
        ];
    }

    #[DataProvider('edgeCases')]
    public function test_edge_cases(
        QualificationInput $input,
        QualificationThresholds $thresholds,
        Verdict $expectedVerdict,
        string $expectedReason,
    ): void {
        $result = $this->engine->evaluate($input, $thresholds);

        $this->assertSame($expectedVerdict, $result->verdict);
        $this->assertSame($expectedReason, $result->reason);
    }

    public function test_restricted_content_found_short_circuits_even_with_full_metrics_present(): void
    {
        // Regression guard for PLAN.md §0 fix #1: FOUND must win even if metrics
        // happen to already be populated (e.g. a stale cache row) — the engine
        // must never let DR/traffic override a hard content rejection.
        $input = new QualificationInput(ContentStatus::Found, 'gambling', dr: 95, worldwideTraffic: 1_000_000, usTraffic: 500_000);

        $result = $this->engine->evaluate($input, new QualificationThresholds);

        $this->assertSame(Verdict::Fail, $result->verdict);
        $this->assertSame('restricted_content:gambling', $result->reason);
    }

    public function test_missing_data_never_produces_a_silent_fail(): void
    {
        $input = new QualificationInput(ContentStatus::NotFound, dr: null, worldwideTraffic: null, usTraffic: null);

        $result = $this->engine->evaluate($input, new QualificationThresholds);

        $this->assertSame(Verdict::Review, $result->verdict);
        $this->assertSame('dr_unavailable', $result->reason);
    }
}
