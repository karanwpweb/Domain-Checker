<?php

namespace Tests\Unit\Crawler;

use App\Services\Crawler\SiteSearchProbe;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SiteSearchProbeTest extends TestCase
{
    /** A results page: site chrome plus whatever the search matched. */
    private function resultsPage(string $term, array $articles): string
    {
        $links = '';
        foreach ($articles as $href => $title) {
            $links .= "<article><a href=\"{$href}\">{$title}</a></article>";
        }

        return <<<HTML
        <html><body>
          <nav><a href="/">Home</a><a href="/about/">About</a></nav>
          <h1>Search results for "{$term}"</h1>
          {$links}
          <aside><a href="/popular/laptop-review/">Best laptops of the year</a></aside>
          <a href="/?s={$term}&paged=2">Next page</a>
        </body></html>
        HTML;
    }

    /**
     * The case that forced this design. techguide.com.au reports "Search Results: casino
     * (19)" and not one of those 19 headlines or URLs contains the word — it is in the
     * body copy. The site's own engine already matched them, so the probe trusts it and
     * subtracts the chrome instead of re-matching the term.
     */
    public function test_results_are_found_even_when_neither_url_nor_headline_names_the_term(): void
    {
        Http::fake([
            '*s=zxqvwmkjrp*' => Http::response($this->resultsPage('zxqvwmkjrp', [])),
            '*s=casino*' => Http::response($this->resultsPage('casino', [
                '/2024/11/07/vegas-trip-report/' => 'A weekend in Las Vegas',
            ])),
        ]);

        $hits = (new SiteSearchProbe)->probe('https://example.com', ['casino'], true);

        $this->assertSame(
            ['casino' => ['https://example.com/2024/11/07/vegas-trip-report']],
            $hits,
        );
    }

    public function test_chrome_shared_with_the_empty_results_page_is_never_a_result(): void
    {
        Http::fake(['*' => Http::response($this->resultsPage('casino', []))]);

        // Nav, sidebar and pagination appear on the control page too, so nothing is left.
        $this->assertSame([], (new SiteSearchProbe)->probe('https://example.com', ['casino'], true));
    }

    public function test_results_naming_the_term_are_offered_before_the_rest(): void
    {
        Http::fake([
            '*s=zxqvwmkjrp*' => Http::response($this->resultsPage('zxqvwmkjrp', [])),
            '*s=casino*' => Http::response($this->resultsPage('casino', [
                '/news/a-quiet-weekend/' => 'A quiet weekend',
                '/news/casino-licence-granted/' => 'Licence granted',
            ])),
        ]);

        $hits = (new SiteSearchProbe)->probe('https://example.com', ['casino'], true);

        $this->assertSame([
            'https://example.com/news/casino-licence-granted',
            'https://example.com/news/a-quiet-weekend',
        ], $hits['casino']);
    }

    /**
     * techguide.com.au redirects to www, so its result links are www-canonical while the
     * checked domain is bare. Comparing hosts literally discarded every hit.
     */
    public function test_www_and_bare_hosts_are_treated_as_the_same_site(): void
    {
        Http::fake([
            '*s=zxqvwmkjrp*' => Http::response('<nav><a href="https://www.example.com/">Home</a></nav>'),
            '*s=casino*' => Http::response(
                '<nav><a href="https://www.example.com/">Home</a></nav>'
                .'<a href="https://www.example.com/news/vegas/">Vegas diary</a>',
            ),
        ]);

        $hits = (new SiteSearchProbe)->probe('https://example.com', ['casino'], true);

        $this->assertSame(['casino' => ['https://www.example.com/news/vegas']], $hits);
    }

    public function test_offsite_links_are_ignored(): void
    {
        Http::fake([
            '*s=zxqvwmkjrp*' => Http::response('<html><body>No results</body></html>'),
            '*' => Http::response('<a href="https://ads.partner.com/casino-affiliate/">Casino offers</a>'),
        ]);

        $this->assertSame([], (new SiteSearchProbe)->probe('https://example.com', ['casino'], true));
    }

    public function test_non_wordpress_sites_fall_back_to_other_search_paths(): void
    {
        Http::fake([
            '*?s=*' => Http::response('', 404),
            '*search?q=zxqvwmkjrp*' => Http::response($this->resultsPage('zxqvwmkjrp', [])),
            '*search?q=casino*' => Http::response($this->resultsPage('casino', [
                '/news/casino-licence-granted/' => 'Licence granted',
            ])),
        ]);

        $hits = (new SiteSearchProbe)->probe('https://example.com', ['casino'], false);

        $this->assertSame(['casino' => ['https://example.com/news/casino-licence-granted']], $hits);
    }

    public function test_a_wordpress_site_is_not_probed_on_other_paths(): void
    {
        Http::fake(['*' => Http::response('<html><body>Nothing found</body></html>')]);

        $this->assertSame([], (new SiteSearchProbe)->probe('https://example.com', ['casino'], true));

        // One control plus one query — not four endpoints' worth: the WordPress form
        // answered, it simply matched nothing.
        Http::assertSentCount(2);
    }

    public function test_no_candidates_are_reported_when_the_control_query_fails(): void
    {
        Http::fake([
            '*s=zxqvwmkjrp*' => Http::response('', 500),
            '*' => Http::response($this->resultsPage('casino', [
                '/news/casino-licence-granted/' => 'Licence granted',
            ])),
        ]);

        // With nothing to subtract, every link would look like a result. Reporting
        // nothing beats reporting the navigation bar.
        $this->assertSame([], (new SiteSearchProbe)->probe('https://example.com', ['casino'], true));
    }

    public function test_an_unreachable_search_endpoint_yields_no_candidates(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $this->assertSame([], (new SiteSearchProbe)->probe('https://example.com', ['casino'], true));
    }
}
