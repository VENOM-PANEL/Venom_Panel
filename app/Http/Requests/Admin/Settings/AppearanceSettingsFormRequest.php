<?php

namespace Pterodactyl\Http\Requests\Admin\Settings;

use Pterodactyl\Http\Requests\Admin\AdminFormRequest;

class AppearanceSettingsFormRequest extends AdminFormRequest
{
    public function rules(): array
    {
        $imageRules = ['nullable', 'image', 'mimes:jpg,jpeg,png,gif,webp,avif', 'max:15360'];

        return [
            'appearance:panel_background' => ['nullable', 'string', 'max:2048', 'regex:#^(https?://|/)[^\s"\'<>()]+$#'],
            'appearance:login_background' => ['nullable', 'string', 'max:2048', 'regex:#^(https?://|/)[^\s"\'<>()]+$#'],
            'appearance:panel_overlay' => 'required|integer|between:0,100',
            'appearance:login_overlay' => 'required|integer|between:0,100',
            'panel_background_file' => $imageRules,
            'login_background_file' => $imageRules,
            'clear_panel_background' => 'nullable|in:0,1',
            'clear_login_background' => 'nullable|in:0,1',
        ];
    }

    public function attributes(): array
    {
        return [
            'appearance:panel_background' => 'Panel background URL',
            'appearance:login_background' => 'Login background URL',
            'appearance:panel_overlay' => 'Panel background overlay',
            'appearance:login_overlay' => 'Login background overlay',
            'panel_background_file' => 'Panel background image',
            'login_background_file' => 'Login background image',
        ];
    }
}
