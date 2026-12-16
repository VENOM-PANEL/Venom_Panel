<?php

namespace Pterodactyl\Console\Commands\Node;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class InstallRouterHelperCommand extends Command
{
    protected $signature = 'venom:router:install-helper
                            {--dry-run : Show what would be installed without changing anything}
                            {--web-user=www-data : The user the panel and router run as}';

    protected $description = 'Install the unprivileged Venom public routing helper and its systemd service.';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $webUser = (string) $this->option('web-user');

        if (!$dry && function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            $this->error('This command must be run as root (sudo php artisan venom:router:install-helper).');

            return self::FAILURE;
        }

        $source = base_path('scripts/venom-router.py');
        $unitSource = base_path('scripts/venom-router.service');

        if (!is_file($source) || !is_file($unitSource)) {
            $this->error('Routing helper sources are missing from scripts/.');

            return self::FAILURE;
        }

        if ($dry) {
            $this->warn('DRY RUN — no files will be changed.');
        }

        $this->line('Installing the Venom routing helper…');
        $this->installFile($source, '/usr/local/lib/venom/venom-router.py', 0755, 'root', 'root', $dry);
        $this->installFile($unitSource, '/etc/systemd/system/venom-router.service', 0644, 'root', 'root', $dry);

        $this->ensureDirectory('/var/lib/venom/router', 0750, $webUser, $webUser, $dry);
        $this->ensureDirectory('/var/lib/venom/router/requests', 0770, $webUser, $webUser, $dry);
        $this->ensureDirectory('/var/lib/venom/router/status', 0770, $webUser, $webUser, $dry);
        $this->ensureDirectory('/var/lib/venom/router/logs', 0770, $webUser, $webUser, $dry);
        $this->ensureDirectory('/var/lib/venom/router/processed', 0700, $webUser, $webUser, $dry);
        $this->ensureDirectory('/var/lib/venom/router/bin', 0750, $webUser, $webUser, $dry);

        if ($dry) {
            $this->line('  + systemctl daemon-reload && systemctl enable --now venom-router');

            return self::SUCCESS;
        }

        $this->runProcess(['systemctl', 'daemon-reload']);
        $this->runProcess(['systemctl', 'enable', '--now', 'venom-router']);
        $this->runProcess(['systemctl', 'restart', 'venom-router']);

        $status = new Process(['systemctl', 'is-active', 'venom-router']);
        $status->run();

        if (trim($status->getOutput()) === 'active') {
            $this->info('Venom routing helper is installed and running.');
            $this->line('  Request dir: /var/lib/venom/router/requests');
            $this->line('  Status dir:  /var/lib/venom/router/status');
        } else {
            $this->warn('The routing unit was installed but is not active yet. Check:');
            $this->line('  systemctl status venom-router');
            $this->line('  journalctl -u venom-router -n 50');
        }

        return self::SUCCESS;
    }

    private function installFile(string $source, string $target, int $mode, string $owner, string $group, bool $dry): void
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
        @chown($target, $owner);
        @chgrp($target, $group);
    }

    private function ensureDirectory(string $path, int $mode, string $owner, string $group, bool $dry): void
    {
        $this->line(sprintf('  mkdir -p %s (%o %s:%s)', $path, $mode, $owner, $group));
        if ($dry) {
            return;
        }

        if (!is_dir($path) && !@mkdir($path, $mode, true) && !is_dir($path)) {
            throw new \RuntimeException("Could not create directory {$path}");
        }

        @chmod($path, $mode);
        @chown($path, $owner);
        @chgrp($path, $group);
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
