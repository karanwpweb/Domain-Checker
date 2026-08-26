<?php

namespace App\Providers;

use App\Services\ContentAnalysis\AnthropicContentClassifier;
use App\Services\ContentAnalysis\ContentClassifier;
use App\Services\Crawler\DomainCrawler;
use App\Services\Crawler\SiteSearchProbe;
use App\Services\Providers\AhrefsDomainRatingProvider;
use App\Services\Providers\DomainRatingProvider;
use App\Services\Providers\SemrushTrafficProvider;
use App\Services\Providers\TrafficProvider;
use App\Services\Settings\ApiCredentialsService;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(DomainRatingProvider::class, function ($app) {
            return new AhrefsDomainRatingProvider(
                credentials: $app->make(ApiCredentialsService::class),
            );
        });

        $this->app->bind(TrafficProvider::class, function ($app) {
            return new SemrushTrafficProvider(
                credentials: $app->make(ApiCredentialsService::class),
            );
        });

        $this->app->bind(ContentClassifier::class, function ($app) {
            return new AnthropicContentClassifier(
                credentials: $app->make(ApiCredentialsService::class),
            );
        });

        $this->app->bind(DomainCrawler::class, fn () => new DomainCrawler(
            maxPages: config('crawler.max_pages'),
            timeoutSeconds: config('crawler.timeout_seconds'),
            userAgent: config('crawler.user_agent'),
            policyPageSlugs: config('crawler.policy_page_slugs'),
            maxExcerptLength: config('crawler.max_excerpt_length'),
            searchProbe: new SiteSearchProbe(
                timeoutSeconds: config('crawler.timeout_seconds'),
                userAgent: config('crawler.user_agent'),
            ),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
