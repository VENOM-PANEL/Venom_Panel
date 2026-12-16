<?php

namespace Pterodactyl\Console\Commands\Node;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class InstallMetricsHelperCommand extends Command
{
    protected $signature = 'venom:monitor:install-helper
                            {--dry-run : Show what would be installed without changing anything}';

    protected $description = 'Install the Venom host metrics helper and systemd service.';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        if (!$dry && function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            $this->error('This command must be run as root (sudo php artisan venom:monitor:install-helper).');

            return self::FAILURE;
        }

        $source = base_path('scripts/venom-node-metrics.py');
        $unit = base_path('scripts/venom-node-metrics.service');

        if (!is_file($source) || !is_file($unit)) {
            $this->error('Metrics helper sources are missing from scripts/.');

            return self::FAILURE;
        }

        if ($dry) {
            $this->warn('DRY RUN — no files will be changed.');
        }

        $this->line('Installing the Venom node metrics helper…');
        $this->installFile($source, '/usr/local/lib/venom/venom-node-metrics.py', 0755, $dry);
        $this->installFile($unit, '/etc/systemd/system/venom-node-metrics.service', 0644, $dry);

        $directory = '/var/lib/venom/metrics';
        $this->line("  mkdir -p {$directory} (0750 root:www-data)");
        if (!$dry) {
            if (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) {
                throw new \RuntimeException("Could not create directory {$directory}");
            }
            @chmod($directory, 0750);
            @chown($directory, 'root');
            @chgrp($directory, 'www-data');
        }

        if ($dry) {
            $this->line('  + systemctl daemon-reload && systemctl enable --now venom-node-metrics');

            return self::SUCCESS;
        }

        $this->runProcess(['systemctl', 'daemon-reload']);
        $this->runProcess(['systemctl', 'enable', '--now', 'venom-node-metrics']);
        $this->runProcess(['systemctl', 'restart', 'venom-node-metrics']);

        $status = new Process(['systemctl', 'is-active', 'venom-node-metrics']);
        $status->run();

        if (trim($status->getOutput()) === 'active') {
            $this->info('Venom node metrics helper is installed and running.');
            $this->line('  Snapshot: /var/lib/venom/metrics/node.json');
        } else {
            $this->warn('The metrics unit was installed but is not active yet. Check:');
            $this->line('  systemctl status venom-node-metrics');
            $this->line('  journalctl -u venom-node-metrics -n 50');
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
