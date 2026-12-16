<?php

namespace Pterodactyl\Console\Commands;

use Throwable;
use Illuminate\Console\Command;
use Pterodactyl\Services\Ai\AiSettingsService;
use Pterodactyl\Services\Ai\OpenCodeBridgeService;
use Pterodactyl\Contracts\Repository\SettingsRepositoryInterface;

/**
 * Prepare the local AI assistant on a fresh panel installation.
 *
 * The OpenCode binary and bridge service are installed by
 * scripts/install-opencode-ai.sh (called from setup.sh). This command wires
 * the panel settings to that bridge and can be re-run safely at any time.
 */
class AiSetupCommand extends Command
{
    protected $signature = 'venom:ai:setup
        {--force : Overwrite existing AI settings with the defaults}
        {--no-enable : Do not automatically enable the assistant on a fresh install}';

    protected $description = 'Configure the Venom AI assistant and its local OpenCode bridge.';

    public function handle(
        AiSettingsService $ai,
        OpenCodeBridgeService $bridge,
        SettingsRepositoryInterface $settings,
    ): int {
        $binary = (string) config('ai.opencode.bin', '/opt/opencode/bin/opencode');
        if (!is_file($binary)) {
            $installer = base_path('scripts/install-opencode-ai.sh');
            $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;

            if ($isRoot && is_file($installer)) {
                $this->info('OpenCode is missing; running the installer.');
                passthru('bash ' . escapeshellarg($installer), $status);
            }

            if (!is_file($binary)) {
                $this->warn('OpenCode is not installed at ' . $binary . '.');
                $this->line('Run: sudo bash scripts/install-opencode-ai.sh');

                return self::FAILURE;
            }
        }

        $this->info('OpenCode binary: ' . $binary);

        $fresh = $this->settingMissing($settings, 'ai:provider');
        $force = (bool) $this->option('force');

        if ($fresh || $force) {
            $this->info('Writing default AI settings (local OpenCode agent).');
            $defaults = [
                'ai:provider' => 'opencode_local',
                'ai:base_url' => (string) (config('ai.providers.opencode_local.base_url') ?: 'http://127.0.0.1:8791/v1'),
                'ai:model' => 'opencode/venom-fast',
                'ai:temperature' => '0.2',
                'ai:max_tokens' => '2048',
                'ai:timeout' => '120',
                'ai:max_tool_rounds' => '6',
                'ai:allow_file_write' => '1',
                'ai:allow_command' => '1',
                'ai:allow_power' => '1',
                'ai:allow_delete' => '1',
            ];

            if (!$this->option('no-enable')) {
                $defaults['ai:enabled'] = '1';
            }

            foreach ($defaults as $key => $value) {
                $settings->set('settings::' . $key, $value);
            }
        } elseif ($this->settingMissing($settings, 'ai:enabled')) {
            $settings->set('settings::ai:enabled', '1');
        }

        // Keep the agent pointed at whichever provider the administrator chose.
        $bridge->rememberFromSettings($ai);
        $result = $bridge->sync($ai);

        if (!$result['ok']) {
            $this->warn($result['message']);
            if ($fresh) {
                $this->line('The panel can still be used; add a provider key in Admin -> Settings -> AI Assistant.');
            }

            return self::FAILURE;
        }

        $this->info($result['message']);
        $this->line('Agent model: ' . ($result['model'] ?? $ai->model()));

        if ($fresh) {
            $this->line('Open Admin -> Settings -> AI Assistant to add a provider key (optional for free OpenCode models).');
        }

        return self::SUCCESS;
    }

    private function settingMissing(SettingsRepositoryInterface $settings, string $key): bool
    {
        try {
            $value = $settings->get('settings::' . $key, null);
        } catch (Throwable) {
            return true;
        }

        return $value === null || $value === '';
    }
}
