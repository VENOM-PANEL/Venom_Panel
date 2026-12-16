<?php

namespace Pterodactyl\Services\Vps;

use Throwable;
use Pterodactyl\Models\Server;
use Illuminate\Support\Str;
use Pterodactyl\Repositories\Wings\DaemonFileRepository;
use Pterodactyl\Repositories\Wings\DaemonCommandRepository;
use Pterodactyl\Repositories\Wings\DaemonServerRepository;

/**
 * Drives the Venom VPS control loop through the Wings console.
 *
 * The container runs an unprivileged bash loop that listens for
 * `venom:*` commands on stdin and writes its state into /.vps/state.
 * The panel reads those files through the Wings file API, so no host root
 * access or extra port is required.
 */
class VpsAccessService
{
    public const STATE_DIR = '/.vps/state';

    public const LOG_DIR = '/.vps/logs';

    public const PROVIDERS = ['sshx', 'tmate'];

    public function __construct(
        private DaemonFileRepository $files,
        private DaemonCommandRepository $commands,
        private DaemonServerRepository $daemon,
    ) {
    }

    public function isVps(Server $server): bool
    {
        $server->loadMissing(['egg', 'nest']);
        $text = strtolower(($server->egg?->name ?? '') . ' ' . ($server->nest?->name ?? ''));

        return str_contains($text, 'vps')
            || str_contains($text, 'linux container')
            || str_contains($text, 'sshx');
    }

    /**
     * @return array{is_vps: bool, state: string, providers: array, logs: array}
     */
    public function status(Server $server): array
    {
        $isVps = $this->isVps($server);
        $state = 'unknown';

        try {
            $details = $this->daemon->setServer($server)->getDetails();
            $state = (string) ($details['state'] ?? 'unknown');
        } catch (Throwable) {
            // Offline daemon; read what we can below.
        }

        $providers = [];
        foreach (self::PROVIDERS as $provider) {
            $providers[$provider] = $this->providerStatus($server, $provider);
        }

        $logs = [];
        foreach (self::PROVIDERS as $provider) {
            $logs[$provider] = $this->tail(sprintf('%s/%s.log', self::LOG_DIR, $provider), $server);
        }

        return [
            'is_vps' => $isVps,
            'state' => $state,
            'providers' => $providers,
            'logs' => $logs,
        ];
    }

    public function start(Server $server, string $provider): array
    {
        $this->assertProvider($provider);
        $this->assertRunning($server);

        $this->commands->setServer($server)->send(sprintf('venom:tunnel-start %s', $provider));

        return $this->status($server);
    }

    public function stop(Server $server, string $provider): array
    {
        $this->assertProvider($provider);
        $this->assertRunning($server);

        $this->commands->setServer($server)->send(sprintf('venom:tunnel-stop %s', $provider));

        return $this->status($server);
    }

    /**
     * Queue a shell command. The caller polls execStatus() for the output.
     */
    public function exec(Server $server, string $command): string
    {
        $this->assertRunning($server);

        $command = trim($command);
        if ($command === '') {
            throw new \InvalidArgumentException('The command is empty.');
        }
        if (strlen($command) > 16000) {
            throw new \InvalidArgumentException('The command is too long (16,000 characters max).');
        }

        $id = bin2hex(random_bytes(12));
        $payload = base64_encode($command);

        $this->commands->setServer($server)->send(sprintf('venom:exec %s %s', $id, $payload));

        return $id;
    }

    /**
     * @return array{id: string, done: bool, code: ?int, output: string, error: string}
     */
    public function execStatus(Server $server, string $id): array
    {
        if (!preg_match('/^[a-f0-9]{8,64}$/', $id)) {
            throw new \InvalidArgumentException('Invalid execution id.');
        }

        $base = sprintf('%s/exec/%s', self::STATE_DIR, $id);
        $output = $this->read($server, $base . '.out');
        $error = $this->read($server, $base . '.err');
        $code = $this->read($server, $base . '.code');
        $done = $this->read($server, $base . '.done');

        return [
            'id' => $id,
            'done' => trim($done) !== '',
            'code' => trim($code) === '' ? null : (int) trim($code),
            'output' => $output,
            'error' => $error,
        ];
    }

    private function providerStatus(Server $server, string $provider): array
    {
        $status = trim($this->read($server, sprintf('%s/%s.status', self::STATE_DIR, $provider)));
        $message = $this->read($server, sprintf('%s/%s.message', self::STATE_DIR, $provider));
        $url = $this->read($server, sprintf('%s/%s.url', self::STATE_DIR, $provider));
        $ssh = $this->read($server, sprintf('%s/%s.ssh', self::STATE_DIR, $provider));
        $updated = trim($this->read($server, sprintf('%s/%s.updated', self::STATE_DIR, $provider)));

        return [
            'status' => $status !== '' ? $status : 'stopped',
            'message' => $this->clean($message),
            'url' => $url !== '' ? $this->clean($url) : null,
            'ssh' => $ssh !== '' ? $this->clean($ssh) : null,
            'updated' => $updated !== '' ? (int) $updated : null,
        ];
    }

    /**
     * Strip terminal colour escapes that tmate/sshx may append to a link.
     */
    private function clean(string $value): string
    {
        $value = preg_replace('/\x1b\[[0-9;]*[A-Za-z]/', '', $value) ?? $value;

        return trim($value);
    }

    private function assertProvider(string $provider): void
    {
        if (!in_array($provider, self::PROVIDERS, true)) {
            throw new \InvalidArgumentException('Unknown tunnel provider.');
        }
    }

    private function assertRunning(Server $server): void
    {
        if (!$this->isVps($server)) {
            throw new \RuntimeException('This server is not a Linux VPS. Reinstall it with the Linux VPS (sshx + tmate) egg first.');
        }

        try {
            $details = $this->daemon->setServer($server)->getDetails();
            $state = (string) ($details['state'] ?? '');
        } catch (Throwable $exception) {
            throw new \RuntimeException('The server daemon is unreachable: ' . $exception->getMessage());
        }

        if ($state !== 'running') {
            throw new \RuntimeException('Start the VPS before using tunnels or the shell.');
        }
    }

    private function read(Server $server, string $path): string
    {
        try {
            return $this->files->setServer($server)->getContent($path, 262144);
        } catch (Throwable) {
            return '';
        }
    }

    private function tail(string $path, Server $server): string
    {
        $content = $this->read($server, $path);
        if ($content === '') {
            return '';
        }

        return $this->clean(Str::limit($content, 20000, ''));
    }
}
