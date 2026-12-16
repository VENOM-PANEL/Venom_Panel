<?php

namespace Pterodactyl\Services\Nodes;

use Throwable;
use GuzzleHttp\Client;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Illuminate\Support\Facades\Cache;

/**
 * Collects live host and server metrics for the admin monitor.
 *
 * The local node is enriched by the root-owned metrics helper. Remote nodes
 * only expose what Wings exposes over its daemon API; host CPU/RAM/disk is
 * marked as unknown rather than guessed.
 */
class NodeMetricsService
{
    public const SNAPSHOT = '/var/lib/venom/metrics/node.json';

    public function __construct(private WingsAutoDeployService $deploy)
    {
    }

    /**
     * @return array{nodes: array<int, array>, totals: array, generated_at: int}
     */
    public function overview(): array
    {
        $nodes = Node::query()
            ->with('location')
            ->withCount('servers')
            ->orderBy('id')
            ->get();

        $allServers = Server::query()
            ->with(['node', 'allocation'])
            ->get()
            ->keyBy('uuid');

        $result = [];
        $totals = [
            'nodes' => $nodes->count(),
            'nodes_online' => 0,
            'servers' => 0,
            'servers_running' => 0,
            'cpu_absolute' => 0.0,
            'memory_bytes' => 0,
            'disk_bytes' => 0,
        ];

        foreach ($nodes as $node) {
            $wings = $this->wingsSnapshot($node);
            $host = $this->deploy->isLocalNode($node) ? $this->localSnapshot() : $this->remoteSnapshot($node);

            $servers = [];
            foreach ($wings['servers'] as $uuid => $live) {
                $model = $allServers->get($uuid);
                if (!$model) {
                    continue;
                }

                $utilization = (array) ($live['utilization'] ?? []);
                $servers[] = [
                    'uuid' => $uuid,
                    'id' => $model->id,
                    'name' => $model->name,
                    'state' => (string) ($live['state'] ?? 'offline'),
                    'is_suspended' => (bool) ($live['is_suspended'] ?? false),
                    'cpu_absolute' => round((float) ($utilization['cpu_absolute'] ?? 0), 2),
                    'memory_bytes' => (int) ($utilization['memory_bytes'] ?? 0),
                    'memory_limit_bytes' => (int) ($utilization['memory_limit_bytes'] ?? 0),
                    'disk_bytes' => (int) ($utilization['disk_bytes'] ?? 0),
                    'uptime' => (int) ($utilization['uptime'] ?? 0),
                    'allocation' => $model->allocation
                        ? sprintf('%s:%d', $model->allocation->ip, $model->allocation->port)
                        : null,
                ];
            }

            // Busiest servers first so an overloaded server is obvious at a glance.
            usort($servers, static function (array $a, array $b) {
                return ($b['cpu_absolute'] <=> $a['cpu_absolute'])
                    ?: strcasecmp($a['name'], $b['name']);
            });

            $serverCpu = array_sum(array_column($servers, 'cpu_absolute'));
            $serverMemory = array_sum(array_column($servers, 'memory_bytes'));
            $serverDisk = array_sum(array_column($servers, 'disk_bytes'));
            $running = count(array_filter($servers, static fn (array $item) => $item['state'] === 'running'));

            $online = $wings['online'];
            if ($online) {
                ++$totals['nodes_online'];
            }
            $totals['servers'] += count($servers);
            $totals['servers_running'] += $running;
            $totals['cpu_absolute'] += $serverCpu;
            $totals['memory_bytes'] += $serverMemory;
            $totals['disk_bytes'] += $serverDisk;

            $result[] = [
                'id' => $node->id,
                'name' => $node->name,
                'uuid' => $node->uuid,
                'location' => $node->location?->short,
                'fqdn' => $node->fqdn,
                'scheme' => $node->scheme,
                'daemon_port' => $node->daemonListen,
                'sftp_port' => $node->daemonSFTP,
                'public' => (bool) $node->public,
                'maintenance' => $node->maintenance_mode,
                'online' => $online,
                'wings_version' => $wings['version'],
                'host' => $host,
                'limits' => [
                    'memory_mb' => $node->memory,
                    'disk_mb' => $node->disk,
                ],
                'servers' => $servers,
                'totals' => [
                    'servers' => count($servers),
                    'running' => $running,
                    'cpu_absolute' => round($serverCpu, 2),
                    'memory_bytes' => $serverMemory,
                    'disk_bytes' => $serverDisk,
                ],
            ];
        }

        return [
            'nodes' => $result,
            'totals' => $totals,
            'generated_at' => time(),
        ];
    }

    /**
     * Lightweight payload for the auto-refreshing monitor page.
     */
    public function data(): array
    {
        return Cache::remember('venom:monitor:overview', 4, fn () => $this->overview());
    }

    public static function bytes(int|float $bytes): string
    {
        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        $value = max(0, (float) $bytes);
        $index = 0;

        while ($value >= 1024 && $index < count($units) - 1) {
            $value /= 1024;
            ++$index;
        }

        return ($index === 0 ? number_format($value) : number_format($value, 1)) . ' ' . $units[$index];
    }

