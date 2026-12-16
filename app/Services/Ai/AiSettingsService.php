<?php

namespace Pterodactyl\Services\Ai;

use Throwable;
use Illuminate\Contracts\Encryption\Encrypter;
use Pterodactyl\Providers\SettingsServiceProvider;
use Pterodactyl\Contracts\Repository\SettingsRepositoryInterface;

/**
 * Resolves the AI assistant configuration from the database, falling back to
 * the environment/config defaults. The API key is stored encrypted.
 */
class AiSettingsService
{
    public function __construct(
        private SettingsRepositoryInterface $settings,
        private Encrypter $encrypter,
    ) {
    }

    /**
     * Return a single AI setting. Database values win, then config/env.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $value = null;

        try {
            $value = $this->settings->get('settings::ai:' . $key, null);
        } catch (Throwable) {
            // The settings table may not exist yet (e.g. during installation).
        }

        if ($value === null) {
            $value = config('ai.' . $key, $default);
        }

        if (
            is_string($value)
            && $value !== ''
            && in_array('ai:' . $key, SettingsServiceProvider::getEncryptedKeys(), true)
        ) {
            try {
                return $this->encrypter->decrypt($value);
            } catch (Throwable) {
                // Value was stored as plaintext (env fallback) or with an old key.
                return $value;
            }
        }

        return $value;
    }

    public function enabled(): bool
    {
        return $this->toBool($this->get('enabled', false));
    }

    public function provider(): string
    {
        $provider = (string) $this->get('provider', 'openrouter');
        $presets = (array) config('ai.providers', []);

        return array_key_exists($provider, $presets) ? $provider : 'openrouter';
    }

    /**
     * Return the provider preset (label, base URL, suggested models...).
     */
    public function preset(?string $provider = null): array
    {
        $presets = (array) config('ai.providers', []);
        $provider = $provider ?? $this->provider();

        return (array) ($presets[$provider] ?? []);
    }

    public function baseUrl(): string
    {
        $value = trim((string) $this->get('base_url', ''));
        if ($value === '') {
            $value = (string) ($this->preset()['base_url'] ?? '');
        }

        return rtrim($value, '/');
    }

    public function apiKey(): string
    {
        return trim((string) $this->get('api_key', ''));
    }

    public function model(): string
    {
        $value = trim((string) $this->get('model', ''));
        if ($value === '') {
            $models = (array) ($this->preset()['models'] ?? []);
            $value = (string) ($models[0] ?? '');
        }

        return $value;
    }

    public function temperature(): float
    {
        $value = (float) $this->get('temperature', 0.2);

        return max(0.0, min(2.0, $value));
    }

    public function maxTokens(): int
    {
        return max(64, min(32768, (int) $this->get('max_tokens', 2048)));
    }

    /**
     * Models a user may pick from the assistant page. The configured model is
     * always present, even when a provider preset has no suggestions.
     *
     * @return string[]
     */
    public function models(): array
    {
        $models = array_values(array_unique(array_filter(array_map(
            fn ($model) => trim((string) $model),
            (array) ($this->preset()['models'] ?? [])
        ))));

        $current = $this->model();
        if ($current !== '' && !in_array($current, $models, true)) {
            array_unshift($models, $current);
        }

        return $models;
    }

    public function historyLimit(): int
    {
        return max(1, min(2000, (int) config('ai.history_limit', 400)));
    }

    public function timeout(): int
    {
        return max(10, min(300, (int) $this->get('timeout', 120)));
    }

    public function maxToolRounds(): int
    {
        return max(1, min(12, (int) $this->get('max_tool_rounds', 6)));
    }

    public function systemPrompt(): string
    {
        return trim((string) $this->get('system_prompt', ''));
    }

    public function allows(string $feature): bool
    {
        return $this->toBool($this->get($feature, true));
    }

    /**
     * The endpoint requires an API key for the selected provider.
     */
    public function providerRequiresKey(): bool
    {
        return (bool) ($this->preset()['requires_key'] ?? false);
    }

    public function isConfigured(): bool
    {
        if ($this->baseUrl() === '' || $this->model() === '') {
            return false;
        }

        return !$this->providerRequiresKey() || $this->apiKey() !== '';
    }

    /**
     * Configuration that is safe to expose to the client UI.
     */
    public function publicConfig(): array
    {
        return [
            'enabled' => $this->enabled(),
            'configured' => $this->isConfigured(),
            'provider' => $this->provider(),
            'provider_label' => (string) ($this->preset()['label'] ?? $this->provider()),
            'model' => $this->model(),
            'models' => $this->models(),
            'history_limit' => $this->historyLimit(),
            'features' => [
                'files' => true,
                'file_write' => $this->allows('allow_file_write'),
                'command' => $this->allows('allow_command'),
                'power' => $this->allows('allow_power'),
                'delete' => $this->allows('allow_delete'),
                'backups' => true,
            ],
            'max_messages' => max(1, (int) config('ai.max_messages', 80)),
            'max_message_length' => max(500, (int) config('ai.max_message_length', 20000)),
        ];
    }

    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
    }
}
