<?php

namespace App\Services\ContentAnalysis;

use App\Services\Crawler\CrawlResult;
use App\Services\Crawler\CrawlStatus;
use App\Services\Qualification\ContentStatus;

/**
 * Rules layer + context layer of the cascade in task(20260819-055811).md §4/§18.
 *
 * Two lessons are baked in here, both from real false results:
 *
 * 1. **Word boundaries, not substrings.** Substring matching failed embarrassingly once
 *    the crawler started seeing thousands of sitemap URLs: `adult` matched
 *    "designing-for-older-adults" (an accessibility article), `crypto` matched
 *    "cryptocurrency-blockchain-node-js" (a technical Node.js piece — the spec's own
 *    §18 false-positive example), and `slots` matched "using-slots-vue-js" (a Vue
 *    framework feature). All three hard-failed smashingmagazine.com.
 *
 * 2. **Weak evidence must not hard-fail.** One stray article URL among 3,000 is not the
 *    same claim as a dedicated casino section, yet both used to produce FOUND — which is
 *    permanent and un-overridable. So evidence is now graded:
 *
 *    STRONG -> FOUND (a hard rejection, and cheap: the pipeline skips the LLM)
 *      - a hit on a publishing-policy page: the site stating what it will accept
 *      - a hit in a section/category path segment (/casino/, /category/gambling/)
 *      - an admin-configured url_pattern hit
 *      - MIN_STRONG_URL_HITS or more distinct article URLs in the same category
 *
 *    WEAK -> reported as suspectedMatches, status left NOT_FOUND
 *      - one or two article URLs, or a bare mention in page text
 *      The pipeline hands these to the LLM to adjudicate intent, which is the only layer
 *      that can tell "Vue slots" from "casino slots". That is what stage 3 is for.
 *
 * Pure function, no I/O — mirrors QualificationEngine/DomainNormalizer. Categories are
 * plain CategoryRules, not Eloquent models, built by the caller.
 */
final class RestrictedContentAnalyzer
{
    /** Distinct article-URL hits in one category that together become strong evidence. */
    private const MIN_STRONG_URL_HITS = 3;

    /**
     * Evidence URLs recorded on the result. Every URL the crawler saw is scanned, but
     * storing them all is a different matter: a large publisher yields tens of thousands
     * (techguide.com.au: 51,649), and serialising a page of those results exhausted PHP's
     * memory limit and broke the results list outright. Coverage is reported by the
     * counts on the check instead, which is what a reviewer actually reads.
     */
    private const MAX_EVIDENCE_REFS = 50;

    /** Page types that represent the site declaring its own publishing policy. */
    private const POLICY_PAGE_TYPES = [
        'write_for_us', 'guest_post', 'guest_posting', 'contribute', 'contributors',
        'sponsored_content', 'sponsored_post', 'advertise', 'advertising',
        'editorial_policy', 'editorial_guidelines',
    ];

