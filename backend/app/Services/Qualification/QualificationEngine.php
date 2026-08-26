<?php

namespace App\Services\Qualification;

/**
 * Pure function, no I/O. Order matches task(20260819-055811).md §9, with two
 * deliberate deviations, both recorded in PLAN.md:
 *
 * Fix #1 (§0): restricted content FOUND returns immediately, before any metric or
 * threshold check runs, regardless of what metrics happen to be present on the input.
 *
 * Cost optimization (§11, added after live-testing the Semrush API): worldwide
 * traffic is only ever read inside the low-DR exception branch below — when DR
 * already clears the minimum, the verdict is fully decided by DR + US traffic alone.
 * Summing Semrush's per-country `domain_ranks` rows into a true worldwide total costs
 * ~10 API units per country (~1,000+ units for one domain); fetching it is only worth
 * doing for domains where DR < dr_min might trigger the exception. This engine treats
 * a null worldwideTraffic as "not needed" whenever DR already meets the minimum, and
 * as "missing data" (-> REVIEW) only when it was actually required to evaluate the
 * exception. The caller (metric orchestrator) is expected to skip the expensive fetch
 * accordingly, mirroring how it already skips DR/traffic entirely on FOUND.
 *
 * Two niche-driven rules were added on top of the spec (PLAN.md §0 fix #5):
 *
 *  - Multi-topic rejection: a site the classifier judges to cover many unrelated
 *    subjects (a guest-post content farm) FAILs on content grounds, checked before any
 *    metric so no DR or traffic figure can override it.
 *  - Approved-niche relaxed DR: domains in an approved NicheCategory pass at
 *    approvedNicheDrMin (40) instead of drMin (55). The US-traffic minimum still
 *    applies, so this widens the DR gate only.
 *
 * Both key off the fixed NicheCategory enum rather than the freeform niche label,
 * because no string match on model-authored prose is a safe rule input.
 */
final class QualificationEngine
{
    public function evaluate(QualificationInput $input, QualificationThresholds $thresholds): QualificationResult
    {
        if ($input->contentStatus === ContentStatus::Found) {
            return new QualificationResult(
                verdict: Verdict::Fail,
                reason: 'restricted_content:'.($input->contentCategory ?? 'unknown'),
                exceptionTriggered: false,
                usShare: null,
                thresholdsUsed: $thresholds->toArray(),
            );
        }

        // Multi-topic rejection sits here, immediately after restricted content and
        // before any metric is consulted: like restricted content it is a content-quality
        // rejection that no DR or traffic figure should be able to override. A site
        // covering many unrelated subjects is the classic guest-post farm.
        if ($thresholds->rejectMultiTopic && $input->isMultiTopic) {
            return new QualificationResult(
                verdict: Verdict::Fail,
                reason: 'multi_topic_content_farm',
                exceptionTriggered: false,
                usShare: null,
                thresholdsUsed: $thresholds->toArray(),
            );
        }

        if ($input->dr === null) {
            return $this->review('dr_unavailable', $input, $thresholds);
        }

        if ($input->usTraffic === null) {
            return $this->review('us_traffic_unavailable', $input, $thresholds);
        }

        if ($input->contentStatus === ContentStatus::Unclear) {
            return $this->review($this->unclearReason($input), $input, $thresholds);
        }

        if ($input->dr >= $thresholds->drMin && $input->usTraffic >= $thresholds->usTrafficMin) {
            return new QualificationResult(
                verdict: Verdict::Pass,
                reason: 'dr_and_us_traffic_meet_minimum',
                exceptionTriggered: false,
                usShare: $input->usShare(),
                thresholdsUsed: $thresholds->toArray(),
            );
        }

        // Approved-niche relaxation: software/web-development domains pass at a lower DR
        // floor. Only the DR bar moves — the US-traffic minimum is unchanged, so a
        // low-traffic domain in an approved niche still fails. Placed after the standard
        // PASS (which it can only widen) and before the low-DR exception, so an approved
        // domain at DR 45 with real traffic passes outright instead of going to REVIEW.
        if ($thresholds->approvedNicheEnabled
            && $input->nicheCategory !== null
            && in_array($input->nicheCategory, $thresholds->approvedNicheCategories, true)
            && $input->dr >= $thresholds->approvedNicheDrMin
            && $input->usTraffic >= $thresholds->usTrafficMin
        ) {
            return new QualificationResult(
                verdict: Verdict::Pass,
                reason: 'approved_niche_relaxed_dr:'.$input->nicheCategory,
                exceptionTriggered: false,
                usShare: $input->usShare(),
                thresholdsUsed: $thresholds->toArray(),
            );
        }

        // From here DR < dr_min OR US traffic < us_traffic_min. Worldwide traffic is
        // only relevant if the low-DR exception could possibly apply.
        $exceptionCouldApply = $thresholds->lowDrExceptionEnabled && $input->dr < $thresholds->drMin;

        if ($exceptionCouldApply && $input->worldwideTraffic === null) {
            return $this->review('worldwide_traffic_unavailable', $input, $thresholds);
        }

        $usShare = $input->usShare();

        $exceptionApplies = $exceptionCouldApply
            && $input->worldwideTraffic >= $thresholds->exceptionWorldwideMin
            && $usShare !== null
            && $usShare >= $thresholds->exceptionUsShareMin;

        if ($exceptionApplies) {
            return new QualificationResult(
                verdict: $thresholds->exceptionResult,
                reason: 'low_dr_high_traffic_exception',
                exceptionTriggered: true,
                usShare: $usShare,
                thresholdsUsed: $thresholds->toArray(),
            );
        }

        return new QualificationResult(
            verdict: Verdict::Fail,
            reason: 'dr_and_traffic_below_threshold',
            exceptionTriggered: false,
            usShare: $usShare,
            thresholdsUsed: $thresholds->toArray(),
        );
    }

    /**
     * Names the specific obstacle behind an UNCLEAR verdict. A reviewer looking at a
     * queue needs to know whether a domain is bot-protected (likely fine, just needs a
     * manual look), timed out (worth retrying), or genuinely ambiguous in its content.
     */
    private function unclearReason(QualificationInput $input): string
    {
        return match (true) {
            str_starts_with((string) $input->contentReason, 'crawl_blocked') => 'bot_protected_not_crawlable',
            str_starts_with((string) $input->contentReason, 'crawl_timeout') => 'crawl_timed_out',
            str_starts_with((string) $input->contentReason, 'crawl_error') => 'site_unreachable',
            str_starts_with((string) $input->contentReason, 'no_content_retrieved') => 'no_readable_content',
            str_starts_with((string) $input->contentReason, 'sitemap_partially_read') => 'sitemap_partially_read',
            default => 'content_policy_unclear',
        };
    }

    private function review(string $reason, QualificationInput $input, QualificationThresholds $thresholds): QualificationResult
    {
        return new QualificationResult(
            verdict: Verdict::Review,
            reason: $reason,
            exceptionTriggered: false,
            usShare: $input->usShare(),
            thresholdsUsed: $thresholds->toArray(),
        );
    }
}
