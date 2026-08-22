<?php

namespace App\Services\Settings;

use App\Models\RestrictedCategory;
use App\Models\Setting;
use App\Services\Qualification\QualificationThresholds;
use App\Services\Qualification\Verdict;
use Illuminate\Support\Collection;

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
            approvedNicheEnabled: (bool) ($stored['approved_niche_enabled'] ?? true),
            approvedNicheCategories: is_array($stored['approved_niche_categories'] ?? null)
                ? array_values($stored['approved_niche_categories'])
                : ['software_development', 'web_design_development'],
            approvedNicheDrMin: (int) ($stored['approved_niche_dr_min'] ?? 40),
            rejectMultiTopic: (bool) ($stored['reject_multi_topic'] ?? true),
        );
    }

    public function saveQualificationThresholds(QualificationThresholds $thresholds, ?int $updatedBy): QualificationThresholds
    {
        Setting::query()->updateOrCreate(
            ['key' => 'qualification_thresholds'],
            [
                'value' => $thresholds->toArray(),
                'updated_by' => $updatedBy,
            ],
        );

        return $thresholds;
    }

    /**
     * @return Collection<int, RestrictedCategory>
     */
    public function restrictedCategories(): Collection
    {
        return RestrictedCategory::query()
            ->orderBy('label')
            ->get(['id', 'slug', 'label', 'enabled']);
    }

    /**
     * @param  array<int, array{id: int, enabled: bool}>  $categories
     */
    public function saveRestrictedCategoryEnabled(array $categories): void
    {
        foreach ($categories as $category) {
            RestrictedCategory::query()
                ->whereKey($category['id'])
                ->update(['enabled' => $category['enabled']]);
        }
    }
}
