<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\DomainCheckResource;
use App\Jobs\ProcessDomainCheckJob;
use App\Models\DomainCheck;
use App\Services\Orchestration\DomainCheckOrchestrator;
use Illuminate\Http\Request;

class DomainCheckController extends Controller
{
    private const RELATIONS = ['domain', 'contentAnalysis', 'metrics', 'qualificationResult', 'manualReview'];

    public function __construct(private readonly DomainCheckOrchestrator $orchestrator)
    {
    }

    /**
     * spec §14 steps 1-4: validate, enqueue, hand back immediately. The crawl can take
     * many seconds, so this never runs the check inline — see
     * DomainCheckOrchestrator's docblock for why.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'domain' => ['required', 'string', 'max:2048'],
        ]);

        $check = $this->orchestrator->enqueue($validated['domain'], $request->user()?->id);

        ProcessDomainCheckJob::dispatch($check->id);

        return DomainCheckResource::make($check)->response()->setStatusCode(202);
    }

    public function show(DomainCheck $domainCheck)
    {
        return DomainCheckResource::make($domainCheck->load(self::RELATIONS));
    }

    /**
     * spec §6 "History" — filterable by verdict/domain/date.
     */
    public function index(Request $request)
    {
        $query = DomainCheck::query()
            ->with(self::RELATIONS)
            ->latest('submitted_at');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($verdict = $request->query('verdict')) {
            $query->whereHas('qualificationResult', fn ($q) => $q->where('automated_status', $verdict));
        }

        return DomainCheckResource::collection($query->paginate(25));
    }
}
