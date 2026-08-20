<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\DomainCheckResource;
use App\Models\DomainCheck;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * spec §13: manual review queue. The human decision is stored alongside, never over,
 * the automated result — DomainCheck/QualificationResult are untouched by this action.
 */
class ManualReviewController extends Controller
{
    public function index(Request $request)
    {
        $query = DomainCheck::query()
            ->with(['domain', 'contentAnalysis', 'metrics', 'qualificationResult', 'manualReview'])
            ->whereHas('qualificationResult', fn ($q) => $q->where('automated_status', 'review'))
            ->whereDoesntHave('manualReview')
            ->latest('submitted_at');

        return DomainCheckResource::collection($query->paginate(25));
    }

    public function store(Request $request, DomainCheck $domainCheck)
    {
        if ($domainCheck->qualificationResult?->automated_status !== 'review') {
            throw ValidationException::withMessages([
                'domain_check' => ['This check is not in REVIEW status.'],
            ]);
        }

        $validated = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $domainCheck->manualReview()->updateOrCreate(
            ['domain_check_id' => $domainCheck->id],
            [
                'reviewer_id' => $request->user()->id,
                'decision' => $validated['decision'],
                'notes' => $validated['notes'] ?? null,
                'reviewed_at' => now(),
            ],
        );

        return DomainCheckResource::make($domainCheck->fresh(['domain', 'contentAnalysis', 'metrics', 'qualificationResult', 'manualReview']));
    }
}
