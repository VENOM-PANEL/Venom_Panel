<?php

namespace Pterodactyl\Services\Ai;

use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\ConnectionException;

/**
 * A small OpenAI-compatible client used by the AI assistant.
 *
 * Works with OpenRouter, Groq, Gemini's compatibility endpoint, Mistral,
 * Cerebras, Ollama and any other endpoint implementing:
 *   POST {base_url}/chat/completions
 *   GET  {base_url}/models
 */
class AiProviderClient
{
    public function __construct(private AiSettingsService $settings)
    {
    }

    /**
     * Send a chat completion request and return the decoded response.
     *
     * @param array<int, array<string, mixed>> $messages
     * @param array<int, array<string, mixed>> $tools
     *
     * @throws AiProviderException
     */
    public function chat(array $messages, array $tools = [], ?string $model = null): array
    {
        $payload = [
            'model' => $model ?? $this->settings->model(),
            'messages' => $messages,
            'temperature' => $this->settings->temperature(),
            'max_tokens' => $this->settings->maxTokens(),
            'stream' => false,
        ];

        if (!empty($tools)) {
            $payload['tools'] = $tools;
            $payload['tool_choice'] = 'auto';
        }

        $response = $this->request('post', '/chat/completions', $payload);

        if (!isset($response['choices'][0]['message']) || !is_array($response['choices'][0]['message'])) {
            throw new AiProviderException('The AI provider returned an unexpected response (no choices/message).');
        }

        return $response;
    }

    /**
     * Fetch the model list from the provider. Used by the admin health check.
     *
     * @throws AiProviderException
     */
    public function models(): array
    {
        $response = $this->request('get', '/models');

        $models = [];
        foreach ((array) ($response['data'] ?? []) as $model) {
            if (is_array($model) && isset($model['id'])) {
                $models[] = (string) $model['id'];
            } elseif (is_string($model)) {
                $models[] = $model;
            }
        }

        return $models;
    }

    /**
     * Run a lightweight connection test for the admin UI.
     *
     * @return array{ok: bool, message: string, latency_ms: int, models: string[], endpoint: string, model: string}
     */
    public function test(): array
    {
        $start = microtime(true);
        $models = [];

        try {
            $models = $this->models();
        } catch (AiProviderException $exception) {
            // Some gateways do not implement /models. Fall back to a tiny chat
            // request so a working provider is not reported as broken.
            if (!in_array($exception->status, [404, 405], true)) {
                throw $exception;
            }

            $this->chat([
                ['role' => 'user', 'content' => 'Reply with the single word: ok'],
            ]);
        }

        return [
            'ok' => true,
            'message' => 'Connected successfully.',
            'latency_ms' => (int) round((microtime(true) - $start) * 1000),
            'models' => array_slice($models, 0, 100),
            'endpoint' => $this->settings->baseUrl(),
            'model' => $this->settings->model(),
        ];
    }

    /**
     * @throws AiProviderException
     */
    private function request(string $method, string $path, array $payload = []): array
    {
        $baseUrl = $this->settings->baseUrl();
        if ($baseUrl === '') {
            throw new AiProviderException('No AI base URL is configured.');
        }

        $url = $baseUrl . '/' . ltrim($path, '/');
        $apiKey = $this->settings->apiKey();

        $pending = Http::acceptJson()
            ->asJson()
            ->timeout($this->settings->timeout())
            ->withUserAgent('Venom-Panel-AI/1.0');

        if ($apiKey !== '') {
            $pending = $pending->withToken($apiKey);
        }

        if ($this->settings->provider() === 'openrouter') {
            $pending = $pending->withHeaders([
                'HTTP-Referer' => (string) config('app.url'),
                'X-Title' => (string) config('app.name', 'Venom'),
            ]);
        }

        try {
            $response = $method === 'get' ? $pending->get($url) : $pending->post($url, $payload);
        } catch (ConnectionException $exception) {
            throw new AiProviderException(
                'Could not connect to the AI provider at ' . $baseUrl . '. Check the base URL, firewall and DNS.',
                0,
                $exception
            );
        }

        if (!$response->successful()) {
            $status = $response->status();
            $detail = $this->extractError($response->json(), $response->body());

            $hint = match (true) {
                $status === 401 => 'Authentication failed — check the API key.',
                $status === 403 => 'Access denied — the API key may not be allowed to use this model.',
                $status === 404 => 'Endpoint or model not found — check the base URL and model id.',
                $status === 429 => 'Rate limit or quota reached — wait a moment or switch provider/model.',
                $status >= 500 => 'The AI provider is having server problems. Try again later.',
                default => 'The AI provider rejected the request.',
            };

            throw new AiProviderException(sprintf('%s (HTTP %d)%s', $hint, $status, $detail !== '' ? ': ' . $detail : ''), $status);
        }

        $json = $response->json();
        if (!is_array($json)) {
            throw new AiProviderException('The AI provider returned a non-JSON response.');
        }

        return $json;
    }

    private function extractError(mixed $json, string $body): string
    {
        if (is_array($json)) {
            $message = $json['error']['message'] ?? $json['error'] ?? $json['message'] ?? null;
            if (is_array($message)) {
                $message = json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            if (is_string($message) && trim($message) !== '') {
                return Str::limit($this->clean($message), 300);
            }
        }

        return Str::limit($this->clean($body), 300);
    }

    private function clean(string $value): string
    {
        $value = strip_tags($value);
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;

        return trim($value);
    }
}
