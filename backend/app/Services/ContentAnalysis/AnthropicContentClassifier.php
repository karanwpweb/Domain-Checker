<?php

namespace App\Services\ContentAnalysis;

use App\Services\Crawler\CrawlResult;
use App\Services\Qualification\ContentStatus;
use App\Services\Settings\ApiCredentialsService;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Anthropic Messages API adapter for niche + restricted-content classification.
 */
final class AnthropicContentClassifier implements ContentClassifier
{
    private const MAX_PAGES = 12;

    private const MAX_EXCERPT_CHARS = 1500;

    /** Sitemap URLs are cheap tokens and the best evidence of what a site publishes. */
    private const MAX_SITEMAP_URLS_IN_PROMPT = 120;

    public function __construct(
        private readonly ?string $apiKey = null,
        private readonly ?string $model = null,
        private readonly ?string $baseUrl = null,
        private readonly ?ApiCredentialsService $credentials = null,
        private readonly int $timeoutSeconds = 45,
    ) {
    }

    public function classify(
        string $domain,
        CrawlResult $crawl,
        array $categories,
        array $suspectedMatches = [],
    ): ClassifierResult
    {
        $key = $this->apiKey
            ?? $this->credentials?->claudeKey()
            ?? config('services.anthropic.key');

        if (empty($key)) {
            return ClassifierResult::failed('anthropic_api_key_not_configured');
        }

        if ($crawl->evidence === []) {
            return ClassifierResult::failed('no_evidence_to_classify');
        }

        $allowedSlugs = array_values(array_map(fn (CategoryRules $c) => $c->slug, $categories));
        $allowedLabels = array_values(array_map(
            fn (CategoryRules $c) => $c->slug.' ('.$c->label.')',
            $categories,
        ));

        $payload = [
            'model' => $this->model
                ?? $this->credentials?->claudeModel()
                ?? config('services.anthropic.model', 'claude-haiku-4-5-20251001'),
            'max_tokens' => 1024,
            'temperature' => 0,
            'system' => $this->systemPrompt($allowedLabels),
            'messages' => [
                [
                    'role' => 'user',
                    'content' => $this->userPrompt($domain, $crawl, $suspectedMatches),
                ],
            ],
        ];

        try {
            $response = Http::withHeaders([
                'x-api-key' => $key,
                'anthropic-version' => (string) config('services.anthropic.version', '2023-06-01'),
                'content-type' => 'application/json',
            ])
                ->acceptJson()
                ->timeout($this->timeoutSeconds)
                ->post($this->endpoint(), $payload);
        } catch (Throwable) {
            return ClassifierResult::failed('anthropic_request_failed');
        }

        if ($response->unauthorized() || $response->forbidden()) {
            return ClassifierResult::failed('anthropic_unauthorized');
        }

        // Billing and rate limiting both surface as 4xx and must not be conflated: one
        // needs money added to the account, the other just needs a retry. Anthropic can
        // report a credit problem on a 400 *or* a 429, so the message is checked before
        // the status code is trusted.
        if ($response->failed()) {
            $message = mb_strtolower((string) $response->json('error.message'));

            if (str_contains($message, 'credit balance')
                || str_contains($message, 'credit')
                || str_contains($message, 'billing')
                || str_contains($message, 'quota')) {
                return ClassifierResult::failed('anthropic_insufficient_credits');
            }

            if ($response->status() === 429) {
                return ClassifierResult::failed('anthropic_rate_limited');
            }

            if (str_contains($message, 'overloaded') || $response->status() === 529) {
                return ClassifierResult::failed('anthropic_overloaded');
            }

            return ClassifierResult::failed('anthropic_unavailable');
        }

        $parsed = $this->parseMessage($response->json('content'));

        if ($parsed === null) {
            return ClassifierResult::failed('anthropic_unparsable_response');
        }

        $restrictedStatus = ContentStatus::tryFrom((string) ($parsed['restricted_status'] ?? ''))
            ?? ContentStatus::Unclear;

        $restrictedCategory = $parsed['restricted_category'] ?? null;
        if (is_string($restrictedCategory) && $restrictedCategory !== '' && ! in_array($restrictedCategory, $allowedSlugs, true)) {
            $restrictedCategory = null;
        }
        if ($restrictedStatus !== ContentStatus::Found) {
            $restrictedCategory = null;
        }

        // Unknown or missing category degrades to Other rather than throwing — the niche
        // taxonomy must never be able to fail a check.
        $nicheCategory = NicheCategory::tryFrom((string) ($parsed['niche_category'] ?? ''))
            ?? NicheCategory::Other;

        return ClassifierResult::ok(
            niche: $this->nullableString($parsed['niche'] ?? null),
            nicheConfidence: $this->clampConfidence($parsed['niche_confidence'] ?? null),
            nicheReason: $this->nullableString($parsed['niche_reason'] ?? null),
            restrictedStatus: $restrictedStatus,
            restrictedCategory: is_string($restrictedCategory) && $restrictedCategory !== '' ? $restrictedCategory : null,
            restrictedConfidence: $this->clampConfidence($parsed['restricted_confidence'] ?? null),
            restrictedReason: $this->nullableString($parsed['restricted_reason'] ?? null),
            nicheCategory: $nicheCategory->value,
            isMultiTopic: (bool) ($parsed['is_multi_topic'] ?? false),
            multiTopicReason: $this->nullableString($parsed['multi_topic_reason'] ?? null),
        );
    }

