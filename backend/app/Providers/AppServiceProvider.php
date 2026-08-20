<?php

namespace App\Providers;

use App\Services\ContentAnalysis\ContentClassifier;
use App\Services\ContentAnalysis\OpenAiContentClassifier;
use App\Services\Crawler\DomainCrawler;
use App\Services\Providers\AhrefsDomainRatingProvider;
use App\Services\Providers\DomainRatingProvider;
use App\Services\Providers\SemrushTrafficProvider;
use App\Services\Providers\TrafficProvider;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(DomainRatingProvider::class, AhrefsDomainRatingProvider::class);
        $this->app->bind(TrafficProvider::class, SemrushTrafficProvider::class);
        $this->app->bind(ContentClassifier::class, OpenAiContentClassifier::class);

        $this->app->bind(DomainCrawler::class, fn () => new DomainCrawler(
            maxPages: config('crawler.max_pages'),
            timeoutSeconds: config('crawler.timeout_seconds'),
            userAgent: config('crawler.user_agent'),
            policyPageSlugs: config('crawler.policy_page_slugs'),
            maxExcerptLength: config('crawler.max_excerpt_length'),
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