    /**
     * @param  CategoryRules[]  $categories  checked in array order — first strong match wins
     */
    public function analyze(CrawlResult $crawl, array $categories): ContentAnalysisResult
    {
        if ($crawl->status !== CrawlStatus::Completed) {
            return new ContentAnalysisResult(
                status: ContentStatus::Unclear,
                category: null,
                confidence: 0.0,
                reason: 'crawl_'.$crawl->status->value,
                evidenceRefs: [],
            );
        }

        if ($crawl->evidence === []) {
            return new ContentAnalysisResult(
                status: ContentStatus::Unclear,
                category: null,
                confidence: 0.0,
                reason: 'no_content_retrieved',
                evidenceRefs: [],
            );
        }

        $suspected = [];
        $volumeSignals = [];

        foreach ($categories as $category) {
            $urlHits = [];
            $articleHits = [];

            foreach ($crawl->evidence as $item) {
                $text = $this->normalize($item->excerpt);
                $url = $this->normalize($item->url);
                $isPolicyPage = in_array($item->pageType, self::POLICY_PAGE_TYPES, true);

                // Admin-configured URL patterns are an explicit instruction — substring
                // matching is intended here, and a hit is strong on its own.
                $patternHit = $this->firstSubstring(mb_strtolower($item->url), $category->urlPatterns);
                if ($patternHit !== null && ! $this->isExcluded($text, $category)) {
                    return $this->found($category, $patternHit, $item->url, "url pattern \"{$patternHit}\"");
                }

                $terms = [...$category->keywords, ...$category->phrases];
                $textHit = $this->firstWord($text, $terms);
                $urlHit = $this->firstWord($url, $terms);

                if ($textHit === null && $urlHit === null) {
                    continue;
                }

                if ($this->isExcluded($text, $category)) {
                    continue;
                }

                // The site's own policy page naming a restricted category is the
                // strongest signal short of a dedicated section.
                if ($isPolicyPage && $textHit !== null) {
                    return $this->found(
                        $category, $textHit, $item->url,
                        "\"{$textHit}\" on the {$item->pageType} page",
                    );
                }

                if ($urlHit !== null && $this->looksLikeSection($item->url, $urlHit)) {
                    return $this->found(
                        $category, $urlHit, $item->url,
                        "dedicated \"{$urlHit}\" section",
                    );
                }

                if ($urlHit !== null) {
                    $urlHits[$item->url] = $urlHit;
                } elseif ($item->pageType === 'article' && $textHit !== null) {
                    // Body copy of a page the site's own search named for this term. This
                    // is the only place the word is read rather than inferred from a slug,
                    // and it is how casino coverage on a site with zero casino URLs
                    // becomes visible at all.
                    $articleHits[$item->url] = $textHit;
                }

                $suspected[] = [
                    'category' => $category->slug,
                    'term' => $urlHit ?? $textHit,
                    'url' => $item->url,
                    'page_type' => $item->pageType,
                ];
            }

            // Volume is a strong hint but NOT a verdict, which is the lesson from a batch
            // of legitimate publishers: healthline.com matched "lottery" three times on
            // a study about vaccine-incentive lotteries, seroundtable.com matched
            // "gambling" on Google Ads policy news, and a16z.com matched "web3" on VC
            // research. All three were hard-failed because volume used to bypass the LLM
            // — the only layer that can read intent. Now the count is attached to the
            // signal and the model decides; thesun.co.uk (47 hits on real Sun Vegas
            // gambling) and ccr-mag.com (343) are still caught, because the model can
            // see how many there are.
            if (count($urlHits) >= self::MIN_STRONG_URL_HITS) {
                $firstUrl = (string) array_key_first($urlHits);
                $volumeSignals[] = [
                    'category' => $category->slug,
                    'term' => $urlHits[$firstUrl],
                    'url' => $firstUrl,
                    'page_type' => 'sitemap',
                    'match_count' => count($urlHits),
                ];
            }

            // Counted separately from URL hits and listed first, because they are better
            // evidence: several articles whose *text* covers the category, each one named
            // by the site's own search for it, is much harder to explain away than several
            // slugs that happen to contain the word. Still advisory rather than decisive —
            // a search for "casino" on a news site returns its casino reporting too, and
            // only the model can tell serving an industry from covering it.
            if (count($articleHits) >= self::MIN_STRONG_URL_HITS) {
                $firstUrl = (string) array_key_first($articleHits);
                array_unshift($volumeSignals, [
                    'category' => $category->slug,
                    'term' => $articleHits[$firstUrl],
                    'url' => $firstUrl,
                    'page_type' => 'article',
                    'match_count' => count($articleHits),
                ]);
            }
        }

        // Volume signals lead: they carry a count, which is what lets the model separate
        // "47 gambling articles" from "3 articles that happen to say lottery".
        $signals = [...$volumeSignals, ...$suspected];

        // Finding nothing is only meaningful if we actually read the site. When part of
        // the sitemap could not be fetched, "no keywords matched" is a statement about
        // the pages we saw, not the site — businessabc.net's casino articles all lived in
        // the one child sitemap that timed out. Say so instead of implying a clean bill.
        if ($signals === [] && $crawl->sitemapWasPartiallyRead()) {
            return new ContentAnalysisResult(
                status: ContentStatus::Unclear,
                category: null,
                confidence: 0.0,
                reason: 'sitemap_partially_read: '.$crawl->sitemapCoverageSummary(),
                evidenceRefs: $this->evidenceRefs($crawl),
            );
        }

        return new ContentAnalysisResult(
            status: ContentStatus::NotFound,
            category: null,
            confidence: $signals === [] ? 1.0 : 0.5,
            reason: $signals === []
                ? 'no_restricted_keywords_matched'
                : 'weak_signals_pending_ai_review',
            evidenceRefs: $this->evidenceRefs($crawl),
            suspectedMatches: array_slice($signals, 0, 25),
        );
    }

