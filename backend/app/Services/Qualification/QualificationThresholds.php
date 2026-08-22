<?php

namespace App\Services\Qualification;

/**
 * All values editable from Settings (spec §11/§30). Defaults match the spec exactly —
 * do not "round" or otherwise adjust them without an explicit settings change.
 */
final readonly class QualificationThresholds
{
    /**
     * @param  string[]  $approvedNicheCategories  NicheCategory values that qualify for
     *                                             the relaxed DR floor below.
     */
    public function __construct(
        public int $drMin = 55,
        public int $usTrafficMin = 1_000,
        public bool $lowDrExceptionEnabled = true,
        public int $exceptionWorldwideMin = 20_000,
        public float $exceptionUsShareMin = 0.10,
        public Verdict $exceptionResult = Verdict::Review,
        // Approved-niche relaxation: a domain in one of these categories passes at a
        // lower DR than the general floor. The US-traffic minimum still applies — only
        // the DR bar moves.
        public bool $approvedNicheEnabled = true,
        public array $approvedNicheCategories = ['software_development', 'web_design_development'],
        public int $approvedNicheDrMin = 40,
        // Multi-topic sites (guest-post content farms covering many unrelated subjects)
        // are rejected on content grounds, like restricted content.
        public bool $rejectMultiTopic = true,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'dr_min' => $this->drMin,
            'us_traffic_min' => $this->usTrafficMin,
            'low_dr_exception_enabled' => $this->lowDrExceptionEnabled,
            'exception_worldwide_min' => $this->exceptionWorldwideMin,
            'exception_us_share_min' => $this->exceptionUsShareMin,
            'exception_result' => $this->exceptionResult->value,
            'approved_niche_enabled' => $this->approvedNicheEnabled,
            'approved_niche_categories' => $this->approvedNicheCategories,
            'approved_niche_dr_min' => $this->approvedNicheDrMin,
            'reject_multi_topic' => $this->rejectMultiTopic,
        ];
    }
}
