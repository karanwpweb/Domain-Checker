<?php

namespace App\Services\ContentAnalysis;

use App\Services\Crawler\CrawlResult;
use App\Services\Qualification\ContentStatus;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Stage 3 of the detection cascade (spec §4/§18) plus niche classification.
 *
 * One request answers both questions, because the evidence is identical and a second
 * call would double the cost for nothing.
 *
 * Uses Chat Completions with a strict `json_schema` response format so the model cannot
 * return prose or drift from the shape — no response parsing heuristics needed. Any
 * failure (missing key, no billing quota, timeout, malformed body) returns
 * ClassifierResult::failed() so the caller can fall back to the keyword layer instead
 * of failing the domain check.
 */
/**
 * UNUSED — superseded by AnthropicContentClassifier, which is the bound implementation.
 * Kept only so the OpenAI path is recoverable; it does not receive the suspected-match
 * adjudication prompt the Anthropic classifier does. Safe to delete.
 */
final class OpenAiContentClassifier implements ContentClassifier
{
    private const ENDPOINT = 'https://api.openai.com/v1/chat/completions';

    /** Cap evidence sent per request — keeps token cost bounded on large crawls. */
    private const MAX_EVIDENCE_ITEMS = 12;

    private const MAX_CHARS_PER_ITEM = 1500;

    public function __construct(
        private readonly ?string $apiKey = null,
        private readonly ?string $model = null,
        private readonly ?int $timeoutSeconds = null,
    ) {
    }

