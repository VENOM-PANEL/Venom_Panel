<?php

namespace Pterodactyl\Services\Routing;

use Throwable;
use Carbon\Carbon;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerRoute;
use Illuminate\Support\Str;
use Pterodactyl\Services\Minecraft\MinecraftService;
use Pterodactyl\Repositories\Wings\DaemonServerRepository;

class ServerRoutingService
{
    public const PROVIDERS = ['pinggy', 'bore', 'minekube'];

    public const ROOT = '/var/lib/venom/router';

    public function __construct(
        private MinecraftService $minecraft,
        private DaemonServerRepository $daemon,
    ) {
    }

    public function status(Server $server): array
    {
        $route = $server->routes()->whereIn('provider', self::PROVIDERS)->latest('id')->first();

        if (!$route) {
            return [
                'provider' => null,
                'status' => 'stopped',
                'address' => null,
                'logs' => '',
                'providers' => $this->providerInfo($server),
                'target' => $this->target($server),
            ];
        }

        if ($route->provider === 'minekube') {
            $installed = collect($this->minecraft->installedPlugins($server))
                ->contains(fn (array $plugin) => str_starts_with(strtolower($plugin['name']), 'connect'));

            if (!$installed && $route->status !== 'stopped') {
                $route->update(['status' => 'stopped', 'stopped_at' => Carbon::now()]);
                $route->refresh();
            }

            return [
                'provider' => 'minekube',
                'status' => $installed ? ($this->isRunning($server) ? 'running' : 'installed') : 'stopped',
                'address' => $route->address,
                'logs' => $route->logs ?? $this->minekubeHelp(),
                'providers' => $this->providerInfo($server),
                'target' => $this->target($server),
                'restart_required' => $installed && !$this->isRunning($server),
            ];
        }

        $live = $this->readStatus($server);
        if ($live) {
            $status = (string) ($live['status'] ?? $route->status);
            $route->forceFill([
                'status' => $status,
                'address' => $live['address'] ?? $route->address,
                'logs' => $live['logs'] ?? $route->logs,
            ])->save();
            $route->refresh();
        }

        return [
            'provider' => $route->provider,
            'status' => $route->status,
            'address' => $route->address,
            'logs' => $route->logs ?? '',
            'providers' => $this->providerInfo($server),
            'target' => $this->target($server),
        ];
    }

    public function start(Server $server, string $provider): array
    {
        if (!in_array($provider, self::PROVIDERS, true)) {
            throw new \InvalidArgumentException('Unknown routing provider.');
        }

        if (!$server->isInstalled()) {
            throw new \RuntimeException('The server must finish installing before it can be routed.');
        }

        if ($provider === 'minekube') {
            return $this->startMinekube($server);
        }

        if (!$this->isRunning($server)) {
            throw new \RuntimeException('Start the server before opening a public TCP route.');
        }

        $target = $this->target($server);
        if (!$target['host'] || !$target['port']) {
            throw new \RuntimeException('This server has no primary allocation to route.');
        }

        $this->assertHelperRunning();

        // Only one TCP tunnel can be active per server. Clear stale Bore rows
        // when switching to Pinggy (and vice versa) so the UI cannot show a
        // route that is no longer running.
        $server->routes()
            ->whereIn('provider', ['bore', 'pinggy'])
            ->where('provider', '!=', $provider)
            ->delete();

        $route = ServerRoute::query()->updateOrCreate(
            ['server_id' => $server->id, 'provider' => $provider],
            [
                'target_host' => $target['host'],
                'target_port' => $target['port'],
                'status' => 'starting',
                'address' => null,
                'started_at' => Carbon::now(),
                'stopped_at' => null,
            ]
        );

        $requestId = Str::uuid()->toString();
        $this->writeRequest([
            'id' => $requestId,
            'action' => 'start',
            'provider' => $provider,
            'server_uuid' => $server->uuid,
            'target_host' => $target['host'],
            'target_port' => $target['port'],
        ]);

        $status = $this->waitForStatus($server, $requestId, 25);

        if (($status['status'] ?? '') === 'failed' || !empty($status['error'])) {
            $route->update(['status' => 'stopped', 'logs' => (string) ($status['error'] ?? 'The tunnel failed to start.')]);
            throw new \RuntimeException((string) ($status['error'] ?? 'The tunnel failed to start.'));
        }

        $route->update([
            'status' => (string) ($status['status'] ?? 'starting'),
            'address' => $status['address'] ?? null,
            'logs' => (string) ($status['logs'] ?? ''),
        ]);

        return $this->status($server);
    }

    public function stop(Server $server): array
    {
        $route = $server->routes()
            ->whereIn('provider', ['bore', 'pinggy'])
            ->latest('id')
            ->first();

        if (!$route) {
            return $this->status($server);
        }

        if ($this->helperRunning()) {
            $requestId = Str::uuid()->toString();
            $this->writeRequest([
                'id' => $requestId,
                'action' => 'stop',
                'provider' => $route->provider,
                'server_uuid' => $server->uuid,
            ]);

            try {
                $this->waitForStatus($server, $requestId, 10);
            } catch (Throwable) {
                // The process is best-effort; the DB is still marked stopped.
            }
        }

        $route->update([
            'status' => 'stopped',
            'stopped_at' => Carbon::now(),
        ]);

        return $this->status($server);
    }

