<?php

namespace Pterodactyl\Console\Commands\Node;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class InstallServicesHelperCommand extends Command
{
    protected $signature = 'venom:services:install-helper
                            {--dry-run : Show what would be installed without changing anything}';

    protected $description = 'Install the Venom local database services helper and its systemd service.';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        if (!$dry && function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            $this->error('This command must be run as root (sudo php artisan venom:services:install-helper).');

            return self::FAILURE;
        }

        $source = base_path('scripts/venom-services.py');
        $unit = base_path('scripts/venom-services.service');

        if (!is_file($source) || !is_file($unit)) {
            $this->error('Services helper sources are missing from scripts/.');

            return self::FAILURE;
        }

        if ($dry) {
            $this->warn('DRY RUN — no files will be changed.');
        }

        $this->line('Installing the Venom services helper…');
        $this->installFile($source, '/usr/local/lib/venom/venom-services.py', 0755, $dry);
        $this->installFile($unit, '/etc/systemd/system/venom-services.service', 0644, $dry);

        foreach (['/var/lib/venom/services', '/var/lib/venom/services/requests', '/var/lib/venom/services/status'] as $directory) {
            $this->line("  mkdir -p {$directory}");
            if (!$dry) {
                if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
                    throw new \RuntimeException("Could not create directory {$directory}");
                }
                @chmod($directory, $directory === '/var/lib/venom/services/requests' ? 0770 : 0755);
                @chown($directory, 'root');
                @chgrp($directory, $directory === '/var/lib/venom/services/requests' ? 'www-data' : 'root');
            }
        }

        if ($dry) {
            $this->line('  + systemctl daemon-reload && systemctl enable --now venom-services');

            return self::SUCCESS;
        }

        $this->runProcess(['systemctl', 'daemon-reload']);
        $this->runProcess(['systemctl', 'enable', '--now', 'venom-services']);
        $this->runProcess(['systemctl', 'restart', 'venom-services']);

        $status = new Process(['systemctl', 'is-active', 'venom-services']);
        $status->run();

        if (trim($status->getOutput()) === 'active') {
            $this->info('Venom services helper is installed and running.');
            $this->line('  Requests: /var/lib/venom/services/requests');
        } else {
            $this->warn('The services unit was installed but is not active yet. Check:');
            $this->line('  systemctl status venom-services');
            $this->line('  journalctl -u venom-services -n 50');
        }

        return self::SUCCESS;
    }

    private function installFile(string $source, string $target, int $mode, bool $dry): void
    {
        $this->line(sprintf('  %s → %s', $source, $target));
        if ($dry) {
            return;
        }

        $directory = dirname($target);
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException("Could not create directory {$directory}");
        }

        if (!@copy($source, $target)) {
            throw new \RuntimeException("Could not copy {$source} to {$target}");
        }

        @chmod($target, $mode);
        @chown($target, 'root');
        @chgrp($target, 'root');
    }

    private function runProcess(array $command): void
    {
        $process = new Process($command);
        $process->setTimeout(60);
        $process->run();

        if (!$process->isSuccessful()) {
            $this->warn(sprintf('Command failed: %s — %s', implode(' ', $command), trim($process->getErrorOutput())));
        }
    }
}
