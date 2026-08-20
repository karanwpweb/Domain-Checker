<?php

namespace App\Services\Providers;

/**
 * Split into two methods deliberately (PLAN.md §11 cost note): US traffic is cheap
 * to fetch on its own, worldwide traffic is not — summing every country Semrush has
 * data for costs roughly 10 API units per country (~1,000+ units for one domain).
 * Callers should only invoke getWorldwideTraffic() when the qualification engine
 * actually needs it, i.e. when DR is below the configured minimum.
 */
interface TrafficProvider
{
    public function getUsTraffic(string $domain): TrafficResult;

    public function getWorldwideTraffic(string $domain): TrafficResult;
}
