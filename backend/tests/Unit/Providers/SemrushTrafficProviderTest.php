<?php

namespace Tests\Unit\Providers;

use App\Services\Providers\SemrushTrafficProvider;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SemrushTrafficProviderTest extends TestCase
{
    public function test_us_traffic_parses_a_single_row_csv_response(): void
    {
        Http::fake([
            'api.semrush.com/*' => Http::response("Database;Organic Traffic\nus;10088", 200),
        ]);

        $result = (new SemrushTrafficProvider('fake-key'))->getUsTraffic('example.com');

        $this->assertTrue($result->success);
        $this->assertSame(10088, $result->traffic);

        Http::assertSent(fn ($request) => ($request['database'] ?? null) === 'us');
    }

    public function test_worldwide_traffic_sums_every_country_row(): void
    {
        Http::fake([
            'api.semrush.com/*' => Http::response("Database;Organic Traffic\nus;10088\nin;17099\nph;11956", 200),
        ]);

        $result = (new SemrushTrafficProvider('fake-key'))->getWorldwideTraffic('example.com');

        $this->assertTrue($result->success);
        $this->assertSame(10088 + 17099 + 11956, $result->traffic);

        Http::assertSent(fn ($request) => ! array_key_exists('database', $request->data()));
    }

    public function test_nothing_found_is_treated_as_zero_traffic_not_a_failure(): void
    {
        Http::fake([
            'api.semrush.com/*' => Http::response('ERROR 50 :: NOTHING FOUND', 200),
        ]);

        $result = (new SemrushTrafficProvider('fake-key'))->getUsTraffic('never-registered-example.com');

        $this->assertTrue($result->success);
        $this->assertSame(0, $result->traffic);
    }

    public function test_api_disabled_is_a_genuine_failure(): void
    {
        Http::fake([
            'api.semrush.com/*' => Http::response('ERROR 130 :: API DISABLED', 200),
        ]);

        $result = (new SemrushTrafficProvider('fake-key'))->getWorldwideTraffic('example.com');

        $this->assertFalse($result->success);
        $this->assertStringContainsString('API DISABLED', $result->errorReason);
    }

    public function test_missing_api_key_fails_without_making_a_request(): void
    {
        config(['services.semrush.key' => null]);
        Http::fake();

        $result = (new SemrushTrafficProvider)->getUsTraffic('example.com');

        $this->assertFalse($result->success);
        $this->assertSame('semrush_api_key_not_configured', $result->errorReason);
        Http::assertNothingSent();
    }
}
