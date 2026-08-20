<?php

namespace App\Services\ContentAnalysis;

use App\Services\Crawler\CrawlResult;
use App\Services\Qualification\ContentStatus;
use App\Services\Settings\ApiCredentialsService;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * OpenRouter chat-completions adapter. One call returns niche (what the site is
 * about) and a restricted-content second opinion, matching PLAN.md §3.
 */
final class OpenRouterContentClassifier implements ContentClassifier
{
    private const MAX_PAGES = 12;

    private const MAX_EXCERPT_CHARS = 1500;

    public function __construct(
        private readonly ?string $apiKey = null,
        private readonly ?string $model = null,
        private readonly ?string $baseUrl = null,
        private readonly ?ApiCredentialsService $credentials = null,
        private readonly int $timeoutSeconds = 45,
    ) {
    }

    public function classify(string $domain, CrawlResult $crawl, array $categories): ClassifierResult
    {
        $key = $this->apiKey
            ?? $this->credentials?->openrouterKey()
            ?? config('services.ai_classifier.key');

        if (empty($key)) {
            return ClassifierResult::failed('openrouter_api_key_not_configured');
        }

        $allowedSlugs = array_values(array_map(fn (CategoryRules $c) => $c->slug, $categories));
        $allowedLabels = array_values(array_map(
            fn (CategoryRules $c) => $c->slug.' ('.$c->label.')',
            $categories,
        ));

        $payload = [
            'model' => $this->model
                ?? $this->credentials?->openrouterModel()
                ?? config('services.ai_classifier.model'),
            'temperature' => 0,
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                [
                    'role' => 'system',
                    'content' => $this->systemPrompt($allowedLabels),
                ],
                [
                    'role' => 'user',
                    'content' => $this->userPrompt($domain, $crawl),
                ],
            ],
        ];

        try {
            $response = Http::withToken($key)
                ->acceptJson()
                ->timeout($this->timeoutSeconds)
                ->withHeaders([
                    'HTTP-Referer' => config('app.url', 'http://localhost:8000'),
                    'X-Title' => 'Domain Checker',
                ])
                ->post($this->endpoint(), $payload);
        } catch (Throwable) {
            return ClassifierResult::failed('openrouter_request_failed');
        }

        if ($response->unauthorized() || $response->forbidden()) {
            return ClassifierResult::failed('openrouter_unauthorized');
        }

        if ($response->status() === 402) {
            return ClassifierResult::failed('openrouter_insufficient_credits');
        }

        if ($response->status() === 429) {
            return ClassifierResult::failed('openrouter_rate_limited');
        }

        if ($response->failed()) {
            return ClassifierResult::failed('openrouter_unavailable');
        }

        $parsed = $this->parseMessage($response->json('choices.0.message.content'));

        if ($parsed === null) {
            return ClassifierResult::failed('openrouter_unparsable_response');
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

        return ClassifierResult::ok(
            niche: $this->nullableString($parsed['niche'] ?? null),
            nicheConfidence: $this->clampConfidence($parsed['niche_confidence'] ?? null),
            nicheReason: $this->nullableString($parsed['niche_reason'] ?? null),
            restrictedStatus: $restrictedStatus,
            restrictedCategory: is_string($restrictedCategory) && $restrictedCategory !== '' ? $restrictedCategory : null,
            restrictedConfidence: $this->clampConfidence($parsed['restricted_confidence'] ?? null),
            restrictedReason: $this->nullableString($parsed['restricted_reason'] ?? null),
        );
    }

    private function endpoint(): string
    {
        $base = rtrim((string) ($this->baseUrl ?? config('services.ai_classifier.base_url')), '/');

        return $base.'/chat/completions';
    }

    /**
     * @param  string[]  $allowedLabels
     */
    private function systemPrompt(array $allowedLabels): string
    {
        $list = $allowedLabels === [] ? 'casino, gambling, betting, crypto, pornography, adult' : implode(', ', $allowedLabels);

        return <<<PROMPT
You classify a website from crawled excerpts.

Return JSON only with these keys:
- niche: short subject-matter label for what the site is about (e.g. "Technology", "Home Cooking", "Sports News"). Not a restricted-content slug.
- niche_confidence: number from 0 to 1
- niche_reason: one sentence
- restricted_status: "found", "not_found", or "unclear"
- restricted_category: one of these slugs if found, otherwise null: {$list}
- restricted_confidence: number from 0 to 1
- restricted_reason: one sentence

Restricted means the domain publishes, promotes, accepts, or appears willing to publish that content — not merely discussing it as news or policy.
PROMPT;
    }

    private function userPrompt(string $domain, CrawlResult $crawl): string
    {
        $pages = array_slice($crawl->evidence, 0, self::MAX_PAGES);
        $chunks = [];

        foreach ($pages as $item) {
            $excerpt = mb_substr($item->excerpt, 0, self::MAX_EXCERPT_CHARS);
            $chunks[] = "[{$item->pageType}] {$item->url}\n{$excerpt}";
        }

        return "Domain: {$domain}\n\n".implode("\n\n---\n\n", $chunks);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseMessage(mixed $content): ?array
    {
        if (is_array($content)) {
            return $content;
        }

        if (! is_string($content) || trim($content) === '') {
            return null;
        }

        $text = trim($content);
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
