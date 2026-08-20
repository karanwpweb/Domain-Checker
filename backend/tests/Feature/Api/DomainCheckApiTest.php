<?php

namespace Tests\Feature\Api;

use App\Jobs\ProcessDomainCheckJob;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DomainCheckApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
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
        $this->postJson('/api/domain-checks', ['domain' => 'example.com'])
            ->assertUnauthorized();
    }

    public function test_seo_team_member_can_submit_a_check_and_it_is_queued_not_processed_inline(): void
    {
        Queue::fake();
        $this->actingAsRole('SEO Team Member');

        $response = $this->postJson('/api/domain-checks', ['domain' => 'example.com']);

        $response->assertStatus(202);
        $response->assertJsonPath('data.status', 'queued');
        $response->assertJsonPath('data.raw_input', 'example.com');

        Queue::assertPushed(ProcessDomainCheckJob::class);
    }

    public function test_viewer_cannot_submit_a_check(): void
    {
        Queue::fake();
        $this->actingAsRole('Viewer');

        $this->postJson('/api/domain-checks', ['domain' => 'example.com'])
            ->assertForbidden();
    }

    public function test_viewer_can_still_read_the_list_and_a_single_check(): void
    {
        Queue::fake();
        $this->actingAsRole('SEO Team Member');
        $id = $this->postJson('/api/domain-checks', ['domain' => 'example.com'])->json('data.id');

        $viewer = User::factory()->create();
        $viewer->assignRole('Viewer');
        $this->actingAs($viewer, 'sanctum');

        $this->getJson('/api/domain-checks')->assertOk();
        $this->getJson("/api/domain-checks/{$id}")->assertOk()->assertJsonPath('data.id', $id);
    }

    public function test_missing_domain_is_a_validation_error(): void
    {
        $this->actingAsRole('Admin');

        $this->postJson('/api/domain-checks', [])->assertUnprocessable();
    }
}
