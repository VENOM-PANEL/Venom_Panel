<?php

return [
    /*
    |--------------------------------------------------------------------------
    | AI Assistant
    |--------------------------------------------------------------------------
    |
    | Venom ships with a server-side AI assistant that can inspect and modify a
    | game server (files, console, power state, backups) using tools exposed by
    | the panel. It speaks the OpenAI-compatible chat completions protocol, so
    | most free/self-hosted providers work without a custom integration.
    |
    | Everything below can be overridden from Admin -> Settings -> AI Assistant.
    | Values in the database take priority over the environment defaults.
    |
    */

    'enabled' => (bool) env('AI_ENABLED', false),

    'provider' => env('AI_PROVIDER', 'opencode'),

    'base_url' => env('AI_BASE_URL', ''),

    'api_key' => env('AI_API_KEY', ''),

    'model' => env('AI_MODEL', 'big-pickle'),

    'temperature' => (float) env('AI_TEMPERATURE', 0.2),

    'max_tokens' => (int) env('AI_MAX_TOKENS', 2048),

    'timeout' => (int) env('AI_TIMEOUT', 120),

    'max_tool_rounds' => (int) env('AI_MAX_TOOL_ROUNDS', 6),

    /*
    |--------------------------------------------------------------------------
    | Safety switches
    |--------------------------------------------------------------------------
    |
    | Tool execution is always limited by the calling user's own server
    | permissions. These switches let an administrator disable whole classes of
    | actions for the assistant even when a user technically has permission.
    |
    */
    'allow_file_write' => (bool) env('AI_ALLOW_FILE_WRITE', true),

    'allow_command' => (bool) env('AI_ALLOW_COMMAND', true),

    'allow_power' => (bool) env('AI_ALLOW_POWER', true),

    'allow_delete' => (bool) env('AI_ALLOW_DELETE', true),

    /*
    |--------------------------------------------------------------------------
    | Limits
    |--------------------------------------------------------------------------
    */
    'rate_limit' => (int) env('AI_RATE_LIMIT', 20),

    'max_messages' => (int) env('AI_MAX_MESSAGES', 80),

    'max_message_length' => (int) env('AI_MAX_MESSAGE_LENGTH', 20000),

    'history_limit' => (int) env('AI_HISTORY_LIMIT', 400),

    'max_file_read_bytes' => (int) env('AI_MAX_FILE_READ_BYTES', 60000),

    'max_file_write_bytes' => (int) env('AI_MAX_FILE_WRITE_BYTES', 300000),

    'max_download_bytes' => (int) env('AI_MAX_DOWNLOAD_BYTES', 67108864),

    'opencode' => [
        'home' => env('AI_OPENCODE_HOME', '/var/lib/venom-ai'),
        'bin' => env('AI_OPENCODE_BIN', '/opt/opencode/bin/opencode'),
    ],

    'max_tool_result_bytes' => (int) env('AI_MAX_TOOL_RESULT_BYTES', 80000),

    /*
    |--------------------------------------------------------------------------
    | Extra system prompt
    |--------------------------------------------------------------------------
    |
    | Appended to the built-in system prompt. Use this to add server-specific
    | rules, e.g. "this is a Minecraft Paper server, prefer plugin config edits".
    |
    */
    'system_prompt' => env('AI_SYSTEM_PROMPT', ''),

    /*
    |--------------------------------------------------------------------------
    | Provider presets
    |--------------------------------------------------------------------------
    |
    | "base_url" is the OpenAI-compatible root (chat completions live at
    | {base_url}/chat/completions). "models" are only suggestions shown in the
    | admin UI; any model id supported by the provider can be typed in.
    |
    | Free tiers change over time. If a listed model disappears, open the
    | provider dashboard and type a currently available free model id.
    |
    */
    'providers' => [
        'opencode' => [
            'label' => 'OpenCode Zen (free models)',
            'base_url' => 'https://opencode.ai/zen/v1',
            'requires_key' => false,
            'docs' => 'https://opencode.ai/docs/console/models/',
            'hint' => 'OpenCode\'s free/stealth models. From outside the OpenCode app, some free models may require an OpenCode API key or may be restricted; if you get 403, add a key from opencode.ai or use a paid/Go model.',
            'models' => [
                'big-pickle',
                'tidepool-alpha-free',
                'seaglass-alpha-free',
                'iceman-free',
                'deepseek-v4.1-flash-free',
                'flint-40b-free',
                'hy4-flash-free',
                'mimo-v2.6-flash-free',
                'nemotron-3.5-lightning-free',
                'nemotron-3.5-super-vl-free',
            ],
        ],
        'openrouter' => [
            'label' => 'OpenRouter (free models)',
            'base_url' => 'https://openrouter.ai/api/v1',
            'requires_key' => true,
            'docs' => 'https://openrouter.ai/models?max_price=0',
            'hint' => 'Free models end with ":free". Create a key at openrouter.ai/keys.',
            'models' => [
                'deepseek/deepseek-chat-v3-0324:free',
                'meta-llama/llama-3.3-70b-instruct:free',
                'qwen/qwen3-235b-a22b:free',
                'google/gemini-2.0-flash-exp:free',
            ],
        ],
        'groq' => [
            'label' => 'Groq (fast free tier)',
            'base_url' => 'https://api.groq.com/openai/v1',
            'requires_key' => true,
            'docs' => 'https://console.groq.com/keys',
            'hint' => 'Very fast inference and a generous free tier.',
            'models' => [
                'llama-3.3-70b-versatile',
                'llama-3.1-8b-instant',
                'qwen/qwen3-32b',
            ],
        ],
        'gemini' => [
            'label' => 'Google Gemini (free tier)',
            'base_url' => 'https://generativelanguage.googleapis.com/v1beta/openai',
            'requires_key' => true,
            'docs' => 'https://aistudio.google.com/apikey',
            'hint' => 'Uses Gemini\'s OpenAI-compatible endpoint. Free tier has rate limits.',
            'models' => [
                'gemini-3.8-flash',
                'gemini-3.5-flash',
                'gemini-2.5-flash',
                'gemini-flash-latest',
            ],
        ],
        'mistral' => [
            'label' => 'Mistral AI (free tier)',
            'base_url' => 'https://api.mistral.ai/v1',
            'requires_key' => true,
            'docs' => 'https://console.mistral.ai/api-keys/',
            'hint' => 'The "experiment" / free tier may be rate limited.',
            'models' => [
                'mistral-small-latest',
                'open-mistral-nemo',
            ],
        ],
        'cerebras' => [
            'label' => 'Cerebras (free tier)',
            'base_url' => 'https://api.cerebras.ai/v1',
            'requires_key' => true,
            'docs' => 'https://cloud.cerebras.ai/',
            'hint' => 'Fast Llama/Qwen inference on a free developer tier.',
            'models' => [
                'llama-3.3-70b',
                'qwen-3-32b',
            ],
        ],
        'ollama' => [
            'label' => 'Ollama (self-hosted, unlimited)',
            'base_url' => 'http://127.0.0.1:11434/v1',
            'requires_key' => false,
            'docs' => 'https://ollama.com/download',
            'hint' => 'Runs on your own VPS. Pick a tool-capable coder model.',
            'models' => [
                'qwen2.5-coder:7b',
                'llama3.1:8b',
                'mistral-small3.1:24b',
            ],
        ],
        'opencode_local' => [
            'label' => 'OpenCode (local agent)',
            'base_url' => 'http://127.0.0.1:8791/v1',
            'requires_key' => false,
            'docs' => 'https://opencode.ai/docs',
            'hint' => 'Runs the OpenCode v2 agent installed on this server. The default model uses the panel AI provider as a fallback, and OpenCode free models can be selected too.',
            'models' => [
                'opencode/venom-fast',
                'gemininative/gemini-3.8-flash',
                'opencode/big-pickle',
                'opencode/deepseek-v4.1-flash-free',
                'opencode/flint-40b-free',
                'opencode/hy4-flash-free',
                'opencode/iceman-free',
                'opencode/mimo-v2.6-flash-free',
                'opencode/nemotron-3.5-lightning-free',
                'opencode/nemotron-3.5-super-vl-free',
                'opencode/seaglass-alpha-free',
                'opencode/tidepool-alpha-free',
            ],
        ],
        'custom' => [
            'label' => 'Custom OpenAI-compatible endpoint',
            'base_url' => '',
            'requires_key' => false,
            'docs' => '',
            'hint' => 'Any endpoint implementing POST /chat/completions.',
            'models' => [],
        ],
    ],
];