    public function log(Server $server): string
    {
        $route = $server->routes()->latest('id')->first();
        $path = sprintf('%s/logs/%s.log', self::ROOT, $server->uuid);

        if (is_file($path)) {
            $content = @file_get_contents($path, false, null, max(0, filesize($path) - 65536));

            return is_string($content) ? $content : '';
        }

        return (string) ($route->logs ?? '');
    }

    public function deleteRoute(Server $server): void
    {
        $server->routes()->delete();
    }

    private function startMinekube(Server $server): array
    {
        if (!$this->minecraft->isMinecraft($server)) {
            throw new \RuntimeException('Minekube is only available for Minecraft servers.');
        }

        $hits = $this->minecraft->searchPlugins($server, 'Minekube Connect');
        $project = collect($hits)->first(fn (array $hit) => str_contains(strtolower($hit['title'] . ' ' . $hit['slug']), 'minekube'));

        if (!$project) {
            throw new \RuntimeException('Could not find the Minekube Connect plugin on Modrinth.');
        }

        $installed = $this->minecraft->installPlugin($server, $project['id'], $project['slug']);

        ServerRoute::query()->updateOrCreate(
            ['server_id' => $server->id, 'provider' => 'minekube'],
            [
                'target_host' => $server->node->fqdn,
                'target_port' => $server->allocation?->port,
                'status' => $this->isRunning($server) ? 'running' : 'installed',
                'address' => null,
                'logs' => $this->minekubeHelp($installed['filename']),
                'started_at' => Carbon::now(),
                'stopped_at' => null,
            ]
        );

        return $this->status($server);
    }

    private function providerInfo(Server $server): array
    {
        $sshAvailable = is_file('/usr/bin/ssh') || is_file('/usr/local/bin/ssh');

        return [
            [
                'id' => 'pinggy',
                'name' => 'Pinggy TCP tunnel',
                'description' => 'Creates a public tcp://*.pinggy.link:<port> address through free.pinggy.io. Works for Minecraft, SA-MP, MTA, Rust and any TCP service. Free tunnels expire after 60 minutes; renew with Start / refresh route.',
                'available' => $sshAvailable,
                'requires_running' => true,
            ],
            [
                'id' => 'bore',
                'name' => 'Bore TCP tunnel',
                'description' => 'Creates a public tcp://bore.pub:<port> address that forwards to this server. Works for Minecraft, SA-MP, MTA, Rust and any TCP service.',
                'available' => true,
                'requires_running' => true,
            ],
            [
                'id' => 'minekube',
                'name' => 'Minekube Connect',
                'description' => 'Installs the Minekube Connect plugin so Minecraft players can join through a *.play.minekube.net address. Requires Paper/Purpur/Spigot/Velocity and a restart.',
                'available' => $this->minecraft->isMinecraft($server),
                'requires_running' => false,
            ],
        ];
    }

    private function target(Server $server): array
    {
        $server->loadMissing(['allocation', 'node']);

        return [
            'host' => $server->node?->fqdn,
            'port' => $server->allocation?->port,
            'allocation' => $server->allocation ? ($server->allocation->ip . ':' . $server->allocation->port) : null,
        ];
    }

    private function isRunning(Server $server): bool
    {
        try {
            $details = $this->daemon->setServer($server)->getDetails();

            return ($details['state'] ?? null) === 'running';
        } catch (Throwable) {
            return false;
        }
    }

    private function minekubeHelp(?string $filename = null): string
    {
        return implode("\n", array_filter([
            $filename ? 'Installed ' . $filename . ' into /plugins.' : null,
            'Restart the Minecraft server so the Connect plugin can load.',
            'Watch the server console: Minekube prints the public *.play.minekube.net address once the plugin connects.',
            'Keep the server running to keep the route online.',
        ]));
    }

    private function writeRequest(array $payload): void
    {
        $directory = self::ROOT . '/requests';
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException('Could not create the routing request directory.');
        }

        $path = $directory . '/' . $payload['id'] . '.json';
        if (@file_put_contents($path, json_encode($payload, JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            throw new \RuntimeException('Could not queue the routing request.');
        }
    }

    private function readStatus(Server $server): ?array
    {
        $path = self::ROOT . '/status/' . $server->uuid . '.json';
        if (!is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) @file_get_contents($path), true);

        return is_array($decoded) ? $decoded : null;
    }

    private function waitForStatus(Server $server, string $requestId, int $seconds): array
    {
        $deadline = microtime(true) + $seconds;
        $statusPath = self::ROOT . '/status/' . $server->uuid . '.json';

        while (microtime(true) < $deadline) {
            if (is_file($statusPath)) {
                $decoded = json_decode((string) @file_get_contents($statusPath), true);
                if (is_array($decoded) && ($decoded['request_id'] ?? null) === $requestId) {
                    return $decoded;
                }
            }

            usleep(250000);
        }

        throw new \RuntimeException('The routing helper did not answer in time. Check: systemctl status venom-router');
    }

    private function helperRunning(): bool
    {
        $health = self::ROOT . '/health';
        if (!is_file($health)) {
            return false;
        }

        return (time() - (int) @filemtime($health)) < 20;
    }

    private function assertHelperRunning(): void
    {
        if (!$this->helperRunning()) {
            throw new \RuntimeException(
                'The routing helper is not running. Install it on the panel host with: sudo php artisan venom:router:install-helper'
            );
        }
    }
}
