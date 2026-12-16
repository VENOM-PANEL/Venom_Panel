<?php

namespace Pterodactyl\Http\Requests\Admin\Settings;

use Illuminate\Validation\Rule;
use Pterodactyl\Http\Requests\Admin\AdminFormRequest;

class AiSettingsFormRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'ai:enabled' => 'required|in:0,1',
            'ai:provider' => ['required', 'string', Rule::in(array_keys((array) config('ai.providers', [])))],
            'ai:base_url' => 'nullable|string|max:191',
            'ai:model' => 'required|string|max:191',
            'ai:api_key' => 'nullable|string|max:500',
            'ai:clear_api_key' => 'nullable|in:0,1',
            'ai:temperature' => 'required|numeric|between:0,2',
            'ai:max_tokens' => 'required|integer|between:64,32768',
            'ai:timeout' => 'required|integer|between:10,300',
            'ai:max_tool_rounds' => 'required|integer|between:1,12',
            'ai:system_prompt' => 'nullable|string|max:10000',
            'ai:allow_file_write' => 'required|in:0,1',
            'ai:allow_command' => 'required|in:0,1',
            'ai:allow_power' => 'required|in:0,1',
            'ai:allow_delete' => 'required|in:0,1',
        ];
    }
}
