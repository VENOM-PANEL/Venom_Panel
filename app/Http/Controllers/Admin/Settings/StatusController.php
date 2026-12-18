<?php

namespace Pterodactyl\Http\Controllers\Admin\Settings;

use Illuminate\View\View;
use Illuminate\Http\RedirectResponse;
use Prologue\Alerts\AlertsMessageBag;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Contracts\Repository\SettingsRepositoryInterface;
use Pterodactyl\Http\Requests\Admin\Settings\StatusSettingsFormRequest;

class StatusController extends Controller
{
    public function __construct(
        private AlertsMessageBag $alert,
        private SettingsRepositoryInterface $settings,
    ) {
    }

    public function index(): View
    {
        $get = fn (string $key, string $default = '') => (string) (\Pterodactyl\Models\Setting::query()->where('key', $key)->value('value') ?? $default);
        return view('admin.settings.status', [
            'enabled' => $get('settings::status:enabled', 'true'),
            'title' => $get('settings::status:title', 'Service Status'),
            'notice' => $get('settings::status:notice', ''),
            'maintenance' => $get('settings::status:maintenance', 'false'),
        ]);
    }

    public function update(StatusSettingsFormRequest $request): RedirectResponse
    {
        foreach ($request->normalize() as $key => $value) {
            $this->settings->set('settings::' . $key, $value);
        }

        $this->alert->success('Status page settings updated.')->flash();

        return redirect()->route('admin.settings.status');
    }
}
