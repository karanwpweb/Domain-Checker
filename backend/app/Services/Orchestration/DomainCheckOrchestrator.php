<?php

namespace App\Services\Orchestration;

use App\Models\Domain;
use App\Models\DomainCheck;
use App\Services\ContentAnalysis\CategoryRulesRepository;
use App\Services\ContentAnalysis\ContentAnalysisPipeline;
use App\Services\Crawler\DomainCrawler;
use App\Services\Normalization\DomainNormalizer;
use App\Services\Providers\DomainRatingProvider;
use App\Services\Providers\TrafficProvider;
use App\Services\Qualification\ContentStatus;
use App\Services\Qualification\QualificationEngine;
use App\Services\Qualification\QualificationInput;
use App\Services\Qualification\QualificationThresholds;
use App\Services\Qualification\Verdict;
use App\Services\Settings\SettingsRepository;

/**
 * Ties every pure service together in the order fixed by PLAN.md §2/§0:
 * normalize -> crawl -> classify content -> (stop here if FOUND) -> fetch DR ->
 * fetch US traffic -> (fetch worldwide only if DR < dr_min) -> qualify -> persist.
 *
 * This is the one layer allowed to do I/O and touch Eloquent — every service it calls
 * is a pure function, kept that way deliberately so the rule logic stays testable
 * without a database, an HTTP call, or a live crawl.
 *
 * Split into enqueue()/process() rather than one synchronous method: a crawl can take
 * many seconds (homepage + several policy pages, each with its own timeout), which is
 * unsafe to run inline inside an HTTP request. The API controller calls enqueue() and
 * returns immediately with a "queued" DomainCheck; ProcessDomainCheckJob calls process()
 * on the worker (matches the QUEUE box in PLAN.md §4's architecture diagram). run() is a
 * synchronous convenience wrapper for tests and CLI use only — never call it from a
 * request handler.
 */
final class DomainCheckOrchestrator
{
    public function __construct(
        private readonly DomainNormalizer $normalizer,
        private readonly DomainCrawler $crawler,
        private readonly ContentAnalysisPipeline $contentPipeline,
        private readonly CategoryRulesRepository $categoryRules,
        private readonly DomainRatingProvider $ratingProvider,
        private readonly TrafficProvider $trafficProvider,
        private readonly QualificationEngine $qualificationEngine,
        private readonly SettingsRepository $settings,
    ) {
    }

    public function enqueue(string $rawInput, ?int $userId = null, ?int $bulkJobId = null): DomainCheck
    {
        return DomainCheck::create([
            'domain_id' => null,
            'raw_input' => $rawInput,
            'user_id' => $userId,
            'bulk_job_id' => $bulkJobId,
            'status' => 'queued',
        ]);
    }

    public function process(DomainCheck $check): DomainCheck
    {
        $check->update(['status' => 'processing']);

        $normalization = $this->normalizer->normalize($check->raw_input);

        if (! $normalization->success) {
            return $this->finishAsInvalid($check, $normalization->errorReason);
        }

        $domain = Domain::query()->firstOrCreate(['normalized_domain' => $normalization->domain]);
        $check->update(['domain_id' => $domain->id]);

        $crawl = $this->crawler->crawl($domain->normalized_domain);

        $contentResult = $this->contentPipeline->analyze(
            $domain->normalized_domain,
            $crawl,
            $this->categoryRules->enabledCategories(),
        );

        $check->contentAnalysis()->create([
            'category' => $contentResult->category,
            'status' => $contentResult->status->value,
            'confidence' => $contentResult->confidence,
            'reason' => $contentResult->reason,
            'evidence_refs' => $contentResult->evidenceRefs,
            'niche' => $contentResult->niche,
            'niche_confidence' => $contentResult->nicheConfidence,
            'niche_reason' => $contentResult->nicheReason,
            'analysis_source' => $contentResult->analysisSource,
            'classifier_error' => $contentResult->classifierError,
            'niche_category' => $contentResult->nicheCategory,
            'is_multi_topic' => $contentResult->isMultiTopic,
            'multi_topic_reason' => $contentResult->multiTopicReason,
        ]);

        $thresholds = $this->settings->qualificationThresholds();

        // Both of these are content-grounds rejections, so they short-circuit before any
        // paid DR/traffic call — same reasoning as PLAN.md §0 fix #1.
        $rejectedOnContent = $contentResult->status === ContentStatus::Found
            || ($thresholds->rejectMultiTopic && $contentResult->isMultiTopic);

        if ($rejectedOnContent) {
            $qualificationInput = new QualificationInput(
                contentStatus: $contentResult->status,
                contentCategory: $contentResult->category,
                contentReason: $contentResult->reason,
                nicheCategory: $contentResult->nicheCategory,
                isMultiTopic: $contentResult->isMultiTopic,
            );
        } else {
            $qualificationInput = $this->fetchMetricsAndBuildInput(
                $check,
                $domain,
                $contentResult->status,
                $contentResult->category,
                $thresholds,
                $contentResult->nicheCategory,
                $contentResult->isMultiTopic,
                $contentResult->reason,
            );
        }

        $result = $this->qualificationEngine->evaluate($qualificationInput, $thresholds);

        $check->qualificationResult()->create([
            'ruleset_version' => md5(json_encode($thresholds->toArray())),
            'automated_status' => $result->verdict->value,
            'reason' => $result->reason,
            'exception_triggered' => $result->exceptionTriggered,
            'thresholds_used' => $result->thresholdsUsed,
        ]);

        $check->update(['status' => 'completed']);

        return $check->fresh(['domain', 'contentAnalysis', 'metrics', 'qualificationResult']);
    }