    /**
     * Host CPU/RAM/disk from a remote node's authenticated API, or null when
     * the node is running an older agent without the API.
     */
    public function remoteSnapshot(Node $node): ?array
    {
        $cached = Cache::get('venom:monitor:host:' . $node->id);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $scheme = in_array((string) ($node->vps_api_scheme ?? 'http'), ['http', 'https'], true)
                ? (string) $node->vps_api_scheme
                : 'http';
            $port = (int) ($node->vps_api_port ?: 8787);
            $client = new Client([
                'base_uri' => sprintf('%s://%s:%d', $scheme, $node->fqdn, $port),
                'timeout' => 4,
                'connect_timeout' => 2,
                'verify' => false,
                'headers' => [
                    'Authorization' => 'Bearer ' . $node->getDecryptedKey(),
                    'Accept' => 'application/json',
                ],
            ]);

            $decoded = json_decode($client->get('/metrics')->getBody()->__toString(), true);
            $metrics = is_array($decoded) ? ($decoded['metrics'] ?? null) : null;
            if (!is_array($metrics)) {
                return null;
            }

            $snapshot = [
                'timestamp' => (int) ($metrics['timestamp'] ?? time()),
                'hostname' => (string) ($metrics['hostname'] ?? $node->name),
                'cpu' => [
                    'percent' => (float) ($metrics['cpu']['percent'] ?? 0),
                    'count' => (int) ($metrics['cpu']['count'] ?? 0),
                    'load' => [
                        'one' => (float) ($metrics['cpu']['load']['one'] ?? 0),
                        'five' => (float) ($metrics['cpu']['load']['five'] ?? 0),
                        'fifteen' => (float) ($metrics['cpu']['load']['fifteen'] ?? 0),
                    ],
                ],
                'memory' => [
                    'total_bytes' => (int) ($metrics['memory']['total_bytes'] ?? 0),
                    'used_bytes' => (int) ($metrics['memory']['used_bytes'] ?? 0),
                    'available_bytes' => (int) ($metrics['memory']['available_bytes'] ?? 0),
                    'percent' => (float) ($metrics['memory']['percent'] ?? 0),
                    'swap_total_bytes' => (int) ($metrics['memory']['swap_total_bytes'] ?? 0),
                    'swap_used_bytes' => (int) ($metrics['memory']['swap_used_bytes'] ?? 0),
                ],
                'disk' => [
                    'path' => (string) ($metrics['disk']['path'] ?? '/'),
                    'total_bytes' => (int) ($metrics['disk']['total_bytes'] ?? 0),
                    'used_bytes' => (int) ($metrics['disk']['used_bytes'] ?? 0),
                    'free_bytes' => (int) ($metrics['disk']['free_bytes'] ?? 0),
                    'percent' => (float) ($metrics['disk']['percent'] ?? 0),
                ],
                'uptime_seconds' => (int) ($metrics['uptime_seconds'] ?? 0),
                'remote' => true,
            ];

            Cache::put('venom:monitor:host:' . $node->id, $snapshot, 4);

            return $snapshot;
        } catch (Throwable) {
            return null;
        }
    }

    public function localSnapshot(): ?array
    {
        if (!is_file(self::SNAPSHOT)) {
            return null;
        }

        $decoded = json_decode((string) @file_get_contents(self::SNAPSHOT), true);
        if (!is_array($decoded) || (time() - (int) ($decoded['timestamp'] ?? 0)) > 30) {
            return null;
        }

        return $decoded;
    }

    /**
     * @return array{online: bool, version: ?string, servers: array<string, array>}
     */
    private function wingsSnapshot(Node $node): array
    {
        $cached = Cache::get('venom:monitor:wings:' . $node->id);
        if (is_array($cached)) {
            return $cached;
        }

        $result = ['online' => false, 'version' => null, 'servers' => []];

        try {
            $client = new Client([
                'base_uri' => $node->getConnectionAddress(),
                'timeout' => 4,
                'connect_timeout' => 2,
                'verify' => app()->environment('production'),
                'headers' => [
                    'Authorization' => 'Bearer ' . $node->getDecryptedKey(),
                    'Accept' => 'application/json',
                ],
            ]);

            $system = json_decode($client->get('/api/system')->getBody()->__toString(), true);
            $result['online'] = true;
            $result['version'] = is_array($system) ? (string) ($system['version'] ?? '') : null;

            $servers = json_decode($client->get('/api/servers')->getBody()->__toString(), true);
            foreach ((array) $servers as $entry) {
                $uuid = (string) ($entry['configuration']['uuid'] ?? '');
                if ($uuid !== '') {
                    $result['servers'][$uuid] = $entry;
                }
            }
        } catch (Throwable) {
            // Leave the node offline and let the UI degrade cleanly.
        }

        Cache::put('venom:monitor:wings:' . $node->id, $result, 4);

        return $result;
    }
}
