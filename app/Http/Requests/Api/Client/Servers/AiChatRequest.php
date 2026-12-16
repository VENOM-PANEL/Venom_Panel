<?php

namespace Pterodactyl\Http\Requests\Api\Client\Servers;

use Pterodactyl\Http\Requests\Api\Client\ClientApiRequest;

class AiChatRequest extends ClientApiRequest
{
    /**
     * Server access is enforced by the route middleware; individual tool calls
     * check the user's granular permissions inside the tool registry.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'model' => 'nullable|string|max:191',
            'messages' => 'required|array|min:1|max:' . max(1, (int) config('ai.max_messages', 80)),
            'messages.*.role' => 'required|string|in:user,assistant',
            'messages.*.content' => 'required|string|max:' . max(500, (int) config('ai.max_message_length', 20000)),
        ];
    }
}
