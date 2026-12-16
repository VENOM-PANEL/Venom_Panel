<?php

namespace Pterodactyl\Console\Commands\Node;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class InstallWingsHelperCommand extends Command
{
    protected $signature = 'venom:wings:install-helper
                            {--dry-run : Show what would be installed without changing anything}
                            {--web-user=www-data : The user the panel runs as}';

    protected $description = 'Install the privileged Wings deploy helper and its systemd watcher.';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $webUser = (string) $this->option('web-user');

        if (!$dry && function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            $this->error('This command must be run as root (sudo php artisan venom:wings:install-helper).');

            return self::FAILURE;
        }

        $python = new Process(['python3', '--version']);
        try {
            $python->run();
        } catch (\Throwable) {
            // handled below
        }

        if (!$python->isSuccessful()) {
            $this->error('python3 is required for the Wings deploy helper. Install it with: apt-get install -y python3');

            return self::FAILURE;
        }

        $source = base_path('scripts/venom-wings-deploy.py');
        $unitSource = base_path('scripts/venom-wings-deploy.service');

        if (!is_file($source) || !is_file($unitSource)) {
            $this->error('Deploy helper sources are missing from scripts/. Is this a complete Venom install?');

            return self::FAILURE;
        }

        if ($dry) {
            $this->warn('DRY RUN — no files will be changed.');
        }

        $this->line('Installing the Wings deploy helper…');

        $this->installFile($source, '/usr/local/sbin/venom-wings-deploy', 0755, $dry);
        $this->installFile($unitSource, '/etc/systemd/system/venom-wings-deploy.service', 0644, $dry);

        $this->ensureDirectory('/var/lib/venom', 0750, 'root', $webUser, $dry);
        $this->ensureDirectory('/var/lib/venom/deploy', 0750, 'root', $webUser, $dry);
        $this->ensureDirectory('/var/lib/venom/deploy/requests', 0750, $webUser, $webUser, $dry);
        $this->ensureDirectory('/var/lib/venom/deploy/processed', 0700, 'root', 'root', $dry);
        $this->ensureDirectory('/var/lib/venom/deploy/status', 02750, 'root', $webUser, $dry);

        $this->ensureLogFile('/var/log/venom-wings-deploy.log', 'root', $webUser, $dry);

        if ($dry) {
            $this->line('  + systemctl daemon-reload && systemctl enable --now venom-wings-deploy');

            return self::SUCCESS;
        }

        $this->runProcess(['systemctl', 'daemon-reload']);
        $this->runProcess(['systemctl', 'enable', '--now', 'venom-wings-deploy']);

        $this->runProcess(['systemctl', 'restart', 'venom-wings-deploy']);

        $status = new Process(['systemctl', 'is-active', 'venom-wings-deploy']);
        $status->run();

        if (trim($status->getOutput()) === 'active') {
            $this->info('Wings deploy helper is installed and running.');
            $this->line('  Request dir: /var/lib/venom/deploy/requests');
            $this->line('  Status dir:  /var/lib/venom/deploy/status');
        } else {
            $this->warn('The helper unit was installed but is not active yet. Check:');
            $this->line('  systemctl status venom-wings-deploy');
            $this->line('  tail -n 50 /var/log/venom-wings-deploy.log');
        }

        return self::SUCCESS;
    }

    private function installFile(string $source, string $target, int $mode, bool $dry): void
    {
        $this->line(sprintf('  %s → %s', $source, $target));
        if ($dry) {
            return;
        }

        if (!@copy($source, $target)) {
            throw new \RuntimeException("Could not copy {$source} to {$target}");
        }

        @chmod($target, $mode);
        @chown($target, 'root');
        @chgrp($target, 'root');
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

    private function ensureLogFile(string $path, string $owner, string $group, bool $dry): void
    {
        $this->line(sprintf('  touch %s (%s:%s)', $path, $owner, $group));
        if ($dry) {
            return;
        }

        if (!is_file($path) && !@touch($path)) {
            throw new \RuntimeException("Could not create log file {$path}");
        }

        @chmod($path, 0640);
        @chown($path, $owner);
        @chgrp($path, $group);
    }

    /**
     * @param string[] $command
     */
    private function runProcess(array $command): void
    {
        $process = new Process($command);
        $process->run();

        if (!$process->isSuccessful()) {
            $this->warn(sprintf('Command failed: %s', implode(' ', $command)));
            $this->warn(trim($process->getErrorOutput() ?: $process->getOutput()));
        }
    }
}
