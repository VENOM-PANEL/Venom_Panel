<?php

namespace Pterodactyl\Http\Requests\Admin\Settings;

use Pterodactyl\Http\Requests\Admin\AdminFormRequest;

class StatusSettingsFormRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'status:enabled' => 'required|in:true,false',
            'status:maintenance' => 'required|in:true,false',
            'status:title' => 'nullable|string|max:120',
            'status:notice' => 'nullable|string|max:2000',
        ];
    }

    public function attributes(): array
    {
        return [
            'status:enabled' => 'Status Page Enabled',
            'status:maintenance' => 'Maintenance Banner',
            'status:title' => 'Status Page Title',
            'status:notice' => 'Status Notice',
        ];
    }
}
