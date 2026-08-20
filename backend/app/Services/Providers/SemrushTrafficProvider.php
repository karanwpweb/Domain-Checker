<?php

namespace App\Services\Providers;

use App\Services\Settings\ApiCredentialsService;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Semrush's classic Analytics API (type=domain_ranks) only ever returns ONE country's
 * traffic per call — there is no "worldwide" database value. Confirmed live (PLAN.md
 * §11): omitting the `database` parameter returns one CSV row per country Semrush has
 * *any* data for (~130 rows for a real domain), at roughly 10 API units per row. A
 * dedicated Traffic Analytics summary endpoint exists
 * (/analytics/ta/api/v3/summary) that would give a true worldwide total in one cheap
 * call, but it returned "API DISABLED" for this account — it needs a separate add-on
 * subscription this project doesn't have.
 *
 * So: getUsTraffic() is a single cheap query (~10 units). getWorldwideTraffic() sums
 * every country row and is expensive — callers must only invoke it when the
 * QualificationEngine actually needs it (DR below the minimum), never unconditionally.
 */
final class SemrushTrafficProvider implements TrafficProvider
{
    private const ENDPOINT = 'https://api.semrush.com/';

    private const NOTHING_FOUND_MARKER = 'NOTHING FOUND';

    public function __construct(
        private readonly ?string $apiKey = null,
        private readonly ?ApiCredentialsService $credentials = null,
        private readonly int $timeoutSeconds = 15,
        private readonly int $retries = 3,
    ) {
    }

    public function getUsTraffic(string $domain): TrafficResult
    {
        $response = $this->request($domain, database: 'us');

        if (! $response['success']) {
            return TrafficResult::failed($response['error'], $response['raw']);
        }

        if ($response['nothingFound']) {
            return TrafficResult::ok(0, $response['raw']);
        }

        $rows = $this->parseCsv($response['raw']);
        $traffic = (int) ($rows[0]['Organic Traffic'] ?? 0);

        return TrafficResult::ok($traffic, $response['raw']);
    }

    public function getWorldwideTraffic(string $domain): TrafficResult
    {
        $response = $this->request($domain, database: null);

        if (! $response['success']) {
            return TrafficResult::failed($response['error'], $response['raw']);
        }

        if ($response['nothingFound']) {
            return TrafficResult::ok(0, $response['raw']);
        }

        $rows = $this->parseCsv($response['raw']);
        $total = array_sum(array_map(
            fn (array $row) => (int) ($row['Organic Traffic'] ?? 0),
            $rows,
        ));

        return TrafficResult::ok($total, $response['raw']);
    }

    /**
     * @return array{success: bool, nothingFound: bool, error: ?string, raw: ?string}
     */
    private function request(string $domain, ?string $database): array
    {
        $key = $this->apiKey
            ?? $this->credentials?->semrushKey()
            ?? config('services.semrush.key');

        if (empty($key)) {
            return ['success' => false, 'nothingFound' => false, 'error' => 'semrush_api_key_not_configured', 'raw' => null];
        }

        $params = [
            'type' => 'domain_ranks',
            'key' => $key,
            'domain' => $domain,
            'export_columns' => 'Db,Ot',
        ];

        if ($database !== null) {
            $params['database'] = $database;
        }

        try {
            $response = Http::timeout($this->timeoutSeconds)
                ->retry($this->retries, 500, throw: false)
                ->get(self::ENDPOINT, $params);
        } catch (Throwable) {
            return ['success' => false, 'nothingFound' => false, 'error' => 'semrush_request_failed', 'raw' => null];
        }

        if ($response->failed()) {
            return ['success' => false, 'nothingFound' => false, 'error' => 'semrush_unavailable', 'raw' => $response->body()];
        }

        $body = trim($response->body());

        if (str_starts_with($body, 'ERROR')) {
            if (str_contains($body, self::NOTHING_FOUND_MARKER)) {
                return ['success' => true, 'nothingFound' => true, 'error' => null, 'raw' => $body];
            }

            return ['success' => false, 'nothingFound' => false, 'error' => 'semrush_error:'.$body, 'raw' => $body];
        }

        return ['success' => true, 'nothingFound' => false, 'error' => null, 'raw' => $body];
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function parseCsv(string $body): array
    {
        $lines = array_filter(explode("\n", trim($body)));

        if (count($lines) < 2) {
            return [];
        }

        $header = str_getcsv(array_shift($lines), ';');
        $rows = [];

        foreach ($lines as $line) {
            $values = str_getcsv($line, ';');
            $rows[] = array_combine($header, $values);
        }

        return $rows;
    }
}
