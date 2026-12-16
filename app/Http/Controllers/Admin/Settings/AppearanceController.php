<?php

namespace Pterodactyl\Http\Controllers\Admin\Settings;

use Illuminate\View\View;
use Illuminate\Http\UploadedFile;
use Illuminate\Http\RedirectResponse;
use Prologue\Alerts\AlertsMessageBag;
use Illuminate\Contracts\Console\Kernel;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Contracts\Repository\SettingsRepositoryInterface;
use Pterodactyl\Http\Requests\Admin\Settings\AppearanceSettingsFormRequest;

class AppearanceController extends Controller
{
    private const BACKGROUND_DIRECTORY = 'backgrounds';

    public function __construct(
        private AlertsMessageBag $alert,
        private Kernel $kernel,
        private SettingsRepositoryInterface $settings,
    ) {
    }

    public function index(): View
    {
        return view('admin.settings.appearance');
    }

    public function update(AppearanceSettingsFormRequest $request): RedirectResponse
    {
        $this->storeUpload($request->file('panel_background_file'), 'panel', 'appearance:panel_background');
        $this->storeUpload($request->file('login_background_file'), 'login', 'appearance:login_background');

        if ($request->boolean('clear_panel_background')) {
            $this->settings->set('settings::appearance:panel_background', '');
        }

        if ($request->boolean('clear_login_background')) {
            $this->settings->set('settings::appearance:login_background', '');
        }

        // A typed URL only replaces the stored value when the user actually
        // submitted a non-empty value. This keeps uploads intact when the URL
        // field is left blank.
        foreach (['appearance:panel_background', 'appearance:login_background'] as $key) {
            $value = trim((string) $request->input($key));
            if ($value !== '') {
                $this->settings->set('settings::' . $key, $value);
            }
        }

        foreach (['appearance:panel_overlay', 'appearance:login_overlay'] as $key) {
            $this->settings->set('settings::' . $key, (string) $request->input($key));
        }

        $this->kernel->call('queue:restart');
        $this->alert->success('Appearance settings have been updated. Reload the panel to see the new background.')->flash();

        return redirect()->route('admin.settings.appearance');
    }

    private function storeUpload(?UploadedFile $file, string $name, string $settingKey): void
    {
        if (is_null($file)) {
            return;
        }

        $directory = public_path(self::BACKGROUND_DIRECTORY);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('Unable to create the background upload directory.');
        }

        $extension = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'img');
        $filename = sprintf('%s-%s.%s', $name, bin2hex(random_bytes(12)), $extension);

        $file->move($directory, $filename);

        $previous = (string) $this->settings->get('settings::' . $settingKey, '');
        if (str_starts_with($previous, '/' . self::BACKGROUND_DIRECTORY . '/')) {
            $old = public_path(ltrim($previous, '/'));
            if (is_file($old) && realpath($old) !== realpath($directory . '/' . $filename)) {
                @unlink($old);
            }
        }

        $this->settings->set('settings::' . $settingKey, '/' . self::BACKGROUND_DIRECTORY . '/' . $filename);
    }
}
