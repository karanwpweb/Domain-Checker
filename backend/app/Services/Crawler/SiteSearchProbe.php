<?php

namespace App\Services\Crawler;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler as HtmlParser;
use Throwable;

/**
 * Asks the site's own search engine for each restricted term, the way a reviewer would
 * type `site:example.com casino` into Google.
 *
 * This exists because sitemap scanning reads URLs, and a restricted article does not
 * have to announce itself in its slug. techguide.com.au has 48,992 sitemap URLs and
 * exactly zero containing "casino", yet a search engine finds casino coverage on it
 * immediately — the word is in the headline and the body, not the path. Crawling 48,992
 * pages to find that is not viable; asking the site's search box is one request.
 *
 * A hit here is a candidate, never a verdict. Searching a news site for "casino" also
 * returns its reporting *on* casinos, so the URLs found are handed back for their page
 * bodies to be read and adjudicated by the usual cascade.
 */
final class SiteSearchProbe
{
    /** Search queries to send. Two per category keeps a full sweep to ~one wave. */
    private const MAX_TERMS = 12;

    /**
     * A query no site can legitimately match, used to learn what a results page looks
     * like when it has no results. Every link on that page — nav, sidebar, footer,
     * "popular posts" — is chrome, so anything a real query adds is a result.
     *
     * This control is what makes the probe theme-agnostic. Requiring the term to appear
     * in a result's URL or headline seemed reasonable and was quietly useless:
     * techguide.com.au reports "Search Results: casino (19)" and not one of those 19
     * headlines contains the word. The site's search engine already did the matching;
     * second-guessing it threw away every hit.
     */
    private const CONTROL_QUERY = 'zxqvwmkjrp';

    /** Result links kept per query — enough to show volume, not enough to be a crawl. */
    private const MAX_HITS_PER_TERM = 12;

    /** Simultaneous search requests, matching the crawler's politeness elsewhere. */
    private const CONCURRENCY = 6;

    /**
     * WordPress answers /?s=term. The others cover the common non-WP publishers; they
     * are only tried when the WordPress form found nothing and the site isn't WordPress,
     * so the usual case costs one wave.
     */
    private const WORDPRESS_QUERY = '/?s=';

    private const ALTERNATE_QUERIES = ['/search?q=', '/search/?q=', '/?q='];

    public function __construct(
        private readonly int $timeoutSeconds = 10,
        private readonly string $userAgent = 'DomainCheckerBot/1.0',
    ) {
    }

    /**
     * @param  string[]  $terms  restricted terms to search for
     * @return array<string, string[]>  term => matching result URLs
     */
    public function probe(string $baseUrl, array $terms, bool $looksLikeWordPress): array
    {
        $terms = array_slice(array_values(array_unique(array_filter(
            array_map(fn (string $t) => trim(mb_strtolower($t)), $terms),
        ))), 0, self::MAX_TERMS);

        if ($terms === []) {
            return [];
        }

        $hits = $this->search($baseUrl, self::WORDPRESS_QUERY, $terms);

        if ($hits !== [] || $looksLikeWordPress) {
            return $hits;
        }

        foreach (self::ALTERNATE_QUERIES as $query) {
            $hits = $this->search($baseUrl, $query, $terms);
            if ($hits !== []) {
                return $hits;
            }
        }

        return [];
    }

    /**
     * @param  string[]  $terms
     * @return array<string, string[]>
     */
    private function search(string $baseUrl, string $queryPath, array $terms): array
    {
        $host = $this->registrableHost($baseUrl);
        if ($host === null) {
            return [];
        }

        $responses = $this->fetchAll($baseUrl, $queryPath, [self::CONTROL_QUERY, ...$terms]);

        $control = $responses[self::CONTROL_QUERY] ?? null;

        // Without a control page there is nothing to subtract, so every link on a results
        // page would look like a result. Better to report nothing than to report chrome.
        if (! $control instanceof Response || $control->status() >= 400) {
            return [];
        }

        $chrome = $this->linksOn($control->body(), $baseUrl, $host);
        $hits = [];

        foreach ($terms as $term) {
            $response = $responses[$term] ?? null;

            if (! $response instanceof Response || $response->status() >= 400) {
                continue;
            }

            $links = $this->linksOn($response->body(), $baseUrl, $host);
            $results = [];

            // Links the term's page has and the empty page does not. Ordered so anything
            // naming the term outright comes first — those are certainly results, and get
            // the page budget ahead of the merely-plausible.
            $pattern = '/\b'.preg_quote($term, '/').'\b/iu';

            foreach ([true, false] as $namesTerm) {
                foreach ($links as $url => $anchor) {
                    if (isset($chrome[$url]) || isset($results[$url])) {
                        continue;
                    }

                    $slug = (string) preg_replace('#[/\-_.]+#', ' ', (string) parse_url($url, PHP_URL_PATH));
                    $matches = preg_match($pattern, $slug.' '.$anchor) === 1;

                    if ($matches !== $namesTerm) {
                        continue;
                    }

                    $results[$url] = true;

                    if (count($results) >= self::MAX_HITS_PER_TERM) {
                        break 2;
                    }
                }
            }

            if ($results !== []) {
                $hits[$term] = array_keys($results);
            }
        }

        return $hits;
    }

