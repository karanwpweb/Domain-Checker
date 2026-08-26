<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Shape matches the Result screen fields in task(20260819-055811).md §12: header,
 * restricted-content section, metrics section, decision explanation.
 */
class DomainCheckResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'domain' => $this->whenLoaded('domain', fn () => $this->domain?->normalized_domain),
            'raw_input' => $this->raw_input,
            'bulk_job_id' => $this->bulk_job_id,
            'status' => $this->status,
            'submitted_at' => $this->submitted_at,
            'content_analysis' => $this->whenLoaded('contentAnalysis', fn () => $this->contentAnalysis ? [
                'status' => $this->contentAnalysis->status,
                'category' => $this->contentAnalysis->category,
                'confidence' => $this->contentAnalysis->confidence,
                'reason' => $this->contentAnalysis->reason,
                'evidence_refs' => $this->contentAnalysis->evidence_refs,
                'sitemap_urls_seen' => $this->contentAnalysis->sitemap_urls_seen,
                'article_pages_read' => $this->contentAnalysis->article_pages_read,
                'niche' => $this->contentAnalysis->niche,
                'niche_category' => $this->contentAnalysis->niche_category,
                'niche_confidence' => $this->contentAnalysis->niche_confidence,
                'niche_reason' => $this->contentAnalysis->niche_reason,
                'is_multi_topic' => (bool) $this->contentAnalysis->is_multi_topic,
                'multi_topic_reason' => $this->contentAnalysis->multi_topic_reason,
                'analysis_source' => $this->contentAnalysis->analysis_source,
                'classifier_error' => $this->contentAnalysis->classifier_error,
            ] : null),
            'metrics' => $this->whenLoaded('metrics', fn () => $this->metrics ? [
                'dr' => $this->metrics->dr,
                'dr_source' => $this->metrics->dr_source,
                'worldwide_traffic' => $this->metrics->worldwide_traffic,
                'us_traffic' => $this->metrics->us_traffic,
                'us_share' => $this->metrics->us_share,
                'provider_status' => $this->metrics->provider_status,
                'errors' => $this->metrics->errors,
            ] : null),
            'qualification' => $this->whenLoaded('qualificationResult', fn () => $this->qualificationResult ? [
                'automated_status' => $this->qualificationResult->automated_status,
                'reason' => $this->qualificationResult->reason,
                'exception_triggered' => $this->qualificationResult->exception_triggered,
                'thresholds_used' => $this->qualificationResult->thresholds_used,
                'ruleset_version' => $this->qualificationResult->ruleset_version,
            ] : null),
            'manual_review' => $this->whenLoaded('manualReview', fn () => $this->manualReview ? [
                'decision' => $this->manualReview->decision,
                'notes' => $this->manualReview->notes,
                'reviewer_id' => $this->manualReview->reviewer_id,
                'reviewed_at' => $this->manualReview->reviewed_at,
            ] : null),
        ];
    }
}
