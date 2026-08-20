<?php

namespace App\Services\Bulk;

use App\Jobs\ProcessDomainCheckJob;
use App\Models\BulkJob;
use App\Models\BulkJobDomain;
use App\Models\DomainCheck;
use App\Services\Orchestration\DomainCheckOrchestrator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class BulkJobService
{
    public function __construct(
        private readonly DomainCheckOrchestrator $orchestrator,
        private readonly BulkDomainParser $parser = new BulkDomainParser,
    ) {
    }

    /**
     * @param  array{
     *   valid: list<array{raw: string, domain: string}>,
     *   invalid: list<array{raw: string, reason: string}>,
     *   duplicates: list<string>,
     *   over_cap: bool
     * }  $parsed
     */
    public function createFromParsed(array $parsed, int $userId, string $filename): BulkJob
    {
        if ($parsed['valid'] === []) {
            throw new InvalidArgumentException('no_valid_domains');
        }

        return DB::transaction(function () use ($parsed, $userId, $filename) {
            $job = BulkJob::create([
                'user_id' => $userId,
                'filename' => $filename,
                'status' => 'queued',
                'summary' => [
                    'invalid' => $parsed['invalid'],
                    'duplicates' => $parsed['duplicates'],
                    'over_cap' => $parsed['over_cap'],
                    'max_domains' => BulkDomainParser::MAX_DOMAINS,
                ],
                'counts' => array_merge($this->emptyCounts(count($parsed['valid'])), [
                    'queued' => count($parsed['valid']),
                ]),
            ]);

            foreach ($parsed['valid'] as $item) {
                $check = $this->orchestrator->enqueue($item['raw'], $userId, $job->id);

                BulkJobDomain::create([
                    'bulk_job_id' => $job->id,
                    'domain_check_id' => $check->id,
                ]);

                ProcessDomainCheckJob::dispatch($check->id);
            }

            $job->update(['status' => 'processing']);
            $this->refreshCounts($job);

            return $job->fresh();
        });
    }

    public function createFromPaste(string $text, int $userId): BulkJob
    {
        return $this->createFromParsed(
            $this->parser->parsePaste($text),
            $userId,
            'paste',
        );
    }

    public function createFromUpload(string $path, string $originalName, int $userId): BulkJob
    {
        return $this->createFromParsed(
            $this->parser->parseFile($path, $originalName),
            $userId,
            $originalName,
        );
    }

    public function cancel(BulkJob $job): BulkJob
    {
        if (in_array($job->status, ['completed', 'cancelled', 'failed'], true)) {
            return $job;
        }

        $queuedIds = DomainCheck::query()
            ->where('bulk_job_id', $job->id)
            ->where('status', 'queued')
            ->pluck('id')
            ->all();

        DomainCheck::query()
            ->whereIn('id', $queuedIds)
            ->update(['status' => 'cancelled']);

        $this->purgeQueuedJobs($queuedIds);

        $job->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
        ]);

        $this->refreshCounts($job);

        return $job->fresh();
    }

    public function refreshCounts(BulkJob $job): void
    {
        $checks = DomainCheck::query()
            ->where('bulk_job_id', $job->id)
            ->with('qualificationResult')
            ->get();

        $counts = $this->emptyCounts($checks->count());

        foreach ($checks as $check) {
            match ($check->status) {
                'queued' => $counts['queued']++,
                'processing' => $counts['processing']++,
                'completed' => $counts['completed']++,
                'failed_technical_check' => $counts['failed']++,
                'cancelled' => $counts['cancelled']++,
                default => null,
            };

            $verdict = $check->qualificationResult?->automated_status;
            if (is_string($verdict) && array_key_exists($verdict, $counts)) {
                $counts[$verdict]++;
            }
        }

        $status = $job->status;
        if ($status !== 'cancelled') {
            $pending = $counts['queued'] + $counts['processing'];
            $status = $pending > 0 ? 'processing' : ($checks->isEmpty() ? 'failed' : 'completed');
        }

        $job->update([
            'counts' => $counts,
            'status' => $status,
        ]);
    }

    /**
     * @param  list<int>  $domainCheckIds
     */
    private function purgeQueuedJobs(array $domainCheckIds): void
    {
        if ($domainCheckIds === []) {
            return;
        }

        $jobs = DB::table('jobs')->select(['id', 'payload'])->get();

        foreach ($jobs as $row) {
            $payload = (string) $row->payload;
            foreach ($domainCheckIds as $id) {
                if (
                    str_contains($payload, 'ProcessDomainCheckJob')
                    && (
                        str_contains($payload, '"domainCheckId";i:'.$id.';')
                        || str_contains($payload, '"domainCheckId":'.$id)
                        || preg_match('/domainCheckId";s:\d+:"'.$id.'"/', $payload) === 1
                    )
                ) {
                    DB::table('jobs')->where('id', $row->id)->delete();
                    break;
                }
            }
        }
    }

    /**
     * @return array<string, int>
     */
    private function emptyCounts(int $total): array
    {
        return [
            'total' => $total,
            'queued' => 0,
            'processing' => 0,
            'completed' => 0,
            'failed' => 0,
            'cancelled' => 0,
            'pass' => 0,
            'review' => 0,
            'fail' => 0,
            'error' => 0,
        ];
    }
}