    private function endpoint(): string
    {
        $base = rtrim((string) ($this->baseUrl ?? config('services.anthropic.base_url', 'https://api.anthropic.com')), '/');

        return $base.'/v1/messages';
    }

    /**
     * @param  string[]  $allowedLabels
     */
    private function systemPrompt(array $allowedLabels): string
    {
        $list = $allowedLabels === [] ? 'casino, gambling, betting, crypto, pornography, adult' : implode(', ', $allowedLabels);

        $categories = implode(', ', NicheCategory::values());

        return <<<PROMPT
You classify a website from crawled excerpts.

Return JSON only (no markdown) with these keys:
- niche: short subject-matter label for what the site is about (e.g. "Technology", "Home Cooking", "Sports News"). Not a restricted-content slug.
- niche_category: exactly one of these fixed values: {$categories}
- niche_confidence: number from 0 to 1
- niche_reason: one sentence
- is_multi_topic: true if the site publishes across many unrelated subjects (for example technology AND health AND finance AND gambling) rather than covering one coherent field; false for a focused site
- multi_topic_reason: one sentence naming the unrelated subjects you saw, or null when is_multi_topic is false
- restricted_status: "found", "not_found", or "unclear"
- restricted_category: one of these slugs if found, otherwise null: {$list}
- restricted_confidence: number from 0 to 1
- restricted_reason: one sentence

Restricted means the domain publishes, promotes, accepts, or appears willing to publish that content — not merely discussing it as news or policy.

For niche_category pick the closest match; use "other" only when nothing fits. Judge the
site as a whole from all excerpts, including the article URLs listed from its sitemap —
those reveal what it actually publishes, which can differ from what the homepage claims.

is_multi_topic identifies guest-post content farms: sites that accept paid articles on
any subject. Set it to true only when the articles jump between genuinely unrelated
industries — for example healthcare AND finance AND manufacturing AND legal AND gambling
on the same site.

These are NOT multi-topic, even though they cover a lot of ground:
- a publication with several sections inside one field (a technology site covering
  software, hardware, hosting, DevOps and startups)
- a company's own blog or documentation, however broad — a hosting provider writing
  about WordPress, PHP, JavaScript, Python and databases is marketing its own product
  area, not selling placements
- a mainstream news outlet with standing sections (politics, sport, business)

Having a "write for us" or "contribute" page does not by itself make a site a farm; many
legitimate publishers accept contributions. Look for the combination of unrelated
industries AND thin promotional coverage. Weigh the sitemap URLs heavily, and prefer
false when the breadth still sits inside one recognisable field.
PROMPT;
    }

