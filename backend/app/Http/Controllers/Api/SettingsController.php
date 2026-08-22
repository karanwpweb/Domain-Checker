<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ContentAnalysis\NicheCategory;
use App\Services\Qualification\QualificationThresholds;
use App\Services\Qualification\Verdict;
use App\Services\Settings\ApiCredentialsService;
use App\Services\Settings\SettingsRepository;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SettingsController extends Controller
{
    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly ApiCredentialsService $credentials,
    ) {
    }

    /**
     * spec §11/§22/§30 — current qualification criteria. Any signed-in user can read
     * them; only Admin can write (see update()). API credentials metadata is Admin-only.
     */
    public function show(Request $request)
    {
        $payload = $this->payload();

        if ($request->user()?->hasRole('Admin')) {
            $payload['api_credentials'] = $this->credentials->publicPayload();
        }

        return response()->json(['data' => $payload]);
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'qualification_thresholds' => ['required', 'array'],
            'qualification_thresholds.dr_min' => ['required', 'integer', 'min:0', 'max:100'],
            'qualification_thresholds.us_traffic_min' => ['required', 'integer', 'min:0'],
            'qualification_thresholds.low_dr_exception_enabled' => ['required', 'boolean'],
            'qualification_thresholds.exception_worldwide_min' => ['required', 'integer', 'min:0'],
            'qualification_thresholds.exception_us_share_min' => ['required', 'numeric', 'min:0', 'max:1'],
            'qualification_thresholds.exception_result' => ['required', 'in:pass,review,fail'],
            // Niche rules are optional in the payload so older clients keep working —
            // absent keys fall back to the stored value, never to the constructor
            // default, or saving the DR field would silently reset them.
            'qualification_thresholds.approved_niche_enabled' => ['sometimes', 'boolean'],
            'qualification_thresholds.approved_niche_categories' => ['sometimes', 'array'],
            'qualification_thresholds.approved_niche_categories.*' => ['string', Rule::in(NicheCategory::values())],
            'qualification_thresholds.approved_niche_dr_min' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'qualification_thresholds.reject_multi_topic' => ['sometimes', 'boolean'],
            'restricted_categories' => ['sometimes', 'array'],
            'restricted_categories.*.id' => ['required', 'integer', 'exists:restricted_categories,id'],
            'restricted_categories.*.enabled' => ['required', 'boolean'],
            'api_credentials' => ['sometimes', 'array'],
            'api_credentials.ahrefs_api_key' => ['nullable', 'string', 'max:512'],
            'api_credentials.semrush_api_key' => ['nullable', 'string', 'max:512'],
            'api_credentials.claude_api_key' => ['nullable', 'string', 'max:512'],
            'api_credentials.claude_model' => ['nullable', 'string', 'max:128'],
        ]);

        $thresholds = $validated['qualification_thresholds'];
        $current = $this->settings->qualificationThresholds();

        $this->settings->saveQualificationThresholds(
            new QualificationThresholds(
                drMin: (int) $thresholds['dr_min'],
                usTrafficMin: (int) $thresholds['us_traffic_min'],
                lowDrExceptionEnabled: (bool) $thresholds['low_dr_exception_enabled'],
                exceptionWorldwideMin: (int) $thresholds['exception_worldwide_min'],
                exceptionUsShareMin: (float) $thresholds['exception_us_share_min'],
                exceptionResult: Verdict::from($thresholds['exception_result']),
                approvedNicheEnabled: (bool) ($thresholds['approved_niche_enabled'] ?? $current->approvedNicheEnabled),
                approvedNicheCategories: $thresholds['approved_niche_categories'] ?? $current->approvedNicheCategories,
                approvedNicheDrMin: (int) ($thresholds['approved_niche_dr_min'] ?? $current->approvedNicheDrMin),
                rejectMultiTopic: (bool) ($thresholds['reject_multi_topic'] ?? $current->rejectMultiTopic),
            ),
            $request->user()?->id,
        );

        if (isset($validated['restricted_categories'])) {
            $this->settings->saveRestrictedCategoryEnabled(
                array_map(
                    fn (array $category) => [
                        'id' => (int) $category['id'],
                        'enabled' => (bool) $category['enabled'],
                    ],
                    $validated['restricted_categories'],
                ),
            );
        }

        if (isset($validated['api_credentials'])) {
            $this->credentials->save($validated['api_credentials'], $request->user()?->id);
        }

        $payload = $this->payload();
        $payload['api_credentials'] = $this->credentials->publicPayload();

        return response()->json(['data' => $payload]);
    }

    public function checkApiCredits()
    {
        return response()->json(['data' => $this->credentials->checkCredits()]);
    }

    /**
     * @return array{qualification_thresholds: array<string, mixed>, restricted_categories: list<array<string, mixed>>}
     */
    private function payload(): array
    {
        return [
            'qualification_thresholds' => $this->settings->qualificationThresholds()->toArray(),
            // The full taxonomy, so the UI can offer the approved-niche picker without
            // hardcoding a list that would drift from the enum.
            'niche_categories' => array_map(
                fn (NicheCategory $c) => ['value' => $c->value, 'label' => $c->label()],
                NicheCategory::cases(),
            ),
            'restricted_categories' => $this->settings->restrictedCategories()
                ->map(fn ($category) => [
                    'id' => $category->id,
                    'slug' => $category->slug,
                    'label' => $category->label,
                    'enabled' => $category->enabled,
                ])
                ->values()
                ->all(),
        ];
    }
}
