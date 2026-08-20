<?php

namespace App\Services\Settings;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * API keys for Ahrefs / Semrush / OpenRouter.
 * Preference: Settings DB override → ENV fallback.
 * Full keys never leave the server; GET returns masked metadata only.
 */
final class ApiCredentialsService
{
    public const SETTING_KEY = 'api_credentials';

    /**
     * @return array{
     *   ahrefs: array{configured: bool, source: string|null, masked_key: string|null},
     *   semrush: array{configured: bool, source: string|null, masked_key: string|null},
     *   openrouter: array{configured: bool, source: string|null, masked_key: string|null, model: string}
     * }
     */
    public function publicPayload(): array
    {
        return [
            'ahrefs' => $this->publicEntry('ahrefs'),
            'semrush' => $this->publicEntry('semrush'),
            'openrouter' => array_merge($this->publicEntry('openrouter'), [
                'model' => $this->openrouterModel(),
            ]),
        ];
    }

    public function ahrefsKey(): ?string
    {
        return $this->resolveKey('ahrefs', (string) config('services.ahrefs.key', ''));
    }

    public function semrushKey(): ?string
    {
        return $this->resolveKey('semrush', (string) config('services.semrush.key', ''));
    }

    public function openrouterKey(): ?string
    {
        return $this->resolveKey('openrouter', (string) config('services.ai_classifier.key', ''));
    }

    public function openrouterModel(): string
    {
        $stored = $this->stored();
        $model = $stored['openrouter_model'] ?? null;

        if (is_string($model) && trim($model) !== '') {
            return trim($model);
        }

        return (string) config('services.ai_classifier.model', 'openai/gpt-4.1-mini');
    }

    /**
     * @param  array{
     *   ahrefs_api_key?: string|null,
     *   semrush_api_key?: string|null,
     *   openrouter_api_key?: string|null,
     *   openrouter_model?: string|null
     * }  $input
     */
    public function save(array $input, ?int $updatedBy): void
    {
        $stored = $this->stored();

        foreach (['ahrefs' => 'ahrefs_api_key', 'semrush' => 'semrush_api_key', 'openrouter' => 'openrouter_api_key'] as $provider => $field) {
            if (! array_key_exists($field, $input)) {
                continue;
            }

            $value = $input[$field];
            if ($value === null) {
                continue;
            }

            $trimmed = trim((string) $value);
            if ($trimmed === '') {
                unset($stored[$provider.'_api_key']);
            } else {
                $stored[$provider.'_api_key'] = Crypt::encryptString($trimmed);
            }
        }

        if (array_key_exists('openrouter_model', $input) && is_string($input['openrouter_model'])) {
            $model = trim($input['openrouter_model']);
            if ($model === '') {
                unset($stored['openrouter_model']);
            } else {
                $stored['openrouter_model'] = $model;
            }
        }

        Setting::query()->updateOrCreate(
            ['key' => self::SETTING_KEY],
            [
                'value' => $stored,
                'updated_by' => $updatedBy,
            ],
        );
    }

    /**
     * Live connectivity / credit probes for each provider.
     *
     * @return array<string, array<string, mixed>>
     */
    public function checkCredits(): array
    {
        return [
            'ahrefs' => $this->checkAhrefs(),
            'semrush' => $this->checkSemrush(),
            'openrouter' => $this->checkOpenRouter(),
        ];
    }

    /**
     * @return array{configured: bool, source: string|null, masked_key: string|null}
     */
    private function publicEntry(string $provider): array
    {
        $resolved = $this->resolveWithSource($provider);

        return [
            'configured' => $resolved['key'] !== null && $resolved['key'] !== '',
            'source' => $resolved['key'] ? $resolved['source'] : null,
            'masked_key' => $resolved['key'] ? $this->mask($resolved['key']) : null,
        ];
    }

    private function resolveKey(string $provider, string $envFallback): ?string
    {
        $resolved = $this->resolveWithSource($provider, $envFallback);

        return $resolved['key'] !== '' ? $resolved['key'] : null;
    }

    /**
     * @return array{key: string|null, source: string|null}
     */
    private function resolveWithSource(string $provider, ?string $envFallback = null): array
    {
        $envFallback ??= match ($provider) {
            'ahrefs' => (string) config('services.ahrefs.key', ''),
            'semrush' => (string) config('services.semrush.key', ''),
            'openrouter' => (string) config('services.ai_classifier.key', ''),
            default => '',
        };

        $stored = $this->stored();
        $encrypted = $stored[$provider.'_api_key'] ?? null;

        if (is_string($encrypted) && $encrypted !== '') {
            try {
                $plain = Crypt::decryptString($encrypted);

                return ['key' => $plain, 'source' => 'settings'];
            } catch (Throwable) {
                // Fall through to ENV if stored ciphertext is invalid.
            }
        }

        $env = trim($envFallback);

        return $env !== ''
            ? ['key' => $env, 'source' => 'env']
            : ['key' => null, 'source' => null];
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        $value = Setting::query()->where('key', self::SETTING_KEY)->value('value');

        return is_array($value) ? $value : [];
    }

