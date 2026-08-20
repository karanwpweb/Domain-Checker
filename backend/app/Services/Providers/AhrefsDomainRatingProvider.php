<?php

namespace App\Services\Providers;

use App\Services\Settings\ApiCredentialsService;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Uses Ahrefs' free public endpoint (GET /v3/public/domain-rating-free), confirmed
 * live against the account's API key — it needs no paid Site Explorer subscription,
 * which matters because the "DR API" key generated for this project (PLAN.md §11) is
 * scoped to "API v3 for public endpoints" only, not the full Ahrefs API.
 */
final class AhrefsDomainRatingProvider implements DomainRatingProvider
{
    private const ENDPOINT = 'https://api.ahrefs.com/v3/public/domain-rating-free';

    public function __construct(
        private readonly ?string $apiKey = null,
        private readonly ?ApiCredentialsService $credentials = null,
        private readonly int $timeoutSeconds = 10,
        private readonly int $retries = 3,
    ) {
    }

    public function getDomainRating(string $domain): DomainRatingResult
    {
        $key = $this->apiKey
            ?? $this->credentials?->ahrefsKey()
            ?? config('services.ahrefs.key');

        if (empty($key)) {
            return DomainRatingResult::failed('ahrefs_api_key_not_configured');
        }

        try {
            $response = Http::withToken($key)
                ->acceptJson()
                ->timeout($this->timeoutSeconds)
                ->retry($this->retries, 500, throw: false)
                ->get(self::ENDPOINT, ['target' => $domain]);
        } catch (Throwable) {
            return DomainRatingResult::failed('ahrefs_request_failed');
        }

        if ($response->unauthorized() || $response->forbidden()) {
            return DomainRatingResult::failed('ahrefs_unauthorized', $response->json());
        }

        if ($response->failed()) {
            return DomainRatingResult::failed('ahrefs_unavailable', $response->json());
        }

        $dr = $response->json('domain_rating.domain_rating');

        if (! is_numeric($dr)) {
            return DomainRatingResult::failed('ahrefs_unexpected_response', $response->json());
        }

        return DomainRatingResult::ok((int) round($dr), $response->json());
    }
}
