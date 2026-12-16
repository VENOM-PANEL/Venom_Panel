<?php

namespace Pterodactyl\Services\Ai;

use Throwable;
use Illuminate\Contracts\Encryption\Encrypter;
use Pterodactyl\Contracts\Repository\SettingsRepositoryInterface;

/**
 * Writes the OpenCode config and bridge environment from the panel's AI
 * settings. Safe to call after every admin save: the bridge reads bridge.env on
 * each request, so no service restart is required.
 */
class OpenCodeBridgeService
{
    private const SNAPSHOT_KEY = 'settings::ai:opencode_upstream';

    public function __construct(
        private Encrypter $encrypter,
        private SettingsRepositoryInterface $settings,
    ) {
    }

    public function home(): string
    {
        return (string) config('ai.opencode.home', '/var/lib/venom-ai');
    }

    public function installed(): bool
    {
        return is_file((string) config('ai.opencode.bin', '/opt/opencode/bin/opencode'));
    }

    /**
     * Remember the provider that should power the local OpenCode agent before
     * the panel itself is switched to "opencode_local".
     */
    public function rememberUpstream(array $values, string $apiKey, bool $reuseExistingKey = true): void
    {
        $provider = (string) ($values['ai:provider'] ?? '');
        if ($provider === '' || $provider === 'opencode_local') {
            return;
        }

        $preset = (array) (config('ai.providers')[$provider] ?? []);

        // A blank key field means "keep the saved key". When the panel is
        // currently proxying through opencode_local, the previous provider is
        // not the one being selected, so reuse the key stored in the snapshot
        // for this provider instead of wiping it.
        if ($reuseExistingKey && $apiKey === '') {
            $existing = $this->snapshot();
            if ($existing !== null && $existing['provider'] === $provider && $existing['api_key'] !== '') {
                $apiKey = $existing['api_key'];
            }
        }

        $snapshot = [
            'provider' => $provider,
            'base_url' => (string) ($values['ai:base_url'] ?? ($preset['base_url'] ?? '')),
            'model' => (string) ($values['ai:model'] ?? ''),
            'api_key' => $apiKey,
            'requires_key' => (bool) ($preset['requires_key'] ?? false),
        ];

        $this->settings->set(self::SNAPSHOT_KEY, $this->encrypter->encrypt(json_encode($snapshot)));
    }

    /**
     * Snapshot the panel's current, non-OpenCode provider so the local agent
     * can keep using it after the panel is switched to "opencode_local".
     */
    public function rememberFromSettings(AiSettingsService $ai): void
    {
        $provider = $ai->provider();
        if ($provider === 'opencode_local') {
            return;
        }

        $this->rememberUpstream([
            'ai:provider' => $provider,
            'ai:base_url' => $ai->baseUrl(),
            'ai:model' => $ai->model(),
        ], $ai->apiKey());
    }

    /**
     * Rewrite the OpenCode config and bridge.env from current settings.
     *
     * @return array{ok: bool, message: string, model?: string}
     */
    public function sync(AiSettingsService $ai): array
    {
        if (!$this->installed()) {
            return ['ok' => false, 'message' => 'OpenCode is not installed. Run: php artisan venom:ai:setup'];
        }

        $upstream = $this->upstream($ai);
        $config = $this->config($upstream);

        $home = $this->home();
        $configDir = $home . '/.config/opencode';
        if (!is_dir($configDir) && !@mkdir($configDir, 0750, true) && !is_dir($configDir)) {
            return ['ok' => false, 'message' => 'Could not create the OpenCode config directory.'];
        }

        $encoded = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            return ['ok' => false, 'message' => 'Could not encode the OpenCode config.'];
        }

        if (!@file_put_contents($configDir . '/opencode.jsonc', $encoded . "\n")) {
            return ['ok' => false, 'message' => 'Could not write the OpenCode config.'];
        }