    /**
     * @param  array<int, array{category: string, term: string, url: string, page_type: string}>  $suspectedMatches
     */
    private function userPrompt(string $domain, CrawlResult $crawl, array $suspectedMatches = []): string
    {
        $pages = [];
        $sitemapUrls = [];

        foreach ($crawl->evidence as $item) {
            if ($item->pageType === 'sitemap') {
                $sitemapUrls[] = $item->url;

                continue;
            }
            if (count($pages) < self::MAX_PAGES) {
                $pages[] = $item;
            }
        }

        $chunks = [];
        foreach ($pages as $item) {
            $excerpt = mb_substr($item->excerpt, 0, self::MAX_EXCERPT_CHARS);
            $chunks[] = "[{$item->pageType}] {$item->url}\n{$excerpt}";
        }

        $prompt = "Domain: {$domain}\n\n".implode("\n\n---\n\n", $chunks);

        if ($sitemapUrls !== []) {
            $sample = array_slice($sitemapUrls, 0, self::MAX_SITEMAP_URLS_IN_PROMPT);
            $prompt .= "\n\n---\n\n[article URLs from sitemap, ".count($sitemapUrls)." total]\n"
                .implode("\n", $sample);
        }

        // The keyword layer found these but judged them too weak to reject on. Ask the
        // model to rule on intent explicitly, since a single ambiguous word in a slug is
        // exactly where substring matching goes wrong ("using-slots-vue-js").
        if ($suspectedMatches !== []) {
            $lines = array_map(function (array $m) {
                $count = $m['match_count'] ?? null;
                $scope = $count !== null
                    ? "{$count} article URLs match"
                    : 'one match';

                return "- \"{$m['term']}\" ({$m['category']}): {$scope}, e.g. {$m['url']}";
            }, $suspectedMatches);

            $prompt .= "\n\n---\n\nPOSSIBLE RESTRICTED SIGNALS flagged by keyword matching. "
                ."Decide for each whether the site genuinely publishes, promotes or accepts "
                ."that content, or whether it is an innocent technical or editorial use of "
                ."the same word.\n"
                ."The test is whether the site SERVES that industry or merely REPORTS on it.\n"
                ."NOT restricted — reporting, research or incidental mention:\n"
                ."  - a health publisher covering a study about a vaccine-incentive lottery\n"
                ."  - an SEO news site reporting Google's gambling ad policy\n"
                ."  - a developer site whose \"slots\" article is about a UI framework\n"
                ."RESTRICTED — content written for or marketed at that industry:\n"
                ."  - articles advising casino, betting or crypto operators how to grow\n"
                ."  - a section or repeated series aimed at gambling brands\n"
                ."  - guest posts or listicles promoting casinos, betting or tokens\n"
                ."A small number of matches on a large site is usually incidental, but even a "
                ."few articles written FOR the industry counts as restricted. Weigh the match "
                ."count as evidence of scale, not as the deciding factor.\n"
                .implode("\n", $lines);
        }

        return $prompt;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseMessage(mixed $content): ?array
    {
        $text = null;

        if (is_string($content)) {
            $text = $content;
        } elseif (is_array($content)) {
            foreach ($content as $block) {
                if (is_array($block) && ($block['type'] ?? null) === 'text' && isset($block['text'])) {
                    $text = (string) $block['text'];
                    break;
                }
            }
        }

        if ($text === null || trim($text) === '') {
            return null;
        }

        $text = trim($text);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $text, $matches) === 1) {
            $text = $matches[1];
        }

        $decoded = json_decode($text, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' || $value === 'null' ? null : $value;
    }

    private function clampConfidence(mixed $value): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }

        return max(0.0, min(1.0, (float) $value));
    }
}
