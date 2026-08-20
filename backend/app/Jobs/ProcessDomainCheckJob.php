<?php

namespace App\Jobs;

use App\Models\DomainCheck;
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
     * spec §8: retry transient failures with backoff rather than failing the check outright.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(DomainCheckOrchestrator $orchestrator): void
    {
        $check = DomainCheck::findOrFail($this->domainCheckId);

        $orchestrator->process($check);
    }

    public function failed(\Throwable $exception): void
    {
        DomainCheck::query()->whereKey($this->domainCheckId)->update(['status' => 'failed_technical_check']);
    }
}