        $env = [
            'OPENCODE_MODEL' => $upstream['fast_model'],
            'OPENCODE_FAST_MODEL' => $upstream['fast_model'],
            'OPENCODE_FALLBACK_MODEL' => $upstream['fallback_model'],
            'OPENCODE_EXTRA_MODELS' => implode(',', $upstream['extra_models']),
        ];

        if ($upstream['api_key'] !== '') {
            // Gemini (through OpenCode's built-in google provider) and generic
            // OpenAI-compatible endpoints use different environment names.
            if (in_array($upstream['provider'], ['gemini', 'google'], true)) {
                $env['GEMINI_API_KEY'] = $upstream['api_key'];
            } else {
                $env['VENOM_AI_KEY'] = $upstream['api_key'];
            }
        }

        $lines = [];
        foreach ($env as $key => $value) {
            if ($value !== '') {
                $lines[] = $key . '=' . str_replace(["\r", "\n"], '', (string) $value);
            }
        }

        if (!@file_put_contents($home . '/bridge.env', implode("\n", $lines) . "\n")) {
            return ['ok' => false, 'message' => 'Could not write bridge.env.'];
        }

        @chmod($home . '/bridge.env', 0600);

        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chown($home . '/bridge.env', 'www-data');
            @chgrp($home . '/bridge.env', 'www-data');
            @chown($configDir . '/opencode.jsonc', 'www-data');
            @chgrp($configDir . '/opencode.jsonc', 'www-data');
        }

        return ['ok' => true, 'message' => 'OpenCode bridge configured.', 'model' => $upstream['fast_model']];
    }

    /**
     * Resolve the provider that OpenCode should call.
     *
     * @return array{provider: string, base_url: string, model: string, api_key: string, requires_key: bool, fast_model: string, fallback_model: string, extra_models: string[]}
     */
    private function upstream(AiSettingsService $ai): array
    {
        $provider = $ai->provider();
        $snapshot = $provider === 'opencode_local' ? $this->snapshot() : null;

        if ($snapshot === null && $provider !== 'opencode_local') {
            $snapshot = [
                'provider' => $provider,
                'base_url' => $ai->baseUrl(),
                'model' => $ai->model(),
                'api_key' => $ai->apiKey(),
                'requires_key' => $ai->providerRequiresKey(),
            ];
        }

        if ($snapshot === null) {
            $snapshot = $this->snapshotFromEnvFile();
        }

        if ($snapshot !== null) {
            $usable = !$snapshot['requires_key'] || $snapshot['api_key'] !== '';
            if ($usable && $snapshot['model'] !== '' && ($snapshot['base_url'] !== '' || $snapshot['provider'] === 'gemini' || $snapshot['provider'] === 'opencode')) {
                return $this->qualify($snapshot);
            }
        }

        // No usable upstream (fresh install with no key): free OpenCode models.
        return [
            'provider' => 'opencode',
            'base_url' => '',
            'model' => 'big-pickle',
            'api_key' => '',
            'requires_key' => false,
            'fast_model' => 'opencode/big-pickle',
            'fallback_model' => '',
            'extra_models' => [],
        ];
    }

    private function snapshot(): ?array
    {
        try {
            $raw = $this->settings->get(self::SNAPSHOT_KEY, null);
        } catch (Throwable) {
            return null;
        }

        if (!is_string($raw) || $raw === '') {
            return null;
        }

        try {
            $decoded = json_decode($this->encrypter->decrypt($raw), true);
        } catch (Throwable) {
            return null;
        }

        if (!is_array($decoded) || empty($decoded['provider'])) {
            return null;
        }

        return [
            'provider' => (string) $decoded['provider'],
            'base_url' => (string) ($decoded['base_url'] ?? ''),
            'model' => (string) ($decoded['model'] ?? ''),
            'api_key' => (string) ($decoded['api_key'] ?? ''),
            'requires_key' => (bool) ($decoded['requires_key'] ?? true),
        ];
    }

    private function snapshotFromEnvFile(): ?array
    {
        $path = $this->home() . '/bridge.env';
        if (!is_file($path)) {
            return null;
        }

        $env = [];
        foreach ((array) @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if (!str_contains($line, '=') || str_starts_with(trim($line), '#')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $env[trim($key)] = trim($value);
        }

        if (!empty($env['GEMINI_API_KEY'])) {
            return [
                'provider' => 'gemini',
                'base_url' => 'https://generativelanguage.googleapis.com/v1beta/openai',
                'model' => $env['OPENCODE_UPSTREAM_MODEL'] ?? 'gemini-3.8-flash',
                'api_key' => $env['GEMINI_API_KEY'],
                'requires_key' => true,
            ];
        }

        if (!empty($env['VENOM_AI_KEY']) && !empty($env['OPENCODE_UPSTREAM_PROVIDER'])) {
            return [
                'provider' => $env['OPENCODE_UPSTREAM_PROVIDER'],
                'base_url' => $env['OPENCODE_UPSTREAM_BASE_URL'] ?? '',
                'model' => $env['OPENCODE_UPSTREAM_MODEL'] ?? '',
                'api_key' => $env['VENOM_AI_KEY'],
                'requires_key' => true,
            ];
        }

        return null;
    }

    /**
     * @return array{provider: string, base_url: string, model: string, api_key: string, requires_key: bool, fast_model: string, fallback_model: string, extra_models: string[]}
     */
    private function qualify(array $snapshot): array
    {
        $provider = (string) $snapshot['provider'];
        $model = (string) $snapshot['model'];

        if ($provider === 'opencode') {
            $fast = 'opencode/' . ltrim($model, '/');
            $extra = [$fast];
        } elseif (in_array($provider, ['gemini', 'google'], true)) {
            // OpenCode ships a Google provider named "gemininative"; use it so
            // the GEMINI_API_KEY environment variable is understood natively.
            $fast = 'gemininative/' . ltrim($model, '/');
            $extra = [$fast, 'opencode/big-pickle'];
        } else {
            $fast = 'venompanel/' . ltrim($model, '/');
            $extra = [$fast, 'opencode/big-pickle'];
        }

        return [
            'provider' => $provider,
            'base_url' => (string) $snapshot['base_url'],
            'model' => $model,
            'api_key' => (string) $snapshot['api_key'],
            'requires_key' => (bool) $snapshot['requires_key'],
            'fast_model' => $fast,
            'fallback_model' => $fast,
            'extra_models' => $extra,
        ];
    }

    private function config(array $upstream): array
    {
        $config = [
            '$schema' => 'https://opencode.ai/config.json',
        ];

        if (in_array($upstream['provider'], ['gemini', 'google'], true) && $upstream['api_key'] !== '') {
            $config['providers'] = [
                'gemininative' => [
                    'name' => 'Gemini (Venom panel)',
                    'package' => '@opencode/ai/providers/google',
                    'env' => ['GEMINI_API_KEY'],
                    'settings' => ['apiKey' => '{env:GEMINI_API_KEY}'],
                    'models' => [
                        $upstream['model'] => ['name' => $upstream['model']],
                    ],
                ],
            ];
        } elseif ($upstream['provider'] !== 'opencode' && $upstream['base_url'] !== '' && $upstream['model'] !== '') {
            $config['providers'] = [
                'venompanel' => [
                    'name' => 'Venom panel provider',
                    'package' => '@opencode/ai/providers/openai-compatible',
                    'env' => ['VENOM_AI_KEY'],
                    'settings' => [
                        'baseURL' => rtrim($upstream['base_url'], '/'),
                        'apiKey' => '{env:VENOM_AI_KEY}',
                    ],
                    'models' => [
                        $upstream['model'] => ['name' => $upstream['model']],
                    ],
                ],
            ];
        }

        $config['agents'] = [
            'venom-chat' => [
                'description' => 'Text-only assistant for the Venom panel',
                'mode' => 'primary',
                'system' => 'You are a text-only API assistant. Follow the instructions in the user message exactly. Never call or use any tool.',
                'permissions' => [
                    ['action' => '*', 'resource' => '*', 'effect' => 'deny'],
                ],
            ],
        ];

        return $config;
    }
}
