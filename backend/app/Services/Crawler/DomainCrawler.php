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

        if ($pagesCrawled < $this->maxPages) {
            $sitemapUrls = $this->fetchSitemapUrls("{$baseUrl}/sitemap.xml");
            $pagesCrawled++;

            // Recording the URL text costs no extra fetch, so this isn't bounded by
            // $maxPages (that budget is for actual HTTP requests) — just capped on
            // its own so one huge sitemap can't blow up the evidence array.
            foreach (array_slice($sitemapUrls, 0, 50) as $url) {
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
    private function fetchSitemapUrls(string $sitemapUrl): array
    {
        $response = $this->fetch($sitemapUrl);

        if ($response === null || $response['timedOut'] || $response['status'] >= 400) {
            return [];
        }

        try {
            $xml = @simplexml_load_string($response['body']);
            if ($xml === false) {
                return [];
            }

            $urls = [];
            foreach ($xml->url ?? [] as $entry) {
                $urls[] = (string) $entry->loc;
                if (count($urls) >= 200) {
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
