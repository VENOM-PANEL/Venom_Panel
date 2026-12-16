<?php

namespace Pterodactyl\Console\Commands\Node;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class InstallVpsHelperCommand extends Command
{
    protected $signature = 'venom:vps:install-helper
                            {--dry-run : Show what would be installed without changing anything}
                            {--no-packages : Do not install QEMU/genisoimage packages automatically}';

    protected $description = 'Install the Venom VPS helper (real QEMU/KVM virtual machines) and its systemd service.';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        if (!$dry && function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            $this->error('This command must be run as root (sudo php artisan venom:vps:install-helper).');

            return self::FAILURE;
        }

        $source = base_path('scripts/venom-vpsd.py');
        $unit = base_path('scripts/venom-vpsd.service');
        $vncUnit = base_path('scripts/venom-vnc.service');

        if (!is_file($source) || !is_file($unit) || !is_file($vncUnit)) {
            $this->error('VPS helper sources are missing from scripts/.');

            return self::FAILURE;
        }

        if ($dry) {
            $this->warn('DRY RUN — no files will be changed.');
        }

        if (!$this->option('no-packages') && !$dry) {
            $this->installPackages();
        }

        $this->line('Installing the Venom VPS helper…');
        $this->installFile($source, '/usr/local/lib/venom/venom-vpsd.py', 0755, $dry);
        $this->installFile($unit, '/etc/systemd/system/venom-vpsd.service', 0644, $dry);
        $this->installFile($vncUnit, '/etc/systemd/system/venom-vnc.service', 0644, $dry);

        foreach ([
            '/etc/venom' => 0700,
            '/var/lib/venom/vps' => 0755,
            '/var/lib/venom/vps/requests' => 0770,
            '/var/lib/venom/vps/status' => 0755,
            '/var/lib/venom/vps/instances' => 0700,
            '/var/lib/venom/vps/images' => 0700,
            '/var/lib/venom/vps/vnc-tokens' => 0770,
            '/var/lib/venom/vps/node-console-tokens' => 0770,
        ] as $directory => $mode) {
            $this->line(sprintf('  mkdir -p %s (%04o)', $directory, $mode));
            if ($dry) {
                continue;
            }
            if (!is_dir($directory) && !@mkdir($directory, $mode, true) && !is_dir($directory)) {
                throw new \RuntimeException("Could not create directory {$directory}");
            }
            @chmod($directory, $mode);
            @chown($directory, 'root');
            $shared = str_contains($directory, '/requests')
                || str_contains($directory, '/vnc-tokens')
                || str_contains($directory, '/node-console-tokens');
            @chgrp($directory, $shared ? 'www-data' : 'root');
        }

        if ($dry) {
            $this->line('  + systemctl daemon-reload && systemctl enable --now venom-vpsd venom-vnc');

            return self::SUCCESS;
        }

        $this->runProcess(['systemctl', 'daemon-reload']);
        $this->runProcess(['systemctl', 'enable', '--now', 'venom-vpsd']);
        $this->runProcess(['systemctl', 'enable', '--now', 'venom-vnc']);
        $this->runProcess(['systemctl', 'restart', 'venom-vpsd']);
        $this->runProcess(['systemctl', 'restart', 'venom-vnc']);

        $active = trim($this->runProcess(['systemctl', 'is-active', 'venom-vpsd']));
        if ($active === 'active') {
            $this->info('Venom VPS helper is installed and running.');
            $this->line('  Requests: /var/lib/venom/vps/requests');
            $this->line('  State:    /var/lib/venom/vps/capabilities.json');
        } else {
            $this->warn('The VPS unit was installed but is not active yet. Check:');
            $this->line('  systemctl status venom-vpsd');
            $this->line('  journalctl -u venom-vpsd -n 50');
        }

        $this->detectAcceleration();

        return self::SUCCESS;
    }

    private function installPackages(): void
    {
        $missing = [];
        if (!is_executable('/usr/bin/qemu-system-x86_64') && !$this->which('qemu-system-x86_64')) {
            $missing[] = 'qemu-system-x86';
        }
        if (!$this->which('qemu-img')) {
            $missing[] = 'qemu-utils';
        }
        if (!$this->which('genisoimage') && !$this->which('mkisofs') && !$this->which('xorriso')) {
            $missing[] = 'genisoimage';
        }
        if (!$this->hasOvmf()) {
            $missing[] = 'ovmf';
        }
        if (!is_file('/usr/share/novnc/vnc_lite.html') || !is_executable('/usr/bin/websockify')) {
            $missing[] = 'novnc';
            $missing[] = 'websockify';
        }
        foreach (['ssh keygen' => 'openssh-client', 'sshpass' => 'sshpass', 'mount' => 'util-linux', 'python3' => 'python3'] as $binary => $package) {
            if (!$this->which($binary)) {
                $missing[] = $package;
            }
        }

        if ($missing === []) {
            return;
        }

        $this->line('Installing packages: ' . implode(' ', $missing));
        $process = new Process(array_merge(
            ['apt-get', 'install', '-y', '--no-install-recommends'],
            $missing,
        ));
        $process->setTimeout(900);
        $process->run();
        if (!$process->isSuccessful()) {
            $this->warn('Package installation failed: ' . trim($process->getErrorOutput()));
            $this->warn('Install them manually: apt-get install -y ' . implode(' ', $missing));
        }
    }

    private function detectAcceleration(): void
    {
        $kvm = is_readable('/dev/kvm');
        if ($kvm) {
            try {
                $handle = @fopen('/dev/kvm', 'r+b');
                if ($handle !== false) {
                    fclose($handle);
                } else {
                    $kvm = false;
                }
            } catch (\Throwable) {
                $kvm = false;
            }
        }

        if ($kvm) {
            $this->info('Acceleration: KVM (hardware virtualisation is available).');
        } else {
            $this->warn('Acceleration: noKVM (TCG software emulation). VMs will run, but slowly.');
            $this->line('  Expose /dev/kvm to the panel host to enable KVM VPS.');
        }
    }

    private function hasOvmf(): bool
    {
        foreach ([
            '/usr/share/OVMF/OVMF_CODE.fd',
            '/usr/share/OVMF/OVMF_CODE_4M.fd',
            '/usr/share/ovmf/OVMF.fd',
            '/usr/share/edk2/ovmf/OVMF_CODE.fd',
        ] as $path) {
            if (is_file($path)) {
                return true;
            }
        }

        return false;
    }

    private function which(string $binary): ?string
    {
        $process = new Process(['which', $binary]);
        $process->run();

        return $process->isSuccessful() ? trim($process->getOutput()) : null;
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

    private function runProcess(array $command): string
    {
        $process = new Process($command);
        $process->setTimeout(120);
        $process->run();

        if (!$process->isSuccessful()) {
            $this->warn(sprintf('Command failed: %s — %s', implode(' ', $command), trim($process->getErrorOutput())));
        }

        return $process->getOutput();
    }
}
