<?php

namespace App\Services\Qualification;

/**
 * All values editable from Settings (spec §11/§30). Defaults match the spec exactly —
 * do not "round" or otherwise adjust them without an explicit settings change.
 */
final readonly class QualificationThresholds
{
    public function __construct(
        public int $drMin = 55,
        public int $usTrafficMin = 1_000,
        public bool $lowDrExceptionEnabled = true,
        public int $exceptionWorldwideMin = 20_000,
        public float $exceptionUsShareMin = 0.10,
        public Verdict $exceptionResult = Verdict::Review,
    ) {
    }

    /**
     * @return array<string, int|float|bool|string>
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
        ];
    }
}
