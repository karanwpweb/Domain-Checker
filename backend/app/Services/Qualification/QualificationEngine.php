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

        if ($input->dr === null) {
            return $this->review('dr_unavailable', $input, $thresholds);
        }

        if ($input->usTraffic === null) {
            return $this->review('us_traffic_unavailable', $input, $thresholds);
        }

        if ($input->contentStatus === ContentStatus::Unclear) {
            return $this->review('content_policy_unclear', $input, $thresholds);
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
