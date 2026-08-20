<?php

namespace App\Jobs;

use App\Models\BulkJob;
use App\Models\DomainCheck;
use App\Services\Bulk\BulkJobService;
use App\Services\Orchestration\DomainCheckOrchestrator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessDomainCheckJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $domainCheckId)
    {
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(DomainCheckOrchestrator $orchestrator, BulkJobService $bulkJobs): void
    {
        $check = DomainCheck::find($this->domainCheckId);
        if ($check === null) {
            return;
        }

        if ($check->status === 'cancelled') {
            return;
        }

        if ($check->bulk_job_id) {
            $bulk = BulkJob::query()->find($check->bulk_job_id);
            if ($bulk && $bulk->status === 'cancelled') {
                $check->update(['status' => 'cancelled']);
                $bulkJobs->refreshCounts($bulk);

                return;
            }
        }

        $orchestrator->process($check);

        if ($check->bulk_job_id) {
            $bulk = BulkJob::query()->find($check->bulk_job_id);
            if ($bulk) {
                $bulkJobs->refreshCounts($bulk);
            }
        }
    }

    public function failed(\Throwable $exception): void
    {
        $check = DomainCheck::query()->whereKey($this->domainCheckId)->first();
        if ($check === null || $check->status === 'cancelled') {
            return;
        }

        $check->update(['status' => 'failed_technical_check']);

        if ($check->bulk_job_id) {
            $bulk = BulkJob::query()->find($check->bulk_job_id);
            if ($bulk) {
                app(BulkJobService::class)->refreshCounts($bulk);
            }
        }
    }
}
