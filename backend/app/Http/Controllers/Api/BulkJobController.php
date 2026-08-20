<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\BulkJobResource;
use App\Models\BulkJob;
use App\Services\Bulk\BulkDomainParser;
use App\Services\Bulk\BulkJobService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BulkJobController extends Controller
{
    public function __construct(
        private readonly BulkJobService $bulkJobs,
        private readonly BulkDomainParser $parser,
    ) {
    }

    public function sample(): StreamedResponse
    {
        return response()->streamDownload(function () {
            echo "domain\n";
            echo "example.com\n";
            echo "wikipedia.org\n";
            echo "https://www.nytimes.com/\n";
        }, 'domain-checker-sample.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function index(Request $request)
    {
        $jobs = BulkJob::query()
            ->where('user_id', $request->user()->id)
            ->latest()
            ->paginate(25);

        return BulkJobResource::collection($jobs);
    }

    public function show(Request $request, BulkJob $bulkJob)
    {
        $this->authorizeBulkJob($request, $bulkJob);

        $this->bulkJobs->refreshCounts($bulkJob);
        $bulkJob->refresh();

        $checks = $bulkJob->domainChecks()
            ->with(['domain', 'contentAnalysis', 'metrics', 'qualificationResult', 'manualReview'])
            ->latest('id')
            ->paginate(50);

        return response()->json([
            'data' => (new BulkJobResource($bulkJob))->resolve(),
            'domain_checks' => [
                'data' => \App\Http\Resources\DomainCheckResource::collection($checks)->resolve(),
                'meta' => [
                    'current_page' => $checks->currentPage(),
                    'last_page' => $checks->lastPage(),
                    'total' => $checks->total(),
                ],
            ],
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'domains' => ['nullable', 'string'],
            'file' => ['nullable', 'file', 'max:5120', 'mimes:csv,txt,xlsx,xls'],
        ]);

        if (! $request->filled('domains') && ! $request->hasFile('file')) {
            throw ValidationException::withMessages([
                'domains' => ['Provide a domain list or upload a spreadsheet.'],
            ]);
        }

        try {
            if ($request->hasFile('file')) {
                $file = $request->file('file');
                $job = $this->bulkJobs->createFromUpload(
                    $file->getRealPath(),
                    $file->getClientOriginalName(),
                    $request->user()->id,
                );
            } else {
                $job = $this->bulkJobs->createFromPaste(
                    (string) $request->input('domains'),
                    $request->user()->id,
                );
            }
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'domains' => ['No valid domains found in the input.'],
            ]);
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'unsupported_file_type') {
                throw ValidationException::withMessages([
                    'file' => ['Upload a .csv or .xlsx file.'],
                ]);
            }

            throw ValidationException::withMessages([
                'file' => ['Could not read that file.'],
            ]);
        }

        return (new BulkJobResource($job))->response()->setStatusCode(202);
    }

    public function cancel(Request $request, BulkJob $bulkJob)
    {
        $this->authorizeBulkJob($request, $bulkJob);

        $job = $this->bulkJobs->cancel($bulkJob);

        return new BulkJobResource($job);
    }

    private function authorizeBulkJob(Request $request, BulkJob $bulkJob): void
    {
        $user = $request->user();
        if ($bulkJob->user_id === $user->id || $user->hasRole('Admin')) {
            return;
        }

        abort(403);
    }
}