    /**
     * @param  string[]  $queries
     * @return array<string, mixed>
     */
    private function fetchAll(string $baseUrl, string $queryPath, array $queries): array
    {
        $responses = [];

        foreach (array_chunk($queries, self::CONCURRENCY) as $chunk) {
            try {
                $responses += Http::pool(fn (Pool $pool) => array_map(
                    fn (string $query) => $pool->as($query)
                        ->withUserAgent($this->userAgent)
                        ->timeout($this->timeoutSeconds)
                        ->withOptions(['allow_redirects' => ['max' => 3]])
                        ->get($baseUrl.$queryPath.rawurlencode($query)),
                    $chunk,
                ));
            } catch (Throwable) {
                // A search endpoint that cannot be reached simply yields no candidates.
            }
        }

        return $responses;
    }

    /**
     * Host without a leading "www.", so that a bare-domain check still recognises the
     * www-canonical URLs the site links to. techguide.com.au redirects to www and every
     * one of its result links was being discarded as off-site.
     */
    private function registrableHost(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return null;
        }

        return preg_replace('/^www\./i', '', mb_strtolower($host));
    }

    /**
     * Every on-site content link on a page, as url => anchor text.
     *
     * @return array<string, string>
     */
    private function linksOn(string $html, string $baseUrl, string $host): array
    {
        try {
            $parser = new HtmlParser($html, $baseUrl);
        } catch (Throwable) {
            return [];
        }

        $links = [];

        foreach ($parser->filter('a') as $node) {
            $href = trim((string) $node->getAttribute('href'));

            if ($href === '' || str_starts_with($href, '#')) {
                continue;
            }

            $absolute = $this->absolutize($href, $baseUrl);

            if ($absolute === null || $this->registrableHost($absolute) !== $host) {
                continue;
            }

            // The results page links back to itself in pagination and "refine" widgets;
            // those echo the query and would otherwise look like results.
            if ($this->isSearchUrl($absolute) || $this->isNotAnArticle($absolute)) {
                continue;
            }

            $url = rtrim($absolute, '/');
            $links[$url] = trim((string) $node->textContent);
        }

        return $links;
    }

    /**
     * Drops links that are the same page again or plainly not content.
     *
     * WordPress themes hang a "#respond" comment-form link off every result, which
     * resolves to the article already in the list and was spending half the page budget
     * fetching duplicates. Author archives and feeds are equally uninteresting; category
     * archives are deliberately kept, because a "/cryptocurrency/" section is some of the
     * strongest evidence there is.
     */
    private function isNotAnArticle(string $url): bool
    {
        $path = mb_strtolower((string) parse_url($url, PHP_URL_PATH));

        foreach ([
            '/author/', '/feed', '/wp-login', '/wp-admin', '/comment-page-',
            // Cloudflare's bot-management endpoints appear in the markup of every page it
            // fronts, and differ per request — so they survive the control diff and would
            // spend real page fetches on nothing.
            '/cdn-cgi/',
        ] as $marker) {
            if (str_contains($path, $marker)) {
                return true;
            }
        }

        return false;
    }

    private function isSearchUrl(string $url): bool
    {
        $query = (string) parse_url($url, PHP_URL_QUERY);
        $path = mb_strtolower((string) parse_url($url, PHP_URL_PATH));

        return str_contains($path, '/search')
            || preg_match('/(^|&)(s|q|search)=/i', $query) === 1;
    }

    private function absolutize(string $href, string $baseUrl): ?string
    {
        // A fragment is the same page under a different anchor, so it is dropped before
        // anything else — otherwise every "#respond" comment link counts as a new result.
        $href = (string) preg_replace('/#.*$/', '', $href);

        if ($href === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $href) === 1) {
            return $href;
        }

        if (str_starts_with($href, '//')) {
            return 'https:'.$href;
        }

        if (str_starts_with($href, '/')) {
            return rtrim($baseUrl, '/').$href;
        }

        // Anything else (mailto:, javascript:, tel:, relative) is not a result link
        // worth resolving here.
        return preg_match('#^[a-z]+:#i', $href) === 1 ? null : rtrim($baseUrl, '/').'/'.$href;
    }
}