    private function mask(string $key): string
    {
        $len = strlen($key);
        if ($len <= 8) {
            return str_repeat('•', $len);
        }

        return substr($key, 0, 4).str_repeat('•', max(4, $len - 8)).substr($key, -4);
    }

    /**
     * @return array<string, mixed>
     */
    private function checkAhrefs(): array
    {
        $key = $this->ahrefsKey();
        if ($key === null) {
            return ['ok' => false, 'message' => 'API key not configured'];
        }

        try {
            $response = Http::withToken($key)
                ->acceptJson()
                ->timeout(15)
                ->get('https://api.ahrefs.com/v3/public/domain-rating-free', [
                    'target' => 'example.com',
                ]);
        } catch (Throwable) {
            return ['ok' => false, 'message' => 'Request failed'];
        }

        if ($response->unauthorized() || $response->forbidden()) {
            return ['ok' => false, 'message' => 'Unauthorized — check the API key'];
        }

        if ($response->failed()) {
            return ['ok' => false, 'message' => 'Ahrefs unavailable (HTTP '.$response->status().')'];
        }

        $dr = $response->json('domain_rating');

        return [
            'ok' => true,
            'message' => 'Key valid',
            'detail' => is_numeric($dr) ? 'Probe DR for example.com: '.$dr : 'Probe succeeded',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkSemrush(): array
    {
        $key = $this->semrushKey();
        if ($key === null) {
            return ['ok' => false, 'message' => 'API key not configured'];
        }

        try {
            $response = Http::timeout(15)->get('https://www.semrush.com/users/countapiunits.html', [
                'key' => $key,
            ]);
        } catch (Throwable) {
            return ['ok' => false, 'message' => 'Request failed'];
        }

        $body = trim($response->body());

        if ($response->failed() || $body === '' || ! is_numeric($body)) {
            if (stripos($body, 'ERROR') !== false || $response->unauthorized()) {
                return ['ok' => false, 'message' => 'Unauthorized — check the API key'];
            }

            return ['ok' => false, 'message' => 'Could not read Semrush unit balance'];
        }

        $units = (int) $body;

        return [
            'ok' => true,
            'message' => 'Key valid',
            'units_remaining' => $units,
            'detail' => number_format($units).' API units remaining',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkOpenRouter(): array
    {
        $key = $this->openrouterKey();
        if ($key === null) {
            return ['ok' => false, 'message' => 'API key not configured'];
        }

        try {
            $response = Http::withToken($key)
                ->acceptJson()
                ->timeout(15)
                ->withHeaders([
                    'HTTP-Referer' => config('app.url', 'http://localhost:8000'),
                    'X-Title' => 'Domain Checker',
                ])
                ->get(rtrim((string) config('services.ai_classifier.base_url'), '/').'/key');
        } catch (Throwable) {
            return ['ok' => false, 'message' => 'Request failed'];
        }

        if ($response->unauthorized() || $response->forbidden()) {
            return ['ok' => false, 'message' => 'Unauthorized — check the API key'];
        }

        if ($response->status() === 402) {
            return ['ok' => false, 'message' => 'Insufficient credits'];
        }

        if ($response->failed()) {
            return ['ok' => false, 'message' => 'OpenRouter unavailable (HTTP '.$response->status().')'];
        }

        $data = $response->json('data') ?? [];
        $usage = $data['usage'] ?? null;
        $limitRemaining = $data['limit_remaining'] ?? null;
        $isFreeTier = (bool) ($data['is_free_tier'] ?? false);

        $parts = [];
        if (is_numeric($usage)) {
            $parts[] = 'usage $'.number_format((float) $usage, 4);
        }
        if ($limitRemaining === null) {
            $parts[] = 'no key spend cap';
        } elseif (is_numeric($limitRemaining)) {
            $parts[] = 'key remaining $'.number_format((float) $limitRemaining, 4);
        }
        if ($isFreeTier) {
            $parts[] = 'free tier';
        }

        $ok = ! (is_numeric($limitRemaining) && (float) $limitRemaining <= 0);

        return [
            'ok' => $ok,
            'message' => $ok ? 'Key valid' : 'Key credit limit exhausted',
            'usage' => is_numeric($usage) ? (float) $usage : null,
            'limit_remaining' => is_numeric($limitRemaining) ? (float) $limitRemaining : $limitRemaining,
            'detail' => $parts === [] ? null : implode(' · ', $parts),
        ];
    }
}
