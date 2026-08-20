<?php

namespace Tests\Feature\Api;

use App\Models\RestrictedCategory;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\RestrictedCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RoleSeeder::class, SettingSeeder::class, RestrictedCategorySeeder::class]);
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->getJson('/api/settings')->assertUnauthorized();
        $this->putJson('/api/settings', $this->validPayload())->assertUnauthorized();
    }

    public function test_any_signed_in_role_can_read_settings(): void
    {
        $this->actingAsRole('Viewer');

        $this->getJson('/api/settings')
            ->assertOk()
            ->assertJsonPath('data.qualification_thresholds.dr_min', 55)
            ->assertJsonPath('data.qualification_thresholds.us_traffic_min', 1000)
            ->assertJsonPath('data.qualification_thresholds.exception_result', 'review');
    }

    public function test_admin_can_update_thresholds_and_toggle_a_category(): void
    {
        $this->actingAsRole('Admin');
        $casino = RestrictedCategory::query()->where('slug', 'casino')->firstOrFail();

        $payload = $this->validPayload([
            'qualification_thresholds' => [
                'dr_min' => 60,
                'us_traffic_min' => 2500,
                'low_dr_exception_enabled' => false,
                'exception_worldwide_min' => 30_000,
                'exception_us_share_min' => 0.15,
                'exception_result' => 'pass',
            ],
            'restricted_categories' => [
                ['id' => $casino->id, 'enabled' => false],
            ],
        ]);

        $this->putJson('/api/settings', $payload)
            ->assertOk()
            ->assertJsonPath('data.qualification_thresholds.dr_min', 60)
            ->assertJsonPath('data.qualification_thresholds.us_traffic_min', 2500)
            ->assertJsonPath('data.qualification_thresholds.low_dr_exception_enabled', false)
            ->assertJsonPath('data.qualification_thresholds.exception_result', 'pass');

        $this->assertSame(60, Setting::query()->where('key', 'qualification_thresholds')->value('value')['dr_min']);
        $this->assertFalse($casino->fresh()->enabled);
    }

    public function test_seo_team_member_cannot_update_settings(): void
    {
        $this->actingAsRole('SEO Team Member');

        $this->putJson('/api/settings', $this->validPayload())
            ->assertForbidden();

        $this->assertSame(55, Setting::query()->where('key', 'qualification_thresholds')->value('value')['dr_min']);
    }

    public function test_viewer_cannot_update_settings(): void
    {
        $this->actingAsRole('Viewer');

        $this->putJson('/api/settings', $this->validPayload())->assertForbidden();
    }

    public function test_invalid_share_and_result_are_rejected(): void
    {
        $this->actingAsRole('Admin');

        $this->putJson('/api/settings', $this->validPayload([
            'qualification_thresholds' => [
                'dr_min' => 55,
                'us_traffic_min' => 1000,
                'low_dr_exception_enabled' => true,
                'exception_worldwide_min' => 20_000,
                'exception_us_share_min' => 1.5,
                'exception_result' => 'error',
            ],
        ]))->assertUnprocessable();
    }

    public function test_admin_can_save_api_keys_masked_on_read(): void
    {
        $this->actingAsRole('Admin');

        $payload = $this->validPayload([
            'api_credentials' => [
                'ahrefs_api_key' => 'ahrefs-secret-key-123456',
                'semrush_api_key' => 'semrush-secret-key-123456',
                'claude_api_key' => 'sk-ant-secret-key-123456',
                'claude_model' => 'claude-haiku-4-5-20251001',
            ],
        ]);

        $this->putJson('/api/settings', $payload)
            ->assertOk()
            ->assertJsonPath('data.api_credentials.ahrefs.configured', true)
            ->assertJsonPath('data.api_credentials.ahrefs.source', 'settings')
            ->assertJsonMissing(['ahrefs-secret-key-123456']);

        $masked = $this->getJson('/api/settings')->json('data.api_credentials.ahrefs.masked_key');
        $this->assertIsString($masked);
        $this->assertStringNotContainsString('secret-key', $masked);
    }

    public function test_viewer_does_not_see_api_credentials(): void
    {
        $this->actingAsRole('Admin');
        $this->putJson('/api/settings', $this->validPayload([
            'api_credentials' => ['ahrefs_api_key' => 'ahrefs-secret-key-123456'],
        ]))->assertOk();

        $this->actingAsRole('Viewer');
        $this->getJson('/api/settings')
            ->assertOk()
            ->assertJsonMissingPath('data.api_credentials');
    }

    public function test_admin_can_check_api_credits_with_fakes(): void
    {
        \Illuminate\Support\Facades\Http::fake([
            'api.ahrefs.com/*' => \Illuminate\Support\Facades\Http::response(['domain_rating' => 12], 200),
            'www.semrush.com/users/countapiunits.html*' => \Illuminate\Support\Facades\Http::response('12345', 200),
            'api.anthropic.com/v1/models/*' => \Illuminate\Support\Facades\Http::response([
                'id' => 'claude-haiku-4-5-20251001',
                'display_name' => 'Claude Haiku 4.5',
            ], 200),
        ]);

        config([
            'services.ahrefs.key' => 'env-ahrefs',
            'services.semrush.key' => 'env-semrush',
            'services.anthropic.key' => 'env-claude',
            'services.anthropic.model' => 'claude-haiku-4-5-20251001',
        ]);

        $this->actingAsRole('Admin');

        $this->postJson('/api/settings/api-credits')
            ->assertOk()
            ->assertJsonPath('data.ahrefs.ok', true)
            ->assertJsonPath('data.semrush.ok', true)
            ->assertJsonPath('data.semrush.units_remaining', 12345)
            ->assertJsonPath('data.claude.ok', true);
    }

    public function test_seo_cannot_check_api_credits(): void
    {
        $this->actingAsRole('SEO Team Member');
        $this->postJson('/api/settings/api-credits')->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'qualification_thresholds' => [
                'dr_min' => 55,
                'us_traffic_min' => 1000,
                'low_dr_exception_enabled' => true,
                'exception_worldwide_min' => 20_000,
                'exception_us_share_min' => 0.10,
                'exception_result' => 'review',
            ],
        ], $overrides);
    }
}