    /**
     * Synchronous convenience wrapper — tests and CLI only, never a request handler.
     */
    public function run(string $rawInput, ?int $userId = null, ?int $bulkJobId = null): DomainCheck
    {
        return $this->process($this->enqueue($rawInput, $userId, $bulkJobId));
    }

    private function fetchMetricsAndBuildInput(
        DomainCheck $check,
        Domain $domain,
        ContentStatus $contentStatus,
        ?string $category,
        QualificationThresholds $thresholds,
        ?string $nicheCategory = null,
        bool $isMultiTopic = false,
        ?string $contentReason = null,
    ): QualificationInput {
        $drResult = $this->ratingProvider->getDomainRating($domain->normalized_domain);
        $usResult = $this->trafficProvider->getUsTraffic($domain->normalized_domain);

        $dr = $drResult->success ? $drResult->dr : null;
        $usTraffic = $usResult->success ? $usResult->traffic : null;

        // Cost optimization (PLAN.md §0 fix #3): worldwide traffic is only fetched when
        // the low-DR exception is the one thing that could still change the verdict —
        // it is the only branch that reads it, and it costs ~1,220 Semrush units against
        // ~10 for the US query.
        //
        // The approved-niche rule (fix #5) resolves *before* that exception, so a domain
        // it already passes must not trigger the expensive fetch.
        $approvedNicheWouldPass = $thresholds->approvedNicheEnabled
            && $nicheCategory !== null
            && in_array($nicheCategory, $thresholds->approvedNicheCategories, true)
            && $dr !== null && $dr >= $thresholds->approvedNicheDrMin
            && $usTraffic !== null && $usTraffic >= $thresholds->usTrafficMin;

        $worldwideTraffic = null;
        $worldwideResult = null;
        if ($dr !== null && $dr < $thresholds->drMin && ! $approvedNicheWouldPass) {
            $worldwideResult = $this->trafficProvider->getWorldwideTraffic($domain->normalized_domain);
            $worldwideTraffic = $worldwideResult->success ? $worldwideResult->traffic : null;
        }

        $check->metrics()->create([
            'dr' => $dr,
            'dr_source' => 'ahrefs',
            'dr_fetched_at' => now(),
            'worldwide_traffic' => $worldwideTraffic,
            'us_traffic' => $usTraffic,
            'us_share' => ($worldwideTraffic !== null && $worldwideTraffic > 0 && $usTraffic !== null)
                ? $usTraffic / $worldwideTraffic
                : null,
            'provider_status' => [
                'dr' => $drResult->success ? 'ok' : $drResult->errorReason,
                'us_traffic' => $usResult->success ? 'ok' : $usResult->errorReason,
                'worldwide_traffic' => $worldwideResult === null ? 'not_fetched' : ($worldwideResult->success ? 'ok' : $worldwideResult->errorReason),
            ],
            'errors' => array_filter([
                $drResult->success ? null : "dr: {$drResult->errorReason}",
                $usResult->success ? null : "us_traffic: {$usResult->errorReason}",
                $worldwideResult !== null && ! $worldwideResult->success ? "worldwide_traffic: {$worldwideResult->errorReason}" : null,
            ]),
        ]);

        return new QualificationInput(
            contentStatus: $contentStatus,
            contentCategory: $category,
            dr: $dr,
            worldwideTraffic: $worldwideTraffic,
            usTraffic: $usTraffic,
            contentReason: $contentReason,
            nicheCategory: $nicheCategory,
            isMultiTopic: $isMultiTopic,
        );
    }

    private function finishAsInvalid(DomainCheck $check, string $reason): DomainCheck
    {
        $check->qualificationResult()->create([
            'ruleset_version' => 'n/a',
            'automated_status' => Verdict::Error->value,
            'reason' => $reason,
            'exception_triggered' => false,
            'thresholds_used' => [],
        ]);

        $check->update(['status' => 'completed']);

        return $check->fresh(['qualificationResult']);
    }
}