    /**
     * A bounded sample of what was read, most informative first.
     *
     * @return string[]
     */
    private function evidenceRefs(CrawlResult $crawl): array
    {
        $urls = [];

        // Pages read in full come first: they are the ones whose text was examined, so
        // they are what a reviewer wants to open. Bare sitemap URLs fill the remainder.
        foreach ([['article'], ['homepage'], []] as $preferred) {
            foreach ($crawl->evidence as $item) {
                $wanted = $preferred === []
                    ? true
                    : in_array($item->pageType, $preferred, true);

                if ($wanted) {
                    $urls[$item->url] = true;
                }

                if (count($urls) >= self::MAX_EVIDENCE_REFS) {
                    return array_keys($urls);
                }
            }
        }

        return array_keys($urls);
    }

    private function found(CategoryRules $category, string $term, string $url, string $why): ContentAnalysisResult
    {
        return new ContentAnalysisResult(
            status: ContentStatus::Found,
            category: $category->slug,
            confidence: 0.95,
            reason: $why,
            evidenceRefs: [$url],
        );
    }

    /** Lowercases and turns URL/word separators into spaces so \b works on slugs. */
    private function normalize(string $value): string
    {
        $value = mb_strtolower($value);

        return (string) preg_replace('#[/\-_.?=&+:,]+#', ' ', $value);
    }

    /**
     * True when the term occupies its own path segment, i.e. a section rather than one
     * word inside an article slug. "/casino/" or "/category/casino/" — not
     * "/chatbots-in-the-casino-world/".
     */
    private function looksLikeSection(string $url, string $term): bool
    {
        $segments = array_filter(explode('/', mb_strtolower(parse_url($url, PHP_URL_PATH) ?? '')));
        $term = mb_strtolower($term);

        foreach ($segments as $segment) {
            if ($segment === $term || $segment === $term.'s') {
                return true;
            }
        }

        return false;
    }

    private function isExcluded(string $normalizedText, CategoryRules $category): bool
    {
        return $this->firstWord($normalizedText, $category->exclusions) !== null;
    }

    /**
     * Whole-word match. This is the fix for `adult` matching "adults" and `crypto`
     * matching "cryptocurrency"; multi-word phrases are matched as a unit.
     *
     * @param  string[]  $terms
     */
    private function firstWord(string $normalizedHaystack, array $terms): ?string
    {
        foreach ($terms as $term) {
            $term = trim(mb_strtolower($term));
            if ($term === '') {
                continue;
            }

            $pattern = '/\b'.preg_quote($this->normalize($term), '/').'\b/u';
            if (preg_match($pattern, $normalizedHaystack) === 1) {
                return $term;
            }
        }

        return null;
    }

    /**
     * @param  string[]  $terms
     */
    private function firstSubstring(string $haystack, array $terms): ?string
    {
        foreach ($terms as $term) {
            if ($term !== '' && str_contains($haystack, mb_strtolower($term))) {
                return $term;
            }
        }

        return null;
    }
}
