<?php

namespace App\Services\Settings;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * API keys for Ahrefs / Semrush / Claude (Anthropic).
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
     *   claude: array{configured: bool, source: string|null, masked_key: string|null, model: string}
     * }
     */
    public function publicPayload(): array
    {
        return [
            'ahrefs' => $this->publicEntry('ahrefs'),
            'semrush' => $this->publicEntry('semrush'),
            'claude' => array_merge($this->publicEntry('claude'), [
                'model' => $this->claudeModel(),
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

    public function claudeKey(): ?string
    {
        return $this->resolveKey(
            'claude',
            (string) config('services.anthropic.key', ''),
        );
    }

    public function claudeModel(): string
    {
        $stored = $this->stored();
        $model = $stored['claude_model'] ?? null;

        if (is_string($model) && trim($model) !== '') {
            return trim($model);
        }

        return (string) config('services.anthropic.model', 'claude-haiku-4-5-20251001');
    }

    /**
     * @param  array{
     *   ahrefs_api_key?: string|null,
     *   semrush_api_key?: string|null,
     *   claude_api_key?: string|null,
     *   claude_model?: string|null
     * }  $input
     */
    public function save(array $input, ?int $updatedBy): void
    {
        $stored = $this->stored();

        foreach (['ahrefs' => 'ahrefs_api_key', 'semrush' => 'semrush_api_key', 'claude' => 'claude_api_key'] as $provider => $field) {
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

        if (array_key_exists('claude_model', $input) && is_string($input['claude_model'])) {
            $model = trim($input['claude_model']);
            if ($model === '') {
                unset($stored['claude_model']);
            } else {
                $stored['claude_model'] = $model;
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
            'claude' => $this->checkClaude(),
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
            'claude' => (string) config('services.anthropic.key', ''),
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
    private function checkClaude(): array
    {
        $key = $this->claudeKey();
        if ($key === null) {
            return ['ok' => false, 'message' => 'API key not configured'];
        }

        $model = $this->claudeModel();

        try {
            $response = Http::withHeaders([
                'x-api-key' => $key,
                'anthropic-version' => (string) config('services.anthropic.version', '2023-06-01'),
            ])
                ->acceptJson()
                ->timeout(20)
                ->get(rtrim((string) config('services.anthropic.base_url', 'https://api.anthropic.com'), '/').'/v1/models/'.$model);
        } catch (Throwable) {
            return ['ok' => false, 'message' => 'Request failed'];
        }

        if ($response->unauthorized() || $response->forbidden()) {
            return ['ok' => false, 'message' => 'Unauthorized — check the API key'];
        }

        if ($response->status() === 404) {
            return [
                'ok' => false,
                'message' => 'Model not found',
                'detail' => $model,
            ];
        }

        if ($response->failed()) {
            return ['ok' => false, 'message' => 'Anthropic unavailable (HTTP '.$response->status().')'];
        }

        return [
            'ok' => true,
            'message' => 'Key valid',
            'detail' => 'Model '.$model.' available',
        ];
    }
}
