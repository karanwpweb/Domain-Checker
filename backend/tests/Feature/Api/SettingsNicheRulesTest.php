<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Services\Settings\SettingsRepository;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsNicheRulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $this->actingAs($admin, 'sanctum');
    }

    /** @return array<string, mixed> */
    private function basePayload(): array
    {
        return [
            'qualification_thresholds' => [
                'dr_min' => 55,
                'us_traffic_min' => 1000,
                'low_dr_exception_enabled' => true,
                'exception_worldwide_min' => 20000,
                'exception_us_share_min' => 0.1,
                'exception_result' => 'review',
            ],
        ];
    }

    public function test_settings_expose_the_niche_taxonomy_and_rules(): void
    {
        $response = $this->getJson('/api/settings');

        $response->assertOk();
        $response->assertJsonPath('data.qualification_thresholds.approved_niche_dr_min', 40);
        $response->assertJsonPath('data.qualification_thresholds.reject_multi_topic', true);

        $values = array_column($response->json('data.niche_categories'), 'value');
        $this->assertContains('software_development', $values);
        $this->assertContains('web_design_development', $values);
    }

    public function test_niche_rules_can_be_changed(): void
    {
        $payload = $this->basePayload();
        $payload['qualification_thresholds']['approved_niche_dr_min'] = 0;
        $payload['qualification_thresholds']['approved_niche_categories'] = ['software_development'];
        $payload['qualification_thresholds']['reject_multi_topic'] = false;

        $this->putJson('/api/settings', $payload)->assertOk();

        $stored = app(SettingsRepository::class)->qualificationThresholds();
        $this->assertSame(0, $stored->approvedNicheDrMin, 'DR floor of 0 means "ignore DR for approved niches"');
        $this->assertSame(['software_development'], $stored->approvedNicheCategories);
        $this->assertFalse($stored->rejectMultiTopic);
    }

    /**
     * Regression: update() rebuilt QualificationThresholds from only the six original
     * fields, so saving the DR box in the UI silently reset every niche rule back to
     * its constructor default.
     */
    public function test_saving_only_the_classic_thresholds_preserves_the_niche_rules(): void
    {
        // Customise the niche rules first.
        $payload = $this->basePayload();
        $payload['qualification_thresholds']['approved_niche_dr_min'] = 25;
        $payload['qualification_thresholds']['approved_niche_categories'] = ['marketing_seo'];
        $payload['qualification_thresholds']['reject_multi_topic'] = false;
        $this->putJson('/api/settings', $payload)->assertOk();

        // Now save as an older client would — classic fields only, no niche keys.
        $classicOnly = $this->basePayload();
        $classicOnly['qualification_thresholds']['dr_min'] = 60;
        $this->putJson('/api/settings', $classicOnly)->assertOk();

        $stored = app(SettingsRepository::class)->qualificationThresholds();
        $this->assertSame(60, $stored->drMin, 'the edited field still applies');
        $this->assertSame(25, $stored->approvedNicheDrMin, 'niche rules must survive an unrelated save');
        $this->assertSame(['marketing_seo'], $stored->approvedNicheCategories);
        $this->assertFalse($stored->rejectMultiTopic);
    }

    public function test_an_unknown_niche_category_is_rejected(): void
    {
        $payload = $this->basePayload();
        $payload['qualification_thresholds']['approved_niche_categories'] = ['not_a_real_category'];

        $this->putJson('/api/settings', $payload)->assertUnprocessable();
    }
}
