<?php

namespace App\Services\Crawler;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler as HtmlParser;
use Throwable;

/**
 * Fetches a bounded set of pages for restricted-content evidence (spec §17). Does NOT
 * follow arbitrary links to arbitrary depth — instead it fetches the homepage plus a
 * fixed list of well-known policy-page slugs (config/crawler.php) directly, which is
 * cheaper and more reliable than trying to discover them by parsing arbitrary site
 * navigation. Sitemap URLs are recorded as evidence by their slug text only (no extra
 * fetch per URL) so a category name in a URL (e.g. /category/casino/) is still visible
 * to the keyword detector without crawling every listed page.
 */
final class DomainCrawler
{
    /** Sitemap URL text is scanned by the keyword layer at no HTTP cost — see discoverSitemapUrls(). */
    private const MAX_SITEMAP_URLS = 60000;

    /**
     * Child sitemaps are real HTTP requests, but they are fetched concurrently and a
     * large publisher legitimately splits into dozens — ccr-mag.com has 43, and reading
     * only the first 10 would have missed most of its 25 casino articles.
     */
    private const MAX_CHILD_SITEMAPS = 80;

    /**
     * Sitemaps get their own, far longer timeout than HTML pages. A page that takes 10s
     * is broken; a 1 MB sitemap legitimately takes 20s+. businessabc.net's posts.xml is
     * 1 MB and takes 21.6s — under the page timeout it was dropped silently, hiding 57
     * casino articles behind a PASS.
     */
    private const SITEMAP_TIMEOUT_SECONDS = 60;

    /** Simultaneous sitemap requests per host — polite enough not to be throttled. */
    private const SITEMAP_CONCURRENCY = 8;

    /**
     * Article pages whose body text is read after the site's own search surfaces them.
     *
     * These are the only pages fetched beyond the homepage and policy slugs, and they
     * are targeted rather than sampled: sampling 20 pages out of 48,992 would find
     * nothing, whereas 12 pages the site's search named for a restricted term are
     * exactly the pages worth reading.
     */
    private const MAX_SEARCH_RESULT_PAGES = 18;

    /** Simultaneous article fetches — same politeness budget as sitemaps. */
    private const SEARCH_PAGE_CONCURRENCY = 6;

    /** Sitemap locations to try when robots.txt declares none. */
    private const FALLBACK_SITEMAP_PATHS = [
        '/sitemap_index.xml',
        '/sitemap.xml',
        '/wp-sitemap.xml',
        '/sitemap-index.xml',
    ];

    /** Child sitemaps that could not be read during the current crawl. */
    private int $sitemapChildrenFailed = 0;

    /** Child sitemaps attempted, so coverage can be judged as a proportion. */
    private int $sitemapChildrenAttempted = 0;

    /** Article URLs the site's own search returned for a restricted term. */
    private int $siteSearchHits = 0;

    public function __construct(
        private readonly int $maxPages = 15,
        private readonly int $timeoutSeconds = 10,
        private readonly string $userAgent = 'DomainCheckerBot/1.0',
        private readonly array $policyPageSlugs = [],
        private readonly int $maxExcerptLength = 2000,
        private readonly ?SiteSearchProbe $searchProbe = null,
    ) {
    }

