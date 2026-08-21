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
    /** Sitemap URL text is scanned by the keyword layer at no HTTP cost — see fetchSitemapUrls(). */
    private const MAX_SITEMAP_URLS = 3000;

    private const MAX_CHILD_SITEMAPS = 10;

    public function __construct(
        private readonly int $maxPages = 15,
        private readonly int $timeoutSeconds = 10,
        private readonly string $userAgent = 'DomainCheckerBot/1.0',
        private readonly array $policyPageSlugs = [],
        private readonly int $maxExcerptLength = 2000,
    ) {
    }

    public function crawl(string $domain): CrawlResult
    {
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
            $sitemapUrls = $this->fetchSitemapUrls("{$baseUrl}/sitemap.xml");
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

        return new CrawlResult(CrawlStatus::Completed, $pagesCrawled, $evidence);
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

    private function looksBlocked(int $status, string $body): bool
    {
        if ($status === 403 || $status === 503) {
            $needle = strtolower($body);

            return str_contains($needle, 'checking your browser')
                || str_contains($needle, 'cf-browser-verification')
                || str_contains($needle, 'just a moment')
                || str_contains($needle, 'captcha')
                || $status === 403;
        }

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
    private function fetchSitemapUrls(string $sitemapUrl, bool $followIndex = true): array
    {
        $response = $this->fetch($sitemapUrl);

        if ($response === null || $response['timedOut'] || $response['status'] >= 400) {
            return [];
        }

        try {
            $xml = @simplexml_load_string($response['body'], 'SimpleXMLElement', LIBXML_NOCDATA);
            if ($xml === false) {
                return [];
            }

            // <sitemapindex> — recurse one level into the child sitemaps.
            if (isset($xml->sitemap) && $followIndex) {
                $urls = [];
                $childCount = 0;

                foreach ($xml->sitemap as $child) {
                    if ($childCount >= self::MAX_CHILD_SITEMAPS) {
                        break;
                    }
                    $childCount++;

                    $childUrl = trim((string) $child->loc);
                    if ($childUrl === '') {
                        continue;
                    }

                    foreach ($this->fetchSitemapUrls($childUrl, followIndex: false) as $url) {
                        $urls[] = $url;
                        if (count($urls) >= self::MAX_SITEMAP_URLS) {
                            return $urls;
                        }
                    }
                }

                return $urls;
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
