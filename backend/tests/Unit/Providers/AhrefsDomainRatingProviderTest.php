<?php

namespace Tests\Unit\Providers;

use App\Services\Providers\AhrefsDomainRatingProvider;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AhrefsDomainRatingProviderTest extends TestCase
{
    public function test_parses_domain_rating_from_a_successful_response(): void
    {
        Http::fake([
            'api.ahrefs.com/*' => Http::response([
                'domain_rating' => ['domain_rating' => 94.0, 'license' => 'http://ahrefs.com/legal/domain-rating-license'],
            ], 200),
        ]);

        $result = (new AhrefsDomainRatingProvider('fake-key'))->getDomainRating('example.com');

        $this->assertTrue($result->success);
        $this->assertSame(94, $result->dr);
    }

    public function test_rounds_a_fractional_domain_rating(): void
    {
        Http::fake([
            'api.ahrefs.com/*' => Http::response(['domain_rating' => ['domain_rating' => 67.6]], 200),
        ]);

        $result = (new AhrefsDomainRatingProvider('fake-key'))->getDomainRating('example.com');

        $this->assertSame(68, $result->dr);
    }

    public function test_unauthorized_response_fails_without_retry_confusion(): void
    {
        Http::fake([
            'api.ahrefs.com/*' => Http::response(['Error', 'Unauthorized'], 401),
        ]);

        $result = (new AhrefsDomainRatingProvider('bad-key', retries: 1))->getDomainRating('example.com');

        $this->assertFalse($result->success);
        $this->assertSame('ahrefs_unauthorized', $result->errorReason);
    }

    public function test_missing_api_key_fails_without_making_a_request(): void
    {
        config(['services.ahrefs.key' => null]);
        Http::fake();

        $result = (new AhrefsDomainRatingProvider)->getDomainRating('example.com');

        $this->assertFalse($result->success);
        $this->assertSame('ahrefs_api_key_not_configured', $result->errorReason);
        Http::assertNothingSent();
    }
}