    /**
     * @param  string[]  $searchTerms  restricted terms to run through the site's own search
     */
    public function crawl(string $domain, array $searchTerms = []): CrawlResult
    {
        $this->sitemapChildrenFailed = 0;
        $this->sitemapChildrenAttempted = 0;
        $this->siteSearchHits = 0;

        $homepage = $this->fetch("https://{$domain}/");

        if ($homepage === null) {
            $homepage = $this->fetch("http://{$domain}/");
        }

        if ($homepage === null) {
            return new CrawlResult(CrawlStatus::Error, 0, []);
        }

        if ($homepage['timedOut']) {
            return new CrawlResult(CrawlStatus::Timeout, 0, []);
        }

        if ($this->looksBlocked($homepage['status'], $homepage['body'])) {
            return new CrawlResult(CrawlStatus::Blocked, 1, []);
        }

        if ($homepage['status'] >= 400) {
            return new CrawlResult(CrawlStatus::Error, 0, []);
        }

        $evidence = [];
        $evidence[] = new CrawlEvidenceItem(
            url: $homepage['url'],
            pageType: 'homepage',
            excerpt: $this->extractText($homepage['body'], $homepage['url']),
        );
        $pagesCrawled = 1;

        $baseUrl = rtrim($homepage['url'], '/');

        // Fetched concurrently: sequentially these dominate crawl time (measured 28s
        // for one domain with 14 slugs, vs ~4s pooled), which matters a lot once bulk
        // runs multiply it. The homepage above stays sequential — it decides
        // https-vs-http and blocked status, which the rest depends on.
        $slugs = array_slice(
            array_map(fn (string $slug) => trim($slug, '/'), $this->policyPageSlugs),
            0,
            max(0, $this->maxPages - $pagesCrawled),
        );

        if ($slugs !== []) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $slug) => $pool->as($slug)
                    ->withUserAgent($this->userAgent)
                    ->timeout($this->timeoutSeconds)
                    ->get("{$baseUrl}/{$slug}"),
                $slugs,
            ));

            foreach ($slugs as $slug) {
                $pagesCrawled++;
                $response = $responses[$slug] ?? null;

                // A pooled entry is either a Response or the Throwable that killed it.
                if (! $response instanceof Response || $response->status() >= 400) {
                    continue;
                }

                $pageUrl = "{$baseUrl}/{$slug}";
                $evidence[] = new CrawlEvidenceItem(
                    url: $pageUrl,
                    pageType: $this->normalizePageType($slug),
                    excerpt: $this->extractText($response->body(), $pageUrl),
                );
            }
        }

        // Unconditional, deliberately outside the $maxPages budget. That budget exists
        // to bound HTML page fetches; gating the sitemap behind it meant 14 policy slugs
        // against a 15-page budget consumed every slot and the sitemap was never fetched
        // at all — which is how a casino article on aibudwp.com went undetected. The
        // sitemap is the single highest-signal, cheapest source of article URLs, so it
        // gets its own bound (MAX_CHILD_SITEMAPS) instead of competing for page slots.
        {
            $sitemapUrls = $this->discoverSitemapUrls($baseUrl);
            $pagesCrawled++;

            // Recording the URL text costs no extra fetch, so this isn't bounded by
            // $maxPages (that budget is for actual HTTP requests). Keep every URL the
            // sitemap yielded: a site can bury one casino article among a thousand
            // legitimate ones, and truncating here is what let aibudwp.com through.
            // The LLM payload is capped separately by the classifier.
            foreach ($sitemapUrls as $url) {
                $evidence[] = new CrawlEvidenceItem(url: $url, pageType: 'sitemap', excerpt: $url);
            }
        }

        // Everything above reads URLs. This reads words. A restricted article does not
        // have to say "casino" in its slug — techguide.com.au lists 48,992 URLs and not
        // one contains it, while its casino coverage sits in headlines and body copy. So
        // ask the site's own search box, exactly as a reviewer reaches for
        // `site:example.com casino`, and then read the pages it names.
        foreach ($this->searchResultPages($baseUrl, $searchTerms, $homepage['body']) as $item) {
            $evidence[] = $item;
            $pagesCrawled++;
        }

        return new CrawlResult(
            CrawlStatus::Completed,
            $pagesCrawled,
            $evidence,
            sitemapChildrenFailed: $this->sitemapChildrenFailed,
            sitemapChildrenAttempted: $this->sitemapChildrenAttempted,
            siteSearchHits: $this->siteSearchHits,
        );
    }

    /**
     * Runs the restricted terms through the site's own search and reads the body text of
     * the pages it returns.
     *
     * Deliberately outside the $maxPages budget, like the sitemap: that budget bounds the
     * blind policy-slug fetches, and these fetches are the opposite of blind — each one is
     * a page the site itself named for a restricted term. They carry their own cap.
     *
     * @param  string[]  $searchTerms
     * @return CrawlEvidenceItem[]
     */
    private function searchResultPages(string $baseUrl, array $searchTerms, string $homepageHtml): array
    {
        if ($this->searchProbe === null || $searchTerms === []) {
            return [];
        }

        $looksLikeWordPress = str_contains($homepageHtml, 'wp-content')
            || str_contains($homepageHtml, 'wp-includes');

        try {
            $hitsByTerm = $this->searchProbe->probe($baseUrl, $searchTerms, $looksLikeWordPress);
        } catch (Throwable) {
            // Search is an extra source of evidence, never a reason to fail a check.
            return [];
        }

        // Round-robin across terms so one prolific term cannot crowd the others out of
        // the page budget — a site with 40 crypto hits should still spend a slot proving
        // or clearing "casino".
        $ordered = [];
        $cursor = 0;

        while (count($ordered) < self::MAX_SEARCH_RESULT_PAGES) {
            $tookOne = false;

            foreach ($hitsByTerm as $urls) {
                if (! isset($urls[$cursor])) {
                    continue;
                }

                $ordered[$urls[$cursor]] = true;
                $tookOne = true;

                if (count($ordered) >= self::MAX_SEARCH_RESULT_PAGES) {
                    break;
                }
            }

            if (! $tookOne) {
                break;
            }

            $cursor++;
        }

        $urls = array_keys($ordered);
        $this->siteSearchHits = count($urls);

        if ($urls === []) {
            return [];
        }

        $responses = [];

        foreach (array_chunk($urls, self::SEARCH_PAGE_CONCURRENCY) as $chunk) {
            try {
                $responses += Http::pool(fn (Pool $pool) => array_map(
                    fn (string $url) => $pool->as($url)
                        ->withUserAgent($this->userAgent)
                        ->timeout($this->timeoutSeconds)
                        ->get($url),
                    $chunk,
                ));
            } catch (Throwable) {
                // Leave this chunk out; the remaining pages still carry evidence.
            }
        }

        $items = [];

        foreach ($urls as $url) {
            $response = $responses[$url] ?? null;

            if (! $response instanceof Response || $response->status() >= 400) {
                continue;
            }

            $items[] = new CrawlEvidenceItem(
                url: $url,
                // Its own page type: the analyzer weighs a term found in the body of an
                // article differently from the same term seen in a bare sitemap URL.
                pageType: 'article',
                excerpt: $this->extractText($response->body(), $url),
            );
        }

        return $items;
    }

    /**
     * @return array{url: string, status: int, body: string, timedOut: bool}|null
     */
    private function fetch(string $url): ?array
    {
        try {
            $response = Http::withUserAgent($this->userAgent)
                ->timeout($this->timeoutSeconds)
                ->withOptions(['allow_redirects' => ['max' => 5]])
                ->get($url);

            return [
                'url' => $url,
                'status' => $response->status(),
                'body' => $response->body(),
                'timedOut' => false,
            ];
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            $isTimeout = str_contains(strtolower($e->getMessage()), 'timed out')
                || str_contains(strtolower($e->getMessage()), 'timeout');

            if ($isTimeout) {
                return ['url' => $url, 'status' => 0, 'body' => '', 'timedOut' => true];
            }

            return null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Distinguishes bot protection from an ordinary error, because the two mean very
     * different things to a reviewer: a protected site may be perfectly good and simply
     * needs a manual look, whereas a 500 is a broken site.
     *
     * 401/402 are deliberately excluded — those are paywalls/auth, not bot walls.
     */
    private function looksBlocked(int $status, string $body): bool
    {
        // 429 rate limiting and 403 refusal are bot walls on their own.
        if (in_array($status, [403, 429], true)) {
            return true;
        }

        $needle = strtolower(mb_substr($body, 0, 4000));

        $challengeMarkers = [
            'checking your browser',          // Cloudflare interstitial
            'cf-browser-verification',
            'cf-challenge',
            'just a moment',                  // Cloudflare "Just a moment..."
            'attention required',             // Cloudflare block page
            'enable javascript and cookies',
            'captcha',
            'recaptcha',
            'hcaptcha',
            'are you a robot',
            'are you a human',
            'access denied',
            'request unsuccessful',           // Incapsula/Imperva
            'incident id',                    // Imperva block page
            'perimeterx',
            'px-captcha',
            'datadome',
            'akamai',                         // Akamai reference error page
            'reference #',                    // Akamai "Reference #18.x" block
            'bot detection',
            'ddos protection',
        ];

        foreach ($challengeMarkers as $marker) {
            if (str_contains($needle, $marker)) {
                return true;
            }
        }

        // A 503 without a challenge marker is more likely a genuine outage.
        return false;
    }

    private function extractText(string $html, string $url): string
    {
        try {
            $parser = new HtmlParser($html, $url);
            $title = $parser->filter('title')->count() > 0 ? $parser->filter('title')->text('') : '';
            $description = $parser->filter('meta[name="description"]')->count() > 0
                ? (string) $parser->filter('meta[name="description"]')->attr('content')
                : '';
            $linkTexts = $parser->filter('a')->each(fn (HtmlParser $node) => trim($node->text('')));
            $bodyText = $parser->filter('body')->count() > 0 ? $parser->filter('body')->text('') : '';

            $combined = trim($title.' '.$description.' '.$bodyText.' '.implode(' ', array_filter($linkTexts)));
            $combined = preg_replace('/\s+/', ' ', $combined) ?? $combined;

            return mb_substr($combined, 0, $this->maxExcerptLength);
        } catch (Throwable) {
            return mb_substr(strip_tags($html), 0, $this->maxExcerptLength);
        }
    }

    /**
     * @return string[]
     */
    /**
     * Collects article URLs from a sitemap, following <sitemapindex> one level down.
     *
     * All three of these were real misses found on aibudwp.com, which hid a casino
     * article behind an All-in-One-SEO sitemap index:
     *
     *  1. WordPress SEO plugins (AIOSEO, Yoast, RankMath) publish /sitemap.xml as a
     *     <sitemapindex> of child sitemaps, not a <urlset>. Reading only $xml->url
     *     returned zero URLs, so the crawler saw no articles at all.
     *  2. Those plugins wrap <loc> in CDATA; SimpleXML needs LIBXML_NOCDATA or the
     *     value casts to an empty string.
     *  3. A single restricted article can sit anywhere in a 1,000+ URL sitemap, so a
     *     small cap misses exactly the case this check exists to catch.
     *
     * URLs are free to scan — the keyword layer matches against the URL text with no
     * extra HTTP request — so the cap here is generous. The LLM payload stays bounded
     * separately by the classifier's own MAX_PAGES.
     *
     * @return string[]
     */
    /**
     * Finds the site's real sitemap, then returns every article URL it lists.
     *
     * Hardcoding /sitemap.xml is not enough, as ccr-mag.com proved: there, /sitemap.xml
     * 301-redirects to the homepage, so the crawler followed the redirect, got HTML,
     * failed to parse it as XML, and silently recorded zero URLs — hiding 25 casino
     * articles behind a PASS. The real sitemap was at /sitemap_index.xml, declared only
     * in robots.txt.
     *
     * So: ask robots.txt first (authoritative), fall back to the common paths, and treat
     * a non-XML body as "no sitemap here" rather than as an empty one.
     *
     * @return string[]
     */
    private function discoverSitemapUrls(string $baseUrl): array
    {
        $candidates = [];

        $robots = $this->fetch("{$baseUrl}/robots.txt");
        if ($robots !== null && ! $robots['timedOut'] && $robots['status'] < 400) {
            if (preg_match_all('/^\s*sitemap:\s*(\S+)/im', $robots['body'], $matches) > 0) {
                $candidates = $matches[1];
            }
        }

        foreach (self::FALLBACK_SITEMAP_PATHS as $path) {
            $candidates[] = $baseUrl.$path;
        }

        $candidates = array_values(array_filter(
            array_unique($candidates),
            // .rss/.xsl siblings are declared alongside real sitemaps; skip the noise.
            fn (string $c) => ! str_ends_with($c, '.rss') && ! str_ends_with($c, '.xsl'),
        ));

        // robots.txt is site-authored and can contain junk. smittenkitchen.com publishes
        // "Sitemap: http:///sitemap.xml" — an empty host — which Guzzle rejects with a
        // MalformedUriException, and that exception failed the entire domain check rather
        // than one candidate. Anything not a well-formed absolute http(s) URL is dropped
        // here; the same file also lists valid sitemaps, so the check recovers.
        $candidates = array_values(array_filter($candidates, $this->isFetchableUrl(...)));

        if ($candidates === []) {
            return [];
        }

        // Probe every candidate concurrently. Sequential probing cost up to five full
        // request timeouts before finding the sitemap, which was most of a 66-116s
        // crawl; pooled, it costs one. Priority order is still honoured when reading
        // the results, so a robots.txt-declared sitemap still wins over a guessed path.
        // Belt and braces: a sitemap is an optimisation, never worth failing a whole
        // domain check over, so any transport-level surprise degrades to "no sitemap".
        try {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $url) => $pool->as($url)
                    ->withUserAgent($this->userAgent)
                    ->timeout(self::SITEMAP_TIMEOUT_SECONDS)
                    ->get($url),
                $candidates,
            ));
        } catch (Throwable) {
            return [];
        }

        foreach ($candidates as $candidate) {
            $response = $responses[$candidate] ?? null;

            if (! $response instanceof Response
                || $response->status() >= 400
                || ! $this->looksLikeXml($response->body())) {
                continue;
            }

            $urls = $this->parseSitemapBody($response->body());
            if ($urls !== []) {
                return $urls;
            }
        }

        return [];
    }

    /**
     * Fetches child sitemaps concurrently and flattens their <loc> values.
     *
     * @param  string[]  $childUrls
     * @return string[]
     */
    private function fetchChildSitemaps(array $childUrls): array
    {
        $this->sitemapChildrenAttempted += count($childUrls);

        // Chunked rather than one pool of everything. Firing 50+ simultaneous requests at
        // a single host gets the crawler throttled: techguide.com.au has 57 child
        // sitemaps and 49 of 50 failed outright when they were requested all at once.
        // Smaller waves are both politer and far more reliable.
        $responses = [];

        foreach (array_chunk($childUrls, self::SITEMAP_CONCURRENCY) as $chunk) {
            try {
                $responses += Http::pool(fn (Pool $pool) => array_map(
                    fn (string $url) => $pool->as($url)
                        ->withUserAgent($this->userAgent)
                        ->timeout(self::SITEMAP_TIMEOUT_SECONDS)
                        ->get($url),
                    $chunk,
                ));
            } catch (Throwable) {
                // Leave this chunk's keys absent; they count as failures below.
            }
        }

        $urls = [];

        foreach ($childUrls as $childUrl) {
            $response = $responses[$childUrl] ?? null;

            if (! $response instanceof Response
                || $response->status() >= 400
                || ! $this->looksLikeXml($response->body())) {
                // A child we could not read is a hole in the evidence, not a clean miss.
                $this->sitemapChildrenFailed++;

                continue;
            }

            $xml = @simplexml_load_string($response->body(), 'SimpleXMLElement', LIBXML_NOCDATA);
            if ($xml === false) {
                $this->sitemapChildrenFailed++;

                continue;
            }

            foreach ($xml->url ?? [] as $entry) {
                $loc = trim((string) $entry->loc);
                if ($loc !== '') {
                    $urls[] = $loc;
                }
                if (count($urls) >= self::MAX_SITEMAP_URLS) {
                    return $urls;
                }
            }
        }

        return $urls;
    }

    /**
     * True only for an absolute http(s) URL with a real host. Guards the HTTP client
     * against site-authored junk in robots.txt and in <loc> elements.
     */
    private function isFetchableUrl(string $url): bool
    {
        $url = trim($url);

        if ($url === '' || ! preg_match('#^https?://#i', $url)) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' && str_contains($host, '.');
    }

    private function looksLikeXml(string $body): bool
    {
        $head = ltrim(mb_substr($body, 0, 400));

        return str_starts_with($head, '<?xml')
            || str_contains($head, '<urlset')
            || str_contains($head, '<sitemapindex');
    }

    /**
     * Parses one sitemap body: a <sitemapindex> fans out to its children concurrently,
     * a <urlset> yields its own <loc> values.
     *
     * @return string[]
     */
    private function parseSitemapBody(string $body): array
    {
        try {
            $xml = @simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NOCDATA);
            if ($xml === false) {
                return [];
            }

            // <sitemapindex> — fetch the child sitemaps concurrently. A large publisher
            // splits into dozens of them (ccr-mag.com: 43), so doing this sequentially
            // would dominate the crawl.
            if (isset($xml->sitemap)) {
                $childUrls = [];
                foreach ($xml->sitemap as $child) {
                    $childUrl = trim((string) $child->loc);
                    if ($this->isFetchableUrl($childUrl)) {
                        $childUrls[] = $childUrl;
                    }
                    if (count($childUrls) >= self::MAX_CHILD_SITEMAPS) {
                        break;
                    }
                }

                return $childUrls === [] ? [] : $this->fetchChildSitemaps($childUrls);
            }

            $urls = [];
            foreach ($xml->url ?? [] as $entry) {
                $loc = trim((string) $entry->loc);
                if ($loc !== '') {
                    $urls[] = $loc;
                }
                if (count($urls) >= self::MAX_SITEMAP_URLS) {
                    break;
                }
            }

            return $urls;
        } catch (Throwable) {
            return [];
        }
    }

    private function normalizePageType(string $slug): string
    {
        return str_replace('-', '_', $slug);
    }
}
