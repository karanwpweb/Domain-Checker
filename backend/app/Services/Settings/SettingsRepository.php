<?php

namespace App\Services\Settings;

use App\Models\Setting;
use App\Services\Qualification\QualificationThresholds;
use App\Services\Qualification\Verdict;

final class SettingsRepository
{
    public function qualificationThresholds(): QualificationThresholds
    {
        $stored = Setting::query()->where('key', 'qualification_thresholds')->value('value');

        if (! is_array($stored)) {
            return new QualificationThresholds;
        }

        return new QualificationThresholds(
            drMin: (int) ($stored['dr_min'] ?? 55),
            usTrafficMin: (int) ($stored['us_traffic_min'] ?? 1_000),
            lowDrExceptionEnabled: (bool) ($stored['low_dr_exception_enabled'] ?? true),
            exceptionWorldwideMin: (int) ($stored['exception_worldwide_min'] ?? 20_000),
            exceptionUsShareMin: (float) ($stored['exception_us_share_min'] ?? 0.10),
            exceptionResult: Verdict::from($stored['exception_result'] ?? 'review'),
        );
    }
}
