<?php

namespace Tests\Feature\Api;

use App\Models\DomainCheck;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManualReviewApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function reviewableCheck(): DomainCheck
    {
        $check = DomainCheck::create(['raw_input' => 'example.com', 'status' => 'completed']);
        $check->qualificationResult()->create([
            'ruleset_version' => 'v1',
            'automated_status' => 'review',
            'reason' => 'low_dr_high_traffic_exception',
            'exception_triggered' => true,
            'thresholds_used' => [],
        ]);

        return $check;
    }

    public function test_admin_can_approve_a_review_item_without_overwriting_the_automated_result(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $this->actingAs($admin, 'sanctum');

        $check = $this->reviewableCheck();

        $response = $this->postJson("/api/domain-checks/{$check->id}/review", [
            'decision' => 'approved',
            'notes' => 'Looks fine, traffic is legitimate.',
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.qualification.automated_status', 'review');
        $response->assertJsonPath('data.manual_review.decision', 'approved');

        $this->assertSame('review', $check->fresh()->qualificationResult->automated_status);
    }

    public function test_cannot_review_a_check_that_is_not_in_review_status(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $this->actingAs($admin, 'sanctum');

        $check = DomainCheck::create(['raw_input' => 'example.com', 'status' => 'completed']);
        $check->qualificationResult()->create([
            'ruleset_version' => 'v1',
            'automated_status' => 'pass',
            'reason' => 'dr_and_us_traffic_meet_minimum',
            'exception_triggered' => false,
            'thresholds_used' => [],
        ]);

        $this->postJson("/api/domain-checks/{$check->id}/review", ['decision' => 'approved'])
            ->assertUnprocessable();
    }

    public function test_review_queue_lists_only_unreviewed_review_status_checks(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $this->actingAs($admin, 'sanctum');

        $pending = $this->reviewableCheck();
        $alreadyReviewed = $this->reviewableCheck();
        $alreadyReviewed->manualReview()->create([
            'reviewer_id' => $admin->id,
            'decision' => 'approved',
            'reviewed_at' => now(),
        ]);

        $response = $this->getJson('/api/review-queue');

        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($pending->id));
        $this->assertFalse($ids->contains($alreadyReviewed->id));
    }
}