    public function classify(
        string $domain,
        CrawlResult $crawl,
        array $categories,
        array $suspectedMatches = [],
    ): ClassifierResult
    {
        $key = $this->apiKey ?? config('services.openai.key');

        if (empty($key)) {
            return ClassifierResult::failed('openai_api_key_not_configured');
        }

        if ($crawl->evidence === []) {
            return ClassifierResult::failed('no_evidence_to_classify');
        }

        try {
            $response = Http::withToken($key)
                ->timeout($this->timeoutSeconds ?? (int) config('services.openai.timeout', 30))
                ->post(self::ENDPOINT, [
                    'model' => $this->model ?? config('services.openai.model', 'gpt-4.1-mini'),
                    'temperature' => 0,
                    'messages' => [
                        ['role' => 'system', 'content' => $this->systemPrompt()],
                        ['role' => 'user', 'content' => $this->userPrompt($domain, $crawl, $categories)],
                    ],
                    'response_format' => $this->responseFormat(),
                ]);
        } catch (Throwable) {
            return ClassifierResult::failed('openai_request_failed');
        }

        if ($response->status() === 429) {
            // Distinguished because it is the difference between "add billing" and
            // "the integration is broken" — worth seeing verbatim in the audit trail.
            $code = $response->json('error.code');

            return ClassifierResult::failed(
                $code === 'insufficient_quota' ? 'openai_insufficient_quota' : 'openai_rate_limited',
            );
        }

        if ($response->unauthorized() || $response->forbidden()) {
            return ClassifierResult::failed('openai_unauthorized');
        }

        if ($response->failed()) {
            return ClassifierResult::failed('openai_unavailable');
        }

        $content = $response->json('choices.0.message.content');

        if (! is_string($content)) {
            return ClassifierResult::failed('openai_unexpected_response');
        }

        $parsed = json_decode($content, true);

        if (! is_array($parsed) || ! isset($parsed['restricted_status'])) {
            return ClassifierResult::failed('openai_unparsable_content');
        }

        $status = ContentStatus::tryFrom((string) $parsed['restricted_status']);

        if ($status === null) {
            return ClassifierResult::failed('openai_unknown_status');
        }

        $niche = trim((string) ($parsed['niche'] ?? ''));

        return ClassifierResult::ok(
            niche: $niche === '' ? null : $niche,
            nicheConfidence: isset($parsed['niche_confidence']) ? (float) $parsed['niche_confidence'] : null,
            nicheReason: $parsed['niche_reason'] ?? null,
            restrictedStatus: $status,
            restrictedCategory: $parsed['restricted_category'] ?? null,
            restrictedConfidence: isset($parsed['restricted_confidence']) ? (float) $parsed['restricted_confidence'] : null,
            restrictedReason: $parsed['restricted_reason'] ?? null,
        );
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
        You classify websites for a backlink-qualification tool. You are given text crawled
        from a domain's homepage, its guest-post/advertising/editorial policy pages, and
        some of its sitemap URLs.

        Answer two independent questions.

        1. NICHE — the site's primary subject matter, as a short human-readable label of
           one to three words (for example: "Technology", "Personal Finance", "Home
           Improvement", "Travel", "Digital Marketing"). Judge the site as a whole, not a
           single article. If the evidence is too thin to tell, return an empty string and
           a low confidence rather than guessing.

        2. RESTRICTED CONTENT — whether the site publishes, promotes, or openly accepts
           content in any of the restricted categories given by the user.
           - "found": clear evidence, e.g. a dedicated casino/betting section, repeated
             gambling or adult articles, or a policy page explicitly inviting crypto or
             casino guest posts.
           - "not_found": no such evidence.
           - "unclear": you cannot tell from the evidence provided.

           Judge intent and prominence, not incidental mentions. A mainstream news outlet
           reporting on gambling regulation, or a technology site explaining blockchain,
           is NOT restricted content. A site whose business is promoting these categories
           is. When genuinely torn, prefer "unclear" over "found" — a human reviews
           "unclear", whereas "found" permanently rejects the domain.

        Confidence values are 0.0 to 1.0. Base every judgement only on the evidence given;
        never use outside knowledge about the brand.
        PROMPT;
    }

    /**
     * @param  CategoryRules[]  $categories
     */
    private function userPrompt(string $domain, CrawlResult $crawl, array $categories): string
    {
        $labels = array_map(fn (CategoryRules $c) => $c->label, $categories);
        $categoryList = $labels === [] ? '(none configured)' : implode(', ', $labels);

        $sections = [];
        $sitemapUrls = [];

        foreach ($crawl->evidence as $item) {
            if ($item->pageType === 'sitemap') {
                $sitemapUrls[] = $item->url;

                continue;
            }

            if (count($sections) >= self::MAX_EVIDENCE_ITEMS) {
                continue;
            }

            $excerpt = mb_substr($item->excerpt, 0, self::MAX_CHARS_PER_ITEM);
            $sections[] = "--- {$item->pageType} ({$item->url}) ---\n{$excerpt}";
        }

        $prompt = "Domain: {$domain}\nRestricted categories to check: {$categoryList}\n\n";
        $prompt .= implode("\n\n", $sections);

        if ($sitemapUrls !== []) {
            $prompt .= "\n\n--- sitemap URLs (structure only) ---\n"
                .implode("\n", array_slice($sitemapUrls, 0, 40));
        }

        return $prompt;
    }

    /**
     * @return array<string, mixed>
     */
    private function responseFormat(): array
    {
        return [
            'type' => 'json_schema',
            'json_schema' => [
                'name' => 'site_classification',
                'strict' => true,
                'schema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => [
                        'niche', 'niche_confidence', 'niche_reason',
                        'restricted_status', 'restricted_category',
                        'restricted_confidence', 'restricted_reason',
                    ],
                    'properties' => [
                        'niche' => ['type' => 'string'],
                        'niche_confidence' => ['type' => 'number'],
                        'niche_reason' => ['type' => 'string'],
                        'restricted_status' => ['type' => 'string', 'enum' => ['found', 'not_found', 'unclear']],
                        'restricted_category' => ['type' => ['string', 'null']],
                        'restricted_confidence' => ['type' => 'number'],
                        'restricted_reason' => ['type' => 'string'],
                    ],
                ],
            ],
        ];
    }
}
