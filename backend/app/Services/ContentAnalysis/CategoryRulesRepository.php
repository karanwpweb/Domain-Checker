<?php

namespace App\Services\ContentAnalysis;

use App\Models\RestrictedCategory;

final class CategoryRulesRepository
{
    /**
     * @return CategoryRules[]
     */
    public function enabledCategories(): array
    {
        return RestrictedCategory::query()
            ->where('enabled', true)
            ->with('keywords')
            ->get()
            ->map(function (RestrictedCategory $category) {
                $byType = $category->keywords->groupBy('type');

                return new CategoryRules(
                    slug: $category->slug,
                    label: $category->label,
                    keywords: $byType->get('keyword', collect())->pluck('term')->all(),
                    phrases: $byType->get('phrase', collect())->pluck('term')->all(),
                    urlPatterns: $byType->get('url_pattern', collect())->pluck('term')->all(),
                    exclusions: $byType->get('exclusion', collect())->pluck('term')->all(),
                );
            })
            ->all();
    }
}
