<?php

namespace Tests\Feature\Api;

use App\Jobs\ProcessDomainCheckJob;
use App\Models\BulkJob;
use App\Models\DomainCheck;
use App\Models\User;
use App\Services\Bulk\BulkJobService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BulkJobApiTest extends TestCase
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

    public function test_sample_csv_downloads(): void
    {
        $this->actingAsRole('Viewer');

        $this->get('/api/bulk-jobs/sample')
            ->assertOk()
            ->assertHeader('content-disposition');
    }

    public function test_seo_can_create_batch_from_paste_and_jobs_are_queued(): void
    {
        Queue::fake();
        $this->actingAsRole('SEO Team Member');

        $response = $this->postJson('/api/bulk-jobs', [
            'domains' => "example.com\nfoo.com",
        ]);

        $response->assertStatus(202);
        $response->assertJsonPath('data.status', 'processing');
        $this->assertDatabaseCount('bulk_jobs', 1);
        $this->assertDatabaseCount('domain_checks', 2);
        Queue::assertPushed(ProcessDomainCheckJob::class, 2);
    }

    public function test_viewer_cannot_create_or_cancel_batch(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $owner->assignRole('SEO Team Member');
        $job = BulkJob::create([
            'user_id' => $owner->id,
            'filename' => 'paste',
            'status' => 'processing',
            'counts' => ['total' => 1],
        ]);

        $this->actingAsRole('Viewer');

        $this->postJson('/api/bulk-jobs', ['domains' => 'example.com'])->assertForbidden();
        $this->postJson("/api/bulk-jobs/{$job->id}/cancel")->assertForbidden();
    }

    public function test_cancel_marks_queued_checks_and_stops_batch(): void
    {
        Queue::fake();
        $user = $this->actingAsRole('Admin');

        $create = $this->postJson('/api/bulk-jobs', [
            'domains' => "one.com\ntwo.com",
        ])->json('data.id');

        $response = $this->postJson("/api/bulk-jobs/{$create}/cancel");
        $response->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(
            2,
            DomainCheck::query()->where('bulk_job_id', $create)->where('status', 'cancelled')->count(),
        );
    }

    public function test_csv_upload_creates_batch(): void
    {
        Queue::fake();
        $this->actingAsRole('Admin');

        $file = UploadedFile::fake()->createWithContent(
            'domains.csv',
            "domain\nexample.com\n",
        );

        $this->post('/api/bulk-jobs', ['file' => $file], ['Accept' => 'application/json'])
            ->assertStatus(202);

        $this->assertDatabaseCount('domain_checks', 1);
    }

    public function test_refresh_counts_after_completion(): void
    {
        Queue::fake();
        $user = $this->actingAsRole('Admin');
        $id = $this->postJson('/api/bulk-jobs', ['domains' => 'example.com'])->json('data.id');

        $check = DomainCheck::query()->where('bulk_job_id', $id)->firstOrFail();
        $check->update(['status' => 'completed']);
        $check->qualificationResult()->create([
            'ruleset_version' => 't',
            'automated_status' => 'pass',
            'reason' => 'ok',
            'exception_triggered' => false,
            'thresholds_used' => [],
        ]);

        app(BulkJobService::class)->refreshCounts(BulkJob::findOrFail($id));

        $this->assertSame('completed', BulkJob::findOrFail($id)->status);
        $this->assertSame(1, BulkJob::findOrFail($id)->counts['pass']);
    }
}
