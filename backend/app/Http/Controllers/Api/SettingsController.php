<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Qualification\QualificationThresholds;
use App\Services\Qualification\Verdict;
use App\Services\Settings\ApiCredentialsService;
use App\Services\Settings\SettingsRepository;
use Illuminate\Http\Request;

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
            'restricted_categories' => ['sometimes', 'array'],
            'restricted_categories.*.id' => ['required', 'integer', 'exists:restricted_categories,id'],
            'restricted_categories.*.enabled' => ['required', 'boolean'],
            'api_credentials' => ['sometimes', 'array'],
            'api_credentials.ahrefs_api_key' => ['nullable', 'string', 'max:512'],
            'api_credentials.semrush_api_key' => ['nullable', 'string', 'max:512'],
            'api_credentials.openrouter_api_key' => ['nullable', 'string', 'max:512'],
            'api_credentials.openrouter_model' => ['nullable', 'string', 'max:128'],
        ]);

        $thresholds = $validated['qualification_thresholds'];

        $this->settings->saveQualificationThresholds(
            new QualificationThresholds(
                drMin: (int) $thresholds['dr_min'],
                usTrafficMin: (int) $thresholds['us_traffic_min'],
                lowDrExceptionEnabled: (bool) $thresholds['low_dr_exception_enabled'],
                exceptionWorldwideMin: (int) $thresholds['exception_worldwide_min'],
                exceptionUsShareMin: (float) $thresholds['exception_us_share_min'],
                exceptionResult: Verdict::from($thresholds['exception_result']),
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
