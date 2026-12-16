<?php

namespace Pterodactyl\Http\Controllers\Admin\Settings;

use Illuminate\View\View;
use Illuminate\Http\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Http\Controllers\Controller;
use Illuminate\Contracts\Encryption\Encrypter;
use Pterodactyl\Services\Ai\AiSettingsService;
use Pterodactyl\Services\Ai\AiProviderClient;
use Pterodactyl\Services\Ai\AiProviderException;
use Pterodactyl\Services\Ai\OpenCodeBridgeService;
use Pterodactyl\Contracts\Repository\SettingsRepositoryInterface;
use Pterodactyl\Http\Requests\Admin\Settings\AiSettingsFormRequest;

class AiController extends Controller
{
    public function __construct(
        private Encrypter $encrypter,
        private AiSettingsService $ai,
        private AiProviderClient $client,
        private OpenCodeBridgeService $bridge,
        private SettingsRepositoryInterface $settings,
    ) {
    }

    /**
     * Render the AI assistant configuration page.
     */
    public function index(): View
    {
        return view('admin.settings.ai', [
            'providers' => (array) config('ai.providers', []),
            'hasApiKey' => $this->ai->apiKey() !== '',
            'lastHealth' => Cache::get('ai:health'),
            'opencode' => Cache::get('ai:opencode'),
            'loadEnvironmentOnly' => (bool) config('pterodactyl.load_environment_only', false),
            'values' => [
                'enabled' => $this->ai->enabled() ? '1' : '0',
                'provider' => $this->ai->provider(),
                'base_url' => $this->ai->baseUrl(),
                'model' => $this->ai->model(),
                'temperature' => $this->ai->temperature(),
                'max_tokens' => $this->ai->maxTokens(),
                'timeout' => $this->ai->timeout(),
                'max_tool_rounds' => $this->ai->maxToolRounds(),
                'system_prompt' => $this->ai->systemPrompt(),
                'allow_file_write' => $this->ai->allows('allow_file_write') ? '1' : '0',
                'allow_command' => $this->ai->allows('allow_command') ? '1' : '0',
                'allow_power' => $this->ai->allows('allow_power') ? '1' : '0',
                'allow_delete' => $this->ai->allows('allow_delete') ? '1' : '0',
            ],
        ]);
    }

    /**
     * Persist AI settings. The API key is encrypted and never rendered back.
     */
    public function update(AiSettingsFormRequest $request): Response
    {
        $values = $request->normalize();
        $previousProvider = $this->ai->provider();

        $apiKey = $values['ai:api_key'] ?? null;
        $plainKey = is_string($apiKey) ? trim($apiKey) : '';
        $clearKey = (string) ($values['ai:clear_api_key'] ?? '0') === '1';
        unset($values['ai:api_key'], $values['ai:clear_api_key']);

        if ($clearKey) {
            $values['ai:api_key'] = '';
        } elseif ($plainKey !== '') {
            $values['ai:api_key'] = $this->encrypter->encrypt($plainKey);
        }

        // Remember the upstream provider before the panel itself can be
        // switched to the local OpenCode agent, which then proxies to it.
        $provider = (string) ($values['ai:provider'] ?? '');
        if ($provider !== 'opencode_local') {
            // A blank key field means "keep the existing key". Only reuse it
            // when the provider itself has not changed.
            $effectiveKey = $clearKey
                ? ''
                : ($plainKey !== '' ? $plainKey : ($previousProvider === $provider ? $this->ai->apiKey() : ''));

            $this->bridge->rememberUpstream($values, $effectiveKey, !$clearKey);
        }

        foreach ($values as $key => $value) {
            $this->settings->set('settings::' . $key, $value === null ? '' : (string) $value);
        }

        Cache::forget('ai:health');

        $sync = $this->bridge->sync($this->ai);
        Cache::put('ai:opencode', $sync, 86400);

        return response('', Response::HTTP_NO_CONTENT);
    }

    /**
     * Return the model ids the configured provider currently advertises.
     */
    public function models(): JsonResponse
    {
        try {
            $models = $this->client->models();
        } catch (AiProviderException $exception) {
            return new JsonResponse([
                'error' => $exception->getMessage(),
                'models' => [],
            ], 422);
        }

        $models = array_values(array_unique(array_filter(array_map('strval', $models))));
        sort($models);

        return new JsonResponse([
            'models' => $models,
            'provider' => $this->ai->provider(),
            'selected' => $this->ai->model(),
            'fetched_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * Ping the configured provider and cache the result for the admin page.
     */
    public function test(): JsonResponse
    {
        try {
            $result = $this->client->test();
        } catch (AiProviderException $exception) {
            $result = [
                'ok' => false,
                'message' => $exception->getMessage(),
                'latency_ms' => 0,
                'models' => [],
                'endpoint' => $this->ai->baseUrl(),
                'model' => $this->ai->model(),
            ];
        }

        $result['checked_at'] = now()->toIso8601String();
        Cache::put('ai:health', $result, 86400);

        return new JsonResponse($result);
    }
}
