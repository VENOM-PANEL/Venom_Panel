<?php

namespace Pterodactyl\Services\Vps;

use Pterodactyl\Models\Node;
use Pterodactyl\Models\User;
use Pterodactyl\Models\VpsInstance;

/**
 * Issues short-lived tickets for the browser console.
 *
 * Linux guests use the QEMU serial port: QEMU serves it on the node loopback
 * and venom-vnc.service (websockify + TokenFile) bridges it to nginx as a raw
 * WebSocket that xterm.js renders as a real text console. Windows guests keep
 * using VNC because they need a graphical screen. The panel never writes raw
 * console targets into the browser, and tickets expire quickly.
 *
 * For remote nodes the panel receives a ticket from the node API and writes a
 * local relay ticket. The panel's VPS helper exposes /node-console-ws to nginx,
 * which replays the WebSocket handshake against the remote websockify.
 */
class VpsConsoleService
{
    private const TOKEN_DIR = '/var/lib/venom/vps/vnc-tokens';
    private const RELAY_DIR = '/var/lib/venom/vps/node-console-tokens';
    private const TTL_SECONDS = 180;

    public function __construct(
        private UserVpsService $vps,
        private RealVpsService $realVps,
    ) {
    }

    /**
     * @return array{token: string, path: string, mode: string, password: string, expires_in: int}
     */
    public function issueForUser(User $user, string $uuid): array
    {
        return $this->issue($uuid, $this->vps->instance($user, $uuid));
    }

    /**
     * @return array{token: string, path: string, mode: string, password: string, expires_in: int}
     */
    public function issueForAdmin(string $uuid): array
    {
        $row = VpsInstance::query()->where('uuid', $uuid)->first();
        $backend = $this->vps->forNode($row?->node_id ? (int) $row->node_id : null);
        $instance = $backend->instance($uuid);
        if ($instance === null) {
            throw new \InvalidArgumentException('That VPS no longer exists.');
        }

        return $this->issue($uuid, $instance);
    }

    /**
     * @param array<string, mixed> $instance
     * @return array{token: string, path: string, mode: string, password: string, expires_in: int}
     */
    private function issue(string $uuid, array $instance): array
    {
        if (($instance['state'] ?? '') !== 'running') {
            throw new \RuntimeException('Start the VPS before opening its console.');
        }

        $row = VpsInstance::query()->where('uuid', $uuid)->first();
        $nodeId = $row?->node_id ? (int) $row->node_id : null;
        $backend = $this->vps->forNode($nodeId);
        $node = $nodeId ? Node::query()->find($nodeId) : null;
        $remote = $node !== null && $backend->isRemote();

        $mode = ($instance['os'] ?? 'linux') === 'windows' ? 'vnc' : 'serial';

        if ($remote) {
            $ticket = $backend->consoleTicket($uuid);
            $remoteToken = (string) ($ticket['token'] ?? '');
            if ($remoteToken === '') {
                throw new \RuntimeException('The node did not return a console ticket.');
            }
            $token = bin2hex(random_bytes(24));
            $this->writeRelayTicket($token, $node, $remoteToken);

            $password = '';
            if ($mode === 'vnc') {
                $password = (string) ($backend->credentials($uuid)['vnc_password'] ?? '');
            }

            return [
                'token' => $token,
                'path' => 'node-console-ws',
                'mode' => $mode,
                'password' => $password,
                'expires_in' => self::TTL_SECONDS,
            ];
        }

        $port = $mode === 'vnc'
            ? (int) ($instance['vnc_port'] ?? 0)
            : (int) ($instance['serial_port'] ?? 0);

        if ($port <= 0) {
            throw new \RuntimeException(
                $mode === 'vnc'
                    ? 'This VPS has no VNC display allocated yet.'
                    : 'Restart this VPS once to enable the interactive terminal console.'
            );
        }

        $password = '';
        if ($mode === 'vnc') {
            $credentials = $this->realVps->credentials($uuid);
            $password = (string) ($credentials['vnc_password'] ?? '');
            if ($password === '') {
                throw new \RuntimeException('The VNC password is not available yet.');
            }
        }

        $this->ensureDirectory(self::TOKEN_DIR);
        $this->prune(self::TOKEN_DIR, '*.cfg');

        $token = bin2hex(random_bytes(24));
        $target = $token . ': 127.0.0.1:' . $port . "\n";
        $path = self::TOKEN_DIR . '/' . $token . '.cfg';
        if (@file_put_contents($path, $target) === false) {
            throw new \RuntimeException('Could not create a console session.');
        }
        @chmod($path, 0640);

        return [
            'token' => $token,
            'path' => 'console-ws',
            'mode' => $mode,
            'password' => $password,
            'expires_in' => self::TTL_SECONDS,
        ];
    }

    private function writeRelayTicket(string $token, Node $node, string $remoteToken): void
    {
        $this->ensureDirectory(self::RELAY_DIR);
        $this->prune(self::RELAY_DIR, '*.json');

        $path = self::RELAY_DIR . '/' . $token . '.json';
        $payload = json_encode([
            'host' => (string) $node->fqdn,
            'port' => (int) ($node->vps_api_port ?: 8787),
            'remote_token' => $remoteToken,
            'created_at' => time(),
        ], JSON_THROW_ON_ERROR);

        if (@file_put_contents($path, $payload) === false) {
            throw new \RuntimeException('Could not create a remote console session.');
        }
        @chmod($path, 0640);
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new \RuntimeException('The console ticket directory is not writable.');
        }
    }

    private function prune(string $directory, string $pattern): void
    {
        $cutoff = time() - (self::TTL_SECONDS * 2);
        foreach (glob($directory . '/' . $pattern) ?: [] as $file) {
            $modified = @filemtime($file);
            if ($modified !== false && $modified < $cutoff) {
                @unlink($file);
            }
        }
    }
}
